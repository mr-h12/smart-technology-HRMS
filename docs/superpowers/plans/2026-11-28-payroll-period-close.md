# Payroll Period Close Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR closes one group's payroll period into a stored snapshot, the CEO approves or refuses it, every payroll write is refused while it is frozen, and the page shows and drives it.

**Architecture:** `payroll_periods` (state, version) and `payroll_snapshots` (jsonb of the computed sheet) in the Payroll module; `PayrollGuard` mirrors `PeriodGuard` (advisory lock, shared for writers, exclusive for transitions); `PayrollSheet` splits compute from serve; `PayrollClose` owns the five transitions. Slice 1 is the backend, Slice 2 the UI.

**Tech Stack:** Laravel 13 / PHP 8.4, PostgreSQL 17, bcmath strings, PHPUnit 12; React 19 + Vite + TS, react-i18next, Vitest.

**Spec:** `docs/superpowers/specs/2026-11-28-payroll-period-close-design.md` (owner-approved 2026-11-28, binding). Read it, `CLAUDE.md`, `backend/CLAUDE.md`, `frontend/CLAUDE.md`, `docs/coding-standards.md` first. Quoted section names ("Write guards", "Snapshot") are the spec's.

## Global Constraints

- Money: bcmath decimal strings, `NUMERIC(18,6)`, never floats (also inside the snapshot jsonb and audit values); no intermediate rounding; display 2 decimals. Business numbers are settings, not literals.
- Time zone `Africa/Cairo`, store UTC. Every transition writes an audit entry with before/after (`old_values {state, version}`, `new_values {state, version, number, reason?}`) in the same transaction as the change.
- Permissions are checked by name (`payroll.close.all`, `payroll.approve.all`, `payroll.view.all`, `payroll.manage.all`), never by role. Site managers stay 403 on payroll.
- Every UI string is an i18n key in `ar` (RTL, default) and `en`; terms from `CONTEXT.md` (Payroll close, Payroll snapshot).
- `PayrollOctoberTest` passes unedited; `expected-differences.json` and `docs/reports/2026-10-excel-differences.md` stay byte-identical (`git diff --exit-code`).
- Lock order is attendance key, then the advances ledger lock (`AdvanceWrites::lock`), then the payroll key. `PayrollGuard` never takes the ledger lock. `isFrozen` is a fresh query after the lock, never cached.
- Follow `ponytail`, `karpathy-guidelines`, `docs/coding-standards.md`. Shared files (`backend/routes/api.php`, `backend/bootstrap/app.php`, `backend/lang/*`, `frontend/src/locales/*`, `frontend/src/App.tsx`, `components/ui/*`, `lib/*`) are the owner's side; this session is the owner's side and may edit them, flagged "shared" below.
- Tests first in every task. One review per PR (`code-review`; `security-review` for the permission grants in Slice 1), then the other developer. Do not commit `CLAUDE_HANDOFF.md`.
- Backend gates (`<be>` = `docker compose exec app`, or the controller's worktree wrapper; never create `backend/.env`): `<be> php vendor/bin/phpunit`, `<be> vendor/bin/pint --test`, `<be> vendor/bin/phpstan clear-result-cache` then `<be> vendor/bin/phpstan analyse`, `<be> composer deptrac`. Frontend gates (in `frontend/`): `npm run test`, `npm run lint`, `npm run build`.

## Review Focus

1. A close racing an attendance reopen on the same period, and two racing first closes (unique key): one wins, the other is 409 or 423, never two snapshots.
2. A later period already frozen while an earlier one is open: an Advances change (ledger write, Advances override add/revert, day `advance_amount` edit with a plan) that moves the later deduction is refused naming that period.
3. Snapshot round trip: trailing-zero money strings (`150.000000`), component key order, archived leavers, and an empty group (zero lines) survive close and serve.
4. The refusal reason: Arabic text, exactly 500 characters, 501 refused, whitespace-only refused.
5. Notification recipients: the actor is excluded, a developer holding both permissions is not notified of their own action, the CEO never receives `payroll_approved`.

## File Map

Backend (`backend/`):
- Create `database/migrations/2026_11_28_100001_create_payroll_close_tables.php`, `2026_11_28_100002_add_payroll_close_permissions.php`.
- Create `app/Modules/Payroll/Infrastructure/Eloquent/{PayrollPeriod,PayrollSnapshot}.php`, `Infrastructure/PayrollGuard.php`.
- Create `app/Modules/Payroll/Domain/{PayrollAuditEvents,PayrollRefusal}.php` (backed enum with `status()`), `Application/{PayrollRefused,PayrollClose}.php`, `Presentation/PayrollCloseRules.php`.
- Modify `app/Modules/Attendance/Infrastructure/PeriodGuard.php` (+`assertLocked`), `Attendance/Application/AttendanceLocks.php` (reopen), `Payroll/Application/{PayrollSheet,PayrollInputs,AdvanceWrites,AdvanceDayPlans}.php`, `Payroll/Presentation/PayrollController.php`.
- Shared: `routes/api.php`, `bootstrap/app.php`, `lang/{ar,en}/errors.php`.
- Tests: `tests/Feature/{PayrollCloseTablesTest,PayrollCloseGuardTest,PayrollComputeServeTest,PayrollCloseTest,PayrollSnapshotServeTest,PayrollTransitionsTest,PayrollCloseNotifyTest,PayrollFrozenWritesTest,PayrollFrozenAdvancesTest,PayrollCloseConcurrencyTest,PayrollCloseApiTest}.php`.

Frontend (`frontend/src/`): edit `pages/payroll.tsx`, `pages/payroll.test.tsx`, `components/layout/NotificationBell.tsx` (+test), `locales/{ar,en}.json`; create `pages/payroll-close.tsx` (banner, actions, dialogs, review card) if `payroll.tsx` would otherwise grow past reason.

Docs: `docs/calculations.md`, `CONTEXT.md`, `docs/hrms-module-plan.md`, `docs/superpowers/specs/2026-11-09-payroll-engines-design.md`, `docs/client-questions.md`.

---

# Slice 1: backend (PR 1)

Branch `claude/payroll-period-close-backend`, from `main` with this plan merged.

### Task 1: Tables and models

**Files:**
- Create: `backend/database/migrations/2026_11_28_100001_create_payroll_close_tables.php`, `PayrollPeriod.php`, `PayrollSnapshot.php` (Eloquent folder above)
- Test: `backend/tests/Feature/PayrollCloseTablesTest.php`

**Interfaces:**
- Produces: `PayrollPeriod` (`employee_type`, `period_start`, `period_end`, `state` in `open|closed|approved`, `version`), unique `(employee_type, period_start)`; `PayrollSnapshot` (`payroll_period_id` FK restrict, `number`, `data` jsonb cast to array, `closed_by`, `closed_at`, `outcome` in `pending|approved|refused|withdrawn|reopened`, `decided_by`, `decided_at`, `decision_reason`, `stale_at`), unique `(payroll_period_id, number)`. Standard columns as `attendance_locks` (`2026_10_20_000001_create_attendance_tables.php:48-60`).

- [ ] **Step 1: Write the failing tests:** `test_period_is_unique_per_group_and_start`; `test_state_check_refuses_an_unknown_state`; `test_outcome_check_refuses_an_unknown_outcome`; `test_snapshot_number_is_unique_per_period`; `test_snapshot_data_round_trips_decimal_strings` (store `'150.000000'`, read back the same string).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseTablesTest`. Expected: FAIL (no tables).
- [ ] **Step 3: Implement** the migration (check constraints for state and outcome, FK restrict) and the two models. They are not `Audited`: transitions write explicit audit rows (Task 5).
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): payroll period and snapshot tables"`

### Task 2: Permission grants

**Files:**
- Create: `backend/database/migrations/2026_11_28_100002_add_payroll_close_permissions.php`
- Test: `backend/tests/Feature/PayrollCloseTablesTest.php` (add cases)

- [ ] **Step 1: Write the failing tests:** `test_hr_and_developer_hold_close_not_approve`; `test_ceo_and_developer_hold_approve_not_close_or_manage`; `test_site_manager_holds_neither`; `test_a_role_that_holds_manage_gets_close_by_the_grant_rule` (new role with `payroll.manage.all`, rerun `up()`, assert it holds `payroll.close.all`); `test_down_deletes_both_permissions`.
- [ ] **Step 2: Run** the filter. Expected: FAIL.
- [ ] **Step 3: Implement** in the style of `2026_11_11_000002_add_payroll_permissions.php`: `close` copied to holders of `payroll.manage.all`, `approve` to holders of `leave.decide_escalated.all`; scope `all`; `down()` deletes the two. Clear the role cache in the test, as other permission-migration tests do.
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): close and approve permissions"`

