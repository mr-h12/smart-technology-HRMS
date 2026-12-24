# Date reminders (Release 3, item 4): design

Status: **approved by the owner** (2026-11-26). Plan: `docs/hrms-module-plan.md` Release 3 item 4. Rules: `docs/calculations.md` §11.

## Owner decisions (2026-11-26)
1. **Date types in this version:** the dates the system already stores. Contract end, probation end (hire date + 90 days) and document expiry. The other plan types (return from leave, job-offer document deadline, insurance forms, HR note reminder date) come later with their modules.
2. **Recipients:** HR only.
3. **Channels:** an in-app notification and an «تواريخ قادمة» (upcoming dates) page for HR. Email waits for the client's SMTP.
4. **Lead days:** settings HR edits, seeded with contract end 30, probation end 14, document expiry 30.
5. **Probation end** is reminded for every employee type, day laborers included.

## Date types

| Type | Event date | Source | Ref (one per) |
|---|---|---|---|
| `contract_end` | `employees.contract_end_date` | Employees | employee |
| `probation_end` | `employees.hire_date` + `probation_days` | Employees | employee |
| `document_expiry` | `employee_documents.expires_at` of the latest upload of each employee's kind; every «other» document on its own | Employees | document |

- Only employees who are not archived (no termination date on or before the run date) and not deleted. A blank date means no reminder.
- **Probation applies to every employee type**, day laborers included, whenever a hire date is set (owner, 2026-11-26).

## Rule
- **Reminder date** = event date − lead days for its type (`calculations.md` §11).
- A run on date T notifies every event with reminder date ≤ T ≤ event date. So:
  - A missed or failed day is made up by the next run, because the event stays in its window until its date.
  - At go-live, every event already inside its window is notified once. Events already past are not notified.
  - Raising a lead day notifies the newly covered events on the next run. Lowering it sends nothing new.
- **Once only:** `Notifier::notifyOnce(user, 'reminder_<type>', event date, data, ref)`. A changed event date (HR edits the contract end) is a new event and notifies again. An unchanged one never repeats.
- Notification data holds ids and dates only, no personal data: `{employee_id, event_date}`, plus `document_id` and `kind` for a document.
- A lead day of 0 means the notification arrives on the event day itself.

## Settings (new keys, `SettingController::RULES`, seeded in the feature migration)

| Key | Type | Default |
|---|---|---|
| `reminder_days_contract_end` | integer 0–999 | 30 |
| `reminder_days_probation_end` | integer 0–999 | 14 |
| `reminder_days_document_expiry` | integer 0–999 | 30 |
| `probation_days` | integer 0–999 | 90 |

They use the existing integer setting rule (0–999) and are edited in the Settings page, under a new «التذكيرات» group. Writes are audited like every setting.

## Permission and recipients
- New permission `reminder.view.all`, granted to the `hr` role in the feature migration (pattern: `2026_11_12_000003_grant_leave_pdf_approval.php`).
- Recipients are the active users holding it (`PermissionHolders::userIds`). The CEO and site managers get nothing unless a role is granted it later from the console. The Developer holds it since 2026-12-24 (owner), so they get the same notices as HR.

## Job
- `reminders:send {date?}` queues `SendDateReminders` on `maintenance`, with 3 tries and backoff of 60 s and 300 s. Failures go to the log as `reminders.send_failed`.
- Scheduled daily at 08:00 Africa/Cairo (`routes/console.php`). Run it by hand with a date to replay a day.

## API
- `GET /api/v1/reminders` (`reminder.view.all`). Each row: `type`, `event_date`, `reminder_date`, `days_left`, the employee (`id`, `code`, `name_ar`, `name_en`) and, for a document, `document_id` and `kind`. Sorted by event date.
  - **Due:** events inside their window (the same rows the job notifies).
  - **Overdue:** a contract end or a document expiry already past whose employee is still active, shown so HR acts on it. Probation is not listed as overdue. Overdue rows are never notified.
- No write endpoints. HR changes the dates where they already live, on the employee page and its documents.

## Frontend
- **Page `/reminders` «تواريخ قادمة»:** for `reminder.view.all`. Two sections, «متأخرة» (overdue) and «قادمة» (due). Columns: employee, type, date and days left. A type filter. Each row opens the employee, or the employee's Documents tab for a document. RTL and usable at 375 px.
- **Notification bell:** renderers for the three types, which open the same place.
- **Settings:** the four keys above.
- Locale keys under `reminder.*`, in both `ar.json` and `en.json`.

## Shared files touched (Youssef reviews)
`routes/api.php` (one route block), `App.tsx` and `AppLayout.tsx` (one route and one nav line), `SettingController::RULES` (four keys), `components/layout/NotificationBell.tsx` (three renderers), and the locale files (the `reminder.*` namespace only).

## Module
A new `Reminders` module (`Application`, `Presentation`; no tables). It reads employees and documents through the Employees module and sends through `Notifier`. deptrac rules are added for the new module.

## Tests
- **Window:** an event exactly at reminder date − 1 (no), at the reminder date (yes), on the event day (yes), and the day after (no).
- **Once only:** two runs on the same day send one notification each. A changed contract end notifies again.
- **Make-up:** a run that skips a day still notifies an event whose window started on the skipped day.
- **Exclusions:** archived, deleted, blank date, and an event already past at go-live.
- **Probation:** hire date + `probation_days`, and a changed `probation_days` setting moves it.
- **Settings:** a lead change takes effect on the next run, and a value that is not a whole number from 0 to 999 is refused.
- **Permissions:** only `reminder.view.all` holders receive or can call `GET /reminders`. A site manager gets 403.
- **API:** overdue and due rows, sorting, and no personal data in the notification.
- **Frontend:** the page sections and filter, the bell renderers and their links, and the settings fields (vitest).

## Delivery
1. This spec (docs PR).
2. Backend: module, job, settings, permission and API with PHPUnit.
3. Frontend: page, bell, settings and locales with vitest.

Each PR goes into `main` on upstream, passes every gate in `backend/CLAUDE.md` and `frontend/CLAUDE.md`, and gets Youssef's review.

## Open point (owner)
- **Renewed documents (owner, 2026-11-29):** of each employee's document kind, only the latest upload counts, so a renewed copy retires the old one; if that latest upload has no expiry, the kind has none. Every «other» document counts on its own, since one employee's «other» documents are often unrelated.

## Later (not in this version)
Email once SMTP exists, the HR note reminder date, return from leave, the job-offer document deadline, and insurance forms.
