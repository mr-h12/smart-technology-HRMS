# Training (lite) «التدريب» (Release 4, item 3)

Owner answers, 2026-12-15:
- **Course**: title, provider (blank = internal), from and to dates, location, and a note. There is no cost.
- **Enrolment**: HR only. Any employee who is not archived may be enrolled, day laborers included.
- **Result**: enrolled «مسجّل», completed «خلّص» or absent «ماحضرش», plus an optional certificate (one PDF or image).
- **Profile**: a «التدريب» tab on the employee's page lists their courses.
- **Who sees**: HR manages everything; the CEO only reads; the site manager sees nothing.
- **Delete**: a course is deleted (soft, audited) only when no one has completed it.

## Data
- `training_courses`: title (120), provider (120, nullable), start_date, end_date (>= start), location (120, nullable), note, version, audit columns.
- `training_enrolments`: course_id, employee_id, status, note, version, audit columns, and the certificate fields cert_id, cert_mime, cert_original_name, cert_size_bytes.
  - status is `enrolled`, `completed` or `absent`.
  - Unique (course_id, employee_id) among live rows.

## Rules
- Enrolling refuses an archived employee and an employee already enrolled in the course.
- `completed` and `absent` are refused before the course's start date (Cairo).
- A certificate is uploaded only on a completed enrolment:
  - Types: PDF, JPG, PNG or WebP, read from the bytes; 10 MB at most.
  - Stored privately and served `no-store`/`nosniff`, like the candidate's CV.
  - Moving the enrolment away from completed keeps the file, but it is no longer offered.
- A completed enrolment is not removed. A course with a completed enrolment is not deleted, and deleting a course deletes its enrolments with it.
- Every write is audited (models use `Audited`).

## API (`/api/v1`)
- `training/courses`: GET (with enrolled and completed counts), POST, PATCH `{id}`, DELETE `{id}`.
- `training/courses/{id}/enrolments`: GET; POST {employee_ids[]}.
- `training/enrolments/{id}`: PATCH {status, note, version}; DELETE {version}.
- `training/enrolments/{id}/certificate`: POST (multipart) and GET.
- `employees/{id}/training`: the employee's enrolments with their courses.

## Permissions ⚑ (names proposed; who holds what is the owner's answer above)
- `training.view.all`: HR, CEO, developer.
- `training.manage.all`: HR, developer.

## Screen
- `/training` «التدريب»: the courses list (dates, provider, enrolled and completed counts) with add, edit and delete.
- A course dialog lists the enrolled employees, with their status, the certificate upload and download, enrolling more, and removing.
- The employee page gets a «التدريب» tab, read-only.