### Task 3: PayrollRefused, PayrollGuard, PeriodGuard::assertLocked (shared: bootstrap, lang)

**Files:**
- Create: `PayrollRefusal.php`, `PayrollRefused.php`, `Infrastructure/PayrollGuard.php`
- Modify: `Attendance/Infrastructure/PeriodGuard.php`, `backend/bootstrap/app.php:104-106` (render beside `AttendanceRefused`, plus `dontReport`), `backend/lang/{ar,en}/errors.php`
- Test: `backend/tests/Feature/PayrollCloseGuardTest.php`

**Interfaces:**
- Produces: `enum PayrollRefusal: string { PeriodClosed = 'payroll_period_closed' (423); WrongState = 'payroll_wrong_state' (409); status(): int }`; `PayrollRefused::because(PayrollRefusal $r, array $params = [], array $details = [])` (public `reason`, `params`, `details`); `PayrollGuard::assertOpen(Period): void` (shared advisory lock `payroll:{group}:{start}`, then `isFrozen`; on frozen throws `PeriodClosed` with details `[{field:'period', code:'payroll_period_closed', message:"{group} {start}"}]`), `PayrollGuard::exclusive(Period): void`, `PayrollGuard::isFrozen(Period): bool` (row state `closed` or `approved`, fresh query); `PeriodGuard::assertLocked(Period): void` (shared attendance lock, then `AttendanceRefused::because(PeriodNotLocked)` when not locked).
- Messages: `errors.payroll_period_closed`, `errors.payroll_wrong_state` in both languages.

