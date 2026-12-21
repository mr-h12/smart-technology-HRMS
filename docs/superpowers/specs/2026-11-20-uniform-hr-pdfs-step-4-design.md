# Step 4, the advance request and the overtime request in the company's framed style, then the old layout removed

Design spec, 2026-11-20. It is the synthesized design of a pstack `architect` run. Runner A is the base, with two grafts from
runner B and the cuts the cross-judge named. The implementation plan is a separate document written from this spec. Nothing in
this spec was built, rendered or measured. The owner has approved no line of either form.

The owner plan is `docs/superpowers/plans/2026-11-13-uniform-hr-pdfs.md`, Step 4 (tasks 4a, 4b and 4c, lines 147-154). The
wording is `docs/superpowers/specs/2026-11-20-hr-pdf-wording-tables-step-4.md`, a draft the owner has not approved. The company
has no paper form for either request (`docs/templates/` holds none), so these are forms we design in the company's style.

Paths are under `backend/` unless they start with `frontend/`, `scripts/` or `docs/`. Line numbers are from `903e492`, the
merge of PR #77 that this branch was cut from. NOTES means the Step 4 planning folder outside the repo. S3N means the Step 3
restart's notes folder, which holds the 46 approved PDFs.

## 1. What Step 4 delivers, and for whom

HR, and for the advance a site manager, print two request forms from an attendance request. Today both print in the PR #61
look on `pdf.layout` in IBM Plex, bilingual tables with no logo. The owner rejected that look for the advance by name on
2026-11-13. After Step 4:

- HR generates an advance request and gets a one-page A4 PDF in the company's framed style with the horizontal STIS logo. HR's
  copy prints the employee's salary line.
- A site manager generates the same advance request and gets the same page without the salary line. The page holds no salary
  label, no figure and no «غير متاح».
- HR generates an overtime request and gets a one-page A4 PDF in the same style.
- Neither form is ever signed by the system (`app/Modules/Pdf/Domain/PdfType.php:21`). Every signature is by hand on paper.
- `pdf.layout`, `attendance-request-css` and the IBM Plex PDF fonts are gone. The web UI's IBM Plex stays.
- The leave request and the experience certificate print exactly as approved in Step 3.

The next engineer inherits a third paper family in the shell (`frame-logo`), two components for designed forms (`x-pdf.line`,
`x-pdf.sign-line`), one test trait that captures a form's HTML, an HTML identity test that guards the two approved forms without
Chromium, and a smoke whose salary checks cannot pass without checking. A fifth framed form copies the overtime view and adds
one entry to each of three lists (`PdfType`, the smoke's case block, `pdf-measure.py`'s form set).

Step 4 changes no API, queue, route, permission or migration. It does not change the approval flow, the pay gate's readers,
the leave request or the certificate.

## 2. The owner's decisions

### Decisions that stand

| Date | The owner's words or record | What it settles for Step 4 | Source |
|---|---|---|---|
| 2026-11-13 | Decision 4 | The site manager gets the same advance PDF without the salary line. | Owner plan :32 |
| 2026-11-13 | Decision 6 | The serial stays, small, in the margin. A4 for everything. | Owner plan :36 |
| 2026-11-13 | Decision 8 | The horizontal STIS logo only on the advance and the overtime. The leave keeps the text «Smart Technology». | Owner plan :39-45 |
| 2026-11-13 | Decision 9 | The advance and the overtime are designed in the company's framed style. The owner approves each from a rendered image. | Owner plan :46-47 |
| 2026-11-13 | «صمّمها بطابع الشركة» | For a form with no company paper, the reference is the company's own style, shown to the owner before it is fixed. | NOTES `how-references.md` section 5 (transcript line 190), not re-read |
| 2026-11-13 | Gate 4 | The owner approves rendered design images, looping until approved. | Owner plan :154 |
| 2026-11-14 | Finance fields | A caller without pay does not answer the finance section. What they send is ignored. | `app/Modules/Pdf/Application/PdfExports.php:61-64` |
| 2026-11-16 | Gate 3.0, «اعتمد التوصيات» | Font Markazi Text Bold with Carlito for Latin. Long values are handled by printable limits (option A). | Spec 3R section 2 |
| 2026-11-18 | Plan gate of the Step 3 restart | The old-rows rule (a row renders and retries only in its own layout version) for the leave request and the certificate. Shown again at Gate 3.1-R, approved «نعم، أعتمد» on 2026-11-19. | S3N `decisions.tsv` rows 15 and 30 |
| 2026-11-19 | "open pr and push it and merge" | Step 3 merged as PR #77. Step 4 waits for the owner's word to start. | S3N `HANDOVER-step-3r-4.md` |

### Decisions still open

Gate 3.0 approved wording for the leave request and the certificate only. The Step 4 wording table is a draft, and its section ٣
lists five content decisions. Section 14 lists every open question with the default this design assumes. The defaults are the
draft table's proposals, which are Arabic only on the PDF, the company's titles and no signature image. Those defaults cover
wording. They do not cover the mark shape of a choice or the row count of a signature block, which are separate questions in
section 14.

## 3. Data shapes

### Layout version

`PdfType::templateVersion(): int` is one `match` (`PdfType.php:32-38`). It returns 2 for the leave request and the certificate
and 1 for the advance and the overtime. Slice 1 moves the advance to 2. Slice 2 moves the overtime to 2, and every type then
returns 2. No other version code changes. `storeUnsigned()` already writes the type's version (`PdfExports.php:394`), and
`RenderPdf::html()` already refuses a row of another version before it calls `view()` (`app/Modules/Pdf/Application/RenderPdf.php:87-89`, `:100`).
Moving a type to 2 also enrols its view in `HrFormViewsTest` (`tests/Feature/HrFormViewsTest.php:17-27`).

### The copy marker and the pay keys are one fact

In a version 2 advance snapshot, `shows_pay` is true exactly when the key `salary` exists. Today's `snapshot()` already writes
both from one `$showsPay` (`app/Modules/Pdf/Application/Types/AdvanceRequestPdf.php:58`, `:61`). The pay gate keeps reading
`shows_pay` with missing counted as true, unchanged (`PdfExports.php:88`, `:167-169`, `:313-318`, `:321-333`). The view reads only
whether the key `salary` exists. `view()` refuses a snapshot whose two markers disagree, so the job fails `render_failed` and
nothing prints.

### Advance request snapshot, version 2

The keys stay exactly those of version 1. A key the page no longer prints is still written. It is simply not printed.

| Key | Source | Limit |
|---|---|---|
| `name_ar` | `EmployeeService::show()` on HR's copy, the six-column Eloquent read on the manager's copy (`AdvanceRequestPdf.php:52-53`). | `LIMITS`. A record value over its limit answers 422 at snapshot time, only if the measured limit falls below the column's 255 (`database/migrations/2026_10_16_000001_create_employees_tables.php:14`). |
| `name_en` | The same reads. | Not printed under the Arabic-only default. No limit. |
| `code` | The same reads. | `unsignedInteger` (employees migration :13), at most 10 digits. No limit. |
| `department` | The same reads. Null allowed (:22). | As `name_ar`. |
| `gender` | The same reads. | Enum. |
| `job_title` | Typed at Generate. | `LIMITS` through `rules()`. |
| `reason` | Typed at Generate. | `LIMITS` through `rules()`. |
| `repayment_method` | Typed. `receipts`, `cash` or `salary_deduction`. | Three fixed choices. |
| `previous_advance` | Typed. True, false or null. Always null on the manager's copy (`PdfManagerAdvanceTest.php:102`). | None. |
| `finance_remarks` | Typed. Always `''` on the manager's copy. | `LIMITS` through `rules()`. |
| `shows_pay` | `$showsPay` (`PdfExports.php:60`). | Boolean. |
| `hire_date` | The employee record. Null allowed. | Fixed width. |
| `amount` | `attendance_requests.amount`, a decimal string from a money column (attendance requests migration :20). | Printed `bcround(…, 2)`. Its widest form is in the `long` case. |
| `salary` | On HR's copy only, the salary in force on the request date (`AdvanceRequestPdf.php:61`). Null for an employee with no salary in force, such as a day laborer. | Printed `bcround(…, 2)` or «غير متاح». |
| `advance_request_id`, `request_date` | The request row. | Not printed, and a fixed-width date. |

