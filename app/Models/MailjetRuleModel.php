<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Admin-defined routing rule deciding which Mailjet list an assessment joins.
 *
 * Rules are evaluated in order and the first match wins, with the single
 * is_fallback row always evaluated last so nothing is ever unroutable.
 * Evaluation itself lives in App\Services\Mailjet\RuleMatcher.
 */
class MailjetRuleModel extends BaseModel
{
    protected $table = 'mytemp_mailjet_rules'; // NO prefix here!
    protected $primaryKey = 'rule_id';
    public $timestamps = false;

    protected $fillable = [
        'campaign_key',
        'name',
        'match_type',
        'match_column',
        'match_column_value',
        'match_coupon_ids',
        'sort_order',
        'is_fallback',
        'is_active',
        'balance_from',
        'created_at',
        'modified_at',
    ];

    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(
            MailjetListModel::class,
            'mytemp_mailjet_rule_lists',
            'rule_id',
            'list_row_id'
        )->withPivot(['sort_order', 'is_active']);
    }

    /**
     * Active rules for a campaign, in evaluation order.
     *
     * is_fallback ASC puts 0 before 1, which forces the catch-all rule last
     * whatever sort_order an admin gave it.
     */
    public function scopeForCampaign($query, string $campaignKey)
    {
        return $query->where('campaign_key', $campaignKey)
            ->where('is_active', 1)
            ->orderBy('is_fallback', 'ASC')
            ->orderBy('sort_order', 'ASC')
            ->orderBy('rule_id', 'ASC');
    }

    /**
     * The rule's coupon ids as a clean array of ints.
     */
    public function couponIds(): array
    {
        return array_values(array_unique(array_filter(array_map(
            'intval',
            explode(',', (string) $this->match_coupon_ids)
        ))));
    }
}