- [ ] **Step 1: Write the failing tests:** `test_assert_open_passes_with_no_row_and_with_state_open`; `test_assert_open_refuses_closed_and_approved_with_423_and_period_details` (exception status 423, `details[0].message === 'engineer 2026-09-26'`); `test_assert_locked_refuses_an_unlocked_period_with_422_period_not_locked`; `test_assert_locked_passes_when_locked`; `test_refusals_render_as_the_envelope_in_both_languages` (a throwing test route, `Accept-Language` ar and en: status, `code`, a message that is not the key).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseGuardTest`. Expected: FAIL (classes missing).
- [ ] **Step 3: Implement** the items above; render `PayrollRefused` like `AttendanceRefused` with `__('errors.'.$reason)`; `dontReport(PayrollRefused::class)`.
- [ ] **Step 4: Run** the filter, then `--filter=AttendanceLockTest` (unchanged). Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): payroll guard and refusals"`

### Task 4: PayrollSheet compute/serve split (no behaviour change)

**Files:**
- Modify: `PayrollSheet.php` (private `lines()` at ~:181 becomes the base of public `compute`), `PayrollInputs.php` (`rates()` and `forPeriod()` take the settings array)
- Test: `backend/tests/Feature/PayrollComputeServeTest.php`

**Interfaces:**
- Produces: `PayrollSheet::compute(Period $p): array{lines: list<array>, totals: array<string,string>, settings: array<string,mixed>, rates: array<string,mixed>, component_order: list<string>}` (lines **with** `days`; roster `withArchived()->allOfType`, as `sheet()`); `PayrollInputs::rates(EmployeeType, array $settings)` and `PayrollInputs::forPeriod(Period, array $employees, array $settings)`; `settings` is one `BusinessRules::all()` read; `component_order` = `array_keys` of the first line's `components` (`[]` when no lines); `rates` is the group's `Rates` values as an array. `sheet()` and `employee()` keep their shapes and call `compute`.

