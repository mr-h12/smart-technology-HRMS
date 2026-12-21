# Payslip PDF (Release 2, item 7): design

Date: 2026-11-29. Status: draft, awaiting the owner's approval. The decisions below are the owner's (2026-11-29). What the builder settles is listed in "Left to the builder".
Inputs: `docs/hrms-module-plan.md` Release 2 item 7 and «HR form PDFs: owner decisions of 2026-11-13», `docs/excel-system-analysis.md` §2.4 (payslips),
`docs/calculations.md` §1 (insured basic and incentives) and §9, the client template `docs/templates/مفردات مرتب شهر 9 مثبتين شركة.xlsx`, and the payroll close and payout
specs (2026-11-28). No code in this PR.

## Intent

HR prints one Excel payslip sheet per employee and hands each employee one to sign. The system replaces that: once a group's payroll period is approved, HR generates a
payslip PDF for every monthly employee, from the approved figures, with a serial number, and prints it.

## Decisions (binding, from the owner, 2026-11-29)

1. **Scope.** Every monthly employee (office, engineer, permanent_worker) gets a payslip. Day laborers get none. The printed per-group payout sheet with «توقيع مدير الشركة» is a separate, later part. **Changed (owner, 2026-12-18):** day laborers get a half-month payslip with a table of their days, and every payslip carries the stamps of the HR who closed the period and the CEO who approved it; the payout sheet is dropped (`docs/hrms-module-plan.md`, Release 2 item 7).
2. **Who and when.** HR and the Developer only; site managers never; the CEO is not a generator. Only when the payroll period of that group is **approved**. The figures come from the current
   approved `payroll_snapshots.data` (`stale_at` null, outcome `approved`), never from live data.
3. **Two ways to generate, each sheet with its own serial number.**
   (a) From the payroll page, one action for the whole group and period creates one payslip per employee in that snapshot at once (consecutive serials), plus a «download all» that gives ONE PDF,
   one A4 page per employee, each page showing its own serial.
   (b) From an employee's row, a payslip for that one employee (for example to reprint).
