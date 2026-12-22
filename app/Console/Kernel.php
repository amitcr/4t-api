<?php
namespace App\Console;

use App\Core\CronKernel;
use App\Core\Schedule;
// use App\Console\Commands\ClearTempUsers;
use App\Console\Commands\SendReminderEmails;
use App\Console\Commands\ValidateCoupons;
use App\Console\Commands\CouponExpiryReminderEmail;
use App\Console\Commands\CouponAutoRecharge;
use App\Console\Commands\UpcomingAutoRechargeReminder;
use App\Console\Commands\AbandonedAssessmentFollowUp;
use App\Console\Commands\ExportAssessmentStats;
use App\Console\Commands\GenerateAssessmentReport;
use App\Console\Commands\DeleteDuplicateAssessments;
use App\Console\Commands\ResyncCouponUsageCount;
use App\Console\Commands\ReconcileCredits;
use App\Console\Commands\MiniUsageReminder;
use App\Console\Commands\PurgeOrphanReferrals;
use App\Console\Commands\SyncPayPalPayouts;
use App\Console\Commands\ReleaseCommissions;
use App\Console\Commands\BackfillRefunds;
use App\Console\Commands\PruneReportLinks;
use App\Console\Commands\PruneLogs;
use App\Console\Commands\BackfillReportFilenames;
use App\Console\QueueWorkerCommand;

class Kernel extends CronKernel
{
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command(ClearTempUsers::class)->daily();
        // $schedule->command(SendReminderEmails::class)->everyMinute();
        // $schedule->command(ValidateCoupons::class)->dailyAt('00:00')->timezone('UTC');

        // $schedule->command('emails:send-reminders')->everyMinute();

        // Active Commands
        $schedule->command('emails:coupon-expire-reminder')->dailyAt('16:00')->timezone('UTC');
        $schedule->command('emails:auto-recharge-reminder')->everyMinute();

        $schedule->command('coupons:coupon-auto-recharge')->everyMinute();
        $schedule->command('coupons:expire-status')->dailyAt('06:00')->timezone('UTC');

        $schedule->command('assessments:abandoned-followup')->everyFiveMinutes();
        $schedule->command('assessments:generate-report')->everyMinute();
        $schedule->command('assessments:delete-duplicates')->dailyAt('06:00')->timezone('UTC');
        $schedule->command('assessments:sync-stats')->dailyAt('06:05')->timezone('UTC');
        $schedule->command('coupons:resync-usage-count')->dailyAt('06:10')->timezone('UTC');
        $schedule->command('credits:reconcile')->dailyAt('06:15')->timezone('UTC');
        $schedule->command('emails:mini-usage-reminder')->dailyAt('16:05')->timezone('UTC');
        $schedule->command('payouts:sync-paypal')->cron('*/15 * * * *');
        $schedule->command('commissions:release')->cron('*/15 * * * *');
        $schedule->command('reports:prune-links')->dailyAt('06:25')->timezone('UTC');
        $schedule->command('logs:prune')->dailyAt('06:30')->timezone('UTC');

    }

    protected function commands()
    {
        // $this->register(ClearTempUsers::class);
        // $this->register(SendReminderEmails::class);

        // Active Commands
        $this->register(ValidateCoupons::class);
        $this->register(CouponExpiryReminderEmail::class);
        $this->register(CouponAutoRecharge::class);
        $this->register(UpcomingAutoRechargeReminder::class);
        $this->register(AbandonedAssessmentFollowUp::class);
        $this->register(ExportAssessmentStats::class);
        $this->register(GenerateAssessmentReport::class);
        $this->register(DeleteDuplicateAssessments::class);
        $this->register(ResyncCouponUsageCount::class);
        $this->register(ReconcileCredits::class);
        $this->register(MiniUsageReminder::class);
        $this->register(SyncPayPalPayouts::class);
        $this->register(ReleaseCommissions::class);
        $this->register(PruneReportLinks::class);
        $this->register(PruneLogs::class);

        // One-time backfill (manual run only — intentionally not scheduled).
        $this->register(PurgeOrphanReferrals::class);
        $this->register(BackfillRefunds::class);
        $this->register(BackfillReportFilenames::class);

        // QueueWorker can be registered here
        $this->register(QueueWorkerCommand::class);
    }
}