The manager's copy is this table without `salary`, which leaves 15 keys, `name_en` included. A test pins that exact list (section 9).

### Overtime request snapshot, version 2

The keys stay exactly those of version 1 (`app/Modules/Pdf/Application/Types/OvertimeRequestPdf.php:43-51`).

| Key | Source | Limit |
|---|---|---|
| `name_ar` | `EmployeeService::show()` (:43) | As on the advance. |
| `name_en` | The same read | Not printed under the Arabic-only default. No limit. |
| `code` | The same read | At most 10 digits. No limit. |
| `department` | The same read. Null allowed. | As on the advance. |
| `gender` | The same read | Enum. |
| `job_title` | Typed at Generate | `LIMITS` through `rules()`. |
| `reason` | Typed at Generate | `LIMITS` through `rules()`. |
| `checkout_time` | The request's `out_time` (:48) | Printed «HH:MM». |
| `minutes` | The request row (:49). Between 1 and 960 by a check constraint (attendance requests migration :33). | Printed in words. Its widest form is in the `long` case. |
| `overtime_request_id`, `request_date` | The request row | Not printed, and a fixed-width date. |

### Typed fields at Generate

The rules stay those of today, with each maximum read from the type's `LIMITS` instead of a literal.

| Form | Field | Rule today |
|---|---|---|
| Advance | `job_title` | required, max 160 (`AdvanceRequestPdf.php:25`) |
| Advance | `reason` | required, max 300 (:26) |
| Advance | `repayment_method` | required, `in:receipts,cash,salary_deduction` (:27) |
| Advance | `previous_advance` | nullable boolean (:28) |
| Advance | `finance_remarks` | nullable, max 300 (:29) |
| Advance, overtime | `paper_decision_date` | `missing` (:30, `OvertimeRequestPdf.php:26`) |
| Overtime | `job_title`, `reason` | required, max 160 and 300 (`OvertimeRequestPdf.php:24-25`) |

160 and 300 are today's rules, not printable limits. Slices 1 and 2 measure the printable limit of each field (section 7).

### View data

`RenderPdf::html()` passes `snapshot`, `serial`, `signature` and `feminine` and the font data URLs, as today
(`RenderPdf.php:102-111`). Each view sets `@php($paper = 'frame-logo')`.

