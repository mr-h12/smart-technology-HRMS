import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { StatusBadge } from '@/components/common/StatusBadge'
import { Button } from '@/components/ui/button'
import type { BadgeVariant } from '@/components/ui/badge'
import { cairoToday, Field, FormDialog, type Row, SelectField, TextField, useCairoTime, useMoney } from '@/components/form'
import { Dialog, DialogBody, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { TableCell, TableHead } from '@/components/ui/table'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { queryKey, useSave } from '@/lib/query'
import { staleToast } from './payroll-close'

export type PayoutStatus = 'unpaid' | 'partial' | 'paid' | 'overpaid'
export type PayoutMethod = 'cash' | 'bank_transfer'
type Who = { id: string; name: string } | null
/** One payment row as `PayrollPayouts::block` serves it (money as 6-decimal strings). */
export type Payment = {
  id: string; amount: string; paid_on: string; method: PayoutMethod; note: string | null; snapshot_number: number
  created_by: Who; created_at: string | null; cancelled_at: string | null; cancelled_by: Who; cancel_reason: string | null
}
/** A line's payout block. Outside `approved` the due, remaining, overpaid and status are null; paid and payments still come. */
export type Payout = {
  due: string | null; paid: string; remaining: string | null; overpaid: string | null; status: PayoutStatus | null; has_difference: boolean; payments: Payment[]
}
/** The sheet's payout block: the sums, the paid money by method, and the line counts (null outside `approved`). */
export type PayoutTotals = {
  due: string | null; paid: string; remaining: string | null; overpaid: string | null; by_method: Record<PayoutMethod, string>
  lines_unpaid: number | null; lines_partial: number | null; lines_difference: number | null
}
export type PayoutFilterValue = 'all' | 'unpaid' | 'partial' | 'difference'
type Filterable = { payout?: Payout; employee?: Row }

const VARIANT: Record<PayoutStatus, BadgeVariant> = { unpaid: 'neutral', partial: 'warning', paid: 'success', overpaid: 'danger' }

export function PayoutBadge({ status, difference }: { status: PayoutStatus; difference: boolean }) {
  const { t } = useTranslation()
  return (
    <span className="flex flex-wrap gap-1">
      <StatusBadge variant={VARIANT[status]} label={t(`payroll.payout.status.${status}`)} />
      {difference && <StatusBadge variant="warning" dot={false} label={t('payroll.payout.difference')} />}
    </span>
  )
}

/** The lines the filter keeps: the API's status and `has_difference`, nothing computed here. */
export const filterLines = <L extends Filterable>(lines: L[], v: PayoutFilterValue) =>
  v === 'all' ? lines : lines.filter((l) => (v === 'difference' ? l.payout?.has_difference : l.payout?.status === v))

export function PayoutFilter({ value, onChange }: { value: PayoutFilterValue; onChange: (v: PayoutFilterValue) => void }) {
  const { t } = useTranslation()
  return (
    <div className="sm:w-56">
      <SelectField name="payout_filter" label={t('payroll.payout.filter.label')} values={{ payout_filter: value }} set={(_, v) => onChange(v as PayoutFilterValue)} errs={{}}
        options={(['all', 'unpaid', 'partial', 'difference'] as const).map((k) => [k, t(`payroll.payout.filter.${k}`)])} />
    </div>
  )
}

const num = 'min-w-24 whitespace-normal text-end'

/** The payout header cells: the paid column always, remaining and status only in `approved`. */
export function PayoutHead({ state }: { state: string }) {
  const { t } = useTranslation()
  return (
    <>
      <TableHead className={num}>{t('payroll.payout.paid')}</TableHead>
      {state === 'approved' && <TableHead className={num}>{t('payroll.payout.remaining')}</TableHead>}
      {state === 'approved' && <TableHead className="min-w-32 whitespace-normal">{t('payroll.payout.statusHead')}</TableHead>}
      <TableHead className="min-w-40 whitespace-normal">{t('payroll.payout.actions')}</TableHead>
    </>
  )
}

/** The sheet a write returns replaces the cached one. A 409 that is not "wrong state" or "cancelled" is a stale page: a toast and a reload (false). */
function usePayWrite(path: string) {
  const { t } = useTranslation()
  const send = useSave()
  const qc = useQueryClient()
  return async (url: string, body: object) => {
    try {
      const sheet = await send(url, { body })
      qc.setQueryData(queryKey(path), (old: object | undefined) => old && { ...old, data: sheet })
    } catch (e) {
      if (e instanceof ApiError && e.status === 409 && !['payroll_wrong_state', 'payment_cancelled'].includes(e.code) && staleToast(e, t, [409])) return false
      throw e
    }
  }
}

const REASON_MAX = 500
const AMOUNT = /^\d+(\.\d{1,2})?$/

/** "400.000000" → "400.00": the remaining cut to two decimals by string surgery (never rounded up past it). */
const cents = (v: string | null | undefined) => (v ?? '').replace(/(\.\d{2})\d*$/, '$1')

/** Records one payment for a line: the amount (default the remaining), the date (Cairo today, within the period), the method and a note. */
export function PayDialog({ line, path, version, period }: { line: { employee: Row; payout: Payout }; path: string; version: number | null; period: string }) {
  const { t } = useTranslation()
  const write = usePayWrite(path)
  const today = cairoToday()
  const k = (x: string) => t(`payroll.payout.pay.${x}`)
  return (
    <FormDialog
      title={k('title')} description={k('body')} footer="payroll.payout.pay.action"
      trigger={<Button type="button" size="sm">{k('action')}</Button>}
      init={{ amount: cents(line.payout.remaining), paid_on: today, method: 'cash', note: '' }} shown={['amount', 'paid_on', 'method', 'note']}
      validate={(f) => ({
        ...(!AMOUNT.test(f.amount) || !/[1-9]/.test(f.amount) ? { amount: k('amountInvalid') } : {}),
        ...(!f.paid_on || f.paid_on > today || f.paid_on < period ? { paid_on: k('dateInvalid') } : {}),
      })}
      submit={(f) => write(`${path}/payments`, { version, employee_id: line.employee.id, amount: f.amount, paid_on: f.paid_on, method: f.method, ...(f.note.trim() && { note: f.note.trim() }) })}>
      {({ values, set, errs }) => (
        <>
          <TextField name="amount" label={k('amount')} inputMode="decimal" dir="ltr" values={values} set={set} errs={errs} />
          <TextField name="paid_on" label={k('paidOn')} type="date" min={period} max={today} dir="ltr" values={values} set={set} errs={errs} />
          <SelectField name="method" label={k('method')} values={values} set={set} errs={errs} options={(['cash', 'bank_transfer'] as const).map((m) => [m, t(`payroll.method.${m}`)])} />
          <TextField name="note" label={k('note')} maxLength={REASON_MAX} values={values} set={set} errs={errs} />
        </>
      )}
    </FormDialog>
  )
}

/** Cancels one payment with a required reason (the API keeps the row, struck through). */
function CancelDialog({ payment, path, version }: { payment: Payment; path: string; version: number | null }) {
  const { t } = useTranslation()
  const write = usePayWrite(path)
  const k = (x: string) => t(`payroll.payout.cancel.${x}`)
  return (
    <FormDialog
      title={k('title')} description={k('body')} footer="payroll.payout.cancel.action" destructive
      trigger={<Button type="button" size="sm" variant="outline">{k('action')}</Button>}
      init={{ reason: '' }} shown={['reason']}
      validate={(f) => ({ ...(!f.reason.trim() && { reason: k('reasonRequired') }) })}
      submit={(f) => write(`${path}/payments/${payment.id}/cancel`, { version, reason: f.reason.trim() })}>
      {({ values, set, errs }) => (
        <Field name="reason" label={k('reason')} errs={errs}>
          {(p) => <Textarea {...p} required maxLength={REASON_MAX} value={values.reason} onChange={(e) => set('reason', e.target.value)} />}
        </Field>
      )}
    </FormDialog>
  )
}

/** A line's payments, newest as the API orders them: who and when, cancelled ones struck through (with who, when and why) and a cancel button on the live ones. */
export function PaymentsList({ payments, canCancel, path, version }: { payments: Payment[]; canCancel: boolean; path: string; version: number | null }) {
  const { t } = useTranslation()
  const money = useMoney()
  const time = useCairoTime({ dateStyle: 'medium', timeStyle: 'short' })
  return (
    <ul className="grid gap-2 text-sm">
      {payments.map((p) => {
        const gone = !!p.cancelled_at
        return (
          <li key={p.id} data-cancelled={gone || undefined} className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border p-2">
            <div className="min-w-0 flex-1">
              <p className={gone ? 'line-through text-muted-foreground' : undefined}>
                <span className="font-medium">{money(p.amount)}</span> · {t(`payroll.method.${p.method}`)} · <bdi dir="ltr">{p.paid_on}</bdi>
                {p.note && <span className="break-words"> · {p.note}</span>}
              </p>
              <p className="text-xs text-muted-foreground">{t('payroll.payout.recordedBy', { name: p.created_by?.name ?? '—', time: time(p.created_at) })}</p>
              {gone && <p className="text-xs break-words text-destructive">{t('payroll.payout.cancelledBy', { name: p.cancelled_by?.name ?? '—', time: time(p.cancelled_at), reason: p.cancel_reason ?? '' })}</p>}
            </div>
            {canCancel && !gone && <CancelDialog payment={p} path={path} version={version} />}
          </li>
        )
      })}
    </ul>
  )
}

/** What the payout cells need to write: the sheet's path and version and the period start (the earliest payment date). */
export type PayoutWrite = { path: string; version: number | null; period: string }

/** One line's payout cells: paid always; remaining and status only in `approved`; then the actions cell (pay in `approved` with something remaining, the payments list in any state, inline when `inline`). */
export function PayoutCells({ line, state, write, inline }: { line: Filterable & { employee: Row }; state: string; write: PayoutWrite; inline?: boolean }) {
  const money = useMoney()
  const { t } = useTranslation()
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const p = line.payout
  const approved = state === 'approved'
  const pays = can('payroll.pay')
  const payments = p?.payments ?? []
  const list = <PaymentsList payments={payments} canCancel={pays} path={write.path} version={write.version} />
  return (
    <>
      <TableCell className="text-end">{money(p?.paid)}</TableCell>
      {approved && <TableCell className="text-end">{money(p?.remaining)}</TableCell>}
      {approved && <TableCell className="min-w-32 whitespace-normal">{p?.status && <PayoutBadge status={p.status} difference={p.has_difference} />}</TableCell>}
      <TableCell className="min-w-40 whitespace-normal">
        <div className="grid gap-2">
          {pays && approved && p && /[1-9]/.test(p.remaining ?? '') && !p.remaining!.startsWith('-') && <PayDialog line={{ employee: line.employee, payout: p }} path={write.path} version={write.version} period={write.period} />}
          {inline ? list : payments.length > 0 && (
            <>
              <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>{t('payroll.payout.payments', { count: payments.length })}</Button>
              <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent aria-describedby={undefined}>
                  <DialogHeader><DialogTitle>{t('payroll.payout.paymentsTitle')}</DialogTitle></DialogHeader>
                  <DialogBody>{list}</DialogBody>
                </DialogContent>
              </Dialog>
            </>
          )}
        </div>
      </TableCell>
    </>
  )
}

/** The totals row's payout cells (the sheet block's own sums). */
export function PayoutTotalCells({ totals, state }: { totals: PayoutTotals; state: string }) {
  const money = useMoney()
  return (
    <>
      <TableCell className="text-end">{money(totals.paid)}</TableCell>
      {state === 'approved' && <TableCell className="text-end">{money(totals.remaining)}</TableCell>}
      {state === 'approved' && <TableCell />}
      <TableCell />
    </>
  )
}