- [ ] **Step 1: Write the failing tests:** `test_compute_reads_settings_once` (count settings queries or spy `BusinessRules::all`, assert 1); `test_compute_returns_the_settings_the_lines_used` (edit a setting afterwards, the returned array is the old one); `test_component_order_equals_component_keys_of_a_line` for all three types, and `[]` for an empty group; `test_sheet_output_unchanged` (October totals via `sheet()`).
- [ ] **Step 2: Run** the filter. Expected: FAIL.
- [ ] **Step 3: Implement** by threading `$settings` through; touch no engine. Update every caller (grep `->rates(` and `->forPeriod(`).
- [ ] **Step 4: Run** the filter, then `--filter='PayrollOctoberTest|PayrollSheetTest|PayrollApiTest'` unchanged. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "refactor(payroll): compute once with settings read once"`

### Task 5: PayrollClose::close (snapshot, audit)

**Files:**
- Create: `Domain/PayrollAuditEvents.php` (`CLOSED='PAYROLL_PERIOD_CLOSED'`, `WITHDRAWN`, `APPROVED`, `REFUSED`, `REOPENED` likewise), `Application/PayrollClose.php`
- Test: `backend/tests/Feature/PayrollCloseTest.php`

**Interfaces:**
- Consumes: `PayrollSheet::compute`, `PeriodGuard::assertLocked`, `PayrollGuard::exclusive`.
- Produces: `PayrollClose::close(Period $p, ?int $version): void`, one transaction: `PeriodGuard::assertLocked` (shared), `PayrollGuard::exclusive`, lock the row (`lockForUpdate`) or create it; version check (`null` while no row; mismatch or a lost unique race is `ConcurrencyConflict`); state must be `open` else `PayrollRefused::because(WrongState)`; `compute`; store the snapshot with `number = max + 1`, `data = {lines, component_order, totals, settings, rates, line_count}`, `closed_by`, `closed_at`, outcome `pending`; state `closed`, `version + 1`; `AuditLog::record(PayrollAuditEvents::CLOSED, 'payroll_periods', $id, {state, version}, {state, version, number, net, line_count})`. Check order for every transition: lock, version (409 `conflict`), state (409 `payroll_wrong_state`). A private `transition()` frame (lock, version, state, apply, audit) is reused by Task 7. Transitions return nothing; the controller re-reads the sheet.

- [ ] **Step 1: Write the failing tests:** `test_close_without_attendance_lock_is_422_period_not_locked_and_writes_nothing`; `test_close_stores_snapshot_with_the_spec_keys_and_state_closed`; `test_close_audits_old_and_new_values_with_net_and_line_count_as_strings`; `test_stale_version_is_conflict`; `test_close_of_a_closed_period_is_wrong_state`; `test_close_with_warning_flags_is_allowed` (a `negative_net` line); `test_close_of_an_empty_group_stores_zero_lines`; `test_racing_first_close_loses_with_conflict` (a second connection inserts the row between the version read and the insert; assert 409 and exactly one snapshot).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseTest`. Expected: FAIL.
- [ ] **Step 3: Implement** `PayrollClose::close` and the frame.
- [ ] **Step 4: Run** the filter. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): close a period into a snapshot"`

### Task 6: Serve from the snapshot and the `payroll` status block

**Files:**
- Modify: `PayrollSheet.php` (`sheet()`, `employee()`)
- Test: `backend/tests/Feature/PayrollSnapshotServeTest.php`

**Interfaces:**
- Produces: while the state is `closed` or `approved`, `sheet()` and `employee()` read the current snapshot (`stale_at` null) and re-key every line's `components` and the `totals` by `component_order`; `sheet()` drops `days`, `employee()` returns the stored line with its days; otherwise live. Both responses gain `payroll: {state, version, number, closed_by{id,name}, closed_at, decided_by{id,name}, decided_at, decision_reason, history[{number, closed_at, outcome, decision_reason, decided_at}]}`: `state` `open` and `version` null with no row; `number` and `closed_*`/`decided_*` describe the current cycle while frozen and the last one while open; `history` carries no amounts. `locked` keeps its meaning (live attendance lock).

- [ ] **Step 1: Write the failing tests:** `test_served_sheet_equals_the_live_sheet_before_close_for_each_type` (engineers, day laborers, office: `lines`, `totals`, every component string identical, and `array_keys($components)` identical live vs served); `test_served_sheet_ignores_a_later_settings_edit`; `test_served_sheet_ignores_a_later_wage_or_entry_change_in_live_tables`; `test_employee_endpoint_serves_days_from_the_snapshot`; `test_payroll_block_is_open_with_null_version_and_empty_history_without_a_row`; `test_payroll_block_after_close_names_closer_and_number`; `test_leaver_archived_after_close_stays_on_the_served_sheet`.
- [ ] **Step 2: Run** the filter. Expected: FAIL.
- [ ] **Step 3: Implement** the serve branch with one re-keying helper; names through the existing user lookup.
- [ ] **Step 4: Run** the filter, then `PayrollOctoberTest`, `PayrollSheetTest`, `PayrollApiTest` unchanged. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): serve a frozen sheet from its snapshot"`

### Task 7: Withdraw, approve, refuse, reopen

**Files:**
- Modify: `PayrollClose.php`
- Test: `backend/tests/Feature/PayrollTransitionsTest.php`

**Interfaces:**
- Produces: `withdraw(Period, int $version, ?string $reason)` (closed to open, outcome `withdrawn`), `approve(Period, int $version)` (closed to approved, outcome `approved`, `decided_by/at`), `refuse(Period, int $version, string $reason)` (closed to open, outcome `refused`, reason stored), `reopen(Period, int $version, string $reason)` (approved to open, outcome `reopened`). Each uses the Task 5 frame (payroll exclusive lock only), bumps `version`, audits the matching `PayrollAuditEvents` constant, and for withdraw, refuse and reopen sets the snapshot's `stale_at` in the same transaction as the audit entry. A period with no row is `payroll_wrong_state`.