| Form | `view()` returns |
|---|---|
| Advance | `title` «طلب سلفة», `logo` (`FilePdfAssets::asset('letterhead/logo.png', 'image/png')`, the certificate's pattern at `ExperienceCertificatePdf.php:75`), `requestDate` and `hireDate` (`ArabicFormDate::onDay()`, `hireDate` null when the record has none), `amount` (`bcround`, 2 decimals), `salary` (`bcround` or null) |
| Overtime | `title` «طلب عمل إضافي», `logo`, `workDate` (`onDay()`), `checkout` («HH:MM», as today at `OvertimeRequestPdf.php:65`), `duration` (`ArabicServiceDuration::hoursAndMinutes()`, as today at :66) |

`plainPaper` and `showsPay` leave the view data. No view reads `shows_pay`.

### Printable limits and value sizes

Each form declares its limits once, in a class constant keyed by snapshot key, `AdvanceRequestPdf::LIMITS` or
`OvertimeRequestPdf::LIMITS`. They are per form, not shared, because the advance has more rows than the overtime and its free
text gets less room. No number is fixed here. Slices 1 and 2 each measure theirs (section 7).

There is no value size. Both designed forms print every value at the family's one size, and the limits keep the page whole. No
`ValueSize` caller is added.

## 4. Module map and signatures

Bodies are pseudocode or `not implemented`. No body here is code to copy.

### Domain

```php
// app/Modules/Pdf/Domain/PdfType.php (edit)
/** The layout new rows of this type are made with. */
public function templateVersion(): int; // Slice 1: the advance joins 2. Slice 2: every type returns 2.
```

### Application

```php
// app/Modules/Pdf/Application/Types/AdvanceRequestPdf.php (edit; normalise(), subjectColumn(), approval(), signable() unchanged)
/** Printable limits by snapshot key (option A). Measured by the smoke's long case in Slice 1. */
public const LIMITS = [/* job_title, reason, finance_remarks, and name_ar and department if measured below 255 */];

public function rules(): array; // each max from LIMITS; repayment_method, previous_advance, paper_decision_date unchanged

/** Unchanged keys. Refuses a record value over its limit with 422 errors.form_value_too_long, only if a record limit is below 255. */
public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array
{
	// as today (AdvanceRequestPdf.php:45-63)
	// then, only if LIMITS holds name_ar or department: for each, if mb_strlen(value) > limit, throw the 422 under that field
	throw new \LogicException('not implemented');
}

/** Refuses a snapshot whose copy markers disagree. Never prints a guess. */
public function view(array $snapshot): array
{
	// if (shows_pay, missing counted as true) differs from whether the key salary exists: throw RuntimeException
	// return ['pdf.advance-request', the view data of section 3]
	throw new \LogicException('not implemented');
}

// app/Modules/Pdf/Application/Types/OvertimeRequestPdf.php (edit)
public const LIMITS = [/* job_title, reason, and name_ar and department if measured below 255 */];
public function rules(): array;                 // each max from LIMITS
public function snapshot(string $subjectId, array $fields, ?string $scope, bool $showsPay): array; // as today, plus the same record refusal
public function view(array $snapshot): array;   // ['pdf.overtime-request', the view data of section 3]

// app/Modules/Pdf/Application/RenderPdf.php (edit in Slice 3): html() drops the 'font' and 'boldFont' entries (:105-106).
// app/Modules/Pdf/Application/Types/PdfDocument.php (edit in Slice 3): the docblock at :37 names pdf.page, not pdf.layout.
```

`LeaveRequestPdf` is not edited. Its own refusal loop (`LeaveRequestPdf.php:68-75`) stays as it is. If a record limit is
needed, each new form refuses inline with one neutral key, so the step adds a second way to refuse a record value and no shared
helper. The third user is the trigger to extract one.

### Shared contracts

```php
// app/Support/Localization/ArabicFormDate.php (edit, additive; format() and spaced() unchanged)
/** «يوم {weekday} الموافق {d / m / Y}م» for a designed form's date row, printed as one value. */
public static function onDay(string $date): string;
```

`onDay()` has two callers, both new. Whether it may print inside one `<bdi>` is unverified (section 12). The helper's own
docblock says of the spaced date «Never wrap it in one <bdi>» (`app/Support/Localization/ArabicFormDate.php:21`).

### Lang

`lang/ar/errors.php` and `lang/en/errors.php` gain `form_value_too_long`, naming the field and the limit and no form, only if a
measured record limit falls below 255. The leave's two keys (`lang/ar/errors.php:8-9`) are leave-worded and stay unchanged. No
PDF label goes through a lang key. Labels stay Arabic literals in Blade, as the approved leave and certificate have them. The
i18n rule of `docs/coding-standards.md:151` is the frontend's react-i18next rule.

### Views and components

| File | Change |
|---|---|
| `resources/views/pdf/page.blade.php` | Edit. A third paper value, `frame-logo`. The frame CSS (:18-19) and the `.paper` div (:54) are emitted for `frame` and `frame-logo`. A block guarded by `@if ($paper === 'frame-logo')` at column 0 holds the family CSS (logo box, `main` padding, base size, row gap, `h1`, `h2`, `.choices`, and the CSS of `x-pdf.line` and `x-pdf.sign-line`), and in `<body>` the logo `<img>` and `<h1>{{ $title }}</h1>` at the top of `<main>`. The leave's and the certificate's HTML must not change by one byte. |
| `resources/views/components/pdf/line.blade.php` | New. Props `label`, `value` = null. |
| `resources/views/components/pdf/sign-line.blade.php` | New. Prop `label`. |
| `resources/views/pdf/advance-request.blade.php` | Rewrite. `@extends('pdf.page')`, the rows of section 5. |
| `resources/views/pdf/overtime-request.blade.php` | Rewrite. Same file name, so `HrFormViewsTest` finds it by type. |
| `resources/views/pdf/layout.blade.php`, `resources/views/pdf/attendance-request-css.blade.php` | Deleted in Slice 3. |

The six existing components (`field`, `blank`, `dots`, `choice`, `pair`, `signature`) are not edited.

### Assets

Slice 3 deletes `resources/pdf/fonts/ibm-plex-sans-arabic-arabic-600-normal.woff2`, `ibm-plex-sans-arabic-arabic-700-normal.woff2`
and `LICENSE-IBMPlexSansArabic.txt`. The logo stays `resources/pdf/letterhead/logo.png`, shared with the certificate. Nothing is
downloaded.

### Tests, smoke and tools

| Path | Change |
|---|---|
| `tests/RendersHrForms.php` | New trait, beside `tests/AttendanceFixtures.php`. `html(string $id): string` runs `RenderPdf` with a mocked renderer and returns the HTML. It replaces the copies at `HrLeaveRequestFormTest.php:377`, `HrExperienceCertificateTest.php:276`, `PdfManagerAdvanceTest.php:431` and the inline blocks in `PdfApiTest.php`. `HrAdvanceRequestFormTest::render()` calls `handle()` twice on purpose (:225-226), and its rewrite keeps the second call. |
| `tests/Feature/HrLeaveRequestFormTest.php`, `tests/Feature/HrExperienceCertificateTest.php` | Only the `html()` helper moves to the trait. No assertion changes. |
| `tests/Feature/HrHtmlIdentityTest.php` | New. Renders the leave `female` and the certificate `female` fixtures, unsigned, through the mocked renderer and pins each HTML's sha256, captured on the base before any shell edit. |
| `tests/Feature/HrFormViewsTest.php` | The non-empty assertion (:43) counts `$snapshot[` in echoes or component attributes. New tests render `x-pdf.line` empty and filled and `x-pdf.sign-line` with `Blade::render`, and check that the advance view source never contains `shows_pay` or `showsPay`. |
| `tests/Feature/PdfManagerAdvanceTest.php` | `SALARY_PHRASES` (:32) stays the list forbidden on the manager's HTML. In the same test, each case requires a pair on HR's HTML. The pair is the salary label for the employee's gender and the figure, or «غير متاح» when the salary is null. `MANAGER_KEYS`, the exact sorted key list. A day-laborer pair for «غير متاح». The no-pay read test (:85-116) and every list, show, download, retry and supersede negative stay as they are. |
| `tests/Feature/HrAdvanceRequestFormTest.php` | `render()` (:218-227) asserts the Arabic wording, the dates, one `<img` (the logo) and no «Loan». |
| `tests/Feature/HrOvertimeRequestFormTest.php` | `render()` (:159-168) asserts the same for the overtime. |
| `tests/Feature/PdfApiTest.php` | The version pins (:151-160). The Plex test (:281-299) narrowed to the overtime in Slice 1 and deleted in Slice 2. |
| `tests/Unit/ArabicFormDateTest.php` | `onDay()`. |
| `tests/Smoke/render-hr-form.php` | Setup honours employee type, gender, the typed fields from `values`, repayment, `previous_advance`, remarks and a null hire date for the request forms. The advance case renders two runs, `hr` and `manager`. The `advance-request-no-pay` form name goes. A request form's `long` run uses share 1 and the type's `LIMITS`. |
| `scripts/smoke-hr-forms.sh` | `absent` matched through `flat` on `$haystack`. One `salary` array per gender, required on the `hr` run and forbidden on the `manager` run of the same invocation. Phrases hold wording only. `fonts='MarkaziText-Bold'` for both forms from their slices. The `PDFTOTEXT`, `PDFINFO` and `PDFFONTS` overrides (:25-30) deleted. |
| `scripts/pdf-measure.py` | `check` gains the `frame-logo` rules for `advance-request` and `overtime-request` (section 9). It still refuses any other form name. |
| `frontend/src/components/PdfPanel.tsx`, `PdfPanel.test.tsx` | The advance and overtime maxima from the measured `LIMITS`. They get their own job title field instead of the shared one at 160 (`PdfPanel.tsx:36`). `SPEC` (`PdfPanel.test.tsx:28-33`) mirrors them. |
| `backend/CLAUDE.md` | The smoke paragraph (:17-20) names the runs and adds `check` for the two forms. It names neither `advance-request-no-pay` nor the Poppler overrides today. |
| `docs/hrms-module-plan.md` | The Step 4 status line. |

## 5. Layout components and the rule each one enforces

Every rule below is a design proposal. None is approved. Each number in this section is an estimate, not rendered, until the
first render of Slice 1 and the owner's approval at Gate 4.1.

| Construct | Rule it enforces | Where it lives |
|---|---|---|
| `frame-logo` family | The designed look lives in one block, so the two views carry no CSS. The frame is the leave's frame (inset 24 pt, outer 2.9 pt, inner 0.5 pt at 0.9 pt, `page.blade.php:18-19`). The logo stands in one box, the title prints once from `title`, and the document title and the printed title are one value. | The guarded block in `page.blade.php` |
| `x-pdf.line` | A designed row stands at the right margin and spans the line. With a value, the label, the value in `<bdi>`, then the shell's `.fill` leader to the left edge. With no value, the label, then the same `.fill` leader. An empty row ends on the same left edge as a filled one, with no per-label dot count. Every typed value of a designed form goes through it. | `resources/views/components/pdf/line.blade.php` (new), its CSS in the family block |
| `x-pdf.sign-line` | A hand-signed line. The label and the `.fill` leader on the right half, «التاريخ/ ‥ / ‥ / 20م» at the left edge, so every hand date on the page stands in one column. The date blanks are two `x-pdf.dots` runs at the default pitch, never spaces or underscores. | `resources/views/components/pdf/sign-line.blade.php` (new) |
| `x-pdf.choice` (unchanged) | A choice ends at its circle. The repayment choices, «أوصي بقبول السلفة», «موافق» and «غير موافق» are circles, the marked one filled. | `choice.blade.php:2`, CSS at `page.blade.php:43-46` |
| Section titles | A plain `<h2>`. | The view |

`x-pdf.line` does not replace `x-pdf.field`. `field` is the leave's left-standing slot at the company's measured x
(`page.blade.php:32`), and it borrows `.v` and `.w` from the view (`field.blade.php:2`). Editing it would touch the approved leave.
`line` reuses the `.fill` leader markup, so the leader is still written once in CSS (`page.blade.php:40-41`). `x-pdf.pair` cannot
hold a `line`, because its halves are `<p>` elements (`pair.blade.php:2`). Components are written with no whitespace between
tags, as spec 3R section 12 requires.

### The advance view, row by row

The rows follow the draft wording table, section ١-أ, top to bottom. «m/f» marks a label that changes with the employee's gender.

| Position | Construct | Content |
|---|---|---|
| أ١ | Shell | The serial in the margin (`page.blade.php:63`) |
| أ٢ | Family `h1` | «طلب سلفة» |
| أ٣ | `x-pdf.line` | «التاريخ/» and `requestDate` |
| أ٤ to أ٧ | `x-pdf.line` | «الاسم/», «رقم الموظف/» m/f, «القسم/», «الوظيفة/» with their snapshot values |
| أ٨, أ٩ | `x-pdf.line` | «مبلغ السلفة/» and `amount`, «سبب السلفة/» and the reason |
| أ١٠ to أ١٣ | `h2`, then one line of `x-pdf.choice` | «طريقة التسديد», the three repayment choices, the recorded one marked |
| أ١٤, أ١٥ | `x-pdf.sign-line` | «توقيع الموظف/» m/f with the hand date |
| أ١٦ to أ١٩ | `h2`, a choice, `x-pdf.sign-line` | «رأي المدير المسئول», «أوصي بقبول السلفة», «التوقيع/» |
| أ٢٠ | `h2` | «قسم الشؤون المالية والإدارية» |
| أ٢١ | `x-pdf.line`, only when the snapshot has the key `salary` | «راتب الموظف/» m/f and `salary`, or «غير متاح» when it is null |
| أ٢٢ to أ٢٤ | `x-pdf.line` and a choice line | «تاريخ التعيين/», «هل توجد سلفة سابقة؟» with «نعم» and «لا» as choices, «ملاحظات/» |
| أ٢٥ | `x-pdf.line` with no value | «توقيع المالية/» |
| أ٢٦ to أ٣٠ | `h2`, two choices, `x-pdf.sign-line` | «مدير الشركة», «موافق», «غير موافق», «التوقيع/» |

### The overtime view, row by row

| Position | Construct | Content |
|---|---|---|
| ع١, ع٢ | Shell, family `h1` | The serial, «طلب عمل إضافي» |
| ع٣ to ع٦ | `x-pdf.line` | «الاسم/», «رقم الموظف/» m/f, «القسم/», «الوظيفة/» |
| ع٧ to ع٩ | `x-pdf.line` | «تاريخ العمل/» and `workDate`, «وقت الانصراف/» and `checkout`, «مدة العمل الإضافي/» and `duration` |
| ع١٠, ع١١ | `h2`, then a paragraph | «سبب العمل الإضافي», the reason in `<bdi>`, whitespace collapsed so a typed line break adds no line the limit does not count |
| ع١٢ | `x-pdf.sign-line` | «توقيع الموظف/» m/f, new on this form |
| ع١٣ to ع١٦ | `h2`, three `x-pdf.sign-line` | «التوقيعات», «المدير المسئول/», «الموارد البشرية/», «مدير الشركة/» |

### Layout numbers

All are estimates, not rendered. The first render decides each, and the owner's approval at Gate 4.1 fixes them for both forms.

- Base size 16 pt, the size the shell's `.fill` leader already assumes (`page.blade.php:40`). Estimate, not rendered.
- Logo top-left inside the frame, about 165 x 31.8 pt with its left edge about 1.75 cm from the page edge. These are the
  docx extent and indent of the company's «نموذج انذار», the only company form that is framed and carries this logo (NOTES
  `how-references.md` section 2.4, not re-measured here). Estimate, not rendered.
