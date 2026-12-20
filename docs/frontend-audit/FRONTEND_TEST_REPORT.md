# Frontend test report

Checks run during the frontend audit. E2 = run here, E3 = seen on the real server.

## Baseline (2026-12-20, `main` 84843942)

| Check | Command | Result |
|---|---|---|
| Types | `npx tsc -b` | 0 errors (E2) |
| Lint | `npm run lint` | 1 known warning, `site-day.tsx:137` (E2) |
| Unit and component tests | `npx vitest run` | 73 files, 1335 passed (E2) |
| Production build | `npm run build` | OK; main chunk 796 kB / 248 kB gzip (E2) |
| Browser walk | built-in browser, per role | not started (only the FX checks below) |
| End-to-end (Playwright) | `npm run e2e` | not run |

## After FX1–FX3 (2026-12-20, branch `audit/frontend`)

| Check | Result |
|---|---|
| `npx tsc -b` | 0 errors (E2) |
| `npm run lint` | the 1 known warning only (E2) |
| `npx vitest run` | 74 files, 1341 passed (6 new: the boundary, 3 route gates, 2 Settings abilities) (E2) |
| `npm run build` | OK (E2) |
| Browser, as the Developer | `/leave`, `/employees/:id`, `/settings` open as before (E2) |
| Not checked in the browser | the error card itself (no page throws on purpose; the component test covers it), and the gates for a user without the permission (no such role exists; the tests cover it) |