- [ ] **Step 1: Write the failing tests:** `test_each_legal_transition_moves_state_bumps_version_and_audits` (provider over the spec's table); `test_every_illegal_transition_is_wrong_state` (provider over the other state/transition pairs, including no row); `test_withdraw_refuse_reopen_mark_the_snapshot_stale_and_keep_it`; `test_second_close_after_reopen_writes_number_two_and_keeps_number_one`; `test_stale_version_on_each_transition_is_conflict`; `test_reopen_from_approved_is_allowed`; `test_audit_records_the_reason_for_refuse_and_reopen`; `test_refuse_and_reopen_reject_a_blank_reason_in_the_service` (`InvalidArgumentException`; the API rule is Task 12).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollTransitionsTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the four methods on the shared frame.
- [ ] **Step 4: Run** the filter plus `PayrollCloseTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): withdraw, approve, refuse and reopen"`

### Task 8: Notifications

**Files:**
- Modify: `PayrollClose.php`
- Test: `backend/tests/Feature/PayrollCloseNotifyTest.php`

**Interfaces:**
- Consumes: `Notifier::notifyOnce($userId, $type, $dateCairo, $data, $ref)` and `PermissionHolders::userIds($permission)` (pattern: `LeaveRequests.php:196-207`).
- Produces: close notifies holders of `payroll.approve.all` with `payroll_closed`; approve notifies holders of `payroll.close.all` with `payroll_approved`; refuse notifies holders of `payroll.close.all` with `payroll_refused`. `data` `{group, period_start, number}`, refused adds `reason` (at most 500 characters); no amount key ever; `ref` = the snapshot id; recipients minus the actor; inside the transition's transaction. Withdraw and reopen notify nobody.

- [ ] **Step 1: Write the failing tests:** `test_close_notifies_ceo_holders_and_not_the_closer`; `test_developer_closing_notifies_the_ceo_not_themselves`; `test_approve_notifies_hr_holders_not_the_ceo`; `test_refuse_notifies_hr_with_the_reason_and_no_amount_keys`; `test_withdraw_and_reopen_notify_nobody`; `test_a_second_cycle_notifies_again` (new snapshot id is a new `ref`).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseNotifyTest`. Expected: FAIL.
- [ ] **Step 3: Implement** a private `notify(string $type, string $permission, PayrollSnapshot $s, array $extra = [])`.
- [ ] **Step 4: Run** the filter and `PayrollTransitionsTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): in-app notifications for close, approve, refuse"`

### Task 9: Payroll write guards (entry, overrides)

**Files:**
- Modify: `PayrollSheet.php` (`saveEntry`, `addOverride`, `revertOverride`), `AdvanceLedger.php` (extract the before/after comparison now inlined in `AdvanceWrites::write`)
- Test: `backend/tests/Feature/PayrollFrozenWritesTest.php`

**Interfaces:**
- Consumes: `PayrollGuard::assertOpen`, `AdvanceLedger::deductionsByPeriod($employeeId)`.
- Produces: `saveEntry`, `addOverride`, `revertOverride` call `PayrollGuard::assertOpen($p)` first in their transaction (an Advances override add or revert takes `AdvanceWrites::lock` first, then `assertOpen`). An Advances override add or revert also compares `deductionsByPeriod` before and after and refuses `payroll_period_closed` (details naming the period) when a period other than its own whose deduction changed is frozen; the transaction rolls back. The comparison is one shared method used here and by `AdvanceWrites::write` (no copy).

- [ ] **Step 1: Write the failing tests:** `test_entry_put_is_423_payroll_period_closed_while_closed_and_while_approved`; `test_override_add_and_revert_refused_while_frozen`; `test_writes_allowed_again_after_withdraw_after_refuse_after_reopen` (provider); `test_another_group_or_another_period_frozen_does_not_block`; `test_advances_override_that_changes_a_later_frozen_period_is_refused_naming_it_and_rolls_back`; `test_advances_override_that_changes_no_other_period_is_allowed_while_a_later_period_is_frozen`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollFrozenWritesTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the guards and the extraction.
- [ ] **Step 4: Run** the filter, then `PayrollApiTest`, `AdvanceOverrideTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): refuse entry and override writes while frozen"`

### Task 10: Advances guards move to the payroll lock

