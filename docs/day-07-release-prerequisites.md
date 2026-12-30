# Day7 release prerequisites and handoff

Current checkpoint: 5 December 2026. The owner requested all of Day7. This expands the requested scope but does not make failed load checks, an unspecified deployment destination, missing offsite storage or absent restore credentials into passes. D7-A remains the active prerequisite. This is preparation and a concrete checklist for the owner; it is not an executed D7-C/D7-D deployment or restore drill.

## Required decisions and observed state

| Gate | Current evidence | Required next input/action |
| --- | --- | --- |
| D7-A smoke before50/200VUs | Local cohosted Windows smoke fails read latency. Separate diagnostic shows bootstrap overhead; cached test runtime also fails measured smoke. A concurrent CPU sample shows substantial non-test `tabservicepack` CPU consumption. No user process was terminated. | Supply an authorized isolated staging target matching the intended architecture, or remove competing background load and repeat the local diagnostic. Local results still must not be sold as separate-server production capacity. |
| D7-B burst/soak/recovery | Not run; D7-A predecessor has not passed. | Pass smoke/baseline/launch measurements before sustained higher load, then run controlled replay/burst and1–2hour soak with agreed resource guardrails. Keep real providers disabled. |
| D7-C backup/restore | Read-only test configuration inspection found no backup key or isolated restore configuration and0local archives in that test configuration. It says nothing about unknown external/production settings. No offsite copy or private-file restoration has been verified. | Configure encryption through server-side private settings, a distinct empty `atelier_restore_*` schema and separate non-root limited restore user, plus an authorized offsite destination. Do not send keys/passwords in chat. The source/test/application databases may not be a restore target. |
| D7-D staging/TLS/rollback | No staging host/URL was supplied in the session. No deployment has been executed or production authorized. | Provide the exact isolated target/host, access through an approved private channel, TLS/DNS plan, document root and native worker/scheduler supervision. Owner review/approval of the concrete release manifest is the final deployment step. |
| D7-E/D7-GATE | Cannot pass while required predecessor checks are unexecuted. Day1/2/4/5/6 local evidence remains valid. Hosted Razorpay and Meta are explicitly deferred, not certified. | Assemble actual suite/provider/restore/load results and UAT sign-off. Preserve every incomplete external test. Production requires separate explicit authorization. |

## Concrete execution boundary

Use an immutable release directory with only `laravel/public` as webroot. Exclude `.tools`, private artifacts, environment files, `.git` and fixture entry points from public deployment. The preserved development worktree contains earlier unrelated uncommitted source; derive and review the actual release manifest and hashes before claiming a clean deployed commit. Do not deploy a source snapshot that silently omits those dependencies.

Keep MySQL-backed cache/locks/sessions/rate limits/queues; do not add Redis/Horizon as a performance workaround. Use separate exact panel hosts/guards/providers/brokers and host-only cookies. TLS and security headers must cover static assets as well as application/private-file responses. Production debug is off. Configure credentials only in a private server environment or approved secret store.

Config/route/view caches and OPcache may be prepared only for the isolated immutable release. During local profiling, private `APP_CONFIG_CACHE`/`APP_ROUTES_CACHE` paths were used and existing caches were preserved. Laravel's cache-path helper on this Windows installation requires relative paths or an accepted rooted prefix; passing a drive-letter path without an accepted prefix produced an explicit failed attempt. Never publish generated config/route caches: they can contain secrets. Disable timestamp validation only where a tested immutable-release replacement/restart guarantees fresh code.

For restore, retain authenticated encrypted archives and private-file copies, measure snapshot age/RPO, recovery/RTO, row counts/financial totals/FK integrity, file hashes and failed-key/tamper behavior. Use a new empty exact target, separate credentials, no broad drop/reset. Verify failure does not modify the source. Offsite existence, retention and recoverability require real evidence, not a second local filename.

Run supervised isolated workers and scheduler only on their approved queues/environment, verify retry/tenant-context cleanup, record queue age/drain and monitoring, and prove rollback to the prior immutable release. Payment/Meta activity stays disabled during load and restore. A prior synthetic Sentry lookup does not prove deployment tracing, production monitoring or recovery.

## Local recovery evidence added

The subsequent independent local drill restored70business tables/817rows through the existing application encrypted backup service, rejected wrong keys/tampering/nonempty targets, verified representative private-file bytes and source/credential preservation, and removed exact owned temporary artifacts. Configuration was process-local; no permanent backup key, offsite destination or hosted restore/deployment was configured. This is a verified local component, not complete D7-C/A05 release acceptance. See artifacts/test-reports/day-07/local-recovery/verification.json and the independent review.
