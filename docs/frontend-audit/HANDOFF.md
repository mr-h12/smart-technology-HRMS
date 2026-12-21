# Handoff: frontend audit (updated 2026-12-22)

## Goal
The owner's "Complete HR System Frontend Audit & Quality Review": audit every frontend module (UI/UX, workflow, i18n, phone width, access), fix confirmed issues with tests, and keep three reports current:
`FRONTEND_AUDIT.md` (findings F1…), `FRONTEND_FIXES.md` (fixes FX1…), `FRONTEND_TEST_REPORT.md` (checks per module), all in this folder.

Rules from the request: no destructive changes, no database schema or backend business-logic change without the owner's approval, no invented business rules (mark ⚑ and ask), no fake data, no removed features, keep the brand, no new dependency without a reason.

## State (2026-12-22): all 8 modules walked, final regression done
- Branch `audit/frontend` in `/Users/test/HR_System/repo` (the only clone, no worktrees), up to date with `main` 39c9fa73.
- **Local commits only, NOT pushed, no PR.** Both wait for the owner's word.
- Fixes FX1–FX9 are in `FRONTEND_FIXES.md`; findings F1–F29 in `FRONTEND_AUDIT.md`; results and what was not verified at the end of `FRONTEND_TEST_REPORT.md`.

## Needs the owner's decision
- Push the branch and open a PR (Youssef reviews: many page files are his).
- F29 and F22: backend messages (colloquial wording, and a certificate refusal that names no field). Fix here or ask Youssef.
- F23: spelling of the leave day-type rows.

Open Low findings that could be fixed later: F5 (import cycle), F6 (unused ui/select.tsx), F7 (raw `<table>`), F11 (no tests for messages.tsx, sites.tsx).

## Environment
- E2E stack, from `repo/`: `POSTGRES_DB=hrms_e2e POSTGRES_PORT=5436 REDIS_PORT=6383 APP_PORT=8004 docker compose -p hrms-e2e up -d`, API on http://localhost:8004.
- E2E run, from `frontend/`: `E2E_API_URL=http://localhost:8004 E2E_COMPOSE_PROJECT=hrms-e2e npm run e2e`. It resets `hrms_e2e`. Stop any Vite dev server of this project first, or Playwright's own will not start.
- To browse: the `hrms-web-e2e` entry of `/Users/test/HR_System/.claude/launch.json`, port 5181.
- Gates, in `frontend/`: `npx tsc -b`, `npx vitest run`, `npm run lint`, `npm run build`.
- Test accounts: `FRONTEND_AUDIT.md` section 6. Don't repeat the password in chat.
- Commit author: the owner's, set per commit; never change git config.

## Waiting on others (not part of the audit)
- PR #191 (day laborer payslips): mr-h12's review. Don't merge.
- PR #193 (office leaving-time box on the day sheet): Youssef's review.
- Before deploying #192 (office 26→25): check the server for office periods that start on the 1st.
- Not started, waiting for the owner's direction: update all docs, update GitHub, per-feature end-to-end tests and intro videos, a read-only copy of the company server data for local tests.
