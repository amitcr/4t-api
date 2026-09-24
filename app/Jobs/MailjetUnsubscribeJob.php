<?php
namespace App\Jobs;

use App\Core\JobInterface;

use App\Models\MailjetSubscriptionModel;
use App\Services\Mailjet\WorkflowService;
use App\Services\Mailjet\ContactDataService;
use App\Services\Mailjet\ManageContactListService;
use App\Core\Logger;

/**
 * Remove a paying subscriber from their Mailjet follow-up sequence.
 *
 * Enqueued by WordPress when an assessment is marked finished, so the payment
 * response never waits on Mailjet HTTP.
 *
 * THIS JOB MUST NEVER THROW. The queue worker
 * (App\Console\QueueWorkerCommand) catches Throwable and marks the job `failed`
 * immediately — one attempt, no backoff, no re-enqueue — and Queue::fetchNext()
 * ignores `available_at`, so a delayed retry cannot be scheduled either. An
 * exception here would therefore lose the work outright. Instead every failure
 * is recorded on the subscription row and the sweep command
 * (mailjet:unsub-sweep) is what retries. Do not "simplify" this into throwing.
 *
 * Two independent Mailjet operations have to succeed:
 *   A. remove the contact from the workflow (stops the automation)
 *   B. unsubscribe the contact from the list (stops list-targeted sends)
 * Each has its own timestamp, and `unsubscribed_at` is written only when both
 * are confirmed. Collapsing them into one flag is exactly the ambiguity that
 * hid the original defect, where a failed removal still looked like a success.
 */
class MailjetUnsubscribeJob implements JobInterface
{
    /** Statuses that need no further work. */
    private const SETTLED = ['unsubscribed'];

    protected $workflowService;
    protected $contactDataService;
    protected $manageContactListService;

    public function __construct()
    {
        $this->workflowService = new WorkflowService();
        $this->contactDataService = new ContactDataService();
        $this->manageContactListService = new ManageContactListService();
    }

    public function handle(array $data)
    {
        Logger::info('MailjetUnsubscribeJob Called  ', $data);

        try {
            $this->process($data);
        } catch (\Throwable $e) {
            // Last line of defence. Losing the queue row is survivable because
            // the sweep re-drives from the subscription row, but the failure
            // must be visible rather than silently swallowed by the worker.
            Logger::error('MailjetUnsubscribeJob threw: ' . $e->getMessage(), $data);

            $this->recordUnexpectedFailure($data, $e);
        }
    }

    /**
     * Do the work. Any failure is recorded on the row, never thrown.
     */
    protected function process(array $data): void
    {
        $subscriptionId = (int) ($data['subscription_id'] ?? 0);

        if (empty($subscriptionId)) {
            Logger::error('MailjetUnsubscribeJob: payload has no subscription_id.', $data);
            return;
        }

        $subscription = MailjetSubscriptionModel::find($subscriptionId);

        if (empty($subscription)) {
            Logger::error('MailjetUnsubscribeJob: subscription not found.', $data);
            return;
        }

        // Idempotent: the sweep and the payment hook can both enqueue the same
        // row, and a queue row may be replayed.
        if (in_array($subscription->status, self::SETTLED, true) || !empty($subscription->unsubscribed_at)) {
            Logger::info('MailjetUnsubscribeJob: already unsubscribed; nothing to do.', [
                'subscription_id' => $subscriptionId,
            ]);
            return;
        }

        $now = date('Y-m-d H:i:s');

        $subscription->unsub_attempts  = (int) $subscription->unsub_attempts + 1;
        $subscription->last_attempt_at = $now;
        $subscription->modified_at     = $now;
        $subscription->save();

        if (empty($subscription->contact_id)) {
            $this->fail($subscription, 'No Mailjet contact id recorded for this subscriber.');
            return;
        }

        $errors = [];

        // Flag the contact as purchased. Best effort only: it drives Mailjet-side
        // segmentation, and failing it must not block the actual unsubscribe.
        $this->markPurchased($subscription, $errors);

        // --- Operation A: workflow removal -----------------------------------
        $workflowDone = false;

        if (empty($subscription->mj_workflow_id)) {
            // Nothing to remove them from, and nothing a retry could fix. This is
            // the population the rebuild exists to surface: a list whose workflow
            // was never recorded. Terminal, and visible in the admin.
            $errors[] = 'No workflow id was snapshotted at subscribe time.';
        } else {
            $response = $this->workflowService->removeContact(
                $subscription->mj_workflow_id,
                $subscription->contact_id
            );

            if ($this->workflowService->isRemoved($response)) {
                $workflowDone = true;
                $subscription->workflow_removed_at = $now;
            } else {
                $errors[] = 'Workflow removal failed: ' . $this->workflowService->describeError($response);
            }
        }

        // --- Operation B: list unsubscribe ------------------------------------
        // Runs even when A could not, so a subscriber with no recorded workflow
        // at least stops receiving anything targeted at the list.
        $listDone = false;

        $listResponse = $this->manageContactListService->updateById($subscription->contact_id, [
            'ContactsLists' => [
                [
                    'ListID' => $subscription->mj_list_id,
                    'Action' => 'unsub', // unsub, addforce, addnoforce, remove
                ],
            ],
        ]);

        if ($this->succeeded($listResponse)) {
            $listDone = true;
            $subscription->list_unsub_at = $now;
        } else {
            $errors[] = 'List unsubscribe failed: ' . $this->describeResponse($listResponse);
        }

        // --- Outcome -----------------------------------------------------------
        if ($workflowDone && $listDone) {
            $subscription->status          = 'unsubscribed';
            $subscription->unsubscribed_at = $now;
            $subscription->last_error      = empty($errors) ? null : implode(' | ', $errors);
            $subscription->modified_at     = $now;
            $subscription->save();

            Logger::info('MailjetUnsubscribeJob: subscriber removed from workflow and list.', [
                'subscription_id' => $subscriptionId,
                'assessment_id'   => $subscription->assessment_id,
            ]);

            return;
        }

        // A missing workflow id is terminal — retrying a NULL forever is
        // pointless. Anything else stays retryable for the sweep.
        $terminal = empty($subscription->mj_workflow_id);

        $subscription->status      = $terminal ? 'no_workflow' : 'unsub_failed';
        $subscription->last_error  = implode(' | ', $errors);
        $subscription->modified_at = $now;
        $subscription->save();

        Logger::error('MailjetUnsubscribeJob: unsubscribe incomplete.', [
            'subscription_id' => $subscriptionId,
            'status'          => $subscription->status,
            'workflow_done'   => $workflowDone,
            'list_done'       => $listDone,
            'errors'          => $errors,
        ]);
    }