**Files:**
- Modify: `AdvanceWrites.php` (`assertOpen`, ~:158), `AdvanceDayPlans.php`, and the existing `AdvanceWritesTest.php`, `AdvanceApiTest.php`, `AdvanceDayFollowsPlanTest.php` where they freeze by locking attendance
- Test: `backend/tests/Feature/PayrollFrozenAdvancesTest.php`

**Interfaces:**
- Produces: `AdvanceWrites::assertOpen(Period)` calls `PayrollGuard::assertOpen` (the ledger no longer consults the attendance lock); every ledger write (add, plan, repay, delete advance, delete repayment) is refused 423 `payroll_period_closed` for each frozen period whose deduction it altered. `AdvanceDayPlans`: for a day with a plan row (installments > 1) in an attendance-unlocked period, `follow()` records `deductionsByPeriod` before the day row is written (after `AdvanceWrites::lock`) and `settled()` compares it after; a changed frozen period is refused `payroll_period_closed`, naming it. No new Attendance to Payroll edge (wired through `AppServiceProvider`).

- [ ] **Step 1: Write the failing tests:** `test_ledger_writes_refused_when_the_altered_period_is_payroll_frozen` (provider: add, plan, repay, delete advance, delete repayment); `test_ledger_write_allowed_when_attendance_is_locked_but_payroll_is_open`; `test_ledger_write_allowed_after_withdraw`; `test_day_advance_amount_edit_with_a_plan_altering_a_later_frozen_period_is_423_naming_it`; `test_day_edit_without_a_plan_is_unaffected_by_a_frozen_later_period`; `test_refused_write_leaves_the_ledger_and_the_day_unchanged`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollFrozenAdvancesTest`. Expected: FAIL.
- [ ] **Step 3: Implement**; edit the existing advance tests that asserted 423 `period_locked` for ledger writes to freeze through `PayrollClose` instead (assertions about attendance-locked days stay).
- [ ] **Step 4: Run** `--filter='Advance|PayrollFrozen'`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): advances freeze follows the payroll lock"`

### Task 11: Attendance reopen guard and lock-order concurrency

**Files:**
- Modify: `Attendance/Application/AttendanceLocks.php::reopen` (:124-138)
- Test: `backend/tests/Feature/PayrollCloseConcurrencyTest.php`

**Interfaces:**
- Produces: after `PeriodGuard::exclusive` and the locked check, `reopen` calls `PayrollGuard::assertOpen($p)`; a frozen period refuses 423 `payroll_period_closed`. This is the one Attendance to Payroll edge (assumption 6); confirm `composer deptrac` passes.

- [ ] **Step 1: Write the failing tests:** `test_attendance_reopen_refused_while_payroll_closed_and_while_approved`; `test_attendance_reopen_allowed_after_withdraw_refuse_and_reopen`; `test_close_racing_reopen_serializes` (two connections: reopen holds the attendance exclusive lock, close waits, then fails 422 `period_not_locked`; the mirror order: close commits first, the reopen gets 423).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseConcurrencyTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the one-line guard.
- [ ] **Step 4: Run** the filter, `AttendanceLockTest`, `<be> composer deptrac`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): attendance cannot reopen while payroll is frozen"`

### Task 12: Controller, rules, routes (shared: `routes/api.php`)

**Files:**
- Create: `Presentation/PayrollCloseRules.php`
- Modify: `PayrollController.php`, `routes/api.php:201-207` (inside the existing `payroll/{group}/{period_start}` group)
- Test: `backend/tests/Feature/PayrollCloseApiTest.php`

**Interfaces:**
- Produces: `POST close`, `withdraw`, `reopen` under `permission:payroll.close`; `POST approve`, `refuse` under `permission:payroll.approve`. Bodies: close `{version: int|null}`; withdraw `{version: int, reason?: string max 500}`; approve `{version: int}`; refuse and reopen `{version: int, reason: required, trimmed, non-blank, max 500}`. Each returns 200 with the same envelope as `GET …/` (`PayrollSheet::sheet`). An unknown group or a date that does not start a period is 422 (`PayrollController::period()`).

- [ ] **Step 1: Write the failing tests:** `test_each_route_403s_without_its_permission_and_for_a_site_manager` (HR 403 on approve and refuse; CEO 403 on close, withdraw, reopen and entry writes); `test_ceo_can_get_the_sheet_and_the_employee_while_frozen`; `test_close_returns_the_sheet_with_payroll_state_closed`; `test_refuse_and_reopen_without_reason_422`; `test_reason_of_500_chars_ok_501_and_blank_422`; `test_withdraw_reason_optional`; `test_stale_version_409_conflict`; `test_wrong_state_409_payroll_wrong_state`; `test_unknown_group_422`; `test_full_cycle_over_http_shows_the_refusal_reason_on_the_open_sheet` (close, refuse, `GET` shows `payroll.decision_reason` and `state: open`, close, approve, reopen).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayrollCloseApiTest`. Expected: FAIL (404).
- [ ] **Step 3: Implement** five thin controller methods calling `PayrollClose` then `$this->sheet->sheet($p)`; the rules class holds the bodies as `PayrollRules` does.
- [ ] **Step 4: Run** the filter and `PayrollApiTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): period close API"`

