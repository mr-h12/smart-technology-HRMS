# Payslip PDF Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Once a monthly group's payroll period is approved, HR issues a payslip PDF («مفردات مرتب») for every employee of the snapshot (or one employee), each with its own serial, and downloads all of them as one A4-page-per-employee PDF.

**Architecture:** A new `PdfType::Payslip` in the existing HR forms pipeline. A row is `hr_form_exports` plus a nullable `payroll_period_id`; its frozen snapshot is built from the current approved `payroll_snapshots.data`. `Payroll\Application\PayslipSource` is the only reader of Payroll data (Pdf calls Payroll's Application layer, as it already calls Employees'). `Pdf\Application\PayslipIssuer` issues N rows in one transaction with N consecutive serials. A queued `RenderPayslipBundle` job renders all current rows into one stored PDF. PR 0 is the contract, PR 1 the PDF slice, PR 2 the combined download, PR 3 the UI.

**Tech Stack:** Laravel 13 / PHP 8.4, PostgreSQL 17, bcmath strings, Browsershot, PHPUnit 12; React 19 + Vite + TS, react-i18next, Vitest.

**Spec:** `docs/superpowers/specs/2026-11-29-payslip-pdf-design.md` (owner-approved 2026-11-29; "Decisions" and "Calls made in writing" are binding). Model plan: `docs/superpowers/plans/2026-11-28-payroll-period-close.md`. Read the spec, `CLAUDE.md`, `backend/CLAUDE.md`, `frontend/CLAUDE.md` and `docs/coding-standards.md` first. Quoted section names are the spec's.

## Global Constraints

- Money: bcmath decimal strings, never floats, in the stored snapshot too; no intermediate rounding; print 2 decimals. No business number in code: the company insurance number is the setting `company_insurance_number`, default `2836522`.
- Time zone `Africa/Cairo`, store UTC. Every issued row writes an audit entry in the same transaction (`CREATED`, fields only, no figures; the render writes `GENERATED`).
- Permissions by name, never by role. A payslip is pay-bearing: it needs `employee.view.all` (`PdfExports::canViewPay`). `PdfType::Payslip->ownScope()` stays false. No new permission rows.
- No formula change: `PayrollOctoberTest` passes unedited; `expected-differences.json`, `docs/reports/2026-10-excel-differences.md` and `docs/calculations.md` stay byte-identical (`git diff --exit-code`).
- The sheet prints only the approved snapshot: no live data, no recomputation, no rounding beyond the 2-decimal display. Net = additions minus deductions = the snapshot's `net.final`; `salary` and `net` never print as rows; `insurance_company` never prints.
- PDF is Arabic only, A4, embedded fonts, serial in the margin; every UI string is an i18n key in `ar` (RTL, default) and `en`.
- Layers (`backend/deptrac.layers.yaml`): Domain depends on nothing, Application on Domain/Infrastructure of any module, Presentation on Application/Domain. Follow `ponytail`, `karpathy-guidelines`, `docs/coding-standards.md`. Tests first in every task. One review per PR (`code-review`, plus `security-review` where marked), then the other developer. Never commit `CLAUDE_HANDOFF.md`.
- Shared files (`backend/routes/api.php`, `backend/lang/*`, `frontend/src/locales/*`, `App.tsx`, `lib/*`, `components/ui/*`) are the owner's side; this session is the owner's side and may edit them, flagged "shared". `App.tsx` and `lib/api.ts` are not touched (no new page, the existing `apiBlob`/`useSave` suffice).
- Backend gates (`<be>` = `docker compose exec app`): `<be> php vendor/bin/phpunit`, `<be> vendor/bin/pint --test`, `<be> vendor/bin/phpstan clear-result-cache` then `<be> vendor/bin/phpstan analyse`, `<be> composer deptrac`. Frontend gates (in `frontend/`): `npm run test`, `npm run lint`, `npm run build`.

## Review Focus

1. A payslip whose employee has a blank insured basic, an insured basic above the salary, or an overridden `salary`: the printed additions minus deductions still equal the snapshot net (Task 5).
2. Two HR users bulk-issuing the same group and period at once (different keys), and a replay of one key: no duplicate serial, no unique violation, a replay creates no row and queues no render (Task 6).
3. An approved period with zero lines (empty group) and an employee archived after the close: the first answers an empty list and spends no serial; the second still gets a payslip (Tasks 4, 6).
4. A reopen and a second close: old rows stay listed with their serials, the combined PDF holds only rows of the current snapshot number, and issuing needs approved again (Tasks 6, 8).
5. Long Arabic name, a long bank account, 12 non-zero extra components: the sheet stays on one A4 page (Task 7 smoke case `long`).

## Decisions: what the spec left to the builder

