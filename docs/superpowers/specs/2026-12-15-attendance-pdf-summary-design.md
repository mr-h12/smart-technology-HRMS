# Attendance sheet PDF: a wider summary and a button on the employee (2026-12-15)

Builds on «كشف حضور وانصراف» (E1, #170): one employee, one payroll period, no money, never signed.

## Owner answers (2026-12-15)
- Period: the payroll period stays (26 → 25; 1–15 / 16–end for day laborers).
- A «طباعة كشف الحضور» button on the employee's «الحضور» tab too, for the period it shows.
- The summary adds: the number of late days, leave days by kind, the remaining leave balance, and the days at each site.

## Summary (snapshot `summary`, beside the unchanged `totals`)
- `late_days`: the work days with late minutes above 0 (the same minutes as the table).
- `leave`: days per leave code, up to today, as `worked` and `absent` already are: annual, casual, sick, unpaid, official_holiday, other. The weekly off (Friday, Saturday, rest) is left out; absence keeps its own line. A kind with no day is not printed.
- `sites`: work days per site up to today, most days first; a work day with no site is «حضور».
- `balance`: the leave year of the period's end, as the leave page reads it now: `remaining` and `casual_remaining`. None for a day laborer (no balance), and none when the year has no entitlement.
- ⚑ the counts stop at today, as the screen's summary and the existing totals do; a leave approved for a coming day of the period is not counted yet.

## Button
On the employee's «الحضور» tab, for the period on screen, with the same permissions as the payroll page (hr_forms.generate.all, hr_forms.view.all, payroll.view); it calls the existing `POST /payroll/{group}/{period_start}/employees/{employee}/attendance-pdf`. No new route or permission.
