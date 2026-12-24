# End-to-end tests (Playwright)

The tests drive a real Chromium browser against the real API. HR and the CEO use a desktop screen, and the site manager uses a phone screen (Pixel 7). These were the owner's choices on 2026-12-02.

| Spec | Flow |
|---|---|
| `01-login` | Each role signs in and lands on its own pages. The site manager has no payroll link. |
| `02-overtime` | The site manager marks the engineer present and enters a departure at 17:30. That raises a 90-minute overtime request. Payroll shows nothing until HR approves it, then shows 67.50. |
| `03-close-approve-pay` | On the day laborers' previous half-month: HR closes the period, the CEO follows the help tour to it and approves it, HR records the payment, and the line shows «مصروف». |
| `04-help` | The help assistant's tours for HR, the CEO and the site manager (on a phone). One leave request is filed to be decided; nothing else is saved. |

## The database

The run resets a database named `hrms_e2e` with `php artisan e2e:reset`.

- The reset rebuilds the database from scratch and fills it with `backend/database/seeders/E2eSeeder.php`. All names and passwords in it are fake.
- The command refuses any database whose name does not end in `_e2e`, so your dev data and real data are never touched.
- Keep the e2e stack separate from your dev stack.

**Set up an e2e stack once:**

1. Use a separate checkout or worktree of the repo.
2. In that copy's root `.env`, set `POSTGRES_DB=hrms_e2e` and free ports (for example `POSTGRES_PORT=5436`, `REDIS_PORT=6383`, `APP_PORT=8004`).
3. Start it under its own compose project name:

```sh
docker compose -p hrms-e2e up -d
```

The database is created on the first boot of the empty volume.

## Run

From `frontend/`, with the e2e stack running:

```sh
npx playwright install chromium    # once
E2E_API_URL=http://localhost:8004 E2E_COMPOSE_PROJECT=hrms-e2e npm run e2e
```

- `E2E_API_URL` is the e2e stack's API. The default is `http://localhost:8000`.
- `E2E_COMPOSE_PROJECT` is the stack's `-p` name. The reset runs through it.
- `E2E_PORT` is the port of the Vite server the run starts. The default is 5190.
- On a failure, the report keeps a screenshot and a trace in `playwright-report/`. Open it with `npx playwright show-report`.

The dates come from today's date in Cairo. The seeder records and locks the day laborers' previous half-month. Today's site day starts empty.

GitHub runs them on every pull request (`.github/workflows/checks.yml`; owner, 2026-12-24). On a failure the report is attached to the run for 7 days.
