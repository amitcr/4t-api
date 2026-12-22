# Feature: Scheduled Commands (Cron)

The API is the **single source** of all scheduled/maintenance work on the platform — every WordPress-side cron was migrated here and removed. A system cron runs `php artisan schedule:run` every minute; the CronKernel decides which commands are due.

## Sections
- [How scheduling works](#how-scheduling-works)
- [The schedule](#the-schedule)
- [What each command does](#what-each-command-does)
- [Adding a command](#adding-a-command)
- [Related](#related)

---

## How scheduling works

- **`app/Console/Kernel.php`** (extends `Core\CronKernel`) defines two methods:
  - `commands()` — `register()`s each command class (each has a `$signature`).
  - `schedule(Schedule $schedule)` — the timetable (`->everyMinute()`, `->everyFiveMinutes()`, `->dailyAt('HH:MM')->timezone('UTC')`).
- **`php artisan schedule:run`** (driven by system cron every minute) evaluates the schedule and runs due tasks. `Core\CronExpression` / `Core\ScheduleTask` implement the timing.
- Commands live in `app/Console/Commands/`, implement `Core\CommandInterface` (a `handle($arguments)` method), and can also be run **manually**: `php artisan <signature>`.

> Files named `opt-*.php` in `Commands/` are in-progress optimized rewrites and are **not registered** — they do not run.

---

## The schedule

From `Kernel::schedule()` (all times UTC):

| Signature | Schedule | Command class |
|---|---|---|
| `emails:coupon-expire-reminder` | daily 16:00 | `CouponExpiryReminderEmail` |
| `emails:auto-recharge-reminder` | every minute | `UpcomingAutoRechargeReminder` |
| `coupons:coupon-auto-recharge` | every minute | `CouponAutoRecharge` |
| `coupons:expire-status` | daily 06:00 | `ValidateCoupons` |
| `assessments:abandoned-followup` | every 5 min | `AbandonedAssessmentFollowUp` |
| `assessments:generate-report` | every minute | `GenerateAssessmentReport` |
| `assessments:delete-duplicates` | daily 06:00 | `DeleteDuplicateAssessments` |
| `assessments:sync-stats` | daily 06:05 | `ExportAssessmentStats` |
| `coupons:resync-usage-count` | daily 06:10 | `ResyncCouponUsageCount` |
| `credits:reconcile` | daily 06:15 | `ReconcileCredits` |
| `commissions:release` | every 15 min | `ReleaseCommissions` |
| `emails:mini-usage-reminder` | daily 16:05 | `MiniUsageReminder` |
| `reports:prune-links` | daily 06:25 | `PruneReportLinks` |
| `logs:prune` | daily 06:30 | `PruneLogs` |

`queue:work` (`QueueWorkerCommand`) is registered too but is **not scheduled** — it runs as a separate persistent process ([background-jobs-and-queue.md](background-jobs-and-queue.md)).

---

## What each command does

- **`assessments:generate-report`** — sweeps `finished` assessments with `pdf_status=0` (past a min-age gate) whose charts exist and enqueues report jobs (safety net for missed triggers). See [report-generation.md](report-generation.md).
- **`assessments:abandoned-followup`** — sends Mailjet follow-ups for abandoned assessments. **Timing depends on `APP_ENV`** (production 60–70 min window; local/staging widened to ~365 days).
- **`assessments:delete-duplicates`** — removes duplicate assessments.
- **`assessments:sync-stats`** — exports assessment stats to Google Sheets (`GoogleSheetsService`).
- **`coupons:expire-status`** (`ValidateCoupons`) — expires coupons past `end_date`; **reverses unused credits**; settles the credit-charged limit down to the used count; expires settled upgrade children. See [coupons-and-credits.md](coupons-and-credits.md).
- **`coupons:coupon-auto-recharge`** — tops up prepaid `usage_limit` for auto-recharge codes (never `mini_usage_limit`).
- **`coupons:resync-usage-count`** — recomputes the cached `usage_count` from tracking rows (daily + post-deploy backfill).
- **`credits:reconcile`** — reports (logs) any account bucket whose balance column differs from its newest credit-ledger entry. Report only; it changes nothing.
- **`emails:coupon-expire-reminder`** — 3-day coupon-expiry reminder.
- **`emails:auto-recharge-reminder`** — the 70% upcoming auto-recharge reminder.
- **`emails:mini-usage-reminder`** — mini-report "running low" email.
- **`reports:prune-links`** — deletes `mytemp_assessment_links` rows whose assessment no longer exists. Report links never expire, so nothing else is removed.
- **`logs:prune`** — deletes log files that have not changed for `LOG_RETENTION_DAYS` (default 30): assessment logs (`{WP root}/logs/{id}_assessment_log.log`), GraphQL failure logs (`{WP root}/logs/graphql/graphql-failures-*.log`, or `GRAPHQL_FAILURE_LOG_DIR`), API logs (`api/logs/info|warning|error-YYYY-MM-DD.log`) and daily cron output (`api/logs/cron-YYYY-MM-DD.log`). Age is the last change, so an active assessment's log is kept. Only these name patterns are touched. `dry-run=1` lists the files and deletes nothing.

Full signatures: [reference/commands.md](../reference/commands.md).

---

## Adding a command

1. Create `app/Console/Commands/YourCommand.php` implementing `CommandInterface`, with a `$signature`.
2. `register()` it in `Kernel::commands()`.
3. Add it to `Kernel::schedule()` with a cadence (or leave it manual-only).
4. Keep timing/scope conditions as intentional business rules — don't "simplify" them.

---

## Related

- [coupons-and-credits.md](coupons-and-credits.md) — the credit crons in depth
- [emails.md](emails.md) — the reminder emails · [background-jobs-and-queue.md](background-jobs-and-queue.md)
- [reference/commands.md](../reference/commands.md)

## `payouts:sync-paypal`

Every 15 minutes. The backup for the PayPal webhook (`POST /api/v1/webhooks/paypal`, `PayPalWebhookController`): reads the batch of every withdrawal in `processing` with a batch ID, and applies the result through `PayoutResultService`. It never sends money.

## `commissions:release`

Every 15 minutes. Adds held affiliate commissions to earnings once `commission_release_at` has passed (`CommissionService::releaseDue()`): ledger `transfer` with key `commission_<relationship id>`, row `pending → success` in the same transaction. Rows whose payment was refunded were already cancelled and are skipped. `credits:reconcile` warns when held commissions are more than a day overdue.

## Refunds (not scheduled)

`RefundService` records a refunded assessment payment (payment `refund_*` columns + a `refund` transaction; status stays `captured`) and calls `CommissionService::onRefund()`: cancel while on hold, reverse after release (may leave a negative balance). Reached from `POST /api/v1/webhooks/stripe` (`charge.refunded`, `charge.dispute.funds_withdrawn`; signing secret from Plugin 1 Settings > Payments `stripe_webhook_secret`, fallback `STRIPE_WEBHOOK_SECRET` in `.env`), `PAYMENT.CAPTURE.REFUNDED/REVERSED` on the PayPal webhook, and `ProcessRefundJob` (queued by WordPress for the PayPal Standard IPN and the admin "Mark as refunded" button). Partial refunds are logged and ignored (refunds are always full). Past refunds: `php artisan commissions:backfill-refunds file=/path.csv` (dry run) then add `apply=1`.
