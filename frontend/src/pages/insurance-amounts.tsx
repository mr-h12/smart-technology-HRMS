import { ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cairoToday, FormDialog, intlLocale, type Row, SelectField, TextField, useMoney } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { ListCard } from './sites'

const PATH = '/insurance-amounts'
const FIRST = '2026-11-26' // the December 2026 payroll, the first with a fixed deduction (owner, 2026-12-23)

/** The start (the 26th) of the monthly payroll period `n` months after the one starting on `start`. */
const plusMonths = (start: string, n: number) => {
  const d = new Date(`${start}T00:00:00Z`)
  return new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 26)).toISOString().slice(0, 10)
}

/** The start of the monthly payroll period holding `date`, never before the first one allowed. */
const periodStart = (date: string) => {
  const start = plusMonths(date, +date.slice(8) >= 26 ? 0 : -1)
  return start < FIRST ? FIRST : start
}

/** A payroll is named by the month it ends in: 26 November to 25 December is December's. */
function usePayrollMonth() {
  const { i18n } = useTranslation()
  const f = new Intl.DateTimeFormat(intlLocale(i18n.language), { month: 'long', year: 'numeric', timeZone: 'UTC' })
  return (start: string) => f.format(new Date(`${plusMonths(start, 1)}T00:00:00Z`))
}

function AmountDialog({ row }: { row: Row }) {
  const { t } = useTranslation()
  const month = usePayrollMonth()
  const send = useSave()
  const now = periodStart(cairoToday())
  // the month before too, while its payroll is still open (the server refuses a closed one), and a year ahead
  const starts = Array.from({ length: 14 }, (_, i) => plusMonths(now, i - 1)).filter((s) => s >= FIRST)
  return (
    <FormDialog
      title={t('insuranceAmount.title', { type: t(`insuranceAmount.type.${row.type}`) })}
      description={t('insuranceAmount.hint')}
      trigger={<Button type="button" variant="outline" size="sm">{t('insuranceAmount.set')}</Button>}
      init={{ amount: '', effective_from: now }}
      submit={(form) => send(`${PATH}/${row.type}`, { method: 'PUT', body: form })}
      shown={['amount', 'effective_from']}
    >
      {(f) => (
        <>
          <TextField name="amount" label={t('insuranceAmount.amount')} inputMode="decimal" {...f} />
          <SelectField name="effective_from" label={t('insuranceAmount.from')} options={starts.map((s) => [s, month(s)])} {...f} />
        </>
      )}
    </FormDialog>
  )
}

/** The monthly insurance deduction per employee type; an employee's own amount is in their pay (docs/calculations.md §5). */
export function InsuranceTab() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const money = useMoney()
  const month = usePayrollMonth()
  const { data, err } = useApi<Row[]>(PATH)
  return (
    <ListCard
      title={t('settings.tab.insurance')}
      description={t('settings.desc.insurance')}
      err={err}
      loading={!data && !err}
      empty={!data?.length}
      icon={ShieldCheck}
    >
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{t('employee.type')}</TableHead>
            <TableHead>{t('insuranceAmount.amount')}</TableHead>
            <TableHead>{t('insuranceAmount.employees')}</TableHead>
            <TableHead>
              <span className="sr-only">{t('common.actions')}</span>
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {data?.map((r) => (
            <TableRow key={r.type}>
              <TableCell className="font-medium whitespace-normal">{t(`insuranceAmount.type.${r.type}`)}</TableCell>
              <TableCell className="whitespace-normal">
                {r.amounts.length ? (
                  <ul>
                    {r.amounts.map((a: Row) => <li key={a.effective_from}>{t('insuranceAmount.since', { amount: money(a.amount), month: month(a.effective_from) })}</li>)}
                  </ul>
                ) : t('insuranceAmount.none')}
              </TableCell>
              <TableCell className="whitespace-normal">
                {t('insuranceAmount.insured', { count: r.insured })}
                {r.uninsured > 0 && <div className="text-xs text-muted-foreground">{t('insuranceAmount.uninsured', { count: r.uninsured })}</div>}
              </TableCell>
              <TableCell className="text-end">{can('payroll.manage') && <AmountDialog row={r} />}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </ListCard>
  )
}
