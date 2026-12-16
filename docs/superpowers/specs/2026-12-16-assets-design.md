# Assets «العهد» (Release 4 item 4), design 2026-12-16

The plan's line: "extends the custody register with categories and statuses". The categories are the custody kinds HR already keeps in
Settings «أنواع العهد». This design adds a status to each custody item and a page that lists every item across the company.

## Owner answers (2026-12-16)
- **Name:** the page is «العهد» (Custody items), not «الأصول»: an asset here is always a custody item (CONTEXT.md avoids "asset" for a held item). Code and the URL keep `assets`.
- **No warehouse register.** An asset is a custody item, as today: it exists from the day it is handed to an employee. Items in a
  store that nobody holds are not recorded.
- **Five statuses** for a custody item:

  | Status | Arabic | Open? |
  |---|---|---|
  | `held` | مع الموظف | yes |
  | `in_repair` | في الصيانة | yes: still on the employee |
  | `returned` | رجعت | closed |
  | `lost` | ضاعت أو اتلفت | closed |
  | `retired` | استُبعدت | closed |

- **Lost or damaged:** HR closes the item with a required reason. A closed item no longer holds back the clearance or a termination
  date. Any deduction for the loss is HR's own manual entry, as today; the system deducts nothing.
- **No money:** no price and no purchase date (owner 2026-12-14: custody has no amount).
- **Who:** the same as custody. `custody.manage` (HR, developer) changes the status; `custody.view` (HR, CEO, developer) reads the
  page. A site manager sees nothing. No new permission.

## Data
- `custody_items.status` holds one of the five statuses; existing rows become `returned` when `returned_on` is set and `held` otherwise.
- `returned_on` is the day the item was closed, whichever closed status it took, and `return_note` is the closing note. A check
  keeps the two in step: `returned_on` is null exactly when the status is `held` or `in_repair`. So every existing "still held" rule
  (clearance, termination date, open items) reads the open statuses unchanged.

## Actions (HR, on the employee's «العهدة» tab)
- **Hand** creates a `held` item, as today.
- **Repair** moves an open item from `held` to `in_repair`, or back again; it stays on the employee.
- **Close** (the button that returns an item today) takes a status (`returned`, `lost` or `retired`), a date and a note. The note is
  required for `lost` and `retired`.
- **Undo** reopens a closed item as `held`, as today.
- **Correct** and **Remove** are unchanged.

## Page «العهد» (`/assets`)
- It lists every custody item across employees, archived ones too. Each row shows the description and identifier, the kind, the
  employee (name and code, linking to their «العهدة» tab), the hand-over day, and the status with its date.
- Filters: kind, status, and a search over the description, identifier, employee name and code. The list is paged. Counts by
  status sit above the list.
- HR hands a new item from the page too (owner 2026-12-16): «تسليم عهدة» picks the employee first, then the item, and calls the employee's own endpoint. Every other action stays on the employee's tab, so each rule lives in one place.
- API: `GET /api/v1/custody?kind=&status=&q=&page=&per_page=`, with `custody.view`.
