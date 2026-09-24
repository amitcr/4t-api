<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;

use App\Models\AssessmentModel;
use App\Models\MailjetListModel;
use App\Models\MailjetSubscriptionModel;
use App\Models\UserMetaModel;
use App\Core\Logger;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Move historical Mailjet subscriptions out of assessments.details into the ledger.
 *
 * One-shot, idempotent, and deliberately NOT scheduled — run it by hand after
 * deploying, with dry=1 first.
 *
 * The interesting part is deciding which historical "unsubscribed" stamps can be
 * believed. The old code wrote details->un_subscribedat unconditionally, without
 * checking whether the Mailjet call had worked, and picked the workflow with a
 * two-branch guess:
 *
 *     workflow = primary_workflow
 *     if (listId == secondary_list) workflow = secondary_workflow
 *
 * So anything on a third list — the mini list, or a retired one — was removed
 * from the PRIMARY workflow, which it was never in, and then stamped as done.
 * Those people are still receiving the sequence today. This command reproduces
 * that guess per row and only trusts the stamp when the guess happens to match
 * the workflow the list actually uses.
 *
 * Usage:
 *   php artisan mailjet:backfill-subscriptions dry=1      # report only
 *   php artisan mailjet:backfill-subscriptions            # record, nothing queued
 *   php artisan mailjet:backfill-subscriptions retro=1    # also make repairs sweepable
 *   php artisan mailjet:backfill-subscriptions heal=1     # adopt newly-set workflow ids
 */
class MailjetBackfillSubscriptions implements CommandInterface
{
    public $signature = 'mailjet:backfill-subscriptions';
    public $description = 'Backfill Mailjet subscriptions from legacy assessment details JSON.';

    private const CHUNK = 500;

    /** @var array Mailjet list id => registry row */
    protected $listsByMjId = [];

    protected $stats = [];

    public function handle($arguments)
    {
        $campaignKey = (string) ($arguments['campaign'] ?? 'abandoned');
        $dryRun      = !empty($arguments['dry']);
        $retro       = !empty($arguments['retro']);
        $limit       = (int) ($arguments['limit'] ?? 0);

        if (!empty($arguments['heal'])) {
            $this->healWorkflows($campaignKey, $dryRun);
            return;
        }

        $this->loadRegistry($campaignKey);

        if (empty($this->listsByMjId)) {
            $this->line('No Mailjet lists are registered. Configure them in WP Admin first.');
            return;
        }

        // Pre-flight: never guess a mapping. If history references a list that is
        // not registered, stop and say which — snapshotting a wrong list id would
        // bake the original defect into the new table.
        $unmapped = $this->findUnmappedLists();

        if (!empty($unmapped)) {
            $this->line('ABORTED. These Mailjet list ids appear in assessment history but are not registered:');

            foreach ($unmapped as $mjListId => $count) {
                $this->line(sprintf('   list %-12s %d assessment(s)', $mjListId, $count));
            }

            $this->line('Add them on the WP Admin > Mailjet screen (inactive is fine), then re-run.');
            return;
        }

        $legacy = $this->legacySettings();

        $this->stats = [
            'seen'        => 0,
            'created'     => 0,
            'existing'    => 0,
            'events'      => 0,
            'by_status'   => [],
            'by_list'     => [],
            'trusted'     => 0,
            'distrusted'  => 0,
            'never_asked' => 0,
        ];

        $query = AssessmentModel::whereNotNull(
            DB::raw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.subscribed_at'))")
        )->orderBy('assessment_id');

        if ($limit > 0) {
            $query->limit($limit);
            $this->processRows($query->get(), $campaignKey, $legacy, $dryRun, $retro);
        } else {
            $query->chunkById(self::CHUNK, function ($rows) use ($campaignKey, $legacy, $dryRun, $retro) {
                $this->processRows($rows, $campaignKey, $legacy, $dryRun, $retro);
            }, 'assessment_id');
        }

        // A first pass records repairs as `subscribed` so they can be inspected
        // before any historical Mailjet traffic is generated. The retro pass has
        // to be able to promote those already-recorded rows, not just newly
        // created ones — otherwise the two-step rollout the flag exists for
        // would be impossible.
        if ($retro) {
            $this->stats['promoted'] = $this->promoteRecorded($campaignKey, $dryRun);
        }

        $this->report($dryRun, $retro);
    }

