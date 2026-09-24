<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;

use App\Models\AssessmentModel;
use App\Models\UserMetaModel;
use App\Models\PostModel;
use App\Models\MailjetRuleModel;
use App\Models\MailjetRuleListModel;
use App\Models\MailjetSubscriptionModel;
use App\Services\Mailjet\ContactsService;
use App\Services\Mailjet\ContactDataService;
use App\Services\Mailjet\ManageContactListService;
use App\Services\Mailjet\RuleMatcher;
use App\Services\Api\SelfAssessmentResultsService;
use App\Core\Logger;
use App\Core\Config;
use Illuminate\Database\QueryException;

/**
 * Subscribe abandoned assessments to their Mailjet follow-up sequence.
 *
 * Which list an assessment joins is decided by the admin-managed rules in
 * {prefix}mytemp_mailjet_rules, and every subscription is recorded in
 * {prefix}mytemp_mailjet_subscriptions with the list AND workflow ids
 * snapshotted onto the row. That snapshot is what later lets the unsubscribe
 * job remove the contact from the correct workflow; the previous version stored
 * only a list id in the assessment's `details` JSON and re-guessed the workflow
 * at unsubscribe time, which removed contacts from the wrong workflow and left
 * paying customers still receiving the sequence.
 */
class AbandonedAssessmentFollowUp implements CommandInterface
{
    public $signature = 'assessments:abandoned-followup';
    public $description = 'Send Abandoned Assessment Follow up emails via Mailjet';

    /** Campaign this command subscribes people to. */
    private const CAMPAIGN_KEY = 'abandoned';

    protected $contactService;
    protected $contactDataService;
    protected $manageContactListService;
    protected $selfAssessmentResultsService;
    protected $ruleMatcher;

    public function __construct()
    {
        $this->contactService = new ContactsService();
        $this->contactDataService = new ContactDataService();
        $this->manageContactListService = new ManageContactListService();
        $this->selfAssessmentResultsService = new SelfAssessmentResultsService();
        $this->ruleMatcher = new RuleMatcher();
    }

