<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;
use App\Core\Logger;
use App\Models\AssessmentModel;
use App\Models\ReportLinkModel;

/**
 * Report links never expire. Delete only the links whose assessment no longer exists
 * (duplicates removed by assessments:delete-duplicates, deleted accounts): they can never work again.
 */
class PruneReportLinks implements CommandInterface
{
    public $signature = 'reports:prune-links';
    public $description = 'Delete report links whose assessment no longer exists.';

    public function handle($arguments)
    {
        $linkTable       = (new ReportLinkModel())->getTable();
        $assessmentTable = (new AssessmentModel())->getTable();

        $deleted = ReportLinkModel::whereNotExists(function ($q) use ($linkTable, $assessmentTable) {
            $q->selectRaw('1')
                ->from($assessmentTable)
                ->whereColumn($assessmentTable . '.assessment_id', $linkTable . '.assessment_id');
        })->delete();

        Logger::info('Cron reports:prune-links deleted ' . (int) $deleted . ' link(s) of assessments that no longer exist');

        return true;
    }
}
