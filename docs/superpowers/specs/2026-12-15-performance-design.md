# Performance (lite) «تقييم الأداء» (Release 4, item 2)

Owner answers, 2026-12-15:
- **Cycle**: every 6 months, H1 Jan–Jun and H2 Jul–Dec. HR opens a cycle, closes it (read-only), and may reopen it.
- **Who rates**: the site manager rates the employees they reach; HR rates office staff and anyone else, and may change any review.
- **Form**: fixed criteria, each scored 1–5; the score is their average; a note. HR edits the criteria list.
- **Money**: none. The review changes no amount; any bonus stays HR's manual entry.
- **Approval**: the site manager saves a draft, then submits it to HR. HR approves it, or returns it with a reason. After approval only HR edits it, with a reason.
- **Who is rated**: engineers, permanent workers and office staff employed on the cycle's reference date. Day laborers are not rated.
- **Who sees**: HR and the CEO see every review; a site manager sees the reviews they wrote, HR's changes included. The CEO only reads.
- **Where**: the «تقييم الأداء» page only, not the employee's profile.

## Terms
- **Reference date** of a cycle: its end date, or today in Cairo while the cycle is still running. It decides who is rated (hired on or before it, not terminated before it, type on it not `day_laborer`) and whom a site manager reaches (`EmployeeReach` on that date).
- **Review**: one per (cycle, employee). Status `draft` → `submitted` → `approved`, or `submitted` → `returned` → (edited) `submitted`. HR's own review is saved as `approved` at once.

## Data
- `performance_criteria`: name_ar (80), name_en (80, nullable), sort, active, version, audit columns. Seeded: الالتزام بالمواعيد, جودة الشغل, التعاون مع الفريق, السلامة المهنية, الانضباط والسلوك.
  A criterion is never deleted; HR deactivates it.
- `performance_cycles`: year, half (1|2), status open|closed, version; unique (year, half) among live rows. The dates follow from year and half.
- `performance_reviews`: cycle_id, employee_id, rater_id (user), status, scores (jsonb list of {criterion_id, name_ar, name_en, score}), score numeric(3,2), note, return_reason, edit_reason, submitted_at, approved_by, approved_at, version, audit columns. Unique (cycle_id, employee_id) among live rows.
  - The criteria names are copied into the review, so renaming or deactivating a criterion leaves past reviews as written.
  - The scores must cover exactly the active criteria at the time of saving.

## Rules
- A closed cycle refuses every write. Only HR reopens it.
- A site manager writes only:
  - for an employee they reach on the reference date;
  - their own draft or returned review.
- A review written by another rater is refused (`rated_by_other`). A submitted or approved review is read-only to the site manager.
- HR changing an approved review needs a reason; the review stays approved, and the audit log keeps the before and after values.
- Notifications (in-app):
  - A submit notifies every holder of `performance.manage.all` (`performance_submitted`).
  - A return notifies the rater (`performance_returned`).
  - The submitted reviews count in HR's pending counts (`performance_reviews`).

## API (`/api/v1`)
- `GET performance/criteria`; `POST` and `PATCH performance/criteria/{id}` (HR).
- `GET performance/cycles`; `POST performance/cycles` {year, half}; `PATCH performance/cycles/{id}` {status, version} (HR).
- `GET performance/cycles/{id}/roster`:
  - For HR and the CEO: every employee rated in the cycle, with their review if any.
  - For a site manager: the employees they reach, with the reviews they wrote.
- `PUT performance/cycles/{id}/reviews/{employee}`: {scores, note, version?, edit_reason?}. It creates or edits; HR saves as approved.
- `POST performance/reviews/{id}/submit` (manager); `POST performance/reviews/{id}/approve`; `POST performance/reviews/{id}/return` {reason} (HR).

## Permissions ⚑ (names proposed; who holds what is the owner's answer above)
- `performance.view.all`: HR, CEO, developer.
- `performance.manage.all`: HR, developer. It covers cycles, criteria, rating anyone, approving, returning and editing.
- `performance.rate.own`: site manager.

## Screen
`/performance` «تقييم الأداء»:
- A cycle picker, and for HR the buttons to open, close and reopen a cycle and to edit the criteria.
- The roster table: employee, type, status, score, rater, and the actions rate / edit / submit / approve / return.
- The review dialog: one 1–5 choice per criterion, a note, and the average shown live.
