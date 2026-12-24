# CEO dashboard «لوحة المدير العام» (Release 4)

Owner answers 2026-12-15 (STATUS.md). Builds on site labor cost (`2026-12-15-site-labor-cost-design.md`).

## Who
- New permission `dashboard.view.all`: the CEO and the developer only, not HR (owner, 2026-12-15).
- It is the first item of the menu, so its holders land on it when they open the system (owner: the CEO lands on it; the developer, who also holds it, lands there too).

- **The CEO's menu** (owner, 2026-12-24): follow-up (dashboard, site summary, reports), approvals and signing (payroll, leave, year-end balance, issued forms), employees (employees, attendance), notifications; «توقيعي» is in the account menu. Advances, custody, recruitment, performance, training, settings and the audit log are left out of the menu only: the permissions stay, so a link still opens them. Other roles keep the full menu.

## Scope
- A calendar month (`month=YYYY-MM`), opening on the current month, with arrows to earlier months. Each figure is compared with the month before.
- The month's periods, as in «ملخص المواقع»: the engineers' and permanent workers' period holding the 25th, the day laborers' two halves, plus the office period holding the 25th (office has payroll but no site cost).
- **Open periods are included as an estimate** (owner, 2026-12-15): a closed or approved period reads its frozen snapshot, an open one is computed now (`PayrollSheet::compute`) and is marked «تقديري». «ملخص المواقع» itself keeps reading closed periods only.
- Optional site filter (`site_id`): a site counts **who worked there** (owner, 2026-12-15): the work days recorded at that site in the month, as in «ملخص المواقع».

## Sections
1. **Headcount**: people in the month's payroll, per group and total (day laborers: either half). Hired (hire date in the month) and left (termination date in the month). With a site: the people with a work day at the site, per group; hired and left are not shown.
2. **Payroll**: net (final values, overrides included) per group and total, against the month before. With a site: the site's labor cost per group (its work days, plus the override difference of those whose last work day was there), against the month before.
   **Labour and money «العمالة والفلوس»** (owner, 2026-12-24; without a site filter): day laborers, permanent workers, the workers together, engineers, office and everyone, each with the month before and the difference: people, net (as section 2), **paid** (the payments not cancelled of the month's periods, whatever day they were made, as in «التقارير») and **advances** (given on a date inside the month's periods, by the day sheet or by HR; a deleted one is not counted; someone on two sheets counts once, in the group of that day). A period not yet approved cannot be paid: with nothing paid it reads «لم يُصرف بعد», and no difference is shown until both months are approved. A group with nobody and no money in both months has no row. The per-group figures of sections 1 and 2 are shown here instead of in their cards.
3. **Top sites**: the 5 costliest sites of the month and the total site cost, with a link to «ملخص المواقع». With a site: hidden.
4. **Today** (only on the current month): from the periods holding today, each group's people present (work or open day), absent (`absent` leave code), on another leave day-type (Friday, holiday, sick, rest…), and not recorded yet. With a site: the people present at the site today.
   **Awaiting the CEO**: escalated leave requests and year-end cash-outs pending approval, each a count with a link to its page, and each closed payroll period waiting for approval, with a link to it (owner, 2026-12-15). Not filtered by site.

## API
`GET /api/v1/dashboard?month=YYYY-MM&site_id=` (`permission:dashboard.view`): `month`, `periods` (group, start, end, state, estimate), `headcount`, `payroll`, `labor` (null with a site), `top_sites`, `site_total`, `today` (null off the current month), `approvals`. 422 on a bad month or an unknown site.
