# Payroll period close (Release 2, item 5): design

Date: 2026-11-28. Status: approved by the owner 2026-11-28 (decisions and the assumptions marked ⚑). Inputs: the owner's eight decisions of 2026-11-28
(`reports/قرارات-البند-5-إغلاق-المرتبات-2026-11-28.md`, outside the repo; the binding ones are restated in "Decisions"),
`docs/hrms-module-plan.md` Release 2 item 5 and the "Period lock" row (line 33), `docs/calculations.md` §9 and §6 "Freeze",
ADR 0003, the payroll engines spec (2026-11-09) and the advances ledger spec (2026-11-28). No code in this PR.

Points marked ⚑ refer to the list "Owner-approved assumptions (2026-11-28)" at the end; the owner approved all of them.

## Decisions (binding, from the owner)

1. The attendance lock of the same group and period is a precondition for close. Attendance cannot be reopened while the payroll period is closed or approved.
2. CEO approval is mandatory for every period; the developer holds the same permission. HR never approves alone.
3. The sheet freezes from the moment HR closes. To change anything HR withdraws the close, or the CEO refuses.
4. The CEO may refuse with a required reason; the period returns open to HR, who is notified with the reason.
5. The CEO sees the whole frozen sheet: totals on top, every employee, overrides highlighted (R28, totals or per employee, stays open with the client).
6. After HR reopens an approved period (required reason) the whole cycle repeats; the previous snapshot is kept as an old version.
7. Notifications are in-app only (the bell): to the CEO on close, to HR on approve or refuse. Email and other channels wait for R17.
8. M4 is fixed in its own PR (merged: #92). M3 stays recorded debt (see "Known limitation").

From earlier decisions (no question needed): the unit is group + period, like `attendance_locks`; the snapshot is computed at close and
reopen marks it stale in the same transaction as its audit entry (ADR 0003; calculations §9); reopen is HR's with a required reason,
audited (CLAUDE.md "Invariants"); dated master data is already refused by the attendance lock; the advances freeze moves from the
attendance lock to the payroll lock (advances spec, "Freeze rule", decision 11).

## Terms

*Attendance lock* (قفل الحضور) stays as in CONTEXT.md. **Payroll close** (إغلاق المرتبات) is HR's freeze of one group's payroll
period. **Approve** (اعتماد) is the CEO's. A period is *frozen* while its state is `closed` or `approved`. CONTEXT.md gets: Payroll close,
Payroll snapshot (لقطة المرتبات); its "Period", "Payroll sheet" and "Attendance lock" entries are edited (see "Docs").

## Unit and states

One row per (`employee_type`, `period_start`) in `payroll_periods`, using `Attendance\Domain\Period` (the same period maths as
`attendance_locks`, `2026_10_20_000001_create_attendance_tables.php:48-60`). No row means open.

```
open ──close (HR)──► closed ──approve (CEO)──► approved
 ▲                     │                          │
 ├──withdraw (HR)──────┤                          │
 ├──refuse (CEO, reason required)─┘               │
 └──reopen (HR, reason required)──────────────────┘
```

| Transition | Permission | From | Reason | Result |
|---|---|---|---|---|
| close | `payroll.close.all` | open | no | snapshot stored, state `closed` |
| withdraw | `payroll.close.all` | closed | optional ⚑ | open; snapshot kept, marked stale |
| approve | `payroll.approve.all` | closed | no | `approved` |
| refuse | `payroll.approve.all` | closed | required | open; snapshot stale; HR notified with the reason |
| reopen | `payroll.close.all` | approved | required | open; snapshot stale; the cycle starts again |

Preconditions of close: the group's attendance lock is in force (else 422 `period_not_locked`). Nothing else blocks it: warning
flags (`no_wage`, `negative_net`, `inputs_changed` …) stay visible to HR and the CEO, as they are on the sheet today ⚑.
Periods close independently, in any order ⚑ (an Advances change that would alter a closed later period is refused, see "Write guards").

**Versioning and concurrency.** `payroll_periods.version` (integer, +1 on every transition) follows the repo pattern
(`PayrollSheet::saveEntry`, `PayrollSheet.php:88-111`): every transition request carries the `version` as read (null while the period
has no row). A stale version, a wrong current state, or the unique key `(employee_type, period_start)` lost to a racing first close
is 409 `conflict` (`ConcurrencyConflict`). A transition from a state the table does not list is 409 `payroll_wrong_state`.

**Locking.** The payroll lock mirrors `PeriodGuard` (`Attendance/Infrastructure/PeriodGuard.php:18-30`): a Postgres transaction
advisory lock, key `payroll:{group}:{period_start}`, shared for writers, exclusive for the transition. New class
`Payroll\Infrastructure\PayrollGuard` with `assertOpen(Period)` (shared lock, then 423 when frozen), `exclusive(Period)`,
`isFrozen(Period)`. The one global lock order is attendance key → advances ledger lock (`AdvanceWrites::lock`, per employee) → payroll key; `PayrollGuard` never takes the ledger lock. The two exclusive takers (attendance lock/reopen, payroll transition) therefore cannot deadlock:

- close: `PeriodGuard` attendance key **shared** (new `PeriodGuard::assertLocked(Period)`: shared lock, refuses when not locked), then payroll key exclusive.
- attendance reopen (`AttendanceLocks::reopen`, `AttendanceLocks.php:124-138`): attendance key exclusive (as now), then `PayrollGuard::assertOpen` (shared); frozen refuses with 423 `payroll_period_closed`.
- every payroll write: payroll key shared only; an Advances override add or revert takes `AdvanceWrites::lock` first, then `PayrollGuard::assertOpen`.
- `isFrozen` is a fresh query run after the lock is granted, inside the writing transaction, and is never cached.

A close racing an attendance reopen therefore serializes: either the reopen commits first and close sees the lock gone, or close
commits first and the reopen sees a frozen period. Payroll writes that hold the shared key make close wait; a write that takes the
key late (the ledger takes it after its change) is refused and rolled back if a close committed in between.
⚑ This adds an Attendance → Payroll edge (the reopen check). `deptrac.layers.yaml` constrains layers, not modules, so it passes;
the alternative (a shared contract in `App\Support`) was judged heavier for one query.

## Snapshot

Table `payroll_snapshots` (standard columns; one row per close):

| Column | Meaning |
|---|---|
| `payroll_period_id` | FK, restrict on delete |
| `number` | 1, 2, … per period; unique with `payroll_period_id` |
| `data` | jsonb: `lines` (the sheet lines **with `days`**: computed, override, final, `inputs_changed`, flags, entry as read, versions), `component_order` (the component keys of a line, in engine order), `totals`, `settings` (the exact `BusinessRules::all()` array the lines were computed from), `rates` (the group's `Rates`), `line_count` |
| `closed_by`, `closed_at` | HR |
| `outcome` | `pending` → `approved` / `refused` / `withdrawn` / `reopened` |
| `decided_by`, `decided_at`, `decision_reason` | CEO (approve, refuse) or HR (withdraw, reopen) |
| `stale_at` | set by withdraw, refuse and reopen, in the same transaction as their audit entry (ADR 0003) |

Every money value inside `data` is the bcmath decimal string the sheet already produces (`Money::round6`, scale 6), never a JSON
number, so NUMERIC(18,6) semantics survive the jsonb round trip; the audit encoder already refuses floats
(`AuditLog.php:encode`). ⚑ jsonb rather than normalised line tables: the snapshot is read whole, never queried by column, and
this is the smaller design; payslip and archive items read the same `data`.

**Computing it.** `PayrollSheet::lines()` (private, `PayrollSheet.php:181`) becomes the one compute path (`compute(Period)`:
lines, totals, settings, rates). `PayrollInputs::rates()` and `forPeriod()` each call `BusinessRules::all()` and settings edits take no lock, so `compute()` reads the settings once and passes that array down to both; the stored `settings` is exactly what the lines used. Close runs it inside the exclusive section, after the attendance and payroll locks, from the
same roster as `sheet()` (`withArchived()->allOfType`, leavers included).

**Serving it.** `sheet()` and `employee()` (`PayrollSheet.php:50`, `:74`) read `data` of the period's current snapshot (the one
with `stale_at` null) while the state is `closed` or `approved`, else compute live as today. jsonb does not keep object key order and the page builds its columns from `Object.keys(lines[0].components)` (`payroll.tsx:53-63`), so serving re-keys every line's `components` (and `totals`) by `component_order`; a test asserts `array_keys(components)` is identical live and served, not only equal values. Their response shapes do not change
except for the added `payroll` block ("API"). While frozen, nothing a sheet needs is read from a live table or from settings.

**After reopen.** The snapshot stays (kept, `stale_at` set, outcome `reopened`/`refused`/`withdrawn`); the sheet is live again;
the next close writes `number + 1`. There is no screen or endpoint for old versions in this item ⚑ (the audit log and the table
hold them; the payslip and archive items decide how to read them). The status block lists the cycle history (number, closed by and
at, outcome, reason) without amounts.

**Regression.** `PayrollOctoberTest` (`tests/Feature/PayrollOctoberTest.php`) keeps calling the live sheet and must pass unchanged
(315,451 and 391,948 stay; no fixture changes, no new Excel difference). New tests close the period and assert that the served
sheet equals the pre-close live sheet exactly (lines, totals, every component string), including after a later settings edit.

## Write guards

The freeze is: refuse while the period is `closed` or `approved`. One code for all of them: **423 `payroll_period_closed`**, the
status the repo already uses for a locked period (`AttendanceRefusal::PeriodLocked`, `AttendanceRefusal.php:status`), with its own
code so the page can say "payroll closed, withdraw or ask HR" instead of "attendance locked" ⚑. Raised as a new `PayrollRefused`
exception modelled on `AttendanceRefused` (`::because($reason, $params, $details)`, rendered like `bootstrap/app.php:104-106`, since `AdvanceRefused` has no details). The new codes' messages live under `errors.*`; existing refusals, including the reused `AttendanceRefusal::PeriodNotLocked` (`period_not_locked`, 422), stay under `attendance.refusal.*`.
The error `details` name the period (`{field: "period", code, message: "{group} {start}"}`), as the advances writes do
(`AdvanceWrites.php:158-165`).

| Write | Check |
|---|---|
| `PayrollSheet::saveEntry` (PUT entry) | `PayrollGuard::assertOpen($p)` first in its transaction |
| `PayrollSheet::addOverride`, `revertOverride` | same; an Advances override takes `AdvanceWrites::lock` first (global order), then `PayrollGuard::assertOpen` |
| Advance ledger writes (`AdvanceWrites::write`, `AdvanceWrites.php:139-156`: add, plan, repay, delete advance, delete repayment) | replace `PeriodGuard::assertOpen` by `PayrollGuard::assertOpen` for every period whose deduction the write altered |
| A day's `advance_amount` edit | the day's own period: attendance lock, unchanged (`AttendanceDays::guard`, ~:477). A day with a plan (installments > 1) in an attendance-unlocked period can also change a later frozen period: `AdvanceDayPlans::follow`/`settled` compare `AdvanceLedger::deductionsByPeriod` before and after (the ⚑8 rule) and refuse with 423 `payroll_period_closed` naming the frozen period. It is wired through `AppServiceProvider`, so no new Attendance → Payroll edge |
| Attendance reopen | `PayrollGuard::assertOpen` after the attendance exclusive lock |
| Close, withdraw, approve, refuse, reopen | exclusive, with the state table above |

**Advances: what checks what.** `AdvanceWrites::assertOpen` (`AdvanceWrites.php:158`) stops calling `PeriodGuard` and calls
`PayrollGuard`; the attendance lock is no longer consulted by the ledger. This matches calculations §6 "Freeze" after its edit
("a period whose payroll is closed or approved"). A frozen payroll period
has a locked attendance period by decision 1; an installment in a period whose attendance is locked but payroll is open is
still editable, which is what the sheet needs while HR works. An Advances override add or revert (`PayrollSheet::addOverride`
and `revertOverride`) reshapes later installments (calculations §6 "Override"), so, like a ledger write, it compares
`AdvanceLedger::deductionsByPeriod` before and after and refuses (423 `payroll_period_closed`, details naming the period) when
a period other than its own whose deduction changed is frozen ⚑ (needed for the frozen snapshot to stay equal to what a live
recompute would show; not one of the eight decisions).

**Already covered by the attendance lock.** Dated master data (wages, employee type, sites, allowances, fares, official
holidays, terminations) is refused for any date inside a locked period by `PeriodGuard::lockedFrom` and `assertOpen`
(`PeriodGuard.php:18`, `:41`; callers: `EmployeeService.php:648`, `FareService.php:305`, `SiteService.php:113`,
`SiteWorkbookImport.php:315`, `OfficialHolidays.php:130`, `AttendanceDays.php:254`, `:477`). Because payroll cannot be frozen
without the attendance lock, and the lock cannot be reopened while frozen, those writes stay refused for the whole freeze with no
new code, with these exceptions. Leave approval and cancel are covered (`AttendanceDays.php:254`, `:477`). `DayCrew::decide` (owner exception 2026-11-11, module plan ~:267) is not: approving a new laborer's wage writes the pay row from the hire date with no lock check, and refusing writes `termination_date` (`DayCrew.php:339-348`). It stays allowed and is snapshot-immune; its difference shows only after a reopen. The same holds for undated edits (residence, shift overrides, name). **Settings** edits stay allowed (`BusinessRules::update`) and cannot change a frozen sheet: the snapshot carries its own
copy. Undated edits change what live screens show but not the snapshot.

## Permissions (data, checked by name)

⚑ `payroll.close.all`: close, withdraw, reopen. ⚑ `payroll.approve.all`: approve, refuse. Both with scope `all` only (no `.own`).
Migration `…_add_payroll_close_permissions.php`, in the style of `2026_11_11_000002_add_payroll_permissions.php`: each new
permission goes to every role that holds an existing permission, so a renamed or added role keeps working: `close` to holders of
`payroll.manage.all` (HR, developer), `approve` to holders of `leave.decide_escalated.all` (CEO, developer). HR does not get
`approve`, the CEO does not get `close` or `manage`. `down()` deletes the two permissions. A separate check that the approver is not
the closer is not made (the developer may do both) ⚑.

## API (`/api/v1/payroll/{group}/{period_start}`, CRM envelope)

`routes/api.php` and `bootstrap/app.php` are shared files: the owner's side adds the routes and the exception render; this spec
only defines them. All are `POST`, body JSON, response 200 with the same single-envelope sheet as `GET …/` (so the page re-renders
from one call), 422 for validation, 422 for an unknown group or a date that does not start a period (`PayrollController::period()`), 404 for an employee off the sheet, 403 without the permission.

| Route | Permission | Body |
|---|---|---|
| `POST …/close` | `payroll.close` | `{version: int\|null}` |
| `POST …/withdraw` | `payroll.close` | `{version: int, reason?: string ≤500}` |
| `POST …/approve` | `payroll.approve` | `{version: int}` |
| `POST …/refuse` | `payroll.approve` | `{version: int, reason: string 1..500, required}` |
| `POST …/reopen` | `payroll.close` | `{version: int, reason: string 1..500, required}` |

`GET …/` and `GET …/employees/{employee}` (permission `payroll.view`, so the CEO already reaches them) gain one block, and `locked`
(the attendance lock) keeps its meaning:

```json
"payroll": {
  "state": "open|closed|approved",
  "version": null,
  "number": 2,
  "closed_by": {"id": "…", "name": "…"}, "closed_at": "2026-11-28T10:00:00Z",
  "decided_by": {"id": "…", "name": "…"}, "decided_at": "…", "decision_reason": null,
  "history": [{"number": 1, "closed_at": "…", "outcome": "refused", "decision_reason": "…", "decided_at": "…"}]
}
```

`number` and the `closed_*`/`decided_*` fields describe the current cycle while frozen, and the last one while open (so HR reads the
CEO's refusal reason on the page). Error codes: 423 `payroll_period_closed`, 422 `period_not_locked`, 409 `payroll_wrong_state`,
409 `conflict` (stale version or lost race). Messages Arabic and English in `lang/*/errors.php`.

## Audit and notifications

`AuditLog::record` inside each transition's transaction, entity `payroll_periods`, id the period row. Events:
`PAYROLL_PERIOD_CLOSED`, `PAYROLL_PERIOD_WITHDRAWN`, `PAYROLL_PERIOD_APPROVED`, `PAYROLL_PERIOD_REFUSED`, `PAYROLL_PERIOD_REOPENED`
(constants in `Payroll\Domain\PayrollAuditEvents`, as `AttendanceAuditEvents`). `old_values`: `{state, version}`; `new_values`:
`{state, version, number, reason?}`; close and approve also carry the snapshot's `net` total and line count (decimal strings, no
floats). The write that marks a snapshot stale and the audit entry are one transaction.

Notifications through `Notifier::notifyOnce` (the leave pattern: `LeaveRequests.php:196-207`), recipients from
`PermissionHolders::userIds`, minus the actor, `ref` = the snapshot id (so each cycle notifies again; date Cairo today):

| Type | To | When | `data` |
|---|---|---|---|
| `payroll_closed` | holders of `payroll.approve.all` | close | `{group, period_start, number}` |
| `payroll_approved` | holders of `payroll.close.all` | approve | same |
| `payroll_refused` | holders of `payroll.close.all` | refuse | same + `reason` |

⚑ Recipients are all holders, not only the person who closed. ⚑ The refusal reason is carried in `data` (decision 4 says the
notification carries it); coding standards §9 keeps personal and pay data out of notifications, and this is free text addressed to
HR, so it is limited to 500 characters and no amount is ever added. ⚑ Withdraw and reopen notify nobody (decision 7 lists three
events); the CEO sees a reopened period's state on opening it. No email or other channel (R17).

## UI («المرتبات», `frontend/src/pages/payroll.tsx`)

- **Status banner** above the table: open (nothing, as now, plus the existing `payroll.notLocked` alert when attendance is unlocked),
  closed "awaiting CEO approval", approved "approved on …". It names who closed or approved, when, the cycle number, and after a
  refusal the CEO's reason and who refused (kept until the next close).
- **Actions** by permission (`can('payroll.close')`, `can('payroll.approve')`), for the selected group and period only:
  HR: *Close period* (disabled with the reason when attendance is not locked), *Withdraw close* (state closed), *Reopen* (state approved, dialog with a required reason).
  CEO: *Approve*, *Refuse* (dialog, required reason). Dialogs reuse `FormDialog`. Each sends `version`; a 409 reloads the sheet.
- **CEO review.** The CEO holds `payroll.view` only, so the page is already read-only for them. Added at the top: a totals card
  (the sheet's `totals`: gross-side, deduction-side and net, plus employee count and override count), then the unchanged
  table with every employee, overridden cells highlighted with their reason (existing), the per-day panel (existing). The totals
  row at the bottom stays.
- **Read-only when frozen.** `editable = can('payroll.manage') && payroll.state === 'open'` (`payroll.tsx:104`): entry cells, override
  and revert actions are not rendered as editable; a lock icon marks the period. A 423 from a stale page is a toast that reloads.
- **Bell** (`NotificationBell.tsx`): three new types, each linking to «المرتبات» with the group and period selected (the page
  reads them from the URL as it does for the current period; add that if absent).
- **i18n** (`ar.json` and `en.json`, both RTL-correct; shared locale files, owner's side): `payroll.status.open|closed|approved`,
  `payroll.close.action|confirm|blockedNoLock`, `payroll.withdraw.action|confirm`, `payroll.approve.action|confirm`,
  `payroll.refuse.title|body|reason|action`, `payroll.reopen.title|body|reason|action`, `payroll.banner.closedBy`,
  `payroll.banner.approvedBy`, `payroll.banner.refusedBy`, `payroll.banner.number`, `payroll.review.totals|employees|overrides`,
  `payroll.frozen`, `notifications.payrollClosed|payrollApproved|payrollRefused`, `errors.payroll_period_closed|payroll_wrong_state` (and the existing `attendance.refusal.period_not_locked`).
  The existing `payroll.notLocked` text stays.

## Docs to update in the build PR

- `docs/calculations.md` §9: replace the freeze sentence with the state machine summary, the snapshot contents and "later changes to settings do not change it"; §6 "Freeze": a plan change, repayment or Advances override that would alter an installment in a period whose payroll is closed or approved is refused (423 `payroll_period_closed`).
- `CONTEXT.md`: add Payroll close and Payroll snapshot; edit "Payroll sheet" (no longer "editable until close exists"), "Period" ("a closed period is read-only"), keep "Attendance lock" _Avoid: close_.
- `docs/hrms-module-plan.md`: item 5 status; edit the item 2 "Not built" list; the Period lock row (line 33) gains "CEO approval is mandatory".
- Engines spec: amendment lines at its non-goals (the freeze, :31-38), settings (:94-96) and "Computed on read" (:193-194), as the advances amendments were made.
- `docs/client-questions.md`: R17 and R28 get "built in-app only, totals plus all lines" notes; they stay open.

## Known limitation (M3)

M3 of the R1 review stays recorded debt (owner, decision 8; `r1-review-findings-kept-as-debt`). Nothing here fixes or worsens it; it
is listed so that nobody reads close as having resolved it.

## Out of scope

Payout (item 6, settled: reopen from `approved` stays allowed after payments, and the payments stay; see the payout design 2026-11-28), payslip PDF (item 7),
historical archive (item 8), email, WhatsApp and other channels (R17), who receives what beyond the in-app bell (R17), approving
totals versus per employee (R28; this build shows both), opening balances and go-live (R29), UI for old snapshot versions.

## Build slices

**Slice 1: backend** (TDD; its own PR, merged before Slice 2 starts). Migrations (`payroll_periods`, `payroll_snapshots`,
permissions); `PayrollGuard`, `PeriodGuard::assertLocked`; `PayrollClose` application service with the five transitions;
`PayrollSheet` compute/serve split; guards in the write table; notifications and audit; controller, rules and routes; lang. Tests
(PHPUnit): every transition and every illegal one (409 `payroll_wrong_state`), version conflict, close without attendance lock
(422), attendance reopen refused while closed and approved, each write refused (entry, override add and revert, ledger add, plan,
repayment, deletes, Advances override altering a later frozen period, a day `advance_amount` edit with a plan altering a later frozen period), allowed again after withdraw, refuse, reopen, snapshot
equality to the live sheet (October fixtures, all three types; identical `array_keys` of components live and served) and immunity to a later settings edit, stale marking and kept
versions with `number + 1`, audit rows with before/after, notifications to the right holders and none to the actor, permission grants
by migration, a concurrency test of close against attendance reopen (lock order). Gates: `./vendor/bin/pint --test`, `phpstan`,
`deptrac`, PHPUnit including `PayrollOctoberTest` unchanged.

**Slice 2: UI** (second PR, after Slice 1 merges). Banner, actions, dialogs, CEO totals card, read-only rendering, bell types, i18n both languages. Gates: vitest (page
states, permissions, dialogs, locale parity test), `npm run build`, lint, then a screenshot gate at 375, 1024 and 1440, Arabic
and English, light and dark, for open, closed (HR and CEO views), approved and refused states, which the owner approves before merge.

One review per PR (`code-review`; `security-review` for the permission grants), then the other developer reviews.

## Owner-approved assumptions (2026-11-28)

1. Permission names `payroll.close.all` and `payroll.approve.all`, and who gets them (the owner's proposal, restated).
2. Withdraw needs no reason (the decisions require one only for refuse and reopen).
3. Close is not blocked by sheet warnings (`no_wage`, `negative_net`, `inputs_changed`, …).
4. Periods may close in any order; an Advances change that would alter a frozen later period is refused instead of requiring order.
5. A new code `payroll_period_closed` (423) rather than reusing `period_locked`, so the page can name the right lock.
6. Attendance → Payroll dependency for the reopen check (allowed by deptrac, which constrains layers only).
7. Snapshot in jsonb with the days included; old versions have no screen in this item.
8. An Advances override add or revert, and a day `advance_amount` edit on a day with a plan, is refused when it would change the deduction of another, frozen period.
9. Notification recipients are all holders of the permission, not only the closer; the refusal reason travels in the notification data despite §9; withdraw and reopen notify nobody.
10. No separation of duties: the developer may close and approve the same period; the CEO cannot close.
11. Reopen from `approved` is allowed regardless of payments. Item 6 settled it: reopen stays allowed, the payments stay, and a line whose payments no longer match its new net shows as a payout difference.
