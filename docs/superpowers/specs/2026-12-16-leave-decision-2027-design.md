# The company's leave decision

Source: the signed decision «قرار إداري بشأن تنظيم رصيد الإجازات وقواعد الحصول عليها» dated 2026-12-09, which the owner sent on 2026-12-15 (not kept in the repo: it carries the company's letterhead and a signature). Answers: owner, 2026-12-15 and 2026-12-16. The formulas are in `docs/calculations.md` §7.

## Decisions
| Point | Decision |
|---|---|
| Start | Entitlement: the 2027 leave year (`leave_decision_first_year`, migration-only). Notice and medical document: leave from the day the change goes live, in 2026 too (`leave_rules_from`, set by the migration; owner 2026-12-16, replacing "from 2027"). Leave before that day, recorded late, keeps the old rules. |
| Entitlement | Under 1 year of service on Jan 1 → 15, 1 year or more → 21, 7 of them casual. Settings `leave_days_under_one_year_2027`, `leave_days_one_year_plus_2027`, `leave_days_casual_2027`. The mid-year anniversary alert stays. |
| Short notice | An annual request filed less than `leave_annual_notice_days` (3) calendar days before its start, a past start too, files as casual when the casual balance covers every day, else it is refused. Leave requests only. |
| Sick | HR approves a sick request only with an uploaded medical document (PDF or picture). The requester (a site manager on their own request) or HR uploads it; a site manager reads only the one they uploaded. A sick day on the attendance screen is refused: it goes through a sick request. |
| Carry-over | HR proposes, the CEO approves, as the cash-out. Nothing before 2027 carries (already so). |
| Cash-out | Unchanged: 3+ full years of service, HR then the CEO. |

## Build
- Migration `2026_12_17_100000_add_leave_decision_2027`: 6 settings (`leave_rules_from` is the moment it runs); `leave_requests` gets the document columns (`doc_*`) and `requested_kind`; the year-end check constraint lets a carry hold `cashout_status`.
- `LeaveBalances` reads the 2027 settings from the decision's first year; only an approved carry counts as carried in.
- `LeaveRequests`: `filedKind()` (short notice) in preview and submit; `uploadDocument()` / `document()`; approval refuses a sick request without its document. Routes `POST|GET /leave/requests/{id}/document`.
- `AttendanceDays::write()` refuses a new sick day on or after `leave_rules_from` (`sick_needs_request`) for every writer but the leave workflow.
- `LeaveYearEnds`: a carry of 1+ days is pending, notifies the approvers (`leave_cashout_requested`, `data.choice = carry`), and is approved without a payroll period.
- Frontend: the request dialog says when the request files as casual and takes the sick document; the decide dialog shows, uploads and downloads it and keeps approve off without it; the year-end screen's last column is the CEO's approval of either; the notifications name a carry; the settings page lists the four editable settings.

## Not covered
- A carry with no days (an empty balance) has nothing to approve and stays as HR chose.
- Overdue notifications (#174) treat a pending carry as a pending cash-out.
- File uploads need `security-review` before merge (CLAUDE.md).
