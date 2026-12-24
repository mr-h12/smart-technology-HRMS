# Smart Tech HRMS — Every Calculation

Every number the system computes, in plain formulas. Source: the client's Excel files (`docs/excel-system-analysis.md`) plus the decisions in `docs/hrms-module-plan.md`.
Values in **bold** are settings (editable, with an effective date). ⚠️ marks a point still open with the client (also listed in `docs/client-questions.md`).

**Applies everywhere**
- No intermediate rounding, as in the Excel. Values are stored as `NUMERIC(18,6)`; screens and PDFs show 2 decimals. An amount typed per day (such as outside money) is stored at 6 decimals too, so where the Excel holds a formula with endless decimals the sum of days can differ in the sixth decimal (`stored_amount_six_decimals` in the October regression).
- HR can override any computed value below. The override needs a reason, is highlighted, is audit-logged, and survives recomputation; if its inputs change later, the screen warns "inputs changed after your edit". HR can revert to the computed value.
- On the payroll sheet a component has one live override: a second is refused (409), so changing one is a revert and a new override, both audited. The final net is HR's net override if there is one; else the computed net moved by each override's change, added for a paid component and subtracted for a deducted one.
- A net below 0 is shown as computed and flagged `negative_net`, never clipped, for every employee type; the flag is checked on the final net, after the overrides.

## 0. Base rates (used everywhere)
For a monthly salary `S` (basic + raise):

| Rate | Formula | Example, S = 9,000 |
|---|---|---|
| Day rate | S ÷ **30** | 300 |
| Hour rate | Day rate ÷ **8** | 37.50 |
| Minute rate | Hour rate ÷ 60 | 0.625 |

For a day laborer, the day rate is the worker's own daily wage (section 4), not S ÷ 30.

Payroll reads S or the daily wage from the pay row in force on each day, and only the wage fields of the type held that day (monthly staff: salary + raise; a day laborer: the daily wage), since an imported pay row may hold the other type's fields. A day with no such wage (no pay row in force, or no salary or daily wage on it) counts its wage as 0 and is flagged `no_wage`: any employed day of monthly staff, a worked day of a day laborer.

