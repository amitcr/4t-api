<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;
use App\Core\Logger;
use App\Models\ReportLinkModel;
use App\Services\ReportLinkService;

/**
 * Delete emailed report links that expired more than ReportLinkService::KEEP_MONTHS months ago.
 * Until then, an old email can still ask for a new link.
 */
class PruneReportLinks implements CommandInterface
{
    public $signature = 'reports:prune-links';
    public $description = 'Delete report download links that expired more than 12 months ago.';

    public function handle($arguments)
    {
        $cutoff  = gmdate('Y-m-d H:i:s', strtotime('-' . ReportLinkService::KEEP_MONTHS . ' months'));
        $deleted = ReportLinkModel::where('expires_at', '<', $cutoff)->delete();

        Logger::info('Cron reports:prune-links deleted ' . (int) $deleted . ' link(s) that expired before ' . $cutoff);

        return true;
    }
}