    /**
     * Set the Mailjet `purchased` contact property to Yes.
     *
     * Unconditional for every payer, clicked or not — it is the Mailjet-side
     * signal that this person converted, and workflows can branch on it.
     */
    protected function markPurchased($subscription, array &$errors): void
    {
        $response = $this->contactDataService->updateById($subscription->contact_id, [
            'Data' => [
                ['Name' => 'purchased', 'Value' => 'Yes'],
            ],
            'ContactID' => $subscription->contact_id,
        ]);

        if (!$this->succeeded($response)) {
            $errors[] = 'purchased flag not set: ' . $this->describeResponse($response);
        }
    }

    /**
     * Record a failure that stopped the job before either operation ran.
     */
    protected function fail($subscription, string $error): void
    {
        $subscription->status      = 'unsub_failed';
        $subscription->last_error  = $error;
        $subscription->modified_at = date('Y-m-d H:i:s');
        $subscription->save();

        Logger::error('MailjetUnsubscribeJob: ' . $error, [
            'subscription_id' => $subscription->subscription_id,
        ]);
    }

    /**
     * Persist an unexpected exception against the row, if we can identify it.
     */
    protected function recordUnexpectedFailure(array $data, \Throwable $e): void
    {
        try {
            $subscriptionId = (int) ($data['subscription_id'] ?? 0);

            if (empty($subscriptionId)) {
                return;
            }

            $subscription = MailjetSubscriptionModel::find($subscriptionId);

            if (empty($subscription) || !empty($subscription->unsubscribed_at)) {
                return;
            }

            $subscription->status      = 'unsub_failed';
            $subscription->last_error  = 'Unexpected error: ' . $e->getMessage();
            $subscription->modified_at = date('Y-m-d H:i:s');
            $subscription->save();
        } catch (\Throwable $inner) {
            Logger::error('MailjetUnsubscribeJob: could not record failure: ' . $inner->getMessage());
        }
    }

    /**
     * Whether a Mailjet response reports success.
     */
    protected function succeeded($response): bool
    {
        return is_object($response)
            && method_exists($response, 'success')
            && true === $response->success();
    }

    /**
     * Readable text for a Mailjet response, for last_error.
     */
    protected function describeResponse($response): string
    {
        if (!is_object($response)) {
            return 'Unknown Mailjet error.';
        }

        $status  = method_exists($response, 'getStatus') ? (int) $response->getStatus() : 0;
        $body    = method_exists($response, 'getData') ? $response->getData() : [];
        $message = is_array($body) ? ($body['ErrorMessage'] ?? '') : '';

        return trim(sprintf('HTTP %d %s', $status, $message));
    }
}
