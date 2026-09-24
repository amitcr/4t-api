<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;

use App\Models\MailjetSubscriptionModel;
use App\Models\AssessmentModel;
use App\Jobs\MailjetUnsubscribeJob;
use App\Core\Queue;
use App\Core\Logger;
use Carbon\Carbon;

/**
 * Retry stuck Mailjet unsubscribes, and catch payers the trigger missed.
 *
 * THIS IS THE RETRY MECHANISM. The queue worker has none: it runs a job once,
 * and on any exception marks it `failed` with no backoff and no re-enqueue
 * (App\Console\QueueWorkerCommand), while Queue::fetchNext() ignores
 * `available_at` so a delayed retry cannot be scheduled there either. So
 * MailjetUnsubscribeJob records its outcome on the subscription row instead,
 * and this command re-drives from those rows.
 *
 * Two independent selections:
 *
 *   A. Stuck unsubscribes — asked for but not confirmed, retried on a widening
 *      backoff up to a cap, after which they are left for a human.
 *
 *   B. Missed payers — subscriptions whose assessment is already `finished` but
 *      which were never asked to unsubscribe at all. This is the backstop for
 *      the subscribe cron writing a row for somebody who paid mid-run, for any
 *      payment path that bypasses the WordPress hook, and for a deploy gap.
 *      Without it, "every payer gets unsubscribed" would be a hope rather than
 *      a guarantee.
 *
 * The sweep performs no Mailjet HTTP itself — it only enqueues the job, so
 * there stays exactly one place that knows how to talk to Mailjet.
 */
class MailjetUnsubscribeSweep implements CommandInterface
{
    public $signature = 'mailjet:unsub-sweep';
    public $description = 'Retry failed Mailjet unsubscribes and catch missed payers.';

    /** Attempts after which a row is left alone for a human to look at. */
    private const MAX_ATTEMPTS = 5;

    /** Minutes to wait before re-attempting, indexed by attempts already made. */
    private const BACKOFF_MINUTES = [
        0 => 5,
        1 => 15,
        2 => 60,
        3 => 360,
        4 => 1440,
    ];

    /**
     * Minutes to wait after enqueueing before enqueueing the same row again.
     *
     * Guards against piling up duplicate queue rows when the worker is slow or
     * stopped. Uses the subscription's own last_enqueued_at rather than
     * scanning the jobs table payloads.
     */
    private const REENQUEUE_GUARD_MINUTES = 10;

    public function handle($arguments)
    {
        $campaignKey = (string) ($arguments['campaign'] ?? 'abandoned');
        $limit       = (int) ($arguments['limit'] ?? 200);
        $dryRun      = !empty($arguments['dry']);

        if ($limit < 1) {
            $limit = 200;
        }

        $queue = new Queue();

        $retried = $this->retryStuck($campaignKey, $limit, $dryRun, $queue);
        $missed  = $this->catchMissedPayers($campaignKey, $limit, $dryRun, $queue);
        $capped  = $this->countCapped($campaignKey);

        Logger::info('mailjet:unsub-sweep finished.', [
            'campaign'  => $campaignKey,
            'retried'   => $retried,
            'missed'    => $missed,
            'capped'    => $capped,
            'dry_run'   => $dryRun,
        ]);

        if ($capped > 0) {
            // Terminal failures are not an outage the sweep can fix; they need
            // a human (usually a workflow id that was never recorded).
            Logger::warning('mailjet:unsub-sweep: subscriptions stuck at the attempt cap.', [
                'campaign' => $campaignKey,
                'count'    => $capped,
            ]);
        }
    }