    public function handle($arguments)
    {
        $campaignKey = self::CAMPAIGN_KEY;

        // Routing configuration, loaded once per run rather than per assessment.
        $rules = MailjetRuleModel::forCampaign($campaignKey)->get();

        if ($rules->isEmpty()) {
            Logger::info('assessments:abandoned-followup: no active routing rules; nothing to subscribe.');
            return;
        }

        $pools = $this->loadPools($rules);

        // A rule with no usable list would silently swallow every assessment it
        // matched, so drop it from evaluation instead and say so.
        $rules = $rules->filter(function ($rule) use ($pools) {
            if (empty($pools[$rule->rule_id])) {
                Logger::warning('Mailjet rule has no active list; skipping it.', [
                    'rule_id' => $rule->rule_id,
                    'name'    => $rule->name,
                ]);
                return false;
            }
            return true;
        })->values();

        if ($rules->isEmpty()) {
            Logger::warning('assessments:abandoned-followup: every active rule is missing a list; nothing to subscribe.');
            return;
        }

        $counts = $this->loadRotationCounts($rules, $campaignKey);

        // Eligibility: only assessments carrying one of the direct codes enter
        // the campaign at all. getenv() returns false (not null) when unset, so
        // the old `explode(",", ...)` produced [''] — a non-empty array that
        // matched no coupon, silently subscribing nobody.
        $couponIds = array_values(array_filter(array_map(
            'intval',
            explode(',', (string) Config::get('app.direct_codes'))
        )));

        $abandonedQuery = AssessmentModel::with([
            'user',
            'payment',
            'couponTracks',
            'couponTracks.coupon',
        ]);

        if (!empty($couponIds)) {
            $abandonedQuery->whereHas('couponTracks', function ($q) use ($couponIds) {
                $q->whereIn('coupon_id', $couponIds)
                    ->whereIn('usage_status', ['assigned', 'completed']);
            });
        }

        $abandonedAssessments = $abandonedQuery->abandoned()->get();

        if ($abandonedAssessments->isEmpty()) {
            return;
        }

        // Hoisted out of the loop: get_settings_option() runs an uncached
        // wp_options query every call, and these do not vary per assessment.
        $homeUrl        = get_settings_option('home');
        $miniReportPost = PostModel::find(get_settings_option('mytemp_settings.mytemp_mini_report'));

        $subscribed = 0;
        $skipped    = 0;
        $failed     = 0;

        foreach ($abandonedAssessments as $assessment) {

            // The batch was read before these Mailjet round trips began. Anyone
            // who paid in the meantime must not be subscribed at all — the
            // finished hook has already run and will never fire again for them.
            $currentStatus = AssessmentModel::where('assessment_id', $assessment->assessment_id)
                ->value('assessment_status');

            if ('completed' !== $currentStatus) {
                $skipped++;
                continue;
            }

            $coupons = $this->couponsFor($assessment);

            $rule = $this->ruleMatcher->match($rules, $coupons);

            if (empty($rule)) {
                // No active rule matched. Not an error: with no catch-all rule
                // active this is how an admin pauses part of the campaign.
                $skipped++;
                continue;
            }

            $list = $this->pickList($rule, $pools, $counts);

            if (empty($list)) {
                $skipped++;
                continue;
            }

            // Claim the assessment before doing any work. The unique key on
            // (campaign_key, assessment_id) makes this atomic, so a second run
            // overlapping this one cannot double-subscribe anybody.
            $subscription = $this->claim($assessment, $rule, $list, $campaignKey);

            if (empty($subscription)) {
                $skipped++;
                continue;
            }

            $counts[$rule->rule_id][$list->list_row_id] =
                ($counts[$rule->rule_id][$list->list_row_id] ?? 0) + 1;

            $contactId = $this->resolveContactId($assessment);

            if (empty($contactId)) {
                $this->markSubscribeFailed($subscription, 'Could not create or resolve the Mailjet contact.');
                $failed++;
                continue;
            }

            $subscription->contact_id = $contactId;
            $subscription->save();

            $contactData = $this->buildContactData($assessment, $contactId, $homeUrl, $miniReportPost);

            $contactDataResponse = $this->contactDataService->updateById($contactId, $contactData);

            if (!$contactDataResponse->success()) {
                $error = $contactDataResponse->getData();
                $this->markSubscribeFailed($subscription, 'Contact data update failed: ' . ($error['ErrorMessage'] ?? 'unknown'));
                $failed++;
                continue;
            }

            $listResponse = $this->manageContactListService->updateById($contactId, [
                'ContactsLists' => [
                    [
                        'ListID' => $list->mj_list_id,
                        'Action' => 'addforce', // unsub, addforce, addnoforce, remove
                    ],
                ],
            ]);

            if (!$listResponse->success()) {
                $error = $listResponse->getData();
                $this->markSubscribeFailed($subscription, 'List subscription failed: ' . ($error['ErrorMessage'] ?? 'unknown'));
                $failed++;
                continue;
            }

            $subscription->status        = 'subscribed';
            $subscription->subscribed_at = date('Y-m-d H:i:s');
            $subscription->modified_at   = date('Y-m-d H:i:s');
            $subscription->last_error    = null;
            $subscription->save();

            $subscribed++;
        }

        Logger::info('assessments:abandoned-followup finished.', [
            'considered' => $abandonedAssessments->count(),
            'subscribed' => $subscribed,
            'skipped'    => $skipped,
            'failed'     => $failed,
        ]);
    }

    /**
     * Ordered, active list pools keyed by rule id.
     *
     * Only active registry rows are eligible for NEW subscribers. Deactivating a
     * list stops new subscribes but never touches people already on it — their
     * snapshot keeps working.
     */
    protected function loadPools($rules): array
    {
        $pivots = MailjetRuleListModel::with('list')
            ->whereIn('rule_id', $rules->pluck('rule_id')->all())
            ->where('is_active', 1)
            ->orderBy('rule_id')
            ->orderBy('sort_order')
            ->orderBy('rule_list_id')
            ->get();

        $pools = [];

        foreach ($pivots as $pivot) {
            if (empty($pivot->list) || empty($pivot->list->is_active)) {
                continue;
            }

            $pools[$pivot->rule_id][] = $pivot->list;
        }

        return $pools;
    }

