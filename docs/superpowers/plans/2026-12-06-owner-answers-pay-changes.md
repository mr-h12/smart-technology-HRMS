# Pay changes of the owner's answers (Q27, Q24, Q28, Q3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the four pay changes the owner settled on 2026-12-05/06, each as its own PR: tower divisor setting (Q27), engineer/permanent-worker bonus (Q24), night-shift minute rules (Q28), per-day-laborer transport switch (Q3).

**Architecture:** Each PR follows the repo's module layers (`Domain/Application/Infrastructure/Presentation`). Pay figures stay in the pure engines (`OfficeEngine`, `MonthlyFieldEngine`, `DayLaborerEngine`, `DayRules`); new business numbers are settings read through `BusinessRules::all()`; the frontend only displays server results (the TypeScript night-shift port is display only).

**Tech Stack:** Laravel 13 / PHP 8.4, PostgreSQL 17, PHPUnit 12; React 19 + Vite + TS, Vitest, oxlint.

**Spec:** `docs/superpowers/specs/2026-12-06-owner-answers-pay-changes-design.md` (section numbers below refer to it). Read it, `CLAUDE.md`, `backend/CLAUDE.md`, `frontend/CLAUDE.md` and `docs/coding-standards.md` first.

## Global Constraints

- Money: bcmath decimal strings, `NUMERIC(18,6)`, scale 6 on every call, no floats, no intermediate rounding. Business numbers are settings, never literals.
- Order and branches (each from `origin/main`, merge in order): Q27 `feature/tower-divisor-setting` → Q24 `feature/field-bonus` → Q28 `feature/night-shifts` → Q3 `feature/day-laborer-transport-switch`. One PR per branch, the other developer reviews; `code-review` before merge, plus `security-review` for Q3 (permissions).
- Every setting migration seeds the row and calls `BusinessRules::forgetCache()` in `up` and `down` (forever cache, keys read without defaults).
- Every UI string through ar/en keys; locale files, `routes/api.php`, `App.tsx`, `AppLayout.tsx`, `lib/api.ts`, `lib/query.ts`, `components/ui/*` are shared files: the plan names the exact lines, our executor edits them directly in the same PR and lists them under "Shared files touched" in the PR description, so the other developer (Mohanad) knows.
- Backend commands only through `bash .claude/gate-pay/wt-run.sh <cmd>` (Task 0); `php vendor/bin/phpunit`, never `php artisan test`; one run at a time.
- A closed or approved period is served from its snapshot; a change never moves a closed period (spec "Facts").
- Never commit `CLAUDE_HANDOFF.md`. Commit messages end with the attribution line the session gives.

## Gate list (every PR, before review; paste real output in the PR)

Backend, from the worktree: `bash .claude/gate-pay/wt-run.sh php vendor/bin/phpunit` · `... vendor/bin/pint --test` · `... vendor/bin/phpstan analyse` · `... composer deptrac`.
Frontend (`cd frontend`): `npm run test` · `npm run lint` · `npm run build`.
Plus: `docs/calculations.md` updated in the same PR; `PayrollOctoberTest` green (moved only in Q24).

## Review Focus

- Warm settings cache after deploy: a missing key must not break payroll reads (migration `forgetCache`; test reads the key through `BusinessRules::all()` after seeding).
- Divisor/window values at the edges: `0`, `0.0`, negative, 721, blank, non-numeric (422, nothing written).
- Closed-period write for every new write path (bonus entry, transport switch): 423, nothing stored.
- Stale version / retry: bonus entry stale version 409; transport PUT of the same state writes no row and no audit entry.
- A site manager never receives a wage, and never reaches another site's, an engineer's, office staff's or their own record (Q3 payload and route tests).

---

## Task 0: test runner (before any PR; not committed, `.claude` scratch is git-ignored)

**Files:** Create `.claude/gate-pay/wt-run.sh` (copy `/Users/yousefhasabo/HRMS-Smart TECH/.claude/worktrees/advances-ledger-c6c3c8/.claude/gate-adv/wt-run.sh`).

