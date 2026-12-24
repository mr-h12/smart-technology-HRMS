# Smart Tech HRMS

HR + payroll system for Smart Technology (سمارت تكنولوجي للأنظمة المتكاملة), Alexandria, Egypt.
It replaces 6 Excel workbooks. Standalone now; a REST API for the company's Laravel CRM comes later.

- `backend/`: Laravel API + PostgreSQL. `frontend/`: React 19 + Vite + TS, forked from HRMS-DEMO.
- Each folder has its own CLAUDE.md with its commands.
- `CONTEXT.md`: the domain glossary. Use its terms in code, UI keys and docs.
- `docs/hrms-module-plan.md`: what ships in each of the 4 monthly releases, plus every settled decision. Read it before starting a module. Its last two sections are the client's revision 1 (gap analysis, draft) and the module ownership plan (proposal): check who owns a module and its shared files before editing them.
- `docs/excel-system-analysis.md`: the current payroll formulas, cell by cell, and the known Excel errors. Read it before touching attendance, payroll, advances or site costing.
- `docs/calculations.md`: every formula the system computes, with the open questions marked ⚠️. It is the spec for payroll, leave, insurance and site costing code; update it in the same PR as any formula change.
- `docs/client-questions.md`: questions still open with the client, by release. Check it before building a module; the client may change settled defaults during the build.
- `docs/adr/`: decisions that are hard to reverse (stack, wage model).
- `docs/templates/`: the client's 11 official forms. PDFs we generate must match these layouts.
- `docs/user-guide/`: the HR user guide in Arabic (`hr-guide.pdf`; its pictures show an invented company, never real data). After changing a screen's words run `node docs/user-guide/build.mjs`: it rebuilds the PDF and stops at any quoted word that no screen shows.
- `docs/coding-standards.md`: the mandatory engineering standard for all code (adapted from the CRM). Read it before writing code. Where docs differ, the first in this order wins: CLAUDE.md, `docs/hrms-module-plan.md`, `docs/calculations.md`, this standard, then everything else (CONTEXT.md is the glossary for terms, the ADRs record decisions, the templates are the PDF layouts); see its §1.

## Stack
Mirror the CRM (github.com/mr-h12/smart-technology-CRM, see `docs/adr/0001-mirror-crm-stack.md`): Laravel 13 / PHP 8.4, PostgreSQL 17, Redis queues, Docker; `/api/v1`, UUIDv7 ids, the CRM response envelope; modules `Domain/Application/Infrastructure/Presentation` enforced by deptrac; PHPStan; PHPUnit; the CRM's custom RBAC, audit log and browsershot PDF queue. Frontend keeps the demo's look (Tailwind 4, shadcn/Radix, tokens, fonts) and uses react-i18next; the demo's mock data and DOM-rewrite translator are not carried over.

