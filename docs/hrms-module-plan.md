# Smart Tech HRMS — 4-Month Module Plan

## Context
Smart Technology runs HR and payroll today on 6 hand-built Excel workbooks (analysed in `docs/excel-system-analysis.md`) and has a front-end-only demo (https://github.com/mr-h12/HRMS-DEMO, React 19 + Vite, mock data). Goal: a production HRMS built by 2 full-stack devs in 4 months, delivered as 4 monthly production releases. It runs standalone now, with an API ready for integration with the company's Laravel CRM later. This plan splits the system into modules so the client knows what lands when.

## Settled decisions (from grilling)
| Topic | Decision |
|---|---|
| Team / delivery | 2 full-stack devs; 4 monthly releases, each goes straight to production |
| Stack | Mirror the CRM (`docs/adr/0001-mirror-crm-stack.md`): Laravel 13 / PHP 8.4, PostgreSQL 17, Redis, `/api/v1`, UUIDv7, modular + deptrac, PHPUnit, CRM-style RBAC + audit log, browsershot PDFs. Frontend: the demo's look + react-i18next |
| Hosting | Client's on-prem server, delivered as **Docker** (`docs/deployment.md`), with one encrypted backup a day (owner, 2026-12-24) |
| Licence | The server version is licensed for one server. Without a licence for it: 14 days under a notice on every page, then nobody can sign in until one is entered; no end date; data, backups and jobs are never touched (owner, 2026-12-24; module `Licence`, `docs/deployment.md`). The company's own mark on the screens is put off (owner, 2026-12-24) |
| Language | Arabic + English (RTL/LTR) |
| Users | 7 accounts: 1 CEO, 1 HR, 5 managers. **Most employees have no account;** a site manager's account may be linked to their employee record. Developer and HR add accounts (R22; HR within its reach) |
| Roles | Developer (super-admin) > CEO > HR > Manager. HR can edit everything a manager enters |
| Data entry | Manager records attendance, absence, lateness, leave and requests for the people on their sites; attendance is HR-only for now (see Attendance entry (1c)) |
| Approvals | Manager → HR → (HR decides) CEO, or HR approves alone |
| HR alerts | Instant for requests, warnings and edits to past days; daily digest for routine attendance |
| Fingerprint | Office staff only; HR uploads the device's Excel export; 15-min grace; shift 09:00–17:00 (per-employee override); import flags missing punches / early leave / OT, HR confirms. Office attendance is HR's, not the managers' |
| Payroll types | Office staff (monthly; 26→25, owner 2026-12-20), engineers/permanent workers (26→25), day laborers (half-month). Lateness/OT multipliers are settings per type (1× / 1.5× / 2×, OT 1.5×) |
| Rates | Day laborer's daily wage on the worker (effective-dated, `docs/adr/0002-daily-wage-on-worker.md`); site allowance rule per site; residence × site fare + per-worker override. Permanent workers' transport is paid (full/half per day) |
| Leave | <1 year on Jan 1 → 10 days, ≥1 year → 21, of which 6 casual (both). Year from Jan 1; carry-over only by HR's per-employee decision from 2027, cash-out at 3+ years with HR then CEO approval (owner, 2026-12-13); crossing 1 year mid-year alerts HR. Day laborers: none. Leave pay and request rules: `docs/superpowers/specs/2026-11-03-leave-design.md` (owner, 2026-11-03; L1–L3 are defaults until the client answers questions 8–10). All values are settings |
| Insurance / tax | Employee share: a fixed monthly amount per employee type for employees with an insurance number, or the employee's own amount in their pay, deducted automatically from the December 2026 payroll (owner, 2026-12-23). Company share and income tax: HR types them per employee per period; blank = 0. Insured basic only splits the payslip |
| End-of-service | System suggests ½ month × years × last total wage; HR edits (rule pending client) |
| HR override | System computes everything; HR can override any computed value (reason, highlighted, survives recompute, revertible) |
| Rounding | None, as in the Excel; NUMERIC(18,6), display 2 dp |
| Advances | HR chooses one payment or installments for every advance |
| Weekly off | Per type: office Fri + Sat, field Fri; paid for monthly staff |
| Payout | HR records payments per employee (amount, date, cash or bank transfer, note) on an approved period, singly or in bulk; the status is derived (unpaid, partial, paid, overpaid); a payment is cancelled with a reason, never deleted. No bank files |
| HR notes | On employee profile, visible to HR + CEO, optional reminder date |
| Signing | Manager marks "signed" for the employee (electronic) or uploads a scanned paper copy. HR/CEO saved signature images are stamped on approval |
| Communication | HR picks the recipient (manager or employee). Channels: in-app to manager, email, and a wa.me WhatsApp button. Every message is logged on the employee file. WhatsApp API → phase 2 |
| Migration | Master data only (employees, sites, rates, fares) from the Excel files. No Excel history is imported (owner, 2026-12-05, R29): the old Excel files stay the reference for periods before go-live. HR enters opening advances as a manual advance and records leave days already taken manually |
| Period lock | Locked after HR close + CEO approval (CEO approval is mandatory). An approved period is final: nobody reopens it (owner, 2026-12-23) |
| Extra demo modules | Recruitment, performance, training and assets are IN scope as lite versions (no applicant portal, no self-review) |
| Attendance entry (1c) | For now HR alone records attendance, for every employee type including office staff. The manager screen is a later item (Release 1, item 5). HR gets a day sheet per group and date with bulk marking (cohort sweeps, ID lists, ranges, paste) and a session undo; the period grid stays |
| Attendance day | One record per employee per day: one site or one leave day-type (office staff: present, with no site, or a leave day-type). A second site goes in the note. Absent (غ) is a leave day-type, never a flag. A day with no record is missing, never absence |
| Attendance dates | HR enters or edits any day of an open period up to today (Cairo time). No future dates |
| Attendance periods | Per group: engineers, permanent workers and office the 26th → 25th in every month (owner, 2026-12-20: attendance, fingerprint and payroll alike; replaces the calendar months and the December 2026 bridge), day laborers 1–15 and 16–end. The attendance lock is per (group, period) |
| Attendance lock | HR locks one group's period in one action, after confirming the missing days; nobody edits until HR reopens with a reason. Weekly off days and official holidays are derived on read while the period is open and stored at lock. ⚠️ (owner) HR may lock a period before it ends. Reopening keeps the stored derived days. Deleting or moving a holiday removes its stored days on the old date; weekly-off days are not refreshed; the re-lock lists the holiday changes and the leave days on a holiday (owner, 2026-11-04) |
| Official holidays | A holiday is a named period of consecutive days (from, to; at most 31), not only one date. Existing holidays became one-day periods; holidays never overlap, and a weekly off inside one is the holiday. Adding, editing or deleting needs every group's periods on all its old and new days open (owner, 2026-11-10; `docs/calculations.md` §2a) |
| Attendance concurrency | Each day carries a `version`; a write with a stale version returns `409 concurrency_conflict`, never an overwrite. Days are never hard-deleted; clearing a day is an audited update |
| Notifications page | The inbox lists newest arrival first (`created_at`, not the dedupe `date`), filters by type and unread, marks all read, and returns `unread_count` whatever the filters. Pending-count cards show the requests waiting on the signed-in account, per permission; HR's leave count excludes requests already escalated to the CEO (C1–C3, #160) |
| Cash installment alert | `advances:alert-cash-due` runs daily at 08:00 and tells every `payroll.manage` holder about each unpaid cash installment due on or before today. It catches up a missed run and is sent once per (user, advance, due date). Its first run alerts every existing overdue unpaid cash installment, once (C4, #160) |
| Payroll site filter | The payroll sheet can be filtered by site. It lists only employees with attendance days at that site in the period; office staff are left out even if they hold an optional site (owner, 2026-12-15). A filtered row shows the employee's full pay for the period, not the site's share, so totals of different sites must not be added together (an employee who worked at two sites appears in both). A payment kept for an employee who is no longer in the sheet (`not_in_sheet`) appears only without a site filter (D1, #164) |
| Payroll all-groups view | «الكل» (`GET /payroll/summary?month=`) shows every group's period(s) ending in the month, with a grand total. Single payments can be made there on approved periods; bulk payment stays on the group sheet (D2, D3, #164) |
| Attendance PDF | «طباعة» in the payroll days panel prints one employee's days in one period (`POST /payroll/{group}/{period_start}/employees/{employee}/attendance-pdf`): any group, any period state (open, closed or approved), no money and no signature; each print freezes the attendance of that moment, with its print date (E1, #170) |

## Modules by release

### Release 1 — end of Month 1: Foundation & daily operations
1. **Auth**: email + password, sessions. Passwords are set and changed only by the Developer role (no self-service reset or change).
2. **Developer console**:
   - RBAC: create roles and edit permissions per role.
   - Account management. Since 2026-12-24 (owner) the Developer alone deletes an account (`user.delete.all`; a soft delete: it leaves the lists, cannot sign in, its email is free, and what it did keeps its name). Refused: one's own account, and one still in charge of a site or an engineer. Its employee stops being a site manager. HR deactivates, as before.
   - Audit-log panel (who did what, before/after values). Since 2026-12-24: a filter by event («كل الدخول والخروج» takes every sign-in and sign-out), the employee, site or account each entry is about, by name, and the address and device it came from. Readers of the audit log who may list accounts also see each account's last sign-in and last activity there (a view-as counts as neither).
   - Error & request/response log screen: done (`/console/logs`, Developer only via `system_log.view.all`).
   - Retention: 1 year for audit, 90 days for request/error logs: done by `logs:prune` (daily 03:00 Cairo).
3. **Employees**:
   - Auto sequential code; optional `crm_user_id`.
   - Type (office / engineer / permanent worker / day laborer), with dated type history.
   - Identity: national ID, insurance no., gender, address, fingerprint name (English, for matching).
   - Pay: pay method (bank / cash) + bank account, salary + raise, insured basic, daily wage (day laborers), shift override.
   - Placement: department, residence, home site (workers), manager (engineers; office reference).
   - Contract dates, document expiry dates, hiring-documents checklist, termination date + reason.
   - HR notes.
4. **Sites & rates**: sites (deduplicated from both workbooks), leave day-types, site allowance rules, residence×site fares + per-worker overrides, manager↔sites assignment.
5. **HR attendance (1c)**: HR records every employee type for now, per employee per day:
   - Site or leave day-type; office staff are present or on a leave day-type.
   - The fields of the employee's type (in/out times, late / OT / outside-Alexandria minutes or amount, transport, advance amount, note).
   - The Excel template: download, fill, upload with a preview, confirm.
     The template is a grid like HR's timesheet: one row per employee, one column per day, and the site or day type in each cell. Times, overtime and advances stay in the app **(owner, 2026-10-20)**.
     This per-type template stays as it is. Times and advances now also come in through the site workbook (ملف الموقع): one site and up to 31 days per file, a sheet per day, filled by the site manager by name **(owner, 2026-11-12;** see Site workbook below**)**.
   - Official holidays, kept in Settings.
   - The attendance lock per group and period; HR reopens with a reason.
   - The missing-days bell. Job `attendance:alert-missing` runs at 21:00 Cairo time and notifies the users holding `attendance.edit.all`:
     - Input: the date.
     - Idempotent on (user, type, date), so a re-run is a no-op.
     - 3 tries with 60 s / 300 s backoff, on the `maintenance` queue.
     - Failures are logged. The counts are cumulative, so the next run covers a failed day.
   - Later, separate items:
     - **Manager mobile screen**: the manager enters today, and yesterday until 12:00; older days are HR-only. ~~«زي امبارح» quick fill~~ (removed 2026-11-19: the manager marks each day with «حضور الكل», «انصراف الكل» or per person); the manager's own sites only; the «تم التوقيع» sign-off per employee period, after which only HR edits; HR returns a period with a notification to the manager; an alert to HR when a manager skips a day.
     - **Paste site attendance messages**: HR pastes a site's attendance message in a fixed format, and the system parses it per person.
6. **Leave**: balances and rules above, recorded by the manager, HR approves or escalates. Built in 6 slices per `docs/superpowers/plans/2026-11-03-leave.md`.
   - **Status (2026-12-13):** Year end «رصيد آخر السنة» built on branch `feature/leave-year-end` (F3 of `plans/2026-12-13-five-features-plan.md`): per-employee carry / don't carry / cash-out from 2027, the CEO's approval of cash-outs (`leave_year_end.manage` for HR, `leave_year_end.approve` for the CEO), the payroll component `leave_cashout` on the first period of the next year, and HR's close and reopen with a reason. Page `/leave-year-end`, API `/api/v1/leave/year-end`; formulas in `docs/calculations.md` §7 «Year end».
7. **Notifications**: in-app, instant + daily digest.
8. **Migration step 1**: step 1 (master data: employees, sites, rates, fares) is done by `hrms:import-master`; opening advance balances and leave already taken are entered manually by HR (R29, 2026-12-05).

### Release 2 — end of Month 2: Payroll
1. **Fingerprint import** (office) → late minutes with grace, exemptions.
   - **Status (2026-12-05):** Built and merged. FP-0 to FP-3 merged (#65, #67, #83, #84); FP-4 to FP-6 (the preview and confirm API, the «ملف البصمة» tab under the attendance import, and the check against the client's October file) merged 2026-12-04 in #109, with #110 (the live link to the ZKTeco fingerprint device) and #108 (the database alone normalises fingerprint names). Spec `docs/superpowers/specs/2026-11-17-fingerprint-import-design.md`. The `attendance_days.source` column grows to `varchar(20)` for `fingerprint`. F2, F3 and F5 were answered by the owner on 2026-12-05 (calendar month; no monthly file, the live link is enough; HR decides 2026-10-08); F4 stays open with the client, and F7 (is the deploy server on the office network) with the owner.
   - **Status (2026-12-13), F5 «لم يبصم»:** built on branch `feature/missed-punch-review`: the «لم يبصم» tab on `/attendance` (attendance view at all scope to read, view and edit at all scope to decide; a site manager is refused), HR's per-row and bulk choice of absent, mission or forgot to punch, one setting `missed_punch_deduction_days` for everyone (seeded 0 until HR sets it; owner, 2026-12-14), and the forgot-to-punch deduction in the office payroll (`docs/calculations.md` §1). Table `missed_punch_decisions`, audited.
2. **Payroll engines** for the 3 types, reproducing the Excel formulas (section 2.3 / 3.2–3.3 / 4.2 of the analysis doc).
   - The configurable multipliers above.
   - Known Excel bugs fixed in the engine (e.g., raises included in net), and an **Excel-difference report** (employee, amount, reason) the client signs off: one Arabic document for October 2026, generated from the regression test (owner, 2026-11-09).
   - HR override on every computed value.
   - **Status: built** (PR B, branch `claude/payroll-engines`, 2026-11-12; spec `docs/superpowers/specs/2026-11-09-payroll-engines-design.md`): the three engines; the payroll sheet per group and period, computed on read, with HR's entry and overrides (API `/api/v1/payroll`, page «المرتبات», permissions `payroll.view.all` and `payroll.manage.all`); the fields of item 4; the October 2026 regression and `docs/reports/2026-10-excel-differences.md`. Amended 2026-11-28: the engines take the advance deduction from the advances ledger (item 3), office staff included; the office advance is no longer typed on the entry. Not built: the historical archive (item 8) and the site-costing screens (Reports, Release 4, per the module map).
3. **Advances/loans ledger**: amount, installments, repayment, balance.
   - **Status (2026-11-28):** Both slices built 2026-11-28 (PR #91): Slice 1 (backend) and Slice 2 (UI). Spec `docs/superpowers/specs/2026-11-28-advances-ledger-design.md`, plan `docs/superpowers/plans/2026-11-28-advances-ledger.md`; formulas in `docs/calculations.md` §6. Built: tables, the reader the three engines use (installments, repayments, overrides as the amount deducted, balance), the API `/api/v1/advances`, the move of office entries' advances into manual advances, and the termination and day-follows-plan guards, plus the «السلف» tab and the open-balances list. R29 is answered (owner, 2026-12-05): HR types the opening balance as a manual advance on the go-live date, as built.
4. **Social insurance + income tax**: manual HR fields (permanent only). Built with item 2: HR's entry for monthly staff holds the employee share, the company share and income tax; blank = 0.
5. **Period close**: HR closes → CEO approves → lock / HR reopen.
   - **Status (2026-11-28):** Both slices built: Slice 1 (backend, PR #95) and Slice 2 (UI, PR #96: the payroll page banner, the actions for close, withdraw, approve, refuse and reopen, the review totals card and the notification-bell links; `frontend/src/pages/payroll-close.tsx`). Spec `docs/superpowers/specs/2026-11-28-payroll-period-close-design.md`, plan `docs/superpowers/plans/2026-11-28-payroll-period-close.md`; formulas in `docs/calculations.md` §9. Built: per group and period state (open, closed, approved) with snapshot at close, close, withdraw, approve, refuse and reopen (API `POST /api/v1/payroll/{group}/{start}/…`, permissions `payroll.close.all` for HR and `payroll.approve.all` for the CEO, both for the developer), in-app notifications, write guards (entries, overrides, advances freeze moved from the attendance lock to the payroll lock, attendance cannot reopen while frozen). R17 (channels) and R28 (totals or per employee) were answered 2026-12-05: as built, in-app only, totals plus all lines.
6. **Payout**: paid flag + how received.
   - **Status (2026-11-29):** Both slices built: Slice 1 (backend, PR #101) and Slice 2 (UI, PR #104: paid, remaining and status columns, the filter, record, bulk and cancel dialogs, the payments list, the payout totals card and the reopen warning that payments stay; `frontend/src/pages/payroll-payout.tsx`). Spec `docs/superpowers/specs/2026-11-28-payout-design.md`; formulas in `docs/calculations.md`. Built: payments per employee and period with method, date and note, recorded only on an approved period (single or bulk), cancelled with a reason (the row stays, struck through), status unpaid, partial, paid or overpaid, API `POST /api/v1/payroll/{group}/{start}/payments`, `…/payments/bulk` and `…/payments/{payment}/cancel`, permission `payroll.pay.all`.
7. **Payslip PDF** (template: مفردات مرتب).
   - **Status (2026-12-05):** Built, all four PRs merged 2026-11-29. Spec `docs/superpowers/specs/2026-11-29-payslip-pdf-design.md`, plan `docs/superpowers/plans/2026-11-29-payslip-pdf.md`. PR 0 (#112, contract): the schema, the insurance number setting, refusals and types. PR 1 (#114, PDF slice): the payslip form type, rows from the approved snapshot, issuing for a period with serial numbers, the page layout and permissions. PR 2 (#116, combined download): all payslips of a period as one PDF. PR 3 (#118, UI): the payroll page actions and the forms list.
   - **Deferred (owner, 2026-12-05):** the printed payout sheet signed «توقيع مدير الشركة» waits for the client's answer to question 30 in `docs/client-questions.md`. Release 2 closes without it; payslips are done.
   - **Day laborers and signatures (owner, 2026-12-18; branch `feature/payslip-day-laborers-signed`):** a day laborer gets a payslip every half month (1–15, 16–end) like the monthly ones: its rows are the day sums (wages, site allowance, transport, overtime) then lateness and advances, any other non-zero component after them, and a table of its days (date, site or day type, the day's amounts, the day's total) from the approved snapshot. Every payslip, of every type, carries two stamps beside the employee's line: «توقيع الموارد البشرية», the image of the HR who closed the period, and «توقيع مدير الشركة», the image of the CEO who approved it; approving the period is the signature, so no one signs payslips one by one. A signer with no signature image leaves that line blank, to sign by pen. This replaces the printed payout sheet of question 30, which closes.
8. ~~**Migration step 2**: historical payroll archive (read-only) with error flags.~~ **Closed** (owner, 2026-12-05, R29): the archive is not imported; the old Excel files stay the reference for periods before go-live.
9. **Parallel run** against Excel starts this month and continues through Month 4. The client is testing the system now, and go-live is the Release 2 deployment to the server (R29, 2026-12-05).

**Pending changes from owner answers 2026-12-05** (each is built in its own PR; formulas in `docs/calculations.md` change in that PR): Q24 a bonus field (مكافأة) for engineers and permanent workers, with the October fixtures updated (merged in PR #138); Q27 the tower transport divisor 4 becomes an HR setting seeded at 4 (merged in PR #135); Q28 the system handles shifts that cross midnight itself (built on `feature/night-shifts`, PR pending); Q3 whether a day laborer takes transport is decided per worker by HR and the site manager (mechanism settled when built).

### Release 3 — end of Month 3: Requests, documents, communication, lifecycle
1. **Request workflow** (manager on behalf of the employee → HR → optional CEO). Types: leave, late permission, early leave, advance, resignation. Effects on approval:
   - Late permission cancels that day's lateness deduction.
   - Leave deducts from the balance.
   - Resignation is opened by HR only, in the offboarding case; a site manager files none (owner, 2026-12-24).
   - **Decided, not built yet (owner, 2026-12-24):** HR may send an advance, overtime or permission request to the CEO, as leave today; the 21:00 attendance alert to HR also says how many each site recorded; the offboarding screen shows the final settlement (bonus less the open advance), and the printed form stays as it is until HR confirms its wording.
2. **11 PDF templates** (Arabic, auto-filled from the employee profile, HR/CEO signature stamping, "signed" mark or scanned upload):
   - job offer
   - إذن تأخير (late permission)
   - طلب انصراف باكراً (early-leave request)
     - **Owner 2026-12-09:** a one-day permission like the late one (never a standing change of hours), no deduction, the site manager asks and HR approves or refuses (built in PR #136). The company's «طلب انصراف باكراً» paper is a second PDF of that permission (`early_leave_letter`, beside «إذن انصراف»), its request worded for the day and window; the site manager prints both for their own employees.
   - طلب إجازة (leave request)
   - استقالة (resignation)
   - إنذار (warning)
   - استلام خط موبايل (mobile-line receipt)
   - إخلاء طرف (clearance)
   - شهادة خبرة (experience certificate)
   - مكافأة نهاية الخدمة (end-of-service bonus; amount entered manually)
   - مفردات مرتب (payslip; delivered in Release 2)
   - **Dots rule (owner, 2026-12-14):** in every PDF, a row the system fills (name, code, job title, department, manager, dates, amounts and the like) prints its value alone with no dots, even when the value is blank. Only a row written or signed by hand keeps its dotted leader (`<x-pdf.line … hand />`, `x-pdf.sign-line`, `x-pdf.blank`). This replaces the 2026-12-05 rule that dropped the dots only from a filled row of the time-permission letters.
   - **Status (owner, 2026-11-13):** four PDFs are rebuilt now: experience certificate, leave request, advance request and overtime request. The job offer, late permission, early-leave request, resignation, warning, mobile-line receipt and end-of-service forms, and the mission and departure permits (إذن مأمورية، إذن انصراف) merged in PR #61, are postponed: deleted from the code and rebuilt with their own modules. Clearance and the payslip stay unbuilt. See «HR form PDFs: owner decisions of 2026-11-13».
   - **Status (2026-11-15):** Step 2 of the rebuild (one working method in the UI, `docs/superpowers/specs/2026-11-14-uniform-hr-pdfs-step-2-design.md`) is built: one PDF panel in every place, the site manager's advance copy without the salary, and the HR page «النماذج الصادرة»; it awaits the owner's Gate 2.
   - **Status (2026-11-19):** Step 3 of the rebuild (the leave request and the experience certificate in the company layout, `docs/superpowers/specs/2026-11-18-uniform-hr-pdfs-step-3-restart-design.md`) is built on branch `claude/pdf-step-3-restart-4b9d0f`. The owner approved both gates on 2026-11-19 (3.1-R the leave request, 3.2-R the experience certificate). The PR awaits review and the owner's approval of Step 3 before the merge.
   - **Status (2026-11-28):** Step 4 of the rebuild (the advance request and the overtime request in the company's framed style) is built on branch `claude/pdf-step-4-plan`. The owner approved Gate 4.1 (the advance request) on 2026-11-27 and Gate 4.2 (the overtime request) on 2026-11-28. The PR awaits review and the owner's approval before the merge.
   - **Status (2026-12-07):** the warning (إنذار) is built on `feature/employee-warnings`: the employee's «الإنذارات» tab (HR writes each case's text, client question 17 answered أ by default: free text; the CEO reads) and the «نموذج انذار» PDF. Open questions: `plans/release-3-questions.md`.
   - **Owner answers (2026-12-09):** HR keeps ready-made violation texts in Settings «نصوص الإنذارات» (add, edit, stop); picking one in the warning dialog fills the text, which stays free to edit, and «نص حر» stays. A warning copies the text, so a template change never alters a warning given. No deduction, HR writes, no counter on the paper (س2–س4 أ).
3. **HR communication center**:
   - Message types: congratulation, condolence, alert, warning, PDF.
   - Recipient: manager or employee.
   - Channels: email, wa.me button, in-app to manager.
   - Every message logged on the employee file.
   - Group send: HR filters employees (by site, manager or type) → the system shows their WhatsApp numbers and the message text, with copy buttons, for pasting into a WhatsApp broadcast list. It can also open each chat in turn (one wa.me per employee, HR presses send). No unofficial bulk-sending tools.
   - **Status (2026-12-07):** built on `feature/hr-messages`: the employee's «الرسائل» tab (HR writes a congratulation, condolence, alert, warning or general message, «{الاسم}» becomes the name; it is logged on the file and its wa.me chat opens; the CEO reads the log) and the «الرسائل الجماعية» page (filter by type or site, pick, write once; one logged message per employee with a number, then a wa.me button per person and copy buttons for the numbers and the text). Not built yet, open questions: email (the employee record has no email field), in-app to the manager, the PDF message type and the manager filter. Permissions `message.view` / `message.send`. `plans/release-3-questions.md`.
   - **Payslips on WhatsApp (owner, 2026-12-16; branch `feature/payslip-messages`):** from «الرسائل الجماعية», HR (message.send and payroll.view, all scope) picks an approved period; each of its employees gets a logged message (kind `payslip`) with their own payslip rows (the PDF's labels, non-zero rows), totals and net, opened through wa.me. Open periods are not offered; an employee with no mobile or an overridden net (the rows no longer add up, as the PDF refuses) is skipped and named. Email waits: the employee has no email field and no company mail account is set.
   - **Payslips by email (owner, 2026-12-16; branch `feature/payslip-email`):** the employee gets an optional email HR types. In the same dialog HR picks «إيميل»: each employee of the approved period with an email gets their issued payslip PDF attached (a payslip of the current snapshot not issued yet is issued then, a serial each), sent from the `maintenance` queue through Google SMTP (the owner sets the app password on the server). Each email is logged on the file as queued, then sent or failed (a failed PDF or three failed sends); HR needs message.send, payroll.view and hr_forms.generate at all scope. No email, or an overridden net, is skipped and named.
4. **Date-reminder engine**:
   - Lead time configurable per date type: contract end 30 days, probation end 14 days, ID/licence/permit expiry 30 days, document deadline from the job offer, return from leave, insurance forms, note reminders.
   - Shown on the HR dashboard, as a notification and by email.
5. **Custody register**: mobile line, devices, etc. Clearance is blocked until every item is returned.
   - **Status (2026-12-07):** built on `feature/custody-register`: the employee's «العهدة» tab (HR hands, returns, corrects and removes items; the CEO reads; a return is allowed after the employee left), the `custody.view` / `custody.manage` permissions, and the «استلام خط موبايل» PDF for a mobile line. Open questions: `plans/release-3-questions.md`.
   - **Owner answers (2026-12-09):** no leaving (termination) date while any item is held, which also covers the offboarding «تسجيل تاريخ انتهاء الخدمة» button; HR keeps the kinds list in Settings «أنواع العهد» (add, rename, stop; a kind in use is never deleted). One receipt per page, and the site manager sees no custody.
   - **Owner change (2026-12-14):** custody is things only (a mobile line, a phone, a laptop and the like). There is no cash custody «عهدة مالية» and no amount; the seven other built-in kinds stay, and HR adds or stops kinds as before (stopping, not deleting).
6. **Onboarding**: job offer → documents checklist → 90-day probation review.
   - **Status (2026-12-07):** built on `feature/onboarding`: the employee's «التعيين» tab with the «خطاب قبول توظيف» PDF (for an employee HR adds before they start: name, address, salary + raise on the hire date and the start date from the record; HR types the job title and the reply deadline) and the probation review (ends on hire date + `probation_days`; HR records confirmed, extended to a date, or ended; the CEO reads). The documents checklist is the documents tab's existing missing-kinds line. Permissions `probation.view` / `probation.decide`. Open questions: `plans/release-3-questions.md`.
   - **Owner answers (2026-12-09):** a «المرشحين» page (`/candidates`, `candidate.view` / `candidate.manage`, HR manages, the CEO reads): name, gender, mobile, address, job, the salary HR types, start date, reply-by, status offered / accepted / declined / hired. The «خطاب قبول توظيف» prints from the candidate (nothing typed on the paper); «تعيين» opens the new-employee form filled from the candidate (router state, never the URL) and links the employee, after which the offer is kept as it was. An «إنهاء التعيين» probation decision opens the offboarding case (termination, last day = decision date) unless one exists. The probation-end reminder stays on the first 90 days (س4 أ, to re-explain to the owner); HR records the decision (س5 أ).
7. **Offboarding**: resignation/termination → clearance → final settlement → experience certificate.
   - **Status (2026-12-07):** built on `feature/offboarding`: the employee's «إنهاء الخدمة» tab, one case per employee (resignation, termination by the company, contract end; submitted on, last day). Its summary lists custody still held, open leave requests and an advance balance after the last day, the service length and the suggested bonus (half a month per full year on the last salary + raise; whole years only, client question 15 open). The clearance is refused while custody is held; «تسجيل تاريخ انتهاء الخدمة» saves the last day through the employee's own update (its open-items checks apply). PDFs «إستقالة», «شهادة إخلاء طرف» (after the clearance) and «مكافأة نهاية الخدمة» (after HR settles the figure); the experience certificate stays on the documents tab. Permissions `offboarding.view` / `offboarding.manage`. Open questions: `plans/release-3-questions.md`.
   - **Owner answers (2026-12-09):** the suggested bonus counts part years by days: half a month × (full years + days after the last full year ÷ 365), and the PDF prints that working; HR still edits the figure (the client's paper counts whole years: HR sheet rows 3, 4, 8 ⚑). The summary lists the custody items still held (things only: no cash custody, owner 2026-12-14). The termination date waits for every custody item (custody branch). «آخر أجر شامل» stays salary + raise in force on the last day, and a day laborer gets no suggestion, until HR answers (sheet rows 4, 5).
   - **HR answers + owner (2026-12-13):** the suggested bonus counts **full years only** (replaces the part-years-by-days answer above): half a month × full years × the last total wage (salary + raise in force on the last day: insured basic + incentives, or the whole salary of an uninsured employee; never the net). Day laborers get no bonus. The final settlement is the bonus minus any advance balance still owed (owner; HR to confirm the wording).
8. **Attendance sign-off upload**: the scanned paper sign-off of an attendance period, stored with the employee's documents.
   - **Status (2026-12-07):** built on `feature/signoff-scan`: a new document kind «كشف حضور موقّع» (`attendance_signoff`) on the documents tab, uploaded like any document with its period's first day (`employee_documents.period_start`, required for this kind only, not in the future); it stays out of the missing-documents checklist. Open questions: `plans/release-3-questions.md`.

### Release 4 — end of Month 4: Talent, reports, hardening
1. **Recruitment (lite)**: jobs, pipeline Applied → Hired, interviews.
   - **Built** (branch `feature/recruitment`, 2026-12-15, design `docs/superpowers/specs/2026-12-15-recruitment-design.md`): jobs (type, site, openings, closed by HR), stages applied → interview → offered → accepted → hired with rejected / declined and a reason, interviews, one CV per candidate; permissions unchanged (`candidate.view` / `candidate.manage`).
2. **Performance (lite)**: manager rates employees per cycle.
   - **Built** (branch `feature/performance`, 2026-12-15, design `docs/superpowers/specs/2026-12-15-performance-design.md`): half-year cycles HR opens and closes; HR's criteria scored 1–5, averaged; the site manager rates the engineers and permanent workers they reach and submits to HR, who approves or returns with a reason; HR rates anyone and edits any review (an approved one with a reason); day laborers are not rated; no effect on pay; permissions `performance.view.all` (HR, CEO, developer), `performance.manage.all` (HR, developer), `performance.rate.own` (site manager).
3. **Training (lite)**: courses, enrolment, completion.
   - **Built** (branch `feature/training`, 2026-12-15, design `docs/superpowers/specs/2026-12-15-training-design.md`): courses (title, provider or internal, dates, location); HR enrols any employee not archived, day laborers too; result enrolled / completed / absent from the course start, with an optional certificate (PDF or image) for a completed one; a course anyone completed is never deleted; a read-only «التدريب» tab on the employee; permissions `training.view.all` (HR, CEO, developer), `training.manage.all` (HR, developer).
4. **Assets**: extends the custody register with categories and statuses.
   - **Built** (branch `feature/assets`, 2026-12-16, design `docs/superpowers/specs/2026-12-16-assets-design.md`): no warehouse register (owner); each custody item takes a status: with the employee, in repair (still on the employee), returned, lost or damaged, retired (the last two need HR's reason and no longer hold back the clearance; no deduction, no price); page «العهد» (`/assets`) lists every item across employees with kind, status and search filters and counts by status, and a «تسليم عهدة» button that picks the employee (other actions on the employee's tab); permissions unchanged (`custody.view` / `custody.manage`).
5. **Reports + CEO dashboard**: headcount, attendance, leave, payroll, turnover, **site labor cost** (from ملخص المواقع), Excel/PDF export.
   - **Site labor cost: built** (branch `feature/site-labor-cost`, 2026-12-15): page «ملخص المواقع» (`/site-cost`, `site_cost.view.all`: HR, CEO, developer), API `/api/v1/site-cost` and Excel export (summary + sites × people). PDF export (summary + people per site, `pdf` queue): branch `feature/site-labor-cost-pdf`, 2026-12-15.
   - **Reports «التقارير»: built** (branch `feature/reports`, 2026-12-16, design `docs/superpowers/specs/2026-12-16-hr-reports-design.md`): `/reports`, `report.view.all` (HR, CEO, developer); headcount, attendance totals, leave taken and balances, payroll (estimate for open periods) and turnover counts for a month-to-month range of up to 12 months, filtered by type and work site; one Excel per report. PDF export comes later.
   - **CEO dashboard: built** (branch `feature/ceo-dashboard`, 2026-12-15, design `docs/superpowers/specs/2026-12-15-ceo-dashboard-design.md`): `/dashboard`, `dashboard.view.all` (CEO, developer), headcount, payroll and site cost against the month before (open periods as an estimate), top sites, today and what waits for the CEO, with a site filter. Since 2026-12-24 (owner) it also shows «العمالة والفلوس» (people, net, paid and advances per group against the month before), and the CEO has their own shorter menu.
6. **API documentation** for the future CRM integration.
7. **UAT, final Excel-parity sign-off, handover** (last 2 weeks).

## Risks / to tell the client
- ⚠️ **Backups are manual and not configured.** The client must confirm before we automate them.
  Employee document files live in `backend/storage/app/private`: copy that folder with every DB dump. Replaced and deleted files are never purged, so it only grows.
  Generated PDFs and signature images also live in `backend/storage/app/private` and must be copied with every database dump.
- **Tight scope for 2 devs.** The talent modules ship as lite versions in Month 4. If anything slips, they move first, never payroll.
- **We need from the client:** remote access (VPN/SSH) to the on-prem server, plus an SMTP mailbox on the company domain. Without remote access, each release needs a site visit.
- **Rates:** the site-dependent hourly rate is unconfirmed. The rate table supports both a fixed and a per-site rate.
- **Excel history** is not imported (owner, 2026-12-05, R29); the October 2026 fixtures carry the known Excel errors, flagged in the difference report, not corrected.

## Verification (per release)
- **Release 2 parity:** the October 2026 regression test compares with the Excel totals (no historical migration, so no re-run from migrated data, owner 2026-12-05): engineers net 315,451, day laborers net 391,948. Every difference must trace to a documented Excel error.
- **Role matrix test:** each of Developer / CEO / HR / Manager sees and can do only what its permissions allow. A manager sees only their own employees.
- **Audit log:** every create/update/delete and approval shows an entry. Errors appear on the error screen.
- **PDFs:** each of the 11 templates renders correctly in Arabic and matches the client's Word layout.
- **Reminders:** create test dates → alert fires at the configured lead time.
- **Deployment:** `docker compose up` on a clean Linux VM reproduces production before each release.

## Client revision 1 (received 2026-10-31)
Source: `hr-module-edits.pdf`, the client's 23-item Arabic list (2 pages), sent after using the Release 1c build. **Status: draft.** No item has been confirmed with the owner yet, so nothing below changes a settled decision until the owner answers `docs/client-questions.md` § Client revision 1. The PDF is not committed: keep client documents out of the repo.

Status is verified against `main` at `7be93b9` (PR #3 merged) by reading the code. No gate was run for this review. **Status key:** ✅ done, 🟡 partial, 🔁 built but must change, ❌ not built, ❓ needs a decision first.

### Gap analysis
| # | Client asks (paraphrased) | Status | What the code does today | Affects |
|---|---|---|---|---|
| 1 | The period table (جدول الفترة) is too complicated | 🔁 ❓ | Period grid: employees × days, and a click opens the single-day editor (`frontend/src/pages/attendance.tsx:82`). It has no selection and no bulk action. The client gives no detail on what is hard. | Attendance |
| 2 | Edit shared fields of several employees at once | ❌ ❓ | `PATCH employees/{id}` edits one employee. There is no bulk endpoint or bulk UI. | Employees |
| 3 | Upload document copies as image or PDF | ✅ | HR uploads, views, replaces, edits and deletes files from the Documents tab (PDF/JPG/PNG/WEBP, 10 MB, photos shrunk); managers see the list only; the received date was removed (owner, 2026-11-03). Spec: `docs/superpowers/specs/2026-11-03-employee-documents-design.md`. | Employees |
| 4 | Show HR notes in the outer table, full text on hover | ✅ | Settled by Q6 (2026-11-03). The list returns `hr_notes` only to `employee.view.all` viewers (`EmployeeService::summary`); the employee list shows a notes column (from md; under the name on phones) only when the response carries notes, one line with the whole note on hover and on tap or Enter, which never opens the employee (`NoteCell`, `frontend/src/pages/employees.tsx`). Tests: `ManagerScopeTest` (a site manager gets no notes), `EmployeesApiTest::test_the_ceo_receives_hr_notes_in_the_list_and_the_profile`. The reminder date is still not built. | Employees |
| 5 | The system is still slow | ❓ | PR #2 (perf architecture) is merged. No measurement exists from the client's server. The known slow path is the import: about 8 queries per changed cell (`AttendanceImport.php:165`). | Foundation |
| 6 | Move between rows with ↑/↓ and make the current row obvious | 🟡 | The day sheet already moves a cursor row with ↑/↓ and J/K and draws a ring on it (`attendance-sheet.tsx:40,263`, `attendance-sheet-rows.tsx:163`). The period grid has no row cursor. The client may mean the grid, or find the ring too faint. | Attendance |
| 7 | A way to record arrival and leaving times | 🟡 ❓ | Office: in and out times. Permanent workers: scheduled and actual times. Engineers: optional times, used in no calculation. Day laborers: no times (`Attendance/Domain/DayRules.php:16-18`). The day sheet edits the office in and out times inline on every row (owner, 2026-12-20). | Attendance |
| 8 | Lateness computed automatically | 🟡 🔁 | Computed for office (grace applied) and permanent workers (`DayRules::officeLateMinutes`, `workerMinutes`). Engineers and day laborers type late minutes, an owner decision in the 1c spec ("typed as in the Excel"). | Attendance, calculations.md |
| 9 | Default the site to the last one entered; the user can change it | 🟡 | `last_site_id` is the latest work site in the 7 days before the date (`AttendanceGrid.php:169`). The day sheet's "present" action uses it; the day editor does not prefill it. | Attendance |
| 10 | Excel attendance per site: auto-fill, HR reviews, and an alert listing what is missing with a count | ✅ | The per-type template (per group and period, keyed by employee code, one site or day type per cell, G1–G9) stays. The per-site file is built (download, preview, confirm and HR's screen, 2026-11-13; rules: owner, 2026-11-12; see Site workbook below): HR downloads an **empty** site workbook for one site and up to 31 days, the site manager fills it by name, HR previews (changes, late and overtime minutes, advances, new laborers, errors) and confirms. No auto-fill: the owner chose an empty file. Neither file lists missing days; the 21:00 alert counts them. The layout is the owner's approved sample; the client's own site sheets (for example the Sheraton sheet HR keeps) were not analysed. | Attendance |
| 11 | Every input restricted to its format, for example phone = 11 digits starting 01… | 🟡 | Phone done per Q8: `^01[0125]\d{8}$`, text, shared by the API and the master import (`EmployeeRules::MOBILE`), with an Arabic and English message; the form uses a numeric keypad, Arabic digits become ASCII, 11 characters at most. ⚠️ Before deploying, list the stored phones that fail the rule on a database copy: the edit form sends every field, so an employee with such a phone cannot be saved until it is fixed. Other free-text fields (insurance no., bank account) still have no format rule: R6 named only the phone. | Employees, all forms |
| 12 | The manager also has attendance | ✅ | Built 2026-11-12 (Q4): HR or the Developer makes an employee a site manager from the employee's page, which creates or links the account (`employees.user_id`, one live employee per account). HR records their attendance like anyone else's; they never reach their own record. Spec: `docs/superpowers/specs/2026-11-12-site-manager-accounts-design.md`. | Identity, Employees |
| 13 | An "all employees in the system" option | ❓ | Every attendance view is per employee type, because periods differ per type. Where "all" is wanted (sheet, grid, filter, bulk edit) is not stated. | Attendance |
| 14 | Quick entry by employee name instead of number | 🔁 | `parseBatch` writes only for ID batches; a name search only selects, by design (`frontend/src/lib/day-sheet.ts:22`, "it must never write"). | Attendance |
| 15 | Mark a selection present, enter one arrival time, take late people out and give them their own time | 🟡 | Bulk "present" exists; office in-time is per row. There is no batch time dialog and no "remove the late ones" list. | Attendance |
| 16 | An area (منطقة) above sites, used as a filter and defaulted from the last site | ❌ | Sites have no area or grouping (`2026_10_17_000001_create_sites_tables.php`). | Sites |
| 17 | Rename manager to team lead (مسؤول التيم); simple, fast phone screens; research voice entry | ❌ | **Name settled 2026-11-04 (Q1): site manager (مدير الموقع), not team lead.** Managers have no attendance permission yet; the manager mobile screen is listed above as a later item. Permissions are checked by name, so a rename is a label and locale change, not a role-slug change. Voice entry needs a research spike. | Site-manager workspace |
| 18 | In the period table, select several employees and several days and enter attendance together | ❌ | `POST attendance/days/bulk` takes one `date` per call (`AttendanceController::bulk`, `AttendanceDays::BULK_FORMAT`). The grid has no selection. | Attendance |
| 19 | Drop the employee number or make it a hidden key; number employees 1…N, CEO = 0 | ✅ ❓ | **Owner answered 2026-11-03 (R5):** the ID stays visible and HR edits it. `PATCH employees/{id}/code` (permission `employee.edit_code.all`, HR and Developer; an `.own` grant is refused) takes any number from 0 up to the highest ID ever issued (422 `code_above_highest` above it); an ID a live employee holds is refused (409 `code_taken`, naming them) unless HR swaps the two, in one transaction against the now deferrable `employees_code_unique`. **Numbers are never reissued (owner, 2026-11-03):** new employees get the highest ID ever issued + 1 from `employee_code_counter`, so renumbering the top employee down does not free their number, and a deleted employee's ID is not reused. The attendance import refuses a row whose ID now names someone else (`code_name_mismatch`); editing an employee's Arabic name after a download refuses that employee's rows in the old template too (download a fresh one). **Default pending the owner:** everyone is not renumbered at once. | Employees, Attendance |
| 20 | The manager enters day laborers only | 🔁 ❓ | The current rule (CLAUDE.md) is that a manager acts for all of their own employees, every type. | Identity/RBAC, Site-manager workspace |
| 21 | The manager enters the day laborers' hourly rate | 🔁 ❓ | Conflicts with ADR 0002: a day laborer has an effective-dated **daily** wage, set by HR through a pay change. Hourly pay and manager-set pay both change the payroll model. | Employees, Sites & rates, Payroll |
| 22 | Pay closes every 15 days for some people and every 30 for others | 🟡 ❓ | Today the period follows the type: day laborers 1–15/16–end, everyone else monthly. Payroll is not built. Is the cycle per type (as today) or per employee? | Payroll |
| 23 | When pay closes, who receives the details, and what details? | ❓ | Not built and not specified; the client asks this too. | Payroll, Communication |

### What this changes in earlier decisions
- **Attendance entry (1c) "HR alone records attendance"**: items 17, 20 and 21 bring the manager screen forward and narrow it to day laborers. The "today only" rule recorded above still stands until the owner says otherwise.
- **"A name must never write" in the day sheet**: item 14 asks to write by name. This needs a rule for ambiguous names (two employees match) before it is built.
- **Lateness typed for engineers and day laborers**: item 8 may reverse this. Automatic lateness for them needs scheduled times per type (settings) and a multiplier review in `docs/calculations.md`.
- **ADR 0002 (daily wage on the worker, set by HR)**: item 21 may require an hourly rate, and lets a manager set pay. If confirmed, write a new ADR. Do not edit 0002.
- **Employee ID**: settled 2026-11-03 (R5): `code` stays visible and HR may edit or swap it one employee at a time, to any free number from 0 up to the highest issued. Numbers are never reissued: a new hire gets the highest ever issued + 1. An attendance template downloaded before a change of ID or Arabic name is refused row by row for that employee (`code_name_mismatch`; download a fresh one); paper references and old Excel files keep the old number. Not renumbering everyone is a default until the owner says otherwise.
- **Managers are accounts, not employees**: settled 2026-11-03 (Q4), built 2026-11-12: a site manager's account may be linked to their employee record. Spec: `docs/superpowers/specs/2026-11-12-site-manager-accounts-design.md`.

## Owner decisions of 2026-11-03
**Status: decided** by the owner, answering eight questions. They settle the rows above that they name; the follow-up questions are R18–R29 in `docs/client-questions.md`. The table above was checked at `7be93b9`. Only the rows this section names were re-checked at `5604078` (PR #10 merged). The others may be out of date after PRs #6–#10, and no gate was run.

### Decisions and what they change
| # | Decision | Code at `5604078` | Change needed | Module |
|---|---|---|---|---|
| Q1 (items 17) | **Site manager / مدير الموقع** is the domain and UI term (owner, 2026-11-04; it replaces Team lead / مسؤول التيم, chosen 2026-11-03). One per site (owner, 2026-11-19, Q19; ADR 0004 amended); a manager may cover several sites. Keep the `manager` slug, assignments and permissions. | Renamed in #18 (`9ce8ad2`): the role's display name (its migration), `site.managers`, `perm.site.assign_manager` and the sites' validation attribute. Kept on purpose, because they also name an engineer's or an office worker's manager: `employee.tab.manager`, `manager.*` and the audit entity `employee_manager_assignments`. | None. `CONTEXT.md` done. | Foundation (locales), Site-manager workspace |
| Q2 (item 19) | Employee ID stays visible; **0 is the CEO's**; never reused; UUID stays the key; name search is the normal way to select. | Allocator in `EmployeeService::create` locks `employees` (`SHARE ROW EXCLUSIVE`) and takes `greatest(employee_code_counter.last_issued, max(code)) + 1`, so a deleted or renumbered-down code is never reissued; `employees_code_unique` (deferrable) backs it. **0 is not reserved**: `changeCode` accepts any free number from 0. | Done (2026-11-06, R23): 0 marks the CEO, with no separate flag; `changeCode` gives it only while no one holds it and refuses any swap onto or off it (`errors.code_zero_ceo`). Make sure the counter table always has exactly its one row. If it were empty, numbering would restart at 1: the unique index refuses any code a live or soft-deleted employee holds, but a code whose row was hard-deleted could be issued again. | Employees |
| Q3 (item 21) | Workday **09:00–16:00** for the three field types, set by HR in Settings (R19, 2026-11-04; was 08:00–16:00 on 2026-11-03); ADR 0002 daily wage stands; no hourly pay; HR owns wages; site managers never set or see wages. Partial-day pay is open (R25). | The shared field shift `worker_shift_end` became **17:00** in `2026_11_02_000001_set_field_shift_end.php`, for engineers, permanent workers and day laborers alike. Site managers (`.own` scope) get no pay fields from `EmployeeService::show` (`$full` false). | R19 answered 2026-11-04: the field shift is **09:00–16:00** for the three field types, set by HR in Settings at rollout (no migration; never edit the 2026-11-02 one). No wage access for site managers is already true; keep a test for it. | Settings, Attendance |
| Q4 (item 12) | A site manager can be an employee and an account holder; optional account-to-employee link; HR records and reviews their attendance; permissions and pay stay separate. | No link between `users` and `employees`. | Done (2026-11-12): `employees.user_id`, nullable, one live employee per account, set only by HR or the Developer from the employee's page (see Site manager accounts below; spec `docs/superpowers/specs/2026-11-12-site-manager-accounts-design.md`). Attendance needs no change: the site manager is an ordinary employee row. | Employees, Identity |
| Q5 (item 22) | Pay cycles **by type**, no per-person setting: day laborers 1–15 / 16–end; others keep their monthly cycles. | `Attendance/Domain/Period` has these periods per type. | None now. Verify each monthly cutoff before payroll (R26). | Payroll |
| Q6 (item 4) | HR notes in the employee list, **HR and CEO only**, preview with full text on hover or tap; enforced on the server. | `hr_notes` is outside `EmployeeService::MANAGER_FIELDS` (the only fields an own-scope caller receives, 2026-11-19), and not a list column. | Add it to the list response for `.all` viewers only, plus a test that a site manager's list and detail responses contain no notes. | Employees |
| Q7 (item 14) | Search by name → explicit pick → add to batch → apply to save. Show ID and site for duplicates. No auto-save, even for one match. | `parseBatch` (`frontend/src/lib/day-sheet.ts`) writes ID batches only; names only select. | A name picker that adds to the batch. The "a name never writes on its own" rule stays. | Attendance |
| Q8 (item 11) | Egyptian mobile only, `^01[0125]\d{8}$`, stored as text. | `phone` accepts any string (`'nullable', 'string'`, `EmployeeRules.php:54`); the master import keeps it as text (`MasterDataImport::TEXT`). | **First** list the stored phones that fail the pattern, on a copy of the production database. Then enforce the rule in `EmployeeRules` and the form. WhatsApp normalising (`+20…`) is separate, in Release 3. | Employees |

### Lateness deduction (`docs/calculations.md` §0a)
- **Rule:** a 15-minute grace a day, then chargeable minutes × wage ÷ divisor × the **type's** multiplier: office 1, engineers 1.5, permanent workers 2, day laborers 2 (2026-11-06, R27; it replaces the per-employee multiplier decided 2026-11-03). Divisors: 14,400 for monthly staff, 480 for day laborers. The wage is the one in force in the system. No EGP-per-minute amount is imported.
- **Evidence (`معاملات_خصم_التأخير_لكلود.xlsx`, given 2026-11-03; reference only, not committed, because it names employees):**
  - 306 rows: 274 extracted, 32 need review.
  - Office: 27 rows, all ×1.
  - Monthly site staff: 27 rows, 25 extracted (6 at ×1.5, 19 at ×2), 2 to match. Re-checked 2026-11-06 against the workbook's formulas: every ×1.5 is an engineer-template sheet and every ×2 a worker-template sheet, so the value follows the type.
  - Day laborers: 252 rows, 222 at ×2 (divisor 480), 30 to match.
  - 4 names appear twice. Rows are source records, not unique employees. Each is matched to an Employee ID by HR before use; a blank multiplier means unresolved, not 0.
- **Conflicts with the earlier spec:**
  - Multipliers stay per type, as in `CLAUDE.md` and `excel-system-analysis.md` item 13 (2026-11-06). The per-employee rule of 2026-11-03 is withdrawn.
  - The field types had no grace; now every type has one.
  - Both can move the October fixtures (engineers 315,451; day laborers 391,948). Explain every difference in the Excel-difference report, and do not edit a fixture to make a test pass.
- **Where the multiplier lives:** the existing per-type settings (`lateness_multiplier_office`, `_engineer`, `_permanent_worker`, `_day_laborer`; seeded 1, 1.5, 2, 2). No field on the employee, and no matching of the multipliers workbook to employee codes.
- Absence, early leave and overtime keep their own rules. The absence formula is verified for office staff only (R21).

### Other decisions recorded
- **Roles:** HR administers the system, manages employee records, rates and site assignments, and reviews and corrects attendance. Site managers record attendance and absences for their site teams and never see wages. HR and the General Manager review and approve Releases 1–2.
  - "HR handles accounts": decided by R22 (owner, 2026-11-08). HR creates accounts and sets passwords for HR and site-manager accounts, not for the Developer or the CEO.
  - ⚠️ "General Manager" may or may not be the CEO, and the CEO's account already sees every employee's current pay: R28.
- **Advances:** the approval is on paper; the system records the request and prints it. Approval, disbursement (the advance amount on a day, or a ledger entry) and repayment (installments) stay separate records. ⚠️ This changes Release 3 item 1, which listed "advance" as an in-app request type.
- **Forms:** the existing Word and PDF forms print as PDFs in their planned release. Releases 1–2 come first: employees and sites, attendance and leave, then payroll, fingerprint import, advances and payslips.
- **Migration:** there is no historical migration (owner, 2026-12-05, R29). Go-live is the Release 2 deployment; Release 2 item 8 (the historical payroll archive) is closed and the parity check is the October regression test. Opening advance balances are entered by HR as a manual advance on the go-live date, and leave already taken before go-live is recorded by HR as leave days.
- **Transport:** separate from the wage. Fares and site allowances are never part of the lateness wage basis (§0a). The fare's dependence on residence, actual site and override stays as in `calculations.md` §4.
- **Transport fare (2026-11-05, option C, replaces option A):** HR sets every fare (the residence × site default, plus per-worker overrides) from the team transport page, per team lead, and fills a missing residence there, engineers included; with `site.manage` a residence not yet in the list is added from the same dialog (owner, 2026-11-08). The team lead reads their own team's fares and never sets fares or sees wages. Engineers get a fare only by override; a day laborer with no fare gets 0. Spec: `docs/superpowers/specs/2026-11-05-team-lead-fares-design.md`.
- **Fare change request (owner, 2026-11-19):** a site manager still never sets a fare, but asks HR for one per employee and site from «مواصلات الموقع» (`/team-fares`, `fare.request.own`): the amount and a required reason. One pending request per employee and site; the fare in force holds until HR approves. HR approves the amount asked or a revised one from a date it picks (today by default), written as an employee override through `saveOverride` (locked periods refused), or rejects it with a required reason. Approval is refused when a later override for that employee and site exists, naming its date (Youssef, 2026-11-19). The manager reads each request's outcome and hears of each decision; notifications carry no amount.
- **Fare change requests stopped (owner, 2026-12-15):** HR alone sets transport fares. A site manager loses «مواصلات الموقع», `fare.request.own` and the team-fares read; HR's «طلبات المواصلات» screen goes too. Migration `2026_12_15_000000` refuses every request still pending with a fixed reason (audited) and deletes the permission. A site manager's only request left on pay is proposing a day laborer's daily wage.

### Site manager's day: owner decisions of 2026-11-05 (PR #22 review)
- **Open day:** a field day (engineer, permanent worker, day laborer) with an arrival and no departure; office never. The site manager records no later day for that person until it is completed. Past the yesterday window they may still add the departure only, until the period is locked; the arrival and the status stay. Audited, and HR can correct it.
- **Proposed wage:** approved as built. The site manager types a proposed number and never sees a stored wage; HR sets the wage on approval. Exception (owner, 2026-11-19): a site manager proposes a daily wage for a new day laborer they add, or a new daily wage for a day laborer they reach (Youssef, 2026-11-19, #79), and sees that proposal's outcome only when they open it (the wage HR approved, or HR's required reason for refusing); their list of proposals carries no figure (Youssef, 2026-11-19). The new laborer's gender is entered with them and stays required.
- **Refused laborer:** HR's refusal ends the laborer that day (an earlier end HR already set stays) and takes them off every crew from that day and off any earlier day with nothing recorded, so the yesterday window adds no new day; one audited transaction. Days already recorded stay for HR to decide (pay a wage for those days, or cancel them); nothing is deleted automatically.
- **Crew:** a one-day add, move or removal is approved as built; the home site stays HR's. The search takes the exact code or the full name and returns at most one laborer.
- **Notifications:** at once for a proposed wage and for a departure entered after the window (an edit to a past day); crew changes and open days as counts in the 21:00 alert (`attendance:alert-missing`), never as separate notifications.

### HR's site filter across attendance: owner decisions of 2026-11-08

- **The filter** shows on the day sheet and the period grid, for every group, to a user holding all-scope attendance (`attendance.view.all`). The day sheet also offers «بدون موقع» for rows with no site.
- **Office staff get a dated site that HR sets**, stored like a worker's home site. It only lists them at the site in this filter: no site manager reach, no pay, no fare, no site costing. Engineers cannot hold one.
- **Where an employee is on a date** (each sheet row's `site_id`): the day's stored work site; else, for workers and office staff, their site on the date; else, for every type, their last site (office staff have none); else none. A day laborer taken off every crew for the date has no site that day, whatever their last site.
- **All on the day sheet** lists every type, each read in its own period, for reading only: Details on each row, quick recording stays inside a single group. Its day strip is the engineers' window and shows no missing count, since a count per date across different pay periods would be wrong.
- **All on the period grid now includes office staff.** With a site, it lists who has a stored day there in the period, plus the office staff at that site on the period's last day.
- **A row with no site** offers «تحديد الموقع» to a holder of `employee.assign_site`, for office staff and workers. Engineers have no such button.

### Payroll engines: owner decisions of 2026-11-09
Answers before Release 2 item 2. Formulas: `docs/calculations.md`; spec: `docs/superpowers/specs/2026-11-09-payroll-engines-design.md`.
- **Review findings first:** M1 (dated changes accepted inside a locked period; a type change not starting at a period boundary) and M2 (a pay change drops insured basic, raise and shift override) from `docs/reviews/2026-11-08-release-1-review.md` are fixed in their own PR before any engine code, because payroll reads those records. The other findings stay debt.
- **Insurance and tax (question 11):** typed by HR per employee per period (employee share, company share, income tax); blank = 0; nothing carries over. *(Owner, 2026-12-23: the employee share is now a fixed monthly amount, per employee type or in the employee's own pay, `docs/calculations.md` §5.)*
- **Rounding (question 12):** none, the net included; paid as computed, shown to 2 decimals.
- **Excel-difference report (question 13):** one Arabic document for October 2026, generated from the October regression test; each line names the employee label, the amount and the Excel error number or decision behind it. The client signs it once before go-live. No comparison screen.
- **Midnight (question 14):** lateness does not wrap around midnight.
- **Overtime start (question 20):** after the shift end, not after 8 h worked. Permanent workers' OT = actual out − scheduled out; engineers' and day laborers' OT stay the minutes HR approves, with the hint from the shift end.
- **Absence (R21):** غ days deduct days × salary ÷ 30 for every monthly type; a day laborer earns no wage that day.
- **Early departure / half day (R25):** no automatic deduction for any field type; payroll flags the minutes and HR deducts by hand with a reason.
- **Engineers' transport:** the per-worker fare override, in full, on every day worked at a work site; none without an override.
- **Wage approval in a locked period (owner, 2026-11-11):** HR's approval of a site manager's proposed wage (`DayCrew::decide`) writes the daily wage from the hire date (else the proposal's date) even when that date falls in a locked attendance period, although M1 refuses other dated changes there. Accepted as built: no lock check, no code change (`docs/client-questions.md` question 21). A wage change for an existing day laborer (#79, 2026-11-19) is not covered by this exception: it goes through HR's pay-change path from the date HR picks, which refuses a locked period, and is refused before a later pay row, naming the last later date (Youssef, 2026-11-22; #79's assumptions accepted the same day).

### Hidden archived employees: owner decisions of 2026-11-11
An archived employee (termination date before today in Cairo) has left the company. Spec: `docs/superpowers/specs/2026-11-11-hide-archived-employees-design.md`.
- **Attendance:** hidden by default from every attendance screen, for every role. HR (`attendance.edit.all`) has one switch on the period grid, «إظهار من تركوا العمل» (`with_archived=1`), off by default, to finish and lock their last days. Recorded days are never deleted; the lock, its missing list and the import still include them.
- **Who reaches them:** only all-scope viewers (`employee.view.all`), through the Archive view, on a read-only page (data, attendance, leave, document download) with an «مؤرشف» banner. Its only actions are Reactivate and correcting the termination date or reason. A site manager sees neither the Archive switch nor any archived employee.
- **Open items:** a termination date is refused while the employee has a pending or escalated leave request or a pending wage proposal (`employee_has_open_items`, 409, which lists them). Whatever slips through stays visible to HR until decided. Advances join it (built 2026-11-28: a balance left after the employee's last pay period is listed as `advance_balance`); custody joins it when built.
- **API by id:** a site manager is refused everything about an archived employee (one rule in `EmployeeReach`). For all-scope users reads are allowed; writes to the archived employee's record are refused (`employee_archived`, 409) except reactivating, correcting the termination date or reason, attendance days up to the termination date, and deleting. Deciding or cancelling a leave request and deciding a wage proposal stay allowed.
- **Reactivating** brings everything back.
- **History:** old notifications and the audit log stay as they are; no new alert counts an archived employee.

### Site manager accounts: owner decisions of 2026-11-12
Builds Q4 (item 12). Spec and API: `docs/superpowers/specs/2026-11-12-site-manager-accounts-design.md`.
- **One step from the employee's page** («تعيين كمدير موقع»): create an account with the site-manager role, named after the employee, or link an existing site-manager account; then set the sites it covers and assign the ticked engineers from one effective date. Any refusal leaves nothing behind. Any employee type may become a site manager, unless archived. One account per employee, one live employee per account.
- **Who:** HR and the Developer (HR holds `user.manage.all` since R22, within its reach). No new permission; `manager_sites` stays undated (ADR 0004).
- **Engineers are only added:** the dialog assigns engineers and never removes one, because an engineer's manager assignment has no end date; an engineer leaves by being assigned another manager from their own page.
- **Read side:** only HR and the Developer see the account on the employee's page; the raw link is never returned. The link grants nothing on pay: the site manager still never sees wages. Exception (owner, 2026-11-19): a site manager proposes a daily wage for a new day laborer they add, or a new daily wage for a day laborer they reach (Youssef, 2026-11-19, #79), and sees that proposal's outcome only when they open it (the wage HR approved, or HR's required reason for refusing); their list of proposals carries no figure (Youssef, 2026-11-19).
- **Own record:** a site manager never reaches their own employee record, on their site day and crew search included. HR records and reviews their attendance, leave and requests like anyone else's.
- **No leave balance for a site manager (owner, 2026-11-19, #74):** a site manager files leave for their engineers and workers and reads each request's status and dates only. The balances list, an employee's balance, the preview's balance, split and remaining, and the approval preview are `leave.view.all` only. Their site day shows no day-type (`leave_code` and `site_id` null) on a day an approved annual, casual or unpaid request wrote, since the split would give the balance back. HR's escalation note to the CEO is not theirs: `decision_reason` reaches them only on a refused or cancelled request (`docs/calculations.md` §7).
- **Archiving deactivates the account:** a termination date saved in the past deactivates the linked account at once, and a nightly job (00:05 Cairo) catches dates that pass later. Clearing the termination date does not reactivate the account; HR reactivates it by hand, after reactivating the employee, or the next nightly run deactivates it again.

### Site workbook: owner decisions of 2026-11-12
Item 10, approved by the owner after a grilling round and four sample files. Rules: `docs/calculations.md` §14 (W1–W17); spec and API: `docs/superpowers/specs/2026-11-12-site-workbook-design.md`.
- **HR downloads and uploads:** a second download and upload beside the per-type template, which stays unchanged. No new site manager permission and no change to the site manager's write window; every row is HR's write (source `imported`).
- **One site and a range per file:** at most 31 days, the attendance month holding today (26th → 25th) by default, one sheet per day.
- **The file comes out empty:** no roster, nothing prefilled; the site manager fills every row.
- **Columns:** الاسم · الحالة · حضور · ص/م · انصراف · ص/م · سلفة · ملاحظات · الرقم القومي · الموبايل · محل الإقامة · الأجر المقترح (the two ص/م columns, owner 2026-11-14: times typed in 12-hour form, a blank ص/م being ص for the arrival and م for the departure; `docs/calculations.md` W8). No ID, type or site column: the file is the site, and «حاضر» means present there.
- **People are chosen by name, never by ID:** the name cell is a dropdown of `name (type) · Employee ID`, this site's own people first, then every other day laborer, permanent worker and engineer, each group sorted by name. Office staff of other sites or of none are not listed. The ID in the text only tells equal names apart and lets the import find the person.
- **Anyone picked is recorded at this site for that date only:** the home site and the engineer's manager assignment never change through the file. Wage, site allowance, fare and site cost follow the day's site, as payroll already does.
- **Already recorded that day at another site: HR chooses** per row in the preview, keep the recorded day or replace it with the file's row. One attendance day per person per date stays the rule. Already recorded at this site: an ordinary change.
- **A typed name not in the list is a new day laborer:** name and 14-digit national ID required; mobile, residence and proposed wage optional. A national ID that already exists resolves to that employee, never a duplicate. Only day laborers can be new.
- **Office staff:** status and times only; an advance is refused.
- **Advance:** stored as the day's advance and deducted in full in the same period, as today; the preview shows each changed row's advance and the backend's total over the rows saved or left unchanged. For this file, this reverses the 2026-10-20 note that times, overtime and advances stay in the app.
- **Late and overtime** come from the times (PR #56 rule). HR's confirm approves the overtime: stored on confirm, no per-day «اعتماد». The preview shows each row's late and overtime minutes.
- **Refused in the preview:** a row in a locked period of that person's type (the range is not tied to a pay period), a date still in the future at upload, times with a leave status, the same person twice on one sheet, an unknown status.
- **Blank rows are ignored:** absence is an explicit غ; times are optional with «حاضر».
- **Pay by site is the site allowance only:** this answers client question 1 with its default; ADR 0002 stands; permanent workers get no site allowance. No payroll formula changes and the October fixtures do not move.
- **Outside Alexandria and transport stay in the app:** no columns for them. No notifications, since the import is HR's own action. Audited as any attendance write.

**Defaults built, told to the owner.** The spec settles what the rules above left open or what the code made different (its section "Differences from the hand-over"). They reopen no rule:
1. **Gender:** a laborer created from the file is male; the preview shows it and HR changes it on the employee's page. Kept by the owner at Gate A (2026-11-12); a gender column (ذكر/أنثى) remains the alternative if asked.
2. **Blank proposed wage:** no wage proposal is made; HR sets the wage on the employee's page.
3. **Before the wage is approved** the laborer's days are in payroll at wage 0 with a `no_wage` flag (fare and a fixed site allowance still pay), as for any proposed laborer today, not left out.
4. **A note on an office row is refused,** like the advance.
5. **One time without the other is refused** (`times_need_both`): an imported day is never open.
6. **The file can write annual, casual and unpaid leave** without a leave request, as HR's per-type template already can.
7. **Every imported day becomes HR's,** so the site manager can no longer edit that day in the app.
8. **The visited site's manager does not see a one-day visitor in their list** (no crew change is written; ADR 0004 amended 2026-11-12).

**Defaults built and approved by the owner at Gate B (2026-11-13).** Rules: `docs/calculations.md` §14 W5, W9, W10, W15.
9. **A day entered by hand that the file repeats is a change:** it becomes imported (new version, audit row), and the preview marks it «نفس القيم؛ يصبح اليوم مستوردًا». Only an imported day the file repeats is unchanged.
10. **The advances total covers the rows saved and the rows left unchanged** (kept conflicts and refused rows excluded), in the preview and the confirm; a re-upload with nothing to save still shows it.
11. **A new laborer's name over 255 characters is refused** (`name_too_long`), as a row error.
12. **A new laborer whose rows are all refused later is still created, with 0 days;** the corrected file, uploaded again, finds them by national ID.
13. **The office refusals use the generic message:** an advance or a note on an office row answers `field_not_allowed` «هذا الحقل لا ينطبق على هذا اليوم.» without naming the field.

**Also built** (they follow from the rules above and reopen none):
14. **Hire date:** a new laborer's rows after today or in a locked day-laborer period are refused first; the hire date is the earliest remaining date, and with no remaining row nobody is created (W5).
15. **The per-site option is HR's only:** the switch shows it only to a user holding `attendance.view.all` and `attendance.edit.all`, since the three routes refuse an own-scope caller.

### HR form PDFs: owner decisions of 2026-11-13
The owner rejected the 13 HR form PDFs merged in PR #61: their layouts did not match the company's forms (`docs/templates/`), and each form worked differently. The rebuild runs in four steps; no step starts before the owner approves the one before.
1. **Scope:** four PDFs: experience certificate, leave request, advance request, overtime request.
2. **The other nine are deleted from the code now** and rebuilt later with their module: late permission, early-leave request, resignation, warning, mobile-line receipt, job offer, end-of-service, mission permit, departure permit. Clearance and the payslip stay unbuilt. Rows already issued for the nine stay in `hr_form_exports` untouched (no migration) and are no longer served.
3. **One flow, as in the CRM:** Generate, then View (in an in-app dialog) and Download PDF. No browser print; the advance's print view goes.
4. **Site manager:** gets the same advance PDF without the salary line.
5. **Places:** the certificate on the employee file (Documents tab); the leave request in the leave dialog; the advance and overtime requests on Attendance requests, the advance also on the site-day row; plus one HR page, «النماذج الصادرة». That page can also issue these four forms: pick the form, the employee and one recorded request (the certificate needs no request); the payslip stays on the payroll page (owner, 2026-11-29).
6. **Serial** stays, small, in the margin. A4 for every form.
7. **Wording:** the company's wording exactly; only obvious spelling is fixed, from a correction table the owner approves.
8. **Logo:** the horizontal STIS logo only on the advance and overtime forms. The certificate keeps the company letterhead; the leave request keeps the text «Smart Technology». Amended by the owner on 2026-11-14: the round "ST" logo of that letterhead is not the company's logo, so the certificate carries the STIS logo and the round logo and its watermark are removed from the letterhead.
9. **Advance and overtime** are designed in the company's framed style; the owner approves each from a rendered image.
10. **An experience certificate may be issued for an archived employee.**

### Changes to the work plan
- **Youssef:**
  - Add R19 (workday) to the attendance contracts. The shift default changes in one new migration, after R19 is answered.
  - The name picker (Q7) replaces order 4's "quick entry by name".
- **Second developer:**
  - WP-B1 gains the phone check on a database copy (Q8), the server-side notes rule (Q6) and the CEO-only 0 (Q2; R23 answered 2026-11-06: 0 is the CEO's alone).
  - The account-to-employee link (Q4): done 2026-11-12 (`docs/superpowers/specs/2026-11-12-site-manager-accounts-design.md`).
- **Third developer (Payroll):** builds §0a with the multiplier per type. R26 and R27 are answered (2026-11-06), R21 and R25 on 2026-11-09.

## Modules, ownership and parallel work
**Status: proposal.** Owner approval needed. Developer names are the current team: **Youssef**, who built Releases 1a–1c, and **the second developer**, who joins now. A third developer may join later.

### Module map
The backend already splits into modules (`backend/app/Modules/*`, layers enforced by `deptrac.layers.yaml`); the map keeps them and adds the missing ones. A module owns its tables, its `/api/v1` routes and its frontend pages.

| Module | Responsibility | Owned code and tables | Exposes to others | Depends on |
|---|---|---|---|---|
| **Foundation** (shared) | Auth, RBAC, audit, settings, notifications, the API envelope, money and time helpers, layout, routing, i18n setup, the form kit | `Identity`, `Audit`, `Settings`, `Notifications`, `app/Support`; `users`, `roles`, `permissions`, `role_permissions`, `audit_log`, `settings`, `notifications`; `routes/api.php`, `frontend/src/App.tsx`, `components/layout/*`, `components/form.tsx`, `components/ui/*`, `lib/*` | `permission:` middleware, `RequestScope`, `Audited`, `BusinessRules`, `Notifier`, `useList`/`useApi`/`useSave` | none |
| **Employees** | Employee record, type and pay history, manager assignment, documents and their files, HR notes, field validation, employee ID policy, bulk edit, master-data import (PR #4) | `Employees`; `employees`, `employee_type_changes`, `employee_pay_changes`, `employee_documents`, `employee_manager_assignments`; `pages/employees.tsx`, `pages/employee-documents.tsx` | `EmployeeRoster`, `EffectiveDated::at` (type, pay, shift on a date), `isManagedBy` | Foundation |
| **Sites & rates** | Sites, leave day-types, areas (new), residences, fares, allowance rules, manager↔site | `Sites`; `sites`, `residences`, `fares`, `employee_fare_overrides`, `site_allowance_rules`, `manager_sites`; `pages/sites.tsx`, Settings tabs for sites, residences and fares | `SiteService`, `FareLookup`, site and area lists | Foundation, Employees (fare overrides) |
| **Attendance (HR)** | Attendance days, period grid, day sheet, Excel template and import, locks, official holidays, missing-day alert | `Attendance`; `attendance_days`, `attendance_locks`, `official_holidays`; `pages/attendance*.tsx`, `pages/holidays.tsx`, `lib/day-sheet.ts` | `effectiveDay`, the period definition (`Domain/Period`), the locked-period read used by payroll | Foundation, Employees, Sites |
| **Site-manager workspace** (new) | The site manager's phone screens: today's entry for their own day laborers, last-site fill, sign-off, day-laborer rate entry if confirmed, voice spike | New frontend pages (`pages/team/*`); `attendance.*.own` permissions in a new migration; no tables of its own (it writes through the Attendance API) | none | Attendance (`.own` scope on the existing endpoints), Employees, Sites |
| **Payroll** (Release 2) | Pay periods and close, engines, advances, insurance and tax fields, payout, payslip | New `Payroll` module and tables | Locked-period results for reports | Attendance (locked days), Employees (pay history), Sites (allowances, fares), Settings |
| **Requests, documents and communication** (Release 3) | Request workflow, 11 PDF forms, messages, reminders, custody, on- and offboarding | New modules | none | Employees, Payroll (for settlement), Foundation |
| **Reports** (Release 4) | Dashboards, site costing, exports | New module | none | Everything above; reads only |

```mermaid
flowchart BT
  F[Foundation<br/>Identity · Audit · Settings · Notifications · Support · layout · i18n]
  E[Employees] --> F
  S[Sites & rates] --> F
  S -->|fare overrides| E
  A[Attendance HR] --> E
  A --> S
  A --> F
  T[Site-manager workspace] -->|.own scope| A
  T --> E
  P[Payroll · Release 2] -->|locked days| A
  P -->|pay history| E
  P -->|allowances, fares| S
  R[Requests · docs · comms · Release 3] --> E
  R --> P
  X[Reports · Release 4] -.reads.-> P
  X -.reads.-> A
```

### Shared files and their single owner
These files cause most merge conflicts. Only the owner merges a change to them; anyone else edits them only in a small PR the owner reviews.

| Shared area | Owner | Rule |
|---|---|---|
| `routes/api.php` | Youssef | Each module adds its routes in its own `Route::prefix(...)` block; don't reorder other blocks. Splitting the file per module is a separate Foundation PR, made only if conflicts keep happening. |
| `frontend/src/App.tsx`, `components/layout/AppLayout.tsx` (routes, nav) | Youssef | One line per new route or nav entry, added at the end of its group. |
| `frontend/src/locales/ar.json`, `en.json` | Youssef | Keys are namespaced by module (`employee.*`, `attendance.*`, `team.*`). Add keys only inside your own namespace, in both files (the parity test enforces it). |
| Migrations (`backend/database/migrations`) | Each table's module owner | Always a **new** migration, never an edit to one that ran. Name it with the full time (`Y_m_d_His_…`) so two developers on the same day never share a prefix. A migration touches only its module's tables, plus its own permission and setting rows. |
| Permissions and settings seeding | Youssef reviews | Add permissions in the feature's own migration, following `2026_10_20_000001_create_attendance_tables.php`. Add new setting keys to `SettingController::RULES` in the same PR. |
| `components/form.tsx`, `components/ui/*`, `lib/query.ts`, `lib/api.ts` | Youssef | A change to a shared component's props is its own small PR, merged before the feature that needs it. |
| `CONTEXT.md`, `docs/hrms-module-plan.md`, `docs/calculations.md`, `docs/client-questions.md` | The developer whose PR changes the rule | Update in the same PR as the code; the other developer reviews. |

### Contracts to settle before parallel work starts
1. **Employee ID (R5).** Whether `code` stays visible decides the template, search, quick entry and PR #4. Answer first. Answered 2026-11-03: it stays visible and HR may edit it (item 19).
2. **The site-manager scope (R1–R4).** This decides the `.own` permissions, and whether managers need an employee record.
3. **The bulk-day contract.** Change `POST attendance/days/bulk` from one `date` to per-row dates (or add a range form), keeping the version-based 409. Youssef proposes the request and response shape in a short PR description, the second developer agrees, then it is built. The site-manager workspace builds on it.
4. **The document-file contract.** Storage disk, maximum size, allowed MIME types, who may download, and whether a file version is kept on replace. Answered 2026-11-03 by `docs/superpowers/specs/2026-11-03-employee-documents-design.md`.
5. **PR #4 (master-data import).** Merge or close it before the second developer touches `EmployeeController.php` or the Sites controllers; it rewrites their validation.

### Allocation for two developers
Each developer delivers whole features inside their own modules.

- **Youssef: Foundation, Attendance (HR), Sites & rates.** Youssef built these, and items 1, 6–10, 13–16 and 18 live here.
- **Second developer: Employees, then the site-manager workspace.** Items 2, 3, 4, 11, 12 and 19 are in Employees and touch no attendance file. The workspace (17, 20, 21) is a new folder of pages on top of the Attendance API, so it rarely conflicts with Youssef's work.

**First work package for each developer** (both start once the contracts above are agreed):
- **Youssef, WP-A1: period-grid bulk entry (items 18, 6, 1).** The bulk-day contract above (multi-date rows), cell and row selection in the period grid, ↑/↓ row cursor with a visible highlight, and one bulk action bar shared with the day sheet. Tests: multi-date bulk with a stale version → 409 for that row only; locked period refused; audit entry per day.
- **Second developer, WP-B1: employee input rules and HR notes in the list (items 11, 4).** Format rules on every employee field, in the backend validation and in the form (phone format per R6). An HR-notes column in the employee list with the full text on hover and on tap for phones; visibility per R7. Tests: each rule refuses a bad value with an Arabic message; a manager doesn't see notes unless R7 says so.

**Then, as a sequence of small PRs:**
| Order | Youssef | Second developer |
|---|---|---|
| 1 | WP-A1 bulk contract + grid selection | WP-B1 validation + notes column |
| 2 | Batch arrival-time dialog with late removal (15); last site prefilled in the editor (9) | Document file upload (3), after the file contract |
| 3 | Areas on sites + area filter (16) | Employee bulk edit of the fields agreed in R8 (2) |
| 4 | Quick entry by name, after the ambiguity rule R11 (14); automatic lateness if R10 confirms it (8) | Employee ID change per R5 (19), coordinated with Youssef because the template and quick entry read `code` |
| 5 | Site-sheet import with a missing-days summary (10), after HR's real site sheet is analysed (R13) | Site-manager workspace: `.own` permissions, today's entry for own day laborers, phone layout (17, 20) |
| 6 | Performance pass with measurements from the client's server (5, R15) | Day-laborer rate entry if R4 confirms it (21, needs a new ADR); voice-entry spike (17) |

### Integration checkpoints
- **After each PR:** the other developer reviews it. Every gate in `backend/CLAUDE.md` and `frontend/CLAUDE.md` passes on the branch.
- **After order 1:** a joint check of the bulk contract from both UIs (grid and day sheet).
- **Before order 4's employee-ID PR:** both developers agree the migration and template change together, because it crosses modules.
- **Before the site-manager workspace merges:** a role-matrix test run (Developer, CEO, HR, site manager), and a browser check at 375 px as a site manager.
- **Before a release:** the owner approves from screenshots (375/1024/1440, ar/en, light/dark), as the 1c slices did.

### Branch and worktree workflow
- One branch per work package from the latest `main` (`feature/<module>-<topic>`, for example `feature/attendance-grid-bulk`, `feature/employees-validation`). A PR into `main`; the other developer reviews; the owner merges.
- Keep a separate `git worktree` per open branch, so switching tasks never mixes uncommitted work. Each worktree needs its own `backend/.env`, and a separate Docker project name (`COMPOSE_PROJECT_NAME`) with its own ports if two stacks run at once.
- Rebase on `main` before asking for review. If `main` gained a migration with a later timestamp than yours, re-date your unmerged migration file so the order stays chronological.
- Never force-push a shared branch.

### Adding a third developer
Give the third developer **Payroll (Release 2)**: new tables and a new module that only *reads* Attendance (locked days), Employees (pay history) and Sites (allowances, fares), so it barely touches files the other two edit. It can start once these are fixed: the pay-cycle answer (R16), the locked-period read contract from Attendance, and the October 2026 regression fixtures in this plan. If payroll must wait for answers, the third developer takes the Requests module (Release 3) instead, starting with the request workflow, which also only reads from Employees.
