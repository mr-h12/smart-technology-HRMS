# Notifications page in tabs «التنبيهات» (2026-12-15)

Owner, 2026-12-15: the page holds every notification, split into tabs, with an «متأخر» tab.

## Owner answers
- Tabs: «محتاج قرارك» · «متأخر» · «تنبيهات يومية» · «تذكيرات جاية» · «القرارات», each with a count; the type and unread filters stay.
- Overdue: a date that passed, and a request still waiting on the reader's decision for more than 2 working days; the 2 is a setting.

## Tabs
A first tab «الكل» lists everything, as today (the default when the URL names no tab).

| Tab | `category` | Types |
|---|---|---|
| محتاج قرارك | `action` | leave_requested, leave_escalated, leave_cashout_requested, attendance_request_created, wage_proposed, fare_requested, payroll_closed, performance_submitted, performance_returned (these two do not turn overdue yet) |
| تنبيهات يومية | `daily` | attendance_missing_days, attendance_past_edit, attendance_signed |
| تذكيرات جاية | `upcoming` | reminder_contract_end, reminder_probation_end, reminder_document_expiry, leave_anniversary, advance_cash_installment_due |
| القرارات | `decisions` | leave_decided, leave_cancelled, leave_cashout_decided, attendance_request_decided, fare_approved, fare_refused, payroll_approved, payroll_refused, wage_approved, wage_refused |
| متأخر | `overdue` | computed, below |

Every known type is in exactly one of the four type tabs (a test checks it). A tab's count is its unread rows; «متأخر»'s count is all its rows.

## Overdue (computed when read, nothing stored)
A notification of the reader is overdue when:
- **Waiting request**: its type is in `action`, the request it names still waits on that decision, and more than `notification_overdue_working_days` (setting, default 2) working days passed since it arrived. Still waiting, by each module's own state:
  - leave_requested: the leave request is `pending`; leave_escalated: it is `escalated`;
  - leave_cashout_requested: the year-end decision's cash-out is `pending`;
  - attendance_request_created: the request (`data.request_id`) is `pending`;
  - wage_proposed: the proposal is `pending`;
  - payroll_closed: the period is still `closed` and this is its latest snapshot;
  - fare_requested: never (site managers stopped sending them).
- **Passed date**: advance_cash_installment_due whose due date is before today and that installment is still unpaid; or a reminder (contract end, probation end, document expiry) whose date is before today and the notification is still unread. ⚑ reading a passed reminder is taken as handling it, since the system has no other "handled" mark.
- Working days: the days after the arrival date up to today, leaving out the office weekly off (setting `weekly_off_office`: Friday and Saturday) and official holidays. ⚑ Arrival Sunday → overdue on Wednesday.

Each row carries `category` and `overdue` (true/false); an overdue row shows a «متأخر» badge in every tab.

## API
`GET /notifications?category=action|daily|upcoming|decisions|overdue` (with the existing page, per_page, unread, type); `meta.counts` = {action, daily, upcoming, decisions, overdue}. No new permission: a reader sees only their own notifications, as today.

## Not in scope
Pushing reminders again, snoozing, deleting notifications, e-mail.