| # | Decision | Justified by |
|---|---|---|
| 1 | `hr_form_exports.payroll_period_id` uuid, nullable, FK to `payroll_periods` restrict, index `(payroll_period_id, employee_id)`, check `(form_type = 'payslip') = (payroll_period_id is not null)`. A period has its own table and id (`payroll_periods`, unique `(employee_type, period_start)`: `2026_11_28_100001_create_payroll_close_tables.php:13-23`; payments reference it, `2026_11_28_200001_create_payroll_payments_table.php:13`). The snapshot number lives in the row's jsonb as `snapshot_number`. `subjectColumn()` stays `employee_id`; `PdfExports::subjectRows` (`PdfExports.php:403-406`) takes an optional `$periodId` and adds `where payroll_period_id`, so an October row never supersedes September's (`PdfExports.php:69,88`); `list` gains a `period_id` filter beside `subject_id` (`PdfExports.php:170-174`). | spec "Approaches" and "What the existing code means" |
| 2 | Combined PDF: one Browsershot render of one HTML (view `pdf.payslip-bundle`, one `.sheet` per row, `break-after: page`, own serial each; the page shell's `position: fixed` serial would repeat on every page, so the payslip uses paper `bare` with the serial inside the sheet), run by the queued job `RenderPayslipBundle` on the `pdf` queue (job timeout 300 s, renderer timeout parameter raised from the fixed 45 s at `BrowsershotPdfRenderer.php:29`; `RenderPdf` stays at 75 s, `RenderPdf.php:27`). Stored at `hr-forms/payslip-bundles/{payroll_period_id}/{sha1}.pdf`, `sha1` over the ordered ids of the rows it holds; the same set is a cache hit; writing a new file deletes the period's older ones. No schedule, no table. Rebuilt only when the set of current rows changes. | no PDF merge library in `composer.json`; per-row PDFs cannot be concatenated |
| 3 | Endpoints under the payroll prefix (`routes/api.php:202`, shared): `POST payroll/{group}/{period_start}/payslips` (bulk or single), `GET .../payslips` (current rows and bundle state), `POST .../payslips/bundle`, `GET .../payslips/bundle/download`. Per-row downloads use the existing `GET hr-form-exports/{export}/download` (`routes/api.php:57`). Bulk idempotency: one body key `idempotency_key` (uuid); row key = `Uuid::uuid5($requestKey, $employeeId)` (ramsey/uuid ships with Laravel), stored in the existing unique `(requested_by, idempotency_key)` (`2026_11_12_000001_create_hr_form_exports.php`). Bodies and responses are in "API contract". | `PayrollController::recordBulk` pattern (`PayrollController.php:118`) |
| 4 | Route middleware `permission:hr_forms.generate` and `permission:payroll.view` (two middleware = both required; one with a comma is "either"). The use case then requires `hr_forms.generate` at All and `employee.view` at All (`PdfExports::canViewPay`, `PdfExports.php:262`), refuses any scoped caller (`PdfExports.php:56-58` pattern). Reads and bundle downloads need `hr_forms.view` + `payroll.view` and pay visibility. `showsPay()` (`PdfExports.php:313-318`) returns true for every payslip row, which `shows()` (`:321`) already turns into a 404 for a caller without pay; `list` (`:167-169`) hides the type from such a caller. HR and Developer hold `hr_forms.generate.all`; the CEO holds `hr_forms.view.all` only (`2026_11_12_000001_create_hr_form_exports.php` GRANTS); managers hold own-scope grants only (`2026_11_14_180000_grant_manager_advance_pdf.php`) and are stopped by `ownScope()`. | spec "Permissions" |
| 5 | Frontend: new `frontend/src/pages/payroll-payslips.tsx` (group actions, per-row button, status), mounted from `payroll.tsx` beside `PayrollActions`/`PayoutCells` (`payroll.tsx:26,365`). `hr-forms.tsx` needs no new code: its type filter and row label come from `PDF_TYPES` (`PdfPanel.tsx:46`), so `payslip` is added there with `fields: []`, `ownScope: false`. `PdfPanel` itself is not mounted for payslips: it is keyed on one `subject` id and posts `/hr-form-exports` (`PdfPanel.tsx:188`), while a payslip needs group, period and version; the payroll page owns generation. Deviation from the spec's wording ("the `PdfPanel` form"), confirmed by the owner, 2026-11-29 (generation lives on the payroll page only; `hr-forms.tsx` lists and downloads without a generate form). | `PdfPanel.tsx:165-190` |
| 6 | An overridden `net` (owner, 2026-11-29): the bulk skips that employee and reports them; every other line is issued. `PayslipRows::of` still throws `PayslipNetMismatch`; the bulk issuer catches that refusal per line, leaves the line out of the serial count and lists it in `skipped` as `{ employee_id, code: 'net_overridden' }`. The per-employee issue is still refused with `payslip_net_mismatch`. The combined PDF holds every ready current payslip and leaves out those skipped lines: a line `PayslipRows::netOverridden` reports (the same rule, `PayslipRows::of` throwing `PayslipNetMismatch`) does not block `POST .../payslips/bundle`, while any other line without a ready current row still answers 409 `payslips_not_ready` (owner, 2026-11-29). | owner answer |
| 6 | Setting key `company_insurance_number`, default `2836522` (migration in the style of `2026_11_04_200000_add_manager_attendance_rules.php:11-20`, rule `regex:/^\d{1,20}$/D` in `SettingController::RULES`, `:23`, and a field in `frontend/src/pages/settings.tsx:19-21`), read through `BusinessRules::all()` at generation and frozen in the snapshot. Title and period line print numerals as the spec writes them (`راتب شهر 11/2026`, `من 2026/10/26 إلى 2026/11/25`): the title month is the month of `period_end` for every type (office: the calendar month; field: the month the 26-to-25 period ends); no month names, so no Arabic month wording is needed. Page: A4, one `.sheet` per page, `break-after: page`. | spec decision 6 |

**N consecutive serials, one transaction.** Today `PdfExports::storeUnsigned` does `insertOrIgnore` on `hr_form_serial_counters`, `lockForUpdate()->firstOrFail()`, reads `last_serial`, updates (`PdfExports.php:387-390`). The new `PdfExports::reserveSerials(PdfType, int $count): int` runs the same three statements once with `+ $count` and returns the first serial; `create()` calls it with 1 (behaviour unchanged). The issuer calls it once, after every snapshot is built and before the first insert, and assigns `first + i` in employee-code order. Lock order: payroll shared lock and the period row (`PayrollPayouts.php:227-238`), then the actor's `users` row (`PdfExports.php:68`), then the counter row. A failure rolls the counter back with the rows, so no serial gaps.

**Deptrac-safe reads.** Pdf reads Payroll only through `Payroll\Application\PayslipSource` (Application to Application; precedent: `PdfExports.php:8` uses `Employees\Application\EmployeeService`, `AdvanceRequestPdf.php:7-9`). `PayslipSource` returns plain arrays. Refusals reuse `PayrollRefused` (rendered in `bootstrap/app.php:104-108`); `Component::sign()` is read from Payroll's Domain (`Component.php`), which Application may depend on.

## API contract

All answers use the CRM envelope. `{group}` is one of `office|engineer|permanent_worker` (`day_laborer` is a 422 on `group`). `{period_start}` as the payroll routes (`PayrollController::period`).

- `POST /api/v1/payroll/{group}/{period_start}/payslips` body `{ "version": int, "idempotency_key": uuid, "employee_id"?: uuid }`; absent `employee_id` means every line of the current approved snapshot. Answer 202 (or 200 on a replay) `{ data: { rows: PdfExport[], skipped: PayslipSkipped[] } }` where `PayslipSkipped = { employee_id: uuid, code: 'net_overridden' }` lists the lines left out of a bulk because HR overrode their `net` (always `[]` for a single-employee request, which is refused instead); `skipped` is recomputed on a replay. `PdfExport` is the existing row shape (`PdfController::row`, `PdfController.php:131-146`, with `type: 'payslip'`, `shows_pay: true`). Errors: 409 `concurrency_conflict` (version, or a key reused with other input), 409 `payroll_wrong_state` (not approved, or stale), 404 (employee not a line of the snapshot), 422 `payslip_net_mismatch` (single-employee request only; names the employee code in `details`; a bulk skips the line instead), 403 `hr_forms.generate` / `employee.view`, 422 group.
- `GET /api/v1/payroll/{group}/{period_start}/payslips` answers `{ data: { rows: PdfExport[], bundle: { status: 'none'|'pending'|'ready'|'failed', rows: int } } }`: the current row per employee (same snapshot number, not superseded), in serial order.
- `POST .../payslips/bundle` answers 200 `{ status: 'ready' }` when the file for the current set exists, else 202 `{ status: 'pending' }` after queuing the job. 409 `payslips_not_ready` when some current line has no ready row (none issued, pending or failed), except a line the bulk skips as `net_overridden`, which is left out of the file and never blocks it (owner, 2026-11-29), 409 `payroll_wrong_state`.
- `GET .../payslips/bundle/download` streams the PDF (`application/pdf`, `Cache-Control: private, no-store`), file name `payslips-{group}-{period_start}.pdf`; 404 when no file.
- Snapshot keys of a payslip row (frozen in `hr_form_exports.snapshot`): `name_ar, name_en, code, gender, national_id, insurance_no, company_insurance_number, group, period_start, period_end, snapshot_number, rows: [{key, kind: 'add'|'deduct', amount}], additions, deductions, net, notes: [{kind: 'bank_transfer'|'cash'|'will_bank'|'will_cash', date?: 'YYYY-MM-DD', account?: string}], shows_pay: true, payroll_period_id`.

## File Map

Backend (`backend/`):
- Create `database/migrations/2026_11_29_100001_add_payroll_period_to_hr_form_exports.php`, `2026_11_29_100002_add_company_insurance_number_setting.php`.
- Create `app/Modules/Payroll/Application/PayslipSource.php`; `app/Modules/Pdf/Application/{PayslipIssuer,PayslipBundle,RenderPayslipBundle}.php`, `Application/Types/{PayslipPdf,PayslipRows}.php`; `app/Modules/Pdf/Presentation/{PayslipController,ExportRows}.php`.
- Create `resources/views/pdf/{payslip,payslip-bundle}.blade.php`, `resources/views/components/pdf/payslip-sheet.blade.php`.
- Modify `Pdf/Domain/PdfType.php`, `Pdf/Application/PdfExports.php`, `RenderPdf.php` (fonts), `Pdf/Infrastructure/{BrowsershotPdfRenderer,FilePdfAssets}.php`, `Pdf/Domain/Contracts/PdfRendererInterface.php`, `Pdf/Presentation/PdfController.php` (extract `ExportRows`, exclude payslip from `store`, `period_id` filter), `Payroll/Domain/PayrollRefusal.php`, `Settings/Presentation/SettingController.php`, `resources/views/pdf/page.blade.php` (paper `bare`), `tests/Smoke/render-hr-form.php`.
- Shared: `routes/api.php`, `lang/{ar,en}/errors.php`.
- Tests: `tests/Feature/{PayslipSchemaTest,PayslipSourceTest,PayslipRowsTest,PayslipDocumentTest,PayslipIssueTest,PayslipPermissionsTest,PayslipViewTest,PayslipBundleTest}.php`.

Frontend (`frontend/src/`): create `pages/payroll-payslips.tsx`, `pages/payroll-payslips.test.tsx`, `lib/payslips.ts` (types); modify `components/PdfPanel.tsx` (`PdfType`, `PDF_TYPES`), `pages/payroll.tsx`, `pages/settings.tsx`, `pages/hr-forms.test.tsx`, `pages/settings.test.tsx`; shared `locales/{ar,en}.json`.

Docs: `CONTEXT.md` (term «Payslip»), `docs/hrms-module-plan.md` (item 7 pointer), `backend/CLAUDE.md` (the smoke's payslip case).

---

# PR 0: contract

Issue: **Payslip PDF: contract (schema, setting, refusals, types)**. Branch `claude/payslip-contract`, from `main` with this plan merged. Merges before any slice. No security-review, no screenshots.

### Task 1: Schema and setting

**Files:**
- Create: the two migrations above
- Modify: `backend/app/Modules/Settings/Presentation/SettingController.php:23-42`
- Test: `backend/tests/Feature/PayslipSchemaTest.php`

**Interfaces:**
- Produces: `hr_form_exports.payroll_period_id` (decision 1); setting `company_insurance_number` = `'2836522'`, editable by `setting.manage.all` with rule `regex:/^\d{1,20}$/D`.

- [ ] **Step 1: Write the failing tests:** `test_payroll_period_id_is_nullable_and_indexed`; `test_check_requires_a_period_exactly_for_payslip_rows` (insert a `payslip` row without a period: refused by the check; an `advance_request` row with a period: refused; one without: accepted); `test_deleting_a_period_with_a_payslip_row_is_restricted`; `test_company_insurance_number_is_seeded_and_rejects_non_digits` (PUT `/api/v1/settings` with `abc` is 422, `2836522` is 200); `test_down_removes_column_and_setting`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayslipSchemaTest`. Expected: FAIL.
- [ ] **Step 3: Implement** both migrations (the setting migration calls `BusinessRules::forgetCache()` in `up` and `down`) and the rule.
- [ ] **Step 4: Run** the filter plus `--filter='Pdf|Settings'`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): period column on hr_form_exports and insurance number setting"`

### Task 2: Refusals, lang, TS types, glossary (shared: lang)

**Files:**
- Modify: `Payroll/Domain/PayrollRefusal.php`, `backend/lang/{ar,en}/errors.php`, `CONTEXT.md`, `docs/hrms-module-plan.md`
- Create: `frontend/src/lib/payslips.ts`
- Test: `backend/tests/Feature/PayslipSchemaTest.php` (add cases)

**Interfaces:**
- Produces: `PayrollRefusal::PayslipNetMismatch = 'payslip_net_mismatch'` (422), `PayrollRefusal::PayslipsNotReady = 'payslips_not_ready'` (409); lang keys `errors.payslip_net_mismatch`, `errors.payslips_not_ready` in both languages. TS: `PayslipRows`, `PayslipBundleState = { status: 'none'|'pending'|'ready'|'failed'; rows: number }`, `PayslipSkipped = { employee_id: string; code: 'net_overridden' }`, `PayslipRun = { rows: PdfExport[]; skipped: PayslipSkipped[] }`, `PayslipList = PayslipRun & { bundle: PayslipBundleState }`, `PAYSLIP_GROUPS = ['office','engineer','permanent_worker'] as const`.

- [ ] **Step 1: Write the failing tests:** `test_refusals_map_to_422_and_409`; `test_both_refusals_have_messages_in_both_languages` (every case of `PayrollRefusal` has an `errors.*` key in `ar` and `en`).
- [ ] **Step 2: Run** the filter. Expected: FAIL.
- [ ] **Step 3: Implement** the cases, messages, the TS file, the `CONTEXT.md` term (Payslip: the per-employee PDF of an approved period, frozen at generation) and the one-line pointer in the module plan.
- [ ] **Step 4: Run** the filter, `composer deptrac`, `npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): refusals, messages and types"`

---

# PR 1: PDF slice (type, rows, document, issuing, permissions)

Issue: **Payslip PDF: type, rows, issuing and permissions**. Branch `claude/payslip-pdf`, from `main` with PR 0 merged. **security-review: yes** (permissions, pay-bearing PDF). **Ends with `verify-hrms` screenshots** of the rendered PDF pages (1 page each for office, engineer, permanent worker, female wording, long case, nothing-paid and paid notes), approved by the owner before merge. Shared file edited: `routes/api.php`.

### Task 3: PdfType, store plumbing, pay visibility

**Files:**
- Modify: `Pdf/Domain/PdfType.php`, `Pdf/Application/PdfExports.php`, `Pdf/Presentation/PdfController.php:61-70`
- Test: `backend/tests/Feature/PayslipPermissionsTest.php`, `backend/tests/Feature/PayslipIssueTest.php` (serial cases)

**Interfaces:**
- Produces: `PdfType::Payslip = 'payslip'` (`approvePermission()` null, `ownScope()` false, `templateVersion()` 2, file name `payslip-{serial}-unsigned.pdf` via the existing `fileName`); `PdfExports::reserveSerials(PdfType $type, int $count): int`; `PdfExports::storeUnsigned(...)` made public with a trailing `?string $periodId = null` and `?int $serial = null`; `PdfExports::showsPay` true for payslip; `list` filters `period_id` and hides payslip from a caller without `employee.view.all`; `PdfExports::create` refuses `Payslip` (`LogicException`, never reachable from HTTP because `PdfController::store` excludes the case with `Rule::enum(...)->except([PdfType::Payslip])`).

- [ ] **Step 1: Write the failing tests:** `test_reserve_serials_returns_the_first_of_a_consecutive_block_and_advances_the_counter` (counter 5, count 3: returns 6, counter 8; count 1 equals today's behaviour); `test_reserve_serials_rolls_back_with_the_transaction`; `test_hr_and_developer_list_show_and_download_a_payslip`; `test_ceo_lists_shows_and_downloads_but_cannot_generate` (403 on the POST of Task 6 is asserted there; here the actions list has only `download`); `test_a_manager_holding_own_scope_generate_and_view_cannot_list_show_download_or_retry_a_payslip` (list with `type=payslip&subject_id=…` is 422 or empty, show and download 404); `test_a_caller_without_employee_view_all_does_not_see_payslip_rows_in_any_list_or_show`; `test_post_hr_form_exports_refuses_type_payslip` (422); `test_existing_types_keep_their_serials_and_filters` (run `PdfApiTest`).
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter='PayslipPermissionsTest|PayslipIssueTest'`. Expected: FAIL.
- [ ] **Step 3: Implement** the enum case, the `document()` arm for `PayslipPdf::class` (a stub class implementing `PdfDocument` is created in Task 5, so add the arm there; this task adds the case only behind the failing tests and wires the arm in Task 5, committing together), `reserveSerials`, the `showsPay` and `list` changes, and the `store` exclusion.
- [ ] **Step 4: Run** the filters, then `--filter='Pdf|HrForm'`. Expected: PASS (finish after Task 5 if the arm blocks it).
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): payslip form type and store plumbing"`

### Task 4: PayslipSource (the Payroll read port)

**Files:**
- Create: `backend/app/Modules/Payroll/Application/PayslipSource.php`
- Test: `backend/tests/Feature/PayslipSourceTest.php`

**Interfaces:**
- Produces: `PayslipSource::approved(Period $p, int $version): array{period_id: string, number: int, lines: list<array<string, mixed>>}` (`Period` is `Attendance\Domain\Period`, as `PayrollController` uses it): inside the caller's transaction it takes `PayrollGuard::shared($p)`, locks the `payroll_periods` row (`lockForUpdate`, as `PayrollPayouts.php:227-238`), throws `ConcurrencyConflict` when the row's version differs, `PayrollRefused::because(WrongState)` (via `PayrollGuard::assertApproved`) when it is not `approved` or has no current snapshot (`stale_at` null, outcome `approved`), and returns the current snapshot's lines (re-keyed with the same helper `PayrollSheet::rekeyed`, made `public static`). `PayslipSource::payments(string $periodId, list<string> $employeeIds): array<string, list<array{method: string, paid_on: string}>>`: non-cancelled `payroll_payments` per employee, ordered by `paid_on`, `created_at`; the free `note` is never returned. `PayslipSource::currentNumber(string $periodId): ?int` (the approved snapshot's number, null when not approved), for Tasks 6 and 8.

- [ ] **Step 1: Write the failing tests:** `test_open_closed_and_stale_snapshot_are_refused_with_wrong_state` (provider over the three states plus a reopened-then-closed period whose first snapshot is stale); `test_version_mismatch_is_a_conflict`; `test_returns_the_current_snapshot_lines_not_live_data` (change an attendance day after approval: the returned `net.final` is unchanged); `test_payments_returns_only_non_cancelled_rows_in_date_order_without_the_note`; `test_empty_group_returns_no_lines`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayslipSourceTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the three methods.
- [ ] **Step 4: Run** the filter, then `--filter='PayrollSnapshotServeTest|PayrollApiTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payroll): payslip source reads the approved snapshot and active payments"`

### Task 5: PayslipRows and PayslipPdf (the snapshot)

**Files:**
- Create: `Pdf/Application/Types/PayslipRows.php`, `Pdf/Application/Types/PayslipPdf.php`
- Modify: `PdfExports::document()` (`PdfExports.php:38-43`)
- Test: `backend/tests/Feature/PayslipRowsTest.php`, `backend/tests/Feature/PayslipDocumentTest.php`

**Interfaces:**
- Produces: `PayslipRows::of(string $group, array $components): array{rows: list<array{key: string, kind: 'add'|'deduct', amount: numeric-string}>, additions: string, deductions: string, net: string}` over a line's `components` (each `{computed, override, final}`). Rules: template rows in the spec's order always present (`insured_basic`, `incentives`, then office `travel`, `overtime`, `tower` printed under the key `transport`; engineers and permanent workers `overtime`, `transport`, `outside`; then `lateness`, `advances`, `absence`); `incentives` = `salary.final − insured_basic.final` (Money::sub, round6) under add, an override on `incentives` ignored; every other component with a non-zero `final` after the template rows by `Component::sign()` (+1 add, −1 deduct), never `salary`, `net`, `insurance_company`, `incentives`, `insured_basic`, `tower` (office); throws `PayrollRefused::because(PayslipNetMismatch, details: [['field' => 'employee', 'code' => 'payslip_net_mismatch', 'message' => <employee code>]])` (the envelope's details shape, as `PayrollGuard.php:27`) when `additions − deductions` differs from `net.final` at 6 decimals. Row label text lives in the view, not here.
- `PayslipPdf implements PdfDocument`: `rules()` is `[]`; `normalise()` identity; `snapshot(string $employeeId, array $fields, null $scope, true $showsPay)` where `$fields` is the issuer's payload `{line, period: {id, group, start, end, number}, payments, company_insurance_number}`: reads the employee with `Employee::withTrashed()` (archived leavers get a payslip; precedent `AdvanceRequestPdf.php:9`) for `name_ar, name_en, code, gender, national_id, insurance_no, pay_method, bank_account`, builds `notes` (decision "Notes cell": one `bank_transfer` or `cash` entry per payment with its `paid_on`, the account from the employee record at generation and omitted when blank; with no payment `will_bank` or `will_cash` from `pay_method`), returns `[$employeeId, <snapshot keys of the API contract>]`; `subjectColumn()` is `employee_id`; `view()` returns `['pdf.payslip', ['title' => 'مفردات مرتب', 'period' => …]]`; `approval()` throws `ConcurrencyConflict`, `signable()` is `whereRaw('false')` (as `OvertimeRequestPdf.php:78-86`).

- [ ] **Step 1: Write the failing tests** in `PayslipRowsTest`: `test_office_prints_travel_and_tower_as_transport_and_never_repeats_tower`; `test_engineer_and_permanent_worker_print_transport_and_outside_not_travel`; `test_zero_template_rows_still_print_in_order`; `test_non_zero_extras_print_after_the_template_rows` (bonus, `unpaid_leave`, `sick_cut`, `not_employed`, `negligence`, `deduction`, `insurance_employee`, `income_tax`, each under its `Component::sign()` column); `test_insurance_company_salary_and_net_never_print`; `test_additions_minus_deductions_equal_the_snapshot_net_for_each_of_the_three_types` (fixtures from the October engineer, permanent worker and an office line); `test_an_overridden_component_prints_its_final_value`; `test_incentives_is_final_salary_minus_final_insured_basic_under_a_salary_override`; `test_blank_insured_basic_puts_all_of_the_salary_in_incentives`; `test_insured_basic_above_salary_prints_negative_incentives_under_additions`; `test_a_net_that_does_not_match_is_refused_with_the_employee_code`.
  In `PayslipDocumentTest`: `test_notes_one_line_per_active_payment_by_method_and_date`; `test_bank_transfer_prints_the_employee_record_account_and_omits_it_when_blank`; `test_no_payment_and_bank_prints_will_bank_not_a_payment_claim`; `test_no_payment_and_cash_prints_will_cash`; `test_the_payment_note_is_never_in_the_snapshot`; `test_snapshot_freezes_the_insurance_numbers_and_the_company_number_from_the_setting`; `test_blank_insurance_and_national_numbers_stay_blank`; `test_an_archived_employee_still_snapshots`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter='PayslipRowsTest|PayslipDocumentTest'`. Expected: FAIL.
- [ ] **Step 3: Implement** the two classes (amounts through `Payroll\Domain\Money`; no floats) and the `document()` arm.
- [ ] **Step 4: Run** the filters and Task 3's. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): row selection and the frozen snapshot"`

### Task 6: PayslipIssuer, controller, routes (shared: routes)

**Files:**
- Create: `Pdf/Application/PayslipIssuer.php`, `Pdf/Presentation/PayslipController.php`, `Pdf/Presentation/ExportRows.php`
- Modify: `PdfController.php` (delegate `row()` and `queued()` to `ExportRows`), `backend/routes/api.php` (inside the `payroll/{group}/{period_start}` group, `:202-216`)
- Test: `backend/tests/Feature/PayslipIssueTest.php`

**Interfaces:**
- Produces: `PayslipIssuer::issue(Period $p, int $version, ?string $employeeId, string $key, Authenticatable $actor, ?string $scope): array{0: list<stdClass>, 1: bool, 2: list<array{employee_id: string, code: 'net_overridden'}>}` (rows, whether this call made them, the skipped lines). In one `DB::transaction`: refuse a scoped caller and a caller without `hr_forms.generate` at All or `employee.view` at All (403, as `PdfExports.php:56-58`); `PayslipSource::approved`; lock the actor's `users` row (`PdfExports.php:68`); replay check on the derived keys (rows with `requested_by` = actor and `idempotency_key` in the derived set: same period and employee set returns them with `false`, anything else is `ConcurrencyConflict`; deleted rows count, `PdfExports.php:70-75`); select the lines (all, or the one: 404 when absent); build each snapshot with `PayslipPdf::snapshot`, and in a bulk catch `PayslipNetMismatch` per line (an overridden `net`, owner 2026-11-29): that line is left out and listed in `skipped` with code `net_overridden`, while a single-employee request lets the refusal through; `reserveSerials(Payslip, N)` with N the lines kept; insert each via `storeUnsigned(..., $periodId)` with `regenerated_from_id` = the employee's latest unsigned payslip row of the same period (supersede); one `CREATED` audit per row (fields `group, period_start, snapshot_number`). Empty selection (or every line skipped) returns `[[], false, skipped]` without touching the counter. `PayslipController::{store, index}` validate with a `PayslipController::RULES` constant (`version` integer required, `idempotency_key` uuid required, `employee_id` uuid optional, group in the three monthly types) and queue `RenderPdf` per new row via `ExportRows::queued`, so an unreachable queue fails only that row (Retry appears).
- Routes: `Route::post('payslips', [PayslipController::class, 'store'])->middleware(['permission:hr_forms.generate', 'permission:payroll.view'])`; `Route::get('payslips', [PayslipController::class, 'index'])->middleware(['permission:hr_forms.view', 'permission:payroll.view'])`.

- [ ] **Step 1: Write the failing tests:** `test_hr_bulk_issues_one_row_per_snapshot_line_with_consecutive_serials_in_code_order`; `test_one_employee_issues_one_row_and_a_reprint_takes_a_new_serial_and_supersedes_the_earlier_row`; `test_a_second_bulk_supersedes_each_employees_earlier_row_and_keeps_it_listed`; `test_october_payslip_does_not_supersede_septembers`; `test_open_closed_and_stale_periods_are_refused_wrong_state_and_write_nothing`; `test_day_laborer_group_is_422`; `test_stale_version_is_409_and_writes_nothing`; `test_replay_of_the_same_key_returns_the_same_rows_with_200_and_queues_nothing`; `test_same_key_with_another_employee_or_period_is_409`; `test_two_concurrent_bulks_with_different_keys_never_duplicate_a_serial` (second waits on the period row lock, then supersedes); `test_failure_in_the_middle_rolls_back_every_row_and_the_counter` (force the third snapshot to throw); `test_each_row_writes_a_created_audit_entry_without_figures`; `test_empty_group_answers_an_empty_list_and_spends_no_serial`; `test_archived_leaver_in_the_snapshot_gets_a_payslip`; `test_employee_not_in_the_snapshot_is_404`; `test_a_bulk_with_one_overridden_net_issues_n_minus_one_rows_and_returns_that_employee_in_skipped` (serials stay consecutive over the N−1 rows, one audit per row); `test_a_single_issue_for_an_employee_with_an_overridden_net_is_refused_payslip_net_mismatch`; `test_a_replay_of_a_bulk_with_a_skipped_employee_returns_the_same_rows_and_skipped`; `test_each_row_is_queued_for_render_and_a_dispatch_failure_marks_only_that_row_failed`; `test_reopen_keeps_issued_rows_and_issuing_needs_approved_again_with_new_serials`; permissions: `test_hr_and_developer_may_issue`; `test_ceo_gets_403_on_issue`; `test_manager_gets_403_on_every_payslip_route`; `test_hr_without_payroll_view_gets_403`; `test_a_caller_with_generate_but_no_employee_view_all_gets_403`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayslipIssueTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the issuer, the controller, the presenter extraction (no behaviour change: `PdfApiTest` stays green) and the routes.
- [ ] **Step 4: Run** the filter, `--filter='PdfApiTest|PdfManagerAdvanceTest|HrFormViewsTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): issue payslips for a period in one transaction"`

### Task 7: Blade view, page shell, smoke case

**Files:**
- Create: `resources/views/pdf/payslip.blade.php`, `resources/views/components/pdf/payslip-sheet.blade.php`
- Modify: `resources/views/pdf/page.blade.php` (paper `bare`: no fixed `.serial` div), `backend/tests/Smoke/render-hr-form.php`, `backend/CLAUDE.md`
- Test: `backend/tests/Feature/PayslipViewTest.php`

**Interfaces:**
- Produces: component `<x-pdf.payslip-sheet :snapshot :serial :feminine />` rendering one `.sheet` (210 x 297 mm, `position: relative`, `break-after: page`): header «اسم الشركة/ سمارت تكنولوجى للأنظمة المتكاملة», «الرقم التأمينى/» (company) , the employee's «الرقم التأمينى/» and «الرقم القومى/», title «راتب شهر M/YYYY» and the small «من … إلى …» line, name and code with «اسم الموظف/الموظفة/», the five-column table «البنود | أضافة | خصم | الصافى | ملاحظات» with the labels of Task 5 keys, the total row «اجمالى الراتب», the notes cell wording of spec decision 5, «توقيع الموظف/الموظفة/» and the sheet's own serial «الرقم المسلسل» absolute at the bottom left. No HR or CEO line.

- [ ] **Step 1: Write the failing tests** (render with `view()->render()` on a fixture snapshot, assert on text): `test_title_month_is_the_period_end_month_and_field_types_print_the_dates_line`; `test_office_title_is_its_calendar_month_with_the_dates_line` (the line shows `من 2026/11/01 إلى 2026/11/30`); `test_masculine_and_feminine_wording_changes_only_the_two_labels`; `test_table_rows_in_the_template_order_with_two_decimals_and_the_total_row`; `test_amounts_are_two_decimals_without_rounding_the_snapshot` (`1234.505000` prints `1234.51`, half-up per `Money::round2`, no digit grouping); `test_notes_cell_wording_for_each_note_kind`; `test_no_hr_or_ceo_signature_line`; `test_company_insurance_number_comes_from_the_snapshot_not_a_literal` (render with `1111111`); `test_serial_is_printed_inside_the_sheet`; `test_the_view_has_no_fixed_serial_div_for_paper_bare`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayslipViewTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the view, the component and the `bare` paper. Add a `payslip` form to the smoke with cases `office`, `engineer`, `female`, `paid`, `long` (the `long` case: 255-character name, 255-character bank account, 12 non-zero extra rows; the smoke's page-count check must report one page), as `backend/CLAUDE.md` documents for the other forms.
- [ ] **Step 4: Run** the filter, then the smoke per `backend/CLAUDE.md` (`HRMS_SMOKE_FORM=payslip`). Expected: PASS, one page per case.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): payslip page layout"`
- [ ] **Step 6: Screenshots.** Run `verify-hrms` on the smoke PDFs (the cases above, rendered pages) and attach them to the PR; the owner approves before merge. Run `code-review` and `security-review`; fix; merge after the other developer reviews.

---

# PR 2: combined download

Issue: **Payslip PDF: download all as one PDF**. Branch `claude/payslip-bundle`, from `main` with PR 1 merged. **security-review: yes** (a stored pay-bearing file behind new routes). No screenshots; the combined PDF's page count and per-page serials are asserted by tests and a pdftotext check. Shared file edited: `routes/api.php`.

### Task 8: PayslipBundle, job, endpoints (shared: routes)

**Files:**
- Create: `Pdf/Application/{PayslipBundle,RenderPayslipBundle}.php`, `resources/views/pdf/payslip-bundle.blade.php`
- Modify: `PdfRendererInterface::pdf(string $html, int $timeout = 45): string` and `BrowsershotPdfRenderer.php:29` (`->timeout($timeout)`), `FilePdfAssets::fonts(): array` with `RenderPdf::html` (`RenderPdf.php:105-107`) using it, `PayslipController` (three actions), `backend/routes/api.php`
- Test: `backend/tests/Feature/PayslipBundleTest.php`

**Interfaces:**
- Produces: `PayslipBundle::current(Period $p): array{period_id: string, rows: list<stdClass>}`: the unsigned, undeleted, non-superseded payslip rows of the period whose `snapshot_number` equals `PayslipSource::currentNumber`, in serial order; `PayslipBundle::key(list<stdClass>): string` (`sha1` of the ordered ids); `PayslipBundle::state(Period $p): array{status, rows}` (file exists: ready; a cache key `payslip-bundle:pending:{key}` or `:failed:{key}`; else none); `PayslipBundle::request(Period $p): array{status: 'ready'|'pending'}` (409 `PayslipsNotReady` unless every line of the snapshot has a `ready` current row, except a line `PayslipRows::netOverridden` reports, which has no row and is left out of the file (owner, 2026-11-29), 409 wrong state unless approved; dispatches `RenderPayslipBundle(periodId, key)` with `afterCommit`, sets the pending key); job: builds the HTML from the stored snapshots only (the view loops the same `x-pdf.payslip-sheet`, each page with its row's serial and gender wording), renders with the 240 s timeout, writes to a temporary path then moves, deletes the period's older bundle files, clears the pending key, sets `failed` on the last failed attempt (`$timeout = 300`, `$tries = 1`).
- Routes (permissions as PR 1 reads): `POST payslips/bundle` needs `hr_forms.view` + `payroll.view` + pay visibility; `GET payslips/bundle/download` the same. `GET payslips` (Task 6) now fills `bundle`.

- [ ] **Step 1: Write the failing tests:** `test_bundle_holds_one_page_per_current_row_in_serial_order_each_with_its_own_serial` (render with the fake renderer capturing the HTML; assert N `.sheet` sections and the serials in order; one real-render case guarded by the smoke); `test_bundle_uses_the_stored_snapshots_not_live_data` (change an attendance day and the employee's name after issuing: the HTML shows the frozen values); `test_bundle_excludes_superseded_rows_and_rows_of_an_older_snapshot_number`; `test_request_is_409_not_ready_when_a_line_has_no_row_or_a_pending_or_failed_row`; `test_request_is_wrong_state_when_not_approved`; `test_same_set_is_a_cache_hit_returns_ready_and_queues_nothing`; `test_a_new_issue_changes_the_key_and_replaces_the_stored_file`; `test_state_reports_none_pending_ready_failed`; `test_download_streams_the_pdf_with_private_headers_and_404_without_a_file`; `test_ceo_may_request_and_download`; `test_manager_and_a_caller_without_employee_view_all_get_403_or_404`; `test_renderer_receives_the_long_timeout_and_render_pdf_keeps_its_default`.
- [ ] **Step 2: Run** `<be> php vendor/bin/phpunit --filter=PayslipBundleTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the classes, the view (it extends `pdf.page` with paper `bare` and the same `@section('css')` include as `pdf.payslip`), the renderer parameter and the routes. Restart the pdf worker (`docker compose restart worker-pdf`).
- [ ] **Step 4: Run** the filter, then `--filter='Payslip|Pdf'`; run the smoke with a 60-row bundle and check the render finishes inside the 240 s timeout (`pdfinfo` page count 60). Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): download all payslips of a period as one pdf"`
- [ ] **Step 6:** `code-review`, `security-review`, fix, merge after the other developer reviews.

---

# PR 3: UI

Issue: **Payslip PDF: payroll page actions and forms list**. Branch `claude/payslip-ui`, from `main` with PR 2 merged. No security-review (no new permission logic; the API decides). **Ends with `verify-hrms` screenshots** at 375, 1024 and 1440 px, Arabic and English, light and dark, approved by the owner before merge. Shared files edited: `frontend/src/locales/{ar,en}.json`.

### Task 9: Payroll page group and row actions, forms list, setting field

**Files:**
- Create: `frontend/src/pages/payroll-payslips.tsx`
- Modify: `frontend/src/components/PdfPanel.tsx:15,46-` (`PdfType` adds `'payslip'`; `PDF_TYPES.payslip = { title: 'hrForms.payslip', ownScope: false, fields: [] }`; `PdfPanel` is never mounted for it), `frontend/src/pages/payroll.tsx`, `frontend/src/pages/settings.tsx:19-21` (a `company` group with `company_insurance_number`, a text input with `inputMode: 'numeric'`), locales
- Test: `frontend/src/pages/payroll-payslips.test.tsx`, `frontend/src/pages/hr-forms.test.tsx`, `frontend/src/pages/settings.test.tsx`

**Interfaces:**
- Consumes: the API contract above and `lib/payslips.ts` (Task 2).
- Produces: `PayslipActions({ group, start, path, payroll })` (a bar under the close/payout bar: «إصدار المفردات» and «تحميل الكل», shown only when `payroll.state === 'approved'`, the group is not `day_laborer`, and the caller `can('hr_forms.generate')` and `can('payroll.view')`; «تحميل الكل» needs `can('hr_forms.view')`); `PayslipRowAction({ employeeId, row, path, version })` (a per-line button «إصدار مفردات» when no row exists and «إعادة إصدار» when one does, with the row's status badge and a download link to `/hr-form-exports/{id}/download` when `ready`). The request key is `crypto.randomUUID()` kept in a ref while a request fails or is unanswered, as `PdfPanel.tsx:162-172` does; a stale-version 409 goes through `staleToast`. after a bulk, a non-empty `skipped` shows an alert listing each skipped employee (name from the sheet line, reason `payroll.payslip.skippedNetOverridden`: the net was overridden, revert it to issue) and stays until dismissed; «تحميل الكل» posts the bundle request, polls `GET .../payslips` every 3 s while `bundle.status` is `pending` (as `hr-forms.tsx:59-64`), then downloads with `apiBlob`; `pending` and `failed` show a status line and a retry.
- Locale keys (both languages, under `payroll.payslip.*` and `hrForms.payslip`, `settings.company_insurance_number`): issue, issueOne, reissue, downloadAll, building, notReady, failed, confirm text for a second bulk run («سيصدر رقم مسلسل جديد لكل موظف»), statuses, skipped (alert title) and skippedNetOverridden.

- [ ] **Step 1: Write the failing tests:** `test_group_actions_show_only_for_an_approved_monthly_group_and_a_caller_with_the_permissions` (hidden for open, closed, day laborer, a CEO without generate, a manager); `test_issue_posts_version_and_a_stable_key_and_replays_the_same_key_on_retry`; `test_a_stale_version_409_shows_the_reload_toast`; `test_a_second_issue_asks_confirmation_before_posting`; `test_a_bulk_answer_with_skipped_shows_an_alert_naming_each_skipped_employee_and_none_when_empty`; `test_row_action_posts_the_employee_id_and_shows_reissue_when_a_row_exists`; `test_row_status_pending_ready_failed_and_the_download_link`; `test_download_all_polls_while_pending_then_downloads` (fake timers); `test_download_all_disabled_with_the_not_ready_message_on_409`; `test_actions_render_in_arabic_and_english_without_missing_keys` (the project's locale-parity test stays green); in `hr-forms.test.tsx`: `test_payslip_rows_are_listed_with_the_type_label_and_filterable`; in `settings.test.tsx`: `test_company_insurance_number_saves_digits_only`.
- [ ] **Step 2: Run** `npm run test -- payroll-payslips hr-forms settings`. Expected: FAIL.
- [ ] **Step 3: Implement** the component file, mount it in `payroll.tsx` beside `PayrollActions` and in `LineRow` beside the payout cells (the cell shows only for approved sheets), the `PDF_TYPES` entry, the settings field and the locale keys.
- [ ] **Step 4: Run** `npm run test`, `npm run lint`, `npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "feat(payslip): payroll page actions and forms list"`
- [ ] **Step 6: Screenshots.** Run `verify-hrms` (approved period with issued, pending and failed rows; the bundle pending then ready) at 375, 1024, 1440, `ar` and `en`, light and dark; the owner approves before merge. Run `code-review`, fix, merge after the other developer reviews.

---

## Spec test coverage

Each line of the spec's Testing section maps to a task.

- Row selection per type, zero rows, extras, `insurance_company`: Task 5 `PayslipRowsTest`.
- Net equals snapshot net, override prints `final`, three types sum to the net, no `salary` row: Task 5.
- Office `tower` as «بدل انتقالات», not repeated: Task 5 `test_office_prints_travel_and_tower_as_transport_and_never_repeats_tower`.
- Salary override incentives: Task 5.
- Notes cell (payments, none+bank, none+cash, no claim, note never printed): Task 5 `PayslipDocumentTest`, wording Task 7.
- Gender wording: Task 7.
- Approval gate (open, closed, stale, day laborers): Tasks 4 and 6.
- Consecutive serials in one bulk and one transaction: Tasks 3 and 6.
- Permissions (HR and Developer yes, CEO view and download only, manager no, own-scope grants cannot list, show, download or generate): Tasks 3 and 6.
- October does not supersede September: Task 6.
- Combined PDF one page per row with each serial: Task 8.
- Screenshots of the PDF pages and the UI: PR 1 Task 7 step 6 and PR 3 Task 9 step 6.

## Unverified at plan time

- Settled by the owner on 2026-11-29 (was: an overridden `net` blocks the whole bulk): the bulk skips that employee and reports them in `skipped`; issue the rest. Nothing left to verify.
- Whether payments of a cycle before a reopen stay active (the notes read all non-cancelled rows of the period).
- Whether a 60-page combined render fits 240 s (Task 8 step 4 measures it).
- The position of «خارج الإسكندرية» after «بدل انتقالات» for field types (the spec lists the two but not their order).
