# HR reports «التقارير» (Release 4, item 5)

Owner answers of 2026-12-16. This page sits beside «ملخص المواقع» (`2026-12-15-site-labor-cost-design.md`) and «لوحة المدير العام» (`2026-12-15-ceo-dashboard-design.md`), and it reads the same payroll lines as they do.

## Who
- A new permission, `report.view.all`. HR, the CEO and the developer hold it. A site manager does not.
- The page is `/reports` «التقارير», listed in the menu after «ملخص المواقع».

## Range and filters
- **Range:** a month to a month (`from`, `to`, both `YYYY-MM`), at most 12 months and none after the current month. Each report shows every month, then the range's total where one makes sense.
- **Which data counts for a month:** the same periods as the CEO dashboard (`CeoDashboard::monthPeriods`):
  - the office period holding the 25th;
  - the engineers' and permanent workers' period holding the 25th;
  - the day laborers' two halves.
  
  So a monthly group's month runs from the 26th to the 25th.
- **Open periods:** a closed or approved period reads its frozen snapshot. An open period is computed now and marked «تقديري», as on the dashboard.
- **Type filter (`type`):** one employee type, or all of them.
- **Site filter (`site_id`, a work site):** only the people with a work day at that site in the month count, as on the dashboard. The office group has no site, so it drops out. Turnover is not shown with a site.

## Reports
1. **Headcount «عدد الموظفين»:** for each month and group, the people in the month's payroll lines, plus a total. A person in two groups in the same month counts once in the total.
2. **Attendance «الحضور»:** totals only, no row per employee (owner). For each month and group, from the days of the payroll lines:
   - work days (a work or open day);
   - absent days (leave code `absent`);
   - days of every other leave day-type, one column each (Friday, Saturday, official holiday, rest, sick, annual, casual, unpaid, other);
   - days not recorded yet.
   
   With a site, these are all the days of the people who worked there.
3. **Leave «الإجازات»:**
   - **Days taken:** for each month and group, from the payroll days with leave code annual, casual, sick or unpaid.
   - **Balances:** each monthly employee's balance in the year of `to`: entitlement, carried in, used, remaining, casual remaining. This is the balance the «الأرصدة» tab shows. Day laborers have no balance. With a site, only the people who worked there in the range are listed.
4. **Payroll «المرتبات»:** for each month and group, with closed and open periods (open ones as «تقديري»):
   - earnings: the final values of the components paid;
   - deductions: the final values of the components deducted;
   - the final net;
   - due: the net rounded to 2 decimals, never below 0;
   - paid: the payments not cancelled;
   - remaining: due − paid.
   
   With a site, the figure is the site's labor cost per group instead, as on the dashboard.
5. **Turnover «دوران الموظفين»:** counts only, no rate (owner). For each month: the people hired (hire date in the month) and the people who left (termination date in the month), per group by the type in force on that date. Not shown with a site.

## Export
- **Excel:** each report has its own button: `GET /api/v1/reports/export?report=headcount|attendance|leave|payroll|turnover` with the same filters. The file has one sheet, with a title line naming the range and the filters.
- **PDF (#179, owner 2026-12-16):** one PDF per report, in Arabic, no signatures. `POST /api/v1/reports/pdf` with the same report and filters queues it on the `pdf` queue (202, or 200 when the file exists); `GET /api/v1/reports/pdf` reads its state and `GET /api/v1/reports/pdf/download` serves it. The attendance and payroll reports are landscape. Excel and PDF print the same tables (`HrReportTable`); amounts stay decimal strings (`ReportAmount`) until the file edge.
- **Range total (owner 2026-12-16):** the API answers `totals`, and the screen, Excel and PDF print it as the last rows, «إجمالي الفترة», bold and shaded:
  - attendance, leave days taken, payroll and turnover: the sum of the months, per group;
  - payroll: no people count (the same person is in every month), and the total reads «تقديري» when a month with people in it is an estimate;
  - headcount: «متوسط الشهر», the monthly average per group and overall, over the months of the range that have anyone in them, 2 decimals;
  - the leave balances table has no total.

## API
- `GET /api/v1/reports?from=&to=&type=&site_id=` (`permission:report.view`) returns `{from, to, type, site_id, months: [{month, periods}], headcount, attendance, leave, payroll, turnover}`.
- 422 when the range is reversed, longer than 12 months, or reaches past the current month, or when the site is unknown.
