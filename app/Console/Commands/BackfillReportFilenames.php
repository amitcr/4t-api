<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;
use App\Core\Logger;
use App\Models\AssessmentModel;
use App\Models\AssessmentReviewModel;
use App\Services\Api\ParticipantSessionsService;
use App\Services\ReportFileService;

/**
 * One-time: rename existing report PDFs to the new format and store their names.
 *
 *   {id}-{First}-{Last}-{date}[-Manager-Report][-v{n}].pdf
 *   →  {id}-{Pattern-Title}-{First}-{Last}-{date}[-Manager-Report][-v{n}].pdf
 *
 * For each finished assessment whose pdf_filename is still empty: the original personal and manager
 * reports (names stored on the assessment) and every validated version (names stored on the review
 * row). The pattern title comes from the scoring engine snapshot (coach pattern for validated
 * versions). Without a title the file keeps its name, and that name is stored.
 *
 * Dry run by default. Every rename is written to logs/report-rename-{time}.csv (old → new), so a
 * rename can be undone. Safe to run again: done assessments are skipped.
 *
 *   php artisan reports:backfill-filenames                 dry run, all
 *   php artisan reports:backfill-filenames limit=200       dry run, first 200
 *   php artisan reports:backfill-filenames id=1234         one assessment
 *   php artisan reports:backfill-filenames apply=1         rename + store
 */
class BackfillReportFilenames implements CommandInterface
{
    public $signature = 'reports:backfill-filenames';
    public $description = 'One-time: rename report PDFs to {id}-{Pattern}-{Name}-{date}.pdf and store the names (dry run unless apply=1).';

    private bool $apply = false;
    private $csv = null;
    private array $counts = ['renamed' => 0, 'stored' => 0, 'missing' => 0, 'no_title' => 0, 'conflict' => 0, 'failed' => 0];

    public function handle($arguments)
    {
        // Options come as key=value ("--key=value" works too).
        $opts = [];
        foreach ((array) $arguments as $k => $v) {
            $opts[ltrim((string) $k, '-')] = $v;
        }
        $arguments = $opts;

        $this->apply = ($arguments['apply'] ?? '') === '1';
        $limit       = (int) ($arguments['limit'] ?? 0);
        $onlyId      = (int) ($arguments['id'] ?? 0);

        $mode = $this->apply ? 'APPLY' : 'DRY RUN';
        $this->out("reports:backfill-filenames ({$mode})");
        Logger::info("reports:backfill-filenames started ({$mode})");

        if ($this->apply) {
            $logDir = PROJECT_ROOT . '/api/logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0775, true);
            }
            $csvPath   = $logDir . '/report-rename-' . date('Ymd-His') . '.csv';
            $this->csv = fopen($csvPath, 'w');
            fputcsv($this->csv, ['assessment_id', 'report', 'version', 'folder', 'old_name', 'new_name', 'result'], ',', '"', '');
            $this->out("Rename log: {$csvPath}");
        }

        $query = AssessmentModel::with('user')
            ->where('pdf_status', 1)
            ->where(function ($q) {
                $q->whereNull('pdf_filename')->orWhere('pdf_filename', '');
            })
            ->orderBy('assessment_id');
        if ($onlyId > 0) {
            $query = AssessmentModel::with('user')->where('assessment_id', $onlyId);
        }

        $sessions  = new ParticipantSessionsService();
        $processed = 0;

        foreach ($query->cursor() as $assessment) {
            if ($limit > 0 && $processed >= $limit) {
                break;
            }
            $processed++;

            try {
                $this->processAssessment($assessment, $sessions);
            } catch (\Throwable $e) {
                $this->counts['failed']++;
                $this->out("#{$assessment->assessment_id} failed: " . $e->getMessage());
                Logger::info('reports:backfill-filenames failed for ' . $assessment->assessment_id . ': ' . $e->getMessage());
            }
        }

        if ($this->csv) {
            fclose($this->csv);
        }

        $summary = "Assessments: {$processed}. Renamed: {$this->counts['renamed']}, stored as is: {$this->counts['stored']}, no pattern title: {$this->counts['no_title']}, missing file: {$this->counts['missing']}, name taken: {$this->counts['conflict']}, failed: {$this->counts['failed']}.";
        $this->out($summary);
        Logger::info('reports:backfill-filenames ' . $mode . ' done. ' . $summary);