4. **Rows.** The sheet is built from the line's components in the snapshot. `salary` and `net` never print as rows (`salary` is already split into the first two rows below, so printing it would count it twice).
   The template rows always appear, in the template order, even when zero: «الراتب الأساسي» (`insured_basic`) and «حوافز» (`incentives`), both under «أضافة»; «بدل سفر» (`travel`; office only),
   «وقت أضافى» (`overtime`), «بدل انتقالات» (`transport`), «تأخير» (`lateness`), «سلفه» (`advances`), «غياب» (`absence`). Engineers and permanent workers show «بدل انتقالات» and «خارج الإسكندرية»
   (`outside`) instead of «بدل سفر». For office staff the template row «بدل انتقالات» prints the `tower` component (owner's decision, 2026-11-29): the Excel payslip took that row from salary-sheet column I «بدل انتقالات البرج»
   (`docs/excel-system-analysis.md`:60, 85-89), and `transport` does not exist on the office line. `tower` therefore never prints again as an extra row for office. Every other component of that
   type's line that is non-zero appears as its own row after the template rows and before the total (bonus «مكافأة», `unpaid_leave`, `sick_cut`, `not_employed`, negligence,
   `deduction`, `insurance_employee`, `income_tax`, …). `insurance_company` never prints (a company cost). Any component not named above prints by `Component::sign()`: +1 under «أضافة», −1 under «خصم».
   The total row «اجمالى الراتب» shows the sum of the printed additions, the sum of the printed deductions and the snapshot's `net` under «الصافى». Columns: «البنود», «أضافة», «خصم», «الصافى», «ملاحظات».
   - The net is the snapshot's correct net (additions minus deductions). The sheet does **not** reproduce Excel error #3 (the template's total adds the deductions).
   - An overridden component prints its `final` value only: no highlight, no reason (it is the employee's sheet).
   - Checked against the code: `incentives = salary − insured_basic` in `OfficeEngine.php:61` and `MonthlyFieldEngine.php:57`, so before overrides `insured_basic + incentives = salary`, also when the insured basic is blank (0, all of the salary is incentives) or exceeds the salary (incentives print negative under «أضافة»); a mid-month joiner's or leaver's cut is in `not_employed` (`MonthlyBase::salary`, capped at the salary) and absence, unpaid leave and sick cut are their own components, so the identity holds. Under an override see the next point.
   - **Incentives under an override (call made in writing).** The engines compute `incentives` from the *computed* salary and overrides are applied afterwards, so an overridden `salary` breaks the identity. On the payslip «حوافز» prints
     `salary.final − insured_basic.final`, derived when the payslip snapshot is built, so the printed additions minus deductions always equal the snapshot net. An override on `incentives` itself is not used on the payslip.

5. **Notes cell («ملاحظات»).** If the employee has non-cancelled `payroll_payments` for that period, one line per payment, by its `method` (`cash`, `bank_transfer`, the only two values) and its date:
   - `bank_transfer`: «تم تحويل الراتب على حساب بنكي رقم/ 1234 بتاريخ 2026/12/01»;
   - `cash`: «استلام نقدي بتاريخ 2026/12/01».
   The bank account printed is the employee record's `bank_account` read at generation time (the payment row has no account column). If a `bank_transfer` payment exists but the employee has no bank account, the line prints without a number
   («تم تحويل الراتب على حساب بنكي بتاريخ …»). If there is no payment yet, the employee's `pay_method` (`bank` or `cash`; a bank employee must have an account, `EmployeeService::assertBank`) in wording that does not claim payment happened:
   «يُصرف بتحويل على حساب بنكي رقم/ …» (without the number if blank) or «يُصرف نقدًا». The payment's free `note` is never printed. The sheet is frozen at generation like every form; to reflect a later payment HR generates it again (new serial).
6. **Wording, signature, header.** Masculine or feminine from the employee's gender (only «اسم الموظف/الموظفة/» and «توقيع الموظف/الموظفة/» change). Only the employee's signature line: no HR or CEO stamp and no
   signed stage for this type (approval already happened at period level). Title «راتب شهر M/YYYY»: office is its calendar month; engineer and permanent_worker are the month the 26→25 period ends, with the period
   dates in small print below («من 2026/10/26 إلى 2026/11/25»). Header: «اسم الشركة/ سمارت تكنولوجى للأنظمة المتكاملة» and the company insurance number (2836522) as an editable **setting** (not a code literal),
   then the employee's «الرقم التأمينى/» and «الرقم القومى/» from the employee record (blank stays blank). A4, embedded Arabic font, the serial in the margin like the other forms. The PDF is Arabic only; UI strings go through i18n in Arabic and English.
7. **Approach: extend the existing HR forms pipeline** (see "Approaches").

## Goals

- A payslip per monthly employee that matches the approved sheet to the cent, generated in one action per group and period.
- The same audit, serial, frozen snapshot, download and listing as the other HR forms (the payslips show on the HR forms page).

## Non-goals

- Day laborers' payslips; the printed payout sheet (its own part); emailing or WhatsApp delivery; employee self-service.
- Any formula change: the October fixtures and `docs/calculations.md` are unchanged (a payslip only prints the snapshot).
- An HR or CEO signature or a signed stage on the payslip.

## Anti-goals

- A payslip whose figures differ from the approved snapshot (no live data, no recomputation, no rounding beyond the 2-decimal display).
- A sheet that claims a payment that did not happen (decision 5: payment wording only from active `payroll_payments`).
- Exposing wages to site managers (no route or list reaches them).

## Constraints

CLAUDE.md invariants: money as decimal strings (bcmath, never floats), shown with 2 decimals, no intermediate rounding; time zone Africa/Cairo; every generation writes an audit entry; every UI string is an i18n key in Arabic and English;
the PDF is Arabic with embedded fonts, auto-filled from the record, with a per-type serial. Permissions are checked by name, never by role. A pay-bearing PDF needs pay visibility (as `PdfExports::canViewPay` already treats pay).
The company insurance number is a setting (CLAUDE.md "Business rules": no literals).

## Approaches

- **(1) Extend the HR forms pipeline. Chosen by the owner.** New `PdfType` case `payslip`, its own `PdfDocument` class and Blade view. Each employee's payslip is one `hr_form_exports` row: its own serial from the payslip counter,
  a frozen snapshot, audit, retry, download, listed on the HR forms page. Needs: the subject is the employee **plus** the payroll period (today a row's subject is the employee, or a request id); a bulk-generate action for
  group and period (one transaction, N rows, consecutive serials); a combined «download all» PDF built from those rows' frozen snapshots.
- **(2) A separate payslip system in Payroll. Rejected.** It duplicates serials, storage, audit and download, and the payslips would be missing from the forms page.
- **(3) One stored row per group. Rejected.** It loses the employee link and muddles the serials.

## What the existing code means for the build

- `PdfType` is `Domain/PdfType.php`; `approvePermission()` returns null for a type that is never signed (as the advance and overtime requests), which fits the payslip.
- `PdfExports::create()` today supersedes the subject's latest unsigned row of the same type, and replays by `(requested_by, idempotency_key)`. For the payslip the subject key must include the period, or an October payslip
  would supersede September's. This is the main change in `subjectRows()` (see "Left to the builder").
- `PayrollSheet` already builds each line's components; the snapshot stores them in `data.lines`, with overrides applied (`final`). The payslip document reads only that.

## Data flow

1. HR opens an approved period on the payroll page and chooses «إصدار المفردات»; one request carries the group, the period start and the period `version` (as the payout writes do).
2. In one transaction the service checks the state is `approved` and reads the current approved snapshot, then makes one row per monthly employee line: normal `snapshot()` (employee fields, gender, insurance and national numbers, pay method,
   active payments, the line's components) frozen into the row, a consecutive serial each, one audit entry each.
3. The rows are queued and rendered like the other forms (`RenderPdf`). A failed row is retried with the existing retry action.
4. «Download all» builds one PDF, one A4 page per row in serial order, from the stored snapshots, with each page's own serial. It holds every ready payslip of the current snapshot and leaves out the employees the bulk skipped for an overridden `net` (owner, 2026-11-29); any other line without a ready payslip refuses it.
5. From an employee's row, the same call with one employee makes one payslip (a reprint is a new serial).

## Permissions

By permission name, never role. Generating needs `hr_forms.generate` at scope All (HR and the Developer hold `hr_forms.generate.all`) together with pay visibility; the payroll-page action also needs `payroll.view` to see the sheet.
The CEO holds `hr_forms.view.all` (view and download) but neither `hr_forms.generate` nor, for this type, an approval (`approvePermission()` is null).
Site managers do hold own-scope `hr_forms.generate` and `hr_forms.view` (migration `2026_11_14_180000_grant_manager_advance_pdf`, for the advance request), so the payslip must be kept from them by the code, and is, as long as the type stays out of `ownScope()`:
`PdfExports::create` refuses a scoped caller for a type whose `ownScope()` is false; `list` restricts a scoped caller to the own-scope types; `shows()` (behind show and download, 404) requires `ownScope()` for a scoped caller.
`PdfType::ownScope()` must stay false for `payslip`. Pay visibility: `canViewPay` (`employee.view` at All) today gates only the advance, through `showsPay()` and the list filter; the builder extends both to the payslip (every payslip is pay-bearing).

## Calls made in writing (not discussed with the owner)

Proposals for the owner to confirm or change:
- Issued payslips stay after a period is reopened (historical rows with their frozen figures and serial); generating needs the period approved again, and then issues new serials.
- A reprint, or a second bulk run, issues new serials. A new payslip for the same employee and period supersedes the earlier unsigned row, as the other forms do: the earlier row stays listed, marked superseded.
- The CEO can view and download payslips but not generate them.
- «حوافز» prints `salary.final − insured_basic.final` (derived at the payslip's snapshot time), not the stored `incentives` component, so an overridden `salary` keeps the sheet summing to the net; an override on `incentives` itself is not used (decision 4).
- The bulk issues a payslip for every monthly line in the snapshot, even for employees who already have one (they get a new serial and supersede the earlier row).

## Left to the builder

- Exact table and column changes: for example a nullable `payroll_period_id` on `hr_form_exports` (index with `employee_id`) against keeping the period only in the snapshot, and how `subjectRows()` and the list filter use it.
- How the combined PDF is made: one Browsershot render of all pages from the stored snapshots, queued; and whether it is stored (and for how long) or rebuilt on each request.
- Endpoint shapes (where the bulk and the combined download live, and their bodies and responses), idempotency keys for a bulk (one per row, derived from one request key).
- Permission names: reuse `hr_forms.generate` and `payroll.*` as fits, state the check by name, and make sure a pay-bearing PDF needs pay visibility.
- Frontend placement: the group action and «download all» on `frontend/src/pages/payroll.tsx` (a new component file, as `payroll-close.tsx` did), the per-row action, the row in `pages/hr-forms.tsx`, the `PdfPanel` form for the type.
- The settings key and default for the company insurance number; the Blade view and page breaks; the Arabic wording of period-end months.

## Testing

PHPUnit: row selection per type (office shows «بدل سفر», engineers and permanent workers show «بدل انتقالات» and «خارج الإسكندرية», zero template rows still print, non-zero extras print before the total, `insurance_company` never prints);
the net equals the snapshot's net (additions minus deductions) and an override prints `final`; for each of the three types the printed additions minus the printed deductions equals the snapshot net (no `salary` row, no double count); office: «بدل انتقالات» = `tower` and `tower` is not repeated as an extra row; with `salary` overridden, «حوافز» = final salary − final insured basic and the sheet still sums to the net; the notes cell (payments, none and bank, none and cash, no claim of payment, the note never printed); gender wording;
the approval gate (open, closed, a stale snapshot all refused; day laborers refused); consecutive serials in one bulk and one transaction; permissions (HR and Developer yes, CEO view and download only, site manager no; a manager holding the own-scope `hr_forms.generate` and `hr_forms.view` grants cannot list, show, download or generate a payslip); an October payslip does not supersede
September's; the combined PDF has one page per row with each serial. Before merge, verify-hrms screenshots of the PDF pages and the UI (375, 1024, 1440; Arabic and English; light and dark), approved by the owner.