    /**
     * How many subscriptions each rule has already sent to each of its lists.
     *
     * One grouped, indexed query for the whole run. This replaces
     * validateAssessmentListId(), which ran a `details LIKE '%listId%'` scan over
     * the whole assessments table for every assessment.
     *
     * Counted only from each rule's balance_from — the moment its list pool last
     * changed — so adding a list to a running rule does not dump every new
     * subscriber on it until it catches up with the others' history.
     */
    protected function loadRotationCounts($rules, string $campaignKey): array
    {
        $rows = MailjetSubscriptionModel::selectRaw('rule_id, list_row_id, COUNT(*) as total')
            ->where('campaign_key', $campaignKey)
            ->where('status', '!=', 'subscribe_failed')
            ->where(function ($q) use ($rules) {
                foreach ($rules as $rule) {
                    $q->orWhere(function ($inner) use ($rule) {
                        $inner->where('rule_id', $rule->rule_id);

                        if (!empty($rule->balance_from)) {
                            $inner->where('subscribed_at', '>=', $rule->balance_from);
                        }
                    });
                }
            })
            ->groupBy('rule_id', 'list_row_id')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row->rule_id][$row->list_row_id] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * The least-used list in a rule's pool, ties broken by pool order.
     */
    protected function pickList($rule, array $pools, array $counts)
    {
        $pool = $pools[$rule->rule_id] ?? [];

        if (empty($pool)) {
            return null;
        }

        $best      = null;
        $bestCount = null;

        foreach ($pool as $list) {
            $used = $counts[$rule->rule_id][$list->list_row_id] ?? 0;

            if (null === $bestCount || $used < $bestCount) {
                $best      = $list;
                $bestCount = $used;
            }
        }

        return $best;
    }

    /**
     * The coupons actually applied to an assessment.
     *
     * Only assigned/completed tracking rows count — a pending row is a coupon
     * that was never applied, and routing on it would put people on a list their
     * coupon does not entitle them to. This matches the eligibility filter above
     * and Plugin 2's own definition of an active use.
     */
    protected function couponsFor($assessment): array
    {
        $coupons = [];

        foreach ($assessment->couponTracks as $track) {
            if (!in_array($track->usage_status, ['assigned', 'completed'], true)) {
                continue;
            }

            if (!empty($track->coupon)) {
                $coupons[] = $track->coupon;
            }
        }

        return $coupons;
    }

