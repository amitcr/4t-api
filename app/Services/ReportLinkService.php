<?php
namespace App\Services;

use App\Models\AssessmentModel;
use App\Models\CouponModel;
use App\Models\CouponTrackingModel;
use App\Models\ReportLinkModel;
use App\Core\Mail\Mail;
use App\Core\Logger;

/**
 * Emailed report download links ("magic links").
 *
 * Each link is a random 32-byte token; only its SHA-256 hash is stored in mytemp_report_links.
 * A link works for LINK_DAYS days, any number of times. After that the download page offers
 * "Email me a new link", which sends a fresh link to the SAME recipient the expired link was sent to.
 *
 * WordPress creates links the same way (mytemp_create_report_link() in Plugin 1): keep the token
 * format, hashing, URL and column values identical in both places.
 */
class ReportLinkService
{
    public const LINK_DAYS          = 7;
    public const RENEW_COOLDOWN_MIN = 15;  // minimum minutes between two renewals of one link
    public const RENEW_DAILY_MAX    = 5;   // renewals per recipient + report per 24 hours
    public const KEEP_MONTHS        = 12;  // expired rows kept this long (so old emails can still renew)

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
                'expires_at'        => gmdate('Y-m-d H:i:s', strtotime('+' . self::LINK_DAYS . ' days')),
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

    public static function isExpired(ReportLinkModel $link): bool
    {
        return strtotime((string) $link->expires_at . ' UTC') < time();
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

    /**
     * Send a new link for an expired one, to the recipient the expired link was sent to.
     *
     * @return array{status:string,email:string} status: sent | recent | limit | failed
     */
    public static function renew(ReportLinkModel $link): array
    {
        $email = (string) $link->recipient_email;

        // A new link was sent for this one moments ago: don't send another.
        if (!empty($link->renewed_at) && strtotime((string) $link->renewed_at . ' UTC') > time() - self::RENEW_COOLDOWN_MIN * 60) {
            return ['status' => 'recent', 'email' => $email];
        }

        $renewedToday = ReportLinkModel::where('assessment_id', $link->assessment_id)
            ->where('report_type', $link->report_type)
            ->where('recipient_email', $email)
            ->where('source', 'renew')
            ->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 86400))
            ->count();
        if ($renewedToday >= self::RENEW_DAILY_MAX) {
            return ['status' => 'limit', 'email' => $email];
        }

        $assessment = AssessmentModel::find($link->assessment_id);
        if (empty($assessment)) {
            return ['status' => 'failed', 'email' => $email];
        }

        $newLink = self::createLink((int) $link->assessment_id, (string) $link->report_type, $email, (string) $link->recipient_role, $link->recipient_user_id ? (int) $link->recipient_user_id : null, 'renew');
        if (empty($newLink)) {
            return ['status' => 'failed', 'email' => $email];
        }
        $url = $newLink['url'];

        ReportLinkModel::where('link_id', $link->link_id)->update([
            'replaced_by' => $newLink['link_id'],
            'renewed_at'  => gmdate('Y-m-d H:i:s'),
        ]);

        $sent = Mail::send($email, 'Your new MyTemperament report link', 'report-link-renewed', [
            'participantName' => ucfirst((string) get_assessment_participant_name($assessment)),
            'reportLabel'     => ($link->report_type === ReportFileService::TYPE_MANAGER) ? 'Manager Report' : 'Personal Report',
            'downloadUrl'     => $url,
            'linkDays'        => self::LINK_DAYS,
        ]);

        Logger::info('Report link renewed for assessment ' . $link->assessment_id . ' (' . $link->report_type . ', link ' . $link->link_id . ')');

        return ['status' => $sent ? 'sent' : 'failed', 'email' => $email];
    }

    /**
     * a***@example.com
     */
    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2 || $parts[0] === '') {
            return '';
        }
        return mb_substr($parts[0], 0, 1) . str_repeat('*', max(3, mb_strlen($parts[0]) - 1)) . '@' . $parts[1];
    }
}
