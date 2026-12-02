# «تم التوقيع»: the site manager's attendance sign-off (2026-12-02)

Owner's decisions of 2026-11-29 and 2026-12-02. This replaces Part 4 of `2026-10-22-manager-attendance-design.md`: there is no return to the site manager.

## Rules
- **Who is signed.** A site manager signs each engineer, permanent worker and day laborer they reach on the period's last day, for that person's whole period.
  - Office staff have no sign-off.
  - A site manager who is also an employee is in no one's list, because HR records their days.
- **Who signs after a move (1أ).** The site manager who reaches the person on the period's last day signs the whole period, including days worked at another site.
- **When.** Signing opens on the period's last day and has no deadline.
- **Complete days only (2ب).** Signing is refused while the person has a missing day or an open day (an arrival with no departure) in the period. The refusal code is `signoff_incomplete`.
- **How.** The site manager signs one by one or with «توقيع الكل». «توقيع الكل» sends only the people whose days are complete and who are not signed yet.
- **After signing.** Only HR edits the person's days in that period. The site manager's day screen shows the row read-only (`why_not: signed`) and refuses a save (`signed_period`). The period is never sent back to the site manager, and there is no unsign.
- **HR is told (3أ).** Each signing sends one instant notice to every holder of `attendance.edit.all`, carrying the group, the period, the count and the site manager's name.
- **HR sees it (4أ).**
  - In the attendance grid, a field group's rows show «وُقِّع» or «لم يُوقَّع» beside the name, so the mark stays in view while the days scroll.
  - Before payroll close, the sheet lists the people nobody signed, each with the site manager who signs for them (or «لا يتبع مدير موقع»). This is a warning only and never blocks the close. It shows only while the period is open.
- **Pay days (owner, 2026-12-02).** Each employee type is its own payroll group, with its own lock, close, CEO approval and payout. Permanent workers are therefore closed and paid on their own day, apart from engineers, and their warning is their own.

## API
- `GET /api/v1/attendance/sign-off?group=&period_start=`: the site manager's period. It holds the people with their `missing`, `open` and `signoff`, plus `can_sign`. `period_start` defaults to the current period.
- `POST /api/v1/attendance/sign-off {group, period_start, employee_ids}`: signs the listed people, all or nothing. Someone already signed is skipped. Someone outside the manager's reach on the last day returns 404.
- Both endpoints need `attendance.record`, which only the site manager holds at own scope. No new permission is added.
- `GET /attendance/grid` rows carry `signoff`. `GET /payroll/{group}/{start}` carries `unsigned`.

## Data
- Table `attendance_signoffs`: one row per employee, type and period start.
  - Columns: `signed_by`, `signed_at`.
  - It is audited as `ATTENDANCE_SIGNED`.
  - Rows are never deleted.

## Not covered
- A leave request a site manager files for dates in a signed period is not refused. HR decides it, and its days are HR's.
- Someone archived before the period's last day is in no one's reach. Payroll lists them with no site manager.
