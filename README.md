# StallSpace

StallSpace is the Digital Stall Application, Reservation, and Vendor Management System for Calapan City Public Market.

## Local development

Use Laravel's development server as the application's web server. The primary development URL is `http://127.0.0.1:8000`.

1. Keep the existing `.env` file and its application key and database settings. Set its application URL to:

   ```dotenv
   APP_URL=http://127.0.0.1:8000
   ```

   Use `.env.example` only when creating a new local environment; do not copy it over an existing `.env`.
2. Install frontend dependencies if they are not already installed, then build the assets:

   ```powershell
   npm install
   npm run build
   ```

   The build places compiled CSS and JavaScript in `public/build`, which Laravel serves with the application. Rebuild after changing frontend source files. For the single-origin workflow, use `npm run build` rather than `npm run dev`, which starts Vite's separate development server.
3. Clear cached configuration after changing `.env`, then start Laravel:

   ```powershell
   php artisan config:clear
   php artisan serve
   ```

   Press **Ctrl+C** in the terminal to stop the Artisan server.

### Portal URLs

- Vendor: [http://127.0.0.1:8000/](http://127.0.0.1:8000/)
- Administrator: [http://127.0.0.1:8000/admin](http://127.0.0.1:8000/admin)
- Market Staff: [http://127.0.0.1:8000/market-staff](http://127.0.0.1:8000/market-staff)
- Super Admin: [http://127.0.0.1:8000/super-admin](http://127.0.0.1:8000/super-admin)

## Vendor sign-in

Vendors sign in with a six-digit, one-time code sent to their registered email address. Enter the email on the Vendor sign-in page to request a code, then enter the code on the verification page. Codes expire after 15 minutes. Approved, eligible Vendors can sign in; there is no password or reusable `/verify` access-code login.

New Vendors can submit a registration request from the Vendor welcome page. Market Administrator approval is required before the Vendor can sign in.

## Railway session configuration

StallSpace stores sessions in the configured MySQL database by default. Apply the project migrations, including the sessions-table migration, before serving requests with database sessions enabled. Railway's application filesystem is not used for session persistence.

Set these variables on the Railway application service:

```dotenv
APP_ENV=production
STALLSPACE_PRODUCTION_DEPLOYMENT=true
APP_DEBUG=false
APP_URL=https://<your-railway-domain>
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
```

Configure the existing `APP_KEY` as a Railway secret and keep it stable across application instances. Point the existing MySQL settings (`DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`, or `DB_URL`) at the Railway database; leave `SESSION_CONNECTION` unset to use Laravel's default connection, or set it to the intended configured connection. Do not commit credentials or copy the local `.env.example` values into production. The session cookie is host-only by default; set `SESSION_DOMAIN` only if a reviewed cross-subdomain requirement exists.

For local HTTP development, keep `APP_ENV=local`; the secure-cookie setting then defaults off unless explicitly overridden. The existing session lifetime, HTTP-only flag, and SameSite=Lax behavior are preserved.

## Production queue, cache, and scheduler

The production architecture uses the database queue and cache, one continuously running worker, and exactly one dedicated scheduler process. Configure these non-secret values on the web, worker, and scheduler services:

```dotenv
APP_ENV=production
STALLSPACE_PRODUCTION_DEPLOYMENT=true
APP_DEBUG=false
APP_TIMEZONE=Asia/Manila
QUEUE_CONNECTION=database
DB_QUEUE=default
DB_QUEUE_TABLE=jobs
DB_QUEUE_RETRY_AFTER=90
QUEUE_FAILED_DRIVER=database-uuids
CACHE_STORE=database
```

Configure the existing database connection through the platform's secret/configuration settings. All services must share the same application database and database cache/lock tables. This architecture assumes one StallSpace application uses the `process_heartbeats` table; the schema has no application discriminator, so do not share that table with an independent application. Leave `DB_QUEUE_CONNECTION`, `DB_CACHE_CONNECTION`, and `DB_CACHE_LOCK_CONNECTION` unset to use Laravel's default database connection, or set them consistently to that same shared connection. The queue uses `jobs`; failed jobs use `failed_jobs`; scheduler locks use `cache_locks`. Apply the corresponding project migrations before starting these processes. Do not use per-instance file or array cache for production coordination.

The production startup policy requires each listed environment variable to be explicitly configured and verifies the resolved queue, cache, database-connection, debug, and timezone settings. Queue workers are checked before processing using their effective connection, queue, timeout, sleep, and tries options. The `queue:work --once` and `queue:listen` entry points are checked before their handlers run. The scheduler policy runs before both `schedule:work` and each `schedule:run` tick, and also protects direct invocations of the scheduled commands above. Database queue, cache, cache-lock, and failed-job connections must resolve to the configured `database.default` connection; no particular connection alias is required.

For production startup, every approved setting must also exist in the current process environment and match the resolved Laravel configuration. Rebuilding a configuration cache does not replace process environment validation, and cached values or cached presence flags are never treated as evidence that a required process variable exists.

Run one continuously supervised queue worker:

```text
php artisan queue:work database --queue=default --sleep=3 --timeout=60 --tries=3
```

System Health always measures the configured database connection `DB_QUEUE` names. It adds explicit queue names from non-stopped worker heartbeats on that same queue connection only when each heartbeat is fresh under the worker's recorded timeout/retry/sleep policy and the metadata is complete; this includes fresh worker `--queue` overrides. Stale or unconfirmed worker records never expand the measured queue list, but if they may cover queues outside the configured scope, System Health retains the configured queue metrics and reports queue-scope completeness as Unknown, preventing a fully Operational result. Gracefully stopped workers are excluded. For a measured canonical scope whose completeness is Unknown because of worker evidence, `database_queue.status` is Warning; this is not an indication of database connection failure. A noncanonical configured list is not measured and has Unknown status. Actual missing or inaccessible queue backends remain Unavailable. Laravel 13.43.0 splits queue lists on commas without trimming each entry. The recorder retains the original worker list and marks lists with surrounding token whitespace or empty entries incomplete; they cannot expand scope or establish worker availability. For a nonempty configured database queue list with surrounding token whitespace or empty entries, System Health does not calculate backlog numbers from normalized names: the database queue status and scope completeness are Unknown, and ready, delayed, reserved, stale-reservation, and oldest-ready metrics are null. This avoids reporting counts for names different from those Laravel consumes. Missing or empty-only configured scopes are Unavailable rather than a zero backlog. Keep configured `DB_QUEUE` lists and worker `--queue` lists comma-separated without whitespace around entries or empty entries. Heartbeats with missing legacy completeness metadata or unclassifiable connection metadata also make scope completeness Unknown. The database `jobs.queue` column supports at most 255 characters; longer names remain unmodified in heartbeat metadata but are marked incomplete and are not treated as measurable queues. Invalidly encoded names cannot be safely persisted and cause a logged heartbeat-persistence failure rather than being rewritten. `database_queue.queue_scope_count`, `configured_queue_count`, `fresh_supplemental_queue_count`, `queue_scope_source`, `queue_scope_completeness`, and evidence counts identify scope and provenance without returning worker identifiers or queue names.

The activation job's declared timeout is 60 seconds and its backoff is 60 then 300 seconds, with a maximum of three attempts. Keep `retry_after` at least 90 seconds: the worker timeout (60 seconds) is strictly shorter, with a 30-second recovery margin. At runtime the application rejects worker options that exceed this timeout/retry safety relationship or differ from the approved production queue, sleep, and tries settings.

Run exactly one dedicated scheduler service:

```text
php artisan schedule:work
```

Do not also run a separate `schedule:run` cron for the same schedule. Shared database cache locks support Laravel's overlap and one-server coordination. The scheduler must be restarted after each application release and supervised so it starts again after an unexpected exit.

Scheduler tick freshness measures the age of the latest recorded `schedule:run` tick heartbeat, not continuous liveness of the parent `schedule:work` process. Tick evidence is considered recent for 120 seconds (twice the one-minute cadence); a readable tick older than that is reported as Warning, while missing or unreadable tick evidence remains Unknown. A stale tick indicates that no recent tick evidence was recorded and does not by itself prove that the parent process has terminated. Expected task slots and missed critical slots are evaluated independently and retain their existing precedence.

Set environment values before building Laravel's configuration cache. Rebuild the cache on each release or after configuration changes, then restart/redeploy all long-running worker and scheduler processes so they load the new configuration:

```text
php artisan config:cache
php artisan queue:restart
```

`queue:restart` asks workers to exit after their current job; the process supervisor must start them again. Do not use raw serialized queue payload insertion (`pushRaw`) for application jobs because it bypasses normal job-payload configuration validation. The current source documents this intended architecture, but the actual Railway service configuration, process counts, restart policies, and runtime environment have not yet been verified.

## Gmail SMTP configuration

StallSpace uses Gmail SMTP for production email. The application requires Gmail's SMTP host on port 587 with STARTTLS. Its Laravel mail configuration uses `MAIL_SCHEME=smtp` and `MAIL_REQUIRE_TLS=true`; `MAIL_ENCRYPTION` is not used by this Laravel configuration.

Enable 2-Step Verification on the dedicated StallSpace Google account and create a Google App Password. Use that App Password—not the account's normal Gmail password—for `MAIL_PASSWORD`. Set the sender to the verified Gmail account or a sender alias authorized by Google.

Configure these variables for local SMTP testing or on the Railway application service:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_REQUIRE_TLS=true
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-stallspace-gmail-address@gmail.com
MAIL_PASSWORD=your-google-app-password
MAIL_FROM_ADDRESS=your-stallspace-gmail-address@gmail.com
MAIL_FROM_NAME=StallSpace
```

The addresses and password above are placeholders. Keep the actual username/password in environment variables or the hosting platform's secret manager; never commit them to GitHub or put them in source files or documentation. Local development may continue using `MAIL_MAILER=log` from `.env.example`.

For production, keep `APP_ENV=production` and set `STALLSPACE_PRODUCTION_DEPLOYMENT=true`. The marker explicitly enables production mail safeguards even if `APP_ENV` is misspelled or uses another value. Do not set it for local development or testing. Production mail configuration is validated immediately before sending; invalid settings stop the send without preventing unrelated Artisan maintenance commands from booting.

Production explicitly requires `MAIL_TIMEOUT` to be present in the process environment and to resolve strictly as a digits-only integer from 1 through 20. Process and resolved values must agree. This value is Symfony's SMTP socket timeout; it is not a global deadline for the complete SMTP exchange.

Set Railway environment variables before generating Laravel's configuration cache. Rebuild the configuration cache whenever mail settings change, then restart or redeploy long-running queue workers; existing worker processes retain their already-loaded configuration. Do not copy real credentials into `.env.example`.

The send-boundary policy currently validates the configured default mailer, which is what all existing email workflows use. If a future workflow selects a named mailer explicitly (for example with `Mail::mailer(...)` or a Mailable-specific mailer), that path must also invoke the centralized policy for the selected mailer before sending.

## Market Staff activation delivery

Market Staff activation links expire after 24 hours. Each queued delivery attempt claims a random UUID lease bound to the current token hash and recipient snapshot. Profile/Admin email changes, resend, and deactivation are serialized against a live lease. Jobs must still own that exact, unexpired lease immediately before SMTP and when updating status; expired or superseded jobs cannot begin a send or overwrite a newer token's status.

The activation job timeout is 60 seconds and its SMTP transport timeout is at most 20 seconds. Configure `MAIL_TIMEOUT` from 1 to 20 seconds. For asynchronous queue connections, `retry_after` must be at least 90 seconds; activation delivery rejects lower or unavailable values, including environment overrides. The lease lasts at least `retry_after + 30` seconds, leaving recovery time after worker termination. Queue workers require PCNTL and should run with `php artisan queue:work --timeout=60 --tries=3`; the job's explicit 60-second timeout is authoritative. Restart long-running workers after changing mail or queue configuration. Synchronous queues do not use `retry_after`.

If a worker crashes or times out after claiming a lease, the job's serialized failure callback cannot prove ownership of the runtime-generated lease and deliberately does not clear it. The delivery can remain `sending` until the lease expires. A later claim or coordinated mutation conditionally recovers the expired lease; an expired `sending` attempt becomes `unconfirmed`, and the old job cannot start another send or update a newer attempt. Admin resend issues a fresh token.

An Admin's `Sent` status means the configured mail transport accepted the message, not that it reached the recipient's inbox. If the SMTP outcome is ambiguous, the attempt becomes `unconfirmed` and is not automatically retried; Admin resend creates a fresh token. SMTP acceptance cannot be made atomic with the database update or recalled. A message accepted before an email change or deactivation may still arrive afterward, but its old activation token is invalidated and cannot activate the account. Exactly-once delivery is not guaranteed.

## Rental payment notification outbox

Vendor payment email events and per-recipient deliveries for configured fully-paid Admin email recipients are recorded in the same database transaction as the payment. Laravel's scheduler polls their durable delivery records every minute using `rental:process-notification-outbox`; production must run the scheduler continuously with `php artisan schedule:work` or invoke `php artisan schedule:run` at least once per minute. These deliveries do not depend on a queue worker. Attempts that fail before SMTP starts may be retried; failures or crashes after SMTP starts are marked `unconfirmed` and are not automatically resent because SMTP acceptance may be ambiguous. Review delivery status and mail transport logs before taking manual recovery action.

## Tests

Run the automated test suite with:

```powershell
php artisan test
```

Tests use the testing configuration in `phpunit.xml`. Review database migrations and obtain approval before applying them to a live database; do not use destructive database reset commands on existing data.