    /**
     * Make previously-recorded repairs eligible for the sweep.
     *
     * Targets only rows this command itself wrote and left parked — identified
     * by the backfill marker on last_error — so it can never promote a row that
     * is legitimately still subscribed.
     */
    protected function promoteRecorded(string $campaignKey, bool $dryRun): int
    {
        $rows = MailjetSubscriptionModel::where('campaign_key', $campaignKey)
            ->where('status', 'subscribed')
            ->whereNull('unsubscribed_at')
            ->where('last_error', 'like', 'backfill:%')
            ->get();

        $promoted = 0;

        foreach ($rows as $row) {
            if ($dryRun) {
                $promoted++;
                continue;
            }

            $row->status             = empty($row->mj_workflow_id) ? 'no_workflow' : 'unsub_pending';
            $row->unsub_reason       = 'backfill';
            $row->unsub_requested_at = $row->unsub_requested_at ?: date('Y-m-d H:i:s');
            $row->modified_at        = date('Y-m-d H:i:s');
            $row->save();

            $promoted++;
        }

        return $promoted;
    }

    /**
     * Registry rows keyed by their Mailjet list id.
     */
    protected function loadRegistry(string $campaignKey): void
    {
        foreach (MailjetListModel::where('campaign_key', $campaignKey)->get() as $list) {
            $this->listsByMjId[(int) $list->mj_list_id] = $list;
        }
    }

    /**
     * The four legacy settings the old unsubscribe used to pick a workflow.
     */
    protected function legacySettings(): array
    {
        return [
            'primary_list'       => (int) get_settings_option('mytemp_settings.assessment_abandoned_list_id'),
            'primary_workflow'   => (int) get_settings_option('mytemp_settings.assessment_abandoned_workflow_id'),
            'secondary_list'     => (int) get_settings_option('mytemp_settings.assessment_abandoned_secondary_list_id'),
            'secondary_workflow' => (int) get_settings_option('mytemp_settings.assessment_abandoned_secondary_workflow_id'),
        ];
    }

