# Advances Ledger Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Installments, repayments, balances and an override-aware deduction for advances, read by all three payroll engines from one reader.

**Architecture:** Two tables (`employee_advances`, `advance_repayments`) in the Payroll module; a pure `Domain\AdvanceSchedule`; `Application\AdvanceLedger` (read) and `AdvanceWrites` (write); the engines take `$entry['advances']` from the reader through `PayrollSheet`. The day's `advance_amount` stays the disbursement record. Slice 1 is the backend (plus one frontend cell change); Slice 2 is the «السلف» tab and the open-balances list.

**Tech Stack:** Laravel 13 / PHP 8.4, PostgreSQL 17, bcmath strings, PHPUnit 12; React 19 + Vite + TS, react-i18next, Vitest.

**Spec:** `docs/superpowers/specs/2026-11-28-advances-ledger-design.md` (settled 2026-11-28). Read it, `CLAUDE.md`, `backend/CLAUDE.md`, `frontend/CLAUDE.md`, `docs/coding-standards.md` first. Section names below ("Algorithm step 4", "Write rules") refer to the spec.

## Global Constraints

- Work only in the worktree on branch `claude/advances-ledger`; never touch the owner's main checkout, other worktrees or the main docker stack. Backend commands only as `bash .claude/gate-adv/wt-run.sh <cmd>` (one test run at a time); gate command `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit` (`php artisan test` warns without `backend/.env`). Do not create `backend/.env`.
- Money: bcmath decimal strings, `NUMERIC(18,6)`, never floats, no intermediate rounding (use `Money`/`Decimal`); display rounds to 2 decimals only. Business numbers are settings, not literals (120 is a validation bound, not a setting).
- Time zone `Africa/Cairo`, store UTC. Every create/update/delete writes an audit entry with before/after (`Audited` trait). A closed/locked period is read-only (`PeriodGuard::assertOpen`, 423 `period_locked`).
- Every UI string through i18n keys in both `ar` (RTL, default) and `en`; terms from `CONTEXT.md`.
- October 2026 must not move: `PayrollOctoberTest` passes unedited, `expected-differences.json` and `docs/reports/2026-10-excel-differences.md` stay byte-identical (`git diff --exit-code` on both).
- Permissions are checked by name (`payroll.view.all`, `payroll.manage.all`), never by role; a site manager is 403 on every route and sees nothing of the ledger.
- Follow `ponytail`, `karpathy-guidelines`, `docs/coding-standards.md` (modules `Domain/Application/Infrastructure/Presentation`, deptrac). Shared files (`backend/routes/api.php`, `frontend/src/App.tsx`, `AppLayout.tsx`, locale files, `lib/api.ts`, `lib/query.ts`, `components/ui/*`) are owner's side; this session is the owner's side and may edit them.
- Tests first for every task; payroll logic ships with PHPUnit before merge. Do not commit `CLAUDE_HANDOFF.md`; commit only when the controller says so (the per-task "commit" step is for the executor under the controller's go-ahead).
- Installment rule (Algorithm step 3): scheduled installment = `bcdiv(B, m, 6)` when `m > 1`, else `B`; 100 / 3 gives 33.333333, 33.333333, 33.333334. Override = the amount deducted, shared oldest first (step 4); override above the balance is 422 `advances_override_exceeds_balance`.
- Backend gates (from `backend/CLAUDE.md`, run through `wt-run.sh`): `php vendor/bin/phpunit`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, `composer deptrac`. Frontend gates (from `frontend/CLAUDE.md`, in `frontend/`): `npm run test`, `npm run lint`, `npm run build`.

## Review Focus

1. Two advances due in one period with an override lower than the total (oldest first, youngest gets less; nothing negative).
2. An override on the last installment, or a period after `n`, with a balance left (chain continues until 0; never a lost remainder).
3. A repayment dated mid-period, on the period's last day, and one larger than the balance (422).
4. A type change mid-plan, a leaver, and a gap in the type history (chain keeps the last type held).
5. Concurrent writes on one employee (advisory lock; stale `version` is 409) and a bulk day save that hits the repayments guard (whole bulk aborts, 409, no 500).

## File Map

Backend (`backend/`):
- Create `database/migrations/2026_11_28_000001_create_advances_ledger.php`: tables, constraints, office data move, drop `payroll_entries.advances`.
- Create `app/Modules/Payroll/Domain/AdvanceSchedule.php`: pure installment and override-allocation functions.
- Create `app/Modules/Payroll/Infrastructure/Eloquent/{EmployeeAdvance,AdvanceRepayment}.php`.
- Create `app/Modules/Payroll/Application/AdvanceLedger.php` (read), `AdvanceWrites.php` (write), `AdvanceRefused.php` (422/409 codes).
- Create `app/Modules/Payroll/Presentation/AdvanceController.php`, `AdvanceRules.php`.
- Modify `PayrollSheet.php`, `PayrollInputs.php`, `PayrollRules.php`, `MonthlyFieldEngine.php`, `DayLaborerEngine.php`, `Infrastructure/Eloquent/PayrollEntry.php`.
- Modify `app/Modules/Attendance/Domain/AttendanceRefusal.php`, `backend/lang/{ar,en}/errors.php`, `app/Modules/Employees/Application/EmployeeOpenItems.php`, `EmployeeService.php`, `app/Providers/AppServiceProvider.php`, `routes/api.php`.
- Tests in `tests/Unit/AdvanceScheduleTest.php`; `tests/Feature/{AdvanceMigrationTest,AdvanceLedgerTest,AdvanceWritesTest,AdvanceApiTest,AdvanceTerminationTest,AdvanceDayFollowsPlanTest,AdvanceOverrideTest,AdvanceOctoberTest}.php`; edits to `PayrollApiTest.php`, `PayrollSheetTest.php`, `DayLaborerEngineTest.php`, `MonthlyFieldEngineTest.php`.

Frontend (`frontend/src/`): Slice 1 edit `pages/payroll.tsx` (+ `payroll.test.tsx`); Slice 2 create `pages/employee-advances.tsx`, `pages/employee-advances.test.tsx`, `pages/open-advances.tsx`, `lib/advances.ts`; edit `App.tsx`, `locales/ar.json`, `locales/en.json`, the employee page's tab list.

Docs: `docs/calculations.md`, `CONTEXT.md`, `docs/hrms-module-plan.md`, `docs/superpowers/specs/2026-11-09-payroll-engines-design.md`, `docs/client-questions.md`.

---

# Slice 1: backend (plus the payroll.tsx cell)

### Task 1: Migration, models and office data move

**Files:**
- Create: `backend/database/migrations/2026_11_28_000001_create_advances_ledger.php`, `backend/app/Modules/Payroll/Infrastructure/Eloquent/EmployeeAdvance.php`, `AdvanceRepayment.php`
- Modify: `backend/app/Modules/Payroll/Infrastructure/Eloquent/PayrollEntry.php` (drop `advances` from fillable/casts)
- Test: `backend/tests/Feature/AdvanceMigrationTest.php`

**Interfaces:**
- Produces: models `EmployeeAdvance` (`employee_id, source ('manual'|'day'), date, amount?, installments, note?, legacy_entry_id?, version`) and `AdvanceRepayment` (`employee_id, advance_id, date, amount, note?, version`), both `Audited`, `standardColumns()`, soft delete. Spec "Data".

- [ ] **Step 1: Write the failing tests** in `AdvanceMigrationTest`: `test_check_constraints_refuse_bad_rows` (manual with null amount, day with amount, installments 0 and 121, bad source all throw `QueryException`); `test_day_plan_is_unique_per_employee_and_date`; `test_two_manual_advances_on_one_date_are_allowed`; `test_office_entry_advances_become_manual_advances` (seed an office `payroll_entries` row with advances 750 through the migration's data step, run it, assert one manual row `date = period_start, installments 1, amount 750, legacy_entry_id` set, and the `payroll_entries.advances` column gone); `test_down_restores_the_column` (rows with `legacy_entry_id` copied back); `test_non_office_row_with_advances_aborts_the_migration_naming_the_row_id`. Put the data move in a static method the test can call against a fixture, as `SaturdayLeaveCodeMigrationTest` does for its migration.
- [ ] **Step 2: Run** `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit --filter=AdvanceMigrationTest`. Expected: FAIL (no tables).
- [ ] **Step 3: Implement** the migration per spec "Office data migration" (create tables with checks and indexes from "Data", move office rows, drop `payroll_entries_advances_check` and the column, `down()`), and the two models modelled on `PayrollEntry.php` (`Audited`, casts for money as strings).
- [ ] **Step 4: Run** the filter, then the whole `PayrollSheetTest`/`PayrollApiTest` are expected to FAIL on the dropped column until Task 7; that is fine here, note it in the report. Expected: `AdvanceMigrationTest` PASS.
- [ ] **Step 5: Commit** `git add backend/database backend/app/Modules/Payroll/Infrastructure backend/tests/Feature/AdvanceMigrationTest.php && git commit -m "feat(payroll): advances ledger tables and office data move"`

### Task 2: AdvanceSchedule (pure domain)

**Files:**
- Create: `backend/app/Modules/Payroll/Domain/AdvanceSchedule.php`
- Test: `backend/tests/Unit/AdvanceScheduleTest.php`

**Interfaces:**
- Produces: `AdvanceSchedule::installment(string $balance, int $remaining): string` (bcdiv truncated to 6 when `$remaining > 1`, else the balance; never below `'0'`), and `AdvanceSchedule::allocate(string $override, array $advances): array<string,string>` where `$advances` is `list<array{id: string, scheduled: string, balance: string}>` already ordered oldest first, returning the amount deducted per id (step 4 a and b: each takes `min(scheduled, left)`, then the excess goes in order up to `balance - taken`; sum equals the override unless the balances run out).

- [ ] **Step 1: Write the failing tests:** `test_100_over_3_is_33_333333_33_333333_33_333334` (walk `installment` with B = 100, 66.666667, 33.333334 and m = 3,2,1; sum is exactly 100); `test_n_one_is_the_whole_amount`; `test_even_division`; `test_never_negative`; `test_allocate_lower_override_takes_oldest_first` (two advances scheduled 100 and 50, override 120 gives 100 and 20); `test_allocate_excess_goes_to_oldest_balances` (scheduled 100/50, balances 300/200, override 200: 100 and 50 scheduled, the excess 50 goes to the oldest, giving 150 and 50); `test_allocate_excess_capped_by_balance`; `test_allocate_zero_override`.
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceScheduleTest`. Expected: FAIL (class not found).
- [ ] **Step 3: Implement** both static methods with `Money`/bcmath only; no framework imports (deptrac Domain rule).
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advance schedule and override allocation"` (add the two files).

### Task 3: AdvanceLedger reader, schedule without repayments or overrides

**Files:**
- Create: `backend/app/Modules/Payroll/Application/AdvanceLedger.php`
- Test: `backend/tests/Feature/AdvanceLedgerTest.php`

**Interfaces:**
- Consumes: `AdvanceSchedule`, `Period::containing(EmployeeType, date)` (`Period.php:19`), `Employment::typeOn`, the roster rows `PayrollSheet::lines` holds.
- Produces: `AdvanceLedger::dueForPeriod(Period $p, array $employees): array<string,string>` (employee id => decimal string, `'0'` when none; one query per table). Internally a per-employee chain walk `schedule(employeeId): list<advance rows with periods>` that Tasks 4 and 5 extend (steps 1, 2, 3, 5, 6 only here).

- [ ] **Step 1: Write the failing tests:** office manual 100 / 3 across calendar months (month 1, 2, 3 due 33.333333, 33.333333, 33.333334); engineer across the 25th/26th; day laborer across 15th/16th; across a year end; first installment in the advance's own period; an advance whose chain does not reach `$p` adds 0; two advances due in one period sum; a day advance with no row is one payment in its own period (date range, not chain); a day plan row with `installments = 3` follows the day's current `advance_amount`; a plan row whose day holds no advance is ignored; query count for a 30-employee sheet is constant (assert via `DB::getQueryLog` that the count does not grow with employees).
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceLedgerTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `AdvanceLedger` (constructor-injected like `PayrollSheet`), reading attendance days with `advance_amount` not soft-deleted for the unplanned day advances.
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advance ledger reader, schedule and periods"`.

### Task 4: Reader, repayments and type changes

**Files:**
- Modify: `AdvanceLedger.php`; Test: `AdvanceLedgerTest.php`

**Interfaces:**
- Consumes: Task 3's chain walk. Produces: repayment handling in the walk (Algorithm step 3: `B_k` subtracts repayments dated on or before `P(k).end`), and the type-change chain rule (step 2).

- [ ] **Step 1: Write the failing tests:** a repayment in period 1 lowers installment 1 itself; mid-plan re-spread over the remaining count; two repayments; a repayment clearing the balance zeroes every later installment; repayment dated on the last day of a period counts in that period; deleting (soft) a repayment restores the schedule; engineer to office mid-plan continues in calendar months; day laborer to engineer; a leaver keeps the last type held.
- [ ] **Step 2: Run** the filter. Expected: new tests FAIL.
- [ ] **Step 3: Implement** the repayment query (one for the employees) and the chain's type lookup.
- [ ] **Step 4: Run** `AdvanceLedgerTest` and `AdvanceScheduleTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advance repayments and type change in the reader"`.

### Task 5: Reader, overrides, balance, ledger and open balances

**Files:**
- Modify: `AdvanceLedger.php`; Test: `AdvanceLedgerTest.php`

**Interfaces:**
- Consumes: `PayrollOverride` (live rows with `component = 'advances'`, keyed employee, `employee_type` (group), `period_start`), `AdvanceSchedule::allocate`.
- Produces: `AdvanceLedger::ledger(string $employeeId, string $asOf): array` (shape in spec "The reader"; each schedule row also carries `deducted` and `overridden: bool`), `balances(?string $asOf): list<array{employee, balance}>`, `balanceDueAt(string $employeeId, Period $p): string` (Σ balance due by the period's end, used by Task 8), `remainingAfter(string $employeeId, string $date): list<array{kind:'advance_balance', id: string, amount: string}>` (periods up to and including the one holding `$date`, overrides included). `dueForPeriod(p)` now takes overrides of periods before `p` into account (Algorithm step 4: the chain is walked per employee, all advances together, oldest first by date, created_at, id).

- [ ] **Step 1: Write the failing tests:** `test_override_lower_than_due_re_spreads` (100 / 3 office, period 1 override 10: period 2 due 45, period 3 45); `test_override_on_last_installment_carries_to_next_period`; `test_override_across_two_advances_allocates_oldest_first`; `test_override_above_total_due_goes_to_oldest_balances`; `test_period_p_own_override_is_not_applied_by_dueForPeriod`; `test_balance_counts_overrides_up_to_its_date`; `test_balance_as_of_counts_unended_period_as_owed`; `test_ledger_marks_overridden_period_and_shows_deducted_amount`; `test_unplanned_day_advance_joins_the_chain_after_an_override`; `test_balances_lists_only_employees_who_owe`; `test_remainingAfter_counts_the_override_of_the_period_holding_the_date`; `test_remainingAfter_count1_advance_is_zero`.
- [ ] **Step 2: Run** the filter. Expected: FAIL.
- [ ] **Step 3: Implement** the per-employee joint walk; one override query for the employees asked about.
- [ ] **Step 4: Run** `AdvanceLedgerTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advance overrides, balances and ledger read"`.

### Task 6: AdvanceWrites (add, plan, repayment, delete)

**Files:**
- Create: `backend/app/Modules/Payroll/Application/AdvanceWrites.php`, `AdvanceRefused.php` (a `RuntimeException` with `code` and status, rendered like `ConcurrencyConflict` in `bootstrap/app.php`; add the render entry and `lang/{ar,en}/errors.php` strings)
- Test: `backend/tests/Feature/AdvanceWritesTest.php`

**Interfaces:**
- Consumes: `AdvanceLedger`, `PeriodGuard::assertOpen`, `ConcurrencyConflict`, advisory lock pattern of `LeaveRequestLock::forEmployee` (key `advances:<employeeId>`).
- Produces: `addAdvance(string $employeeId, string $date, string $amount, int $installments, ?string $note): array`, `setPlan(string $employeeId, ?string $advanceId, ?string $day, int $installments, ?int $version): array`, `addRepayment(string $employeeId, ?string $advanceId, ?string $day, string $date, string $amount, ?string $note): array`, `deleteAdvance(string $employeeId, string $advanceId, string $reason, int $version): array`, `deleteRepayment(string $employeeId, string $repaymentId, string $reason, int $version): array`; each returns `AdvanceLedger::ledger(...)`. Errors: 422 `employee_not_employed`, `repayment_exceeds_balance`, `advance_has_repayments`; 409 `concurrency_conflict`; 423 `period_locked` (existing `AttendanceRefused` PeriodLocked path from `PeriodGuard`).

- [ ] **Step 1: Write the failing tests:** add manual advance (audit CREATED with after values); date before hire / after termination / future date is refused; `setPlan` on a day advance creates the plan row, `installments = 1` deletes it; stale version 409; two concurrent first plans on one day advance, one wins (second sees null version mismatch); repayment above balance on its date is `repayment_exceeds_balance`; repayment date before the advance or in the future refused; delete advance with repayments is `advance_has_repayments`; delete repayment restores schedule and audits the reason; **freeze**: a plan change or repayment altering an installment in a locked period is 423 and writes nothing, one that leaves locked periods untouched passes; a locked period waits for an open write (lock order as `PeriodGuard`).
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceWritesTest`. Expected: FAIL.
- [ ] **Step 3: Implement** per spec "Write rules": one transaction, advisory lock, version check, derive due-per-period before and after, `assertOpen` for every changed period, save (the `Audited` hooks audit), deletes put the reason in the UPDATED before the soft delete (`PayrollSheet::revertOverride` is the pattern).
- [ ] **Step 4: Run** `AdvanceWritesTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advance writes with freeze, versions and audit"`.

### Task 7: Engines, PayrollSheet and the office entry (October stays put)

**Files:**
- Modify: `backend/app/Modules/Payroll/Domain/MonthlyFieldEngine.php:54`, `DayLaborerEngine.php:38`, `Application/PayrollSheet.php` (`AMOUNTS` :36, `lines` :159-190, `engineEntry` :255), `PayrollInputs.php`, `Presentation/PayrollRules.php:19`, `frontend/src/pages/payroll.tsx:28`, `frontend/src/pages/payroll.test.tsx`
- Test: edit `tests/Feature/PayrollApiTest.php:31,39,199-205`, `PayrollSheetTest.php` (office part), `tests/Unit/DayLaborerEngineTest.php:125`, `MonthlyFieldEngineTest.php:225` (feed `entry['advances']`, same expected numbers); create `tests/Feature/AdvanceOctoberTest.php`

**Interfaces:**
- Consumes: `AdvanceLedger::dueForPeriod`. Produces: engines use `$entry['advances'] ?? '0'`; `PayrollSheet::lines` calls `dueForPeriod($p, $employees)` once and always passes the value in the engine entry; the line's `entry` no longer carries `advances`; `advances` on an office entry body is 422 `payroll_field_not_used`; an Advances override is allowed for every type; the payroll sheet's advances cell is read-only for every type (link to the employee's «السلف» tab; key `advances.tab` can be added in Slice 2, here only the read-only cell and the dropped office input).

- [ ] **Step 1: Write the failing tests:** `AdvanceOctoberTest::test_due_for_period_equals_the_days_advance_sum_for_every_october_person` (all three October workbooks' people, both groups); `PayrollApiTest`: office entry with `advances` is 422 `payroll_field_not_used`, an Advances override works for office; engine unit tests edited to feed the entry (they fail first because the engines still sum days); `payroll.test.tsx`: the advances cell is read-only for every type and not an input for office.
- [ ] **Step 2: Run** `... phpunit --filter='AdvanceOctoberTest|PayrollApiTest|PayrollSheetTest|DayLaborerEngineTest|MonthlyFieldEngineTest'` and `cd frontend && npm run test -- payroll`. Expected: FAIL.
- [ ] **Step 3: Implement** the one-line engine changes (the per-day `parts['advances']` stay), the `PayrollSheet`/`PayrollInputs`/`PayrollRules` edits, the frontend cell.
- [ ] **Step 4: Run** the full `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit` (expected: `PayrollOctoberTest` PASS unedited), `git diff --exit-code -- backend/tests/**/expected-differences.json docs/reports/2026-10-excel-differences.md` (no diff), and in `frontend/`: `npm run test`, `npm run lint`, `npm run build` (all clean).
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): engines read the advances ledger"`.

### Task 8: Override rule (422 `advances_override_exceeds_balance`)

**Files:**
- Modify: `backend/app/Modules/Payroll/Application/PayrollSheet.php:124` (`addOverride`), `lang/{ar,en}/errors.php`
- Test: `backend/tests/Feature/AdvanceOverrideTest.php`

**Interfaces:**
- Consumes: `AdvanceLedger::balanceDueAt`, `AdvanceRefused`. Produces: `addOverride` for component `advances` takes the employee's advisory lock, refuses an amount above `balanceDueAt` with 422 `advances_override_exceeds_balance`; the existing guards and `revertOverride` are unchanged.

- [ ] **Step 1: Write the failing tests:** override above the balance is 422 and writes nothing; override equal to the balance passes; an advance with no ledger row (no day advance, no manual) cannot be overridden above 0; override of another component is untouched; after a valid override the next period's due is re-spread (integration with Task 5); the termination check counts the override (assert via `remainingAfter`).
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceOverrideTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the check inside `addOverride` before `PayrollOverride::create`.
- [ ] **Step 4: Run** `AdvanceOverrideTest`, `PayrollApiTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): refuse an advances override above the balance"`.

### Task 9: API routes, controller and permissions

**Files:**
- Create: `backend/app/Modules/Payroll/Presentation/AdvanceController.php`, `AdvanceRules.php`
- Modify: `backend/routes/api.php` (group beside `:200-206`)
- Test: `backend/tests/Feature/AdvanceApiTest.php`

**Interfaces:**
- Consumes: `AdvanceLedger`, `AdvanceWrites`. Produces: the seven routes of spec "API" under `/api/v1/advances` (`GET employees/{employee}`, `GET open`, `POST employees/{employee}/advances`, `PUT employees/{employee}/plan`, `POST employees/{employee}/repayments`, `DELETE employees/{employee}/advances/{advance}`, `DELETE employees/{employee}/repayments/{repayment}`), `permission:payroll.view` for GET and `permission:payroll.manage` for writes, `whereUuid` on every id, `ApiEnvelope::single`, money as 6-decimal strings; `installments` is `integer:strict` 1 to 120, `PUT plan` takes exactly one of `advance_id` or `day`.

- [ ] **Step 1: Write the failing tests:** HR and developer write; CEO reads and is 403 on writes; a site manager is 403 on every route (and never 404 first); bad UUID 404; unknown employee 404; per-field 422s; `PUT plan` with both or neither of `advance_id`/`day` is 422; stale version 409; locked period 423 with the period in `details`; `GET open` paginated and searchable by `q`; response shapes as the spec; nothing of the ledger in any site-manager payload.
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceApiTest`. Expected: FAIL.
- [ ] **Step 3: Implement** controller, rules and routes (body validated before lookup, as `PayrollController`).
- [ ] **Step 4: Run** `AdvanceApiTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advances API"`.

### Task 10: Termination open items

**Files:**
- Modify: `backend/app/Modules/Employees/Application/EmployeeOpenItems.php` (optional `?string $date = null`), `EmployeeService.php:214,602-610` (pass the termination date), `backend/app/Providers/AppServiceProvider.php:49` (second listener)
- Test: `backend/tests/Feature/AdvanceTerminationTest.php`

**Interfaces:**
- Consumes: `AdvanceLedger::remainingAfter`, the employee advisory lock. Produces: `EmployeeOpenItems` carries the date; the Payroll listener adds `advance_balance` items (`amount` as a 6-decimal string) so `EmployeeHasOpenItems` 409 `employee_has_open_items` lists them with the leave items.

- [ ] **Step 1: Write the failing tests:** a balance after the last period is 409 listing `advance_balance`; a count-1 advance does not block; recording the repayment clears it; an override counted in the period holding the date; an installment due in the final period is not open; existing Leave open-item tests still pass.
- [ ] **Step 2: Run** `... phpunit --filter='AdvanceTerminationTest|EmployeesApiTest'`. Expected: FAIL.
- [ ] **Step 3: Implement** the optional date, the pass-through and the listener.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(employees): a remaining advance balance holds back a termination"`.

### Task 11: Day follows the plan (listener and refusal)

**Files:**
- Modify: `backend/app/Modules/Attendance/Domain/AttendanceRefusal.php` (case `AdvanceHasRepayments = 'advance_has_repayments'` in the 409 arm of `status()`), `lang/{ar,en}/errors.php`, `AppServiceProvider.php` (Eloquent listener on `AttendanceDay` saving/deleting, next to the Leave ones `:46-49`)
- Test: `backend/tests/Feature/AdvanceDayFollowsPlanTest.php`

**Interfaces:**
- Produces: listener throwing `AttendanceRefused(AttendanceRefusal::AdvanceHasRepayments)` when the day's advance goes from a value to null/0, the day is soft-deleted, or the advance drops below the sum of repayments on its plan row; otherwise it soft-deletes the day plan row (audited, reason «حُذفت السلفة من اليوم»); never creates a plan row; ignores the `AttendanceLocks` restore (`AttendanceLocks.php:103-106`) unless it drops an advance that has a plan.

- [ ] **Step 1: Write the failing tests:** amount changes, schedule follows; day cleared drops the plan row (audited); clear with repayments is 409 `advance_has_repayments`; lowering the amount below the repayments is 409, lowering above passes; soft-deleted day behaves as clear; `bulk` with one such day aborts whole with 409 (no 500, nothing written); `save` and `clear` reach the same refusal; a lock restore with no plan does not fire; a day with no plan row never gets one.
- [ ] **Step 2: Run** `... phpunit --filter=AdvanceDayFollowsPlanTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the case, strings and listener.
- [ ] **Step 4: Run** `AdvanceDayFollowsPlanTest` and `--filter=Attendance`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): a planned day advance follows its day"`.

### Task 12: Docs in the same PR

**Files:**
- Modify: `docs/calculations.md` (§6 the schedule: first period, chain, step 3 rule, repayment, override as amount deducted, oldest first, balance as of a date, type change, freeze, termination; W9 and W10: the day's advance is the disbursement, deduction from §6; §§1, 2, 3, 4 say "advance installment = §6"), `CONTEXT.md` (Advance, Advances ledger سجل السلف, Installment, Repayment سداد, Balance; Payroll entry loses office advances), `docs/hrms-module-plan.md` (Release 2 item 3 status line, item 2 status line, open-items sentence, office advance in the engines section), `docs/superpowers/specs/2026-11-09-payroll-engines-design.md` ("Amended 2026-11-28" on the advances paragraph and non-goal), `docs/client-questions.md` (R29 line: opening balance typed as a manual advance at go-live, still the client's call).

- [ ] **Step 1:** write each edit; no code.
- [ ] **Step 2: Verify** `grep -n "advances" docs/calculations.md | head` shows §6 and W9/W10 updated, and no remaining "typed on the office entry" statement: `grep -rn "payroll_entries.advances\|office.*advances" docs/calculations.md docs/hrms-module-plan.md` returns only the amended lines.
- [ ] **Step 3: Commit** `git commit -m "docs: advances ledger in calculations, glossary and module plan"`.

### Task 13: Slice 1 gate

- [ ] **Step 1:** `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit`. Expected: all pass (baseline 1289 tests + new), `PayrollOctoberTest` passing, no edits to it.
- [ ] **Step 2:** `git diff --exit-code origin/main -- docs/reports/2026-10-excel-differences.md` and the `expected-differences.json` path: no diff.
- [ ] **Step 3:** `bash .claude/gate-adv/wt-run.sh vendor/bin/pint --test`, `... vendor/bin/phpstan analyse`, `... composer deptrac`: clean.
- [ ] **Step 4:** in `frontend/`: `npm run test`, `npm run lint`, `npm run build`: clean.
- [ ] **Step 5:** record the output in the report; fix anything red before Slice 2.

---

# Slice 2: UI

### Task 14: API client and open-balances list

**Files:**
- Create: `frontend/src/lib/advances.ts` (typed calls for the seven routes, money as strings), `frontend/src/pages/open-advances.tsx`, `open-advances.test.tsx`
- Modify: `frontend/src/App.tsx` (route under «المرتبات»), `locales/ar.json`, `locales/en.json` (namespace `advances.*`, key parity enforced by the existing Vitest test)

- [ ] **Step 1: Write the failing test** (`open-advances.test.tsx`): renders employee, balance, next installment date; search box filters through `q`; empty state «لا توجد سلف»; a row links to the employee's tab; visible only with `payroll.view`.
- [ ] **Step 2: Run** `cd frontend && npm run test -- open-advances`. Expected: FAIL.
- [ ] **Step 3: Implement** the client and page following `employee-leave.tsx` patterns.
- [ ] **Step 4: Run** `npm run test`, `npm run lint`. Expected: pass.
- [ ] **Step 5: Commit** `git commit -m "feat(frontend): open advance balances list"`.

### Task 15: «السلف» tab, read side

**Files:**
- Create: `frontend/src/pages/employee-advances.tsx`, `employee-advances.test.tsx`
- Modify: the employee page's tab list (beside `employee-leave` and `employee-documents`), `locales/{ar,en}.json`

- [ ] **Step 1: Write the failing tests:** the tab renders only with `payroll.view` (by permission name); header shows the balance (red when above 0) and the as-of date; table rows (date, source «على اليوم»/«يدوية», amount, installments, repaid, balance); a row opens its installments (number, period, amount, status deducted/due, a mark when overridden); a day advance with no plan shows «دفعة واحدة»; loading skeleton, empty state, 403 never renders the tab.
- [ ] **Step 2: Run** `npm run test -- employee-advances`. Expected: FAIL.
- [ ] **Step 3: Implement** the read view (amounts display-rounded to 2 decimals only).
- [ ] **Step 4: Run** `npm run test`. Expected: pass.
- [ ] **Step 5: Commit** `git commit -m "feat(frontend): advances tab, read view"`.

### Task 16: «السلف» tab, actions

**Files:**
- Modify: `employee-advances.tsx`, `employee-advances.test.tsx`, `locales/{ar,en}.json`

- [ ] **Step 1: Write the failing tests:** actions only with `payroll.manage`; «تقسيط» dialog shows the derived schedule before Save (100 / 3 shows 33.33, 33.33, 33.33 as display); «تسجيل سداد» dialog (date, amount, note) previews the new schedule; add-advance dialog (date, amount, installments, note); delete with a reason (advance and repayment); a frozen 423 shows the attendance message with the period; stale 409 offers a reload; a failed save keeps the dialog open with field errors (`repayment_exceeds_balance`, `employee_not_employed`, `advance_has_repayments`).
- [ ] **Step 2: Run** `npm run test -- employee-advances`. Expected: FAIL.
- [ ] **Step 3: Implement** the dialogs; every error code has an ar/en key.
- [ ] **Step 4: Run** `npm run test`, `npm run lint`, `npm run build`. Expected: clean.
- [ ] **Step 5: Commit** `git commit -m "feat(frontend): advances tab actions"`.

### Task 17: Slice 2 gate (screenshots)

- [ ] **Step 1:** run `npm run test`, `npm run lint`, `npm run build` in `frontend/`. Expected: clean.
- [ ] **Step 2:** with the `verify-hrms` skill, capture the tab (read, dialogs, empty, frozen error) and the open-balances list at 375, 1024 and 1440 widths, Arabic and English, light and dark.
- [ ] **Step 3:** hand the screenshots to the controller for the owner's approval; do not merge before it.