    /**
     * Insert the ledger row that claims this assessment for the campaign.
     *
     * Returns null when another run already holds it — the unique key on
     * (campaign_key, assessment_id) turns the old best-effort "already
     * subscribed?" check into a database guarantee.
     */
    protected function claim($assessment, $rule, $list, string $campaignKey)
    {
        try {
            return MailjetSubscriptionModel::create([
                'campaign_key'   => $campaignKey,
                'assessment_id'  => $assessment->assessment_id,
                'participant_id' => $assessment->participant_id ?? 0,
                'user_id'        => $assessment->user_id,
                'contact_id'     => 0,
                'rule_id'        => $rule->rule_id,
                'list_row_id'    => $list->list_row_id,
                // Snapshots. The unsubscribe path reads these and never
                // re-derives them from the registry.
                'mj_list_id'     => $list->mj_list_id,
                'mj_workflow_id' => $list->mj_workflow_id,
                'status'         => 'subscribing',
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (QueryException $e) {
            Logger::info('Mailjet subscription already claimed for this assessment; skipping.', [
                'assessment_id' => $assessment->assessment_id,
            ]);

            return null;
        }
    }

    /**
     * Record a failed subscribe attempt on the ledger row.
     *
     * The row is kept rather than deleted so the failure is visible in the admin
     * instead of the assessment silently reappearing in the next run.
     */
    protected function markSubscribeFailed($subscription, string $error): void
    {
        Logger::error('Mailjet subscribe failed: ' . $error, [
            'subscription_id' => $subscription->subscription_id,
            'assessment_id'   => $subscription->assessment_id,
        ]);

        $subscription->status      = 'subscribe_failed';
        $subscription->last_error  = $error;
        $subscription->modified_at = date('Y-m-d H:i:s');
        $subscription->save();
    }

    /**
     * Existing Mailjet contact id for the participant, creating one if needed.
     */
    protected function resolveContactId($assessment)
    {
        $contactId = UserMetaModel::where([
            'user_id'  => $assessment->user_id,
            'meta_key' => '_mailjet_contact_id',
        ])->value('meta_value');

        if (!empty($contactId)) {
            return $contactId;
        }

        $response = $this->contactService->create([
            'Name'                    => trim(get_assessment_participant_name($assessment)),
            'Email'                   => $assessment->user->user_email,
            'IsExcludedFromCampaigns' => false,
        ]);

        if (!$response->success()) {
            $error = $response->getData();
            Logger::error('Contact Creation Failed: ' . ($error['ErrorMessage'] ?? 'unknown'));

            return null;
        }

        Logger::info('Contact Creation Response: ', $response->getData());

        $contact   = $response->getData();
        $contactId = $contact[0]['ID'] ?? null;

        if (!empty($contactId)) {
            UserMetaModel::create([
                'user_id'    => $assessment->user_id,
                'meta_key'   => '_mailjet_contact_id',
                'meta_value' => $contactId,
            ]);
        }

        return $contactId;
    }

    /**
     * The Mailjet contact-data payload for an assessment.
     */
    protected function buildContactData($assessment, $contactId, $homeUrl, $miniReportPost): array
    {
        $participantName      = get_assessment_participant_name($assessment);
        $participantFirstName = get_assessment_participant_name($assessment, 'first');
        $participantLastName  = get_assessment_participant_name($assessment, 'last');

        $userHash       = md5($assessment->user_id);
        $assessmentHash = md5($assessment->assessment_id);

        $globalPrice = (float) $assessment->payment->global_price;
        $endPrice    = (float) $assessment->payment->end_price;
        $discount    = $globalPrice > 0
            ? number_format(((($globalPrice - $endPrice) * 100) / $globalPrice), 2)
            : '0.00';

        $contactData = [
            'Data' => [
                ['Name' => 'name', 'Value' => trim($participantName)],
                ['Name' => 'firstname', 'Value' => $participantFirstName],
                ['Name' => 'lastname', 'Value' => $participantLastName],
                ['Name' => 'userid', 'Value' => $userHash],
                ['Name' => 'samplereportlink', 'Value' => $homeUrl . '/view-sample-report/?mjuid=' . $userHash . '&ftaid=' . $assessmentHash],
                ['Name' => 'customlink', 'Value' => $homeUrl . '?mjuid=' . $userHash . '&ftaid=' . $assessmentHash],
                ['Name' => 'assessmentid', 'Value' => $assessmentHash],
                ['Name' => 'assessmentprice', 'Value' => $assessment->payment->end_price],
                ['Name' => 'discount', 'Value' => $discount],
                ['Name' => 'purchased', 'Value' => 'No'],
            ],
            'ContactID' => $contactId,
        ];

        $assessmentResults = $this->selfAssessmentResultsService->getById($assessment->assessment_result_id);

        if (!empty($assessmentResults) && isset($assessmentResults->id)) {
            $contactData['Data'][] = ['Name' => 'pattern', 'Value' => strtoupper($assessmentResults->details->preferencePatternTitle)];
            $contactData['Data'][] = ['Name' => 'primary', 'Value' => ucwords(strtolower($assessmentResults->details->preferenceRankedTemperaments[0]))];
            $contactData['Data'][] = ['Name' => 'secondary', 'Value' => ucwords(strtolower($assessmentResults->details->preferenceRankedTemperaments[1]))];
        }

        if (!empty($miniReportPost)) {
            $contactData['Data'][] = [
                'Name'  => 'minireport',
                'Value' => $miniReportPost->guid . '?mjuid=' . $userHash . '&ftaid=' . $assessmentHash . '&sessionId=' . $assessmentHash,
            ];
        }

        return $contactData;
    }
}
