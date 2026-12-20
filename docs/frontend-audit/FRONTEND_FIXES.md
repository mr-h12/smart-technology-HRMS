# Frontend fixes

Fixes made during the frontend audit (`FRONTEND_AUDIT.md`), one row per fix, with the finding it closes, the files, and the PR.

| Fix | Finding | What changed | Files | PR | Status |
|---|---|---|---|---|---|
| FX1 | F1 | A page that throws while rendering, or whose code chunk fails to load, now shows «تعذّر عرض هذه الصفحة» with «حاول مرة أخرى» and «إعادة تحميل الصفحة», inside the layout: the menu and header stay. The boundary is keyed by the route, so another page starts clean. | `components/layout/PageErrorBoundary.tsx` (new), `AppLayout.tsx`, `locales/ar.json`, `locales/en.json`, `PageErrorBoundary.test.tsx` (new) | not yet | done, local |
| FX2 | F2 | `/employees`, `/employees/:id` and `/leave` use the same gate as their menu items (`employee.view`, `leave.view`, any scope): opened by URL without the permission, they show Not Found like every other page. Nobody loses access today: every role holds both (the site manager at `.own`), checked in the local database. | `App.tsx`, `AppLayout.test.tsx` | not yet | done, local |
| FX3 | F3 | The Settings menu item also shows for `custody.view.all` and `warning.view.all`, the abilities of two of its tabs. | `AppLayout.tsx`, `AppLayout.test.tsx` | not yet | done, local |