- The circle size, the gap, the row gap, the `main` padding and the `h1` and `h2` sizes are not chosen yet. The Slice 1 build
  agent chooses them at the first render.

## 6. Rows issued before this PR

The rule stays Step 3's. A row renders and retries only in the layout version it was made for. A stored file is never rendered
again. Both types move to version 2 in the same deploy, because the step ships as one PR. All advance and overtime rows are
`stage = unsigned` (`PdfType.php:21`).

| Version 1 row | After deploy | What HR sees |
|---|---|---|
| `ready` | Never touched by the worker. Download streams the stored file (`app/Modules/Pdf/Presentation/PdfController.php:84-96`). Deleting `pdf.layout` changes nothing for it. | View and Download as today, in the old look. |
| `pending`, no file on disk | The worker refuses it at `RenderPdf.php:87` three times, then `failed` with `render_failed`. | Failed, no action (`frontend/src/pages/hr-forms.tsx:116`, `PdfPanel.tsx:209`). |
| `pending`, file already on disk | Marked ready with the file it has, because `RenderPdf.php:45` skips `html()` and so the version check. It is rare, after a crash between the write and the status update. | Ready, old look. |
| `failed` | `retryable()` answers 409 after the 403 and 404 gates (`PdfExports.php:301-303`). | Loses the Retry button. |
| Any, for a caller who may not see it | 404 or 403 first. The pay gate never reads `template_version`, so an old HR copy stays hidden from a site manager. | Unchanged. |

HR fixes a failed or stuck old row by generating again. The new copy takes a new serial, version 2 and `regenerated_from_id`
(`PdfExports.php:88-90`). In `PdfPanel` the new copy of the same pay kind becomes the current row, and the old one moves under
«earlier» (`PdfPanel.tsx:112-119`, `:139`).

The owner approved this rule for the leave request and the certificate. It has not been put to the owner for these two forms.
It is an owner question with the Step 3 rule as its default (section 14).

### Deploy note (PR body, run by whoever deploys)

1. Before the deploy, let the `pdf` queue drain, so pending version 1 rows render in the old look on the old worker.
2. After the deploy, run `docker compose restart worker-pdf`. An old worker refuses every version 2 row.
3. Run the listing below and show it to HR. HR generates each listed form again.
4. If Slice 1 or Slice 2 sets a record limit below 255, count the employees whose `name_ar` or `department` is over it. Their
   request forms answer 422 until HR shortens the record.

Read-only listing, not run:

```sql
select form_type, serial_number, employee_id, status,
	coalesce(snapshot->>'shows_pay', 'true') as hr_copy, created_at
from hr_form_exports u
where form_type in ('advance_request', 'overtime_request') and template_version = 1
	and stage = 'unsigned' and deleted_at is null and status <> 'ready'
	and not exists (select 1 from hr_form_exports r where r.regenerated_from_id = u.id)
order by form_type, serial_number;
```

The signed join of the Step 3 listing is not needed, because neither form is ever signed.

## 7. Printable limits (option A)

The rule. Every value at its limit keeps the form on one A4 page, with at least one line of room above the inner frame. A value
over its limit is refused at Generate with a message. It is never shrunk without bound and never spilled to a second page.

Where each limit is declared and validated:

- A typed value. Declared in the type's `LIMITS`, validated by `rules()` at the API boundary, answered as a 422 field error
  under `fields.{key}`. `frontend/src/components/PdfPanel.tsx` mirrors the maxima by hand, and `PdfPanel.test.tsx` `SPEC` checks
  the mirror, as for the leave.
- A record value (`name_ar`, `department`). Declared in the same `LIMITS` only if the measured limit is below the column's 255.
  Validated in `snapshot()` before any row or serial is written, answered as 422 `errors.form_value_too_long` under the field.
- A column-bounded value (`code`, `amount`, `salary`, the dates, the duration). No limit. The widest form of each is in the
  `long` case.

How a slice measures a number:

1. The `long` case cuts every `LIMITS` key from a realistic pattern (Arabic words, Latin, digits, brackets), as the leave's
   `long` does (`tests/Smoke/render-hr-form.php:59-64`), at share 1. It puts the amount at `999999999999.99`, the widest
   2-decimal form of a `decimal(18, 6)` money column, and the salary at the same width with other digits, `888888888888.88`,
   so the salary check tests the salary's own figure. The code is 2147483647, the largest `unsignedInteger` on PostgreSQL,
   set by a direct update after `EmployeeService::create`, which issues the code itself (`EmployeeService.php:128`). The
   overtime's minutes are at the count with the longest words.
2. The build agent starts from today's rules (160 for the job title, 300 for the free text, 255 for the record values) and
   renders both copies.
3. If `long` is not one page or `pdf-measure.py check` fails at those limits, the slice stops and the owner chooses between
   tighter limits and a layout change (section 10, Slice 1 step 1). The build agent never lowers a limit itself.
4. The number goes into the slice report with the render that proves it. Slice 1 does this before Gate 4.1, Slice 2 before
   Gate 4.2.

