<?php
namespace App\Controllers;

use App\Models\AssessmentModel;
use App\Services\ReportFileService;
use App\Services\ReportLinkService;
use App\Core\Logger;

/**
 * Emailed report links. No login: the token in the link is the access check.
 *
 * GET  /api/v1/reports/download?t={token}  valid link → the PDF; expired → "Email me a new link" page
 * POST /api/v1/reports/renew  (t)          sends a new link to the recipient of the expired one
 *
 * Emails and pages use the neutral addresses /report/{token} and /report/renew; the root .htaccess
 * rewrites them to api/public/report.php, which points the router here.
 *
 * Logged-in downloads (dashboards, wp-admin) go through WordPress instead: mytemp_download_report.
 */
class ReportDownloadController
{
    public function download($request)
    {
        $token = (string) ($request->query['t'] ?? '');
        $link  = ReportLinkService::find($token);

        if (empty($link)) {
            $this->page('Link not valid', 'This report link is not valid. Please log in to download your report.', ['login' => true], 404);
        }

        if (ReportLinkService::isExpired($link)) {
            $this->page('This link has expired', 'Report links work for ' . ReportLinkService::LINK_DAYS . ' days. We can email a new link to ' . ReportLinkService::maskEmail((string) $link->recipient_email) . ', the address this link was sent to.', ['renew' => $token, 'login' => true], 410);
        }

        $assessment = AssessmentModel::find($link->assessment_id);
        if (empty($assessment) || $assessment->assessment_status !== 'finished') {
            $this->page('Report not available', 'This report is no longer available. Please log in to see your reports.', ['login' => true], 404);
        }

        if ($link->recipient_role === 'participant' && ReportLinkService::isHeldForParticipant($assessment)) {
            $this->page('Report not available yet', 'Your assessment is complete and the results have been provided to the person who asked you to take it. Please contact them if you have any questions.', [], 403);
        }

        $path = ReportFileService::releasedPath($assessment, (string) $link->report_type);
        if ($path === '' || !is_file($path)) {
            $this->page('Report not ready', 'This report is not ready yet. Please try again in a few minutes.', ['login' => true], 404);
        }

        ReportLinkService::markUsed($link);
        $this->sendFile($path);
    }

    public function renew($request)
    {
        $token = (string) ($request->body['t'] ?? '');
        $link  = ReportLinkService::find($token);

        if (empty($link)) {
            $this->page('Link not valid', 'This report link is not valid. Please log in to download your report.', ['login' => true], 404);
        }

        // Still valid: no new link needed.
        if (!ReportLinkService::isExpired($link)) {
            $this->page('Your link still works', 'This link has not expired yet.', ['download' => ReportLinkService::url($token)]);
        }

        $result = ReportLinkService::renew($link);
        $masked = ReportLinkService::maskEmail($result['email']);

        switch ($result['status']) {
            case 'sent':
                $this->page('New link sent', 'We have emailed a new report link to ' . $masked . '. It works for ' . ReportLinkService::LINK_DAYS . ' days.');
            case 'recent':
                $this->page('New link already sent', 'A new report link was emailed to ' . $masked . ' a few minutes ago. Please check your inbox and spam folder.');
            case 'limit':
                $this->page('Too many requests', 'Several new links were already sent to ' . $masked . ' today. Please use the latest email, or log in to download your report.', ['login' => true], 429);
            default:
                Logger::info('Report link renewal failed for link ' . $link->link_id);
                $this->page('Something went wrong', 'We could not send a new link right now. Please try again later, or log in to download your report.', ['login' => true], 500);
        }
    }

    /**
     * Stream a PDF as a download. Its file name is the stored report name.
     */
    private function sendFile(string $path): void
    {
        $name  = basename($path);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code(200);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        readfile($path);
        exit;
    }

    /**
     * Render a small HTML page and stop.
     *
     * @param array $actions renew => token (shows the "Email me a new link" button),
     *                       download => url, login => bool
     */
    private function page(string $title, string $message, array $actions = [], int $status = 200): void
    {
        $home     = rtrim((string) get_settings_option('home'), '/');
        $loginUrl = $home . '/?mytemp_report_access=1';
        $renewUrl = $home . '/report/renew';
        $logo     = (string) get_app_option('app_logo');
        $siteName = (string) get_settings_option('blogname');

        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        include PROJECT_ROOT . '/api/resources/views/report-link-page.php';
        exit;
    }
}
