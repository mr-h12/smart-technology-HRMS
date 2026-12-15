# Backend (Laravel 13 API, PHP 8.4, PostgreSQL 17)

No PHP on the host. Run everything through Docker from the repo root. Copy `.env.example` to `.env` at the root first (compose refuses to start without it); `backend/.env` is the Laravel env (`cp backend/.env.example backend/.env`, then `php artisan key:generate`).

```sh
docker compose up -d                                   # postgres, redis, app (creates hrms + hrms_test on first boot)
docker compose exec app composer install
docker compose exec app php artisan migrate
docker compose exec app php artisan test               # PHPUnit 12 on PostgreSQL (hrms_test); needs docs/ mounted read-only at /var/www/docs (compose does it)
docker compose exec app vendor/bin/pint --test         # lint (drop --test to fix)
docker compose exec app vendor/bin/phpstan analyse     # larastan level 8
docker compose exec app composer deptrac               # layer rules; also fails on a file deptrac cannot parse
```

`nginx` serves the API on `127.0.0.1:${APP_PORT:-8000}` and hands PHP to `app` (php-fpm, pool in `docker/php/zzz-pool.conf`); `curl http://127.0.0.1:8000/api/v1/health`.
Queue workers (`worker-critical|pdf|reports|maintenance`, `queue:work redis --tries=3`) and `scheduler` (`schedule:work`) run from the same image; restart them after code changes (`docker compose restart worker-critical worker-pdf worker-reports worker-maintenance scheduler`).
`RenderPdf` takes an export UUID and runs on the Redis `pdf` queue after commit. It writes a private PDF, its SHA-256 and byte count, and the GENERATED audit event. Three failed attempts set `render_failed`; signed retries reuse the export and its signature version. Keep personal data out of worker logs. Signature upload virus scanning remains open. Run the real-render smoke separately with `docker build -t hrms-php-forms docker/php` and `bash scripts/smoke-hr-forms.sh /tmp/hr-forms-smoke`. It uses disposable PostgreSQL and Redis containers, the installed backend dependencies, and synthetic fixtures.
To use the compose image instead, set `HRMS_PDF_IMAGE=hrms-php`. The smoke never pulls, so build the image first. `HRMS_SMOKE_FORM` (default `experience-certificate`) and `HRMS_SMOKE_CASE` (default `female`) pick one entry of `CASES` in `backend/tests/Smoke/render-hr-form.php`, for example `HRMS_PDF_IMAGE=hrms-php HRMS_SMOKE_FORM=leave-request HRMS_SMOKE_CASE=sick bash scripts/smoke-hr-forms.sh /tmp/hr-forms-smoke`.
The payslip (`HRMS_SMOKE_FORM=payslip`; cases `office`, `engineer`, `permanent-worker`, `female`, `long`, `unpaid-bank`, `unpaid-cash`, `paid-bank`, `paid-cash`) renders one page per case from a synthetic snapshot line, not through `PayslipIssuer` (PHPUnit covers the issuer); it has no signed stage and no approved twin, so it runs `pdf-measure.py check payslip`. The `long` case (255-character name and bank account, 12 extra rows, two payment lines) must stay on one page.
`HRMS_SMOKE_FORM=payslip-bundle` (cases `bundle`, `bundle60`) renders the combined payslip PDF of N rows through the real renderer with its 240 s timeout, and checks one page per row, each with its own serial, and prints the render seconds.
The advance request renders two runs per case, `hr` (with the salary) and `manager` (without it, which must not print the salary label or figure that the `hr` run proves it can find) into `<form>/<case>/<run>/`.
`HRMS_SMOKE_GOLDENS` names a folder of approved PDFs, laid out as the smoke's output (`<form>/<case>/unsigned.pdf`, and the advance's `<form>/<case>/<run>/unsigned.pdf`). The smoke then runs `scripts/pdf-measure.py compare` on each case that has an approved twin. Without `HRMS_SMOKE_GOLDENS` (or for a case with no approved twin), the leave request, the certificate, the advance and the overtime run the built-in `pdf-measure.py check` rules instead. The approved PDFs are not in the repo.
`scripts/pdf-measure.py` (`table`, `compare`, `check`) needs Poppler (`pdfinfo`, `pdffonts`, `pdftotext`, `pdftocairo`, `pdftoppm`) on `PATH`. The smoke always runs it with `/usr/bin/python3`, which needs Pillow for the pixel pass of `compare`. Without Pillow, `compare` exits 1.
Scheduled: `attendance:alert-missing {date?}` runs daily at 21:00 Africa/Cairo and queues the missing-days alert on `maintenance` (3 tries, backoff 60 s / 300 s); it is idempotent per (user, type, date).
`leave:alert-anniversary {date?}` runs daily at 08:00 Africa/Cairo on the same queue and retries; a run covers its date and the six days before, so the next day's run makes up a missed one. It is idempotent per (user, type, anniversary date, employee).
`reminders:send {date?}` runs daily at 08:00 Africa/Cairo on `maintenance` (3 tries, backoff 60 s / 300 s) and notifies holders of `reminder.view.all` about contract ends, probation ends and document expiries inside their lead days; an event stays due until its date, so the next run makes up a missed one. It is idempotent per (user, type, event date, employee or document). Replay with `docker compose exec app php artisan reminders:send YYYY-MM-DD`; failures are in the log (`reminders.send_failed`) and `failed_jobs`.
`advances:alert-cash-due {date?}` runs daily at 08:00 Africa/Cairo on `maintenance` (3 tries, backoff 60 s / 300 s) and notifies holders of `payroll.manage.all` about each cash advance installment (`deduct_from_salary = false`) due on or before the date that the advance's cash repayments do not yet cover; an installment stays due until repaid, so the next run makes up a missed one, and archived employees are left out. It is idempotent per (user, advance, due date). Replay with `docker compose exec app php artisan advances:alert-cash-due YYYY-MM-DD`; failures are in the log (`advances.cash_due_alert_failed`) and `failed_jobs`.
`logs:prune` runs daily at 03:00 Africa/Cairo and deletes `request_log`/`error_log` rows older than 90 days and `audit_log` rows older than 1 year (cutoffs on the database clock; the audit trigger refuses any younger delete); an audit prune records one `PRUNED` audit row with the count and cutoff.
`employees:deactivate-archived-accounts` (a `Schedule::call`, no queue) runs daily at 00:05 Africa/Cairo and deactivates the account linked to each archived employee, revoking its sessions; every run sweeps them all, so it makes up a missed night, and an inactive account is left as is. Replay it with `docker compose exec app php artisan schedule:test --name=employees:deactivate-archived-accounts`.
Replay a failed day with `docker compose exec app php artisan attendance:alert-missing YYYY-MM-DD`; failures are in the log (`attendance.missing_days_alert_failed`) and the `failed_jobs` table.
Replay the anniversary alert with `docker compose exec app php artisan leave:alert-anniversary YYYY-MM-DD`; failures are in the log (`leave.anniversary_alert_failed`) and the `failed_jobs` table.
Full stack: `docker compose up -d`, `docker compose exec app php artisan migrate --seed`, then `npm run dev` in `frontend/`.

If the host ports 5432/6379/8000 are taken, set `POSTGRES_PORT` / `REDIS_PORT` / `APP_PORT` in the root `.env`.
The postgres init script only runs on an empty volume; after changing it, `docker compose down -v`.

Layout: `app/Modules/<Module>/{Domain,Application,Infrastructure,Presentation}`; shared code in `app/Support`. Domain imports nothing from `Illuminate\*`.
API lives under `/api/v1` and answers through `App\Support\Http\ApiEnvelope`.
Role grants and settings are cached in Redis with no expiry (versioned keys, `App\Support\Cache\VersionedCache`). Change them only through `RoleAdministration`, `BusinessRules` or a migration; after any other write (psql, tinker, a seeder) run `docker compose exec app php artisan cache:clear`.