Any number written before that measurement is an estimate, not rendered.

## 8. Smoke scenarios

`tests/Smoke/render-hr-form.php` keeps one `CASES` table. Every new case says `'twin' => false` until the owner approves its
render, because `DEFAULTS['twin']` is true (:32). The clock is pinned per case by `HRMS_SMOKE_TODAY` as today (:109).

### Advance request

Each case renders two runs in one invocation and one database. The `hr` run is generated by HR and the `manager` run by a site
manager whose site is the worker's home site. The `manager` run reuses the `hr` run's employee and attendance request, so the
two copies are of the same request. Today's `setup` creates a new employee and request per run (`render-hr-form.php:128-153`),
so the driver changes here. Each run lands in `advance-request/<case>/<run>/unsigned.pdf`.

| Case | Employee | Values | What it proves |
|---|---|---|---|
| `female` | Female permanent worker, salary 9000 | The default values, repayment `cash`, `previous_advance` false, remarks set | The feminine labels. The salary label and figure on `hr`, absent on `manager`. |
| `male` | Male permanent worker | `MALE` values | The masculine labels. The masculine salary label on `hr`, absent on `manager`. |
| `day-laborer` | Female day laborer, no salary in force | Default values | «غير متاح» with the salary label on `hr`, neither on `manager`. |
| `empty` | Female, no department, no hire date | `previous_advance` null, remarks empty | The empty rows end on the leader's left edge. No choice of «نعم» or «لا» is marked. |
| `long` | Male, every value at its limit | Section 7 | One page with room above the frame, on both copies. |

The manager's copy is always without finance values, because `PdfExports::create` drops them (`PdfExports.php:61-64`).

### Overtime request

One run per case (`.`), generated by HR. A site manager never generates the overtime (`PdfType::ownScope()`, `PdfType.php:26-29`).

| Case | Employee | Values | What it proves |
|---|---|---|---|
| `female` | Female office employee | The default values, 95 minutes, checkout 17:35 (as today, :149) | The feminine label, the duration words, the time. |
| `male` | Male | `MALE` values | The masculine labels. |
| `empty` | Female, no department | Default values | The empty department row ends on the leader's left edge. |
| `long` | Male, every value at its limit, the widest duration | Section 7 | One page with room above the frame. |

The overtime gets no day-laborer case. The employee type changes nothing it prints.

### Phrases and the salary arrays

`phrases` per form hold wording only, as the leave's do (`scripts/smoke-hr-forms.sh:20`), written as Poppler extracts a correct
Markazi page from the first real render. Gendered wording and case values are checked in PHPUnit on the HTML. Today the advance
phrases hold a case value («سارة مثال للاختبار», :16), which is wrong for `male` and `day-laborer`.

The driver prints each case's gender and expected salary text, as it prints `twin` today. The smoke then holds one `salary`
array per gender. It holds the salary label as Poppler extracts it for that gender, and the figure, or «غير متاح» for the day
laborer.
The `hr` run requires the array and the `manager` run of the same invocation forbids it, through the same `flat` matcher on
`$haystack`. So every phrase that guards the manager's copy is proven extractable from HR's copy of the same case in the same run.
The bare stem «راتب» is never a guard phrase, because «يخصم شهريًا من الراتب» prints on both copies.

### Every case checks

One A4 page. `pdffonts` shows only `MarkaziText-Bold`, embedded. The title ends «الرقم المسلسل N». The phrases. Then the golden
compare when `HRMS_SMOKE_GOLDENS` names a folder and the case has a twin, otherwise `pdf-measure.py check` (section 9).

## 9. Verification

### Tests first

One build agent per slice writes the tests red before the code. The renderer is mocked, so these prove markup, wording and
data, never place.

- `HrHtmlIdentityTest` pins the HTML hashes of the leave `female` and the certificate `female`, captured on the base. It freezes the clock with
  `AttendanceFixtures::cairo()` (`tests/AttendanceFixtures.php:93-96`), as the two form tests already do
  (`HrExperienceCertificateTest.php:30`, `HrLeaveRequestFormTest.php:30`), and fixes every printed value (names, national ID,
  dates, hire date). The serial is deterministic per test (`PdfExports.php:387-390`). It renders the unsigned copies only, so no
  signature bytes enter the hash.
- `PdfManagerAdvanceTest` gains or keeps these tests.
  - `MANAGER_KEYS` is the exact sorted list of the manager's 15 keys. Any new key on that copy fails with no render, pay or not.
  - `SALARY_PHRASES` stays the list forbidden on the manager's HTML. The constant holds both genders' labels, so it can never
    be present whole on one copy. In the same test, each case requires a pair on HR's HTML. The pair is the salary
    label for the employee's gender and the figure, or «غير متاح» when the salary is null.
  - A day-laborer pair asserts «غير متاح» and the label present on HR's HTML and absent on the manager's.
  - The no-pay read test (:85-116, no query on `employee_pay_changes`, no `select * from "employees"`) stays unchanged.
  - `test_previous_advance_is_optional_and_prints_blank` (:258-268) asserts that neither «نعم» nor «لا» is marked, instead of
    today's «نعم / Yes» strings.
- `AdvanceRequestPdf::view()` refuses a snapshot with `shows_pay` false and a `salary` key, and one with `shows_pay` true and no
  `salary` key.
- `HrFormViewsTest` holds the rules of section 5 and the widened non-empty assertion. `x-pdf.line` empty prints the label and the
  `.fill` leader and no `<bdi>`. Filled, it prints `<bdi>`, then the leader whose first five periods are one `nowrap` unit.
  `x-pdf.sign-line` prints its date run at the left. The advance view source never contains `shows_pay` or `showsPay`.
- `HrAdvanceRequestFormTest` and `HrOvertimeRequestFormTest` assert the wording per gender (the table as approved at Gate 4.0),
  each value in `<bdi>`, the
  dates, one `<img`, the form rule maxima from `LIMITS`, and a record value over a sub-255 limit answering 422 with no row.
- `PdfApiTest` pins version 2 for the advance from Slice 1 and for the overtime from Slice 2.
- `PdfApiTest` gains `test_a_version_1_advance_row_is_view_only_and_its_hr_copy_stays_hidden` in Slice 1 and
  `test_a_version_1_overtime_row_is_view_only` in Slice 2, each red first and modelled on
  `test_a_version_1_leave_row_is_view_only` (:243). A version 1 row still downloads, and once failed it lists no action and
  answers 409 to retry. The advance's version 1 HR copy stays 404 to a manager on show, download and retry. Neither test
  covers approve, because neither form is signed.
- `ArabicFormDateTest` covers `onDay()`.
- `PdfPanel.test.tsx` mirrors the new maxima.

### The salary leak needs two mistakes, each caught without a render

A manager reads only a row whose `shows_pay` is false (the gates, unchanged). For a salary figure to print on such a row, its
snapshot must hold `salary`. That needs a pay read on the manager's path, which the no-pay read test catches, and the key in the
no-pay branch, which `MANAGER_KEYS` catches. A view that ignored the key and printed the row anyway would print the label with
«غير متاح». The `SALARY_PHRASES` absence test with its per-case HR pair catches that on HTML, and the coupled smoke array
catches it on the real PDF.

A mutation run proves that the guards fail when they should. In Slice 0, on today's view, and again in Slice 1 on the new view, the build agent makes
the salary row print unconditionally, without committing. PHPUnit and the smoke's `manager` run must both turn red.

### Real-render smoke and goldens

With no company paper, no pixel reference exists for either form before the owner approves a render. Nothing in the tooling
can stand in for the owner's eye. Each form is proven in three layers until then:

1. Text. Every printed line matches the wording table (as approved at Gate 4.0), by PHPUnit on the HTML
   and by smoke phrases on the PDF text.
