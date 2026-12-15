# Site labor cost «ملخص المواقع» (Release 4) — design

Owner answers 2026-12-14/15 (STATUS.md). Calculations §8.

## What it shows
- Labor cost per site, read from **frozen payroll snapshots only** (closed or approved periods). An open period is never computed here.
- Three groups: engineers, permanent workers, day laborers. Office staff have no site cost.
- Two scopes:
  - **One group period**, as in the Excel: `group` + `period_start`.
  - **A month, all groups**, `month=YYYY-MM`: the engineers' and permanent workers' period that holds the 25th of the month, plus the day laborers' two halves (1–15, 16–end). Groups whose period is still open are left out and named in a note (owner, 2026-12-15).
- Screen: site totals, total row, each row opens the people in it (days, cost). Excel export adds the sites × people matrix. PDF export: the next PR.
- Access: new permission `site_cost.view.all`, granted to hr, ceo, developer (owner, 2026-12-14).

## Rows
Each snapshot line's `days` carry `site_id`, `state`, `leave_code` and `day_cost`:
- `work` / `open` day with a site → that site's row.
- day with a `leave_code` → one row per leave type (Friday, official holiday, sick, غ …), named from its `sites` row (`kind=leave`), so paid leave cost shows, as in the Excel.
- any other day with a non-zero cost (a monthly `missing` day costs the day rate) → row «أيام غير مسجلة».

Site cost = Σ `day_cost` (calculations §8), bcmath, no intermediate rounding; shown with 2 decimals.

## HR overrides (owner, 2026-12-15)
- The line's override difference = final net − computed net: **any** override, whatever its component.
- It goes wholly to the site of the employee's **last work day** in the period (last `work`/`open` day with a site).
- With no work day in the period it goes to the row «غير موزع على موقع».
- Bonus and other entry amounts are not overrides and are not site cost (calculations §2 "Bonus").

## API
- `GET /api/v1/site-cost?group=&period_start=` or `?month=YYYY-MM` (`permission:site_cost.view`).
  Returns `periods` (each with state and `included`), `rows` (key, kind, site, leave_code, names, days, cost, people: employee id → {days, cost}), `employees` (id, code, names, group), `total`.
- `GET /api/v1/site-cost/export?…` the same scope as an .xlsx: sheet «ملخص المواقع» (rows and total), sheet «المواقع × الأفراد» (the matrix).
- 422 on a bad group, period start or month.
