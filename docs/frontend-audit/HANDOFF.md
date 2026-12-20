# Handoff: frontend audit (written 2026-12-20)

## Goal
The owner's "Complete HR System Frontend Audit & Quality Review": audit every frontend module (UI/UX, workflow, i18n, phone width, access), fix confirmed issues with tests, and keep three reports current:
`FRONTEND_AUDIT.md` (findings F1…), `FRONTEND_FIXES.md` (fixes FX1…), `FRONTEND_TEST_REPORT.md` (checks per module), all in this folder.

Rules from the request: no destructive changes, no database schema or backend business-logic change without the owner's approval, no invented business rules (mark ⚑ and ask), no fake data, no removed features, keep the brand, no new dependency without a reason.

## Where the work is
- Branch `audit/frontend`, cut from `main` 84843942, in the worktree `/Users/test/Downloads/HR_System/worktrees/fix-144-145`.
- **Local commits only, NOT pushed, no PR.** Push and open a PR only when the owner says so. Many page files belong to Youssef, so the plan is small PRs for his review.
- Commits: 86ad0bf1, 1c39f0e2 (docs); 7eb19f27 FX1–FX3; b83e52ad FX4–FX5; fb5f7204 FX6; de341994 FX7 (formal Arabic, 84 strings, list in `arabic-wording-changes.md`); c081e920 (leave walked).

## Done
| Module | State |
|---|---|
| Discovery, inventory, baseline gates | done |
| App shell (error boundary, route gates, Settings menu) | FX1–FX3 |
| Attendance and the site manager screens | FX4–FX5 |
| Employees and the 13 profile tabs | FX6; F16, F19 recorded |
| Interface wording | FX7: colloquial Arabic → formal (owner chose it) |
| Leave and year end | no new finding; F20 (data note) |

Last gates (E2, after FX7): vitest 74 files / 1344 passed, `tsc -b` 0, lint only the known `site-day.tsx:137` warning, build OK.

## Next, in order
1. Payroll, payout, payslips, advances.
2. Forms/PDFs, custody, messages, reminders, notifications.
3. Reports, dashboard, site cost; recruitment, performance, training.
4. Settings, sites, console (accounts, roles), audit, logs, login.
5. Regression over everything, then the final report.

For each module: walk it in the browser as the right role, at 1440 px, at phone width and in English (look for untranslated text, overflow, console errors); try refusals without writing real data; fix what is confirmed with a test that fails without the fix; run the gates; update the three reports; commit locally.

Open Low findings that could be fixed later: F4 (Arabic comma in `.join`), F5 (import cycle attendance-sheet-rows → employees), F6 (unused ui/select.tsx), F7 (raw `<table>`), F11 (no tests for messages.tsx, sites.tsx).

## Environment
- Docker project `-p hrms-fix`, API on 127.0.0.1:8007, dev DB `hrms`, test DB `hrms_test`.
- Frontend dev server: in `frontend/`, `API_PROXY_TARGET=http://localhost:8007 npm run dev -- --port 5181 --strictPort`, then http://localhost:5181.
- Test accounts (local dev DB only): `FRONTEND_AUDIT.md` section 6. The password is `E2eSeeder::PASSWORD` in `backend/database/seeders/E2eSeeder.php`; don't repeat it in chat.
- UI language is in localStorage `hrms-lang` (`ar` / `en`).
- Gates: in `frontend/`: `npx tsc -b`, `npx vitest run`, `npm run lint`, `npm run build`. Backend: `docker compose -p hrms-fix exec -T app php artisan test` (plus pint, phpstan, deptrac per `backend/CLAUDE.md`).
- Commit author: the owner's (`mohanadmm`), set per commit with `GIT_AUTHOR_*` / `GIT_COMMITTER_*`; never change git config.

## Waiting on others (not part of the audit)
- PR #191 (day laborer payslips): mr-h12's review. Don't merge.
- PR #193 (office leaving-time box on the day sheet): Youssef's review.
- Before deploying #192 (office 26→25): check the server for office periods that start on the 1st.
- Not started, waiting for the owner's direction: update all docs, update GitHub, per-feature end-to-end tests and intro videos, a read-only copy of the company server data for local tests.
