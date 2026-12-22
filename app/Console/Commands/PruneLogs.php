<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;
use App\Core\Config;
use App\Core\Logger;
use App\Services\Http\GraphQLFailureLog;

/**
 * Deletes old log files, so the log folders don't grow forever:
 *   - assessment logs:      {WP root}/logs/{assessment_id}_assessment_log.log
 *   - GraphQL failure logs: {WP root}/logs/graphql/graphql-failures-YYYY-MM-DD.log (GRAPHQL_FAILURE_LOG_DIR)
 *   - API logs:             api/logs/info|warning|error-YYYY-MM-DD.log
 *   - cron output:          api/logs/cron-YYYY-MM-DD.log (when the crontab writes one file per day)
 *
 * A file is deleted when it has not changed for LOG_RETENTION_DAYS (default 30). Age is the last
 * change, not the creation: an assessment log gets new lines while its assessment is active, so it
 * is kept until 30 days after its last entry. Only these exact name patterns are touched; other
 * files and subfolders are never deleted.
 *
 * Usage: php artisan logs:prune             delete
 *        php artisan logs:prune dry-run=1   list what would be deleted, delete nothing
 */
class PruneLogs implements CommandInterface
{
    public $signature = 'logs:prune';
    public $description = 'Delete log files that have not changed for LOG_RETENTION_DAYS (default 30). Option: dry-run=1.';

    public function handle($arguments)
    {
        $dryRun = ($arguments['dry-run'] ?? '') === '1';
        $days   = (int) Config::get('app.log_retention_days');
        if ($days < 1) {
            $days = 30;
        }
        $cutoff = time() - $days * 86400;

        $summary = [];
        foreach ($this->targets() as $label => [$dir, $pattern]) {
            [$count, $bytes] = $this->prune($dir, $pattern, $cutoff, $dryRun);
            $summary[] = $label . ': ' . $count . ' file(s), ' . $this->size($bytes);
        }

        $line = 'Cron logs:prune ' . ($dryRun ? '(dry run, nothing deleted) ' : '') . 'older than ' . $days . ' days. ' . implode('; ', $summary);
        echo $line . "\n";
        if (!$dryRun) {
            Logger::info($line);
        }

        return true;
    }

    /** @return array<string, array{0:string, 1:string}> Label => [folder, file name pattern]. */
    private function targets(): array
    {
        $apiLogs = dirname(__DIR__, 3) . '/logs';

        return [
            'assessment logs' => [PROJECT_ROOT . '/logs', '/^[A-Za-z0-9-]*_assessment_log\.log$/'],
            'GraphQL logs'    => [GraphQLFailureLog::log_dir(), '/^graphql-failures-\d{4}-\d{2}-\d{2}\.log$/'],
            'API logs'        => [$apiLogs, '/^(info|warning|error)-\d{4}-\d{2}-\d{2}\.log$/'],
            'cron logs'       => [$apiLogs, '/^cron-\d{4}-\d{2}-\d{2}\.log$/'],
        ];
    }

    /** @return array{0:int, 1:int} Files deleted (or found, on a dry run) and their total size. */
    private function prune(string $dir, string $pattern, int $cutoff, bool $dryRun): array
    {
        $count = 0;
        $bytes = 0;

        if (!is_dir($dir)) {
            return [0, 0];
        }

        try {
            $files = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
        } catch (\Throwable $e) {
            Logger::warning('logs:prune cannot read ' . $dir . ': ' . $e->getMessage());
            return [0, 0];
        }

        foreach ($files as $file) {
            if (!$file->isFile() || $file->isLink() || !preg_match($pattern, $file->getFilename())) {
                continue;
            }
            if ($file->getMTime() >= $cutoff) {
                continue;
            }

            $size = (int) $file->getSize();
            if ($dryRun) {
                echo '  would delete ' . $file->getPathname() . "\n";
            } elseif (!@unlink($file->getPathname())) {
                Logger::warning('logs:prune could not delete ' . $file->getPathname());
                continue;
            }
            $count++;
            $bytes += $size;
        }

        return [$count, $bytes];
    }

    private function size(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1024, 1) . ' KB';
    }
}
