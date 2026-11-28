# Payout (Release 2, item 6): design

Date: 2026-11-28. Status: draft, awaiting the owner's approval. The four decisions below are the owner's (2026-11-28); everything marked ⚑ is a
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

## Terms

Proposed new glossary terms (CONTEXT.md is not edited in this PR; the build PR adds them): **Payout** (الصرف), HR's recording of how and when each employee's
net was paid; **Payment** (دفعة), one recorded amount paid to one employee for one group-period, with its paid date and method; **Payment method** (طريقة الصرف),
one of cash, bank transfer, e-wallet, other; **Remaining** (المتبقي), the net minus the active payments, never below zero; **Payout difference** (فرق الصرف), a
line whose payments no longer match its approved net after a reopen: remaining to pay, or overpaid (مدفوع زيادة). "Payment" is not "advance" (a loan, §6) and not
"payslip" (item 7).

## Data

One new table, `payroll_payments` (migration `…_create_payroll_payments_table.php`, `standardColumns`, soft deletes unused: no row is ever deleted):

| Column | Meaning |
|---|---|
| `payroll_period_id` | FK to `payroll_periods` (restrict on delete), the group-period |
| `employee_id` | FK to `employees` (restrict) |
| `payroll_snapshot_id` | FK to `payroll_snapshots` (restrict): the cycle the payment was made under ⚑ |
| `amount` | `NUMERIC(18,6)`, check `amount > 0` |
| `paid_on` | date: the day the money was handed over (the Excel's received date, column AC) |
| `method` | string, check in `cash`, `bank_transfer`, `wallet`, `other` |
| `note` | text nullable, at most 500 characters |
| `cancelled_at`, `cancelled_by`, `cancel_reason` | all null, or all set (check); the row is kept |

Indexes: `(payroll_period_id, employee_id)`. A payment is **active** while `cancelled_at` is null. Payments are not stored in the snapshot's jsonb: snapshots
go stale on reopen and payments must survive it.

Methods map to the Excel remarks: «استلام نقدى» is `cash`; «تم التحويل» is `bank_transfer` or `wallet`. A fixed list (rather than free text) gives totals per
method. Arabic labels: نقدي, تحويل بنكي, محفظة إلكترونية, أخرى. A note is required for `other` and optional otherwise ⚑ (an "other" without words is no record).

## Status (derived on read, never stored) ⚑

For one line of the sheet while the period is `approved`:

- `due` = `max(net, 0)`, where `net` is the line's final net in the current snapshot (`data.lines[].components.net.final`, overrides included; the one with
  `stale_at` null). A negative net (flag `negative_net`) owes nothing.
- `paid` = Σ active payments of the employee in the period.
- `remaining` = `max(due − paid, 0)`; `overpaid` = `max(paid − due, 0)`.
- `status`: `unpaid` (paid = 0, due > 0), `partial` (0 < paid < due), `paid` (paid = due; a line with due 0 and no payment also reads `paid`, with nothing to do),
  `overpaid` (paid > due). `overpaid` can only arise after a reopen changed the net.
- `has_difference`: the line is not `paid` and some active payment was made under an earlier snapshot than the current one (its `payroll_snapshot_id`). This is the
  «difference» filter; it separates "the net moved after we paid" from an ordinary partial payment. Overpaid is always a difference.

All arithmetic is bcmath on decimal strings, no rounding of intermediate values, 2 decimals on display (CLAUDE.md "Invariants"; `Money`). While the period is
`open` or `closed` (after a reopen), the sheet shows `paid` and the payments list only, with no remaining or status: the net may still change ⚑.

## States and who may write

Payout adds no state to `payroll_periods`. A payment write is allowed only while the period is `approved`:

| Write | Permission | State | Reason | Result |
|---|---|---|---|---|
| record payment (single or bulk) | `payroll.pay.all` | approved | no | one active payment per employee |
| cancel payment | `payroll.pay.all` | approved | required, 1 to 500 characters | payment kept, marked cancelled |

Everything else (open, closed, a missing period row) is 409 `payroll_wrong_state`, the code the close transitions already use (`PayrollRefusal::WrongState`).
Every write carries the period's `version` (null never valid here: an approved period has a row), as the close actions do; a stale version is 409 `conflict`
(`ConcurrencyConflict`), so a reopen between the page load and the click is detected. Payments do not bump the version (only transitions do), so two payers on
one period do not conflict with each other.

