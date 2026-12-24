# Help assistant «المساعد», findings and design 2026-12-24

A help button on every page opens a menu of tasks. Picking one walks the user through the real screens, lighting up the element to
use and explaining it in one sentence. It is scripted: no AI, no outside service, no new dependency.

## What the repo does, and what the brief assumed
The brief was written for a PHP app with server-rendered pages. This one has none: Blade is used only for PDFs and mail.

| Question | Found here |
|---|---|
| Master layout | `frontend/src/components/layout/AppLayout.tsx`, a React route that wraps every signed-in page |
| Assets and versions | imported from code; Vite hashes each file name, nginx serves `/assets/` as immutable (`deploy/nginx/server.conf`) |
| Coding style | PHP: Pint. Frontend: strict TypeScript and oxlint, `docs/coding-standards.md` §11 |
| Config | PHP `config/*.php` never reaches a page. Frontend lists are typed data in code, as `NAV` in `AppLayout.tsx` |
| Translations | react-i18next, `src/locales/ar.json` and `en.json`, same keys in both (a test enforces it) |
| A feature of a page | a lazy-loaded React page; what a user may see is asked by permission name with `can()` |
| Security headers | CSP `script-src 'self'`: no CDN and no inline script |
| Changelog | none |

## Decision (owner, 2026-12-24: «على طريقة النظام», shape approved from a clickable example)
- Everything is in `frontend/src/help/`: `help-assistant.ts` (engine), `help-assistant.css` (looks), `help-tours.ts` (the tours, data
  only), `HelpAssistant.tsx` (hands the engine the app's language, router and permissions).
- The engine imports nothing: no React, no words, no tour. Adding a tour is an edit of `help-tours.ts` and the two locale files.

Where this departs from the brief:
1. `help-tours.ts` instead of `config/help-tours.php`, and it is built with the frontend.
2. `AppLayout.tsx` gets the lines that mount the assistant; every other existing component gets attributes only.
3. Keys are camelCase (`waitForClick`), as in the rest of the frontend.
4. A tour lists `abilities`, and the menu shows it only to a user who has one, as `NAV` does.

## Standards chosen where the repo had none
- **Hooks:** `data-tour="<area>-<element>"`, never text, position or a CSS class. Shared form parts carry generic ones.
- **Storage keys:** `hrms.help.progress` (session) and `hrms.help.hidden` (local), like `hrms.siteDay.*`. Progress holds the user's id, so
  the next person on a shared device does not resume it.
- **Explaining step:** modal; the page cannot be used until Next, Back or Skip. **Click step:** only the lit element can be used.
- **Failure:** an element that does not appear within 8 seconds ends the tour with a short notice.

## Revision, 2026-12-24 (owner)
The button is a circled mark only. It is one of the top bar's icon buttons (top-left in Arabic, top-right in English), in the bell's shape and before it, so the account menu stays last; its name stays for screen readers and as a tooltip. The menu is a short plain list: no group headings, hint or step counts.