## Users and permissions
- Accounts: Developer, CEO, HR, Site manager (مدير الموقع; role slug `manager`, 5 today). **Most employees have no account.** A site manager can also be an employee: HR records and reviews their attendance like anyone else's, and their account permissions stay separate from their pay. HR or the Developer makes an employee a site manager from the employee's page, which creates or links their one account; a site manager never reaches their own record, and archiving the employee deactivates the account (reactivating it is manual).
- Site manager (مدير الموقع) is the domain and UI term (owner, 2026-11-04, replacing Team lead / مسؤول التيم from 2026-11-03); a site has one site manager (owner, 2026-11-19, client Q19: a second is refused and HR clears sites that still have several); code, permissions and existing assignments keep `manager`. A site manager never sees or sets wages; HR owns wages and rates. Exception (owner, 2026-11-19): a site manager proposes a daily wage for a new day laborer they add, or a new daily wage for a day laborer they reach (Youssef, 2026-11-19, #79), and sees that proposal's outcome only when they open it (the wage HR approved, or HR's required reason for refusing); their list of proposals carries no figure (Youssef, 2026-11-19). On the employee list and the employee profile, a site manager receives only name, phone, address, department, residence and site, plus the employee code, for the employees they reach (Youssef, 2026-11-19: this field rule covers those two screens only; the site day and the transport screen still show each person's type). A manager acts on behalf of their own employees: field attendance, leave, requests, the "signed" mark. A manager covers one or more sites and reaches, on each date, the workers whose home site is one of their sites and the engineers assigned to them. A worker has one dated home site; only HR moves it. Engineers have one dated manager and work at any of that manager's sites. Office staff keep a dated department manager for reference; HR enters their attendance, leave and requests. Since 2026-11-08 office staff may also hold an optional dated site that HR sets: it only lists them at that site in HR's attendance filter and gives no manager reach, pay, fare or site costing.
- Office staff attendance comes from the fingerprint import and HR, not from managers.
- HR can view and edit everything managers enter. Every manager action notifies HR: instantly for requests, warnings and edits to past days; in a daily digest for routine attendance.
- Approval flow: manager → HR → (HR chooses) CEO. Escalation is HR's per-request decision, not a rule.
- The Developer and HR create accounts and set or change passwords (R22, owner 2026-11-08). HR manages only accounts whose role holds no `.all` permission HR lacks (today: HR and site-manager accounts, not the Developer or the CEO); the rule is by permission, not role name. There is no self-service password reset or change.
- Roles and permissions are data (CRM-style `resource.action.scope`), editable from the developer console. Check permissions by name, never by role name.

## Domain
Employee types, each with its own payroll cycle:

| Type | Arabic | Pay basis | Period |
|---|---|---|---|
| office | موظفين مثبتين شركة | monthly salary + fingerprint lateness | 26th → 25th (owner, 2026-12-20: in every month) |
| engineer | مهندسين | monthly salary, daily site timesheet | 26th → 25th |
| permanent_worker | عمال مثبتين | monthly salary, daily site timesheet | 26th → 25th |
| day_laborer | عمال باليومية | the worker's daily wage + site allowance | 1–15, 16–end |

- **Site** (موقع): where a day is worked. Attendance records a site or a leave day-type per day. Leave day-types (Friday, official holiday, sick, absent غ) appear as their own rows in site costing.
- **Daily wage** lives on the day laborer, effective-dated (`docs/adr/0002-daily-wage-on-worker.md`). **Site allowance** is a rule on the site (a share of the wage or a fixed amount). **Fare** = residence × site default, with an optional per-worker override.
- An employee's type can change (monthly ↔ daily); it is the same employee with a dated type history starting at a period boundary. Exception (owner, 2026-12-13): day laborer → permanent worker may start on any date; HR picks full or prorated salary for that first month, and the days before the change are not absence.
- **Insured basic** (الأساسي التأميني): splits the payslip into insured basic + incentives (حوافز).
- **Advance** (سلفة): a ledger of amount, installments, repayments and balance. HR chooses one payment or installments for every advance, including those logged on a timesheet day.
- **Custody** (عهدة): items held by an employee (mobile line, devices). Clearance (إخلاء طرف) is blocked until every item is returned.

## Business rules
These numbers are **settings** seeded with the values below. Read them from settings and keep them out of code literals:
- Month = 30 days, day = 8 hours, overtime ×1.5.
- Lateness (decided 2026-11-03, `docs/calculations.md` §0a): a 15-minute grace a day for every type, then chargeable minutes × wage ÷ divisor × **the multiplier of the employee's type** (office 1, engineers 1.5, permanent workers 2, day laborers 2; per type since 2026-11-06, R27). Divisor 14,400 for monthly staff, 480 for day laborers.
- Office shift 09:00–17:00 (per-employee override). Weekly off per type: office Friday + Saturday, field Friday. Weekly off is paid for monthly staff.
- Leave: under 1 year of service on Jan 1 → 10 days, 1 year or more → 21 days, 6 of them casual (عارضة) in both cases; from 2027 (the company's leave decision of 2026-12-09) 15 / 21 with 7 casual and a carry waits for the CEO; for leave from the day the decision went live (`leave_rules_from`, in 2026 too) an annual request on under 3 days' notice files as casual or is refused and a sick leave needs its medical document (`docs/calculations.md` §7). The leave year starts Jan 1; the remaining balance, or the number of its days HR types, carries over only by HR's per-employee decision, from 2027 (setting `leave_carry_first_year`; nothing from 2026 carries); cash-out at 3+ full years of service on Dec 31, with HR then CEO approval («رصيد آخر السنة», owner 2026-12-13). Passing 1 year mid-year alerts HR, who decides. Day laborers have no leave balance.
- Social insurance, employee share: a **fixed monthly amount**, deducted automatically every month from the December 2026 payroll (owner, 2026-12-23, `docs/calculations.md` §5); no percentage is computed. HR sets one amount per employee type (dated by payroll period), deducted from employees with an insurance number; an amount in the employee's own pay wins (0 = none). Without either, HR types the share per period, as before. The company share and income tax stay **manual fields** per employee per period. Blank means nothing is deducted.
- End-of-service bonus: the system suggests half a month per year of service on the last total wage; HR edits it.
- The system computes every amount; **HR can override any computed value** with a required reason. The override is highlighted, survives recomputation (with an "inputs changed" warning) and can be reverted.
- Payout: HR marks each employee "paid" and writes how the money was received. There are no bank files.

Payroll must reproduce the Excel results. The October 2026 totals (engineers net 315,451; day laborers net 391,948) are regression fixtures. Every difference from them must trace to a documented Excel error and appear in the Excel-difference report the client signs off in Release 2.

## Invariants
- Money: PostgreSQL `NUMERIC(18,6)` with bcmath decimal strings (as the CRM's `Precision`/`Decimal`). Never use floats. Do not round intermediate values (the Excel doesn't); display 2 decimals.
- Time zone `Africa/Cairo`; store UTC.
- Every create/update/delete, approval, override, login and period lock/reopen writes an audit-log entry with before/after values.
- A closed payroll period is read-only: HR can withdraw it, or the CEO refuse it, until the CEO approves it. An approved one is final and nobody reopens it (owner, 2026-12-23). A locked attendance period is reopened only by HR, with a reason.
- Historical data imported from Excel is kept as-is. Rows matching a known Excel error carry a visible warning flag; do not correct them.
- Every UI string goes through i18n keys in both Arabic (RTL, default) and English.
- Generated PDFs are Arabic, use embedded fonts, are auto-filled from the employee record (with masculine/feminine wording from gender), carry a per-form-type serial number, and are stamped with the stored HR/CEO signature image on approval.

## Working agreement
- Payroll, leave-balance, insurance and permission logic ships with tests (PHPUnit) before merge. A change to a payroll formula updates the October fixtures in the same PR, and the PR explains the difference.
- One branch per feature, a PR into `main`, and the other developer reviews it.
- The server version lives in `deploy/` (`docs/deployment.md`), with a daily encrypted backup and a licence for one server (owner, 2026-12-24). The dev and test stacks have neither.
- Out of scope for the 4 months: employee self-service, a WhatsApp API, a live fingerprint-device connection, CRM integration (an optional `crm_user_id` on the employee is allowed).

## Claude workflow (agreed 2026-10-31, revised 2026-11-17)
Both developers use the same skills, committed to `.claude/skills/` so that every account and machine loads the same set. (They are added in a follow-up PR, after PR #4 merges, because PR #4 changes `.gitignore` to allow that folder.)
- **Settle open questions:** `grill-with-docs`, against `docs/client-questions.md` and this file. Record answers in the spec docs, and record terms with `domain-modeling` in `CONTEXT.md` / `docs/adr/`.
- **Plan a module:** the owner's main chat plans it and splits it into features with pstack `poteto-mode` (the multi-phase-plan playbook for the plan, the feature playbook for building). Specs and plans stay in `docs/superpowers/specs/` and `docs/superpowers/plans/`.
- **Contract first:** a contract PR (spec, plan, shared types) merges before any parallel work on the module starts.
- **One feature = one GitHub issue = one branch = one PR.** Mohanad builds one issue at a time and opens a PR from his fork that closes it. Our features are built by fresh subagents.
- **Every agent** follows `ponytail`, `andrej-karpathy-skills:karpathy-guidelines` and `docs/coding-standards.md`.
- **Shared files** (`backend/routes/api.php`, `frontend/src/App.tsx`, `AppLayout.tsx`, the locale files, `lib/api.ts`, `lib/query.ts`, `components/ui/*`) are edited only by the owner's side.
- **Before merge:** every PR gets `code-review`, plus `security-review` for uploads, permissions and imports, and passes the gates in `backend/CLAUDE.md` and `frontend/CLAUDE.md`. The other developer still reviews the PR.
- **End of session and account switch:** run `session-end`, which updates `CLAUDE_HANDOFF.md`, then commit and push the branch. Nothing a session needs may live only in a Claude account's memory or conversations: a new session (any account) starts by reading this file and `CLAUDE_HANDOFF.md`.
- **Git identity:** set `user.name` and `user.email` in each clone to your GitHub account before the first commit.