- [ ] **Step 1:** Copy the script; change `-e DB_HOST=hrms-adv-pg` to `hrms-pay-pg`, the password to a new throwaway string, and the header comment. Keep `--network hrms-wt`, the `$WT/backend` and read-only `$WT/docs` mounts and `hrms-php`.
- [ ] **Step 2:** Start the database once per session: `docker run -d --name hrms-pay-pg --network hrms-wt -e POSTGRES_USER=hrms -e POSTGRES_PASSWORD=<same password> -e POSTGRES_DB=hrms_test postgres:17`. Check first with `docker ps -a --filter name=hrms-pay-pg` that it does not exist; never touch `hrms-wt-pg`, `hrms-adv-pg` or the main stack.
- [ ] **Step 3:** Smoke: `bash .claude/gate-pay/wt-run.sh php vendor/bin/phpunit --filter DayRulesTest` passes on `origin/main`. If the DB name or `composer install` state differs from the adv runner's, fix the script, not the repo.
- [ ] **Step 4:** Per PR, create the branch from `origin/main`: `git fetch origin && git switch -c <branch> origin/main` (docs-only spec/plan branch stays separate). Remove `hrms-pay-pg` when all four PRs are merged.

---

# PR 1: Q27 tower divisor setting (`feature/tower-divisor-setting`), spec §1

### Task 1.1: Backend: setting, `Rates`, engine, API