### Task 13: Docs and gates

**Files:**
- Modify: `docs/calculations.md` §9 (state machine summary, snapshot contents, "later changes to settings do not change it") and §6 "Freeze" (a plan change, repayment or Advances override that would alter an installment in a period whose payroll is closed or approved is refused, 423 `payroll_period_closed`); `CONTEXT.md` (add Payroll close, Payroll snapshot; edit Payroll sheet and Period; keep Attendance lock _Avoid: close_); `docs/hrms-module-plan.md` (item 5 status, item 2 "Not built" list, the Period lock row gains "CEO approval is mandatory"); `docs/superpowers/specs/2026-11-09-payroll-engines-design.md` (amendment lines at non-goals :31-38, settings :94-96, "Computed on read" :193-194); `docs/client-questions.md` (R17 and R28: "built in-app only, totals plus all lines", still open)

- [ ] **Step 1: Edit** the five docs as listed (no formula changes; October fixtures untouched).
- [ ] **Step 2: Run all gates:** `<be> php vendor/bin/phpunit` (green; `git diff --exit-code backend/tests/Feature/PayrollOctoberTest.php` and the two October difference files clean), `<be> vendor/bin/pint --test`, `<be> vendor/bin/phpstan clear-result-cache` then `analyse`, `<be> composer deptrac`. Expected: all pass.
- [ ] **Step 3: Commit** `git commit -m "docs: payroll close in calculations, glossary, module plan"`; push; open the PR; run `code-review` and `security-review` once each.

---

# Slice 2: UI (PR 2, after Slice 1 merges)

Branch `claude/payroll-period-close-ui`. Each task adds its i18n keys to `locales/ar.json` and `en.json` (shared) in the same commit; the locale parity test runs with every `npm run test`. Keys are the spec's list ("UI", i18n). Gates in `frontend/`: `npm run test`, `npm run lint`, `npm run build`.

### Task 14: Types, status banner, read-only rendering

**Files:**
- Modify: `frontend/src/pages/payroll.tsx` (`Sheet` type gains `payroll`; `editable` at :104 becomes `can('payroll.manage') && sheet?.payroll.state === 'open'`), `payroll.test.tsx`, `locales/{ar,en}.json`
- Create (optional): `frontend/src/pages/payroll-close.tsx` for the banner component

**Interfaces:**
- Consumes: the `payroll` block of Task 6. Produces: `<PayrollBanner payroll={…} />`: open shows nothing (the existing `payroll.notLocked` alert stays); closed "awaiting CEO approval" and approved "approved on …" name who, when and the cycle number; an open period whose last outcome is `refused` shows the CEO's reason and who refused until the next close; a lock icon (`payroll.frozen`) marks a frozen period.

- [ ] **Step 1: Write the failing tests** (`payroll.test.tsx`, mocked API as the file does): `renders no banner when open with no history`; `renders the closed banner with closer, time and cycle number`; `renders the approved banner`; `renders the refusal reason on an open period after a refusal`; `entry cells and override buttons are not editable when closed or approved, even with payroll.manage`; `a 423 on save shows the toast and reloads the sheet`.
- [ ] **Step 2: Run** `npm run test -- payroll`. Expected: FAIL.
- [ ] **Step 3: Implement** the banner and the `editable` rule; keys `payroll.status.*`, `payroll.banner.*`, `payroll.frozen`, `errors.payroll_period_closed|payroll_wrong_state` in both locales.
- [ ] **Step 4: Run** the three gates. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll-ui): status banner and frozen rendering"`

### Task 15: HR actions and dialogs

**Files:**
- Modify: `payroll.tsx` (or `payroll-close.tsx`), `payroll.test.tsx`, locales

**Interfaces:**
- Produces, for the selected group and period only, with `can('payroll.close')`: *Close period* (state open; disabled with `payroll.close.blockedNoLock` while `sheet.locked` is false; confirm dialog), *Withdraw close* (state closed; confirm, no reason), *Reopen* (state approved; `FormDialog` with a required reason of at most 500 characters). Each `POST`s `/payroll/{group}/{start}/{action}` with the sheet's `payroll.version` through `useSave`, then replaces the sheet; a 409 reloads it with a toast.