2. Measured layout rules in `pdf-measure.py check` for the two forms. Every rule below is new. Today's `check` has none of them
   (`scripts/pdf-measure.py:279-329`), and every threshold is an estimate, not rendered, until the first render sets it:
   - The frame stands at its inset, and every word box is inside the inner frame.
   - Exactly one image stands inside the logo box, and no word box overlaps it.
   - The page is one A4 page, with at least `ROOM` (one line) of white between the lowest word and the inner frame.
   - No two words of a row are closer than 1 pt, except a value and its leader (today's rule, `pdf-measure.py:283-288`).
   - On each `x-pdf.line` row, after a value there is no dot or at least five, the last dot stands on the rows' left edge within
     0.1 pt, and 0.7 to 0.9 pt of box white separates the value from its first dot (the leave's approved rule,
     `pdf-measure.py:289-310`, reused).
3. The owner's eye at Gate 4.1 and Gate 4.2, with each image's `check` line beside it, looping until approved.

The render the owner approves at Gate 4.1 becomes the advance's golden for every later slice and for Slice 3. The render
approved at Gate 4.2 becomes the overtime's golden for Slice 3. A golden passes as in Step 3, when `pdf-measure.py compare`
reports identical within 0.10 pt and 0 changed pixels. The approved PDFs go to NOTES `baseline/approved/<form>/<case>/<run>/unsigned.pdf`
with an `INDEX.tsv` row each (commit, Chromium build). They stay outside the repo. The smoke compares only when
`HRMS_SMOKE_GOLDENS` names a folder.

The leave request and the certificate are proven in every commit by `HrHtmlIdentityTest` (bytes, no Chromium), and by the 46
twins in S3N `baseline/approved/` in every commit that edits the shell, a component, the smoke driver, the smoke, `pdf-measure.py`
or `RenderPdf.php`. Those cases run through the same files. Before the first compare the runner checks that `hrms-php` runs
Chromium 156.0.8078.79. If not, it reports and stops, as in Step 3.

### What the proof cannot show

- That the design matches a company paper form. None exists. The owner's approval is the reference.
- That a render looks right before the owner sees it. `check` measures rules, not taste.
- Ink. Word boxes are Poppler glyph boxes.
- Values outside the scenario set.
- A different Chromium build. A rebuilt image may move glyphs, and the compare reports it, rightly.
- That the other developer can rerun the pixel proof. The goldens are not in the repo.

## 10. Slices and gates

One PR into `main` for the whole step. One build agent and one backend runner at a time. Each numbered step is one commit that
leaves the full suite green. An independent verifier, which changes nothing, runs each step's check. The controller commits by
explicit path, with no rebase.

Two deviations from the owner plan. The plan marks 4a and 4b as parallel (owner plan :150-151). Here they run in sequence,
because there is one backend runner and both edit `PdfApiTest`, the smoke's case block and the shell family. The plan puts gate
images under `.claude/gate-pdf-N/` (owner plan :167). Here they go to NOTES beside the goldens, as Step 3's did, so no gate image
or golden enters the repo.

### Slice 0, groundwork. Nothing printed changes.

1. PHPUnit groundwork. The `RendersHrForms` trait and its migrations (test code only). `HrHtmlIdentityTest`, with its hashes
   captured on the base before any shell edit. `MANAGER_KEYS` (15 keys today). `SALARY_PHRASES` forbidden on the manager's HTML,
   and in the same test the case's salary pair required on HR's HTML. The check is PHPUnit, with no assertion of an existing
   test weakened.
2. Proof tools. `absent` through `flat` on `$haystack`. The Poppler overrides deleted. The driver honours employee type and the
   typed fields from `values`, and prints each case's gender and salary text. Phrases carry wording only. The advance's `hr` and
   `manager` runs with the coupled `salary` arrays, derived from today's Plex render. The advance cases `female`, `male`,
   `day-laborer` and `empty` and the overtime cases `female`, `male` and `empty` join `CASES` here on the old views, so the new
   driver code runs in this slice and an unverified day-laborer creation fails here, not at Gate 4.1. The driver sends
   `daily_wage` instead of `salary` for a day laborer (`EmployeeService.php:597-605`). `check` opened to the two form names with
   the rules of section 9 whose constants do not depend on the design. The mutation run on today's view. The check is the 46
   twins identical and the no-twin leave and certificate cases (`sick`, `empty`, `leader-1` to `leader-4`, `halves-full`) passing
   `check`. The advance and overtime cases render on the old views and pass their phrases and arrays. `fonts` stays empty for
   them, so `check` does not run on either form in this slice (`smoke-hr-forms.sh:58`, `:86`). The old Plex views would fail the
   allow-list. This step proves only that the leave and certificate cases still pass.
3. The shell family and the new components. The guarded `frame-logo` block, `x-pdf.line`, `x-pdf.sign-line`, their
   `HrFormViewsTest` renders. No view uses them yet. The check is `HrHtmlIdentityTest` unchanged, PHPUnit, pint, PHPStan,
   deptrac and the 46 twins identical.

**Gate 4.0** runs beside Slice 0, in Arabic, with no images. The owner answers the wording table and the content questions of
section 14. Slice 0 starts without the answers, and Slice 0 step 3 may be redone for section 14 questions 1, 8, 9 and 10.
Slice 1 waits for the answers, because four of them change the advance's rows.

### Slice 1, the advance request, both copies

1. Fit measurement first. This step commits nothing. In the same working tree, the build agent drafts the advance view and a
   provisional `LIMITS` at today's rules (160, 300 and 255), renders the `long` case once on both copies as a scratch render, and
   writes a fit report. If the page does not fit one A4 page at 16 pt with those limits, the slice stops and the owner chooses
   between tighter limits and a layout change (section 12). If it fits, the draft becomes the start of step 2.
2. The advance at version 2. `onDay()`, the view, `AdvanceRequestPdf` (`view()` with the marker check, the view data),
   `PdfType`, the version pin, the version 1 advance test of section 9, the Plex test narrowed to the overtime, the two advance
   test files, smoke phrases from the first
   real render, `fonts` and the `check` constants from that render for the four advance cases already in `CASES`. One commit,
   because the version bump enrols the view in `HrFormViewsTest`. The mutation run on the new view. The check is PHPUnit, pint,
   PHPStan, deptrac, `HrHtmlIdentityTest`, every advance case through `check`, and the 46 twins if the family block or a
   component moved.
3. Limits. `LIMITS`, `rules()`, the record refusal and its key if needed, the frontend maxima and `SPEC`, the `long` case.
   The check is PHPUnit, vitest, and `long` on one page with `ROOM` on both copies.

**Gate 4.1** (owner, Arabic, images labelled in Arabic). HR's and the manager's copy of `female` side by side, HR's `male`, the
`day-laborer` pair, `empty`, and `long` on both copies, each with its `check` line. Each loop is a fresh build agent on the view
and the family block, then the same checks. After «أعتمد», every run of each approved case is saved to NOTES as a golden,
including the `male` and `empty` manager runs the gate does not show, because the twin flag is per case
(`render-hr-form.php:126`). Step 3 did the same with 25 goldens marked «not shown». A test-data commit then flips those cases to
`'twin' => true`.

### Slice 2, the overtime request

1. The overtime at version 2, with the same parts as Slice 1 step 2, the version 1 overtime test of section 9 included.
   `PdfType` returns 2 for every type. The Plex test is deleted. The three overtime cases already in `CASES` now run `check`.
2. Limits and the `long` case.

Each step is checked as in Slice 1, plus every advance golden identical, because a family or component change for the overtime
must not move the approved advance. **Gate 4.2** shows the overtime `female`, `male`, `empty` and `long`, with their `check`
lines. After approval, every run of each approved case is saved as a golden, as at Gate 4.1, and the cases flip to
`'twin' => true`.

### Slice 3, removal and the remaining debt. No owner gate.

Nothing printed changes, so the owner hears the result in the Arabic slice report and approves nothing new. One commit:

- Delete `resources/views/pdf/layout.blade.php` and `resources/views/pdf/attendance-request-css.blade.php`. The dead letterhead
  branch (`layout.blade.php:14-15`, `:28-31`) goes with the file.
- Drop `font` and `boldFont` from `RenderPdf::html()` (:105-106) and delete the two Plex woff2 files and their licence.
- Reword `PdfDocument.php:37`.

If the commit is ever split, the views go first and the fonts go with or after the `RenderPdf` edit. The fonts never go first,
because `FilePdfAssets::asset` throws on a missing file (`app/Modules/Pdf/Infrastructure/FilePdfAssets.php:15-18`) and all four
forms would fail. A pending version 1 row never reaches a deleted view, because the version check runs before `view()`.

The check is `git grep -n "pdf\.layout\|attendance-request-css\|PlexArabic\|ibm-plex" -- backend scripts` printing nothing,
and `find backend scripts -path backend/vendor -prune -o -iname '*plex*' -print` from the worktree root printing nothing. The
`find` reads file names on disk, which `git grep` cannot, and skips the git-ignored `backend/vendor`, where
`sebastian/complexity` matches. Then PHPUnit, `HrHtmlIdentityTest`, the 46 twins and every approved advance and overtime golden identical. Slice 3 does not touch
`frontend/src/index.css` or `frontend/public/fonts/*IBMPlex*`, the web UI's font.

### Closing

`docs/hrms-module-plan.md` Step 4 status, `backend/CLAUDE.md`, the deploy note in the PR body, then the `code-review` and
`security-review` skills (the pay gate). Then one PR. It merges only on the owner's word.

## 11. Alternatives rejected

- One shared request view fed by a row list built in PHP (runner B). It hides the layout behind a seven-kind row vocabulary that
  no other form uses, puts the copy difference in three places (a builder flag, a row mark, a refusal in `view()`), and fits a
  letter-style advance only with an eighth kind. Per-form Blade reads top to bottom like the leave a next agent opens first.
- Labels in `lang/{ar,en}/pdf.php`. It makes two ways to write a PDF label beside the approved forms' Arabic literals, and the
  English file prints nothing under the Arabic-only default.
- One shared limits constant for both request forms. Each form has its own page budget, and spec 3R section 13 rules out a
  shared limits file.
- A strict fourth pay reader in a row builder beside the three readers that count a missing key as true. One rule in four
  places, with the opposite default in one.
- The overtime first. The advance is denser and sets the family's base size and row gap. Built the other way, the advance could
  force a family change that moves an approved overtime golden, which needs a scratch fit render that leaves nothing behind.
- The logo and the CSS in each view. It needs no shell edit, but it rebuilds `attendance-request-css` inside two views and lets
  the two designed forms drift. The guarded shell block plus `HrHtmlIdentityTest` keeps the approved forms byte-identical.
- The view gating the salary row on `shows_pay`, as today (`advance-request.blade.php:39`). The print would then depend on a flag,
  not on whether the data exists.
- A `PrintableLimits` helper with the leave's loop moved onto it. It edits the frozen `LeaveRequestPdf` for two new callers.
- HR's copy reading identity through the manager's column list, and `name_en` dropped from both snapshots. It churns the snapshot
  keys, the replay match and `EmployeeService::show()`'s pay read (`app/Modules/Employees/Application/EmployeeService.php:146`) for
  no printed difference.
- Component CSS pushed with `@push` and `@once`. It puts shared geometry in style attributes and depends on `@once` state reset
  between jobs in a long-running worker, which nobody verified.

## 12. Risks and known limits

### The two riskiest unknowns

1. The advance may not fit one A4 page at 16 pt (the base size, an estimate, not rendered). The HR copy has about 25 rows, three hand-signature blocks and the logo. This
   is a guess. No render exists. What the plan does is that Slice 1 opens with a fit measurement at today's rules as limits
   (section 10). The build agent does not lower the base size, because the shell's `.fill` leader and the leave's leader rule assume 16 pt
   (`page.blade.php:40`, `scripts/pdf-measure.py:289-310`). "Pair short rows" is not available, because `x-pdf.pair`'s halves
   are `<p>` and `x-pdf.line` renders a `<p>`. If the page does not fit at 16 pt with the provisional limits, the slice stops
   and the owner chooses between tighter limits and a layout change. A paired-row variant of `x-pdf.line` would be new design
   work in the owner's loop.
2. `HrHtmlIdentityTest` must be deterministic, or it fails at random and gets deleted. The certificate stamps `issued_on` from
   `now('Africa/Cairo')` (`ExperienceCertificatePdf.php:54`). The test freezes the clock with `AttendanceFixtures::cairo()` and
   fixes every printed fixture value. The cross-judge read that neither existing test freezes the clock. That is wrong. Both call
   `cairo()` in `setUp()` (`HrExperienceCertificateTest.php:30`, `HrLeaveRequestFormTest.php:30`), and the grep for
   `setTestNow|travelTo` missed the helper. The unknown that remains is whether anything else in the two HTML outputs varies per
   run. Slice 0 step 1 proves it by running the test twice in one suite and once in a fresh database before pinning.

### Other risks

- The guarded `frame-logo` block must add nothing to the leave's and the certificate's HTML. This is reasoned from how Blade
  compiles a column-0 `@if` and from the existing column-0 `@if`s at `page.blade.php:17`, `:53`. It is unverified until
  `HrHtmlIdentityTest` and the 46 twins pass in Slice 0 step 3.
- `onDay()` printed inside one `<bdi>` may not keep the year at the left. The helper's docblock forbids it for the spaced date
  (`ArabicFormDate.php:21`). If the first render shows it wrong, the date rows use the leave's pattern instead (weekday in text,
  date in a `nowrap` span, `leave-request.blade.php:69`) on `spaced()`, and `x-pdf.line` takes the date as a slot. Unverified.
