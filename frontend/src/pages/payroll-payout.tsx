import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Trans, useTranslation } from 'react-i18next'
import { StatusBadge } from '@/components/common/StatusBadge'
import { Button } from '@/components/ui/button'
import type { BadgeVariant } from '@/components/ui/badge'
import { cairoToday, Field, FormDialog, localName, type Row, SelectField, TextField, useCairoTime, useMoney } from '@/components/form'
import { Alert } from '@/components/common/Alert'
import { Card } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { TableCell, TableHead } from '@/components/ui/table'
import { ApiError, apiEnvelope } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { queryKey, useIdempotencyKey } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'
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
/** The sheet's payout block: the sums and the paid money by method. */
export type PayoutTotals = {
  due: string | null; paid: string; remaining: string | null; overpaid: string | null; by_method: Record<PayoutMethod, string>
}
export type PayoutFilterValue = 'all' | 'unpaid' | 'partial' | 'difference'
type Filterable = { payout?: Payout }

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

/** The payout header cells: the select-all box when bulk applies, the paid column always, remaining and status only in `approved`. */
export function PayoutHead({ state, pick }: { state: string; pick?: { checked: boolean; toggle: () => void } }) {
  const { t } = useTranslation()
  return (
    <>
      {pick && <TableHead className="w-10"><input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} aria-label={t('payroll.payout.selectAll')} checked={pick.checked} onChange={pick.toggle} /></TableHead>}
      <TableHead className={num}>{t('payroll.payout.paid')}</TableHead>
      {state === 'approved' && <TableHead className={num}>{t('payroll.payout.remaining')}</TableHead>}
      {state === 'approved' && <TableHead className="min-w-32 whitespace-normal">{t('payroll.payout.statusHead')}</TableHead>}
      <TableHead className="min-w-40 whitespace-normal">{t('payroll.payout.actions')}</TableHead>
    </>
  )
}

/** The sheet a write returns replaces the cached one; the ids it skipped (a bulk's `meta.skipped`) come back. A 409 that is not "wrong state" or "cancelled" is a stale page: a toast and a reload (false). */
function usePayWrite(path: string) {
  const { t } = useTranslation()
  const qc = useQueryClient()
  return async (url: string, body: object): Promise<string[] | false> => {
    try {
      const { data, meta } = await apiEnvelope(url, { method: 'POST', body })
      qc.setQueryData(queryKey(path), (old: object | undefined) => old && { ...old, data })
      return ((meta?.skipped ?? []) as { employee_id: string }[]).map((s) => s.employee_id)
    } catch (e) {
      if (e instanceof ApiError && e.status === 409 && !['payroll_wrong_state', 'payment_cancelled'].includes(e.code) && staleToast(e, t, [409])) return false
      throw e
    } finally {
      for (const p of [queryKey(path)[0] ?? '', '/audit-log']) void qc.invalidateQueries({ queryKey: queryKey(p) })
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
  const { keyFor, done } = useIdempotencyKey()
  const today = cairoToday()
  const k = (x: string) => t(`payroll.payout.pay.${x}`)
  return (
    <FormDialog
      title={k('title')} description={k('body')} footer="payroll.payout.pay.action" reloadKey={line.payout.remaining ?? undefined}
      trigger={<Button type="button" size="sm">{k('action')}</Button>}
      init={{ amount: cents(line.payout.remaining), paid_on: today, method: 'cash', note: '' }} shown={['amount', 'paid_on', 'method', 'note']}
      validate={(f) => ({
        ...(!AMOUNT.test(f.amount) || !/[1-9]/.test(f.amount) ? { amount: k('amountInvalid') } : {}),
        ...(!f.paid_on || f.paid_on > today || f.paid_on < period ? { paid_on: k('dateInvalid') } : {}),
      })}
      onDone={done}
      submit={(f) => {
        const body = { version, employee_id: line.employee.id, amount: f.amount, paid_on: f.paid_on, method: f.method, ...(f.note.trim() && { note: f.note.trim() }) }
        return write(`${path}/payments`, { ...body, idempotency_key: keyFor(JSON.stringify(body)) })
      }}>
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
              <p className="text-xs text-muted-foreground"><Trans i18nKey="payroll.payout.recordedBy" values={{ name: p.created_by?.name ?? '—', time: time(p.created_at) }} components={{ b: <bdi /> }} /></p>
              {gone && <p className="text-xs break-words text-destructive"><Trans i18nKey="payroll.payout.cancelledBy" values={{ name: p.cancelled_by?.name ?? '—', time: time(p.cancelled_at), reason: p.cancel_reason ?? '' }} components={{ b: <bdi /> }} /></p>}
            </div>
            {canCancel && !gone && <CancelDialog payment={p} path={path} version={version} />}
          </li>
        )
      })}
    </ul>
  )
}

/** A line with something left to pay (the API's remaining is a positive 6-decimal string). */
export const owes = (p: Payout | undefined): p is Payout => !!p && /[1-9]/.test(p.remaining ?? '') && !p.remaining!.startsWith('-')

/** What the payout cells need to write: the sheet's path and version and the period start (the earliest payment date). */
export type PayoutWrite = { path: string; version: number | null; period: string }

/**
 * One line's payout cells: paid always; remaining and status only in `approved`; then the actions cell (pay in `approved` with something remaining,
 * the payments button in any state). `pick` adds the bulk checkbox cell: a box for a selectable line, an empty cell (null) for one that cannot be selected.
 */
