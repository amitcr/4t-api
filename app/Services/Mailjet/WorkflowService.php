<?php
namespace App\Services\Mailjet;

use App\Services\MailjetService;

/**
 * Mailjet automation workflow membership.
 *
 * The vendored SDK (mailjet/mailjet-apiv3-php ^1.6) ships no Workflow resource
 * constant, but Client::buildURL() composes
 *   {apiUrl}/REST/{resource}/{id}/{action}/{actionid}
 * from an arbitrary [resource, action] pair, so the pair is passed literally
 * here. Nothing in the SDK is patched, and we keep real HTTP status codes
 * instead of the raw cURL + json_decode this replaces.
 *
 * This is the ONLY place in the platform that removes a contact from a Mailjet
 * workflow. Keeping it to one path is deliberate: the defect this subsystem was
 * rebuilt to fix came from two divergent copies of that logic disagreeing about
 * which workflow a contact was in.
 */
class WorkflowService extends MailjetService
{
    /** GET /v3/REST/workflow[/{id}] */
    private const RESOURCE = ['workflow', ''];

    /** DELETE /v3/REST/workflow/{workflowId}/contact/{contactId} */
    private const RESOURCE_CONTACT = ['workflow', 'contact'];

    /**
     * List the account's workflows.
     *
     * @param array $filters Query filters, e.g. ['Limit' => 1000].
     * @return object Mailjet\Response, or a failure stub when unconfigured.
     */
    public function list(array $filters = ['Limit' => 1000])
    {
        if (empty($this->client)) {
            return $this->unconfigured();
        }

        return $this->client->get(self::RESOURCE, ['filters' => $filters]);
    }

    /**
     * Fetch a single workflow, so an admin can confirm the id they picked.
     *
     * @param int|string $workflowId
     * @return object Mailjet\Response, or a failure stub when unconfigured.
     */
    public function getById($workflowId)
    {
        if (empty($this->client)) {
            return $this->unconfigured();
        }

        return $this->client->get(self::RESOURCE, ['id' => $workflowId]);
    }

    /**
     * Remove a contact from a workflow, stopping the rest of its sequence.
     *
     * A 404 counts as success: the contact is not in the workflow, which is the
     * end state we want. Without that, retries would never terminate for a
     * contact who had already been removed.
     *
     * @param int|string $workflowId
     * @param int|string $contactId
     * @return object Mailjet\Response, or a failure stub when unconfigured.
     */
    public function removeContact($workflowId, $contactId)
    {
        if (empty($workflowId) || empty($contactId)) {
            return $this->failure(0, 'Missing workflow id or contact id.');
        }

        if (empty($this->client)) {
            return $this->unconfigured();
        }

        return $this->client->delete(self::RESOURCE_CONTACT, [
            'id'       => $workflowId,
            'actionid' => $contactId,
        ]);
    }

    /**
     * Whether a response means the contact is no longer in the workflow.
     *
     * Callers use this rather than success() alone so the 404 rule lives in one
     * place — a contact Mailjet does not have in the workflow is the outcome we
     * were trying to reach.
     *
     * @param object $response
     * @return bool
     */
    public function isRemoved($response): bool
    {
        if (is_object($response) && method_exists($response, 'success') && $response->success()) {
            return true;
        }

        return is_object($response)
            && method_exists($response, 'getStatus')
            && 404 === (int) $response->getStatus();
    }

    /**
     * Human readable failure text for the subscription row's last_error.
     *
     * @param object $response
     * @return string
     */
    public function describeError($response): string
    {
        if (! is_object($response)) {
            return 'Unknown Mailjet error.';
        }

        $status = method_exists($response, 'getStatus') ? (int) $response->getStatus() : 0;
        $body   = method_exists($response, 'getData') ? $response->getData() : [];

        $message = '';

        if (is_array($body)) {
            $message = $body['ErrorMessage'] ?? ($body['ErrorInfo'] ?? '');
        }

        if ('' === $message && method_exists($response, 'getReasonPhrase')) {
            $message = (string) $response->getReasonPhrase();
        }

        return trim(sprintf('HTTP %d %s', $status, $message));
    }

    /**
     * Stub returned when Mailjet credentials are missing.
     *
     * The parent constructor returns early without a client in that case, so
     * every method here would otherwise fatal on a null property access.
     *
     * @return object
     */
    private function unconfigured()
    {
        return $this->failure(0, 'Mailjet API credentials are not configured.');
    }

    /**
     * Build a failure value object with the same surface as Mailjet\Response,
     * so callers never have to branch on which kind of object they got.
     *
     * @param int    $status
     * @param string $message
     * @return object
     */
    private function failure(int $status, string $message)
    {
        return new class ($status, $message) {
            private $status;
            private $message;

            public function __construct(int $status, string $message)
            {
                $this->status  = $status;
                $this->message = $message;
            }

            public function success(): ?bool
            {
                return false;
            }

            public function getStatus(): ?int
            {
                return $this->status;
            }

            public function getReasonPhrase(): ?string
            {
                return $this->message;
            }

            public function getData(): array
            {
                return ['ErrorMessage' => $this->message];
            }
        };
    }
}