**Locking.** A payment write runs in one transaction: `PayrollGuard` shared lock on the period key (so a transition, which takes it exclusive, waits for the write
and a write waits for a transition), then the `payroll_periods` row `lockForUpdate` (serialises payers, so the exceeds-remaining check cannot be raced by two
payments to one employee), then the version and state checks, then the remaining check, then the insert and audit entry. New `PayrollGuard::assertApproved(Period)`
does the shared lock and refuses unless the state is `approved` (the opposite of `assertOpen`; a fresh query, never cached). Lock order is unchanged: payroll key
last, no ledger lock taken.

**Checks per payment** (422 unless stated):

- `amount`: positive decimal string, at most 6 decimals, at most `remaining` of the line: else 422 `payment_exceeds_remaining` (details name the employee and
  the remaining). A line with `remaining` 0 refuses any amount the same way, so a double click on a full payment is refused, not duplicated.
- `paid_on`: a date, not after today (Africa/Cairo) and not before the period start ⚑ (a day laborer's 1–15 period can be paid on the 16th; money cannot have
  been paid for a period before it began).
- `method`: one of the four; `note` required for `other`, at most 500 characters.
- the employee must be a line of the sheet, else 404 (as `PayrollSheet::employee`).

Cancel: the payment must be active and in this period (else 404; already cancelled is 409 `payment_cancelled` ⚑). It needs no remaining check (cancelling only
lowers `paid`). It works only while approved too ⚑: a payment typed wrongly while the period is reopened waits for re-approval.

**Reopen with payments.** `PayrollClose::reopen` is unchanged: no payment check, no payment touched. The reopen dialog tells HR that recorded payments stay ⚑.
Withdraw and refuse (from `closed`) likewise. After the next approval, the new snapshot's net decides each line's difference.

## Bulk

HR selects lines and enters one `paid_on`, `method` and `note`. Each selected line receives one payment of its full `remaining`. A line with nothing remaining
(paid, overpaid, or due 0) is skipped and reported, never an error for the batch; every other line is recorded in the same transaction, so a refused batch
(wrong state, stale version, bad date) records nothing. Partial amounts are entered per line only. Bulk never records an amount the user typed.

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
| `POST …/payments` | `payroll.pay` | `{version: int, employee_id, amount, paid_on, method, note?}` |
| `POST …/payments/bulk` ⚑ | `payroll.pay` | `{version: int, employee_ids: [id…], paid_on, method, note?}` |
| `POST …/payments/{payment}/cancel` | `payroll.pay` | `{version: int, reason: string 1..500, required}` |

Single and bulk are two routes because their bodies differ (an amount, or none) ⚑. The bulk response also carries `skipped: [{employee_id, reason:
"nothing_remaining"}]`; how it rides the envelope (a `meta` block beside the sheet) is an open question.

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

Outside `approved`, `due`, `remaining`, `overpaid` and `status` are null. One query loads the period's payments, grouped by employee (no N+1). Cancelled
payments are listed (struck through in the UI) and never counted. The sheet-level block:

```json
"payout": {"due": "…", "paid": "…", "remaining": "…", "overpaid": "…", "by_method": {"cash": "…", "bank_transfer": "…", "wallet": "…", "other": "…"}, "lines_unpaid": 3, "lines_partial": 1, "lines_difference": 0}
```

Totals are sums over the sheet's lines for `due`, `remaining`, `overpaid`; `paid` and `by_method` sum the active payments of the period. Error codes: 409
`payroll_wrong_state`, 409 `conflict`, 409 `payment_cancelled`, 422 `payment_exceeds_remaining`, 404. New `PayrollRefusal` cases `PaymentExceedsRemaining` (422)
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
  `has_difference`). Each row has «صرف», opening a `FormDialog`: amount (defaults to the remaining), paid date (defaults to today, `max` today, `min` the period
  start), method, note. A row's expand shows its payments list with a «إلغاء» action (reason dialog). Rows with payments made while the period was reopened and
  not approved show `paid` only.
- **Bulk**: a checkbox column and «صرف المحدد», one dialog (date, method, note) over the selected lines; the result lists skipped lines.
- **Filter**: all, unpaid, partial, difference (client-side over the loaded sheet).
- **Totals card**: the review totals card (`ReviewTotals` in `payroll-close.tsx`) gains paid, remaining, overpaid and a per-method list when approved. The CEO sees
  the same card and columns read-only (no «صرف» actions, `can('payroll.pay')` false).
