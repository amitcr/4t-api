<?php
namespace App\Console;

use App\Core\CommandInterface;
use App\Core\Queue;
use App\Core\ChartImagesMissingException;
use App\Services\Http\GraphQLFailureLog;

class QueueWorkerCommand implements CommandInterface
{
    public $signature = 'queue:work';
    public $description = 'Process jobs from the queue instantly';

    public function handle($arguments)
    {
        $queue = new Queue();

        // Infinite loop for background processing
        while (true) {
            $job = $queue->fetchNext();

            if ($job) {
                // $job is a JobModel instance
                $payload = json_decode($job->payload, true);
                $jobClass = $job->job_class;

                // Shown as "Context" if a Scoring Engine request fails during this job.
                GraphQLFailureLog::setContext([
                    'Queue job'  => '#' . $job->id . ' ' . $jobClass,
                    'Assessment' => is_array($payload) ? ($payload['assessment_id'] ?? '') : '',
                    'Run by'     => 'queue:work',
                ]);

                try {
                    // Execute the job
                    (new $jobClass())->handle($payload);

                    // Mark job as completed
                    $queue->markCompleted($job);
                    echo "Job {$job->id} completed.\n";
                } catch (ChartImagesMissingException $e) {
                    // Not a failure: charts aren't ready. Hold and retry later
                    // (released early when the admin generates the chart).
                    $queue->markHeld($job);
                    echo "Job {$job->id} held: {$e->getMessage()}\n";
                } catch (\Throwable $e) {
                    // Mark job as failed
                    $queue->markFailed($job);
                    echo "Job {$job->id} failed: {$e->getMessage()}\n";
                } finally {
                    GraphQLFailureLog::setContext([]);
                }
            } else {
                // No job found, wait 0.5 second before polling again
                usleep(500000);
            }
        }
    }
}
