# Frontend test report

Checks run during the frontend audit. E2 = run here, E3 = seen on the real server.

## Baseline (2026-12-20, `main` 84843942)

| Check | Command | Result |
|---|---|---|
| Types | `npx tsc -b` | 0 errors (E2) |
| Lint | `npm run lint` | 1 known warning, `site-day.tsx:137` (E2) |
| Unit and component tests | `npx vitest run` | 73 files, 1335 passed (E2) |
| Production build | `npm run build` | OK; main chunk 796 kB / 248 kB gzip (E2) |
| Browser walk | built-in browser, per role | attendance, site manager, employees and leave done; other modules pending |
| End-to-end (Playwright) | `npm run e2e` | not run |

## After FX1–FX3 (2026-12-20, branch `audit/frontend`)

| Check | Result |
|---|---|
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npx vitest run` | 74 files, 1341 passed (6 new: the boundary, 3 route gates, 2 Settings abilities) (E2) |
| `npm run build` | OK (E2) |
| Browser, as the Developer | `/leave`, `/employees/:id`, `/settings` open as before (E2) |
| Not checked in the browser | the error card itself (no page throws on purpose; the component test covers it), and the gates for a user without the permission (no such role exists; the tests cover it) |

## Module: attendance and site manager (2026-12-20)

| Check | Result |
|---|---|
| Browser, Developer, 1440 px, English | 4 attendance tabs, attendance requests, proposed wages, team transport: render, no new console error, no untranslated text (E2) |
| Browser, write and undo | site chosen for Engineer-1 on the day sheet → recorded, totals updated; «Undo» → restored (E2) |
| Browser, site manager, 375 px | site picker, site day (English and Arabic), sign-off, wage proposals, employees, leave, notifications: no overflow, no untranslated text, RTL in Arabic (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npx vitest run` | 74 files, 1343 passed (E2) |
| `npm run build` | OK (E2) |
| Not checked | saving a site day as the site manager (would write a real day; covered by `site-day.test.tsx`), the Excel and fingerprint imports with a file, «لم يبصم» decisions |

## Module: employees (2026-12-20)

| Check | Result |
|---|---|
| Browser, HR, 1440 px | list, search, type filter, archive, empty result, add form refused empty, 13 profile tabs: no error (E2) |
| Browser, 375 px | 13 profile tabs: no horizontal overflow (E2) |
| Browser, English | 13 profile tabs: no untranslated text (data only) (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npx vitest run` | 74 files, 1344 passed (E2) |
| `npm run build` | OK (E2) |
| Not checked | creating, editing or archiving a real employee (writes; covered by `employees.test.tsx`), document upload, the actions inside each tab (each tab's own tests cover them) |

## FX7: formal Arabic wording (2026-12-20)

| Check | Result |
|---|---|
| `npx vitest run` | 74 files, 1344 passed, including the locale key-parity and no-Latin tests (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npm run build` | OK (E2) |
| Browser | site cost and the training tab show the new wording (E2) |
| Not checked | every one of the changed messages on screen; the tests cover the ones they quote |

## Module: leave and year end (2026-12-20)

| Check | Result |
|---|---|
| Browser, HR, 426 px | requests, request details, refusal without a reason, empty new request, balances, year end 2027: as expected (E2) |
| Browser, English | no untranslated text (data only) (E2) |
| Console | no new errors (E2) |
| Code | no change in this module, so the gates of FX7 stand: 1344 tests, tsc 0, lint known only, build OK (E2) |
| Not checked | approving, refusing, cancelling or escalating a request, choosing or closing a year end (all writes; covered by `leave.test.tsx` and `leave-year-end.test.tsx`), the CEO's cash-out approval screen |

## Module: payroll, payout, payslips, advances (2026-12-21)

| Check | Result |
|---|---|
| Playwright e2e (`npm run e2e`, `main` 39c9fa73, stack `hrms-e2e`) | 5 passed: three logins, overtime to payroll, close–approve–pay (E2) |
| `npx vitest run` payroll + advances pages (branch merged with `main` 39c9fa73) | 7 files, 142 passed (E2) |
| Browser, HR, wide and 426 px, Arabic and English | open and approved periods, payments list, payslip issue and PDF, manual advance and its deduction: as expected (E2) |
| Console | no errors from the app (E2) |
| Not checked | full `vitest`, `tsc`, lint and build after the merge; CEO screen by hand; partial and bulk payout; schedule edit; re-opening |

## Module: forms/PDFs, custody, messages, reminders, notifications, and FX8 (2026-12-21)

| Check | Result |
|---|---|
| `npx vitest run` | 74 files, 1345 passed, including locale key parity (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npm run build` | OK (E2) |
| Browser, HR, Arabic | forms list and issue dialog, custody hand-over, messages, reminders, notifications: as expected (E2) |
| Not checked | custody return/repair/retire, sending messages, every other form type, phone width and English for this module |

## Module 7 and FX8 continued (2026-12-21)

| Check | Result |
|---|---|
| `npx vitest run` | 74 files, 1345 passed (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npm run build` | OK (E2) |


## Module 8, FX9 and the final regression (2026-12-22)

| Check | Result |
|---|---|
| `npx vitest run` (two shards) | 74 files, 1347 passed (E2) |
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npm run build` | OK (E2) |
| `npm run e2e` (Playwright, 5 tests) | 5 passed: logins of 3 roles, overtime to payroll, close → approve → pay (E2) |
| Walk: 45 routes × 4 roles × 3 modes | 540 visits: no overflow, console error, failed request, raw key or wrong language (E2) |
| Writes on the e2e database | 8 add dialogs refused empty, then saved; empty rule refused; wrong password refused (E2) |
| Downloads | payroll report and site cost, Excel and PDF, arrive with the right file type; contents not opened (E2) |

## Not verified, over the whole audit

- Backend test suite: not run, no backend file changed on this branch.
- Partial and bulk payout, schedule edit, re-opening a period.
- Custody return, repair and retire; sending messages; every form type other than the ones listed above.
- Candidate from offer to hire, a full performance cycle, training enrolment and results.
- Changing and restoring a business rule, saving a role's permissions, ending a session, a log entry's details.
- The four other report downloads; dark mode; a screen reader; a real phone (phone width was emulated in Chromium); Safari and Firefox.
- CI: there is none on GitHub, so nothing is confirmed there.