- `x-pdf.line`'s grid may not put the label at the right margin and the leader exactly at the left edge. Inferred from the
  shell's `.slot` and `.fill` CSS. The first render decides.
- Poppler may extract «راتب الموظف» or «راتب الموظفة» in another order under Markazi. The salary arrays are written from the
  first real render, never by mapping letters, so this changes the phrase, not the guard.
- `EmployeeService::create` refuses a day laborer without `daily_wage` (`EmployeeService.php:597-605`) and issues the code
  itself (`:128`), so the driver sends `daily_wage` and sets the `long` code 2147483647 by a direct update. Whether the day
  laborer then has no salary in force is not verified. The `empty` case needs a null hire date. The API rule allows one
  (`app/Modules/Employees/Application/EmployeeRules.php:88`), but whether the driver's direct call to `EmployeeService::create`
  accepts it is not verified. Slice 0 step 2 finds out on the old views.
- The Step 3 runner environment may rely on the `PDFTOTEXT`, `PDFINFO` or `PDFFONTS` overrides deleted in Slice 0. A grep of
  S3N `env/README.md` found none. If it does rely on them, the overrides stay and the debt stays.
- Chromium in `hrms-php` may no longer be 156.0.8078.79. Not checked. The runner checks before the first compare.
- How many version 1 advance and overtime rows exist on the test server, and how many employees exceed a sub-255 record limit,
  is not known.

### Claims from the runners that this spec does not carry

- Runner A wrote that "neither the smoke nor `PdfManagerAdvanceTest` ever proves that the salary phrases print on HR's copy".
  That is partly wrong. The smoke requires «Employee Salary» and «9000.00» on HR's copy (`smoke-hr-forms.sh:16`), and PHPUnit
  requires «8765.43» (`PdfManagerAdvanceTest.php:124`). The Arabic labels are the unproven ones.
- Runner A narrowed the manager's read to five columns and dropped `name_en`, added `PrintableLimits` with a `LeaveRequestPdf`
  edit, and planned a standalone scaffold commit. The judgment cut all four.
