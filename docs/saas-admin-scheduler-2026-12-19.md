# SaaS admin scheduler | 19 December 2026

The local and production directory sources match. No live deployment or hosting cron change was made. Use the current folders, not the older deployment ZIPs.

## Shared hosting configuration

One cron entry runs php artisan schedule:run every minute from private-app using PHP 8.4+ CLI. See [deployment instructions](../production/DEPLOY-INSTRUCTIONS.txt). A separate queue worker cron would duplicate work. The CLI needs proc_open and the database connection for cache locks. The scheduled database worker remains enabled by default and can be disabled for a supervised worker.

| Operation | UTC schedule and behavior |
|---|---|
| Subscriptions | Check every minute. Only process due trial, active or expired grace rows. |
| Billing | Check every minute for pending webhooks whose retry time has arrived. |
| SaaS email | Check every minute for pending mail or sending records older than 15 minutes. |
| Database worker | Check all seven queues every minute for available work and expired reservations. Limit each run to 20 jobs or 30 seconds checked between jobs. Stop immediately when empty. Five-minute overlap lock. |
| Quotation recovery | Minute 01 and every five minutes thereafter. |
| Workspace recovery | Minute 03 and every five minutes thereafter. |
| Renewal scans | Minutes 04, 19, 34, 49 each hour. |
| Cleanup | Foundation at minute 12, quotation pruning at minute 42, batch cleanup at 00:07 and failed-job cleanup at 00:17. |
| Backups | Existing 02:00 UTC policy check preserved. |

## Verification and limits

Independent review and Laravel 13.x Context7 reference checked. MySQL tests for scheduling, subscription transitions, renewals, mail, billing and notifications passed with 22 tests and 395 assertions. The worker processed 20 isolated jobs on tick one and the remaining job on tick two. Pint, targeted PHPStan and PHP lint passed. The production application listed 12 events including one bounded worker with a process-only connection override to the local MySQL test schema. The hosting database is unavailable locally.

With no eligible work, the old schedule had 8,979 scheduled command starts per day and the new schedule has 723, excluding the unchanged 1,440 scheduler invocations. This is a schedule calculation, not measured CPU or latency. Readiness checks still query MySQL. Long jobs can exceed 30 seconds. Monitor oldest pending jobs, failed jobs, cron runtime and page response times on the host. A sustained backlog can delay lower priority queues. Sentry and hosted load measurements were unavailable.
