# Frontend fixes

Fixes made during the frontend audit (`FRONTEND_AUDIT.md`), one row per fix, with the finding it closes, the files, and the PR.

| Fix | Finding | What changed | Files | PR | Status |
|---|---|---|---|---|---|
| FX1 | F1 | A page that throws while rendering, or whose code chunk fails to load, now shows «تعذّر عرض هذه الصفحة» with «حاول مرة أخرى» and «إعادة تحميل الصفحة», inside the layout: the menu and header stay. The boundary is keyed by the route, so another page starts clean. | `components/layout/PageErrorBoundary.tsx` (new), `AppLayout.tsx`, `locales/ar.json`, `locales/en.json`, `PageErrorBoundary.test.tsx` (new) | not yet | done, local |
| FX2 | F2 | `/employees`, `/employees/:id` and `/leave` use the same gate as their menu items (`employee.view`, `leave.view`, any scope): opened by URL without the permission, they show Not Found like every other page. Nobody loses access today: every role holds both (the site manager at `.own`), checked in the local database. | `App.tsx`, `AppLayout.test.tsx` | not yet | done, local |
| FX3 | F3 | The Settings menu item also shows for `custody.view.all` and `warning.view.all`, the abilities of two of its tabs. | `AppLayout.tsx`, `AppLayout.test.tsx` | not yet | done, local |
| FX4 | F12 | The sign-off group buttons hide their visible text from screen readers, so each is named once by its label. | `pages/site-signoff.tsx`, `site-signoff.test.tsx` (the new test fails without the fix, checked) | not yet | done, local |
| FX5 | F13 | A site manager (`employee.view` without `.all`) reads «من تتابعهم: عمال مواقعك والمهندسون التابعون لك.» on the employee list. | `pages/employees.tsx`, `locales/ar.json`, `locales/en.json`, `employees.test.tsx` | not yet | done, local |
| FX6 | F18 | New shared hook `useFocusFirstInvalid(ref, err)` in `components/form.tsx`: after a refused save it focuses (and so scrolls to) the first field marked `aria-invalid` inside the form; a refusal with no field error leaves focus alone (the banner shows it). Used by the employee form. | `components/form.tsx`, `pages/employees.tsx`, `employees.test.tsx` (the new test fails without the fix, checked) | not yet | done, local |
| FX7 | F17 | 84 colloquial Arabic messages rewritten in formal Arabic (owner, 2026-12-20); also «Excel» → «الإكسل» in the site-cost subtitle and the 11+ worker plural → «عاملًا». Before/after list: `arabic-wording-changes.md`. Tests that quoted the old text updated. | `locales/ar.json`, 8 test files | not yet | done, local |

## FX8: the colloquial strings FX7 missed (F21, 2026-12-21)

Under the owner's formal-Arabic decision of 2026-12-20. `ar.json` only; English and meaning unchanged.

| Key | Before | After |
|---|---|---|
| team-fares subtitle | اختار مدير الموقع، سجّل السكن الناقص… | اختر مدير الموقع، وسجّل السكن الناقص… |
| custody / leave employee errors (2) | اختار الموظف. | اختر الموظف. |
| candidates job error | اختار الوظيفة. | اختر الوظيفة. |
| period pick error | اختار الفترة. | اختر الفترة. |
| interview time error | اختار الميعاد. | اختر الموعد. |
| performance score error | اختار درجة. | اختر درجة. |
| date error | اختار التاريخ. | اختر التاريخ. |
| custody status returned | رجعت | أُعيدت |
| custody status lost | ضاعت أو اتلفت | فُقدت أو تلفت |
| custody back from repair | رجعت من الصيانة | أُعيدت من الصيانة |

Six tests that quote these strings were updated to the new text.

FX8 continued (module 7): 23 more strings in `ar.json` made formal (dashboard, reports, recruitment, training, team fares, sick-leave document, time and date errors, notifications); the tests quoting them updated.

## FX9: the full walk (F24–F28, F4, 2026-12-22)

| Finding | What changed | Files |
|---|---|---|
| F24 | The tab strip is `relative`, so a tab's screen-reader text stays inside it. Applies to every tab strip. | `components/ui/tabs.tsx` |
| F25 | Labels for 9 permission resources and 2 actions, Arabic and English. A test reads the migrations and fails when a seeded permission has no label. | `ar.json`, `en.json`, `locales.test.ts` |
| F26 | Labels for 34 audited record types and 13 events; the filter offers them all, and `attendance_requests`. A test reads the backend's audited models and audit events and fails when one has no label. | `audit.tsx`, `ar.json`, `en.json`, `locales.test.ts` |
| F27, F4 | The list separator comes from the language (`common.listSeparator`) in six places. | `reports`, `payroll-payout`, `employee-offboarding`, `site-day-picker`, `site-day`, `messages` |
| F28 | The input is named by the card heading, «أو ارفع صورة التوقيع». | `hr-forms.tsx` |
| F21 | 9 more formal strings: «ومن حدّده», «تُسجَّل عارضة», «تذكيرات قادمة», «رُفع المستند الطبي», «مرفوض من الشركة», «وتُسجَّل في ملفه», «النصف الأول / الثاني», «فارغ = داخلي». | `ar.json`, `settings.test.tsx` |

Both new tests fail without the labels (checked).

## FX10: found by the scenario run (F30–F32, F21, 2026-12-22)

| Finding | What changed | Files |
|---|---|---|
| F30 | An open advance in a refusal reads «رصيد سلفة متبقٍ: 2,500.00» and links to the employee's advances tab. | `form.tsx`, `api.ts`, `ar.json`, `en.json`, `employees.test.tsx` |
| F31 | The page has a heading; its first card is now «رسالة إلى مجموعة». | `messages.tsx`, `ar.json`, `en.json` |
| F32 | The shared dialog returns focus to whatever opened it; for a row menu item, to the menu's button. | `components/ui/dialog.tsx`, `kit.test.tsx` |
| F21 | «من أجرى المقابلة», «النصف», «المتدربون». | `ar.json`, `training.test.tsx` |
