# Frontend test report

Checks run during the frontend audit. E2 = run here, E3 = seen on the real server.

## Baseline (2026-12-20, `main` 84843942)

| Check | Command | Result |
|---|---|---|
| Types | `npx tsc -b` | 0 errors (E2) |
| Lint | `npm run lint` | 1 known warning, `site-day.tsx:137` (E2) |
| Unit and component tests | `npx vitest run` | 73 files, 1335 passed (E2) |
| Production build | `npm run build` | OK; main chunk 796 kB / 248 kB gzip (E2) |
| Browser walk | built-in browser, per role | not started |
| End-to-end (Playwright) | `npm run e2e` | not run |