- Runner A gave `x-pdf.line`'s empty branch an `x-pdf.dots` run in its module map. The judgment picked the `.fill` leader, and
  this spec uses the leader.
- Runner A listed 14 keys in `MANAGER_KEYS`. The snapshot holds 15 (`AdvanceRequestPdf.php:55-63`), `name_en` included.
- Runner A offered "pair short rows" as a fit fallback. It is not available (risk 1).
- Runner B reasoned that a `<bdi>` takes the direction of «يوم» yet the year would not stand at the left. That is
  self-contradictory, and unverified either way.
- Runner B guessed the allow-list `MarkaziText-Bold|Carlito-Bold` for Arabic-only forms. The certificate passes on
  `MarkaziText-Bold` alone (`smoke-hr-forms.sh:22`), and this spec starts there.
- The cross-judge read that neither form test freezes the clock. That is wrong (risk 2).

### Known limits, accepted

- An old copy issued before this PR keeps its old look, and a failed one loses Retry (section 6).
- The goldens are outside the repo. The other developer cannot rerun the pixel proof.
- Contrived values beyond the scenario set can still reach two pages. Production checks no page count.
- Two ways to refuse a record value (the leave's loop and the inline refusal in the new forms) until a third user appears.
- `x-pdf.line` stands beside `x-pdf.field`. They are two row components with different rules that share the one leader.

## 13. Decisions for the controller

1. The 4c grep is scoped to `backend scripts`. The owner plan's own line 152 and the historical specs contain the string
   `pdf.layout`, and history is not edited.
2. Slice 3 is the last commit of the same PR, not its own PR.
3. The goldens of the two forms stay outside the repo, as Step 3 decided for its 46.
4. The order inside Slice 0 is fixed. The identity hashes are pinned in a commit before the shell edit, so the edit is proven
   against bytes captured on the base.
5. Slice 1 waits for the owner's answers at Gate 4.0, because four answers change the advance's rows. No step that prints
   wording starts before them.
6. 4c has no owner gate. The Arabic slice report tells the owner.

## 14. Questions for the owner

Asked at Gate 4.0, in Arabic, with no images, beside Slice 0. Each default is what the build assumes until the owner answers. The owner answered on 2026-11-26 «موافق على الافتراضي». Every default below is now the decision.

| Question | Default the design assumes | What changes under the other answer | Owner's answer |
|---|---|---|---|
| Arabic only or bilingual labels (draft table ٣ item 1) | Arabic only | `x-pdf.line` gains an English track. `name_en` prints and gets a limit. Every limit is measured again. The font allow-list may add `Carlito-Bold`. «Loan» never prints. | Answered on 2026-11-26. The default stands. |
| The advance as a letter in the style of «إذن تأخير» (٣ item 3ج) | Today's five sections as rows | The advance view becomes paragraphs. The snapshot, the pay rule and the components stay. Must be answered before Gate 4.1 to avoid a rebuild loop. | Answered on 2026-11-26. The default stands. |
| Finance section on the site manager's copy (٣ item 3أ) | Printed with blank values | The whole section prints only when the snapshot has `salary`. The snapshot is unchanged. | Answered on 2026-11-26. The default stands. |
| Repayment choices against the ledger rule (٣ item 3ب) | The three choices kept | The `in:` rule, the view's choices and the frontend options change together. | Answered on 2026-11-26. The default stands. |
| The salary line for a day laborer (٣ item 4) | «غير متاح» | For the daily wage, a new key comes from HR's branch only, and `MANAGER_KEYS` catches a leak. For no line, the row prints only for a non-null salary. | Answered on 2026-11-26. The default stands. |
| Titles and signature lines (٣ item 2: «المدير المسئول», «مدير الشركة», an HR line on the advance, «توقيع المالية», the overtime's new employee line ع١٢) | The draft's proposals | Literal edits in one view each, plus the phrases. | Answered on 2026-11-26. The default stands. |
| Spelling of borrowed phrases (٣ item 5) | Corrected («الاسم», «رأي»), «المسئول» kept | Literal edits. | Answered on 2026-11-26. The default stands. |
| Logo place and size | Top-left inside the frame, about the size on «نموذج انذار» (estimate, not rendered) | Numbers in the family block only. | Answered on 2026-11-26. The default stands. |
| Choice marks | Circles, the company's leave mark, where the draft table notes a box marked «×» (أ١١ to أ١٣, أ١٧, أ٢٧, أ٢٨) | A box mark needs a variant of `x-pdf.choice` or a new component, in the family block. | Answered on 2026-11-26. The default stands. |
| Signature and hand date on one line or two (أ١٤ and أ١٥ are two rows in the draft) | One line (`x-pdf.sign-line`) | `sign-line` splits into two rows. The advance grows by three lines, which tightens the fit (section 12). | Answered on 2026-11-26. The default stands. |
| What counts as acceptance with no company paper | The first render the owner approves becomes the golden, kept outside the repo | A printed copy joins the gate. The goldens stay. | Answered on 2026-11-26. The default stands. |
| Old copies of these two forms (section 6) | The Step 3 rule. Ready copies keep the old look and download, a failed copy loses Retry and HR generates again | Keeping version 1 views alive until every old row is ready, which blocks Slice 3's deletion. | Answered on 2026-11-26. The default stands. |

The forms-count question (CLAUDE.md says 11 official forms, `docs/templates/` holds 10) was approved on 2026-11-26. Fixing it is a separate change outside Step 4 and its PR.

## 15. Inherited debt

Debt is paid only where Step 4 touches that code anyway or would make a third copy.

| Item | Where it is | Decision |
|---|---|---|
| Copied `html()` test helper | `HrLeaveRequestFormTest.php:377`, `HrExperienceCertificateTest.php:276`, `PdfManagerAdvanceTest.php:431`, inline in `PdfApiTest.php` | Paid in Slice 0. The two rewritten form tests would copy it again. |
| Copied `signature()` test helper | `HrLeaveRequestFormTest.php:403`, `HrExperienceCertificateTest.php:295`, `PdfApiTest.php:802` | Left. The two forms are never signed, so no new copy is made. |
| `absent` matched on raw text | `smoke-hr-forms.sh:75-77` | Paid in Slice 0. The salary arrays need one matcher for presence and absence. |
| `check` refuses unknown forms | `pdf-measure.py:324-325` | Paid in Slice 0 for the two form names. Any other name is still refused, so a typo fails loudly. |
| Poppler overrides the Python ignores | `smoke-hr-forms.sh:25-30` | Paid in Slice 0 by deletion. The smoke's case block is edited a few lines away. Left if the Step 3 runner relies on them (section 12). |
| DejaVu fallback on the advance | `layout.blade.php:13`, empty `fonts` at `smoke-hr-forms.sh:15-18` | Paid by design in Slices 1 and 2. Markazi Latin covers digits and Latin, and the allow-list is set for both forms. |
| Dead letterhead branch | `layout.blade.php:14-15`, `:28-31` | Paid in Slice 3 by deleting the file. |
| `dots` pitch-0 flag | `components/pdf/dots.blade.php:1-3`, one caller at `leave-request.blade.php:84` | Left. New code uses the default pitch. Touching the flag re-proves the leave. |
| Positional size steps | `LeaveRequestPdf.php:38`, `ExperienceCertificatePdf.php:70` | Left. Step 4 adds no `ValueSize` caller. |
| `ArabicServiceDuration` genitive | The shared `part()` in `app/Support/Localization/ArabicServiceDuration.php` | Left. The overtime prints the duration after a label («مدة العمل الإضافي/ ساعتان»), where the nominative is right. Paid only if the owner asks for «لمدة ساعتين». |
| `DEFAULTS['twin'] => true` | `render-hr-form.php:32` | Left. Every new case says `'twin' => false` until approved. |
| Leave-worded record error keys | `lang/ar/errors.php:8-9` | Left. One neutral key is added only if a record limit is needed. |