**Files:**
- Create: `backend/database/migrations/2026_12_07_100000_add_tower_transport_divisor_setting.php`
- Modify: `backend/app/Modules/Payroll/Domain/Rates.php:18-25`, `backend/app/Modules/Payroll/Application/PayrollInputs.php:49-56`, `backend/app/Modules/Payroll/Domain/OfficeEngine.php:39`, `backend/app/Modules/Settings/Presentation/SettingController.php` (`RULES`, `:35-65`; new constant `POSITIVE_DECIMAL = '^(?!0+(\.0+)?$)\d{1,3}(\.\d{1,6})?$'` in the same regex style as the file's other rules)
- Test: `backend/tests/Feature/TowerDivisorSettingTest.php` (new, pattern `OvertimeApprovalSettingTest`), `backend/tests/Unit/OfficeEngineTest.php`
- Modify existing tests that build `Rates`: `OfficeEngineTest.php:179` (helper takes `towerDivisor`, default `'4'`), `MonthlyFieldEngineTest.php:148,303`, `DayLaborerEngineTest.php:142` (pass `towerDivisor: '4'`).

**Interfaces:**
- Produces: `Rates::$towerDivisor` (`string`, required constructor arg, last); setting key `tower_transport_divisor` seeded `'4'`.

- [ ] **Step 1: Failing tests.** `OfficeEngineTest::test_tower_divisor_is_a_setting`: salary 9,000, 4 tower days, `towerDivisor '5'` → tower `240.000000`; `'2'` → `600.000000`; existing `test_travel_and_tower` stays at 300 with `'4'`. `TowerDivisorSettingTest`: `test_migration_seeds_four` (value `'4'`, and `BusinessRules::all()['tower_transport_divisor'] === '4'` after a warm cache), `test_put_accepts_5_and_4_point_5`, `test_put_refuses_0_0_point_0_minus_1_abc_blank` (422, row still `'4'`), `test_site_manager_403_ceo_403_hr_200_ceo_can_read`.
- [ ] **Step 2:** Run `... phpunit --filter 'TowerDivisor|OfficeEngineTest'`; expect FAIL (no key, no constructor arg).
- [ ] **Step 3:** Migration (insert row, `forgetCache()` in `up` and `down`, `down` deletes the row), `Rates` gains `towerDivisor`, `PayrollInputs::rates` reads `Decimal::of($s['tower_transport_divisor'], 'tower_transport_divisor')`, `OfficeEngine` uses `Money::mul($r->monthDays, $r->towerDivisor)` in place of `'4'`, `RULES['tower_transport_divisor'] = POSITIVE_DECIMAL`.
- [ ] **Step 4:** Add `PayrollSnapshotServeTest`-style `test_closed_period_keeps_its_divisor_open_period_follows` (office period closed, divisor changed to 5, served sheet keeps the old tower amount; the same change on an open period moves it). Run the four-test filter plus `PayrollOctoberTest`; all pass, October unchanged.
- [ ] **Step 5:** Commit `feat: tower transport divisor is an HR setting`.

### Task 1.2: UI slice and docs

**Files:** Modify `frontend/src/pages/settings.tsx` (`GROUPS`, `:17-25`: add `'tower_transport_divisor'` to the `time` group), `frontend/src/pages/settings.test.tsx`; `docs/calculations.md` §1 line 69 (spec §1.4 text verbatim, plus the 9,000 / 4 days example: 300 at divisor 4, 240 at 5), `docs/hrms-module-plan.md` line 103 and `docs/client-questions.md` q27 (status lines).
- **Shared-file edit (ours, listed in the PR):** `frontend/src/locales/en.json` and `ar.json`, next to the existing `rule.*` keys (`en.json:559-560`): `rule.tower_transport_divisor` = "Tower transport divisor" / «قاسم بدل انتقالات البرج».

- [ ] **Step 1:** `settings.test.tsx`: `renders the tower divisor in the time group and saves through the PUT` (mocked API; field label from the key, decimal input, PUT body `{ tower_transport_divisor: "5" }`). Run `npm run test -- settings`; FAIL.
- [ ] **Step 2:** Add the key to `GROUPS`; add the two locale keys (the locale parity test fails until both exist). Test passes.
- [ ] **Step 3: `verify-hrms` screenshots** (Settings page, time group, HR login): 375, 1024, 1440; ar and en; light and dark = 12 images (a 1440 en light is enough for the other screens; the full matrix here because it is a new field on an existing screen). Show the saved value and one validation error (0).
- [ ] **Step 4:** Run the gate list; open the PR with the gate output and screenshots.

---

# PR 2: Q24 bonus for engineers and permanent workers (`feature/field-bonus`), spec §2

### Task 2.1: Backend: engine, entry fields, fixtures

**Files:**
- Modify: `MonthlyFieldEngine.php:41-58` (and docblock `:16`), `PayrollRules.php` `ENTRY_FIELDS['engineer']` and `['permanent_worker']`, `ExcelDifferencesCommand.php:33-36` (component label «المكافأة») and `:40` (reason text of `excel_6_bonus_in_minutes`: "... the system pays it as a bonus"), the fixtures `field.json` (Engineer-2 `entry.bonus = "666.67"`) and `expected-differences.json` (new line: Engineer-2, component `bonus`, amount `"666.670000"`, reason `excel_6_bonus_in_minutes`), regenerated `docs/reports/2026-10-excel-differences.md`.
- Tests: `MonthlyFieldEngineTest` (`test_net` `:227-252` gains `bonus` after `outside`), `PayrollApiTest` (`USED` `:30-35` gains `bonus` for the two types; loops `:142-170`), `PayrollOctoberTest`, `PayslipRowsTest` (or the payslip PDF test).

**Interfaces:**
- Produces: `Component::Bonus` returned by `MonthlyFieldEngine::compute` as `$entry['bonus'] ?? '0'`, key order `... outside, bonus`; `ENTRY_FIELDS` of both types contain `'bonus'`.

- [ ] **Step 1: Failing tests.** `MonthlyFieldEngineTest::test_bonus_adds_to_net_for_engineer_and_permanent_worker` (bonus `500` → net +500 each, component key after `outside`), `test_blank_bonus_adds_zero`. `PayrollApiTest::test_bonus_entry_accepted_for_engineer_and_permanent_worker` (200, line shows it), `test_bonus_override_refused_for_field_types` (`component` is an entry field), `test_site_manager_403`, `test_closed_period_423`, `test_stale_version_409`. `PayslipRowsTest::test_bonus_prints_one_add_row_net_not_overridden`. Update `test_net` and `USED` expectations.
- [ ] **Step 2:** Run `... phpunit --filter 'MonthlyFieldEngineTest|PayrollApiTest|PayslipRows'`; FAIL.
- [ ] **Step 3:** Implement the three source edits (engine, `ENTRY_FIELDS`, command label/reason).
- [ ] **Step 4:** Fixtures: edit `field.json` and `expected-differences.json`; in `PayrollOctoberTest` the `bonus` component maps through `asExcel` (+1) with expected `"666.670000"`; Engineer-2 net difference is -259.260555 (`-925.930555 + 666.67`); the Excel total 315,451 assertion (`:55`) is untouched, the system total moves +666.67. Regenerate the report the way `test_the_committed_report_is_what_the_command_prints` (`:99`) prints it; the system total reads 310,303.88 (was 309,637.21), reason `excel_6_bonus_in_minutes` counted twice. Run `PayrollOctoberTest`; PASS.
- [ ] **Step 5:** Commit `feat: bonus field for engineers and permanent workers`.

### Task 2.2: UI slice and docs

**Files:** `frontend/src/pages/payroll.tsx` `FIELDS` (`:32-37`: `engineer` and `permanent_worker` gain `'bonus'`), `payroll.test.tsx`; `docs/calculations.md` (§2 net line 107 and bonus line 108, §3 net line 169, spec §2.4 text), `docs/excel-system-analysis.md` §6 row 6, `docs/hrms-module-plan.md` line 103, `client-questions.md` q24.
- Shared files: none (`payroll.component.bonus` exists in both locales).

- [ ] **Step 1:** `payroll.test.tsx`: `engineer and permanent worker rows show the bonus input and send bonus in the entry body`. FAIL, then add to `FIELDS`, PASS.
- [ ] **Step 2: `verify-hrms` screenshots:** payroll sheet, engineer tab with a typed bonus and permanent-worker tab: 1440 and 1024 and 375; ar and en; light and dark; HR login (12 images minimum for the engineer tab, one 1440/en/light for permanent workers).
- [ ] **Step 3:** Gate list; the PR description states the report change (system total 309,637.21 → 310,303.88; reworded reason goes into the report the client signs in Release 2).

---

# PR 3: Q28 night shifts (`feature/night-shifts`), spec §3 (backend and UI as two commits; the UI may be a second small PR after the contract)

### Task 3.1: Setting `night_shift_window_minutes`

**Files:** Create migration `2026_12_07_200000_add_night_shift_window_setting.php` (seed `'240'`, `forgetCache()` both ways). Modify `SettingController::RULES` (rule: integer 0..720; the file's `INTEGER` is `^\d{1,3}$` (0..999), so use a new `NIGHT_WINDOW = 'regex:/^(?:[0-6]?\d{1,2}|720)$/D'` or `integer|between:0,720`, whichever the file's style allows), `Rates` (`nightWindow: int`, built in `PayrollInputs::rates` and the four test constructors), `settings.tsx` `GROUPS` (time group), `settings.test.tsx`.
- **Shared-file edit (ours, listed in the PR):** locale `rule.night_shift_window_minutes` = "Night shift window (minutes)" / «نافذة الوردية الليلية (دقائق)".
- Test: `backend/tests/Feature/NightShiftSettingTest.php`: `test_migration_seeds_240`, `test_put_accepts_0_240_720`, `test_put_refuses_minus_1_721_1_point_5_abc_blank`, `test_site_manager_403_hr_200`.

- [ ] **Step 1:** Write the test; FAIL. **Step 2:** migration, rule, `Rates`; PASS. **Step 3:** commit.

### Task 3.2: `DayRules` pure functions

**Files:** Modify `backend/app/Modules/Attendance/Domain/DayRules.php`; Test `backend/tests/Unit/DayRulesTest.php`.

**Interfaces:**
- Produces: `DayRules::isNightShift(string $sIn, string $sOut, int $window): bool`; `DayRules::shiftMinutes(string $sIn, string $sOut, string $in, string $out, int $window): array{late:int, ot:int, early:int}`; `DayRules::arrival(string $sIn, string $sOut, string $in, int $window): int` (minutes on the timeline, may be negative or ≥ 1440). Rule exactly as spec §3.3 (slack = `min(intdiv(1440 - L, 2), W)`, half-open window `[S - slack, S + L)`, `L = 0` → today's formulas). `workerMinutes` and `lateMinutes` keep their signatures and results (office uses `lateMinutes`); `violations(...)` gains the schedule and `window` as trailing parameters with a default that refuses out < in (so `DayRulesTest:56-57` keeps passing).

- [ ] **Step 1: Failing tests** in `DayRulesTest`, one table-driven `test_shift_minutes_vectors` (data provider; `late/ot/early` for `W = 240`):
  `00:00-08:00 in 23:50 out 08:00` → 0/0/0 · `20:00-04:00 in 00:30 out 05:00` → 270/60/0 · `23:50-08:00 in 00:10 out 08:00` → 20/0/0 · `23:50-08:00 in 23:50 out 08:00` → 0/0/0 · `07:00-15:00 in 23:30 out 15:00` → 990/1440/0 · `06:00-14:00 in 06:20 out 14:00` → 20/0/0 · `16:00-00:00 in 00:00 out 00:00` → 0/0/1440 · `16:00-00:00 in 16:00 out 00:30` → 0/30/0 · `06:00-03:00 in 06:00 out 03:00` (Worker-7/17) → 0/0/0 · `08:00-17:00` with in/out `08:20/17:00` → 20/0/0, `17:30/18:00` → 570/60/0, `21:00/23:00` → 780/360/0, `03:00/11:00` → 0/0/360 · `08:00-08:00 in 08:10 out 17:00` (L = 0) → 10/540/0. Also `test_is_night_shift`: 00:00-08:00, 20:00-04:00, 03:00-11:00, 23:50-08:00, 06:00-03:00 true; 08:00-16:00, 07:00-15:00, 06:00-14:00, 07:00-16:00, 04:00-12:00, 16:00-00:00 false; `test_window_zero_and_720`; `test_non_night_shift_identical_to_today` (loop a 30-minute grid of non-night shifts/in/out against the old formulas, 0 differences); `test_violations_engineer_out_before_in_refused_on_day_shift_allowed_on_night_shift`.
  Update `DayRulesTest:93` (old 1430/1440 → 0/0 via `shiftMinutes`), leave `:76-81`, `:90-93` as they are (no `early` key added to `workerMinutes`).
- [ ] **Step 2:** Run `... phpunit --filter DayRulesTest`; FAIL.
- [ ] **Step 3:** Implement the three functions and the `violations` parameters.
- [ ] **Step 4:** PASS. **Step 5:** commit.

### Task 3.3: Callers (write path, engines, hint)

**Files and edits:**
- `AttendanceDays.php`: `:391` late through `arrival` with the day's shift (`EffectiveDays::fieldShift`, computed at `:367`,`:389`), `:374-378` bulk default fills the shift's own times when `isNightShift`, `:397` (`$out < $in ? null`) stays null only when the shift is not a night shift, `:402` and `assertRules` (`:525`) receive the shift and the window, `:536` `violations` with the schedule.
- `SiteWorkbookImport.php:230` (`$times[1] >= $times[0]`) true also for a night shift; `:233` as is.
- `MonthlyFieldEngine.php:88-93` early flag and `:128,130` late/OT from `shiftMinutes` (window from `Rates::$nightWindow`); `DayLaborerEngine.php:60-63` early flag from `shiftMinutes`; `EffectiveDays.php:180` hint from `shiftMinutes`; `SiteDay.php` payload gains `night_shift_window` next to `fieldShift` (`:134`).
- Tests: `MonthlyFieldEngineTest::test_permanent_worker_night_shift_day` (cases 2 and 3: lateness money per table, no `early_departure` flag; engineer with stored late 270 and HR-approved OT 60), `DayLaborerEngineTest::test_no_early_flag_when_out_clock_before_scheduled_out_on_night_shift` (`23:50-08:00`, in 23:50, out 08:00 and `20:00-04:00`, in 20:00, out 04:00: no flag; `16:00-00:00` out 23:00: flag stays), `AttendanceDaysTest`: `test_engineer_night_day_saves_late_270_ot_60_when_hr_writes_departure`, `..._ot_0_when_site_manager_writes_and_approval_setting_is_1`, `test_bulk_present_fills_2000_and_0400`, `test_day_shift_typo_out_before_in_still_refused`, `test_stale_version_409`, `test_locked_period_refused`; `SiteWorkbookImportTest`: night row sends OT; existing `:320,646,1000` and `AttendanceDaysTest:127` stay as they are; `SiteDayTest::test_payload_carries_shift_end_and_night_window`; `PayrollOctoberTest` unchanged and green (Worker-7/17 2026-09-27 identical).

- [ ] **Step 1:** Write the failing tests above. **Step 2:** run the filtered files; FAIL. **Step 3:** make the edits listed. **Step 4:** run the filtered files plus `PayrollOctoberTest`; PASS. **Step 5:** commit `feat: shifts that cross midnight are computed by the system`.

### Task 3.4: Docs and UI port

**Files:** `docs/calculations.md` (new §2c per spec §3.4 with the `W`-based rule and the four-case table, §0 settings list gains `night_shift_window_minutes` 240, §2b rows `:142-143`, §2 `:96-99`, §3 `:157-164` replaced, §13 two bullets, §14 W11 `:363`), `docs/client-questions.md` q14 note; `frontend/src/lib/site-day.ts` (`:113` late count, `:139` `arrivalDiff`, `:142` `departureDiff` use a TS port of `shiftMinutes`/`isNightShift` taking the window from the payload; type `night_shift_window` at `:10`), `site-day-row.tsx:66,68`, `frontend/src/lib/site-day.test.ts`.
- Shared-file edit: the locale keys from Task 3.1 (if not already merged).

- [ ] **Step 1:** `site-day.test.ts`: `shift minutes vectors match DayRulesTest` (the same table as Task 3.2 as data), `night shift shows no hours late or early on the site day screen`. FAIL. **Step 2:** port; PASS.
- [ ] **Step 3: `verify-hrms` screenshots:** site manager day screen with a night-shift worker (case 2: late 4 h 30, no early flag), a day-shift worker unchanged; 375 and 1024 and 1440 (mobile-first screen); ar and en; light and dark. Settings page: new field (1440, ar and en, light and dark).
- [ ] **Step 4:** Gate list; PR description states "no figure moves in October; Worker-7/17 identical".

---

# PR 4: Q3 day laborer transport switch (`feature/day-laborer-transport-switch`), spec §4

### Task 4.1: Backend data, resolution, API

**Files:**
- Create: migration `2026_12_08_100000_create_employee_transport_changes.php` (table per spec §4.3: `standardColumns()`, `employee_id` FK, `effective_from` date, `takes` boolean, `unique(employee_id, effective_from)`; plus permissions `transport.set.all` (HR, developer) and `transport.set.own` (site manager) with grants, pattern `2026_11_19_000002_create_fare_change_requests.php`); `backend/app/Modules/Sites/Infrastructure/Eloquent/EmployeeTransportChange.php` (`Audited`, `HasStandardColumns`); `backend/app/Modules/Sites/Presentation/TransportController.php`; `backend/app/Modules/Sites/Application/TransportSwitch.php` (use case).
- Modify: `FareLookup.php` (`inForce` `:47-59` loads the changes, `forDay` `:67-75`, `describe` `:27-38`: a day laborer whose latest row on the date has `takes = false` → `source 'not_taken'`, amount `'0'`, before override and default), `PayrollInputs.php:191-205` and `:102-104` (`not_taken` is found with 0, no `no_fare` flag), `FareService::team/siteTeam` (`takes_transport` for day laborers, `null` otherwise; no wage field), `Notifier` use for kind `transport_changed` (ids and site name only, `notifyOnce`, to every `transport.set.all` holder, only on a manager's change).
- **Shared-file edit (ours, listed in the PR):** `backend/routes/api.php`, in the Sites group near the fare routes (`:150-158`): `Route::put('employees/{employee}/transport', [TransportController::class, 'set'])` behind `transport.set.all|own` and `employee.scope`.
- Tests (all new): `backend/tests/Unit/FareLookupTest.php`, `backend/tests/Feature/DayLaborerPayrollTest.php` (or into `PayrollComputeServeTest`), `TransportApiTest.php`, `SiteFaresPayloadTest.php`.

**Interfaces:**
- Produces: `PUT /api/v1/employees/{employee}/transport` body `{ takes: bool, effective_from: date }` → the row and the worker's current value; error codes `transport_not_for_type` (422), locked period 423. `FareLookup` result `source: 'not_taken'`. Team payload row field `takes_transport: bool|null`.

- [ ] **Step 1: Failing tests.** `FareLookupTest`: `test_not_taken_from_date_on_and_fare_before`, `test_no_rows_means_takes`, `test_override_and_default_ignored_when_not_taken`, `test_engineer_and_permanent_worker_unaffected`. `DayLaborerPayrollTest`: switch off on the 8th pays fares for days 1-7 only, no `no_fare` after, takes-with-no-fare still `no_fare`, net changes by exactly the unpaid fares. `TransportApiTest`: HR 200 any day laborer (any site, with or without a manager); site manager 200 own, 404/403 for another site's, an engineer, office, their own record; `transport_not_for_type` 422; locked or closed period 423 with nothing written; manager back-date refused, HR back-date in an open period 200; validation; unchanged PUT writes no audit row; changed PUT audit before/after; HR notification on a manager's change carrying no amount, none on HR's own; 401; neither permission 403. `SiteFaresPayloadTest`: manager rows carry `takes_transport` and no `daily_wage`/`salary`/`wage` anywhere.
- [ ] **Step 2:** Run each new file; FAIL.
- [ ] **Step 3:** Implement migration/model/use case/controller, `FareLookup`, `PayrollInputs`, `FareService`; `updateOrCreate` only on live rows (no soft-delete route: the unique would hit a trashed row). Reuse `FareService::assertUnlocked` with `EmployeeType::DayLaborer`.
- [ ] **Step 4:** Run the new files, `Feature/TeamFaresTest`, `Feature/SiteFareRequestsTest`, `Unit/AllowanceFareTest`, `PayrollComputeServeTest`, `PayrollOctoberTest` (unchanged); PASS; migration `down` reverses cleanly (`migrate:rollback --step=1` then `migrate`).
- [ ] **Step 5:** Commit `feat: per-worker transport switch for day laborers`.

### Task 4.2: UI slice

**Files:** `frontend/src/pages/employees.tsx` (the day laborer's profile: a transport switch and «من تاريخ», HR only, `transport.set.all`), `frontend/src/pages/team-fares.tsx` and `site-fares.tsx` (a switch per day-laborer row, own people only, «من تاريخ» defaulting to today; a «لا يأخذ مواصلات» row shows no amount), `frontend/src/components/NotificationBell.tsx` (typed union `:29-34`, map entry beside `fare_requested` at `:138-145`, kind `transport_changed`); tests: the employee profile test (HR: switch only for day laborers, sends the PUT, any site), `site-fares.test.tsx` and `team-fares.test.tsx` (switch for day laborers only, PUT, no amount when off, no wage text), `NotificationBell` test (kind renders).
- **Shared-file edit (ours, listed in the PR):** locale keys in `en.json`/`ar.json`: `transport.takes` («يأخذ مواصلات»), `transport.takes_from` («من تاريخ»), `transport.not_taken` («لا يأخذ مواصلات»), `transport.error.transport_not_for_type`, `transport.error.period_locked`; the notification text for `transport_changed` in the notification locale; `frontend/src/lib/api.ts` only if the PUT needs a helper (default: call the existing client, no edit).

- [ ] **Step 1:** Write the vitest cases above; FAIL. **Step 2:** implement; PASS.
- [ ] **Step 3: `verify-hrms` screenshots:** (a) HR employee profile of a day laborer, switch on and off with the date; (b) site manager `team-fares` and `site-fares`, a day laborer row with the switch on, one off (no amount), a refusal state (locked period); (c) the notification in the bell for HR. Each at 375, 1024, 1440; ar and en; light and dark (the manager screens are mobile-first: 375 mandatory). Confirm no wage figure appears on the manager screens.
- [ ] **Step 4:** `docs/calculations.md` §4 line 182 (spec §4.4), `hrms-module-plan.md` line 103, `client-questions.md` q3. Gate list. Run `security-review` (permissions, row scope) and `code-review` before merge.

---

## Self-review

- Spec coverage: §1 → Tasks 1.1-1.2; §2 → 2.1-2.2; §3 (rule, setting, callers, UI, docs, tests, limits) → 3.1-3.4; §4 (HR profile and manager screens, data, resolution, API, notification, docs) → 4.1-4.2; §5 order → Global Constraints; owner decisions of 2026-12-06 are in the spec and drive the numbers here (666.67, 240, case 2 = 270/60).
- Named types are consistent: `Rates::$towerDivisor` (Q27), `Rates::$nightWindow` (Q28), `DayRules::shiftMinutes/isNightShift/arrival(…, int $window)`, `takes_transport`, `not_taken`.
- Not in the plan on purpose: backfill of stored night days (spec §3.3), a request/approve flow for transport (alternative B), late permissions across midnight.