- **Reopen dialog** shows one line: recorded payments stay and differences appear after re-approval ⚑.
- A new component `frontend/src/pages/payroll-payout.tsx` (dialogs, badge, columns) keeps `payroll.tsx` from growing, as `payroll-close.tsx` did.
- **i18n** (`ar.json`, `en.json`, shared files, the owner's side): `payroll.payout.*` for columns, statuses, filter, dialogs, totals; `payroll.method.cash|bank_transfer|wallet|other`;
  `errors.payment_exceeds_remaining|payment_cancelled`.

## Docs to update in the build PR

- `docs/calculations.md` §9: add a **Payout** bullet. "Payout does not change a formula. Per line while the period is approved: due = max(net, 0) with the net of
  the current snapshot, paid = Σ active payments, remaining = max(due − paid, 0), overpaid = max(paid − due, 0); status is unpaid, partial, paid or overpaid; a
  line is a difference when it is not paid and an active payment was made under an earlier snapshot. Payments survive withdraw, refuse and reopen; the system
  never recovers an overpayment." Also edit "Not calculated by the system" (line ~361): "Bank transfers: HR only marks 'paid'…" becomes "Bank transfers: HR records
  each payment (amount, date, method); the system sends nothing to a bank."
- Close spec (`2026-11-28-payroll-period-close-design.md`): its "Out of scope" line (~251) and assumption 11 (~286) get a note that item 6 settled it as above.
- `CONTEXT.md`: the proposed terms; `docs/hrms-module-plan.md`: item 6 status and the settled row "Payout" (line 28); `docs/client-questions.md`: nothing new unless the owner raises one.

## Out of scope

The payslip PDF (item 7; it may later print the paid amount), advance disbursement (the advances ledger, §6), end-of-service payout, bank files, notifications
(see above), recovery of an overpayment (HR handles it by hand), cross-period unpaid lists and payout reports (Release 4 reports), payment attachments such as a
receipt image, and payment edits (a wrong payment is cancelled with a reason and recorded again).

## Build slices

**Slice 1: backend** (TDD; its own PR, merged before Slice 2 starts). Migrations (`payroll_payments`, the permission); `PayrollGuard::assertApproved`; a
`PayrollPayouts` application service (record, record bulk, cancel, and the derivation the sheet uses); `PayrollSheet::sheet`/`employee` gain `payout`; controller,
rules and routes; refusals and audit events; lang. Tests (PHPUnit): record on an approved period; refused with `payroll_wrong_state` on open and closed periods;
`payment_exceeds_remaining` (more than remaining, any amount on a paid line); exact full payment gives `paid`; partial gives `partial`; bulk pays each remaining,
skips paid lines and records nothing when the batch is refused; cancel (reason required, row kept, status recomputed, already cancelled 409); paid date in the future and before the period
start refused; `other` without a note refused; reopen keeps payments, and after a changed net and re-approval the line shows remaining or overpaid with
`has_difference`, and an unchanged net stays `paid`; stale `version` 409; permission (CEO reads, cannot write; a site manager 403); audit rows with before/after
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

1. Status is derived on read, never stored: unpaid, partial, paid, overpaid; `due` is `max(net, 0)`; a line with nothing due reads `paid`.
2. Payments live in `payroll_payments`, each tied to the snapshot (cycle) it was made under.
3. Fixed method list (cash, bank_transfer, wallet, other); a note is required for `other`.
4. A payment above the remaining is refused (422 `payment_exceeds_remaining`); writes only while approved, else 409 `payroll_wrong_state`; each write carries `version`, and payments do not bump it.
5. Bulk pays each selected line's full remaining, skips lines with nothing remaining and reports them; one transaction.
6. Cancel needs a reason (1 to 500), keeps the row, works only while approved; already cancelled is 409 `payment_cancelled`.
7. Paid date: not after today, not before the period start.
8. New `payroll.pay.all` for HR and the developer; the CEO reads only; no separation of duties.
9. One audit entry per payment recorded and per cancel, with before/after; no notifications.
10. The «difference» filter and `has_difference` use the payment's snapshot; outside `approved` only `paid` and the list are shown.
11. Bulk is its own route (`…/payments/bulk`); the reopen dialog warns that payments stay.

## Open questions

- How the bulk's `skipped` list rides the response envelope (a `meta` beside the sheet, or inside `payout`); not grounded in `ApiEnvelope`.
- A payment recorded wrongly while the period is reopened cannot be cancelled until re-approval; acceptable, or should cancel also work in other states?
- An employee with payments who is no longer a line of the new snapshot after a reopen (for example archived and out of the period): their payments would be
  outside the sheet's per-line view; show them as a separate "payments without a line" row, or leave to HR by hand?
- The client's practice: are wallet and "other" real methods, or only cash and bank transfer (the Excel has only two remarks)? Add to `docs/client-questions.md` if the owner wants it asked.
- Whether HR needs a printed payout list (the Excel's «توقيع مدير الشركة» sheet) here or in item 7.
