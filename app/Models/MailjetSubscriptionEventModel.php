<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-event log for a Mailjet subscription — currently follow-up link clicks,
 * which used to live in the `followups` array inside the assessment details
 * JSON blob.
 */
class MailjetSubscriptionEventModel extends BaseModel
{
    protected $table = 'mytemp_mailjet_subscription_events'; // NO prefix here!
    protected $primaryKey = 'event_id';
    public $timestamps = false;

    protected $fillable = [
        'subscription_id',
        'event_type',
        'followup',
        'event_url',
        'occurred_at',
        'created_at',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(MailjetSubscriptionModel::class, 'subscription_id', 'subscription_id');
    }
}
