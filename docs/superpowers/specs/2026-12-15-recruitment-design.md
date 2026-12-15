# Recruitment (lite) «التوظيف» (Release 4)

Owner answers 2026-12-15 (STATUS.md). Extends the candidates «المرشحين» of onboarding (owner 2026-12-09): no applicant portal, HR keeps it all, the CEO reads.

## Jobs «الوظائف»
- Fields: title, employee type (office, engineer, permanent worker, day laborer), optional work site, number of openings (≥ 1), status open or closed, note.
- The page shows each job's hired count against its openings («اتعيّن 2 من 3»). HR closes and reopens a job by hand; reaching the openings closes nothing (owner).
- A new candidate must be on an open job; a candidate already on a job that HR closes stays on it.
- A job with candidates is never deleted (close it instead).

## Candidate stages
`applied` «تقدّم» → `interview` «مقابلة» → `offered` «عرض» → `accepted` «قبِل» → `hired` «اتعيّن», plus two closed stages from any open one: `rejected` «مرفوض منّا» and `declined` «اعتذر», each with a required reason (owner).
- Forward only, in order; `applied` may skip to `offered`. A rejected or declined candidate may go back to `applied` only (owner).
- `hired` keeps its own route («تعيين» from `accepted` only), and a hired candidate stays read-only as today.
- Salary, start date and reply-by are typed when the offer is made (moving to `offered`) and are required from then on; the «خطاب قبول توظيف» prints only from `offered`, `accepted` or `hired`.
- A new candidate's job title is the job's title, kept on the candidate.
- Candidates recorded before jobs (offered, accepted, declined, hired, with a typed job title) stay as they are, with no job; HR may link one (owner).
- Every change is in the audit log (who, when, before/after).

## Interviews «المقابلات»
- HR records them (owner): date and time, interviewer (a typed name), result pending / passed / failed, note. A candidate may have several. They do not move the stage by themselves.

## CV «السيرة الذاتية»
- One file per candidate (owner): PDF, JPG, PNG or WebP up to 10 MB, the type detected from the content, as employee documents. Stored privately; read only through `candidate.view`, never by URL. Replacing keeps the old file on disk (as documents).

## Screen
`/candidates` «التوظيف» (menu item renamed from «المرشحين»): tabs «المرشحين» and «الوظائف» (`?tab=jobs`), candidates filtered by stage and job; each candidate's interviews and CV in one dialog. «تعيين» also fills the new employee's type from the job.

## Permissions
No new permission: `candidate.view` (HR, CEO, developer) reads jobs, interviews and CVs; `candidate.manage` (HR, developer) changes them.

## API (`/api/v1`)
- `jobs`: `GET /`, `GET {id}`, `POST /`, `PATCH {id}` (fields, `status`), `DELETE {id}` (no candidates).
- `candidates`: existing routes; `POST` takes `job_id` (required) and no offer fields; `PATCH` edits the fields (offer fields once offered, `job_id` to an open job); `POST {id}/stage` moves the stage (`status`, `reason` for rejected/declined, the offer fields with `offered`); `POST {id}/hired` from `accepted` only; `POST {id}/cv` (multipart), `GET {id}/cv`.
- `candidates/{id}/interviews`: `GET`, `POST`, `PATCH {interview}`, `DELETE {interview}`.
