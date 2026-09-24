<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ledger of Mailjet campaign subscriptions. One row per (campaign, assessment).
 *
 * mj_list_id and mj_workflow_id are snapshots taken at subscribe time. Mailjet
 * offers no way to ask which workflows a contact belongs to, so the snapshot is
 * the only reliable way to remove a subscriber from the right workflow after an
 * admin has edited or deactivated the registry row they subscribed under.
 *
 * THE UNSUBSCRIBE PATH MUST READ THESE SNAPSHOT COLUMNS ONLY and never join
 * back to MailjetListModel to re-derive a workflow — re-deriving is what
 * removed contacts from the wrong workflow and left them receiving mail.
 *
 * Status machine:
 *   subscribing -> subscribed -> unsub_pending -> unsubscribed
 *        |                            |--------> unsub_failed (retried to a cap)
 *        `-> subscribe_failed         `--------> no_workflow   (terminal)
 */
class MailjetSubscriptionModel extends BaseModel
{
    protected $table = 'mytemp_mailjet_subscriptions'; // NO prefix here!
    protected $primaryKey = 'subscription_id';
    public $timestamps = false;

    /** Statuses that mean the contact is on a list and may still be mailed. */
    public const OPEN_STATUSES = ['subscribed', 'unsub_pending', 'unsub_failed'];

    /** Statuses excluded from campaign reporting — never reached a list. */
    public const NON_MEMBER_STATUSES = ['subscribing', 'subscribe_failed'];

    protected $fillable = [
        'campaign_key',
        'assessment_id',
        'participant_id',
        'user_id',
        'contact_id',
        'rule_id',
        'list_row_id',
        'mj_list_id',
        'mj_workflow_id',
        'status',
        'subscribed_at',
        'first_clicked_at',
        'last_clicked_at',
        'click_count',
        'last_followup',
        'converted_at',
        'payment_id',
        'unsub_reason',
        'unsub_requested_at',
        'last_enqueued_at',
        'last_attempt_at',
        'unsub_attempts',
        'workflow_removed_at',
        'list_unsub_at',
        'unsubscribed_at',
        'last_error',
        'created_at',
        'modified_at',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(AssessmentModel::class, 'assessment_id', 'assessment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id', 'ID');
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(MailjetListModel::class, 'list_row_id', 'list_row_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(MailjetRuleModel::class, 'rule_id', 'rule_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MailjetSubscriptionEventModel::class, 'subscription_id', 'subscription_id');
    }

    /**
     * Rows that were asked to unsubscribe but have not verifiably done so.
     *
     * no_workflow is deliberately excluded: with no workflow id snapshotted
     * there is nothing to retry, so it is terminal and surfaced to an admin
     * instead of being retried forever.
     */
    public function scopePendingUnsubscribe($query, string $campaignKey, int $maxAttempts)
    {
        return $query->where('campaign_key', $campaignKey)
            ->whereIn('status', ['unsub_pending', 'unsub_failed'])
            ->whereNull('unsubscribed_at')
            ->where('unsub_attempts', '<', $maxAttempts);
    }

    /** Whether this subscription still needs both Mailjet operations confirmed. */
    public function isSettled(): bool
    {
        return ! empty($this->unsubscribed_at);
    }
}
