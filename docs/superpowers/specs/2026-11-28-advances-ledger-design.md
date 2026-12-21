# Advances ledger (Release 2 item 3)

Date: 2026-11-28. Status: design approved by the owner on 2026-11-28 (approach B and the thirteen defaults below); the open
points are settled (controller and owner, 2026-11-28; see "Settled 2026-11-28").
Formulas: `docs/calculations.md` §6 and §14 (W9, W10); this document does not restate other formulas.
Builds on: `docs/superpowers/specs/2026-11-09-payroll-engines-design.md` (the engines, the entry, the override),
`docs/superpowers/specs/2026-10-18-hr-attendance-design.md` (the day's advance amount).
Owner decisions behind it: `docs/hrms-module-plan.md`, "Advances" (the approval is on paper; approval, disbursement and repayment
stay separate records) and Release 2 item 3.

## Why

Today an advance is only a number on a day (`attendance_days.advance_amount`) or, for office staff, a typed total on the
period's payroll entry (`payroll_entries.advances`). Both are deducted in full in the period they sit in. The client's
workbook has a hidden ledger (السلف: advance, repayment سداد, balance) and HR chooses, for every advance, one payment or
installments (`calculations.md` §6, `hrms-module-plan.md` Release 2). Nothing in the system can spread an advance over
periods, record cash coming back, show what an employee still owes, or hold an opening balance (R29).

## Goals

1. **Installments** on any advance: HR sets a count; the system derives which periods deduct how much.
2. **Advances that are not on a day:** office staff's, opening balances (R29) and cash HR hands out.
3. **Repayment (سداد):** HR records cash received; the balance falls and the remaining installments are re-spread.
4. **Balance** per advance and per employee, and a list of everyone who still owes.
5. **One reader** that answers "what does this employee's payroll deduct for advances in this period", used by the three
   engines instead of the day sum (field types, day laborers) and the entry (office).
6. A **termination** with a remaining balance is held back until HR settles it, as open leave requests already do.
7. Every write audited with before/after values, versioned (409 on stale) and refused in a frozen period.

## Non-goals

- A second disbursement record: the day's `advance_amount` stays the disbursement record on all four write paths, unchanged.
  Nothing is synced to it and nothing syncs back.
- The advance request workflow, its PDF layout and the paper approval (Release 3 item 1 keeps "advance" out of the in-app
  request types; see "The advance PDF").
- Payroll close (item 5), payout (item 6), payslip (item 7). The ledger reads the attendance lock only.
- Interest, guarantors, deducting an advance from end-of-service pay automatically (HR sees the balance and settles it).
- Site managers seeing any of it (permissions, below).
- Automatic backfill of past advances: an advance already recorded on a day is one payment in its own period, as before.

## Anti-goals

- October 2026 moving by a piastre. The three workbooks, `expected-differences.json` and
  `docs/reports/2026-10-excel-differences.md` do not change.
- Money as floats, intermediate rounding, or business numbers in code.
- A ledger HR cannot trace: every period's deduction opens to the advance, installment number and amount behind it.
- Two sources of truth for what a period deducts.

## Decided (owner, 2026-11-28)

1. Every existing advance is one payment in its own period, so October does not move.
2. Installment = amount ÷ count; the last installment takes the remainder (`NUMERIC(18,6)`, bcmath, no float).
3. Day laborers' installments run per their half-month period.
4. The office advance moves from `payroll_entries.advances` to the ledger; stored values are migrated; the October office
   fixtures keep passing.
5. Opening balances (R29) are typed by HR as a manual advance dated at go-live.
6. On a type change the remaining installments continue in the new type's periods.
7. A deduction above the net shows the existing `negative_net` flag; HR overrides.
8. Permissions are the payroll ones (`payroll.view.all`, `payroll.manage.all`); a site manager sees nothing of the ledger.
9. Cash repayment: HR records a dated repayment that lowers the balance; the remaining installments are spread evenly over
   the remaining count.
10. The first installment falls in the advance's own period.
11. Freeze: a plan change or repayment that would alter an installment in a period whose attendance is locked is refused,
    like the M1 guard (`PeriodGuard`).
11a. A payroll override of the Advances component is the amount actually deducted that period (owner, 2026-11-28): the ledger
    uses it instead of the scheduled due (see "The reader", step 4).
12. A remaining balance at termination is an open item (listener on `EmployeeOpenItems`), so HR settles it before saving a
    termination date.
13. The advance PDF's `previous_advance` field and Release 3 item 1 are covered below.

And approach B: the day's `advance_amount` stays the disbursement record; one small table adds advances that are not on a
day and an optional installment plan on any advance (a day-based one keyed by employee and date); one reader computes "due this
period" and the balance; if a planned day's amount changes the plan applies to the new amount; if the day is cleared the plan
drops.

## Shape

```
attendance_days.advance_amount ──┐ (disbursement, unchanged; four write paths)
employee_advances (manual rows  ─┼─► AdvanceLedger (reader, Payroll/Application)
 + day plan rows)                │      ├─ dueForPeriod(Period, employees) ─► PayrollSheet::lines ─► engine entry['advances']
advance_repayments ──────────────┘      ├─ ledger(employee)                 ─► API, «السلف» tab
                                        └─ openAtTermination(employee, date) ─► EmployeeOpenItems listener
```

- Module: `Payroll` (Domain pure schedule, Application reader and writer, Infrastructure models, Presentation controller),
  because the ledger feeds payroll and shares its permissions. It reads Attendance's `Period`, `Employment::typeOn` and
  `PeriodGuard`, as `PayrollSheet` already does (`PayrollSheet.php:7-9`); deptrac allows it (Application → Infrastructure).
- Names (the builder may change them within `docs/coding-standards.md`): `Domain\AdvanceSchedule`,
  `Application\AdvanceLedger` (read), `Application\AdvanceWrites` (write), `Infrastructure\Eloquent\EmployeeAdvance`,
  `Infrastructure\Eloquent\AdvanceRepayment`, `Presentation\AdvanceController`.

## Data (new tables)

Both tables use `standardColumns()` (UUIDv7 id, timestamps, `created_by`, `updated_by`, soft delete), the `Audited` trait
(CREATED/UPDATED/DELETED with before/after, `PayrollEntry.php:12-24` as the model) and an integer `version`. Money columns are
`money()` = `NUMERIC(18,6)` (`StandardColumns.php:37`).

### `employee_advances`

One row is either a **manual advance** or the **plan of a day-based advance**.

| Column | Type | Meaning |
|---|---|---|
| `employee_id` | uuid FK `employees`, restrictOnDelete | |
| `source` | varchar(10) | `manual` or `day` |
| `date` | date | manual: the date HR gives it (the day the cash is handed out; opening balance: the go-live date); day: the attendance day it plans |
| `amount` | money, nullable | manual: the amount (> 0). day: null, the amount is the day's current `advance_amount` |
| `installments` | smallint | 1 to 120 (a technical validation bound, no setting; controller, 2026-11-28); 1 means one payment |
| `note` | text, nullable | HR's note (≤ 500 characters); migrated office rows say so |
| `legacy_entry_id` | uuid, nullable | the `payroll_entries` row an office advance came from; lets `down()` put it back |
| `version` | integer, default 1 | stale write → 409 |

Constraints and indexes:
- `check ((source = 'manual' and amount is not null and amount > 0) or (source = 'day' and amount is null))`;
  `check (installments between 1 and 120)`; `check (version >= 1)`; `check (source in ('manual','day'))`.
- A day-based plan is found by its key: `create unique index employee_advances_day_unique on employee_advances (employee_id, date) where source = 'day' and deleted_at is null` (one attendance day per person per date, so one plan).
- Manual rows are not unique (HR may hand out two on one date).
- `index (employee_id, date)` for the reader; the number of rows is small (only manual advances and planned day advances).
- A day advance with no row is **one payment in its own period** (Decided 1); its plan row is created the first time HR sets
  more than one installment or records a repayment against it.

### `advance_repayments`

| Column | Type | Meaning |
|---|---|---|
| `employee_id` | uuid FK | |
| `advance_id` | uuid FK `employee_advances`, restrictOnDelete | the advance it pays back (a day advance gets its row first) |
| `date` | date | the day the cash came in; not before the advance's date, not in the future (Cairo) |
| `amount` | money | > 0 |
| `note` | text, nullable | how it was received, ≤ 500 |
| `version` | integer | |

Repayments belong to one advance, in their own table (controller, 2026-11-28).
Soft delete is HR's correction of a mistaken row, with a reason, audited as the payroll override revert is.

## The reader

`AdvanceLedger` is the only code that knows what a period deducts. It never writes.

### Inputs and outputs

- `dueForPeriod(Period $p, list<array> $employees): array<employeeId, numeric-string>`. `$employees` are the roster rows
  `PayrollSheet::lines` already holds (they carry `types`, `hire_date`, `termination_date`). Output: the sum of installments
  due in `$p` (same group and start) per employee, `'0'` when none. One query per table for the whole sheet, never one per
  employee.
- `ledger(string $employeeId, string $asOf): array` for the screen: `{advances: [...], repayments: [...], balance, as_of}`; an
  advance is `{id|null, source, date, amount, installments, version, schedule: [{n, period_group, period_start, period_end, amount, deducted, overridden, status}], repaid, balance}`.
  `amount` is the installment scheduled, `deducted` what the period took (it differs where HR overrode it, `overridden`). An advance has
  no schedule row after the period that settles it.
  `status` is `deducted` (the period ended on or before `as_of`) or `due`. `id` and `version` are null for an unplanned day
  advance, which the reader lists from the attendance day (`attendance_days.advance_amount`, not soft-deleted).
- `balances(?string $asOf): list<{employee, balance}>` for the open-balances list.
- `remainingAfter(string $employeeId, string $date): list<{advance_id|date, remaining}>` for termination (below).

### Algorithm (plain steps)

For one advance with amount `A` (manual: the row's; day: the day's current `advance_amount`, 0 if the day has none → the row is
ignored), count `n`, date `d` and the repayments `r1..rj` of that advance in date order:

1. **First period.** `type = Employment::typeOn(employee, d)` (a manual advance needs an employed date, else 422). `P1 =
   Period::containing(type, d)` (`Period.php:19`). The first installment falls in the advance's own period (Decided 10).
2. **The chain.** `P(k+1)` is the period of the employee's type on the day after `P(k)` ends:
   `Period::containing(Employment::typeOn(employee, P(k).end + 1 day) ?? type of P(k), P(k).end + 1 day)`. Office: calendar
   months. Engineers and permanent workers: 26th → 25th. Day laborers: 1st–15th, 16th → month end
   (`Period.php:19-37`). This is the type-change rule (Decided 6): the remaining installments continue in the new type's
   periods, and a leaver's remaining periods keep the last type held (a leaver with a balance is held back anyway, below).
3. **Installments (one rule, with or without repayments or overrides).** Walk the periods `k = 1, 2, …` of the chain. Let `B_k`
   be the advance's balance during period `k`: `A − Σ amounts deducted in periods before k − Σ repayments dated on or before
   P(k).end` (a repayment dated in period `k` therefore lowers installment `k` itself and never touches an earlier
   period). With `m = n − k + 1`: the scheduled installment is `bcdiv(B_k, m, 6)` (truncated) when `m > 1`, and `B_k` (the
   whole remainder) when `m <= 1`; never below 0. (Controller, 2026-11-28: this is the same step the repayment re-spread
   uses. Base case 100 / 3: 100/3 = 33.333333, 66.666667/2 = 33.333333, last = 33.333334; the installments sum to `A`
   exactly, Decided 2.) `n = 1`: the one installment is `A`. The chain does not stop at `k = n`: while a balance remains (a
   shortfall from an override) every period after `n` has `m <= 1`, so the whole balance is due in full in the next period,
   until it is 0.
4. **Overrides (owner, 2026-11-28) and the amount deducted.** The amount deducted in period `k` is the scheduled
   installment, except when HR overrode the Advances component of the employee's line for that period (group and start):
   the override value `O` is then what that period deducted, shared over the employee's advances **oldest first** (by
   `date`, then `created_at`, then id). Because that couples the advances, the chain is walked per employee, all advances
   together, period by period:
   a. each advance, in that order, takes `min(its scheduled installment, what is left of O)`;
   b. if `O` is above the total scheduled due, the excess goes to the same advances in the same order, each up to its
      remaining balance after (a);
   c. the difference to the schedule stays owed (or is credited) and re-spreads over that advance's remaining
      installments by step 3, exactly as a repayment does. If no installment remains (the last one, or any period after
      `n`), the remaining balance is due in full in the next period of the chain.
   An unplanned day advance (step 6) takes part in the order with its date, as a one-payment advance; if an override changes
   what it deducts, it joins the chain like any other (its balance is carried forward).
5. **Due in `$p`.** The scheduled installments (after the overrides of the periods before `$p`) whose period equals `$p` (group
   and start); `p`'s own override is applied by the sheet as today. An advance whose chain does not reach `$p` adds nothing.
6. **Unplanned day advances (n = 1, no row).** Their installment is the day's amount in the period that holds the day, found
   by date range, not by the chain, so the sum is exactly today's sum of day advances (Decided 1 and the October proof
   below). When the employee has an override of the Advances component in a period before `$p`, the advance joins the chain
   (step 4); October has no such override.
7. **Balance as of `D`** (Cairo today by default): per advance `A − Σ amounts deducted in periods ending on or before D − Σ
   repayments dated on or before D`, where the amount deducted is the scheduled one or the override's share (step 4); the
   employee's balance is their sum. A period that has not ended is still owed.
8. **Payroll override** is read as in step 4: one query of the live `payroll_overrides` rows with `component = 'advances'` for
   the employees asked about, keyed by (employee, group, period start) (`PayrollSheet.php:172` reads them the same way).
   `dueForPeriod(p)` takes the overrides of periods before `p` into account; the balance and the termination check take every
   override up to their date. The screen marks an overridden period's installment and shows the amount deducted. An override
   above the balance is refused (next section).

Every installment amount is a decimal string, summed with `Money::add` and shown rounded at display only. Nothing rounds in
between (`Money.php`).

### Validation the writes share

- A plan or repayment may not leave a period's due negative or the balance negative: a repayment above the advance's balance
  on its date is a 422 `repayment_exceeds_balance`.
- **Override above the balance (owner, 2026-11-28):** an override of the Advances component above the employee's total balance
  due by that period's end (`Σ over advances dated on or before the period's end: A − deducted before the period −
  repayments dated on or before the period's end`, unplanned day advances included) is a 422
  `advances_override_exceeds_balance`, so an advance with no ledger row can no longer be typed as an override. It is
  validated in the payroll override write path (`PayrollSheet::addOverride`, which already computes the line;
  `PayrollRules::override` stays the shape check), under the employee's advisory lock below.
- **A later write keeps the override valid (review, 2026-11-28):** every ledger write (advance, plan, repayment, deletes) and a day advance lowered or cleared re-checks each live Advances override of the employee against `balanceDueAt` of its period, in the write's transaction; one now above the balance is the same 422 and nothing is written.
- After any write the reader re-derives the advance's schedule inside the write's transaction; the writes below use the
  difference (the freeze rule).

## Engines (what changes, and why October cannot move)

All three engines already take HR's period inputs as an `entry` array; the reader's value goes in as `entry['advances']`, so the
engines' signatures do not change and stay pure.

- `PayrollSheet::lines` (`PayrollSheet.php:159-190`) calls `AdvanceLedger::dueForPeriod($p, $employees)` once and merges the
  employee's value into the engine entry (`self::engineEntry` no longer reads `advances` from the entry).
- **OfficeEngine** (`OfficeEngine.php:58`): already `$entry['advances'] ?? '0'`. No code change. The October office test runs
  at engine level with the workbook's totals as the entry (`PayrollOctoberTest.php:90`), so it is untouched.
- **MonthlyFieldEngine** (`MonthlyFieldEngine.php:54`): `Component::Advances->value => $entry['advances'] ?? '0'` instead of
  `$sum['advances']`.
- **DayLaborerEngine** (`DayLaborerEngine.php:38`): the same one-line change.
- The per-day `parts['advances']` of the field and day-laborer engines (`MonthlyFieldEngine.php:154`,
  `DayLaborerEngine.php:81`) keep showing the advance taken that day (the disbursement) in the day breakdown; they are no
  longer summed into the component. `DayInput::$advance` and `PayrollInputs.php:115` stay.
- **Cutover (controller, 2026-11-28):** the migration and the code ship together; after deploy the API refuses `advances` on an
  office entry. No other cutover rule.
- **Engines take `$entry['advances'] ?? '0'`** and `PayrollSheet` always passes the reader's value. October goes through
  `PayrollSheet` (`PayrollOctoberTest.php:45-65,354-361`); office through `OfficeEngine` with the entry (`:67-96`).
- **Why October cannot move.** October has no plan rows and no manual rows, so for every field and day-laborer person the
  reader returns (step 6) the sum of the period's non-deleted day advances: the same rows `EffectiveDays` hands the engines
  today. A feature test asserts, for every October person, `dueForPeriod == Σ the days' advance amounts`, and
  `PayrollOctoberTest`, `expected-differences.json` and the generated report pass with no edit. Office October is unchanged
  because the office advance enters the engine through the same `entry['advances']` key.
- Unit tests that fed advances through days (`DayLaborerEngineTest.php:125`, `MonthlyFieldEngineTest.php:225`) now feed the
  entry with the same expected numbers (controller, 2026-11-28). That is the only edit to existing tests besides the payroll API tests below.

### Payroll entry and API changes

- `advances` leaves `payroll_entries` (migration below), `PayrollSheet::AMOUNTS` (`PayrollSheet.php:36`), `PayrollRules::ENTRY_FIELDS['office']`
  (`PayrollRules.php:19`) and `PayrollInputs`/`engineEntry`. A body that sends `advances` is a 422 «field not used» like any
  other unused field (`payroll_field_not_used`).
- `advances` is no longer an entry field, so `PayrollRules::override` (which refuses the type's entry fields) now allows an
  Advances override for office too, as it already did for the field types; the override means "the amount deducted" and is
  validated against the balance (above).
- The line's `entry` no longer carries `advances`; the line's `components.advances` is unchanged in shape.
- `tests/Feature/PayrollApiTest.php:31,39,199-205` and the office part of `PayrollSheetTest` change accordingly; the frontend
  `payroll.tsx:28` drops `advances` from the office input cells and shows the component read-only for every type with a link to the
  employee's «السلف» tab. This minimal frontend change ships in Slice 1 (controller, 2026-11-28) so the frontend gate stays clean.

## Office data migration

One migration `2026_11_xx_create_advances_ledger.php` (name after the timestamp convention of `database/migrations/`):

1. Create both tables, constraints and indexes.
2. For every non-deleted `payroll_entries` row with `employee_type = 'office'` and `advances > 0`: insert an
   `employee_advances` row `source = 'manual'`, `date = period_start`, `amount = advances`, `installments = 1`, `note` = «منقول
   من مدخلات المرتبات» (migrated), `legacy_entry_id = the entry id`, `created_by` = the entry's. Office period = calendar
   month and `period_start` is its first day, so the single installment lands in the same month: the sheet gives the same
   number. One non-office row with `advances > 0`, which the API refused, is not expected; if found, the migration aborts
   with the row's id instead of dropping it.
3. Drop the `payroll_entries_advances_check` constraint and the `advances` column.
4. `down()`: add the column back, copy each row with a `legacy_entry_id` into it, drop the tables.

The migration is data-only for the numbers HR typed; a test seeds an office entry with advances, runs the migration step's
logic (or the migration against a fixture DB) and asserts the sheet's advances component is identical before and after.

## API

Under `/api/v1/advances`, response envelope as the payroll API (`ApiEnvelope::single`), money as a 6-decimal string, errors as
the CRM envelope. Permission names resolve like payroll's: `payroll.view` (GET) and `payroll.manage` (writes) through the
`permission:` middleware, scope `.all` only, so a site manager is 403 on every route
(`routes/api.php:200-206` is the pattern; the route group goes in the owner's shared `api.php`).

| Method, path | Permission | Body | Success | Errors besides 401/403 |
|---|---|---|---|---|
| `GET /employees/{employee}` | `payroll.view` | query `as_of` (date, default today) | 200 `ledger()` | 404; 422 `as_of` |
| `GET /open` | `payroll.view` | query `q`, `page` | 200 `[{employee, balance, next_installment}]`, paginated | |
| `POST /employees/{employee}/advances` | `payroll.manage` | `{date, amount, installments, note}` | 201 the ledger | 404; 422 per field (`employee_not_employed`; a date after today is refused); 423 `period_locked` |
| `PUT /employees/{employee}/plan` | `payroll.manage` | `{advance_id}` or `{day: date}`, `{installments, version}` | 200 the ledger | 404; 422; 409 `concurrency_conflict`; 423 `period_locked` |
| `POST /employees/{employee}/repayments` | `payroll.manage` | `{advance_id}` or `{day: date}`, `{date, amount, note}` | 201 the ledger | 404; 422 (`repayment_exceeds_balance`, `date`); 409 `concurrency_conflict`; 423 `period_locked` |
| `DELETE /employees/{employee}/advances/{advance}` | `payroll.manage` | `{reason, version}` | 200 the ledger | 404; 409 `concurrency_conflict`; 422 `advance_has_repayments`; 423 |
| `DELETE /employees/{employee}/repayments/{repayment}` | `payroll.manage` | `{reason, version}` | 200 the ledger | 404; 409; 423 |

- `{employee}`, `{advance}`, `{repayment}` are UUIDs else 404 (`whereUuid`, as payroll). An employee who does not exist is 404.
  A site manager is 403 first (permission middleware), never 404.
- `PUT …/plan` body: exactly one of `advance_id` (a manual advance or an existing plan row) or `day` (the date of a day
  advance with no row yet; the day must hold an advance, else 404). `installments` is an integer 1 to 120 (JSON integer,
  `integer:strict`, as `PayrollRules` counts). `version` is the row's as read, null while a day advance has no row; a stale
  one is a 409 `concurrency_conflict` (`ConcurrencyConflict`, `bootstrap/app.php:109`), as `PayrollSheet::saveEntry` does.
  Setting `installments` to 1 on a day advance deletes its plan row (audited); on a manual advance it sets 1.
- Deleting a manual advance with repayments is refused (`advance_has_repayments`): HR deletes the repayments first.
  A day advance's amount is not deleted here: HR clears it on the day, which drops the plan.
- **Frozen** (Decided 11): the answer is the existing attendance refusal `period_locked`, status 423
  (`AttendanceRefusal.php:44`), with the first locked period's group and start in `details`, so the page shows the same
  message as the attendance pages. No new code is needed (controller, 2026-11-28).
- The 404/422 order is the payroll API's: permission, then the body is validated, then the employee and rows are found.

### Write rules (all writes)

Each write runs in one transaction that first takes the employee's advisory lock
(`pg_advisory_xact_lock(hashtextextended('advances:'.id, 0))`, as `LeaveRequestLock::forEmployee`), so a plan write, a
repayment and the termination check never interleave. Then:

1. Check the version (`ConcurrencyConflict`).
2. **Freeze.** Derive the employee's due-per-period map for the advance before and after the change; for every period whose
   amount differs, call `PeriodGuard::assertOpen` (`PeriodGuard.php:17-24`: shared advisory lock, then a 423 if locked). The
   exact trigger is therefore "an installment of this advance in a locked period would change", not "any period of the
   plan is locked": a plan whose first installment is in a locked period and whose later ones are untouched may still have a
   repayment dated after it.
3. Save; the model's `Audited` hooks write the audit row with before/after.

## Permissions

`payroll.view.all` and `payroll.manage.all` exist (`2026_11_11_000002_add_payroll_permissions.php`): view for HR, CEO and the
developer, manage for HR and the developer. No new permission and no new migration of grants. A site manager holds neither,
so every route is 403; the employee page's «السلف» tab is not rendered for them (the frontend checks the permission by name,
never by role). No payroll field appears in any site-manager payload: the day's `advance_amount` already stays out of the
site-day read (`SiteDay.php:31`) and nothing here changes it.

## Audit and versioning

- Both models use `Audited`: CREATED, UPDATED and DELETED with before/after through `AuditLog::record`. A plan change is an
  UPDATED of `installments` (day plan: CREATED the first time); the deletes carry the HR reason in the UPDATED that precedes
  the soft delete, as `PayrollSheet::revertOverride` does (`PayrollSheet.php:152-156`).
- `LogMasker::SENSITIVE_KEYS` already masks `amount` (`LogMasker.php:20`); the ledger adds nothing sensitive beyond it.
- `version` increments on every update; the writes above check it like `saveEntry`.

## Freeze rule

See "Write rules", step 2. It reuses `PeriodGuard::assertOpen` and so shares its advisory lock with the attendance lock: a
lock of a period waits for an open ledger write and the ledger write then sees the lock. The group of a period is the one the
chain resolved (an engineer's installment is checked against the engineers' period). A period that has not been locked is
free: payroll close (item 5) will replace this check with the payroll period's own lock when it exists.

Day edits are not ledger writes: a day's `advance_amount` change in an open period reshapes its plan through the reader
(the plan follows the new amount, step 1 of the algorithm). The attendance lock already refuses the edit when the day's own
period is locked. A later installment in a locked period (possible only if a later period was locked before the day's
own) is not checked on a day edit: period locks are taken in order (controller, 2026-11-28).

## The plan follows the day

- **Amount changed (not dropped):** nothing to do; the reader reads the day's current amount (Decided in approach B).
- **Day cleared, its advance emptied, or lowered below the repayments (controller, 2026-11-28):** Payroll registers one Eloquent
  listener in `AppServiceProvider::boot` next to the Leave ones (`AppServiceProvider.php:46-49`). It fires when an
  `AttendanceDay` is saved with `advance_amount` going from a value to null or 0, or is soft-deleted, or has its advance
  lowered below the sum of the repayments recorded against its plan row. If the day has a plan row with repayments (or the
  lowered amount is below them) it throws an `AttendanceRefused` with a new `AttendanceRefusal` case `advance_has_repayments`
  (status 409, added to the 409 arm of `AttendanceRefusal::status()`), so the existing renderer and `bulk`'s catch list handle
  it (`bulk` aborts whole, as for any `AttendanceRefused`; never a 500). Otherwise it soft-deletes the day plan row of
  (employee, date) (audited, reason «حُذفت السلفة من اليوم»). It never creates a plan row. It ignores the `AttendanceLocks`
  restore (`AttendanceLocks.php:103-106`) unless that restore drops an advance that has a plan. Only `save`, `bulk` and `clear`
  can reach the drop in practice (the imports keep unsent cells; `decideRequest` only fills an empty day). Eloquent events
  fire in the same transaction as the day's save. HR deletes the repayment first. (Verified: no code path writes
  `attendance_days.advance_amount` with the query builder; `SiteService.php:82` and `DayCrew.php:350` only read.)
- The reader also ignores a plan row whose day holds no advance (belt and braces if a row survived).

### The four write paths of the day's advance (unchanged)

All reach `AttendanceDays` and the one private `write` (`AttendanceDays.php:324`) or `decideRequest`:
1. The day editor, `save` (`:89`) and `bulk` (`:149`), through `write`.
2. The per-type template, `AttendanceImport` → `writeCell` (`:208`), keeps the advance on a change of site (rule P28, `kept` `:450`).
3. `SiteWorkbookImport` (`:236`) → `writeCell`, W9 and W10 (office refused).
4. `AttendanceRequests::decide` (`:114`) → `AttendanceDays::decideRequest` (`:103-127`): an approved advance request writes
   `advance_amount` only if the day holds none.
None of them is edited. The ledger is a reader of the day.

## Termination and open items

`EmployeeOpenItems` (`Employees/Application/EmployeeOpenItems.php`) carries only the employee id, and the Leave listener
(`AppServiceProvider.php:49` → `LeaveRequests::openRequests`) needs no date. A remaining balance depends on the date (the final
period still deducts), so the event gains an optional `?string $date = null` (controller, 2026-11-28) and `EmployeeService::openItems`
(`EmployeeService.php:214,602-610`) passes the termination date being saved. This is the one edit to the Employees module.

New listener (registered with the Leave one): `AdvanceLedger::openAtTermination($employeeId, $date)`:
- takes the employee's advisory lock (the write lock above), so it serialises with plan writes;
- for each advance, `remaining = A − Σ amounts deducted (overrides included, step 4) in periods up to and including the period that holds $date −
  Σ repayments dated on or before $date`; the period holding the date is the employee's last pay period (Employment: the type held on `$date`), so
  an installment due in it is deducted from the final pay and is not open;
- returns `[{kind: 'advance_balance', id: advance id or the day date, amount: remaining}]` for each advance with `remaining > 0`.

`EmployeeHasOpenItems` (409 `employee_has_open_items`, `Domain/EmployeeHasOpenItems.php`) then lists them with the leave items,
so HR settles the balance (records the cash, or lowers the plan, which is a ledger write) before saving the date. Because
open items are `array<string, string>`, `amount` is a 6-decimal string. A count-1 advance never blocks a termination (its one
installment is in the period of the date or earlier).

## The advance PDF and Release 3 item 1

- `previous_advance` is a yes/no field of the printed advance request's finance section, answered by HR when it generates the
  form (`AdvanceRequestPdf.php:28,36`; dropped for a caller without pay, `PdfExports.php:62-63`). It is a snapshot on a paper
  form signed by hand, so the ledger does **not** write or read it automatically: no
  automatic prefill and no balance hint, unchanged (controller, 2026-11-28). The snapshot is never changed after generation.
- Release 3 item 1 (`hrms-module-plan.md`, line "advance" as an in-app request type) stays as the module plan already says
  (line 231): the approval is on paper, the system records the request and prints it, and approval, disbursement (the day's
  amount or a ledger entry) and repayment stay separate records. This feature adds no approval state and no approve button.
  An approved paper advance reaches the ledger as a day advance (the existing four paths) or as a manual advance HR types.

## Screen (Slice 2)

«السلف» tab on the employee page, beside the leave and documents tabs (`pages/employee-leave.tsx`,
`pages/employee-documents.tsx` are the pattern), shown only with `payroll.view`; the add, set and record actions only with
`payroll.manage`.

- **Header:** the balance now (red when > 0, as of today) and the date it is as of.
- **Advances table:** one row per advance, newest first: date, source («على اليوم» / «يدوية»), amount, installments, repaid,
  balance; a row opens to its **installments**: number, period (group and dates), amount, status (deducted / due), and a
  mark when that period's advances were overridden (the amount shown is the amount deducted). A day advance with no plan shows «دفعة واحدة».
- **Actions per row:** «تقسيط» (set installments: a dialog with a count, the derived schedule shown before saving, Save),
  «تسجيل سداد» (a dialog: date, amount, note; shows the new schedule before saving), «حذف» for a manual advance (a reason).
- **Add advance** button: date, amount, installments, note (the opening balance is this, dated at go-live, with a note).
- **Repayments** list under the table: date, advance, amount, note, delete with a reason.
- **States:** loading skeleton; empty («لا توجد سلف»); a frozen refusal shows the attendance message with the period; a stale
  409 offers a reload; 403 never renders the tab; a failed save keeps the dialog open with the field errors.
- **Open balances** page or section under «المرتبات»: employee, balance, next installment date; search; opens the employee's tab.
  (`GET /advances/open`; stays in Slice 2, controller, 2026-11-28.)
- Payroll sheet: the advances cell is read-only for every type, with a link to the tab (the cell change is Slice 1).
- All strings through i18n, namespace `advances.*` in `frontend/src/locales/ar.json` and `en.json` (keys for every label,
  status, error code and the dialogs above), Arabic RTL default; amounts are display-rounded to 2 decimals only.

## Tests

PHPUnit (backend), written before the code each covers:
- **Schedule (unit, `AdvanceSchedule`):** n=1; n=3 with remainder (100 / 3 → 33.333333, 33.333333, 33.333334); n that divides
  evenly; the last takes the remainder; sums to A for several A and n; all with strings.
- **Periods:** installments across month end for office; across the 25th/26th for engineers; across the 15th/16th for day
  laborers; across a year end.
- **Repayment:** a repayment in period 1 lowers installment 1; mid-plan re-spreads over the remaining count; two repayments;
  a repayment clearing the balance zeroes the rest; above the balance is `repayment_exceeds_balance`; deleting a repayment
  restores the schedule.
- **Type change:** engineer → office mid-plan continues in calendar months; day laborer → engineer.
- **Freeze:** a plan change or repayment altering an installment in a locked period is 423 and writes nothing; one that does not
  touch it passes; the lock race (a lock waits for an open write).
- **Termination:** a balance after the last period is `employee_has_open_items` 409 listing `advance_balance`; a count-1
  advance does not block; recording the repayment clears it.
- **Day follows plan:** the day's amount changes → the schedule follows; the day cleared → the plan row soft-deleted and audited;
  a repayment on the plan blocks the clear.
- **Permissions and scope:** HR and developer write; the CEO reads and cannot write (403); a site manager 403 on all routes;
  nothing of the ledger in any site-manager payload.
- **Concurrency:** a stale `version` is 409; two concurrent first plans on one day advance, one wins.
- **Audit:** each write has before/after rows.
- **Office migration:** stored office advances become manual advances; the sheet's component is the same before and after;
  `down()` restores them.
- **October unchanged:** `dueForPeriod == Σ day advances` for every October person; `PayrollOctoberTest`,
  `expected-differences.json`, the generated report and `ExcelDifferencesCommand` output are byte-identical.
- **Override (owner, 2026-11-28):** an override lower than the due re-spreads the rest; an override on the last installment
  carries the difference to the next period; an override across two advances allocates oldest first (and the excess to the
  oldest balances); an override above the balance is 422 `advances_override_exceeds_balance`; the termination check counts an
  override; the balance counts overrides up to its date.
- **Day follows plan, added:** `advance_has_repayments` 409 when the day's advance is lowered below the repayments, soft-deleted
  or cleared; `bulk` aborts whole with the same 409; the lock restore without a plan does not fire it.
- **Payroll API:** `advances` on an office entry is 422; an Advances override works for every type; a deduction above the net
  shows `negative_net`.
- Frontend (Vitest): the tab renders for `payroll.view` only; the dialogs preview the schedule; the error and stale states;
  the payroll sheet's read-only cell.

Gates as `backend/CLAUDE.md` and `frontend/CLAUDE.md`; the backend test command here is `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit`
(`php artisan test` warns without `backend/.env`). Baseline of the backend suite on `origin/main` (f0f3769): 1289 tests,
15114 assertions, all passing.

## Docs updated in the same PR

- `docs/calculations.md` §6: the schedule (first period, chain, truncated installment and remainder, repayment re-spread,
  balance as of a date, type change, freeze, termination); W9 and W10 gain "the day's advance is the disbursement; deduction
  comes from the ledger (§6)"; sections 1, 2, 3, 4 say "advance installment = §6" (§1 already does).
- `CONTEXT.md`: **Advance** (disbursement vs ledger), **Advances ledger** (سجل السلف), **Installment**, **Repayment** (سداد),
  **Balance**; the Payroll entry term loses office's advances.
- `docs/hrms-module-plan.md`: Release 2 item 3 status line (built / not built), the "Status: built" line of item 2
  (advances now from the ledger), the open-items sentence (advances join it), the office advance in the engines section.
- `docs/superpowers/specs/2026-11-09-payroll-engines-design.md`: amend the "advances live on the entry" paragraph and the
  non-goal (dated, "Amended 2026-11-28").
- `docs/client-questions.md` R29: the opening balance is typed as a manual advance at go-live (default, still the client's call).

## Edge cases

- **A planned day advance's period is locked:** the day cannot be edited; the plan can only change in ways that leave that
  period's installment untouched.
- **A later period locked before the day's period:** a day edit (outside the ledger) could alter its installment. Not
  checked; HR locks in order (controller, 2026-11-28).
- **Advance dated before the employee's hire or after termination:** 422 `employee_not_employed` (manual); a day advance exists
  only on an employed day.
- **Day advance on a leave day** (kept by P28): counts as any other.
- **Employee archived or leaving with an open balance:** blocked by the open item; an archived employee's ledger stays readable.
- **Two advances on one day** can only be manual; a day carries one amount.
- **Day laborer's half-month with several advances:** each is its own advance; the due is their sum.
- **Employee with no type on a date of the chain** (gap in the type history, or a leaver): the chain keeps the last type held.
- **Amount or count change after repayments:** the schedule is re-derived from (A, n, repayments); a count lowered under the
  periods already deducted is refused by the freeze rule when an already-locked period would change, else it re-spreads.
- **Override smaller or larger than due:** it is the amount deducted; the difference re-spreads (Algorithm step 4). An override
  above the balance is refused. Adding or reverting an override in an earlier period changes later installments; a later
  override that then exceeds the balance is capped by the allocation (step 4b) and the screen shows what it took.
- **A deduction above the net:** the sheet shows `negative_net`; HR overrides the Advances component (or the plan) as for any
  component. Nothing is capped automatically (Decided 7).
- **Go-live opening balance in the past:** a manual advance dated at go-live, installments 1 or n, deducted in its own period
  if that period is still open, else refused by the freeze rule; HR dates it in the first open period.
- **Employee deleted:** `restrictOnDelete`; employees are archived, not deleted.

## Settled 2026-11-28

Owner decision, replacing the former open point 4: **an Advances override is the amount actually deducted** (Algorithm step 4,
"Validation the writes share", Tests). The ledger no longer ignores overrides and the "badge only" proposal is gone.

Controller calls (controller, 2026-11-28):
1. Repayments are per advance (`advance_id`); two tables, `employee_advances` and `advance_repayments`.
2. A frozen period is refused with the existing `period_locked`, status 423.
3. The 120-installment cap stays a technical validation bound, no setting.
4. A day edit that alters a later locked period is not checked (period locks are taken in order).
5. `previous_advance` on the PDF is unchanged: no prefill, no balance hint.
6. `EmployeeOpenItems` gains the optional date.
7. The open-balances list (`GET /advances/open`) stays in Slice 2.
8. Engines read `$entry['advances'] ?? '0'`; `PayrollSheet` always passes the reader's value; the two engine unit tests feed the
   entry with the same expected numbers.
9. The day-follows-plan listener throws `AttendanceRefused` (`advance_has_repayments`, 409); see "The plan follows the day".
10. Cutover: migration and code ship together; the API then refuses `advances` on an office entry.
11. Installment rule: `bcdiv(B_k, remaining count, 6)` with the last taking the remainder (Algorithm step 3); the base case
    100 / 3 gives 33.333333, 33.333333, 33.333334.
12. Gate command: `bash .claude/gate-adv/wt-run.sh php vendor/bin/phpunit`.
13. Slice 1 includes the minimal `frontend/src/pages/payroll.tsx` change.

Still the client's: R29 (opening balances: the date, and whether to import old ones); the manual advance serves whichever
answer comes.

## Left to the builder

Class and method names, migration file name, the exact columns of the screens, the wording of the Arabic strings (the owner
approves the sliced UI through screenshots, as in the working agreement), within `docs/coding-standards.md`.
