# Help assistant «المساعد»

The help button on every signed-in page. It opens a menu of tasks, and a tour walks the user through the real screens. It is scripted: no AI, no outside service, no dependency.

| File | What it holds |
|---|---|
| `help-tours.ts` | The tours. Data only. |
| `help-assistant.ts` | The engine. It imports nothing and has no words in it. |
| `help-assistant.css` | All of its looks, from the tokens in `src/index.css`. |
| `HelpAssistant.tsx` | Gives the engine the app's language, router and permissions. |

## Add a tour
1. Put a `data-tour="<area>-<element>"` attribute on each element that has none. These already exist:
   - `field-<name>`: any form field, label included (`Field` in `components/form.tsx`).
   - `form-dialog` and `form-submit`: the open form dialog and its button.
   - `tour: '<area>-<element>'` in a `PageHeader` action: that button.
   - `tour={(row) => '<area>-<element>'}` on a `DataList`: the rows it names.
   - `period-arrows`: the period and its two arrows.
2. Add the tour to `help-tours.ts`.
3. Add its words under `help.tour` in `ar.json` **and** `en.json`. One short sentence a step.

`npx vitest run src/help` fails when a word or a hook is missing.

| Step field | Meaning |
|---|---|
| `selector` | `[data-tour="…"]`, never text, position or a class |
| `title`, `body` | locale keys |
| `route` | the page the step is on. Give it on every step, so Back and a reload work. |
| `waitForClick` | `true`: the step ends only when the user uses the element. A selector: the user may use all of the element, and that one button inside it ends the step. Without it, the page is covered until Next. |
| `unless` | a selector: the step is passed over while it is on the page, because what the step leads to is already open. |
| `missing` | a sentence for an element that depends on the data, such as a request to decide. When it is not there after 4 seconds, the tour ends with this sentence. |
| `placement` | `top`, `bottom`, `left`, `right` on the screen, or `auto`. Another side is used when the card does not fit. |

A tour's `abilities` are permission names: a user with any of them sees it.

## Good to know
- An element that does not appear within 8 seconds ends the tour with a notice. The page is not affected.
- Progress is in `sessionStorage` (`hrms.help.progress`), for the same user only. «لا تعرض هذه الجولة مرة أخرى» is in `localStorage` (`hrms.help.hidden`), so it is per browser; the menu can bring hidden tours back.
- Going to a tour's page leaves the page the user is on, as any menu link does. A half-filled form is not kept.
- After a click step that opens a dialog there is no Back: the engine does not close what the page opened.
