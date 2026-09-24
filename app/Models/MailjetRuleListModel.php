<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pivot joining a routing rule to the Mailjet list(s) it routes to.
 *
 * Several active rows for one rule form a rotation pool; the split is balanced
 * from the subscription ledger, never from a counter column here.
 */
class MailjetRuleListModel extends BaseModel
{
    protected $table = 'mytemp_mailjet_rule_lists'; // NO prefix here!
    protected $primaryKey = 'rule_list_id';
    public $timestamps = false;

    protected $fillable = [
        'rule_id',
        'list_row_id',
        'sort_order',
        'is_active',
        'created_at',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(MailjetRuleModel::class, 'rule_id', 'rule_id');
    }

    public function list(): BelongsTo
    {
        return $this->belongsTo(MailjetListModel::class, 'list_row_id', 'list_row_id');
    }
}