    /**
     * Selection A — re-enqueue unsubscribes that were asked for but never confirmed.
     */
    protected function retryStuck(string $campaignKey, int $limit, bool $dryRun, Queue $queue): int
    {
        $now = Carbon::now();

        $rows = MailjetSubscriptionModel::pendingUnsubscribe($campaignKey, self::MAX_ATTEMPTS)
            ->where(function ($q) use ($now) {
                // Backoff widens with each attempt. Expressed as an OR group per
                // attempt count so the whole thing stays one indexed query.
                foreach (self::BACKOFF_MINUTES as $attempts => $minutes) {
                    $q->orWhere(function ($inner) use ($attempts, $minutes, $now) {
                        $inner->where('unsub_attempts', $attempts)
                            ->where(function ($w) use ($minutes, $now) {
                                $w->whereNull('last_attempt_at')
                                    ->orWhere('last_attempt_at', '<=', $now->copy()->subMinutes($minutes));
                            });
                    });
                }
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('last_enqueued_at')
                    ->orWhere('last_enqueued_at', '<=', $now->copy()->subMinutes(self::REENQUEUE_GUARD_MINUTES));
            })
            ->orderBy('unsub_requested_at', 'ASC')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            if ($dryRun) {
                continue;
            }

            $this->enqueue($queue, $row);
        }

        return $rows->count();
    }

    /**
     * Selection B — subscriptions whose assessment is finished but which nobody
     * ever asked to unsubscribe.
     */
    protected function catchMissedPayers(string $campaignKey, int $limit, bool $dryRun, Queue $queue): int
    {
        $assessments = (new AssessmentModel())->getTable();

        $rows = MailjetSubscriptionModel::where('campaign_key', $campaignKey)
            ->where('status', 'subscribed')
            ->whereNull('unsub_requested_at')
            ->whereExists(function ($q) use ($assessments) {
                $q->select(\Illuminate\Database\Capsule\Manager::raw(1))
                    ->from($assessments)
                    ->whereColumn($assessments . '.assessment_id', 'mytemp_mailjet_subscriptions.assessment_id')
                    ->where($assessments . '.assessment_status', 'finished');
            })
            ->orderBy('subscribed_at', 'ASC')
            ->limit($limit)
            ->get();

        $handled = 0;

        foreach ($rows as $row) {
            if ($dryRun) {
                $handled++;
                continue;
            }

            // Do the database work the WordPress hook would have done.
            $this->attributeConversion($row);

            $row->status             = 'unsub_pending';
            $row->unsub_reason       = 'sweep';
            $row->unsub_requested_at = date('Y-m-d H:i:s');
            $row->modified_at        = date('Y-m-d H:i:s');
            $row->save();

            Logger::info('mailjet:unsub-sweep: payer had no unsubscribe request; queuing one.', [
                'subscription_id' => $row->subscription_id,
                'assessment_id'   => $row->assessment_id,
            ]);

            $this->enqueue($queue, $row);
            $handled++;
        }

        return $handled;
    }

    /**
     * Attribute a conversion, click-only.
     *
     * Mirrors the WordPress mark_converted(): recorded solely when the person
     * reached the site through a follow-up link. Every payer is unsubscribed,
     * but only clickers count as a conversion, which keeps the number directly
     * comparable with the pre-rebuild report.
     */
    protected function attributeConversion($row): void
    {
        if ((int) $row->click_count < 1 || !empty($row->converted_at)) {
            return;
        }

        $paymentId = 0;

        $assessment = AssessmentModel::with('payment')->find($row->assessment_id);

        if (!empty($assessment) && !empty($assessment->payment)) {
            $paymentId = (int) $assessment->payment->payment_id;
        }

        $row->converted_at = date('Y-m-d H:i:s');
        $row->payment_id   = $paymentId;
    }

    /**
     * Hand a subscription to the queue and record that we did.
     */
    protected function enqueue(Queue $queue, $row): void
    {
        $queue->dispatch(MailjetUnsubscribeJob::class, [
            'subscription_id' => (int) $row->subscription_id,
            'assessment_id'   => (int) $row->assessment_id,
            'campaign_key'    => $row->campaign_key,
            'reason'          => $row->unsub_reason,
        ]);

        $row->last_enqueued_at = date('Y-m-d H:i:s');
        $row->modified_at      = date('Y-m-d H:i:s');
        $row->save();
    }

    /**
     * Rows that have exhausted their retries, or can never succeed.
     */
    protected function countCapped(string $campaignKey): int
    {
        return MailjetSubscriptionModel::where('campaign_key', $campaignKey)
            ->whereNull('unsubscribed_at')
            ->where(function ($q) {
                $q->where('unsub_attempts', '>=', self::MAX_ATTEMPTS)
                    ->orWhere('status', 'no_workflow');
            })
            ->count();
    }
}