    /**
     * Mailjet list ids in history that have no registry row.
     *
     * Includes 0, which is its own bug: when MAILJET_MINI_LIST_ID was unset the
     * subscribe path wrote `listId: 0`, so those rows have no recoverable list.
     */
    protected function findUnmappedLists(): array
    {
        $rows = AssessmentModel::selectRaw(
            "JSON_UNQUOTE(JSON_EXTRACT(details, '$.listId')) as mj_list_id, COUNT(*) as total"
        )
            ->whereNotNull(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.subscribed_at'))"))
            ->groupBy(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.listId'))"))
            ->get();

        $unmapped = [];

        foreach ($rows as $row) {
            $mjListId = (int) $row->mj_list_id;

            if (!isset($this->listsByMjId[$mjListId])) {
                $unmapped[$mjListId] = (int) $row->total;
            }
        }

        return $unmapped;
    }

    /**
     * Convert one chunk of assessments into ledger rows.
     */
    protected function processRows($rows, string $campaignKey, array $legacy, bool $dryRun, bool $retro): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $assessmentIds = $rows->pluck('assessment_id')->all();
        $userIds       = array_filter($rows->pluck('user_id')->all());

        // Batch lookups — never one query per row.
        $existing = MailjetSubscriptionModel::where('campaign_key', $campaignKey)
            ->whereIn('assessment_id', $assessmentIds)
            ->pluck('assessment_id')
            ->all();

        $existing = array_flip($existing);

        $contactIds = [];

        if (!empty($userIds)) {
            $contactIds = UserMetaModel::where('meta_key', '_mailjet_contact_id')
                ->whereIn('user_id', $userIds)
                ->pluck('meta_value', 'user_id')
                ->all();
        }

        foreach ($rows as $assessment) {
            $this->stats['seen']++;

            if (isset($existing[$assessment->assessment_id])) {
                $this->stats['existing']++;
                continue;
            }

            $details = $assessment->details;

            if (empty($details) || empty($details->subscribed_at)) {
                continue;
            }

            $mjListId = (int) ($details->listId ?? 0);
            $list     = $this->listsByMjId[$mjListId] ?? null;

            if (empty($list)) {
                continue;
            }

            $row = $this->buildRow($assessment, $details, $list, $legacy, $campaignKey, $contactIds, $retro);

            $this->stats['by_status'][$row['status']] = ($this->stats['by_status'][$row['status']] ?? 0) + 1;
            $this->stats['by_list'][$mjListId]        = ($this->stats['by_list'][$mjListId] ?? 0) + 1;

            if ($dryRun) {
                continue;
            }

            $subscriptionId = DB::table('mytemp_mailjet_subscriptions')->insertGetId($row);

            if (!$subscriptionId) {
                continue;
            }

            $this->stats['created']++;
            $this->stats['events'] += $this->backfillEvents($subscriptionId, $details);
        }
    }

    /**
     * Map one assessment's legacy details onto ledger columns.
     */
    protected function buildRow($assessment, $details, $list, array $legacy, string $campaignKey, array $contactIds, bool $retro): array
    {
        $followups = [];

        if (!empty($details->followups)) {
            $followups = array_values((array) $details->followups);
        }

        $clickCount = count($followups);
        $first      = $clickCount ? ($followups[0]->opened_at ?? null) : null;
        $last       = $clickCount ? ($followups[$clickCount - 1]->opened_at ?? null) : null;
        $lastLabel  = $clickCount ? ($followups[$clickCount - 1]->followup ?? null) : null;

        // The old report counted a conversion as details containing completed_at,
        // which was only ever written onto the last followup entry — and that
        // entry only exists if the person clicked. So this reproduces the
        // click-only definition exactly.
        $convertedAt = null;

        if ($clickCount > 0 && !empty($followups[$clickCount - 1]->completed_at)) {
            $convertedAt = $followups[$clickCount - 1]->completed_at;
        }

        $status         = 'subscribed';
        $unsubscribedAt = null;
        $requestedAt    = null;
        $error          = null;

        if (!empty($details->un_subscribedat)) {

            // Reproduce the old two-branch workflow guess for this list.
            $guessedWorkflow = ($mjListId = (int) $list->mj_list_id) === $legacy['secondary_list']
                ? $legacy['secondary_workflow']
                : $legacy['primary_workflow'];

            $actualWorkflow = (int) $list->mj_workflow_id;

            if ($actualWorkflow > 0 && $guessedWorkflow === $actualWorkflow) {
                // The guess happened to be right — believe the stamp.
                $status         = 'unsubscribed';
                $unsubscribedAt = $details->un_subscribedat;
                $requestedAt    = $details->un_subscribedat;
                $this->stats['trusted']++;
            } else {
                // The guess was wrong: this contact was removed from a workflow
                // it was never in, and is still receiving the sequence.
                $this->stats['distrusted']++;
                $requestedAt = $details->un_subscribedat;
                $error       = 'backfill: legacy unsubscribe targeted workflow '
                    . ($guessedWorkflow ?: 'none') . ' but this list uses '
                    . ($actualWorkflow ?: 'none');

                $status = $retro
                    ? ($actualWorkflow > 0 ? 'unsub_pending' : 'no_workflow')
                    : 'subscribed';
            }
        } elseif ('finished' === $assessment->assessment_status) {
            // Paid, but nobody ever asked to unsubscribe them.
            $this->stats['never_asked']++;
            $error       = 'backfill: assessment was paid but no unsubscribe was ever requested';
            $requestedAt = $retro ? date('Y-m-d H:i:s') : null;
            $status      = $retro ? 'unsub_pending' : 'subscribed';
        }

        return [
            'campaign_key'       => $campaignKey,
            'assessment_id'      => $assessment->assessment_id,
            'participant_id'     => (int) ($assessment->participant_id ?? 0),
            'user_id'            => (int) $assessment->user_id,
            'contact_id'         => (int) ($contactIds[$assessment->user_id] ?? 0),
            'rule_id'            => 0,
            'list_row_id'        => (int) $list->list_row_id,
            'mj_list_id'         => (int) $list->mj_list_id,
            'mj_workflow_id'     => $list->mj_workflow_id,
            'status'             => $status,
            'subscribed_at'      => $details->subscribed_at,
            'first_clicked_at'   => $first,
            'last_clicked_at'    => $last,
            'click_count'        => $clickCount,
            'last_followup'      => $lastLabel,
            'converted_at'       => $convertedAt,
            'payment_id'         => 0,
            'unsub_reason'       => $requestedAt ? 'backfill' : null,
            'unsub_requested_at' => $requestedAt,
            'unsubscribed_at'    => $unsubscribedAt,
            'unsub_attempts'     => 0,
            'last_error'         => $error,
            'created_at'         => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Turn the legacy followups array into event rows.
     */
    protected function backfillEvents(int $subscriptionId, $details): int
    {
        if (empty($details->followups)) {
            return 0;
        }

        $rows = [];

        foreach ((array) $details->followups as $followup) {
            if (empty($followup->opened_at)) {
                continue;
            }

            $rows[] = [
                'subscription_id' => $subscriptionId,
                'event_type'      => 'click',
                'followup'        => $followup->followup ?? null,
                'event_url'       => null,
                'occurred_at'     => $followup->opened_at,
                'created_at'      => date('Y-m-d H:i:s'),
            ];
        }

        if (empty($rows)) {
            return 0;
        }

        DB::table('mytemp_mailjet_subscription_events')->insert($rows);

        return count($rows);
    }

    /**
     * Adopt a workflow id that has since been filled in on the registry row.
     *
     * The ONE sanctioned place where the unsubscribe path is allowed to re-read
     * the registry — manual, explicit, and logged. Use it after setting the
     * missing workflow id for a list (the mini list, typically), to release the
     * subscribers stuck at no_workflow.
     */
    protected function healWorkflows(string $campaignKey, bool $dryRun): void
    {
        $this->loadRegistry($campaignKey);

        $rows = MailjetSubscriptionModel::where('campaign_key', $campaignKey)
            ->where('status', 'no_workflow')
            ->whereNull('unsubscribed_at')
            ->get();

        $healed = 0;

        foreach ($rows as $row) {
            $list = $this->listsByMjId[(int) $row->mj_list_id] ?? null;

            if (empty($list) || empty($list->mj_workflow_id)) {
                continue;
            }

            $this->line(sprintf(
                '   subscription %-8s list %-12s workflow %s -> %s',
                $row->subscription_id,
                $row->mj_list_id,
                $row->mj_workflow_id ?: 'none',
                $list->mj_workflow_id
            ));

            if ($dryRun) {
                $healed++;
                continue;
            }

            $row->mj_workflow_id = $list->mj_workflow_id;
            $row->status         = 'unsub_pending';
            $row->unsub_attempts = 0;
            $row->last_error     = 'heal: adopted workflow id set on the list after subscribing';
            $row->modified_at    = date('Y-m-d H:i:s');
            $row->save();

            $healed++;
        }

        $this->line(sprintf('%s %d subscription(s) with a newly available workflow.', $dryRun ? 'Would heal' : 'Healed', $healed));

        Logger::info('mailjet:backfill-subscriptions heal finished.', ['healed' => $healed, 'dry_run' => $dryRun]);
    }

    /**
     * Print the run summary.
     */
    protected function report(bool $dryRun, bool $retro): void
    {
        $this->line('');
        $this->line($dryRun ? '=== DRY RUN — nothing was written ===' : '=== Backfill complete ===');
        $this->line(sprintf('  assessments seen      : %d', $this->stats['seen']));
        $this->line(sprintf('  already in ledger     : %d', $this->stats['existing']));
        $this->line(sprintf('  rows %-17s: %d', $dryRun ? 'to create' : 'created', $dryRun ? array_sum($this->stats['by_status']) : $this->stats['created']));
        $this->line(sprintf('  click events          : %d', $this->stats['events']));
        $this->line('');
        $this->line('  by derived status:');

        foreach ($this->stats['by_status'] as $status => $count) {
            $this->line(sprintf('    %-16s %d', $status, $count));
        }

        $this->line('');
        $this->line('  by Mailjet list:');

        foreach ($this->stats['by_list'] as $mjListId => $count) {
            $name = isset($this->listsByMjId[$mjListId]) ? $this->listsByMjId[$mjListId]->name : '(unknown)';
            $this->line(sprintf('    %-12s %-32s %d', $mjListId, $name, $count));
        }

        $this->line('');
        $this->line(sprintf('  historical unsubscribes believed   : %d', $this->stats['trusted']));
        $this->line(sprintf('  historical unsubscribes NOT believed: %d  <-- wrong workflow was targeted', $this->stats['distrusted']));
        $this->line(sprintf('  paid but never asked to unsubscribe : %d', $this->stats['never_asked']));

        if ($retro) {
            $this->line(sprintf(
                '  %s for retry by the sweep         : %d',
                $dryRun ? 'would be promoted' : 'promoted',
                $this->stats['promoted'] ?? 0
            ));
        }

        if (!$retro && ($this->stats['distrusted'] > 0 || $this->stats['never_asked'] > 0)) {
            $this->line('');
            $this->line('  These were recorded as `subscribed` and will NOT be retried yet.');
            $this->line('  Re-run with retro=1 to make them eligible for mailjet:unsub-sweep.');
        }

        Logger::info('mailjet:backfill-subscriptions finished.', $this->stats + ['dry_run' => $dryRun, 'retro' => $retro]);
    }

    protected function line(string $message): void
    {
        echo $message . PHP_EOL;
    }
}