export function PayoutCells({ line, state, write, pick }: { line: Filterable & { employee: Row }; state: string; write: PayoutWrite; pick?: { checked: boolean; toggle: () => void } | null }) {
  const money = useMoney()
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const p = line.payout
  const approved = state === 'approved'
  const pays = can('payroll.pay')
  const payments = p?.payments ?? []
  const list = <PaymentsList payments={payments} canCancel={pays} path={write.path} version={write.version} />
  return (
    <>
      {pick !== undefined && <TableCell className="w-10">{pick && <input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} aria-label={t('payroll.payout.select', { name: localName(line.employee, i18n.language) })} checked={pick.checked} onChange={pick.toggle} />}</TableCell>}
      <TableCell className="text-end">{money(p?.paid)}</TableCell>
      {approved && <TableCell className="text-end">{money(p?.remaining)}</TableCell>}
      {approved && <TableCell className="min-w-32 whitespace-normal">{p?.status && <PayoutBadge status={p.status} difference={p.has_difference} />}</TableCell>}
      <TableCell className="min-w-40 whitespace-normal">
        <div className="grid gap-2">
          {pays && approved && owes(p) && <PayDialog line={{ employee: line.employee, payout: p }} path={write.path} version={write.version} period={write.period} />}
          {payments.length > 0 && (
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
export function PayoutTotalCells({ totals, state, pick }: { totals: PayoutTotals; state: string; pick?: boolean }) {
  const money = useMoney()
  return (
    <>
      {pick && <TableCell />}
      <TableCell className="text-end">{money(totals.paid)}</TableCell>
      {state === 'approved' && <TableCell className="text-end">{money(totals.remaining)}</TableCell>}
      {state === 'approved' && <TableCell />}
      <TableCell />
    </>
  )
}

/** The sheet's own payout sums (due, paid, remaining, overpaid) and the paid money by method; shown to everyone with `payroll.view` once approved. Adds nothing up. */
export function PayoutTotalsCard({ payout }: { payout: PayoutTotals }) {
  const { t } = useTranslation()
  const money = useMoney()
  const row = (label: string, v: string | null) => <div key={label} className="contents"><dt className="min-w-0 text-muted-foreground">{label}</dt><dd className="text-end">{money(v)}</dd></div>
  return (
    <Card data-testid="payout-totals" className="m-4 grid gap-3 p-4">
      <h2 className="text-base font-semibold">{t('payroll.payout.totals.title')}</h2>
      <dl className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-0.5 text-sm">
        {row(t('payroll.payout.totals.due'), payout.due)}
        {row(t('payroll.payout.paid'), payout.paid)}
        {row(t('payroll.payout.remaining'), payout.remaining)}
        {row(t('payroll.payout.totals.overpaid'), payout.overpaid)}
      </dl>
      <h3 className="border-t pt-2 text-sm font-semibold">{t('payroll.payout.totals.byMethod')}</h3>
      <dl className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-0.5 text-sm">
        {(['cash', 'bank_transfer'] as const).map((m) => row(t(`payroll.method.${m}`), payout.by_method[m]))}
      </dl>
    </Card>
  )
}

/** One dialog (date, method, note) over the selected lines; each is paid its remaining. The skipped lines (nothing left to pay) are listed under the button after. */
export function BulkDialog({ lines, path, version, period, onDone }: { lines: { employee: Row; payout: Payout }[]; path: string; version: number | null; period: string; onDone: () => void }) {
  const { t, i18n } = useTranslation()
  const write = usePayWrite(path)
  const [skipped, setSkipped] = useState<string[]>([])
  const today = cairoToday()
  const k = (x: string) => t(`payroll.payout.pay.${x}`)
  return (
    <div className="grid gap-2">
      <FormDialog
        title={t('payroll.payout.bulk.title')} description={t('payroll.payout.bulk.body', { count: lines.length })} footer="payroll.payout.bulk.submit"
        trigger={<Button type="button" disabled={!lines.length}>{t('payroll.payout.bulk.action')}{lines.length > 0 && ` (${lines.length})`}</Button>}
        init={{ paid_on: today, method: 'cash', note: '' }} shown={['paid_on', 'method', 'note']}
        validate={(f): Record<string, string> => (!f.paid_on || f.paid_on > today || f.paid_on < period ? { paid_on: k('dateInvalid') } : {})}
        submit={async (f) => {
          const ids = await write(`${path}/payments/bulk`, { version, employee_ids: lines.map((l) => l.employee.id), paid_on: f.paid_on, method: f.method, ...(f.note.trim() && { note: f.note.trim() }) })
          return ids && lines.filter((l) => ids.includes(l.employee.id)).map((l) => localName(l.employee, i18n.language))
        }}
        onDone={(names) => { if (names === false) return; setSkipped(names); onDone() }}>
        {({ values, set, errs }) => (
          <>
            <TextField name="paid_on" label={k('paidOn')} type="date" min={period} max={today} dir="ltr" values={values} set={set} errs={errs} />
            <SelectField name="method" label={k('method')} values={values} set={set} errs={errs} options={(['cash', 'bank_transfer'] as const).map((m) => [m, t(`payroll.method.${m}`)])} />
            <TextField name="note" label={k('note')} maxLength={REASON_MAX} values={values} set={set} errs={errs} />
          </>
        )}
      </FormDialog>
      {skipped.length > 0 && (
        <div data-testid="payout-skipped">
          <Alert tone="warning" title={t('payroll.payout.bulk.skipped')}><p className="break-words">{skipped.join(t('common.listSeparator'))}</p></Alert>
        </div>
      )}
    </div>
  )
}
