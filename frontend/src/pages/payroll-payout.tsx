import { useTranslation } from 'react-i18next'
import { StatusBadge } from '@/components/common/StatusBadge'
import type { BadgeVariant } from '@/components/ui/badge'
import { SelectField, useMoney } from '@/components/form'
import { TableCell, TableHead } from '@/components/ui/table'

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

/** The payout header cells: the paid column always, remaining and status only in `approved`. */
export function PayoutHead({ state }: { state: string }) {
  const { t } = useTranslation()
  return (
    <>
      <TableHead className={num}>{t('payroll.payout.paid')}</TableHead>
      {state === 'approved' && <TableHead className={num}>{t('payroll.payout.remaining')}</TableHead>}
      {state === 'approved' && <TableHead className="min-w-32 whitespace-normal">{t('payroll.payout.statusHead')}</TableHead>}
    </>
  )
}

/** One line's payout cells, read-only: paid always; remaining and status only in `approved`. */
export function PayoutCells({ line, state }: { line: Filterable; state: string }) {
  const money = useMoney()
  const p = line.payout
  const approved = state === 'approved'
  return (
    <>
      <TableCell className="text-end">{money(p?.paid)}</TableCell>
      {approved && <TableCell className="text-end">{money(p?.remaining)}</TableCell>}
      {approved && <TableCell className="min-w-32 whitespace-normal">{p?.status && <PayoutBadge status={p.status} difference={p.has_difference} />}</TableCell>}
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
    </>
  )
}
