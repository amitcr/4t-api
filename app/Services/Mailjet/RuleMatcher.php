<?php
namespace App\Services\Mailjet;

use App\Core\Logger;

/**
 * Decides which routing rule an assessment matches.
 *
 * Deliberately pure: it performs no queries and no HTTP, taking already-loaded
 * rules and coupons and returning the winning rule. That keeps the decision
 * unit-testable in isolation, and keeps coupon loading batched in the caller
 * rather than turning into an N+1 inside the loop.
 *
 * Rules are evaluated in the order given and the FIRST MATCH WINS. The caller
 * is responsible for supplying them in evaluation order (see
 * MailjetRuleModel::scopeForCampaign, which forces the fallback last).
 */
class RuleMatcher
{
    /**
     * Coupon columns a 'coupon_flag' rule may match on.
     *
     * SECURITY: a rule's match_column names a database column. Although this
     * class only ever reads the value off an already-loaded model — so a bad
     * value cannot reach SQL from here — anything off this list is refused and
     * logged rather than trusted.
     *
     * This list is intentionally duplicated in the WordPress plugin, in
     * mytemp_mailjet_matchable_coupon_columns()
     * (wp-temperament-assessment/includes/mailjet/mailjet-list-functions.php).
     * CHANGE ONE, CHANGE THE OTHER.
     */
    public const MATCHABLE_COLUMNS = [
        'mini_report',
        'hold_report',
        'manager_report',
        'is_locked',
        'marketing_code',
        'is_promotional',
        'allow_multiuse',
        'upgrade_code',
        'invite_users',
        'report_type',
        'coupon_type',
    ];

    /**
     * Return the first rule matching the given assessment context.
     *
     * @param iterable $rules   Rules in evaluation order.
     * @param array    $coupons Coupon models attached to the assessment.
     * @return object|null The winning rule, or null when nothing matched.
     */
    public function match($rules, array $coupons)
    {
        foreach ($rules as $rule) {
            if ($this->matchesRule($rule, $coupons)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Whether a single rule matches.
     *
     * @param object $rule
     * @param array  $coupons
     * @return bool
     */
    public function matchesRule($rule, array $coupons): bool
    {
        switch ($rule->match_type) {

            case 'any':
                return true;

            case 'no_coupon':
                return empty($coupons);

            case 'coupon_codes':
                return $this->matchesCouponIds($rule, $coupons);

            case 'coupon_flag':
                return $this->matchesCouponFlag($rule, $coupons);

            default:
                Logger::warning('Mailjet rule has an unknown match_type; skipping.', [
                    'rule_id'    => $rule->rule_id ?? null,
                    'match_type' => $rule->match_type ?? null,
                ]);

                return false;
        }
    }

    /**
     * Match when any of the assessment's coupons is in the rule's id list.
     *
     * Ids rather than codes: a renamed coupon code would otherwise silently
     * stop matching, and the first symptom would be people receiving the wrong
     * follow-up emails.
     *
     * @param object $rule
     * @param array  $coupons
     * @return bool
     */
    private function matchesCouponIds($rule, array $coupons): bool
    {
        $wanted = method_exists($rule, 'couponIds')
            ? $rule->couponIds()
            : array_values(array_filter(array_map('intval', explode(',', (string) $rule->match_coupon_ids))));

        if (empty($wanted) || empty($coupons)) {
            return false;
        }

        foreach ($coupons as $coupon) {
            if (in_array((int) $coupon->coupon_id, $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match when ANY of the assessment's coupons carries the flag.
     *
     * Checking every coupon is deliberate. The code this replaces broke out of
     * its loop after the first coupon whether or not it matched, so a
     * mini-report coupon sitting in second position was never seen.
     *
     * Compared as strings so one branch handles both tinyint flags
     * (mini_report = 1) and enum columns (report_type = 'Mini').
     *
     * @param object $rule
     * @param array  $coupons
     * @return bool
     */
    private function matchesCouponFlag($rule, array $coupons): bool
    {
        $column = (string) $rule->match_column;

        if (! self::isMatchableColumn($column)) {
            Logger::warning('Mailjet rule references a non-matchable coupon column; skipping rule.', [
                'rule_id'      => $rule->rule_id ?? null,
                'match_column' => $column,
            ]);

            return false;
        }

        if (empty($coupons)) {
            return false;
        }

        $expected = (string) $rule->match_column_value;

        foreach ($coupons as $coupon) {
            if (! isset($coupon->{$column})) {
                continue;
            }

            if (0 === strcasecmp((string) $coupon->{$column}, $expected)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a column may be used by a coupon_flag rule.
     *
     * @param string $column
     * @return bool
     */
    public static function isMatchableColumn(string $column): bool
    {
        return in_array($column, self::MATCHABLE_COLUMNS, true);
    }
}
