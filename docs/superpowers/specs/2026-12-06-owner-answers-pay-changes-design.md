# Pay changes from the owner's answers of 2026-12-05 (Q27, Q24, Q28, Q3)

Date: 2026-12-06. Status: the owner accepted every default on 2026-12-06 (decision lines below); ready to build. Docs only: no code, and `docs/calculations.md` is not edited here; each section
below names the text the build PR changes. Each change is its own PR (the owner's answers say so), in this order: **Q27**
(one setting), **Q24** (one field, fixtures move), **Q28** (shared minute rules), **Q3** (new data, API, UI).
Builds on: `docs/superpowers/specs/2026-11-09-payroll-engines-design.md` (engines, entry, override),
`docs/superpowers/specs/2026-11-28-payroll-period-close-design.md` (snapshots, freeze).
Read for this spec: `docs/coding-standards.md` §6, §7, §9, §13; `docs/calculations.md` §0–§4, §13; `docs/excel-system-analysis.md` §6.
Mark: **(A)** an assumption of this spec. Every former open question is now a decision line "owner 2026-12-06".

Facts that hold for all four (read in code, 2026-12-06, `origin/main` 65c6a2c):
- A closed or approved period is served from its snapshot (`PayrollSheet::status`, `PayrollSheet.php:141-165`, `sheet()` at `:56-72`), whose
  `settings` and `rates` were stored at close (`PayrollSheet::compute`, `:81-99`). A new setting, field or rule therefore never moves a
  closed period. An open period recomputes on read with the current values.
- Settings carry no effective date (`BusinessRules`, key → string, audited by `Setting`'s `Audited` trait). A change applies to every open period at once; HR
  changes one after closing the period that should keep the old value. Accepted limit (owner 2026-12-06): an ended but unclosed period recomputes with a changed setting, as with every existing setting; HR changes settings after closing.
- The engines are pure: `OfficeEngine`, `MonthlyFieldEngine`, `DayLaborerEngine` take `DayInput[]`, `Rates`, HR's entry. `PayrollInputs` assembles them
  (`PayrollInputs.php:45-57` rates, `:68-140` days).

---

## 1. Q27: the tower transport divisor becomes a setting

### 1.1 Owner decision
`docs/client-questions.md` q27: «رد المالك 2026-12-05: الرقم 4 يصبح إعداداً تضبطه الـHR، بقيمة أولية 4. يُنفَّذ في PR منفصل.»
`docs/hrms-module-plan.md` line 103: "Q27 the tower transport divisor 4 becomes an HR setting seeded at 4".

### 1.2 Today
- Formula `docs/calculations.md:69`: tower = tower days × day rate ÷ 4, "the 4 is a constant in code, not a setting".
- Code: `OfficeEngine.php:39`: `Money::div(Money::mul(tower_days, $salary), Money::mul($r->monthDays, '4'))`. The `'4'` is the only literal. Office only: `MonthlyFieldEngine` and
  `DayLaborerEngine` have no tower; `tower_days` is in `PayrollRules::ENTRY_FIELDS['office']` only (`PayrollRules.php:22`) and in `PayrollSheet::COUNTS` (`:44`).
- The only caller of `OfficeEngine::compute` is `PayrollSheet::lines` (`PayrollSheet.php:320`) and the October test (`PayrollOctoberTest.php:87`).
- `Rates` (`Rates.php:18-25`) carries the settings an engine needs; built in `PayrollInputs::rates` and in four tests
  (`OfficeEngineTest.php:179`, `MonthlyFieldEngineTest.php:148,303`, `DayLaborerEngineTest.php:142`).
- The payslip prints the tower as «بدل انتقالات» (`PayslipRows.php:17`), from the snapshot's amount: no formula there.
- Settings API: `SettingController::RULES` (`:35-65`, in `Settings/Presentation/`) validates each key, `setting.manage.all` writes, `setting.view.all` reads (`routes/api.php:271-272`).
  UI: `settings.tsx` `GROUPS` (`:17-25`).

### 1.3 Change
- **Data:** one migration seeding `tower_transport_divisor` = `'4'` (pattern: `2026_12_04_200000_add_overtime_approval_settings.php`; `down` deletes the row). No schema change. The migration must also call `BusinessRules::forgetCache()` in `up` and `down`
  (as `2026_11_29_100002_add_company_insurance_number_setting.php` does): the settings map is a forever cache (`VersionedCache`), and `PayrollInputs::rates` reads `$s['tower_transport_divisor']` with no default, so a warm cache from before the deploy would fail with an undefined key. `BusinessRules::update` only updates rows that exist, so the migration's insert is also what makes the key writable.
- **Engine:** `Rates` gains `public string $towerDivisor` (required; the four test constructors are updated). `PayrollInputs::rates` reads
  `Decimal::of($s['tower_transport_divisor'], 'tower_transport_divisor')`. `OfficeEngine`: `Money::mul($r->monthDays, $r->towerDivisor)`. Nothing else changes; the
  divisor is read once per sheet through the existing single `BusinessRules::all()` read, so the snapshot stores it in `settings` and `rates`.
- **API:** `SettingController::RULES['tower_transport_divisor'] = ` a new positive-decimal rule, `^(?!0+(\.0+)?$)\d{1,3}(\.\d{1,6})?$` (zero would divide by zero; the existing `DECIMAL` allows 0).
  The value column is `varchar(64)`; fine.
- **UI (HR only, existing screen):** the key goes into the `time` group of `settings.tsx` `GROUPS` (it sits beside the day and hour divisors) with ar and en labels (key `rule.tower_transport_divisor`; the form renders any non-`INTEGER` key as a decimal input, so no other change). Nobody else reaches
  the Settings page (`setting.view.all`: HR, CEO read-only, developer).
- **Audit / permissions:** `Setting` is `Audited` (before/after); `setting.manage.all` (HR, developer) is the existing permission. No new permission.
- **Period lock:** a closed or approved period is served from its snapshot, so it keeps the divisor it closed with. An open period uses the new value on its next read. (A) No effective date, as for every setting.
- **Override:** unchanged: HR may override the `tower` component with a reason (`PayrollRules::override`).
- **PDF / payslip / site costing:** none (the payslip prints the snapshot's tower amount; office has no site costing, §8).

### 1.4 `docs/calculations.md` (changed in the build PR)
- Line 4 already says bold values are settings. §1 line 69 becomes:
  > - Tower transport = tower days × day rate ÷ **tower transport divisor** (`tower_transport_divisor`, seeded **4**, owner 2026-12-05, client question 27; a positive number HR sets in Settings → Rules). The divisor is read at the time the sheet is computed; a closed period keeps the value it closed with.
- Example in §1 unchanged (it has no tower). Add: "S = 9,000, 4 tower days, divisor 4 → 4 × 300 ÷ 4 = **300**; divisor 5 → **240**."
- `docs/client-questions.md` q27 is already struck. `docs/hrms-module-plan.md` line 103: drop "Q27" from the pending list and add a status line.

### 1.5 Fixtures
No change. The office workbook's `tower_days` are all null (`office.json`; the test feeds `OfficeEngine::compute` the workbook's totals), so the 4 stays the divisor in force and no October figure moves. The
engineers (315,451) and day laborers (391,948) totals do not use it.

### 1.6 Tests
PHPUnit:
- `OfficeEngineTest::test_travel_and_tower`: keep the divisor-4 assertion (300); add `test_tower_divisor_is_a_setting` with `towerDivisor: '5'` → `240.000000`, and with `'2'` → 600.
- `TowerDivisorSettingTest` (pattern: `OvertimeApprovalSettingTest`): the migration seeds `'4'`; `PUT /settings` accepts `5` and `4.5`, refuses `0`, `0.0`, `-1`, `abc`, `''` with 422; a site manager gets 403 on write, HR 200, CEO 403 on write and 200 on read.
- `PayrollSnapshotServeTest` style: close an office period, change the divisor, the served sheet keeps the old tower amount; the same change on an open period moves it.
- `PayrollOctoberTest::test_office_october` unchanged and green (proves nothing moves).
vitest: `settings.test.tsx`: the field renders in the time group with its label and saves through the PUT.

### 1.7 Open questions
None that change the build. (Default: positive decimal, up to 3 integer and 6 decimal digits.)

### 1.8 Slices
- **Backend slice** (one PR with the UI line, it is tiny): migration, `Rates`, `PayrollInputs::rates`, `OfficeEngine`, `SettingController::RULES`, tests, `calculations.md`.
- **UI slice** (same PR): `frontend/src/pages/settings.tsx` `GROUPS`, plus the label in the **locale files (shared file: our executor adds the two keys and lists them in the PR)**.
- Shared files touched: the two locale files only.

---

## 2. Q24: a bonus field (مكافأة) for engineers and permanent workers

### 2.1 Owner decision
q24: «رد المالك 2026-12-05: تُضاف خانة مكافأة للمهندسين والعمال المثبتين. تغيير في معادلة المرتبات، وتُحدَّث تثبيتات أكتوبر في PR الخاص به. يُنفَّذ في PR منفصل.»
Plan line 103: "Q24 a bonus field (مكافأة) for engineers and permanent workers, with the October fixtures updated".

### 2.2 Today
- Office and day laborers already have `bonus`: a column of `payroll_entries` (`2026_11_11_000001_create_payroll_tables.php:12`, in `AMOUNTS`), `Component::Bonus` (sign +1, `Component.php:18,41`),
  an entry field (`PayrollRules::ENTRY_FIELDS` `office`, `day_laborer`, `PayrollRules.php:22,25`), typed by HR on the payroll sheet (`payroll.tsx:32-37`), added by `OfficeEngine.php:49`.
  `PayrollSheet::engineEntry` already reads `bonus` for every type (`PayrollSheet.php:398`) and `saveEntry` writes it (`:203`); `PayrollRules::entry` refuses it for the two field types (`:74-85`, `payroll_field_not_used`).
- `MonthlyFieldEngine::compute` (`MonthlyFieldEngine.php:41-58`) has no bonus component; its `$entry` docblock (`:16`) omits it. `Line::net` sums `sign × amount` over whatever components the engine returns (`Line.php:43-51`), so a new component enters the net with no net change.
- Override: `PayrollRules::override` refuses any component that is an entry field of the type (`:103`), so once `bonus` is an engineer entry field it cannot also be overridden: HR types it, and the override of the net/other components still works.
- Payslip: `PayslipRows::of` (`PayslipRows.php:58-80`) adds a row for any non-zero component outside its template and `NEVER` list, labelled by the component key; `bonus` has the label «مكافأة» (`payslip-sheet.blade.php:7`). So the payslip needs no change (to confirm by the test below).
- Today a bonus is paid as a net override with a reason (`calculations.md:108`, Excel error 6).
- Excel error 6 (`excel-system-analysis.md` §6, row 6): Engineer-2 `F37`, 666.67 holiday bonus typed in the outside-minutes column, paid 925.93. The fixture records it as the expected difference `excel_6_bonus_in_minutes`, `extra`, -925.930555 (`expected-differences.json`; `ExcelDifferencesCommand.php:40`).

### 2.3 Change
- **Data:** none (the column exists, nullable `NUMERIC`).
- **Engine:** `MonthlyFieldEngine` returns `Component::Bonus->value => $entry['bonus'] ?? '0'` after `Outside` (the order of the engine's keys is the order of the sheet's columns; old snapshots keep their stored order, `PayrollSheet::rekeyed`). Docblock gains `bonus`. Both field types.
- **API:** `PayrollRules::ENTRY_FIELDS['engineer']` and `['permanent_worker']` gain `'bonus'` (money format via `PayrollSheet::AMOUNTS`, nothing else).
- **UI (HR, payroll sheet):** `payroll.tsx` `FIELDS.engineer` and `.permanent_worker` gain `'bonus'`; the column is the existing bonus input the office and day-laborer sheets render. No new i18n key: confirmed, `payroll.component.bonus` exists in both locales (`en.json:1515` "Bonus", `ar.json:1550` «المكافأة»), and the column header reads it.
- **Who sees it:** the payroll sheet is `payroll.view` / `payroll.manage`, HR and CEO only; a site manager gets 403 (`routes/api.php:225`). No manager-facing screen.
- **Audit:** the entry write is audited by `PayrollEntry` as today (before/after on `bonus`). **Period lock:** `PayrollGuard::assertOpen` in `saveEntry` already refuses a write to a closed period (423).
- **Reason:** owner 2026-12-06: no reason is required for a bonus. It has no reason field, like the office's and day laborers'; the entry's `note` holds a free explanation.
- **Existing net overrides used as a bonus:** stay valid and are not migrated. HR reverts one and types the field to move to the new way (a revert and a new entry, both audited).
- **PDF / payslip / site costing:** the payslip shows the bonus as an «add» row and still sums to the net (so `netOverridden` stays false). Site costing is a day cost (day rate + day extras), and a bonus is not a day cost: unchanged. (A)

### 2.4 `docs/calculations.md` (changed in the build PR)
- §2 line 107 net: `Net = salary + Σ day extra + Σ transport + bonus − absence − deduction − insurance − tax − advance installments (§6)`.
- §2 line 108 replaced by: "- Bonus (مكافأة) = entered by HR on the period's payroll entry, blank = 0 (owner, 2026-12-05, client question 24). It is a period amount with no date, not a day cost, so it is not in site costing (§8). It replaces the net override HR used before."
- §3 line 169 net: `Net = salary + Σ OT money + Σ transport + bonus − Σ lateness − absence − deduction − insurance − tax − advance installments (§6)`; add "Bonus: as §2".
- §1 line 71 and §4 line 188 already have the bonus; no change. Line 372 ("Bonuses ... entered by HR") already true for all types.
- `docs/excel-system-analysis.md` §6 row 6: add "since 2026-12-06 HR types it in the bonus field".
- `docs/hrms-module-plan.md` line 103 and `client-questions.md` q24: status update at merge.

### 2.5 Fixtures (the Excel-difference report moves)
October 2026, Engineer-2 (salary 20,000): the typo 666.67 sits in `outside_minutes` of an undated row (`field.json`, `undated_days[0]`); the system cannot pay it as minutes (no date), so today's difference is `extra` -925.930555 (`excel_6_bonus_in_minutes`).
- Fixture change: Engineer-2's `entry` gains `"bonus": "666.67"` (the bonus the row meant, A). `seedFixture` already writes any non-zero entry key (`PayrollOctoberTest.php:278-281`).
- `expected-differences.json` keeps the `extra` line (-925.930555: the Excel still paid minutes) and gains `{ "label": "Engineer-2", "component": "bonus", "amount": "666.670000", "reason": "excel_6_bonus_in_minutes", "note": ... }`. Engineer-2's net difference becomes -925.930555 + 666.67 = **-259.260555** (the system pays the 666.67 intended; the Excel paid 925.93).
- `assertWorkbook` (`PayrollOctoberTest.php:151-206`) maps the `bonus` component through `asExcel` (sign +1) unchanged; the Excel has no `bonus` column in the field workbook, so the diff is the full 666.67.
- Totals: the **Excel reference total 315,451 stays** (it is the workbook's I27, asserted at `PayrollOctoberTest.php:55`); the **system's field total moves by +666.67** (system = Excel + Σ differences, `:196`). The day laborers (391,948) and office are unchanged.
- `ExcelDifferencesCommand` needs the `bonus` component label («المكافأة») next to its other labels (`:34`) and the reason text of `excel_6_bonus_in_minutes` (`:40`) reworded ("... the system pays it as a bonus"). `docs/reports/2026-10-excel-differences.md` is regenerated (`test_the_committed_report_is_what_the_command_prints`, `:99`).
- Owner 2026-12-06: the fixture amount is **666.67** (the intended holiday bonus), so the report still shows the Excel error. The system total in `docs/reports/2026-10-excel-differences.md` moves 309,637.21 → 310,303.88, and the reworded reason of `excel_6_bonus_in_minutes` (counted twice now) goes into the report the client signs in Release 2: the owner is told in the PR.

### 2.6 Tests
PHPUnit:
- `MonthlyFieldEngineTest`: a bonus of 500 adds 500 to the engineer's and the permanent worker's net; blank/null adds 0; the component is in the line's keys after `outside`.
- `PayrollApiTest`: `PUT .../engineer/.../employees/{id}/entry` with `bonus` is 200 for engineer and permanent worker (was `payroll_field_not_used`), the returned line shows it; day laborer and office unchanged; a bonus override request for these types is refused (`component` in the entry fields); a site manager gets 403; a write in a closed period is 423; a stale version is 409.
- Existing tests that pin today's code and change with it: `MonthlyFieldEngineTest::test_net` (`:227-252`, an exact `assertSame` of the engineer's and the permanent worker's whole `components` array: gains `bonus` after `outside`) and `PayrollApiTest::USED` (`:30-35`, a copy of `ENTRY_FIELDS` that drives the loops at `:142-170`).
- `PayslipRowsTest` (or the payslip PDF test): an engineer line with a bonus prints one «مكافأة» add row and `netOverridden` is false.
- `PayrollOctoberTest::test_field_october`, `test_the_every_expected_line...`, `test_the_committed_report...` pass with the changed fixtures; `docs/reports/2026-10-excel-differences.md` regenerated.
vitest: `payroll.test.tsx`: engineer and permanent-worker rows show the bonus input and send `bonus` in the entry body.

### 2.7 Decisions (owner 2026-12-06)
1. Fixture amount 666.67.
2. No reason required for a non-zero bonus.

### 2.8 Slices
- **Backend slice:** `MonthlyFieldEngine`, `PayrollRules`, the fixtures (`field.json`, `expected-differences.json`), `ExcelDifferencesCommand`, the regenerated report, tests, docs.
- **UI slice:** `payroll.tsx` `FIELDS` and its test. Small enough for one PR with the backend.
- Shared files: none (no route, no locale key expected).

---

## 3. Q28: shifts that cross midnight are handled by the system

### 3.1 Owner decision
q28: «رد المالك 2026-12-05: يتعامل النظام نفسه مع الورديات التي تعبر منتصف الليل بدل تعديل الـHR لهذه الأيام. يُنفَّذ في PR منفصل.»
Plan line 103: "Q28 the system handles shifts that cross midnight itself". It reverses, for these days, the 2026-11-09 answer to q14 ("no wrap around midnight; HR fixes the rare case with a reason").

### 3.2 Today
How a day stores times: `attendance_days` keeps one row per employee and **date**, `in_time` and `out_time` as wall-clock `HH:MM` with no date (`DayRules.php:9`); a permanent worker also keeps `scheduled_in`, `scheduled_out` (`DayRules::FIELDS`, `:14-19`). The day's date is the date the row is filed under; the Excel and `calculations.md:161` already treat an out time before the in time as the next day.

Minute rules (all `DayRules`, callers traced by grep):
| Rule | Code | Effect on a night shift |
|---|---|---|
| Late = `max(0, in − scheduledIn)` on one clock | `DayRules::lateMinutes` `:150-153`; callers `AttendanceDays.php:391` (engineers, day laborers, write), `MonthlyFieldEngine.php:128,130` (permanent worker, payroll), `EffectiveDays.php:180` (hint), `OfficeEngine.php:78` (office, out of scope) | sched 00:00, in 23:50 → 1,430 late |
| OT = `max(0, endMinutes(in,out) − endMinutes(sIn,sOut))` | `DayRules::workerMinutes` `:79-85`, `endMinutes` `:88-91`; callers `AttendanceDays.php:398`, `SiteDay.php:220`, `SiteWorkbookImport.php:233`, `EffectiveDays.php:180`, `MonthlyFieldEngine.php:130` | sched 00:00–08:00, in 23:50, out 08:00 → 1,440 OT |
| Early-departure flag | `MonthlyFieldEngine.php:88-93` (uses `endMinutes`), `DayLaborerEngine.php:60-63` (plain clock compare) | sched 20:00–04:00, in 00:30, out 05:00 → 1,380 false flag; sched 23:50–08:00, in 00:10, out 08:00 → 1,440 |
| Engineers, day laborers, office cannot save out < in | `DayRules::violations` `:61` (`out_before_in`); the bulk default skips an ending-before-start shift `AttendanceDays.php:374-378`; OT is null when out < in `:394-398`; the site workbook import sends OT only when out >= in `SiteWorkbookImport.php:230` | an engineer's night shift cannot be recorded at all |
| The site manager's screen | `frontend/src/lib/site-day.ts:113` (late count), `:139` `arrivalDiff`, `:142` `departureDiff`, all one clock | shows a night shift as hours late or early (display only) |
Permanent workers are not refused for out < in (the guard excludes them, `DayRules.php:55-60`).

### 3.3 Change
Design: one pure function in `DayRules` (taking `W`) places the arrival and the departure on a timeline anchored at the day's scheduled start, and everything above reads it.

**Which date a night shift belongs to (owner 2026-12-06):** the date of its scheduled start, the date the row is filed under (what the Excel does and what `calculations.md:161` says). A shift 20:00 Thursday → 04:00 Friday is Thursday's row. A shift scheduled 00:00 → 08:00 Friday is Friday's row, and an arrival at 23:50 Thursday is read as 10 minutes early on that Friday row. A shift on the 25th belongs to the 25th's period even when it ends on the 26th; one starting on the 26th belongs to the 26th's. Weekly off and holidays are by the row's date. Nothing moves a row between dates.

**Detection (one new setting `night_shift_window_minutes`, no new column):** from the day's schedule `S` (scheduled in) and `E` (scheduled out), in minutes after the row date's midnight, and `W` = the setting:
```
L      = (E − S) mod 1440                 (L = 0: no night logic, behave as today)
slack  = min((1440 − L) div 2, W)          how far before S an arrival can still belong to this shift
window = [S − slack, S + L)                half-open: an arrival at S + L is the next shift's, as typed
A      = the first of in, in − 1440, in + 1440 that lies in the window; else in    (arrival, on the timeline)
O      = the smallest out + 1440·k that is ≥ A                                       (departure)
late = max(0, A − S)     OT = max(0, O − (S + L))     early = max(0, (S + L) − O)
night shift  = S − slack < 0 or S + L > 1440   (the window leaves [0, 1440))
```
`in` is tried first and is also the fallback. A non-night shift has its whole window inside `[0, 1440)`, so `in − 1440 < 0` and `in + 1440 ≥ 1440` can never be in it: `A = in` always and the formulas are today's, **bit-identical by construction** (the brute-force table below confirms it). Only a night shift can pick another day's instance. `W` caps the slack so an early day shift (07:00–15:00, window starts 03:00) is not a night shift and keeps the `out_before_in` refusal.

**Setting (HR, Settings → time group):** `night_shift_window_minutes`, seeded **240**, integer 0..720 (validated in `SettingController::RULES` with the integer rule used by the other minute settings; `0` switches night logic off for shifts that start after midnight, leaving only shifts that end after it). The migration seeds it and calls `BusinessRules::forgetCache()` in `up` and `down`, as Q27. `PayrollInputs`/`DayRules` callers read it from the same single settings read; the engines receive it through `Rates` (`nightWindow`). UI: the key in the `time` group of `settings.tsx` `GROUPS` with the integer input; locale key `rule.night_shift_window_minutes` (shared file, edited in the same PR and listed in it).

The owner's four cases (`client-questions.md` q28), computed:
| Scheduled | In / out | Late | OT | Early flag | Today |
|---|---|---|---|---|---|
| 00:00–08:00 | 23:50 / 08:00 | 0 (10 min early, A = −10) | 0 | 0 | 1,430 / 1,440 |
| 20:00–04:00 | 00:30 / 05:00 | 270 (A = next day 00:30) | 60 | 0 | 0 / 0, flag 1,380 |
| 23:50–08:00 | 00:10 / 08:00 | 20 | 0 | 0 | late 0, flag 1,440 |
| 23:50–08:00 | 23:50 / 08:00 | 0 | 0 | 0 | as now |
Owner 2026-12-06: case 2 (20:00–04:00, in 00:30, out 05:00) = late 270, OT 60, confirmed. HR can still override.

Re-run of the rule with `W = 240` (`.claude/gate-pay/q28b.js`, node; real output, `spec` vs `today`):
```
00:00-08:00 in 23:50 out 08:00 | spec late 0 ot 0 early 0 | today late 1430 ot 1440 early 0
20:00-04:00 in 00:30 out 05:00 | spec late 270 ot 60 early 0 | today late 0 ot 0 early 1380
23:50-08:00 in 00:10 out 08:00 | spec late 20 ot 0 early 0 | today late 0 ot 0 early 1440
23:50-08:00 in 23:50 out 08:00 | spec late 0 ot 0 early 0 | today late 0 ot 0 early 0
07:00-15:00 in 07:00 out 15:00 | spec 0/0/0 night=false | today 0/0/0
07:00-15:00 in 23:30 out 15:00 | spec 990/1440/0 night=false | today 990/1440/0
06:00-14:00 in 06:20 out 14:00 | spec 20/0/0 night=false | today 20/0/0
16:00-00:00 in 00:00 out 00:00 | spec 0/0/1440 night=false | today 0/0/1440
16:00-00:00 in 16:00 out 00:30 | spec 0/30/0 night=false | today 0/30/0
06:00-03:00 in 06:00 out 03:00 | spec 0/0/0 night=true | today 0/0/0   (Worker-7/17, 2026-09-27)
night flag: 00:00-08:00 20:00-04:00 03:00-11:00 23:50-08:00 06:00-03:00 true; 08:00-16:00 07:00-15:00 06:00-14:00 07:00-16:00 06:00-16:00 04:00-12:00 16:00-00:00 false
brute force, every 15-minute shift/in/out: 3,471 non-night shifts, 31,988,736 combinations, 0 differences from today's late/OT/early
```
(late/OT/early shown as `late/ot/early` where abbreviated.)

**Code (backend):**
- `DayRules`: `arrival(sIn, sOut, in, window): int` and `departure(...)`, one `shiftMinutes(sIn, sOut, in, out): array{late, ot, early}`, and `isNightShift(sIn, sOut, window): bool`. `workerMinutes` becomes a thin call (keeps its signature, adds `early`); `lateMinutes(sIn, in)` stays for office.
- Callers that switch from `lateMinutes` to the arrival with the day's shift end: `AttendanceDays.php:391` (the stored raw late for engineers and day laborers), `MonthlyFieldEngine.php:128`, `EffectiveDays.php:180`. The OT callers keep calling `workerMinutes`. The two early flags (`MonthlyFieldEngine.php:88-93`, `DayLaborerEngine.php:60-63`) read `early` from `shiftMinutes`.
- The `out_before_in` rule for engineers and day laborers (`DayRules::violations`, called from `AttendanceDays.php:536`) becomes: refused unless the day's shift is a night shift. `violations` gets the schedule as a parameter. The bulk default (`AttendanceDays.php:374-378`) fills the shift's own times when the shift is a night shift. Two more `out < in` guards change with it, or the night day still stores no overtime: `AttendanceDays.php:397` (`$out < $in ? null`) and `SiteWorkbookImport.php:230` (`$times[1] >= $times[0]`). `assertRules` (`AttendanceDays.php:525`, one call at `:402`) has the type and the site rule only: the write path must pass it the day's shift (`EffectiveDays::fieldShift`, already computed at `:367` and `:389`). Permanent workers are unchanged (never refused).
- `late_permission` (`afterPermission`, `:140-147`) stays on one clock: a permission is within one day. Owner 2026-12-06: late permissions crossing midnight are out of scope.
- Office: not changed (`OfficeEngine`, `OfficePunches`); office shifts are day shifts. (A)
- No data migration. Days already stored keep their stored late minutes (engineers and day laborers) until the arrival is edited, exactly as `calculations.md` §13 says for days stored before 2026-11-12. Permanent workers' days recompute on read. (A) No backfill command: the owner said HR "overrides these days", so there are only a handful.

**Who sees what (UI):** display only. `site-day.ts` `counts().late`, `arrivalDiff`, `departureDiff` use the same function ported to TypeScript, so the site manager's screen no longer shows a night shift as hours late or early. They need the day's shift end: it is already there (`SiteDay.php:134` returns `fieldShift`'s `{start, end}`; `lib/site-day.ts:10` types it; `site-day-row.tsx:66,68` calls `departureDiff`/`arrivalDiff` and changes with the port). No backend change for the payload. Note it is the employee's pay-row shift, not a permanent worker's per-day `scheduled_in/out` (`PayrollInputs::schedule`). `W` reaches the screen in the same `SiteDay` payload (next to `fieldShift`). Because drafts are typed in the browser, the server cannot compute them; both implementations are checked against the same case table (the four cases + a day shift) in PHPUnit and vitest. The TypeScript is never a source of truth for pay.

**Permissions / audit / lock:** unchanged. No new route. Writes keep `AttendanceDays` versioning, audit and the period lock; payroll keeps the freeze.

### 3.4 `docs/calculations.md` (changed in the build PR)
- New §2c "Shifts that cross midnight (2026-12-06, client question 28)": the window rule above (slack = min((1440 − L) div 2, **night shift window**), half-open window, `night_shift_window_minutes` seeded **240**, HR, Settings → time), the date rule, and the four-case table. §0 (settings list) gains the new setting.
- §2b table rows "Late minutes" (line 142) and "Early departure" (:143): "computed on the shift's timeline (§2c)".
- §2 line 99 (early flag) and line 96-98: same pointer.
- §14 W11 (line 363, the site workbook import): the overtime it sends follows the same night-shift rule (the `out >= in` guard at `SiteWorkbookImport.php:230`).
- §3 lines 157-161: delete the paragraph "Late minutes do not wrap around midnight ... HR overrides" (lines 158-159, the q14 rule and the q28 ⚠️ examples) and replace with §2c's rule; line 161 ("Hours worked ... add 24 h") stays consistent; line 164 "A time earlier than the day's in time is the next day" now reads "the first instance on or after the arrival".
- §13 bullets "Present on a field row..." (the sentence "A default that would end before it starts ... is not filled for engineers and day laborers") and "Late and overtime minutes" (late = max(0, arrival − shift start)): the pointer to §2c, and "refused as out_before_in unless the shift crosses midnight".
- `docs/client-questions.md` q14 gets a note "replaced for crossing shifts by q28 (2026-12-05)".

### 3.5 Fixtures
No figure moves. Checked against the committed days: of the 4,140 fixture days (field 660, day laborers 3,480) two have a schedule that crosses midnight: Worker-7 and Worker-17, 2026-09-27, 06:00–03:00 with in 06:00 and out 03:00: `S = 360, L = 1260`, window `[270, 1620]`, `A = 360`, `O = 1620`, late 0, OT 0, early 0: **identical** to today's (`endMinutes` gives the same). Engineer-3 2026-10-14 in 03:00 (the default 08:00–17:00 shift, window starts 00:30) reads as day 0 late, as today. So `PayrollOctoberTest` passes unchanged; the engineers (315,451) and day laborers (391,948) totals and the Excel-difference report do not move.

### 3.6 Tests
PHPUnit:
- Existing tests that pin today's code and change with it (`tests/Unit/DayRulesTest.php`): `:93` asserts the old `late 1430, ot 1440` for 00:00-08:00 / 23:50 (becomes 0/0); `:76-81`, `:90-93` are exact `assertSame(['late' => .., 'ot' => ..])` so adding an `early` key to `workerMinutes` breaks them all (give `shiftMinutes` the new key and leave `workerMinutes` as is, or update them); `:56-57` call `violations(...)` with no schedule and expect `out_before_in` for 20:00-04:00 (give the new parameter a default that refuses, or change the case). `SiteWorkbookImportTest:320,646,1000` and `AttendanceDaysTest:127` refuse 17:00 → 08:00 on the day shift and stay as they are.
- `DayRulesTest`: a table of the four owner cases and: day shift 08:00–17:00 with in 08:20 / 17:30 / 21:00 / 03:00 identical to the old formulas (the "identical" proof); 07:00–15:00 and 06:00–14:00 are not night shifts (an engineer's out before in is still refused); 16:00–00:00 with in 00:00 is late 0 (half-open window); Worker-7/17 06:00–03:00; L = 0; shift 23:30–07:30 with in 23:20 and 23:50; `W = 0` and `W = 720`; `isNightShift` for 00:00–08:00, 20:00–04:00, 08:00–16:00, 07:00–15:00; out before in outside a night shift is still refused (engineer).
- `MonthlyFieldEngineTest`: a permanent worker's night-shift day: lateness and OT money per the table; no `early_departure` flag in cases 2 and 3; engineer with stored late 270 and HR-approved OT 60.
- `DayLaborerEngineTest`: early flag is not raised on a night shift where `out` clock < `scheduledOut` clock.
- `AttendanceDaysTest` / `AttendanceBulkTest`: an engineer's night day saves (was `out_before_in`), stores late 270 and OT 60 when HR writes the departure, 0 when the site manager does and the approval setting is 1; the bulk "present" default fills 20:00 and 04:00; a day shift typo (out before in) is still refused; stale version 409 and the period-lock refusal still hold.
- `SiteDayTest`: the payload carries the shift end; a site manager's save of a night day follows the same rules.
- `NightShiftSettingTest` (pattern: `TowerDivisorSettingTest`, Q27): migration seeds `'240'`; PUT accepts `0`, `240`, `720`, refuses `-1`, `721`, `1.5`, `abc`, `''` (422); site manager 403 on write, HR 200.
- `PayrollOctoberTest` unchanged and green.
vitest: `site-day.test.ts`: `counts().late` and `arrivalDiff` / `departureDiff` for the table (the same vectors as `DayRulesTest`).

### 3.7 Decisions and accepted limits
Owner 2026-12-06:
1. The rule applies to all field types (engineer, permanent_worker, day_laborer).
2. A night shift belongs to its start date.
3. `L = 0` (a shift of 24 hours or more) gets no night logic.
4. Late permissions crossing midnight are out of scope.

Accepted limits (no code):
- A day-shift worker who stays past midnight (08:00–17:00, out 02:00) is still refused `out_before_in` (engineers, day laborers); permanent workers are never refused.
- A shift over 16 hours can exceed the 960-minute `late_minutes`/`ot_minutes` cap (DB CHECK, `DayRules::outOfBounds`) and is refused `out_of_bounds`: out of scope.

### 3.8 Slices
- **Backend slice:** the setting (migration, `SettingController::RULES`, `Rates`), `DayRules`, `AttendanceDays`, `EffectiveDays`, `SiteDay` (shift end and `W` in the payload), `MonthlyFieldEngine`, `DayLaborerEngine`, tests, `calculations.md`.
- **UI slice:** `frontend/src/lib/site-day.ts` (+ `site-day-row.tsx` if it shows the diffs), tests. Can follow in a second small PR.
- Shared files: the two locale files (`rule.night_shift_window_minutes`, ar and en). No route.

---

## 4. Q3: does a day laborer take transport, per worker

### 4.1 Owner decision
q3: «رد المالك 2026-12-05: يقرر الـHR ومدير الموقع لكل عامل هل يأخذ مواصلات. تفاصيل الآلية، وما يضبطه مدير الموقع وهو لا يرى الأجور، تُحسم عند البناء. يُنفَّذ في PR منفصل.»
Plan line 103: "Q3 whether a day laborer takes transport is decided per worker by HR and the site manager (mechanism settled when built)". `CLAUDE.md`: a site manager never sees or sets wages; the exception is a proposed daily wage whose outcome they read when they open it.

### 4.2 Today
- A worked day of a day laborer pays the fare in full; there is no per-worker or per-day switch (`DayLaborerEngine.php:73-74`: "a day laborer's day stores no transport portion"; `DayRules::FIELDS['day_laborer']` has no `transport`, `:18`).
- The fare is resolved in one place, `FareLookup`: the worker's override for the site, else residence × site (`FareLookup::describe` `:27-38`, `forDay` `:67-75`, `resolved` `:82-94`). Callers: `PayrollInputs::fare` (`PayrollInputs.php:191-205`, through `FareLookup::forDay`, `:198`); `FareService::team` (`:198`) and `describe` (`:292`, `FareController.php:50`). `FareLookup::inForce` (`:47-59`) loads a period's data in three queries. Site costing and the sheet read the engine's transport, so they follow.
- A day laborer paid no fare because none is found is flagged `no_fare` (`PayrollInputs.php:102-104`); a per-worker override of 0 already pays 0 (`Fare::resolve`), but it is per site and a fare amount.
- Who sets fares: HR writes defaults and overrides (`fare.manage.all`: `FareService::saveFare`/`saveOverride`, `assertUnlocked` `:302-308`); a site manager **requests** a new fare amount and HR decides (`FareRequests`, `fare.request.own`, `routes/api.php:150-158`; the notification carries ids and the site name, never an amount, `FareRequests.php:115-125`). A manager already reads their team's fares and sees each person's type (`FareService::team/siteTeam`, `team-fares.tsx`, `site-fares.tsx`); wages are never in those payloads.
- Permanent workers choose transport per day (full, half, none; `calculations.md:166`); engineers get a fare only from an override. Q3 is about day laborers only. (A)
- October: the fixtures run with no day-laborer fares (the Excel pays 0), `calculations.md:182`.

### 4.3 Change
**Mechanism (owner 2026-12-06: direct toggle):** a dated per-worker yes/no, `takes_transport`, set directly by HR **and** by the site manager for their own day laborers, audited, with HR told at once when a manager sets it. No amount is involved, so nothing about wages is exposed or settable: the manager decides *whether*, HR still owns *how much* (the fare table and overrides, and the manager's existing fare requests).

Alternatives (the owner picks, **Q** below):
- **B. Propose and approve:** the manager proposes, HR approves (the fare-request and wage-proposal pattern). Safer for money; slower; one more screen for HR.
- **C. A per-day portion for day laborers** (full / none, as permanent workers have): the manager marks it every day; contradicts "per worker".
- **D. Reuse a fare override of 0 per site:** no new data; but it is per site, hides the intent, and the manager would be typing amounts.
- **E. An undated yes/no column on `employees`:** one column, but a change rewrites every open period and nothing says since when; dated rows match fares and wages.

**Data:** new table `employee_transport_changes`: `standardColumns()`, `employee_id` FK, `effective_from` date, `takes` boolean; unique `(employee_id, effective_from)` (as `employee_fare_overrides`, `2026_10_17_000001_create_sites_tables.php:49-56`: checked, it is a plain `unique`, not partial, and `standardColumns()` adds `deleted_at`; so no route may soft-delete a row, or `updateOrCreate` would hit the unique on a trashed one); model `EmployeeTransportChange` with `Audited` and `HasStandardColumns` in `Sites/Infrastructure/Eloquent`. **No row = takes** (A: today's behaviour, no figure moves until someone turns it off).

**Resolution (one place):** `FareLookup::inForce` also loads the period's `employee_transport_changes` (a fourth query); `forDay` and `describe`: for a **day laborer** whose latest row on the date has `takes = false`, return `source = 'not_taken'`, `amount = '0'` before looking at the override or default. `PayrollInputs::fare` treats `not_taken` as found with 0 (no `no_fare` flag). Engineers and permanent workers ignore the table (their rules do not change). `FareService::team`/`siteTeam` return `takes_transport` for day-laborer rows (`null` for the others) and show `source: 'not_taken'` with a null amount.

**API (new, in `FareController` or a small `TransportController` in Sites):**
- `PUT /api/v1/employees/{employee}/transport` body `{ takes: bool, effective_from: date }`; response: the row and the worker's current value. Same-key rewrite updates (as `FareService::saveOverride`), in a transaction.
- Permissions (proposed names, resource.action.scope): `transport.set.all` (HR, developer) and `transport.set.own` (site manager), with `employee.scope` so a manager reaches only the day laborers whose home site is one of theirs on that date (`EmployeeReach`). A non-day-laborer target is a 422 (`transport_not_for_type`). A manager's `effective_from` must be today or later; HR's may be earlier, in an open period. Both refuse a period that is locked from that date, reusing `FareService::assertUnlocked` (`PeriodGuard::lockedFrom($date, DayLaborer)`); a closed payroll period stays read-only. Checked: `PeriodGuard::lockedFrom` (`Attendance/Infrastructure/PeriodGuard.php:50-56`) reads `attendance_locks` only, and that covers the payroll freeze because close needs the attendance lock and attendance cannot be reopened while payroll is closed or approved (`AttendanceLocks.php:133`, `PayrollGuard::assertOpen`; close design, "Already covered by the attendance lock"). Pass `EmployeeType::DayLaborer`, as `FareService::saveOverride` passes the type.
- Notification to every `transport.set.all` holder when a manager sets it, via `Notifier::notifyOnce` with ids and the site name only (no amount), as `FareRequests::tellHr`; a new kind `transport_changed` needs its text in the notification locale (shared file) and an entry in `NotificationBell.tsx` (confirmed: a typed notification union at `:29-34` and a per-kind map, `fare_requested` at `:138-145`).
- Idempotent by nature (PUT of the same state writes nothing, no audit entry).

**UI:** two places, one endpoint. **HR** sets the switch on the day laborer's employee profile (every day laborer, any site, with or without a site manager). The **site manager** sets it on their transport screen (`team-fares.tsx` / `site-fares.tsx`) for their own day laborers only. Each has the switch «يأخذ مواصلات» and a «من تاريخ» defaulting to today. A «لا يأخذ مواصلات» row shows no amount. Nothing about wages appears (the screens already carry fares, which are not wages). i18n ar/en for every string. No new page or route in the router.

**Audit / lock / override:** the model is audited with before/after; payroll periods already closed stay as they are; HR can still override the `transport` component of a line with a reason.

**PDF / site costing:** transport is in the day laborer's day total, so site costing falls by the unpaid fares automatically; day laborers have no payslip (confirmed: `PayslipController::period` accepts only office, engineer and permanent worker, `PayslipController.php:82-87`; the UI hides it, `payroll-payslips.tsx:17`). No PDF change.

### 4.4 `docs/calculations.md` (changed in the build PR)
- §4 table row "Transport" (line 182): "... fare, **unless the worker does not take transport that day** (`takes_transport`, dated, set by HR or the site manager, 2026-12-05, client question 3): then 0 with no `no_fare` flag. No row = takes."
- §4 line 182's "HR sets every fare ... the team lead reads their own team's fares": add "the team lead (site manager) decides only whether a day laborer takes transport, never the amount".
- `docs/hrms-module-plan.md` line 103 and `client-questions.md` q3 status.

### 4.5 Fixtures
No change: the October day-laborer fixture runs with no fares and everyone defaults to "takes", so every day still resolves to 0 as today; the 391,948 reference and the system total do not move. (Not affected: engineers, office.)

### 4.6 Tests
PHPUnit:
- (`FareLookupTest`, `DayLaborerPayrollTest`, `SiteFaresPayloadTest` and `TransportApiTest` do not exist: new files. Related existing ones: `Unit/AllowanceFareTest`, `Feature/TeamFaresTest`, `Feature/SiteFareRequestsTest`, `Feature/PayrollComputeServeTest`.)
- `FareLookupTest`: a day laborer with `takes = false` from a date gets `not_taken`/0 on and after it and the fare before it, whatever the override or default; no rows = takes; an engineer and a permanent worker are unaffected.
- `DayLaborerPayrollTest` (or `PayrollComputeServeTest`): a half-month with the switch turned off on the 8th pays transport for days 1-7 only, no `no_fare` flag after the 8th; a day laborer with takes and no fare is still flagged `no_fare`; the net changes by exactly the unpaid fares.
- `TransportApiTest`: HR 200 for any day laborer; a site manager 200 for their own and **404/403 for another site's, an engineer's, office, or their own record**; refused `transport_not_for_type` for a non-day-laborer; refused in a locked or closed period (423, nothing written); a manager cannot back-date; validation; an unchanged PUT writes no audit row; an audit row with before/after on a change; HR notification on a manager's change, none on HR's own, carrying no amount; unauthenticated 401; a user with neither permission 403.
- `SiteFaresPayloadTest`: a manager's rows carry `takes_transport` and **no wage field** anywhere in the payload (assert the absence of `daily_wage`, `salary`, `wage`).
- `PayrollOctoberTest::test_day_laborers_october` unchanged and green.
vitest: the employee profile test (HR: switch for day laborers only, PUT, any site), `site-fares.test.tsx` / `team-fares.test.tsx`: the switch renders for day laborers only, sends the PUT, shows no amount when off; no wage text in the manager's view.

### 4.7 Decisions (owner 2026-12-06)
1. Direct toggle by HR and the site manager; HR is notified of a manager's change (alternative B, propose and approve, is not built).
2. No row = takes.
3. A manager cannot back-date; HR can, within an open period.
4. HR sets the switch on the employee's profile (all day laborers); the site manager on their transport screen.

### 4.8 Slices
- **Backend slice:** migration (table + the two permissions with grants), model, `FareLookup`, `FareService`, controller, `PayrollInputs::fare` handling of `not_taken`, notification kind, tests, `calculations.md`. **Shared file: `backend/routes/api.php` (our executor adds the route line and lists it in the PR).**
- **UI slice:** the employee profile (HR switch), `team-fares.tsx` / `site-fares.tsx`, `NotificationBell.tsx` text for `transport_changed`, tests. **Shared files: the two locale files, and `NotificationBell` if it counts as shared (edited in the same PR and listed in it).**
- The contract (route, payload, permission names) goes in the backend PR first.

---

## 5. Order and independence
Q27 → Q24 → Q28 → Q3. Q27 and Q24 both edit `calculations.md` §1-§3 and `Rates`/the engines: merge Q27 first so Q24's `MonthlyFieldEngine` change does not touch `Rates`. Q28 touches `DayRules` and the two engines Q24 edits (different lines). Q3 touches `FareLookup`, `PayrollInputs::fare` and `routes/api.php`. No change depends on another's data; each PR updates `docs/calculations.md` for its own section, and only Q24 moves the October system total (+666.67); Q28 adds the setting `night_shift_window_minutes` (240) with Q27's cache rule.

## 6. Not verified here
- No code or test was run (docs only). The builder check of 2026-12-06 (task 2) resolved the former "to confirm at build" items by reading code: `employee_fare_overrides` has a plain unique (not partial); `PeriodGuard::lockedFrom` covers the payroll freeze through the attendance lock; `SiteDay` already returns the shift end; day laborers have no payslip; `NotificationBell.tsx` needs a per-kind entry; `payroll.component.bonus` exists in both locales. The Q28 rule was then executed (not only checked by hand) against the owner's cases and the fixture days; see the builder check report for the findings it raised.
- The Q28 rule (with `W`) was executed in node (table in §3.3), not in PHP. The PHP and TypeScript ports are checked by the shared vector table in the build PR.
