# Payout (Release 2, item 6): design

Date: 2026-11-28. Status: draft, awaiting the owner's approval. The decisions below are the owner's (2026-11-28) or marked "controller's call"; everything marked ⚑ is a
proposal of the author, "proposed, owner to confirm", and is listed again at the end. Inputs: `docs/hrms-module-plan.md` Release 2 item 6
("Payout: paid flag + how received") and the "Payout" settled row (line 28), `docs/calculations.md` §9 and "Not calculated by the system" (line ~361),
`docs/excel-system-analysis.md` (the Excel remarks «تم التحويل» and «استلام نقدى» and the received date, lines ~72 and ~186), and the payroll period close
spec (2026-11-28), which defers "reopen after paid" to this item. No code in this PR.

## Decisions (binding, from the owner, 2026-11-28)

1. Payout happens only on an **approved** period (the CEO's approval, item 5). There are no bank files.
2. **Partial payment happens.** Payout is a ledger of **payments** per employee per group-period (amount, paid date, method, optional note). An employee is
   *fully paid* when the sum of their active payments equals the net in the current approved snapshot.
3. **Reopen after payments is allowed, and the payments stay.** Withdraw, refuse and reopen never erase a payment. After re-approval, every employee whose new
   net differs from what was paid shows a **difference**: remaining to pay (HR pays it as a new payment) or overpaid (shown until HR handles it manually, for example
   by a manual deduction in a later period; the system deducts nothing automatically). This settles point 11 of the close spec: reopen from `approved` stays allowed
   whatever payments exist.
4. The payout UI lives **inside the «المرتبات» page**, not on a separate page. When the period is approved, each line gets paid, remaining and status columns and a
   «صرف» action; plus a bulk «صرف المحدد» and a filter (all, unpaid, partial, difference).
5. **Methods are only `cash` (نقدي) and `bank_transfer` (تحويل بنكي).** No wallet, no "other". The note is optional for every payment, never required.
6. The **printed payout sheet with signatures** (the Excel's per-group sheet, «توقيع مدير الشركة») belongs to item 7 (PDF), not to this item.
   - **Correction (2026-12-05):** the Excel shows a sheet per person, not per group, and the owner deferred the sheet until the client answers question 30 in `docs/client-questions.md`.

Controller's calls (the owner is not asked; they stand unless the owner objects):

7. A **negative net** owes nothing: `due = max(net, 0)` and the line reads `paid` (controller's call).
8. **Cancelling a payment is allowed in any period state**, not only while approved, because it pays no money; it still needs a reason and the period's `version`
   (controller's call).
9. An employee who has payments but is **no longer a line of the new snapshot** after a reopen is shown as a line with 0 due and status `overpaid`
   (controller's call).
10. The bulk response's `skipped` list rides `meta.skipped`: `ApiEnvelope::single` already takes extra `meta` keys (controller's call).
11. **Precision** (controller's call, resting on the owner's answer to client question 12: pay as computed, at 2 decimals; owner to check): `due` is the net rounded
    **half-up to 2 decimals**, the number shown and handed over (then `max(…, 0)`). Payment amounts take **at most 2 decimals**. Status and `payment_exceeds_remaining`
    compare at 2 decimals. The 6-decimal net itself is unchanged: payroll formulas, snapshots and the October fixtures are untouched.
12. **`has_difference`** (controller's call): true when the line's status is not `paid` (so partial or overpaid) and some active payment was made under an earlier snapshot whose `due` differs from the current `due`, read from
    that snapshot's data through the payment's `payroll_snapshot_id` (no new column). A partial payment under an unchanged net is not a difference, and a line settled under the new net reads `paid` with no marker (the filter lists only lines needing HR action).
13. **Synthetic line** (controller's call; a payee no longer in the snapshot, decision 9): sorted after the real lines by employee code, flagged `not_in_sheet`, with no
    `components`, not counted in `line_count` or in the component totals, counted only in the payout totals (paid, overpaid). The row does not expand in the UI.
    Cancel works on its payments; recording on it is 404.
14. **No period row** (controller's call): `version` is a nullable int, as in the transitions. Record on a period with no row, or not approved, is 409 `payroll_wrong_state`.
15. **Bulk with an unknown employee** (controller's call): an `employee_id` that is not a line of the sheet refuses the whole batch with 404 and nothing is written.
    `skipped.reason` is only `nothing_remaining`.
16. **Cancel takes the same path as record** (controller's call): shared advisory lock, `lockForUpdate` on the period row, `version` check; a stale page gets the usual
    409 `conflict` and reloads.

## Terms

Proposed new glossary terms (CONTEXT.md is not edited in this PR; the build PR adds them): **Payout** (الصرف), HR's recording of how and when each employee's
net was paid; **Payment** (دفعة), one recorded amount paid to one employee for one group-period, with its paid date and method; **Payment method** (طريقة الصرف),
one of cash, bank transfer; **Remaining** (المتبقي), the net minus the active payments, never below zero; **Payout difference** (فرق الصرف), a
line whose payments no longer match its approved net after a reopen: remaining to pay, or overpaid (مدفوع زيادة). "Payment" is not "advance" (a loan, §6) and not
"payslip" (item 7).

## Data

One new table, `payroll_payments` (migration `…_create_payroll_payments_table.php`, `standardColumns`, soft deletes unused: no row is ever deleted):

| Column | Meaning |
|---|---|
| `payroll_period_id` | FK to `payroll_periods` (restrict on delete), the group-period |
| `employee_id` | FK to `employees` (restrict) |
| `payroll_snapshot_id` | FK to `payroll_snapshots` (restrict): the cycle the payment was made under ⚑ |
| `amount` | `NUMERIC(18,6)`, check `amount > 0`; the application accepts at most 2 decimals (decision 11) |
| `paid_on` | date: the day the money was handed over (the Excel's received date, column AC) |
| `method` | string, check in `cash`, `bank_transfer` |
| `note` | text nullable, at most 500 characters |
| `cancelled_at`, `cancelled_by`, `cancel_reason` | all null, or all set (check); the row is kept |

Indexes: `(payroll_period_id, employee_id)`. A payment is **active** while `cancelled_at` is null. Payments are not stored in the snapshot's jsonb: snapshots
go stale on reopen and payments must survive it.

Methods map to the Excel remarks: «استلام نقدى» is `cash`; «تم التحويل» is `bank_transfer`. A fixed list (rather than free text) gives totals per
method. Arabic labels: نقدي, تحويل بنكي. The note is optional for every payment.

## Status (derived on read, never stored) ⚑

For one line of the sheet while the period is `approved`:

- `due` = `max(round_half_up(net, 2), 0)`, where `net` is the line's final net in the current snapshot (`data.lines[].components.net.final`, overrides included; the
  one with `stale_at` null), still 6 decimals in the snapshot (decision 11). A negative net (flag `negative_net`) owes nothing and the line reads `paid` (controller's call).
- `paid` = Σ active payments of the employee in the period.
- `remaining` = `max(due − paid, 0)`; `overpaid` = `max(paid − due, 0)`.
- `status` (compared at 2 decimals): `unpaid` (paid = 0, due > 0), `partial` (0 < paid < due), `paid` (paid = due; a line with due 0 and no payment also reads `paid`, with nothing to do),
  `overpaid` (paid > due). `overpaid` can only arise after a reopen changed the net.
- `has_difference`: the status is not `paid` (partial or overpaid) and some active payment was made under an earlier snapshot whose `due` (read from that snapshot's data via the payment's `payroll_snapshot_id`)
  differs from the current `due` (decision 12); it clears once the line is settled. This is the «difference» filter; it separates "the net moved after we paid" from an ordinary partial payment under
  an unchanged net, which is not a difference.
- An employee with active payments in the period who is **not a line of the current snapshot** (after a reopen and re-approval) is added to the sheet as a
  **synthetic line** (decision 13): `due` 0, `paid` their payments, status `overpaid`, `has_difference` true, flagged `not_in_sheet`, sorted after the real lines by
  code, no `components`, not in `line_count` or the component totals, counted only in the payout totals (paid, overpaid).

All arithmetic is bcmath on decimal strings; the only rounding is the 2-decimal half-up of `due` (decision 11), never of an intermediate payroll value; 2 decimals on display (CLAUDE.md "Invariants"; `Money`). While the period is
`open` or `closed` (after a reopen), the sheet shows `paid` and the payments list only, with no remaining or status: the net may still change ⚑.

## States and who may write

Payout adds no state to `payroll_periods`. Recording a payment is allowed only while the period is `approved`; cancelling one is allowed in any state (controller's call: it pays no money):

| Write | Permission | State | Reason | Result |
|---|---|---|---|---|
| record payment (single or bulk) | `payroll.pay.all` | approved | no | one active payment per employee |
| cancel payment | `payroll.pay.all` | any | required, 1 to 500 characters | payment kept, marked cancelled |

Recording in any other state (open, closed, a missing period row) is 409 `payroll_wrong_state`, the code the close transitions already use (`PayrollRefusal::WrongState`).
Every write carries the period's `version`, a nullable int as in the transitions (null when the period has no row; a record then is 409 `payroll_wrong_state`), as the close actions do; a stale version is 409 `conflict`
(`ConcurrencyConflict`), so a reopen between the page load and the click is detected. Payments do not bump the version (only transitions do), so two payers on
one period do not conflict with each other.

**Locking.** A payment write (record or cancel) takes the same path (decision 16) in one transaction: `PayrollGuard` shared lock on the period key (so a transition, which takes it exclusive, waits for the
write and a write waits for a transition), then the `payroll_periods` row `lockForUpdate` (serialises payers, so the exceeds-remaining check cannot be raced by two
payments to one employee), then the version check, then for a record the state check and the remaining check, then the insert (or the cancel update) and audit entry.
New `PayrollGuard::assertApproved(Period)` does the shared lock and refuses unless the state is `approved` (the opposite of `assertOpen`; a fresh query, never cached);
record calls it; cancel takes the same shared lock, the row lock and the version check, but no state check. Lock order is unchanged: payroll key
last, no ledger lock taken.

**Checks per payment** (422 unless stated):

- `amount`: positive decimal string, at most 2 decimals (a 3-decimal amount is 422), at most `remaining` of the line (compared at 2 decimals): else 422 `payment_exceeds_remaining` (details name the employee and
  the remaining). A line with `remaining` 0 refuses any amount the same way, so a double click on a full payment is refused, not duplicated.
- `paid_on`: a date, not after today (Africa/Cairo) and not before the period start ⚑ (a day laborer's 1–15 period can be paid on the 16th; money cannot have
  been paid for a period before it began).
- `method`: `cash` or `bank_transfer`; `note` optional, at most 500 characters.
- the employee must be a real line of the sheet, else 404 (as `PayrollSheet::employee`); a synthetic `not_in_sheet` line is not payable, so recording on it is 404 too.

Cancel: the payment must be active and in this period (else 404; already cancelled is 409 `payment_cancelled` ⚑). It needs no remaining check (cancelling only
lowers `paid`) and no state check, but it does take the lock and the `version` check like a record (a stale page gets 409 `conflict`): it works while the period is open, closed or approved (controller's call), so a payment typed wrongly is fixed at once.

**Reopen with payments.** `PayrollClose::reopen` is unchanged: no payment check, no payment touched. The reopen dialog tells HR that recorded payments stay ⚑.
Withdraw and refuse (from `closed`) likewise. After the next approval, the new snapshot's net decides each line's difference.

## Bulk

HR selects lines and enters one `paid_on`, `method` and `note`. Each selected line receives one payment of its full `remaining`. A line with nothing remaining
(paid, overpaid, or due 0) is skipped and reported (`reason` is only `nothing_remaining`), never an error for the batch; every other line is recorded in the same transaction, so a refused batch
(wrong state, stale version, bad date, or an `employee_id` that is not a real line of the sheet: 404 for the whole batch) records nothing. Partial amounts are entered per line only. Bulk never records an amount the user typed.

## Permissions (data, checked by name)

⚑ New `payroll.pay.all` (scope `all` only). Migration `…_add_payroll_pay_permission.php`, in the style of `2026_11_28_100002_add_payroll_close_permissions.php`:
it goes to every role that holds `payroll.manage.all` (HR, developer), so a renamed or added role keeps working; the CEO does not get it. `down()` deletes it.
Anyone with `payroll.view.all` (the CEO) sees the payout columns, read-only. A site manager holds neither and sees nothing (they never see wages). No
separation of duties: the developer may pay and approve the same period ⚑ (as in the close spec).

## API (`/api/v1/payroll/{group}/{period_start}`, CRM envelope)

Routes are added by the owner's side (`routes/api.php` is a shared file); this spec only defines them. Both are `POST`, JSON, response 200 with the same
sheet as `GET …/` so the page re-renders from one call; 403 without the permission; 422 for validation or an unknown group or period start.

| Route | Permission | Body |
|---|---|---|
| `POST …/payments` | `payroll.pay` | `{version: int\|null, employee_id, amount (≤ 2 decimals), paid_on, method, note?}` |
| `POST …/payments/bulk` ⚑ | `payroll.pay` | `{version: int\|null, employee_ids: [id…], paid_on, method, note?}` |
| `POST …/payments/{payment}/cancel` | `payroll.pay` | `{version: int\|null, reason: string 1..500, required}` |

Single and bulk are two routes because their bodies differ (an amount, or none) ⚑. The bulk response also carries `skipped: [{employee_id, reason:
"nothing_remaining"}]` in `meta.skipped` beside the sheet (`ApiEnvelope::single($request, $sheet, 200, ['skipped' => …])`; controller's call).

`version` is a nullable int, as in the transitions: null means the period has no row, which a record refuses with 409 `payroll_wrong_state`.

`GET …/` and `GET …/employees/{employee}` (permission `payroll.view`) gain, per line, a `payout` object, built at serve time from `payroll_payments`
(never from the snapshot), and the sheet gains a `payout` totals block:

```json
"payout": {
  "due": "315451.000000", "paid": "100000.000000", "remaining": "215451.000000", "overpaid": "0.000000",
  "status": "partial", "has_difference": false,
  "payments": [{"id": "…", "amount": "100000.000000", "paid_on": "2026-11-27", "method": "cash", "note": null,
                "snapshot_number": 1, "created_by": {"id": "…", "name": "…"}, "created_at": "…",
                "cancelled_at": null, "cancelled_by": null, "cancel_reason": null}]
}
```

Outside `approved`, `due`, `remaining`, `overpaid` and `status` are null, and the payments list stays (with its cancel action). One query loads the period's payments, grouped by employee (no N+1). A synthetic line (`not_in_sheet: true`) carries this `payout` object and no `components`. Cancelled
payments are listed (struck through in the UI) and never counted. The sheet-level block:

```json
"payout": {"due": "…", "paid": "…", "remaining": "…", "overpaid": "…", "by_method": {"cash": "…", "bank_transfer": "…"}, "lines_unpaid": 3, "lines_partial": 1, "lines_difference": 0}
```

Totals are sums over the sheet's lines for `due`, `remaining`, `overpaid` (synthetic lines count in `overpaid` only, and are not in `line_count`); `paid` and `by_method` sum the active payments of the period. Error codes: 409
`payroll_wrong_state` (also a record on a period with no row), 409 `conflict` (stale `version`, on record, bulk and cancel), 409 `payment_cancelled`, 422 `payment_exceeds_remaining`, 422 for an amount with more than 2 decimals, 404 (unknown employee or payment, a synthetic line, an unknown employee in a bulk). New `PayrollRefusal` cases `PaymentExceedsRemaining` (422)
and `PaymentCancelled` (409); messages in Arabic and English under `errors.*`. Raised through `PayrollRefused::because($reason, $params, $details)`, as the guard does.

## Audit and notifications

`AuditLog::record` inside the payment's transaction, entity `payroll_payments`, id the payment (one entry per payment, so a bulk of 40 writes 40). Events in
`PayrollAuditEvents`: `PAYROLL_PAYMENT_RECORDED` (`old_values` null; `new_values`: employee id, period id, snapshot number, amount, paid_on, method, note, as
decimal strings, no floats) and `PAYROLL_PAYMENT_CANCELLED` (`old_values`: `{cancelled_at: null}`; `new_values`: `{cancelled_at, cancelled_by, cancel_reason}`).
`payroll_payments` is written explicitly like the close tables, not an Audited model.

**No notifications.** HR is the only writer and the CEO reads the totals when they open the page; the close cycle already notifies on approve, refuse and close.
A payment notice would carry an amount, which coding standards §9 keeps out of notifications.

## UI («المرتبات», `frontend/src/pages/payroll.tsx`)

- **Payout columns** appear when the period is `approved`: paid, remaining, status (a badge: unpaid, partial, paid, overpaid; a difference marker when
  `has_difference`). Each row has «صرف», opening a `FormDialog`: amount (defaults to the remaining; the input takes 2 decimals), paid date (defaults to today, `max` today, `min` the period
  start), method, note. A row's expand shows its payments list (the synthetic `not_in_sheet` row does not expand: its payments are listed in its cells and cancelled there) with a «إلغاء» action (reason dialog). Rows of a period that is not approved show `paid` and the payments list only (cancel still works).
- **Bulk**: a checkbox column and «صرف المحدد», one dialog (date, method, note) over the selected lines; the result lists skipped lines.
- **Filter**: all, unpaid, partial, difference (client-side over the loaded sheet).
- **Totals card**: the review totals card (`ReviewTotals` in `payroll-close.tsx`) gains paid, remaining, overpaid and a per-method list when approved. The CEO sees
  the same card and columns read-only (no «صرف» actions, `can('payroll.pay')` false).
- **Reopen dialog** shows one line: recorded payments stay and differences appear after re-approval ⚑.
- A new component `frontend/src/pages/payroll-payout.tsx` (dialogs, badge, columns) keeps `payroll.tsx` from growing, as `payroll-close.tsx` did.
- **i18n** (`ar.json`, `en.json`, shared files, the owner's side): `payroll.payout.*` for columns, statuses, filter, dialogs, totals; `payroll.method.cash|bank_transfer`;
  `errors.payment_exceeds_remaining|payment_cancelled`.

## Docs to update in the build PR

- `docs/calculations.md` §9: add a **Payout** bullet. "Payout does not change a formula. Per line while the period is approved: due = max(net, 0) with the net of
  the current snapshot rounded half-up to 2 decimals, payments in at most 2 decimals, paid = Σ active payments, remaining = max(due − paid, 0), overpaid = max(paid − due, 0); status is unpaid, partial, paid or overpaid; a
  line is a difference when it is not paid and an active payment was made under an earlier snapshot whose due differs from the current due. Payments survive withdraw, refuse and reopen; the system
  never recovers an overpayment." Also edit "Not calculated by the system" (line ~361): "Bank transfers: HR only marks 'paid'…" becomes "Bank transfers: HR records
  each payment (amount, date, method); the system sends nothing to a bank."
- Close spec (`2026-11-28-payroll-period-close-design.md`): its "Out of scope" line (~251) and assumption 11 (~286) get a note that item 6 settled it as above.
- `CONTEXT.md`: the proposed terms; `docs/hrms-module-plan.md`: item 6 status and the settled row "Payout" (line 28); `docs/client-questions.md`: nothing new unless the owner raises one.

## Out of scope

The payslip PDF (item 7; it may later print the paid amount), advance disbursement (the advances ledger, §6), end-of-service payout, bank files, notifications
(see above), recovery of an overpayment (HR handles it by hand), cross-period unpaid lists and payout reports (Release 4 reports), payment attachments such as a
receipt image, the printed payout sheet with signatures (the Excel's «توقيع مدير الشركة» sheet; item 7, PDF), and payment edits (a wrong payment is cancelled with a reason and recorded again).

## Build slices

**Slice 1: backend** (TDD; its own PR, merged before Slice 2 starts). Migrations (`payroll_payments`, the permission); `PayrollGuard::assertApproved`; a
`PayrollPayouts` application service (record, record bulk, cancel, and the derivation the sheet uses); `PayrollSheet::sheet`/`employee` gain `payout`; controller,
rules and routes; refusals and audit events; lang. Tests (PHPUnit): record on an approved period; refused with `payroll_wrong_state` on open and closed periods;
`payment_exceeds_remaining` (more than remaining, any amount on a paid line); due rounds half-up to 2 decimals and paying it reads `paid`; a 3-decimal amount is refused 422; exact full payment gives `paid`; partial gives `partial`; bulk pays each remaining,
skips paid lines and records nothing when the batch is refused, and with an unknown employee is refused 404 with nothing written; record on a period with no row is 409 `payroll_wrong_state`; cancel (reason required, row kept, status recomputed, already cancelled 409, allowed on open and closed periods, stale `version` on cancel is 409); paid date in the future and before the period
start refused; a method outside `cash`/`bank_transfer` refused, a payment without a note accepted; a payment whose employee left the new snapshot shows 0 due and `overpaid` as a synthetic line (sorted after the real lines, no components, not in `line_count`, only in the payout totals; recording on it 404); a negative net reads `paid`; reopen keeps payments, and after a changed net and re-approval the line shows remaining or overpaid with
`has_difference`, and an unchanged net stays `paid`; a partial payment under an unchanged net after a reopen is not a difference, a changed net is; paid 100 under snapshot 1, net becomes 120, pay 20 gives `paid` and no difference; stale `version` 409; permission (CEO reads, cannot write; a site manager 403); audit rows with before/after
for record and cancel; totals including per method; two concurrent payments to one line cannot exceed the remaining. `PayrollOctoberTest` unchanged: payout changes
no formula. Gates: `./vendor/bin/pint --test`, `phpstan`, `deptrac`, PHPUnit.

**Slice 2: UI** (second PR, after Slice 1 merges). Columns, dialogs, bulk, filter, totals card, i18n both languages. Gates: vitest (columns by state and
permission, dialogs, filter, locale parity), `npm run build`, lint, then a screenshot gate at 375, 1024 and 1440, Arabic and English, light and dark, for approved
(HR and CEO views), partial, overpaid and a difference after reopen, which the owner approves before merge.

One review per PR (`code-review`; `security-review` for the permission grant), then the other developer reviews.

## Approaches

- **(a) A payments ledger in its own table, UI in the payroll page. Chosen.** Handles partial payments, survives reopen, audits each payment, totals per method.
- **(b) One paid flag per line. Rejected:** partial payment happens (decision 2); a flag cannot hold an amount, a method per payment, or a difference after reopen.
- **(c) Payout stored inside the snapshot. Rejected:** snapshots go stale on reopen and the next close writes a new one, so payments would be lost or copied.
- **(d) A separate payout page. Rejected by the owner** in favour of the payroll page (decision 4). A cross-period unpaid list can come with the Release 4 reports.

## Proposed, owner to confirm (⚑)

1. Status is derived on read, never stored: unpaid, partial, paid, overpaid; `due` is the net rounded half-up to 2 decimals, then `max(…, 0)` (a negative net reads `paid`; decisions 7 and 11, controller's calls); amounts take 2 decimals.
2. Payments live in `payroll_payments`, each tied to the snapshot (cycle) it was made under.
3. (settled by the owner, decision 5)
4. A payment above the remaining is refused (422 `payment_exceeds_remaining`); recording only while approved, else 409 `payroll_wrong_state`; each write carries `version` (nullable int; no row is 409 `payroll_wrong_state`), and payments do not bump it.
5. Bulk pays each selected line's full remaining, skips lines with nothing remaining and reports them; one transaction.
6. Cancel needs a reason (1 to 500) and `version`, keeps the row, works in any period state (controller's call); already cancelled is 409 `payment_cancelled`.
7. Paid date: not after today, not before the period start.
8. New `payroll.pay.all` for HR and the developer; the CEO reads only; no separation of duties.
9. One audit entry per payment recorded and per cancel, with before/after; no notifications.
10. The «difference» filter and `has_difference` compare the due of the payment's snapshot with the current due (decision 12); outside `approved` only `paid` and the list are shown.
11. Bulk is its own route (`…/payments/bulk`); the reopen dialog warns that payments stay.

## Open questions

None.