- [ ] **Step 1: Write the failing tests:** `HR sees close when open and locked, disabled with the reason when not locked`; `close posts the version read (null before the first close)`; `withdraw shows only when closed and posts without a reason`; `reopen dialog blocks an empty reason and posts version and reason`; `a user without payroll.close sees none of the three`; `a 409 reloads the sheet`.
- [ ] **Step 2: Run** `npm run test -- payroll`. Expected: FAIL.
- [ ] **Step 3: Implement** the three actions; keys `payroll.close.*`, `payroll.withdraw.*`, `payroll.reopen.*`.
- [ ] **Step 4: Run** the three gates. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll-ui): close, withdraw and reopen actions"`

### Task 16: CEO actions and totals card

**Files:**
- Modify: `payroll.tsx` (or `payroll-close.tsx`), `payroll.test.tsx`, locales

**Interfaces:**
- Produces: with `can('payroll.approve')` and state `closed`: *Approve* (confirm) and *Refuse* (`FormDialog`, required reason, at most 500). A totals card at the top for a user who cannot manage (the CEO's review): gross-side, deduction-side and net from `sheet.totals`, the employee count (`lines.length`) and the override count (components with an `override`), amounts shown through `useMoney`, the page computes nothing else; the table below is unchanged (overridden cells highlighted with their reason, existing).

- [ ] **Step 1: Write the failing tests:** `CEO sees approve and refuse only when closed`; `refuse requires a reason and posts it with the version`; `approve posts the version`; `CEO gets the totals card with employee and override counts and no edit controls`; `HR does not see approve or refuse`.
- [ ] **Step 2: Run** `npm run test -- payroll`. Expected: FAIL.
- [ ] **Step 3: Implement**; keys `payroll.approve.*`, `payroll.refuse.*`, `payroll.review.*`.
- [ ] **Step 4: Run** the three gates. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll-ui): CEO approve, refuse and review totals"`

### Task 17: Bell types and deep link

**Files:**
- Modify: `components/layout/NotificationBell.tsx` (`Notification` union and `VIEWS`), `NotificationBell.test.tsx`, locales (`notifications.payrollClosed|payrollApproved|payrollRefused`)

**Interfaces:**
- Produces: types `payroll_closed|payroll_approved|payroll_refused` (`data {group, period_start, number}`, refused adds `reason`), each a single line (text from the key; detail = group name and period start, refused also the reason) linking to `/payroll?group=…&period=…`. `payroll.tsx` already reads both from the URL; change it only if a test shows it does not.

- [ ] **Step 1: Write the failing tests:** `each payroll type renders its line and links to the payroll page with group and period`; `the refused line shows the reason`; `payroll types count as unread like the others`.
- [ ] **Step 2: Run** `npm run test -- NotificationBell`. Expected: FAIL.
- [ ] **Step 3: Implement** the three `VIEWS` entries.
- [ ] **Step 4: Run** the three gates. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll-ui): bell notifications for close, approve, refuse"`

### Task 18: Screenshot gate (the owner approves before merge)

**Files:** none (evidence kept outside the repo).

- [ ] **Step 1:** Run the app with the `verify-hrms` skill (throwaway DB, October fixture or a seeded sheet). Capture at 375, 1024 and 1440, Arabic and English, light and dark: open (HR), closed as HR, closed as CEO (totals card and buttons), approved, refused (reason visible on the open sheet), plus the refuse and reopen dialogs at 375.
- [ ] **Step 2:** Check: RTL mirrors, no horizontal page scroll at 375, banner and lock icon legible in dark, overridden cells still highlighted when frozen, disabled Close shows its reason.
- [ ] **Step 3:** Re-run `npm run test`, `npm run lint`, `npm run build`; push; open the PR listing the screenshots; run `code-review` once. Do not merge until the owner approves the screenshots.

---

## Spec gaps

1. A transition other than close on a period with no row: the spec names no code. The plan returns 409 `payroll_wrong_state` (state `open`), and 422 when `version` is not an integer.
2. Both a stale version and a wrong state apply: the spec calls both 409. The plan checks the version first (`conflict`), then the state.
3. The spec's UI uses `can('payroll.close')` and `can('payroll.approve')` while grants are `.all`. The plan follows the frontend's existing unscoped convention (as `payroll.manage`).
4. Approve while the attendance lock is no longer in force is not addressed; it is unreachable (attendance cannot reopen while frozen), so no check is planned.
