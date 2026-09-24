<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registry of Mailjet lists, owned and created by the WordPress plugin.
 *
 * Each row pairs a Mailjet list with the workflow that sends its emails. That
 * pairing is snapshotted onto every subscription at subscribe time — the
 * unsubscribe path reads the snapshot, never this table.
 */
class MailjetListModel extends BaseModel
{
    protected $table = 'mytemp_mailjet_lists'; // NO prefix here!
    protected $primaryKey = 'list_row_id';
    public $timestamps = false;

    protected $fillable = [
        'campaign_key',
        'name',
        'mj_list_id',
        'mj_workflow_id',
        'is_active',
        'sort_order',
        'notes',
        'created_at',
        'modified_at',
    ];

    public function rules(): BelongsToMany
    {
        return $this->belongsToMany(
            MailjetRuleModel::class,
            'mytemp_mailjet_rule_lists',
            'list_row_id',
            'rule_id'
        )->withPivot(['sort_order', 'is_active']);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(MailjetSubscriptionModel::class, 'list_row_id', 'list_row_id');
    }
}
