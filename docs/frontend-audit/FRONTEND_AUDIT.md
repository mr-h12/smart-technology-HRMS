# Frontend audit

Started 2026-12-20 on branch `audit/frontend` (from `main` 84843942). Scope: everything under `frontend/src`. The backend is read, not changed.

Evidence labels: **E1** read in the code (file:line), **E2** run here (command or browser), **E3** seen on the real server. A finding marked E1 only is not yet confirmed in the running app.

Status: Phases 1–2 done (architecture, inventory, baseline gates). First fixes made: F1, F2, F3 (see `FRONTEND_FIXES.md`). Phases 3–8 (per-module review in the browser, fixes, regression, final report) are pending; see "Plan" at the end.

## 1. Architecture (Phase 1)

| Area | What the code does | Where |
|---|---|---|
| Stack | React 19, Vite 8, TypeScript 6, Tailwind 4, shadcn/Radix primitives, lucide icons, sonner toasts | `frontend/package.json` |
| Routing | react-router 7. Every page is `lazy()`; the shell is `RequireAuth` → `AppLayout` → `<Outlet>` in a `Suspense` with `TableSkeleton` | `src/App.tsx:8,50-95`, `AppLayout.tsx:422-424` |
| Access | `can(ability)` from `useAuth()`, built on `canDo`: `resource.action` matches any scope, `resource.action.scope` is exact. No role-name checks anywhere | `src/lib/auth.tsx:26-34` |
| Route guard | `Gate` renders Not Found unless one of the abilities passes; `nav(path)` takes them from the menu table, so a menu item and its route cannot disagree | `App.tsx:41-45`, `AppLayout.tsx:58-103` |
| Data | TanStack Query through `useList` / `useApi` / `useSave`; 4xx is final, other errors retry once; `staleTime` 30 s | `src/lib/query.ts:8` |
| API client | `fetch` wrapper; throws `ApiError` (code, status, details); bearer token in `localStorage` (`hrms.auth.token.v1`) | `src/lib/api.ts:32-82` |
| Session | A 401 on the current token clears it and the query cache and sends the user to `/login`; sign-out syncs across tabs; site-day drafts survive a 401 | `api.ts:76-79`, `auth.tsx:40-79` |
| i18n | react-i18next; `ar.json` (146 kB) and `en.json` (111 kB) with the same keys (a test enforces it); Arabic RTL by default | `src/i18n.ts:3-4`, `locales.test.ts` |
| Forms | `components/form.tsx`: `useForm`, `Field`, `FormDialog`, `ErrorBanner` (server field errors shown inline), money and 12-hour time helpers | `form.tsx:12-60` |
| Shared UI | `PageHeader` (26 pages), `StatusBadge` (25), `DataList` (23), `Alert` (23), `TableSkeleton` (17), `Filters` (16), `EmptyState` (15), `PdfPanel` (13) | `src/components/**` |

## 2. Inventory (Phase 2)

113 files in `src/pages` (about 60 pages and their parts), 40 routes. Modules and their main pages:

| Module | Pages | Route guard |
|---|---|---|
| Attendance | `attendance` (grid, day sheet, import, «لم يبصم»), `attendance-day`, `attendance-import`, `attendance-site-workbook`, `fingerprint-import`, `fingerprint-device`, `missed-punch`, `holidays`, `attendance-requests`, `employee-attendance` | in-page `can('attendance.view')`, else Not Found |
| Site manager | `site-day` (+ add, row, picker), `site-signoff`, `my-wage-proposals`, `team-fares` | in-page for `site-day` and `team-fares`; `nav` for the rest |
| Employees | `employees` (list, profile and its tabs: documents, messages, warnings, onboarding, offboarding, advances, custody, training, leave, attendance), `warning-templates`, `wage-proposals` | **none on the list and the profile** (server scope decides) |
| Leave | `leave`, `leave-dialogs`, `leave-year-end`, `employee-leave` | **none on `/leave`** (in-page `can`) |
| Payroll | `payroll` (+ all, close, payout, payslips, attendance print), `open-advances`, `advance-dialogs` | `nav` (`payroll.view`) |
| Forms / PDFs | `hr-forms` (issued forms, my signature), `PdfPanel` | `nav` |
| Custody | `assets`, `custody-kinds`, `employee-custody` | `nav` |
| Reports | `dashboard`, `reports`, `site-cost` | `nav` |
| Recruitment / performance / training | `candidates`, `performance`, `training` | `nav` |
| Messages, reminders, notifications | `messages`, `reminders`, `notifications`, `NotificationBell` | `nav`; notifications for everyone |
| Settings and admin | `settings` (and `sites` tabs: sites, residences, fares, leave types), `console` (accounts, roles), `audit`, `logs` | `nav` |
| Auth | `login`, Not Found | public |