        return true;
    }

    private function processAssessment($assessment, ParticipantSessionsService $sessions): void
    {
        $id      = (int) $assessment->assessment_id;
        $reviews = AssessmentReviewModel::where('assessment_id', $id)->orderBy('id')->get();

        // Work out what exists before asking the scoring engine.
        $personal = ReportFileService::findOriginal($assessment, ReportFileService::TYPE_PERSONAL);
        $manager  = ReportFileService::findOriginal($assessment, ReportFileService::TYPE_MANAGER);
        $versions = [];
        foreach ($reviews as $review) {
            $versions[] = [
                'review'   => $review,
                'personal' => ReportFileService::findVersion($assessment, $review, ReportFileService::TYPE_PERSONAL),
                'manager'  => ReportFileService::findVersion($assessment, $review, ReportFileService::TYPE_MANAGER),
            ];
        }

        if ($personal === '') {
            $this->counts['missing']++;
            $this->out("#{$id} personal report not found on disk; skipped.");
            return;
        }

        $results = null;
        $snapshot = !empty($assessment->session_id) ? $sessions->getPDFReportSnapshot($assessment->session_id) : null;
        if (!empty($snapshot)) {
            $results = $snapshot->selfAssessmentResults->data[0] ?? null;
        }

        // Original reports → assessments columns.
        $originalTitle = ReportFileService::patternTitle($results, false);
        $newPersonal   = $this->rename($id, 'personal', null, false, $personal, ReportFileService::buildName($assessment, $originalTitle, null, false), $originalTitle);
        $newManager    = ($manager !== '')
            ? $this->rename($id, 'manager', null, false, $manager, ReportFileService::buildName($assessment, $originalTitle, null, true), $originalTitle)
            : null;

        // Validated versions → review columns.
        foreach ($versions as $v) {
            $review  = $v['review'];
            $version = !empty($review->version) ? (int) $review->version : null;
            if (empty($version)) {
                continue;
            }
            $title   = ReportFileService::patternTitle($results, true, $review->coach_override_id);
            $updates = [];
            if ($v['personal'] !== '') {
                $updates['pdf_filename'] = $this->rename($id, 'personal', $version, true, $v['personal'], ReportFileService::buildName($assessment, $title, $version, false), $title);
            }
            if ($v['manager'] !== '') {
                $updates['manager_pdf_filename'] = $this->rename($id, 'manager', $version, true, $v['manager'], ReportFileService::buildName($assessment, $title, $version, true), $title);
            }
            if ($this->apply && !empty($updates)) {
                AssessmentReviewModel::where('id', $review->id)->update($updates);
            }
        }

        if ($this->apply) {
            $columns = ['pdf_filename' => $newPersonal];
            if ($newManager !== null) {
                $columns['manager_pdf_filename'] = $newManager;
            }
            AssessmentModel::where('assessment_id', $id)->update($columns);
        }
    }

    /**
     * Rename one file (when a pattern title is known and the name changes). Returns the name to store.
     */
    private function rename(int $id, string $report, ?int $version, bool $override, string $current, string $target, string $title): string
    {
        $dir    = ReportFileService::pdfDir($override);
        $folder = $override ? 'override/pdf' : 'pdf';

        if ($title === '') {
            $this->counts['no_title']++;
            $this->log($id, $report, $version, $folder, $current, $current, 'no pattern title, kept');
            return $current;
        }
        if ($current === $target) {
            $this->counts['stored']++;
            $this->log($id, $report, $version, $folder, $current, $current, 'already new name');
            return $current;
        }
        if (is_file($dir . $target)) {
            $this->counts['conflict']++;
            $this->log($id, $report, $version, $folder, $current, $target, 'target exists, kept old');
            return $current;
        }

        if (!$this->apply) {
            $this->counts['renamed']++;
            $this->out("#{$id} {$folder}: {$current} → {$target}");
            return $target;
        }

        if (@rename($dir . $current, $dir . $target)) {
            $this->counts['renamed']++;
            $this->log($id, $report, $version, $folder, $current, $target, 'renamed');
            return $target;
        }

        $this->counts['failed']++;
        $this->log($id, $report, $version, $folder, $current, $target, 'rename failed, kept old');
        return $current;
    }

    private function log(int $id, string $report, ?int $version, string $folder, string $old, string $new, string $result): void
    {
        if ($this->csv) {
            fputcsv($this->csv, [$id, $report, $version ?? '', $folder, $old, $new, $result], ',', '"', '');
        } elseif ($result !== 'already new name') {
            $this->out("#{$id} {$folder}: {$old} ({$result})");
        }
    }

    private function out(string $line): void
    {
        echo $line . PHP_EOL;
    }
}
