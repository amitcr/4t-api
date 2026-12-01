<?php
namespace App\Controllers;

use App\Models\AssessmentModel;
use App\Services\ReportFileService;
use App\Services\ReportLinkService;

/**
 * Report links. No login: the token in the link is the access check. Links never expire.
 *
 * GET /api/v1/reports/download?t={token}  valid link → the PDF, shown in the browser (inline)
 *
 * Emails and dashboards use the neutral address /report/{token}; the root .htaccess rewrites it to
 * api/public/report.php, which points the router here. The browser's own PDF viewer shows the
 * report and offers its download button.
 *
 * Dashboard REPORT buttons (Plugin 1, mytemp_handle_report_download()) check the login, then open a
 * link of this kind. wp-admin buttons still download through WordPress.
 */
class ReportDownloadController
{
    public function download($request)
    {
        $token = (string) ($request->query['t'] ?? '');
        $link  = ReportLinkService::find($token);

        if (empty($link)) {
            $this->page('Link not valid', 'This report link is not valid. Please log in to see your report.', ['login' => true], 404);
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

    /**
     * Send a PDF for the browser to show (inline). Its file name (used when the viewer saves it) is
     * the stored report name; the file's location on the server is never sent.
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
        header('Content-Disposition: inline; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        readfile($path);
        exit;
    }

    /**
     * Render a small HTML page and stop.
     *
     * @param array $actions login => bool (shows the "Log in" button)
     */
    private function page(string $title, string $message, array $actions = [], int $status = 200): void
    {
        $home     = rtrim((string) get_settings_option('home'), '/');
        $loginUrl = $home . '/?mytemp_report_access=1';
        $logo     = (string) get_app_option('app_logo');
        $siteName = (string) get_settings_option('blogname');

        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');

        include PROJECT_ROOT . '/api/resources/views/report-link-page.php';
        exit;
    }
}