The divisor is always **30**, in every month (February and 31-day months included), and the periods are: engineers, permanent workers and office the 26th → the 25th of the next month, in every month (owner, 2026-12-20; this replaces the calendar months and the 1–25 December 2026 bridge of 2026-12-14), day laborers 1–15 and 16 → the end. Both match every October formula (R26, 2026-11-06); the few Excel cells that divide by 31 are pasted values (`excel-system-analysis.md` error #7).

Setting `night_shift_window_minutes` (seeded **240**, whole minutes 0–720, HR, Settings → time group; owner 2026-12-06, client question 28): how many minutes before its start an arrival still belongs to a shift that crosses midnight (§2c). It is read through `Rates` and the `SiteDay` payload.

## 0a. Lateness deduction (every type) — decided 2026-11-03, multiplier per type 2026-11-06
Source: the owner's decision of 2026-11-03 (grace, divisor, wage). The multiplier is fixed per type (2026-11-06, R27), checked against every lateness formula in the October workbooks (office salary sheet, engineers and permanent workers, day laborers 1–15 Oct). The workbooks are reference only and not committed, because they name real employees.

```
chargeable late minutes = max(0, late minutes − 15)          per day, grace applied once
lateness deduction      = chargeable late minutes × wage ÷ divisor × multiplier
```

| Type | Multiplier | Divisor | Wage | October Excel |
|---|---|---|---|---|
| Office staff | **1** | 14,400 = 30 × 8 × 60 | monthly salary after the raise, in force on the day | all 27 rows: net late min × salary ÷ 30 ÷ 8 ÷ 60 |
| Engineers | **1.5** | 14,400 | monthly salary in force on the day | every engineer-template sheet with formulas (6; one more has pasted values) |
| Permanent workers | **2** | 14,400 | monthly salary in force on the day | every worker-template sheet (20) |
| Day laborers | **2** | 480 = 8 × 60 | the daily wage in force on the day | every sheet with a lateness formula (222; 7 have none) |

- The multiplier is the employee type's, never the person's or the job title's. It is already a setting per type in Settings → Rules (`lateness_multiplier_office`, `_engineer`, `_permanent_worker`, `_day_laborer`, seeded 1, 1.5, 2, 2 by `2026_10_19_000001_create_settings`), like `overtime_multiplier`. No sheet in October used another value: the earlier reading "1.5 or 2 per person" came from engineers and permanent workers using two different sheet templates.
- The wage is the system's wage in force on the day. No EGP-per-minute amount is imported or stored.
- Allowances, fares and transport are not part of the wage here.
- The grace is subtracted once. Late minutes stored on a day are the **raw** minutes after the shift start (R18, owner 2026-11-08). The October office sheet typed `=42-15`, minutes already net of grace, so imported office history must not be reduced again.
- Example, 08:00 start: arrival 08:15 → 0; arrival 08:20 → 5 chargeable minutes. Day laborer on 330 with multiplier 2: 5 × 330 ÷ 480 × 2 = **6.875**. Office, salary 9,000, multiplier 1: 5 × 9,000 ÷ 14,400 × 1 = **3.125**.
- Early leave and overtime have their own rules; they reuse neither the multiplier nor the grace.
- No rounding inside the formula (as everywhere), and none on the payable amount either: the net is paid as computed, shown to 2 decimals (owner, 2026-11-09, question 12). HR may override a net with a reason.
- ⚠️ Changes from the Excel: field types had no grace, and the permanent-worker template charged late **hours** × hour rate × 2 from the scheduled start. Both can move the October fixture; every difference goes in the Excel-difference report with its reason. Do not edit the fixture to make a test pass. (The 2026-11-03 rule of a multiplier per employee is withdrawn: 2026-11-06, R27.)

## 1. Office staff (موظفين مثبتين شركة): 26th → 25th (owner, 2026-12-20: in every month)

**Salary parts**
- Salary = basic + raise. The raise is paid (this fixes Excel error #2).
- Incentives (حوافز) = salary − **insured basic**. The payslip shows insured basic + incentives.

**Lateness, from the fingerprint file**
- Shift **09:00–17:00** by default, with a per-employee override. Weekly off **Friday + Saturday**.
- Daily late minutes = max(0, check-in − shift start − **15 grace**)
- An approved late permission moves the day's start to the permission's end (owner, 2026-12-04, answer س1 أ): daily late minutes = max(0, check-in − max(shift start, permission end) − **15 grace**). Inside the permission: 0. See §12.
- Net late minutes = Σ daily late − exemption (entered by HR), never below 0
- Lateness deduction = net late minutes × minute rate × **1** (the office multiplier, §0a). Each late minute costs its own day's salary, so the exemption waives the same share of every late minute: deduction = Σ daily lateness money × net late minutes ÷ Σ daily late minutes.
- The import flags missing punches and early leave (check-out before shift end); HR confirms or edits each flag.
- Office lateness from in time: max(0, in − shift start − **15** grace), where shift start is **09:00** (`office_shift_start`) or the pay-row override. It is shown as a minutes hint; the fingerprint import fills the same fields in Release 2.

**Additions**
- Overtime = OT minutes × minute rate × **1.5**. OT minutes are suggested from check-out − shift end; HR confirms.
- Travel allowance = travel days × day rate
- Borg El Arab transport = Borg El Arab days × day rate ÷ **Borg El Arab transport divisor** (`tower_transport_divisor`, seeded **4**, owner 2026-12-05, client question 27; a positive number HR sets in Settings → Rules). The divisor is read at the time the sheet is computed; a closed period keeps the value it closed with. Example: S = 9,000, 4 Borg El Arab days, divisor 4 → 4 × 300 ÷ 4 = **300**; divisor 5 → **240**.
- OT minutes, travel days and Borg El Arab days are HR's period totals, with no date: when the salary changes inside the month, their minute and day rates come from the month's salary (each day's salary over the month, §10).
- Bonus = entered by HR

**Deductions**
- Absence = absence days × day rate
- Forgot to punch («نسي البصمة», F5, owner 2026-12-13): on the daily «لم يبصم» list (office staff with no punch, or with an in without an out or the reverse, on a working day of an open period; a day stored by hand or by leave is never listed), HR chooses per row or in bulk:
  - «غياب»: the day becomes the absent day-type (غ), deducted as above.
  - «مأمورية» (mission): a day worked at the employee's shift times, so no lateness and no deduction; an optional note.
  - «نسي البصمة»: a day worked; the punch the day has stays (a late arrival stays late) and the missing time is the shift's. It deducts **days × day rate**, where days = `missed_punch_deduction_days`, one fraction of a day for everyone, no punch or half a punch alike (owner, 2026-12-14), seeded **0** (no deduction until HR sets it in Settings → Rules, 0 to 1). The deduction is counted in the absence, like an absence fraction, and the day carries the `missed_punch` flag. Example (S = 9,000, day rate 300, setting 0.5): 0.5 × 300 = **150**, with no punch or half a punch.
  - The fraction is the setting's value when HR chooses (stored on the choice); a later change of the setting does not change a choice already made. HR may change a choice until the period locks. A later edit of the day by hand voids the choice: it then deducts nothing and the day leaves the list.
- Social insurance (employee share) = the fixed amount in the employee's pay, else the amount of their type, else entered by HR; blank = 0 (section 5)
- Income tax = entered by HR; blank = 0
- Advance installment = section 6 (the ledger; no longer typed on the entry)
- Negligence deduction = entered by HR. Office has no general deduction (the penalty of §2): the negligence deduction is HR's only penalty for office staff, as in the net below. ⚠️ (client question 26)

**Net**
```
Net = salary + travel + tower + overtime + bonus
      − insurance − tax − advance − negligence − lateness − absence
```
Example (S = 9,000): 60 late minutes after grace → 60 × 0.625 = **37.50** deducted; 2 absence days → **600** deducted; 120 OT minutes → 120 × 0.625 × 1.5 = **112.50** added.

## 2. Engineers (مهندسين): 26th → 25th
Each day records: site, arrival and departure, OT minutes, late minutes, minutes worked outside Alexandria, advance taken. Weekly off **Friday**.

- Arrival/departure default to the field shift on Present (§13). They suggest late = max(0, arrival − shift start) and
  OT = max(0, departure − shift end) as hints, both read on the shift's own timeline so a shift that crosses midnight counts right (§2c); the shift is the per-employee shift, else the field shift setting
  (`worker_shift_start`/`worker_shift_end`, §2b). The owner's field shift is **09:00–16:00** (R19, 2026-11-04), which HR
  sets in Settings at rollout; until then the setting holds **08:00–17:00** (migration `2026_11_02_000001_set_field_shift_end`).
  Overtime starts at the **shift end**, not after 8 h worked (owner, 2026-11-09, client question 20): shift 09:00–16:00,
  departure 17:30 → 90 OT minutes suggested.
  Since 2026-11-12 every write stores these minutes (owner, §13): the late minutes whenever the arrival changes, the
  overtime when HR writes the departure. A departure the site manager writes stores overtime 0 until HR clicks «اعتماد» on the
  day sheet. HR may type other minutes. Payroll reads only the stored minutes. Payroll takes the day's scheduled in and out
  from the same shift (the employee's, else the field shift), for engineers and day laborers, only for the early-departure flag (§2c).

- Day extra = OT min × minute rate × **1.5** − chargeable late min × minute rate × **1.5** (the engineer multiplier, §0a) + outside-Alex min × minute rate
- Day cost = day rate + day extra (used for site costing, section 8)
- Absence = days marked غ × day rate, as for office staff (owner, 2026-11-09, R21). The October Excel deducts no absence for engineers or permanent workers (the summary's غياب column is 0 for 20 of 22 people, and the other 2 link to a «خصم يوم اجازة» cell holding 0), so any October غ day is a line in the Excel-difference report.
- Early departure and half days are not deducted automatically (owner, 2026-11-09, R25), as in the Excel. Payroll shows the early-departure minutes (departure before the shift end) to HR as a flag; HR deducts by hand through the deduction field, with a reason. An approved early-leave permission (إذن انصراف, §12) takes the minutes from its start to the shift end out of that flag, so they are not deducted (owner, 2026-12-05).
- Deduction (الخصم) = penalty entered by HR with a reason
- Transport = the engineer's per-worker fare override in force for the day's site, in full, for every day worked at a work site; none on a leave day or without an override (owner, 2026-11-09). There is no half fare for engineers.
- Net = salary + Σ day extra + Σ transport + bonus − absence − deduction − insurance − tax − advance installments (§6)
- Bonus (مكافأة) = entered by HR on the period's payroll entry, blank = 0 (owner, 2026-12-05, client question 24). It is a period amount with no date, not a day cost, so it is not in site costing (§8). It replaces the net override HR used before.

Outside-Alex minutes are paid at ×1, with no multiplier, as in the Excel.

Every write, the site manager's screen (§2b) included, stores an engineer's late minutes as the raw minutes after the shift start, recomputed whenever the arrival changes (owner, 2026-11-12, §13); an open day (arrival, no departure) blocks the next day and the period lock.

## 2a. Derived off days
- Weekly off per type: **Friday + Saturday** for office staff, **Friday** for the field types.
- Each weekly off weekday is derived as the leave day-type with the same code: Friday → «اجازة الجمعة», Saturday → «اجازة السبت».
- Official holidays come from the holiday list. A holiday is a named period of one or more consecutive days (from, to; decided 2026-11-10), and every day in it is an official holiday. Two holidays never overlap; they may touch. A period may cross a payroll period boundary or a year end, and each day counts in its own period. When a weekly off day is also a holiday, the holiday wins.
- A derived day is a leave day: no scheduled times, and a permanent worker's transport is none.
- Derived on read while the period is open; stored at lock. HR can record the day instead (a site, if the person worked).
- The lock still includes archived employees (termination date before today) employed in the period, though they are hidden from the attendance screens by default (owner, 2026-11-11): their missing days need confirming, an open day of theirs blocks the lock, and their derived days are stored.
- Reopening keeps the stored days. A holiday can only be added, moved, shortened or deleted while every period of every group on each day of its old and new period is open (decided 2026-11-04, per day of a period 2026-11-10):
  - deleting, moving or shortening a holiday removes the days stored as that official holiday by a lock (source `derived`) on the dates it no longer covers. Those dates then derive again (a weekly off) or are missing, which the lock's confirm-missing step lists;
  - a new holiday day with no stored day derives and is stored at the next lock, as before;
  - stored weekly-off days are never refreshed, because the weekly-off setting has no effective date; days HR or the leave workflow wrote (source `entered`, `imported`, `leave`) are never touched;
  - a re-lock lists the holiday days removed and every day, inside the locked period, of the holidays added or changed since the last lock, and separately the leave days (annual, casual, sick, unpaid) that now fall on a holiday. It does not change those leave days; HR reviews them.
- The payroll sheet flags the same stored leave days (annual, casual, sick, unpaid on an official holiday) on the employee's line, `leave_on_holiday`, locked or not; it changes and deducts nothing. ⚠️ An absence (غ) on a holiday is not flagged; the owner is asked whether it should be.
- A derived day is never an absence.

## 2b. Field shift and the site manager's day — decided 2026-11-04

Applies to engineers, permanent workers and day laborers recorded on the site manager's screen (`/site-day`). Minutes only; money is §0a and §2–§4.

**Shift**
- The field shift is **09:00–16:00** (owner, 2026-11-04). It lives in Settings → Rules (`worker_shift_start`, `worker_shift_end`), which HR sets at rollout; no migration changes it. An employee's own shift on their pay row wins.
- «حضور الكل» fills the shift start as the arrival and leaves the departure empty. «انصراف الكل» fills the shift end for everyone present with an arrival and no departure. Typed times are kept.

**What a day stores**

| | Rule |
|---|---|
| Arrival | Required on a present day. A departure without an arrival, or before it, is refused, unless the day's shift crosses midnight (§2c). |
| Late minutes (engineers, day laborers) | **Raw**: max(0, arrival − shift start), on the shift's timeline (§2c), with no grace. §0a subtracts the 15-minute grace once at payroll. Stored by every write, not only this screen, and recomputed whenever the arrival changes, even over a number HR typed (owner, 2026-11-12, §13). Permanent workers' lateness comes from `scheduled_in` and the arrival at payroll (§3). |
| Early departure | Not a stored field: payroll reads it from the departure and the shift end (`scheduled_out` for permanent workers), on the shift's timeline (§2c). |
| Overtime | Departure after the shift end is shown as a difference only. Whether the site manager's overtime waits for HR is a **setting per field type** (owner, 2026-12-04): `overtime_needs_approval_engineer`, `_permanent_worker`, `_day_laborer`, '1' or '0', seeded 1, 0, 1 (today's behaviour). Where it is 1, engineers' and day laborers' `ot_minutes` are stored as **0** and a permanent worker's day pays no overtime until HR approves the request; the minutes are reset only when the departure changes. Where it is 0, the minutes count at once from the times. A change applies to days the site manager records afterwards: a pending request stays pending. Office overtime stays HR's monthly total (1ج) and has no setting. HR's day sheet shows the suggested minutes with «اعتماد», which stores them; a departure HR writes stores the overtime at once (owner, 2026-11-12, §13). |
| Missing departure | A field day with an arrival and no departure is **open** (office days never are). The site manager cannot save a later day for that person until it is completed. After the yesterday window (`manager_yesterday_until`, 12:00) the site manager may still enter the **departure only**, until the period is locked: the arrival and the status stay, the late minutes stay as stored, and HR hears of each such save at once (owner, 2026-11-05). A day HR recorded, or one outside the site manager's reach that day, is HR's to complete. HR gets the count of open days in the 21:00 alert. Locking a period is refused while any field day in it is open (since 2026-11-04), so a period locked since then has none; an arrival-only day left in a period locked before that rule never blocks a later save. Payroll reads every field work day with an arrival and no departure as open, whatever the lock: it pays it as a worked day with no overtime (it has no departure yet) and flags it `open_day`: a day laborer's wage, site allowance, fare and lateness; an engineer's or permanent worker's transport, outside-Alexandria pay and lateness. |

**Who changes a day**
- A day HR recorded, imported or materialized, or one an approved leave request wrote (sick included, even over a sick day the site manager wrote first), is read-only for the site manager.
- The site manager clears only their own days, at the site they are working on or on one of their leave types (absent, sick, rest, other).
- HR's «اعتماد» of the overtime is an HR write: the day becomes HR's (source `entered`), so the site manager can no longer change it (owner, 2026-11-12).

Worked example (shift 09:00–16:00, grace 15): arrival 09:25 → 25 late minutes stored, 10 chargeable at payroll; departure 15:00 → 60 minutes early; departure 17:00 → 60 minutes after hours, overtime 0 stored until HR clicks «اعتماد», which stores 60 (had HR written the 17:00 departure, 60 would be stored at once).

## 2c. Shifts that cross midnight (2026-12-06, client question 28)
Applies to engineers, permanent workers and day laborers (owner, 2026-12-06). It replaces, for these days, the 2026-11-09 answer to question 14 (no wrap around midnight; HR fixes the rare day). Office staff are not changed: their shifts are day shifts.

**Which date a night shift belongs to:** the date of its scheduled start, the date the row is filed under (owner, 2026-12-06). A shift 20:00 Thursday → 04:00 Friday is Thursday's row. A shift scheduled 00:00 → 08:00 Friday is Friday's row, and an arrival at 23:50 Thursday is read as 10 minutes early on that Friday row. A shift on the 25th belongs to the 25th's period even when it ends on the 26th; weekly off and holidays are by the row's date. Nothing moves a row between dates.

**The rule.** From the day's schedule `S` (scheduled in) and `E` (scheduled out), in minutes after the row date's midnight, and `W` = **`night_shift_window_minutes`** (§0, 240):
```
L      = (E − S) mod 1440                 (L = 0, a shift of 24 hours or more: no night logic, as before)
slack  = min((1440 − L) div 2, W)         how far before S an arrival can still belong to this shift
window = [S − slack, S + L)               half-open: an arrival at S + L is the next shift's, as typed
A      = the first of in, in − 1440, in + 1440 that lies in the window; else in         (arrival)
O      = the smallest out + 1440·k that is ≥ A                                           (departure)
late = max(0, A − S)     OT = max(0, O − (S + L))     early = max(0, (S + L) − O)
night shift = S − slack < 0 or S + L > 1440        (the window leaves the day [00:00, 24:00))
```
A shift whose whole window lies inside the day (07:00–15:00, 06:00–14:00, 16:00–00:00) is not a night shift: `A = in` always and every figure is exactly what it was before (checked on a 30-minute grid in `DayRulesTest`). The window `W` caps the slack so an early day shift is not taken for a night shift and its out-before-in typo is still refused.

| Scheduled | In / out | Late | OT | Early flag | Before |
|---|---|---|---|---|---|
| 00:00–08:00 | 23:50 / 08:00 | 0 (10 min early, A = −10) | 0 | 0 | 1,430 / 1,440 |
| 20:00–04:00 | 00:30 / 05:00 | 270 (A = next day 00:30) | 60 | 0 | 0 / 0, flag 1,380 |
| 23:50–08:00 | 00:10 / 08:00 | 20 | 0 | 0 | late 0, flag 1,440 |
| 23:50–08:00 | 23:50 / 08:00 | 0 | 0 | 0 | as now |

- **Who reads it:** the late minutes an engineer's or day laborer's write stores, and the overtime when HR writes the departure; the permanent worker's lateness and OT at payroll; the early-departure flag of every field type (an approved early-leave permission is read on the same timeline, so a permission from 23:00 covers the minutes to a 04:00 end); the hints on the day sheet; the site workbook import's overtime (W11); and the site manager's screen, which shows no hours late or early for a night shift. The browser's copy is display only; payroll never reads it.
- **Out before in:** refused as `out_before_in` for engineers and day laborers unless the shift is a night shift or ends at or after midnight (16:00–00:00, which is not a night shift for the arrival window); the bulk Present default fills a night shift's own times (20:00 and 04:00). Permanent workers are never refused.
- **Not changed:** the late permission (`afterPermission`) stays on one clock, so a late permission across midnight is out of scope (owner, 2026-12-06). Office lateness is unchanged.
- **Stored days:** no data migration. Days stored before keep their stored late minutes (engineers, day laborers) until the arrival is edited, as §13 says for days stored before 2026-11-12; permanent workers' days recompute on read. A closed period is served from its snapshot, so nothing moves.
- **Accepted limits:** a day-shift worker who stays past midnight (08:00–17:00, out 02:00) is still refused `out_before_in` (engineers, day laborers). A shift over 16 hours can exceed the 960-minute cap on stored late or overtime minutes and is refused `out_of_bounds`.
- **October:** no figure moves. The two days with a schedule that crosses midnight (Worker-7 and Worker-17, 2026-09-27, 06:00–03:00, in 06:00, out 03:00) compute 0 late, 0 OT, 0 early, as before.

## 3. Permanent workers (عمال مثبتين): 26th → 25th
Each day records: scheduled in/out (default: the field shift, §2b), actual in/out, site, outside-Alex money, transport (full / half / none), advance. Weekly off **Friday**.

- Scheduled in/out are stored on each day; they default to the field shift setting (`worker_shift_start`/`worker_shift_end`: **09:00–16:00** once HR sets it, §2b; seeded **08:00–17:00**) or the pay-row override. Late minutes = max(0, actual in − scheduled in); OT minutes = max(0, actual out − scheduled out), as below, both on the shift's timeline (§2c). Both are shown as hints. Payroll reads a day without stored scheduled times at the same default.
- Late minutes and overtime on a shift that crosses midnight follow §2c (owner, 2026-12-05/06, client question 28, replacing the no-wrap rule of question 14): an arrival just before the start's midnight is early, not 1,430 late; scheduled 20:00–04:00 with arrival 00:30 and departure 05:00 gives 270 late and 60 OT minutes, with no early-departure flag.

- Hours worked = actual out − actual in. If out is earlier than in, the shift crossed midnight: add 24 h.
- Late hours = actual in − scheduled in (if positive)
- Lateness money = chargeable late minutes × minute rate × **2** (the permanent-worker multiplier, §0a; the Excel charged late hours × hour rate × 2, with no grace)
- OT minutes = max(0, actual out − scheduled out), overtime starting at the shift end (owner, 2026-11-09, client question 20). A day the site manager recorded while `overtime_needs_approval_permanent_worker` was 1 pays the minutes HR approved on its request instead (0 while pending or refused), as long as the day keeps the request's times; once HR changes the times, the formula applies again (owner, 2026-12-04). The departure is the first instance on or after the arrival (§2c). The Excel used max(0, hours worked − 8 h); the two agree only when the worker arrived at the scheduled time of an 8-hour shift, so every other October day is an Excel-difference line. A day whose stored scheduled times equal its actual times gives 0 OT minutes. ⚠️ (client question 25)
- OT money = OT minutes × minute rate × **1.5** + outside-Alex money
- Transport = fare (section 4 fare rule; HR sets every fare) for full, fare ÷ 2 for half. HR picks per day for now (1c), the manager later. The attendance grid shows full by default, including on a missing or future work day, but payroll pays transport only on a recorded work day (an open one included): a missing day or a future day pays none. A leave day stores none.
- Day cost = day rate + OT money (site costing)
- Absence and early departure: as for engineers (§2; R21, R25, owner 2026-11-09).
- Net = salary + Σ OT money + Σ transport + bonus − Σ lateness − absence − deduction − insurance − tax − advance installments (§6)
- Bonus: as §2.

The Excel worker template **adds** lateness to the net (Excel error #4) and leaves transport out. The system subtracts lateness and pays transport.

On the site manager's screen (§2b): a permanent worker's open day (arrival, no departure) blocks the next day and the period lock, as for the other field types; their late minutes still come from `scheduled_in` and the arrival.

## 4. Day laborers (عمال باليومية): 1–15 and 16–end
Each day records a site, arrival and departure (§2 defaults and hints), OT and late minutes. The worker has a **daily wage** (effective-dated) and a **residence**.

| Item | Formula |
|---|---|
| Daily wage | the worker's daily wage. 0 on non-work days (Friday, absent غ, rest) |
| Allowance (بدل) | the site's allowance rule: a share of the wage (e.g. Alex Apparel = wage × 0.25, Nestlé Sharm = wage × 2) or a fixed amount. Most sites 0 |
| Transport | fare: the worker's override for that site if set, else the residence × site fare, else 0 (no fare, or no residence). Engineers get transport only from an override, never the residence × site fare (owner default, 2026-11-05). HR sets every fare (the residence × site default, plus per-worker overrides); the team lead reads their own team's fares. Payroll flags `no_fare` when a worked day finds no fare (a permanent worker's day only when its transport is not none, §3); an engineer without an override gets 0 and no flag. ⚠️ the October Excel pays 0 transport to every day laborer: the October fixture runs with no day-laborer fares, and the difference goes in the Excel-difference report. |
| OT money | OT min × (wage ÷ 8 ÷ 60) × **1.5** |
| Lateness | chargeable late min × wage ÷ 480 × **2** (the day-laborer multiplier, §0a) |
| Day total | wage + allowance + transport + OT − lateness |

```
Net = Σ wage + Σ allowance + Σ transport + Σ OT + bonuses + leave cash-out (§7, only for someone who became a day laborer)
      − Σ lateness − advance installments (§6) − deductions
```
Day laborers have no social insurance and no leave balance.
A partial day (half a day, or leaving early) earns the full daily wage, and only lateness is deducted, as in the October Excel (owner, 2026-11-09, R25). Payroll flags the early-departure minutes to HR, who may deduct by hand with a reason. OT minutes are the stored minutes: filled from the departure when HR writes it, and approved by HR when the site manager wrote it (§2, §13, owner 2026-11-12).
A worker's wage itself never changes by site; only the site allowance does (owner, 2026-11-12, client question 1; ADR 0002 stands).

Example: daily wage 330 at a site with no allowance, fare 35, 60 OT minutes → 330 + 0 + 35 + (60 × 330/480 × 1.5 = 61.875) = **426.875** for that day (shown 426.88).

## 5. Social insurance and income tax
- **Employee insurance share = the fixed monthly insurance deduction** in the employee's pay (`insurance_deduction`, خصم التأمينات الشهري): HR types the amount once and payroll deducts it every month as it is, not as a percentage (owner, 2026-12-23; it replaces the monthly typing of 2026-11-09).
  - It starts with the December 2026 payroll (26 November to 25 December). An earlier period keeps the share HR typed.
  - It is dated with the pay row. A period takes the amount on the row in force on the employee's last day of the type in the period, as the insured basic does (§10).
  - **The amount per employee type** (owner, 2026-12-23): HR sets one amount for office staff, one for engineers and one for permanent workers (Settings → Insurance). An employee takes, in this order: the amount in their own pay (0 deducts nothing); else their type's amount, **only if they have an insurance number**; else the share HR typed for the period.
  - A type's amount is dated from the first day of a payroll period (December 2026 or later) and runs until its next dated amount. The system refuses one that would change a closed payroll. Example: engineers 300 from December and 350 from January; an insured engineer pays 300 then 350, one with 450 in their pay pays 450 in both, and one without an insurance number pays nothing.
  - The insurance number has no date: adding or clearing it changes every open period.
  - The fixed amount, own or by type, replaces the share typed for that period.
  - HR changes it for one period by an override with a reason, like any computed value.
  - ⚠️ **[default]** A joiner or leaver in the period pays the whole amount, not a share of it by days (client question R33, open with HR).
- The company insurance share and income tax are typed by HR per employee per period. Blank = 0. Nothing carries over from the previous period (owner, 2026-11-09, client question 11).
- The employee share and tax are deducted from net. The company share is a company cost (section 9).
- Day laborers have no insurance fields.

## 6. Advances (السلف)
Spec: `docs/superpowers/specs/2026-11-28-advances-ledger-design.md`. The day's advance amount is the disbursement record and stays as it is (§13, W9). HR also types a **manual advance** (date, amount, installments, note) on the employee's «السلف» tab, for cash handed out off a timesheet and for an opening balance (R29, typed as a manual advance dated at go-live). What a period deducts comes only from the ledger, for every type; office staff no longer type advances on the payroll entry.
- For every advance, including one logged on a timesheet day, HR chooses one payment or installments (1 to 120). A day advance with no plan is one payment in the period holding its day, so October 2026 is unchanged.
- **Periods.** The first installment falls in the advance's own period (the period of the employee's type on its date). Each next period is the period of the employee's type on the day after the previous one ends: office calendar months until November 2026, then the bridge 1–25 December and 26th → 25th like engineers and permanent workers, day laborers 1–15 and 16–end. After a type change the remaining installments continue in the new type's periods; a gap in the type history or a leaver keeps the last type held.
- **Due date (تاريخ الاستحقاق, owner 2026-12-14, B1).** HR may give an advance a due date, not before the advance's date. The system then stores `n` equal installments (`advance_installments`): amount ÷ n truncated to 2 decimals, the last taking the remainder so the rows sum to the amount. The first is dated the due date, each next at the start of the following period of the employee's type on the previous row's date. Giving a new due date or changing the count rewrites the rows. A period deducts `min(Σ rows dated inside it, balance)`; from the period holding the last row on it deducts the whole balance; before the period holding the first row nothing is deducted. Repayments lower the balance, so they shrink the tail; HR's override works as below. A write that changes a closed or approved period is refused (423). An advance with no rows (every older one, and any saved without a due date) follows the rule below unchanged. **Editable schedule (B2).** HR may replace an advance's stored rows with their own dates and amounts (`PUT /advances/employees/{id}/advances/{advance}/installments`, `payroll.manage`). Rules: the body carries the advance's current `version` (409 when stale; the save bumps it, like the plan write); at least one row; every amount above 0; no date before the advance's date; no two rows on one date (two on different dates of one period are fine, the period deducts their sum); the amounts add up to the advance amount exactly (bcmath). A row removed, changed or added (compared by date, amount and salary flag) inside a closed or approved period of the employee is refused (423); rows left as they are may sit in closed periods. For an advance with no rows yet, every new row dated in a closed or approved period is refused (423) too. The plan save (B1) is guarded the same way: regenerated rows that remove, change or add a row (by date, amount and flag) in a closed or approved period are refused (423), cash rows included. Every replaced row is audited.
- **Deduct from salary (الخصم من المرتب, owner 2026-12-14, B3), per installment.** Each stored row has `deduct_from_salary` (`advance_installments`, default true): a row without it is repaid in cash and payroll never deducts it; one advance may mix salary and cash rows, or be all cash. HR sets it per row in the schedule editor (B2's `PUT` rows carry `{due_date, amount, deduct_from_salary}`, default true) and, as a shortcut for all rows, with the «الخصم من المرتب» checkbox on the add and plan writes (`deduct_from_salary`, optional): it sets the flag of every row dated in an open period, rows in closed or approved periods keep theirs (so history is never refused), and absent leaves the flags unchanged. A plan save regenerates the rows only when the installment count or the first date changes; otherwise the stored dates and amounts stay and only the flags change. An advance with no rows is always deducted from salary; turning the shortcut off on one needs a due date (it creates the rows), else 422 on `due_date`. Rules of the walk for an advance with rows: the cash installments are the cash rows; cash repayments settle them first, in date order, and any excess shrinks the salary rows from the last backwards; a period deducts `min(Σ salary rows dated inside it after that shrink, what the salary side still owes)`, where the salary side owes `amount − max(cash repaid, Σ cash rows) − deducted`; from the period holding the last salary row on it deducts all that remains of the salary side, never the unpaid part of a cash row; with no salary rows nothing is deducted. The walk runs to the period of the last row so each row has its period. The balance stays `amount − repayments − deducted`. Closed and approved periods never change: a write that alters a deduction there, or flips or edits a row dated there (compared by date, amount and flag), is refused (423). The ledger carries per row `deduct_from_salary` and per advance `next_due` (the first cash row, in date order, not fully covered by cash repaid; null when none); `/advances/open` carries `cash_repayment: {next_due}` for an employee with an uncovered cash row (null otherwise). An advance repaid in cash still blocks termination while it has a balance. The reminder to HR when a cash installment falls due is a later step (C4).
- **Installment k of n** (an advance with no rows). Balance in period k: `B_k = advance − Σ amounts deducted in earlier periods − Σ repayments dated on or before the period's last day`. Scheduled installment = `B_k ÷ (n − k + 1)`, truncated to 6 decimals, when more than one installment remains; otherwise the whole `B_k`; never below 0. 100 in 3: 33.333333, 33.333333, 33.333334 (sum exact). The chain does not stop at n: while a balance remains, each later period takes all of it.
- **Limit (حد السلف, owner 2026-12-23).** Two settings, each a whole percentage of pay (blank = no limit, 0 = none allowed): `advance_limit_percent_same_period` for an advance repaid whole in the pay period holding its date, `advance_limit_percent_installments` for any other (installments, or one payment due in a later period). `limit = base × percent ÷ 100`, rounded half-up to 2 decimals. Refused (422 `advance_over_limit`, no override) when `owed > limit`, where `owed` = the new advance + what every other advance leaves unpaid before the period holding its date deducts, so an outstanding balance counts against either kind.
  - Base: monthly staff, salary + raise in force on the advance's date; a day laborer, the daily wages of the days worked from the period's first day through the advance's date (wages only: no allowance, fare or overtime), so a day entered later does not count yet.
  - Checked on a manual advance, a day advance that is new or raised (day sheet, Excel and site workbook imports, an approved request) and a site manager's request (422 `advance_request_over_limit`, without the amounts, as a manager does not see pay). A plan change is checked only when it moves the advance to the kind with the lower limit, so HR can always spread an advance out. Advances older than the setting, or left above it by a later pay or attendance change, stay as they are.
  - Only the period holding the advance's date is compared: an advance entered late, dated in an earlier period, is not compared with advances dated after that period.
- **Repayment (سداد).** HR records cash received against one advance, dated not before the advance and not in the future, not above the balance on its date (422 `repayment_exceeds_balance`). All the repayments of an advance together, whatever their dates, plus what the salary deducts for it never exceed its amount (same refusal), so a repayment dated before another one cannot pay the same money twice. A later change that would raise what the salary deducts above that (the plan, the installments, an Advances override or its revert, a day advance's amount) is refused too (422 `advance_overpaid`): HR deletes the extra repayment first. It lowers the installment of its own period and re-spreads the rest over the remaining count. HR deletes a mistaken repayment with a reason (audited); an advance with repayments cannot be deleted until they are.
- **Override.** HR's override of the Advances component of a period is the amount actually deducted that period. It is shared over the employee's advances oldest first (by date): each takes up to its scheduled installment, then any excess up to each balance. The difference to the schedule stays owed and re-spreads by the rule above (on the last installment it falls due in full in the next period). An override above what the employee owes by the period's end (the advances dated by then, less earlier deductions and repayments) is refused (422 `advances_override_exceeds_balance`); so is any later ledger write (advance, plan, repayment, delete, or a day advance lowered or cleared) that would leave an existing override above what is then owed.
- Deduction this period = Σ installments due in this period of every advance (before the period's own override).
- **Balance as of D** = per advance: amount − Σ amounts deducted in periods ended on or before D − Σ repayments dated on or before D (a period not yet ended is still owed); the employee's balance is their sum.
- **Freeze.** A plan change, repayment or Advances override that would alter an installment in a period whose payroll is closed or approved is refused (423 `payroll_period_closed`); a day edit that changes a later frozen period through its plan is refused the same way. A period whose attendance is locked but payroll is open stays editable. Day edits are not checked beyond the day's own period lock and these frozen periods.
- **The plan follows the day.** A day advance's plan follows the day's amount. Clearing the day or emptying its advance drops the plan; clearing, emptying or lowering it below what was repaid is refused while repayments stand on it (409 `advance_has_repayments`). A plan with stored installments (a due date, B1) does not follow: see §13 (owner, 2026-12-16, #187).
- **Termination.** A termination date is refused (409 `employee_has_open_items`) while an advance would still have a balance after the employee's last pay period (the period holding the date, whose installment comes from the final pay): the item lists the advance and the amount. HR records the cash or changes the plan first.
- ⚠️ R29: the go-live date and whether old balances are imported are the client's call; a manual advance serves either answer.

## 7. Leave balance (الإجازات)
Spec: `docs/superpowers/specs/2026-11-03-leave-design.md`. Attendance is the ledger: a day counts as leave when its stored attendance day carries the leave day-type, whether HR typed it or an approved leave request wrote it.

- Annual entitlement for year Y, for monthly staff (day laborers have none):
  - service on Jan 1 of Y ≥ 1 year → **21**
  - hired before Jan 1 of Y with less than 1 year → **10**
  - hired during Y → floor(**10** × M ÷ 12), M = full calendar months from hire to Dec 31 (the hire month counts when the hire day is the 1st). Hired July 1 → 5; hired in December after the 1st → 0. ⚠️ (L3, client question 10)
  - no hire date → no entitlement; the screen asks HR to record the hire date
  - HR may override the year's entitlement (with a reason)
- Casual cap = min(**6**, entitlement)
- Used = annual days + casual days stored in Y + opening used (typed by HR for days taken before the system; blank = 0)
- Casual used = casual days stored in Y + opening casual used
- Balance = entitlement + carried in − used (may go negative); casual balance = casual cap − casual used. Carried in («رصيد مُرحَّل») is 0 unless HR carried days out of Y − 1 (see «Year end» below)
- Sick days are counted apart and do not reduce the balance (L4). Unpaid days are counted apart too.
- The year starts Jan 1. Nothing carries over unless HR decides it at the year end (below).
- Read date for year Y: D = the earliest of today, Dec 31 of Y and the termination date, moved up to the hire date when that is later (an employee HR created ahead of their start date). The type on D decides balance or none (day laborer → none); a mid-year monthly ↔ daily change is not pro-rated.
- The balances list for Y holds everyone employed at some point in Y (hired by Dec 31 or with no hire date, not terminated before Jan 1) whose type on D is monthly. A site manager reads no balance (owner, 2026-11-19): the list, an employee's balance, the preview's balance, split and remaining, and the approval preview are `leave.view.all` only; the site day shows no day-type on a day an approved leave request wrote, and a request's `decision_reason` reaches them only once it is refused or cancelled. Archived employees (termination date before today) are left out for every year (owner, 2026-11-11); their balance stays on their own page.
- Someone who passes 1 year of service mid-year: HR gets an alert on the anniversary and decides whether to change the year's entitlement.
  The alert fires on date D for an employee of a monthly type employed on D whose hire date plus one year is D (a Feb 29 hire: Feb 28), unless the hire date is Jan 1 (they already have 1 year on Jan 1). Each holder of `leave.decide.all` gets it once, dated D (`leave:alert-anniversary`, daily 08:00 Cairo). A run on day R covers every D from R − 6 to R, so the next run makes up a missed or failed one.

**The company's leave decision «قرار إداري بشأن تنظيم رصيد الإجازات» (dated 2026-12-09; owner 2026-12-15/16), The entitlement starts with the leave year `leave_decision_first_year` (**2027**; a migration-only setting). The notice and medical-document rules bind leave whose first day is on or after the Cairo date of `leave_rules_from` (the moment the migration ran; owner 2026-12-16: from the day it goes live, in 2026 too). Earlier leave, recorded late, and everything not listed here keep the rules above.**
- Entitlement: service on Jan 1 ≥ 1 year → `leave_days_one_year_plus_2027` (**21**); less → `leave_days_under_one_year_2027` (**15**); hired during the year → floor(**15** × M ÷ 12) as above. Casual cap = min(`leave_days_casual_2027` (**7**), entitlement). HR edits the three settings; the old three stay for 2026.
- Short notice: an annual request whose start is less than `leave_annual_notice_days` (**3**) calendar days after today (Cairo), a past start included, files as casual when both the casual balance and the balance cover every counted day, else it is refused (422 `leave_annual_short_notice`). The request keeps `requested_kind = annual`; the preview says it before submit. Leave requests only: HR's own leave day on the attendance screen is not checked.
- Sick: a sick request is approved only with its medical document (PDF or picture, 10 MB; 422 `leave_sick_needs_document`). The requester (a site manager on their own request) or HR uploads or replaces it while the request is pending or escalated; a site manager reads only the document they uploaded. A sick day on or after that date written on the attendance screen (HR's day, the bulk grid, the site day, the imports) is refused (422 `sick_needs_request`): a sick day goes through a sick request, whose approval writes it. A day already stored as sick may be resubmitted.
- Carry-over waits for the CEO as a cash-out does (below): a carry of 1 day or more is pending until approved, and only an approved carry enters Y + 1.

**Year end «رصيد آخر السنة» (owner, 2026-12-13)**
- For each year Y ≥ `leave_carry_first_year` (**2027**; nothing from 2026 carries, and the screen refuses any earlier year), HR chooses per monthly employee, one by one or for ticked rows: carry over (ترحيل), don't carry (عدم ترحيل), or cash out (صرف نقدي). Day laborers have no balance and are not listed.
- The screen lists entitlement, carried in, used, remaining and the full years of service on Dec 31 of Y (from the hire date; unknown without one).
- An undecided employee carries nothing. Don't carry moves 0 days.
- Days moved (owner, 2026-12-14): a carry or a cash-out moves the number of days HR types for that employee, from 1 up to max(0, remaining of Y) at the moment HR chooses; with none typed (a new choice, or any bulk choice) it moves the whole remaining balance. The days not moved lapse. More than the balance is refused (422 `leave_year_days_over_balance`); days are refused with don't carry.
- Carry: the days moved, with **no cap** besides the balance. They enter Y + 1 as their own line «رصيد مُرحَّل» (carried in), add to its remaining balance (not to the casual cap) and can be carried again, since they are part of the remaining balance. The remaining balance HR chose against is stored with the choice; if the balance of Y changes after, the row is flagged and HR chooses again; the stored days are what carries. ⚑ [default]
- Cash-out: allowed only with ≥ `leave_cashout_min_years` (**3**) full years of service on Dec 31 of Y ⚑ [default ≥ 3], a remaining balance above 0, and a day value set for the employee's type. Amount = days moved × `leave_cashout_day_value_<type>` (office, engineer, permanent worker; HR edits it; seeded 0, which refuses a cash-out), exact at scale 6. All remaining days count, annual and casual alike ⚑ [default].
- HR's cash-out request, and from the leave decision of 2026-12-09 HR's carry of 1 day or more, waits for the CEO (`leave_year_end.approve`), who approves or refuses it with a reason; the requester can never decide their own (a developer holding both is refused). Holders of the approve permission are notified of each request, and the requester of each decision; the notification carries ids and the year, never an amount.
- Once approved, the amount is the payroll component `leave_cashout` (an addition, counted in the net and printed on the payslip), on the sheet the employee is on in the period starting Jan 26 of Y + 1, whatever their type then (owner, 2026-12-18); the amount keeps the day value of the type held in Y. A day laborer on Jan 26 is paid on the first day-laborer period starting after Jan 25 (Feb 1–15). Someone who leaves before that period is paid on the period of their last day. The landing is read from the employee as they are when the sheet is computed, so a type change or a termination recorded after the approval moves it; both are refused inside a closed period, so a paid cash-out never moves. Approval is refused when the landing period is already closed or approved, except a leaver's: it is approved, no sheet pays it, and HR (the requester) is notified to pay it in the settlement. An approved cash-out is final: the choice cannot change.
- A refused carry or cash-out leaves HR free to choose again; an approved carry is final too. Every choice, decision, close and reopen is audited.
- HR closes a year (refused while a carry or a cash-out waits for the CEO); a closed year refuses every choice (423) until HR reopens it with a reason.

**Leave request days**
- A request's days = its dates, minus days not employed as a monthly type, the type's weekly off and official holidays (§2a). Those are not counted and not written.
- On approval the days are counted again (a holiday added since the request drops out). The earliest dates keep the kind; annual or casual days beyond the balance (for casual, beyond the smaller of the two balances) are written as unpaid leave (بدون أجر). ⚠️ (L2, client question 9)
- The split (and the balance the request preview and the decide dialog show) reads the balance without the request's own dates: a leave day already stored on one of them is replaced on approval, so it is not counted twice. A day HR stored there with the same leave type (the same code) keeps HR's source.
- A date that already holds another leave type than the one approval would write there (after the split, so HR's annual day on a date that becomes unpaid counts) is listed in the preview with its type. Approval refuses those dates unless HR ticks «استبدال هذه الأيام» for exactly the dates listed; replacing keeps the day's note and advance (decided 2026-11-04). A day stored by a lock (source `derived`) is replaced without asking.
- Cancelling an approved request clears the days it wrote that still hold its leave type (or unpaid) with source `leave`, so the balance goes back up by those days. A day changed since (moved to a site, or HR's own day of that type) stays and keeps counting. A day to clear that holds a note or an advance refuses the cancel and is listed; HR changes the day's type first, so no advance is lost (kept by the owner on 2026-11-04). A date in a locked period refuses the whole cancel.
- An employee with a pending or escalated request cannot be deleted; HR cancels or decides the requests first (decided 2026-11-04). Decided requests do not block the delete.

**Leave pay (Release 2 payroll)**
- Annual and casual leave are paid in full for monthly staff, like the weekly off.
- Sick leave is paid at **100%** of the day rate (`sick_leave_pay_percent`); below 100, each sick day deducts (100 − %) × day rate. ⚠️ (L1, client question 8; the Excel pays it in full)
- Unpaid leave deducts one day rate per day, like absence (غ), but is reported as unpaid leave.
- Rest (راحة) and other (أخرى) leave days are paid for monthly staff, since no rule names them, and flagged `leave_to_check:<code>` for HR.

## 8. Site labor cost (ملخص المواقع)
For each site and period:
```
Site cost = Σ day cost of every day recorded at that site
```
Day cost comes from the engineer (section 2), permanent worker (section 3) or day laborer day total (section 4). Leave day-types (Friday, official holiday, sick, غ) get their own rows, so the cost of paid leave is visible.
- Read only from the frozen snapshot of a closed or approved payroll period (owner, 2026-12-14); an open period is listed and left out. A month adds the engineers' and permanent workers' period holding the 25th and the day laborers' two halves (owner, 2026-12-15).
- An HR override's difference (final net − computed net, any component) goes wholly to the site of the employee's last work day in the period; with no work day, to a «غير موزع على موقع» row (owner, 2026-12-15).
- A day with no site and no leave type that still costs (a monthly `missing` day costs the day rate) goes to «أيام غير مسجلة».
- Design: `docs/superpowers/specs/2026-12-15-site-labor-cost-design.md`.

## 9. Period totals and payroll approval
- Gross per employee = all additions. Deductions = all deductions. Net = gross − deductions.
- Period totals = Σ over employees, per column
- Company cost = Σ gross + Σ company insurance share
- **Close and approval.** Spec: `docs/superpowers/specs/2026-11-28-payroll-period-close-design.md`. One state per group and period: open → closed (HR, needs the attendance lock; 422 `period_not_locked`) → approved (CEO, mandatory for every period). HR withdraws a closed period; the CEO refuses it with a required reason; both return it to open. **An approved period is final** (owner, 2026-12-23): nobody reopens it, so later settings or pay changes never move it; a mistake found after approval is corrected in a later period (a bonus or a deduction). A close is refused, naming the employee codes (owner, 2026-12-24), while any line's net is below 0 for any reason, or would be without a net typed over it (422 `payroll_negative_net`): HR lowers the advance or the deduction itself. It is also refused while a monthly employee has a `missing` day (422 `payroll_days_missing`): HR reopens the attendance and records a presence, an absence or a leave. A day laborer's missing day pays nothing and does not stop the close. No group closes before the period's last day, Cairo time (422 `payroll_period_not_ended`). A period is frozen while closed or approved: entries, overrides and advance changes that alter its deduction are refused (423 `payroll_period_closed`), and attendance cannot be reopened. A stale version or lost race is 409 `conflict`; a transition from the wrong state is 409 `payroll_wrong_state`.
- **Snapshot.** Close stores the sheet it computed (every line with its days, computed, override and final values, flags, the entry as read, the totals), the business settings and the group's rates it was computed from. A frozen period is served from it, so later changes to settings or to undated data don't change it. Withdraw and refuse mark it stale and keep it (as did the reopen that existed before 2026-12-23); the next close stores number + 1. No formula changes.
- **Payout.** Payout does not change a formula. Per line while the period is approved: due = max(net, 0) with the net of the current snapshot rounded half-up to 2 decimals, payments in at most 2 decimals, paid = Σ active payments, remaining = max(due − paid, 0), overpaid = max(paid − due, 0); status is unpaid, partial, paid or overpaid; a line is a difference when it is not paid and an active payment was made under an earlier snapshot whose due differs from the current due. Payments survive withdraw, refuse and reopen; the system never recovers an overpayment.

## 10. New hires, leavers, changes and end of service
- A part month (joined or left inside the period) pays **employed days × salary ÷ 30**, whatever the period's length, and never more than the period's salary (owner, 2026-12-23; answers client question 23). One day on 9,000 pays 300 in a 28-, 30- or 31-day period. HR can edit.
  - The line shows the period's full salary and, as the not-employed deduction, what the days pay less than it: salary − Σ (each employed day's salary ÷ 30), never below 0. When a pay change late in the period makes the days worth more than that salary (and they are at most 30), the line's salary is what the days pay. Before 2026-12-23 each not-employed day deducted one day rate, which paid 900 / 300 / 0 for that one day. The Excel typed a leaver's absence days by hand (column Y), so the two can differ.
  - The insured basic is the one on the pay row in force on the last day of the period that the employee holds the type. Incentives = the period's salary (before the not-employed deduction) − the insured basic.
- A salary change splits the period at its effective date; each part uses its own day rate.
- A type change starts on the first day of a period of the new type. ⚠️ (R32) When that day does not start a period of the old type (engineers or permanent workers ↔ office or day laborers; office → day laborer on the 16th), the old type's last period ends the day before, and its remaining days are not employed (first bullet). This is the default until the owner answers.
- **Day laborer → permanent worker on any day** (owner, 2026-12-13, F2). This one change may start on any date; every other type change keeps the rule above. When the date is not the 26th, HR picks the first monthly period's pay, stored on the type change (`first_month_pay`, audited with it):
  - `full`: the full monthly salary.
  - `prorated`: salary ÷ 30 (month days) × the days from the change date to the period end, both counted; no make-up to 30 days in a 31- or 28-day period. Example: salary 6000, change on Dec 20, period Nov 26 → Dec 25: 6000 ÷ 30 × 6 = **1200**; `full` pays **6000**.
  - The days of that monthly period before the change are not absence: no غ and no not-employed deduction. They are paid as a day laborer (daily wage + site allowance, §4) in his half-month, which ends the day before the change; its later days are not employed there and earn nothing.
  - Each day is paid once: a day before the change is a day-laborer day (its day total is its site cost, §8), a day from the change is a permanent-worker day (day cost = day rate + OT money, §3), and the other line shows it as not employed with day cost 0. **[default]** With `full`, the salary for the days before the change is not a day cost of any site.
  - **[default]** A not-employed day after the change (a leaver in the same period) deducts one day rate. Incentives = that period's salary (full or prorated) − the insured basic.
  - Length of service and the leave year count from the hire date, not from the change. **[default]**
- End-of-service bonus suggestion = **0.5** month × **full years of service** × last total wage, no intermediate rounding. A part year earns nothing (HR answer 4 and owner, 2026-12-13; it replaces the part-years-by-days rule of 2026-12-09), as on the client's form. The last total wage is the last month's salary before deductions: insured basic + incentives for an insured employee, the whole salary for an uninsured one, never the net (owner 2026-12-13). Permanent (monthly) staff only; a day laborer gets no bonus (HR answer 6). HR edits the figure.
- Clearance is allowed only when the employee has no open custody items.

## 11. Reminders
- Reminder date = event date − **lead days** for that date type. Defaults: contract end 30, probation end 14, ID/licence/permit expiry 30.
- Probation end = hire date + **90** days (setting `probation_days`), for every employee type.
- Lead days are settings: `reminder_days_contract_end`, `reminder_days_probation_end`, `reminder_days_document_expiry`.
- A run on date T reminds every event with reminder date ≤ T ≤ event date, once per (HR user, type, event date, employee or document). A missed day is made up by the next run. An event already past is never reminded. Only employees not archived on T count.
- Overdue (listed, never reminded): a contract end or document expiry before today whose employee is still employed. A past probation end is not listed.
- Documents: of each employee's kind only the latest upload counts (a renewed copy retires the old one; a latest upload with no expiry means none). Every «other» document counts on its own (owner, 2026-11-29).

## 12. Permissions (requests)
- **Late permission (إذن تأخير)** (owner, 2026-12-04, answers 1أ, س1–س4 أ), every employee type:
  - A request of type `late` in `attendance_requests`: the date, the window (from → to) and its minutes. One a day per employee; a refused one may be asked again.
  - The site manager asks for one for a field employee they reach on the date, from the site day; HR approves or refuses it with the other attendance requests. HR records one for anyone, office staff included, approved at once.
  - None is asked, approved or withdrawn (once approved) in a locked attendance period; HR may still refuse.
  - Effect, every engine (§0a): the raw late minutes become max(0, raw late − max(0, permission end − scheduled start)), then the 15-minute grace. A permission ending at or before the shift start covers nothing. The stored day never changes; payroll reads the approved permission.
  - Example: shift 09:00, permission 09:00–11:00, in 11:20 → 20 − 15 = **5** chargeable minutes. Office, salary 9,000: 5 × 9,000 ÷ 14,400 × 1 = 3.125.
  - Overtime is untouched (س4 أ): each type keeps its own rule (engineers and day laborers by an approved request, permanent workers from the times, office typed by HR).
  - Limits: `late_permission_max_minutes` (the window's minutes) and `late_permission_max_per_month` (pending and approved, in the attendance period of the date) are **settings**, blank = no limit, refusing the request when exceeded. ⚠️ values from the client.
- Early leave: a one-day permission, or a permanent shift change that updates the employee's shift on approval.
  - The one-day permission (إذن انصراف; owner 2026-12-05) works as the late permission: the site manager asks for a field employee they reach, HR approves; HR records one for anyone, approved at once. One a day per employee, beside a late permission. It never changes the stored day. Payroll's early-departure flag counts only the minutes before its start: flag = max(0, early − max(0, shift end − permission start)). Its own two limits: `early_leave_permission_max_minutes` and `early_leave_permission_max_per_month` (blank = no limit).
  - The permanent shift change (طلب انصراف باكراً) is not built yet.

## 13. Attendance day sheet
What the day sheet (كشف اليوم) shows for one group and date, then how it saves. The shown values are display only: none of them feeds payroll.

- Last site (آخر موقع) = the site of the employee's latest stored day from date − 7 to date − 1 whose site is an active work site. Derived days and leave day-types are skipped. Office staff have no last site. The 7-day window is a fixed constant, not a setting.
- Period totals per employee, over the period's dates up to today (later dates are not counted):
  - worked = stored days with no leave day-type (a site, or office present)
  - leave = stored or derived days with a leave day-type other than absent (غ)
  - absent = stored days marked absent (غ)
  - missing = days with no stored and no derived record (a derived day, such as a weekly off or an official holiday, is never missing)
- Missing per date = number of employees whose day on that date is missing. Future dates count 0.
- Office on time / late: a present office day is on time when the section 1 lateness hint is 0 and late when it is above 0. A present day with no in time counts as on time.
- Present on a field row at a work site, through the bulk write (the sheet, the attendance import, the manager's day), stores
  arrival = field shift start and departure = field shift end when the day is new or changes kind to a work day, for each time
  the row does not send (a sent empty time stays empty). Re-marking a present day, or moving it to another work site, fills
  nothing. A default that would end before it starts is not filled for engineers and day laborers on a day shift; on a night shift or one ending at midnight (§2c)
  the shift's own times are filled (20:00 and 04:00; 16:00 and 00:00), and a permanent worker's day may cross midnight. Office rows and leave days get none. Single-day entry stores what it sends.
- Late and overtime minutes (engineers and day laborers at a work site; owner, 2026-11-12): late = max(0, arrival − shift
  start) on the shift's timeline (§2c), with no grace, empty without an arrival; overtime = max(0, departure − shift end), empty without both times (a departure before the arrival on a day shift is refused as `out_before_in` unless the shift is a night shift or ends at or after midnight), and 0
  when the site manager writes it (HR approves it, §2b). The shift is the employee's own, else the field shift, as for the hints.
  - Single-day entry stores the number it is sent; an empty value is always filled from the times, changed or not (the editor's
    empty box says «تُحسب من الوقت عند الحفظ»), so saving an old day with an empty box fills it.
  - A bulk write (the sheet, the import, the site manager's day) stores a value the row sends, even empty (the sheet's Undo). A
    value it does not send is filled when the day is new or becomes a work day; after that the late minutes follow a change of
    the arrival, and the overtime a change of the departure or an arrival going between empty and set. Otherwise P28 keeps the
    stored minutes. Present on a new day therefore stores 0 and 0.
  - A filled value is checked like a typed one: above the 960-minute bound the write is refused (`out_of_bounds` on that field).
  - Days stored before 2026-11-12 keep their minutes until a time is edited or the day is saved in the editor.
- A date is off (tinted on the strip and the grid) when it is the group's weekly off or an official holiday (§2a), whatever
  the days stored on it.

The sheet saves through bulk marking, under the same day rules as single-day entry:
- All or nothing: if any row is stale (changed since loading) or breaks a rule, nothing is saved and every stale row is reported.
- At most 500 rows per save. This is a technical limit in code, not a setting.
- Keep rule (P28) for values a row does not send: a day of the same kind (work, leave, office present) keeps the values its new site allows; a change of kind keeps only the note and the advance. It applies to bulk writes only; single-day entry stores an unsent value as empty.
- A row that changes nothing writes nothing: no new version and no audit entry. This also applies to single-day entry.
- **A day advance with stored installments (owner, 2026-12-16, #187).** While a day's advance has stored installment rows (§6, B1), every write that changes the day's advance amount (single-day entry, the sheet, the attendance import, the site workbook) is refused (422 `advance_schedule_mismatch`) unless the new amount equals the rows' sum; in a bulk write the whole save is refused, in the site workbook that row is an error. Emptying the advance or clearing the day still drops the plan (§6). A site manager never changes a stored amount (an approved request only fills an empty one), so HR handles it. HR changes the amount and the rows together in the schedule editor: `PUT …/advances/{advance}/installments` takes an optional `day_amount` (a day advance only, else 422 on `day_amount`); the rows must then add up to it, the day's attendance period must be open (423 `period_locked`), and the day's own rules still apply (not below what was repaid, 409 `advance_has_repayments`). The day's new version and amount are audited like any day write.

## 14. Excel import
How an uploaded attendance template (the grid: one row per employee, one column per period day, each cell a site or a leave day-type) becomes stored days. HR first sees a preview that saves nothing, then confirms by uploading the same file again. The import computes no amount.

- One write path (G1): each changed cell is saved as the day sheet saves a row that sets that site, leave day-type or office present, with source `imported`. The section 13 keep rule applies: a site → site change keeps the day's other values; a change of kind keeps only the note and the advance.
- A blank cell is no change (G2). It never clears a stored day; clearing stays in the app. Blank cells are not counted.
- An unchanged cell writes nothing (G3). A cell is unchanged when it still holds what the template filled in for a stored day or a derived weekly off or holiday (its site's Arabic name, even if that site was deleted since or a new site took the name; the present word in either language for office present), when it names the stored day's site, or when it names the leave day-type of a derived weekly off or holiday.
- Stale protection, per cell (G4): the hidden sheet `versions` holds each stored day's version (blank = no stored day), matched to the grid by employee code. A changed cell whose version is not the stored day's current version is a conflict and is not saved, so a day edited after the download is never overwritten. Uploading the same file twice saves nothing the second time: its cells are now unchanged.
- Cells the employee cannot take (G5) are blank and grey in the template: days not employed as the group's type, and future days. A value there is refused.
- Office cells (G6) take the present word («حاضر» or Present) or a leave day-type; office has no sites. Present saves what the day sheet's office Present saves (no times, so on time). Other groups take a work site or a leave day-type. A cell matches a site's Arabic name or its English name, with Arabic-Indic and Eastern digits read as 0–9, extra spaces collapsed and case ignored. An inactive site is refused. A deleted site, or a name that two sites share, is unknown.
- The header row (G7) holds the code label, the name label and then the period's dates, in order, and must match the requested group's period exactly; the `versions` sheet must have the same header. Anything else refuses the whole file. A header date that Excel turned into a date or a date number reads the same as the text.
- Every change and every error names its cell (G8): the Excel row number and column letter. A row error (unknown or repeated employee code) has the row number and no column.
- Limits (G9): 5 MB, `.xlsx` only, at most 2000 employee rows (a technical limit in code, not a setting). The file is read once per request and never stored.
- Order of the cell checks: an unknown or out-of-scope employee code, or a code already used on an earlier row, refuses the row; then a future date, then a day not employed as the group's type; then an unchanged cell is set aside; then, on every changed cell, a locked period, an unknown site or day type, a stale version, and the day rules of single-day entry. A refused cell is skipped and listed; the other cells are still saved.
- The import takes reach per cell: an own-scope user imports only the cells whose employee they reach on that cell's date.
- Archived employees (termination date before today) are not rows of the template (owner, 2026-11-11); someone whose termination date is today or later is still a row, grey after it. A row typed in with an archived employee's code is still matched, and its cells up to the termination date are accepted (later ones are `employee_not_active`).

### Site workbook (ملف الموقع) — decided 2026-11-12
How HR's per-site file becomes stored days: one site, one sheet per date, and per row a person, a status, times, an advance and a note. The owner's rules of 2026-11-12; design and API in `docs/superpowers/specs/2026-11-12-site-workbook-design.md`. The per-type template above does not change. The import computes no amount; its one sum is the total of the file's advances on the rows it saves or leaves unchanged (kept conflicts and refused rows excluded), added by the backend (W9).

- W1. The file: HR downloads it for one active work site and a range of at most 31 days (the attendance month holding today, the 26th to the 25th, by default in the UI; future dates are allowed). The range check, shared with the upload (W2): `from` and `to` are real dates within the years 2000 to 2100, `from` is not after `to`, and the range has at most 31 dates; the download answers anything else with `validation_failed`. It has one sheet per date, every row empty, in Arabic whatever the request language, with twelve columns: الاسم, الحالة, حضور, ص/م, انصراف, ص/م, سلفة, ملاحظات, الرقم القومي, الموبايل, محل الإقامة, الأجر المقترح. A hidden sheet `lists` holds the statuses, the name list, the residences, the site and range the file was made for, and ص and م. Only a user holding both attendance permissions at all scope (HR) downloads or uploads it; a site manager is refused.
- W2. Reading: the site and the range come from `lists`, never from the upload form. `lists` is the sheet of that name whether hidden or not (one the site manager unhid is still read as `lists`, not as a day sheet), and only its rows 1–3 are read. A missing or unreadable `lists`, an unknown or deleted site, or one that is not a work site, or a range failing the W1 check refuses the whole file (`template_mismatch`). A visible sheet's date is the date of the range whose day and month (`dd-mm`) end the sheet name. A sheet that matches no date, two sheets for one date, or a header row that is not the twelve headers refuses the whole file (so does a file downloaded before 2026-11-14, with ten; HR downloads a fresh one). A deleted day sheet is simply not imported. Cells are read as G6 reads them (extra spaces collapsed, Arabic-Indic and Eastern digits read as 0–9), and a control character reads as a space (a cell of control characters only is blank).
- W3. Rows: a row with every cell blank, or with only its ص/م cells filled, is ignored. A row with a name and no status is `status_required`; a row with other cells and no name is `name_required`.
- W4. The person is chosen by name. The name list is rebuilt for the file's site and range exactly as the download made it, and a name cell that is a whole entry (`name (type) · Employee ID`) is that employee. A text ending in ` · ` and digits that is no entry is `unknown_employee`: a wrong ID, an office employee of another site, an archived employee (also someone archived after the download, on every row, days before the termination date included; HR enters those days in the app or the per-type template), or someone renamed since the download. Any other text is a new day laborer (W5). The same employee, or the same new national ID, twice on one sheet: the second row is `duplicate_row`. On a row whose name is an entry, the national ID, mobile, residence and proposed wage columns are ignored, with no error: the person exists, and those columns describe a new day laborer only.
- W5. A new day laborer needs a 14-digit national ID (`national_id_required`). The ID of someone in the name list is that employee, flagged in the preview, never a duplicate. The ID of anyone else (an office employee not of this site, an archived or deleted employee) is `national_id_taken`. Otherwise the import creates one proposed laborer per national ID; a later row (date order, then row) with that ID under another name is `national_id_name_mismatch`. A new laborer's name longer than 255 characters is `name_too_long`.
  - Hire date: of their rows that pass the row checks (W17), those dated after today (`future_date`), or on a date where any locked (not reopened) day-laborer period ends on or after it (`period_locked`), are refused first, so the hire is never dated in the future or into a locked period. The hire date is the earliest remaining date, and the optional values come from the remaining rows; with no remaining row nobody is created. A laborer whose remaining rows are all refused later by the write path or the day rules (for example `out_before_in`) is still created, with 0 days (owner, Gate B, 2026-11-13); when the write refuses the earliest remaining row, the hire date comes before the first saved day. No home site; they are on this site's crew for the hire date, as any proposed laborer.
  - Optional: a mobile (the Egyptian mobile rule, else `bad_mobile`), a residence (a residence's name, else `unknown_residence`) and a proposed wage (a positive amount, else `bad_amount`). A blank wage creates no proposal: HR sets the wage on the employee's page. Rows of one new laborer that disagree on these are not refused: for each, the first non-blank value in date order, then row, wins (the name must still match, `national_id_name_mismatch`).
  - Gender: male, shown in the preview; HR changes it on the employee's page. The file has no gender column: the owner kept this default at Gate A (2026-11-12); a gender column remains the alternative if asked.
  - A typed name (a text that is no entry and does not end in ` · ` and digits) needs a user who may create employees (`employee.create` at all scope), checked before the national ID is looked up: without it the row is `new_laborer_not_allowed` and nothing about the national ID is answered. Such a user picks a listed employee from the name list instead.
  - Pay before the wage is approved is as for any proposed laborer: a worked day with no pay row pays wage 0 and is flagged `no_wage` (§0), the fare and a fixed site allowance still pay (§4), and approving the wage writes it from the hire date.
- W6. Status: «حاضر» (the present word, G6) records the day at this site; for an office employee it is office present, with no site. Any other status is the leave day-type of that name (Arabic or English, matched as G6 matches); an inactive one is refused by the write (`site_inactive`); a work site's name, a deleted leave day-type, a name two leave day-types share or anything else is `unknown_status`. HR's file may write every active leave day-type, annual, casual and unpaid included, as the per-type template can.
- W7. Writing: each row is saved as the day sheet saves a row (G1), with source `imported`, as HR (no site manager reach or window applies). A blank cell in a filled row is no change for that field (the §13 keep rule): on a field row present at the site, when the day is new or a stored day changes to a work day, blank times take the field shift (§13); otherwise a stored day keeps what is stored. A blank never clears. A note is at most 500 characters, the day's limit; a longer one is `note_too_long`.
- W8. Times (owner, 2026-11-14): each time has a ص/م dropdown column after it. An arrival or departure is `H`, `HH`, `H:MM` or `HH:MM` (digits read as W2 reads them, so `٩` and `٥:٣٠` are 9 and 5:30), or a time Excel made of one typed in, which reads as its 24-hour value. An hour of 1–12 is 12-hour: it takes the ص/م beside it, and a blank ص/م is ص for the arrival and م for the departure, so `9` and `5` are 09:00–17:00; 12 ص is 00:MM and 12 م is 12:MM. An hour of 0 or 13–23 is 24-hour as typed and its ص/م is ignored (`17:00` stays 17:00); a leading zero does not make it 24-hour (`05:00` as a departure reads 17:00). Anything else (`25`, `24:00`, `8:60`, `9.30`, or a ص/م typed inside the time cell such as `5 م`), and a ص/م cell beside an hour of 1–12 that holds neither ص nor م, is `bad_time`. A ص/م with no time is ignored, and a row whose only filled cells are ص/م is blank (W3). Known limits: a departure before noon (a night shift) needs ص chosen, else it reads as the afternoon (`6` is 18:00); the mirror case, an arrival at or after noon needs م chosen, else `12:30` reads 00:30 and `1` reads 01:00, which for an engineer or day laborer stores 0 late minutes with no error; a cell the user reformatted as an Excel time reads as its 24-hour value and then follows the same rule, so 05:00 as a departure with ص/م blank is 17:00; a bare date typed in a time cell whose text format was removed (for example by pasting from another workbook) reads as 00:00. One without the other is `times_need_both`, for every type, so an imported day is never open. Times with a leave status are refused by the day rules (`field_not_allowed`).
- W9. Advance: a positive amount stored as the day's advance (else `bad_amount`), the day's disbursement record; what a period deducts comes from the ledger (§6). The preview and the confirm return `advances_total`: the sum of the file's advances on the rows saved or left unchanged (a kept conflict and a refused row add nothing), so uploading a confirmed file again saves nothing and still shows the same total.
- W10. Office rows take a status and times only: an advance or a note is refused by the day rules (`field_not_allowed`). An office advance is a manual advance in the ledger (§6).
- W11. Late and overtime minutes come from the times (§13) for engineers and day laborers at a work site. For such a row with both times, the import also sends the overtime those times give, so HR's confirm approves it (§2b) even when the times repeat a site manager's day whose overtime is stored 0. A row with blank times approves nothing. A night shift's row (§2c) sends its overtime too, though its departure is earlier than its arrival on the clock. Permanent workers and office staff store no late or overtime minutes (§1, §3).
- W12. The write path's refusals keep their codes: a locked period of the person's type (`period_locked`; the range is not tied to a pay period, so one date can be locked for engineers and open for day laborers; a new laborer's row is also refused before the hire when any locked day-laborer period ends on or after its date, W5), a date after today at upload (`future_date`), a day not employed (`employee_not_active`), a site made inactive since the download (`site_inactive`), `out_before_in`, `out_of_bounds`, and a concurrent change (`concurrency_conflict`). A refused row is skipped and listed; the other rows are still saved.
- W13. A day already recorded at another work site is a conflict, whatever the file's status: HR chooses per row to keep it (nothing is written) or replace it with the file's row (the same day, under the W7 keep rule). At confirm a conflict with no choice is not saved: it is first tried as a dry run, and answers the write's refusal if the write would refuse it (the preview listed that row under the errors and asked no choice), else `choice_required`. A kept conflict adds nothing to the advances total. A stored day at this site, on a leave day-type or office present is an ordinary change. One attendance day per person per date stays the rule.
- W14. The day's site: a person from another site is recorded at this site for that date only. Their home site (worker) or manager assignment (engineer) never changes and no crew change is written (ADR 0004, amended 2026-11-12). Wage, site allowance, fare and day cost follow the day's site, as payroll already reads them (§4, §8).
- W15. Preview and confirm: the preview runs the confirm's writes and rolls them all back, so the change, late and overtime minutes it shows are what the write path stores; a conflict is shown as replaced. Each new laborer's `days` is the number of their rows saved. It returns a token over the stored days it read (the live version and site of each row's resolved employee and date) and over each national ID it looked up with its resolution (new, the listed employee, or taken). The confirm checks the token first; a mismatch saves nothing (`preview_stale`) and HR previews again. The token does not cover the file's content, the choices, period locks or reopens, settings and shifts, a site's or leave day-type's active flag, or type history: a change there between preview and confirm shows at confirm as a row refusal or as other minutes, not as `preview_stale`. The screen can confirm only the file it previewed. A row that changes nothing writes nothing; a day entered by HR or a site manager that the file repeats is a change (it becomes `imported`, with a new version and an audit row), and only an imported day the file repeats is unchanged. So uploading the same file again after a confirm saves nothing and creates nobody: its days are unchanged and its new national IDs now resolve to the employees created.
- W16. Limits: 5 MB, `.xlsx` only, at most 2000 data rows per sheet (a technical limit in code, not a setting). At most 32 sheets are read: every visible sheet and `lists` whatever its visibility (a visible `lists` counts once; other hidden sheets are skipped and not counted), that is 31 day sheets and `lists`. The 33rd refuses the whole file (`template_mismatch`) as it is reached, before its rows are read, so this refusal can come before a later sheet's `too_many_rows`. The file is read once per request and never stored.
- W17. Order of the checks. The whole file: the upload rules, a readable file, read sheet by sheet (at most 32 sheets and 2000 data rows per sheet, W16), the site and range in `lists`, then the sheet dates and header rows; any failure refuses the file. At confirm, the token. Then each row, in date order then row: a blank row is skipped; `name_required`, `status_required`; the person (`unknown_employee`; for a typed name `new_laborer_not_allowed`, before `national_id_required` and before any national-ID lookup, then `national_id_required`, `national_id_taken`, `national_id_name_mismatch`); `duplicate_row`; the cells (`unknown_status`, `bad_time`, `times_need_both`, the advance's `bad_amount`, `note_too_long`, then a new laborer's `name_too_long`, `bad_mobile`, `unknown_residence` and the wage's `bad_amount`); a new laborer's rows after today or in a locked day-laborer period (`future_date`, `period_locked`, W5), then the hire; a conflict (`keep` writes nothing; with no choice, the write path as a dry run, then `choice_required`); then the write path (`future_date`, `employee_not_active`, `period_locked`, `concurrency_conflict`, then the day rules).

## Not calculated by the system
- Bonuses, negligence deductions, penalties, lateness exemptions, insurance shares and income tax: entered by HR.
- Bank transfers: HR records each payment (amount, date, method); the system sends nothing to a bank.

The end-of-service form is postponed (owner, 2026-11-13): its code is deleted and it is rebuilt with its module. The bonus suggestion stays as written in §10, with its open question (client question 15).