There are no separate "shifts" or "departments and positions" pages: the shift is a field on the pay row and the department is a field on the employee (`docs/hrms-module-plan.md`). Those prompt items are reviewed inside the employee profile, not as modules.

Pages with no test file: `messages.tsx`, `sites.tsx` (top-level), and the parts `advance-dialogs`, `attendance-sheet-rows`, `attendance-sheet-command`, `holidays`, `payroll-close`, `payroll-attendance-print`, `site-day-add`, `site-day-picker` (several are covered through their parent page's tests).

## 3. Baseline gates (E2, 2026-12-20, `main` 84843942)

- `npx tsc -b`: 0 errors
- `npm run lint`: 1 warning (`site-day.tsx:137`, known)
- `npx vitest run`: 73 files, 1335 tests passed
- `npm run build`: OK; main chunk `index-*.js` 796 kB (248 kB gzip), above Vite's 500 kB warning

## 4. Initial findings (from reading; to be confirmed in the browser)

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F1 | High | **Fixed (FX1).** No React error boundary. A render error in any page replaces the whole app, menu included, with a blank screen; the user has to reload and loses unsaved work on the page. | E1: no `ErrorBoundary`, `errorElement` or `componentDidCatch` in `src` |
| F2 | Medium | **Fixed (FX2).** `/employees`, `/employees/:id` and `/leave` have no route gate. A user without the permission reaches the page by URL and sees a reduced page instead of Not Found; the data itself is filtered by the server. Behaviour to confirm per role. | E1: `App.tsx:51,53`; `employees.tsx:100`; `leave.tsx:74` |
| F3 | Low | **Corrected, then fixed (FX3).** Not as first read: `attendance.view` alone opens the holidays tab, so Settings is not empty. The real gap was the other way: the custody-kinds (`custody.view.all`) and warning-templates (`warning.view.all`) tabs were missing from the menu item's abilities, so a user with only one of those had no Settings link and no route to a tab they may use. No role is in that case today. | E1: `AppLayout.tsx:89`, `settings.tsx:134-141` |
| F4 | Low | Lists joined with the Arabic comma «، » also in English. | E1: `payroll-payout.tsx:291`, `employee-offboarding.tsx:81`, `site-day-picker.tsx:43`, `messages.tsx:112`, `site-day.tsx:211` |
| F5 | Low | Import cycle: `attendance-sheet-rows.tsx:13` imports `MoveSiteDialog` from the employees page. In development a hot reload then fails (`Cannot access 'QUICK' before initialization`); production and tests are unaffected. | E2: browser console after a branch switch |
| F6 | Low | `components/ui/select.tsx` (Radix Select) is unused; pages use a native `<select>` with `selectCls`. Two select styles live side by side. | E1: imported only by `mobile.test.tsx` |
| F7 | Low | Two pages draw a raw `<table>` instead of `ui/table`. | E1: `dashboard.tsx:161`, `site-signoff.tsx:83` |
| F8 | Low | Both locale files are loaded up front (257 kB raw) though one language is used at a time; the main chunk is 796 kB, mostly react-dom, react-router and TanStack Query. | E2: build output and sourcemap |
| F9 | Low | Very large files mix list, profile, tabs and dialogs: `employees.tsx` 1114 lines (one 600-character tab-filter line at `:476`), `sites.tsx` 561, `payroll.tsx` 544, `AppLayout.tsx` 442. | E1 |
| F10 | Info | The auth token is in `localStorage`, readable by any injected script. Known and documented in the code; moving to an httpOnly cookie is a backend and security decision. | E1: `api.ts:32-41` |
| F11 | Low | `messages.tsx` (group messages and payslip emails) and `sites.tsx` (sites, residences, fares, leave types) have no tests. | E1 |

### Module: attendance (HR) and the site manager screens (2026-12-20, E2 in the browser)

Walked: `/attendance` (day sheet, period grid, «لم يبصم», Excel import), `/attendance-requests`, `/wage-proposals`, `/team-fares` as the Developer at 1440 px in English; `/site-day`, `/site-sign-off`, `/my-wage-proposals`, `/employees`, `/leave`, `/notifications` as the site manager at 375 px in English, and `/site-day` in Arabic. Each page: its heading, horizontal overflow, Arabic text left untranslated in English, new console errors.

Worked (E2): every page renders with no new console error, no untranslated text and no horizontal overflow at 375 px; RTL in Arabic. On the day sheet, choosing a site for Engineer-1 recorded the day («1 recorded» toast, period totals updated) and «Undo» put it back («Undone: Set site Engineer-1», totals back). An engineer's «Present» is disabled until a site is chosen, with the reason «No site» as its title and description.

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F12 | Low | **Fixed (FX4).** On «توقيع الحضور» each group button was announced twice («عمال اليومية عمال اليومية»): its visible text was not `aria-hidden`, unlike the six other `SegmentedControl` callers. | E2: accessible name in the browser; `site-signoff.tsx:62` |
| F13 | Low | **Fixed (FX5).** The employee list told a site manager «سجل موظفي الشركة وعمالها بجميع أنواعهم» while it holds only the people they reach. | E2: as the site manager, 2 rows under that sentence |
| F14 | Low | The notifications type filter lists every type to everyone, the site manager included (hire anniversary, payroll and the like they never receive). Which types reach which role is the backend's rule: not changed. | E2: `/notifications` as the site manager; `notifications.tsx:77` |
| F15 | Low | The «لم يبصم» date box is a native date input and shows the browser's format (`20/12/2026`), while the rest of the app shows ISO dates (`2026-12-20`). | E2: screenshot at 1440 px |

### Module: employees and the profile tabs (2026-12-20, E2 in the browser, as HR)

Walked: the list (10 employees) with search (`q=Engineer` → 3), the type filter (`day_laborer` → 1), the archive (empty), a search with no match («لا توجد نتائج» and «مسح عوامل التصفية»); the add-employee form submitted empty; all 13 profile tabs of Engineer-1 at 1440 px in Arabic, at 375 px (no overflow on any tab) and in English (no untranslated text: the only Arabic left is data, residence names and custody descriptions, which have no English field).

Worked (E2): every tab opens with no error; the empty save is refused by the server and each refused field shows its message (`aria-invalid`, described by the message), nothing saved.

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F16 | Low | An employee hired from recruitment with a future start date (code 10, starts 2027-01-03) shows «—» as type on the list and counts in «إجمالي الموظفين» but in no type tile (10 vs 2+3+3+1). Correct by the data (no type before the start date), but «—» does not say why; «يبدأ 2027-01-03» would. | E2: list rows; the type history in the database |
| F17 | Medium, **fixed (FX7)**, owner chose formal Arabic | About 30 Arabic strings are colloquial Egyptian («اللي», «مش», «عشان», «اتسجل», «السيستم», «ده»), mostly on the newer screens (performance, training, recruitment, payslip emails, fares, late and early-leave permissions), while the rest of the interface is formal Arabic. The tone of the interface is the owner's choice: not changed. | E1: `ar.json` lines 558, 594, 1037, 1618, 1637-1642, 1977, 2048, 2060, 2067, 2595, 2678-2680, 2703-2704, 2769, 2774, 2798, 2806, 2819, 2826-2827, 2878, 2887, 2896 |
| F18 | Low | **Fixed (FX6).** A refused save on the add/edit employee form (a long page, Save at its foot) left focus where it was, so the first refused field could be off screen. | E2: after the empty save, focus stayed on the page body |
| F19 | Info | The add-employee page has no «إلغاء»; leaving is by the breadcrumb or the menu. A design choice, noted only. | E2 |

### Module: leave and year end (2026-12-20, E2 in the browser, as HR)

Walked: `/leave` requests (filters by status and year, 4 requests), a request's details (balance before and after, casual left, the leave form), the refusal dialog, the new-request form submitted empty, the balances tab; `/leave-year-end` (2027) with its choices per row and in bulk. At phone width (426 px) and in English.

Worked (E2):
- A refusal with no reason is stopped before anything is sent («اكتب سبب الرفض.») and the cursor moves to the reason box.
- The empty new request is refused field by field (employee, from, to) and the cursor moves to the first.
- The 2027 figures follow the 2027 rule: Engineer-1 (hired 2026-01-01) shows 21 days with 7 casual; a request filed on short notice shows as «إجازة عارضة (طُلبت إجازة اعتيادية)».
- Year end opens on 2027, the first year anything carries; cash-out is disabled for every row that is not eligible (3+ full years).
- No horizontal overflow (the year-end table scrolls inside its card); no untranslated text in English (only names and notes typed as data); no new console errors.

No new finding. One data note, not a screen defect:

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F20 | Info | In the local database, Engineer-2's 2027 year-end row is «ترحيل» with a cash-out waiting for the CEO, a state the screen cannot produce (a cash-out row has choice `cashout`). It was written directly on 2026-12-15 (version 1, never edited), so it is test data; the screen shows it faithfully. | E2: `leave_year_decisions`, created_at 2026-12-15 23:06 UTC |

Positive (E1): permissions are checked by name only, never by role; every menu item has a route; no `console.*`, no `@ts-ignore`, no TODO; one `any` alias (`Row`); every string goes through i18n with key parity tested; lazy pages; loading skeletons and server field errors are shared components.

### Module: payroll, payout, payslips, advances (2026-12-21, E2 in the browser, as HR, on the e2e stack)

Walked on the `hrms_e2e` database (fake data from `E2eSeeder`, after the Playwright run): `/payroll` for engineers (open period 2026-11-26 to 2026-12-25) and day laborers (closed, CEO-approved, paid half-month 2026-12-01 to 2026-12-15); the payments list; issuing one payslip; `/advances`; adding a manual advance on the engineer's profile. Wide screen and phone width (426 px), Arabic and English.

Worked (E2):
- The open period shows the preview warning, refuses closing before attendance is locked, and lists the unsigned site day with its manager.
- The approved period is frozen, shows who approved it and when, and its payout totals match the line (due 5,135.00, paid 5,135.00 cash, remaining 0.00); the payments list shows the one cash payment with who recorded it.
- Issuing a payslip goes «جارٍ إنشاء الملف» → «جاهز» with re-issue and PDF download; the PDF was written by the PDF worker (62 KB, valid `%PDF` header).
- A manual advance with no amount is stopped («اكتب المبلغ.»); 1,000 in 2 installments saves, shows on `/advances` with the next installment 500.00, and payroll deducts it: 7,200.00 + 67.50 − 500.00 = 6,767.50 net.
- No horizontal overflow at 426 px (the payroll table scrolls inside its card); in English only names typed as data stay Arabic; no console errors from the app.

No new finding.

Not checked: the CEO's approval screen by hand (covered by Playwright spec `03-close-approve-pay`), partial payment and overpayment, bulk payout, editing an advance schedule, re-opening a period, the attendance print.

### Module: forms/PDFs, custody, messages, reminders, notifications (2026-12-21, E2 in the browser, as HR, on the e2e stack)

Walked: `/hr-forms` (list, filters, «إصدار نموذج» with the experience certificate and the advance request form); `/assets` (counters, filters, hand-over refused empty then saved); `/messages`; `/reminders`; the notifications panel.

Worked (E2):
- The issued payslip from the payroll step is listed as «جاهز» with view and download.
- The experience certificate needs a job title, and the server refuses it for an employee missing required data (422, expected for the e2e engineer).
- The advance request form lists only advances logged from attendance and points to attendance when there are none (the manual advance is correctly absent).
- A hand-over with nothing filled is stopped field by field (employee, description, line number); a laptop saved and the «مع الموظف» counter went to 1.
- Messages list employees with no phone as «بلا رقم» and select none; reminders show their empty states; a notification opens its payroll period and the unread count drops.

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F21 | Low | Eleven Arabic strings were left colloquial by FX7: «اختار …» (8), custody statuses «رجعت», «ضاعت أو اتلفت», «رجعت من الصيانة». Fixed in FX8. | E2: seen on `/assets`; E1: `ar.json` |
| F22 | Low | The experience-certificate refusal «أكمل بيانات الموظف المطلوبة لإصدار شهادة الخبرة.» does not say which field is missing (national ID, department, gender or hire date), so HR has to guess. The API already keys the error by the missing field. Backend message, not changed here. | E1: `ExperienceCertificatePdf.php:44-46`; E2: the 422 in the browser |

Not checked: returning, repairing or retiring a custody item; sending a group message or payslips by WhatsApp or email; every other form type; the CEO's signing queue.

### Module: reports, dashboard, site cost, recruitment, performance, training (2026-12-21, E2, HR and CEO, e2e stack)

Worked (E2): the five report tabs; payroll report matches payroll (engineer Dec net 6,767.50, laborers 5,135 paid); the CEO dashboard adds up (net 11,902.50, +65% on November, site cost 5,442.50 with estimates); site cost counts closed periods only (13 days x 360 + 455 = 5,135); the CEO reads recruitment with no write buttons; HR adds a job (empty title refused); no console errors after a clean reload (the createRoot/removeChild errors seen came from Vite hot reload while editing locales).

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F21 (cont.) | Low | 23 more colloquial strings (dashboard «النهارده»/«مستني», reports «أيام الشغل»/«سابوا», recruitment hint, training «خلّص»/«ماحضرش»/«شيله», sick-leave «ما تتعتمدش», «لازم يكون»…). Fixed in FX8. | E2 on screen; E1 `ar.json` |
| F23 | Info | Leave day-type rows are site records seeded with the Excel spelling («اجازة الجمعة», «أجازة رسمية», «اجازة مرضي») and show in site cost; the interface elsewhere says «إجازة الجمعة». Data, renamable by HR in sites; owner decides. | E1 `SitesSeeder.php:13`, `2026_10_19_000003` |

Not checked: report Excel/PDF downloads, candidates through offer and hire, performance cycles, training enrolment, phone width and English for this module.

### Module: settings, sites, console, audit, logs, login, and the full walk (2026-12-22, E2, e2e stack)

Walked by script: 45 routes × 4 roles (HR, CEO, site manager, developer) × wide Arabic, 390 px Arabic, 390 px English = 540 visits, before and after the fixes. After: no overflow, console error, failed request, raw key or wrong language. Pages a role may not open show «الصفحة غير موجودة».

Written on the e2e database: a site, a residence, a holiday, a custody kind, a warning text, an account, a course and a candidate, each refused empty with a message on the field and then saved. An empty business rule is refused by name. Wrong password is refused with a neutral message. The payroll report and site cost download as Excel and PDF.

| # | Severity | Finding | Evidence |
|---|---|---|---|
| F24 | Medium | `/notifications` scrolled sideways on a phone (site manager 88 px in Arabic, 233 px in English; HR 27 px): the screen-reader text inside a tab badge escaped the scrolling tab strip. Fixed in FX9. | E2: 390 px walk |
| F25 | Medium | The roles matrix showed raw keys for 9 resources (`perm.resource.candidate`, …) and lacked the actions `rate` and `send`. Fixed in FX9. | E2: `/console/roles` |
| F26 | Medium | The audit log showed raw table names for 34 record types and raw names for 13 events (payroll approval and payment among them), and its type filter could not select them. Fixed in FX9. | E2: `/console/audit`; E1: `Audited` models, `*AuditEvents.php` |
| F27 | Low | Lists in English were joined with the Arabic comma (this is F4). Fixed in FX9. | E2: `/reports` |
| F28 | Low | The signature file input had no name for a screen reader. Fixed in FX9. | E2: `/my-signature` |
| F29 | Low | About 29 server messages in `backend/lang/ar` are still colloquial (`onboarding` 8, `training` 8, `performance` 5, `reports` 4, `errors` 3, `attendance` 1; counted by a word pattern, so approximate). Backend, not changed. | E1 |
| F30 | Medium | Recording a leaver's end date while an advance is still owed: the refusal listed the advance as «يومية مقترحة بانتظار القرار» and linked to the wage proposals. Fixed in FX10. | E2: offboarding tab, HR |
| F31 | Low | «الرسائل الجماعية» had no page heading (`h1`). Fixed in FX10. | E2: `/messages` |
| F32 | Low | A dialog opened without a Radix trigger (about 20 screens) dropped keyboard focus to the start of the page when it closed. Fixed in FX10. | E2: `/hr-forms`, `/console/accounts` |
| F33 | Low | Backend test `WageChangeProposalTest` line 247 fails now and then: it asserts the JSON does not contain "400", and a random UUID can. Not a product bug, not from this branch. Not changed. | E2: failed once in the full run, then passed 6 of 6 |

## 5. Open questions ⚑ (need the owner)

- ⚑ Ownership: many page files are Youssef's (`CLAUDE.md`: one feature = one PR, the other developer reviews). Fixes go in small PRs per module for his review; shared files (`App.tsx`, `AppLayout.tsx`, locales, `components/ui/*`) are on the owner's side.
- ⚑ Visual changes: the brand (colors, fonts, tokens) stays. Any change to layout or a design token is shown in the browser and approved before it is pushed.

## 6. Test accounts (local database only, 2026-12-20)

One account per role, all with the public test password `E2eSeeder::PASSWORD` (`backend/database/seeders/E2eSeeder.php:31`). None exists on the server.

| Role | Email | How it was made |
|---|---|---|
| Developer | `developer-review@smart.test` | `User::create` in tinker, as `E2eSeeder` does (HR cannot create a Developer, and no Developer existed) |
| CEO | `ceo-review@smart.test` | the Developer, from «حسابات المستخدمين» → «إضافة حساب» |
| HR | `claude-review@smart.test`, `hr-review@smart.test` | earlier |
| Site manager | `manager-review@smart.test` (Engineer-1, Site-1) | HR, from the employee's page → «تعيين كمدير موقع» |

Checked (E2): each signs in through `POST /api/v1/auth/login`; `/auth/me` gives developer 62 permissions, CEO 25.

## 7. Plan (Phases 3–8)

One module per step, each with the browser walk (wide and phone width, Arabic and English, every role that reaches it), console errors, and the module's tests:

1. Error boundary (F1) and the route gates (F2, F3), since they touch every page.
2. Attendance (HR) and the site manager screens (site day, sign-off, wage proposals, team fares).
3. Employees and the profile tabs.
4. Leave and year end.
5. Payroll, payout, payslips, advances.
6. Forms/PDFs, custody, messages, reminders, notifications.
7. Reports, dashboard, site cost; recruitment, performance, training.
8. Settings, sites, console (accounts, roles), audit and logs, login.

Each step adds its findings here, its fixes to `FRONTEND_FIXES.md` and its checks to `FRONTEND_TEST_REPORT.md`.
