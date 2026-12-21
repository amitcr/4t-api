<?php
namespace App\Services;

use App\Models\CouponModel;
use App\Models\CouponTrackingModel;
use App\Models\ReportLinkModel;
use App\Core\Logger;

/**
 * Report links ("magic links") for emails and dashboards.
 *
 * Each link is a random 32-byte token; only its SHA-256 hash is stored in mytemp_assessment_links.
 * A link never expires and works any number of times; it shows the report released at click time
 * and stops working only when the assessment or its report is gone.
 *
 * WordPress creates links the same way (mytemp_create_report_link() in Plugin 1): keep the token
 * format, hashing, URL and column values identical in both places.
 */
class ReportLinkService
{
    public const ROLES = ['participant', 'affiliate', 'company', 'manager', 'recipient', 'admin'];

    /**
     * Create a link and return its URL ('' on failure).
     */
    public static function create(int $assessmentId, string $reportType, string $email, string $role, ?int $userId = null, string $source = 'email'): string
    {
        $link = self::createLink($assessmentId, $reportType, $email, $role, $userId, $source);
        return $link ? $link['url'] : '';
    }

    /**
     * Create a link. Returns ['url' => ..., 'link_id' => ...] or null.
     */
    public static function createLink(int $assessmentId, string $reportType, string $email, string $role, ?int $userId = null, string $source = 'email'): ?array
    {
        $email = strtolower(trim($email));
        if ($assessmentId <= 0 || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $reportType = ($reportType === ReportFileService::TYPE_MANAGER) ? ReportFileService::TYPE_MANAGER : ReportFileService::TYPE_PERSONAL;
        $role       = in_array($role, self::ROLES, true) ? $role : 'recipient';

        $token = bin2hex(random_bytes(32));
        $now   = gmdate('Y-m-d H:i:s');

        try {
            $row = ReportLinkModel::create([
                'token_hash'        => hash('sha256', $token),
                'assessment_id'     => $assessmentId,
                'report_type'       => $reportType,
                'recipient_email'   => $email,
                'recipient_user_id' => $userId ?: null,
                'recipient_role'    => $role,
                'source'            => $source,
                'use_count'         => 0,
                'created_at'        => $now,
            ]);
        } catch (\Throwable $e) {
            Logger::info('Report link not created for assessment ' . $assessmentId . ': ' . $e->getMessage());
            return null;
        }

        return ['url' => self::url($token), 'link_id' => (int) $row->link_id];
    }

    /**
     * Create a link for each address in a comma-separated list. Returns [email => url].
     */
    public static function createForList(int $assessmentId, string $reportType, string $emails, string $role): array
    {
        $links = [];
        foreach (array_filter(array_map('trim', explode(',', $emails))) as $email) {
            $url = self::create($assessmentId, $reportType, $email, $role);
            if ($url !== '') {
                $links[$email] = $url;
            }
        }
        return $links;
    }

    public static function url(string $token): string
    {
        // Neutral address: the root .htaccess maps /report/{token} to the API (api/public/report.php).
        return rtrim((string) get_settings_option('home'), '/') . '/report/' . $token;
    }

    /**
     * The link row for a token, or null. Tokens are 64 hex characters.
     */
    public static function find(string $token): ?ReportLinkModel
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return ReportLinkModel::where('token_hash', hash('sha256', $token))->first();
    }

    public static function markUsed(ReportLinkModel $link): void
    {
        ReportLinkModel::where('link_id', $link->link_id)->update([
            'last_used_at' => gmdate('Y-m-d H:i:s'),
            'use_count'    => (int) $link->use_count + 1,
        ]);
    }

    /**
     * Whether a participant's report is held (hold-report code, not released yet).
     * Same rule as affcp_validate_assessment_hold_status() in Plugin 2: the first coupon tracking row
     * (by id) belongs to a code with hold_report = 1 and details->hold_released is not set.
     */
    public static function isHeldForParticipant($assessment): bool
    {
        $tracking = CouponTrackingModel::where('assessment_id', $assessment->assessment_id)->orderBy('id', 'ASC')->first();
        if (empty($tracking)) {
            return false;
        }
        $coupon = CouponModel::find($tracking->coupon_id);
        if (empty($coupon) || (int) $coupon->hold_report !== 1) {
            return false;
        }
        $details = $assessment->details;
        return empty($details) || !isset($details->hold_released);
    }
}
