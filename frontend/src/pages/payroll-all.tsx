import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { EmptyState } from '@/components/common/EmptyState'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, localName, type Row, SelectField, ltrDates, useMoney } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, WORK_SITES } from '@/lib/query'
import { Users } from 'lucide-react'
import type { PayrollStatus } from './payroll-close'

type Amount = { final: string }
type Line = { employee: Row; components: Record<string, Amount>; payout?: { paid: string }; not_in_sheet?: true }
type Period = { group: string; period_start: string; period_end: string; lines: Line[]; totals: Record<string, string>; payroll: PayrollStatus; payout?: { paid: string } }
type Summary = { month: string; periods: Period[]; totals: { net: string; paid: string } }
const TONE = { open: 'neutral', closed: 'warning', approved: 'success' } as const

/** The month now, in Cairo, as YYYY-MM. */
const thisMonth = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Cairo' }).slice(0, 7)

/**
 * «الكل» (D2): every group's sheet for the periods ending in a month (`?group=all&month=&site=`), read-only, one table per period, and the grand
 * total of net and paid. The page computes nothing: every figure is the summary API's.
 */
export function PayrollAll({ groups }: { groups: string[] }) {
  const { t, i18n } = useTranslation()
  const [params, setParams] = useSearchParams()
  const { can } = useAuth()
  const money = useMoney()
  const month = /^\d{4}-(0[1-9]|1[0-2])$/.test(params.get('month') ?? '') ? params.get('month')! : thisMonth()
  const site = params.get('site') ?? ''
  const set = (k: string, v: string) => setParams((p) => { const n = new URLSearchParams(p); if (v) n.set(k, v); else n.delete(k); return n }, { replace: true })
  const { data: workSites } = useApi<Row[]>(can('site.view') ? WORK_SITES : null)
  const { data, err } = useApi<Summary>(`/payroll/summary?${new URLSearchParams({ month, ...(site && { site_id: site }) })}`)

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('nav.payroll')} description={t('payroll.subtitle')} />
      <Card className="flex flex-col gap-3 p-4 sm:flex-row sm:flex-wrap sm:items-end">
        <div className="sm:w-56">
          <SelectField name="group" label={t('attendance.groupLabel')} values={{ group: 'all' }} set={(_, v) => setParams({ group: v, ...(site && { site }) }, { replace: true })} errs={{}} options={[['all', t('attendance.group.all')], ...groups.map((g): [string, string] => [g, t(`attendance.group.${g}`)])]} />
        </div>
        <Input type="month" aria-label={t('payroll.all.month')} value={month} onChange={(e) => e.target.value && set('month', e.target.value)} className="sm:w-44" />
        {workSites && <FilterSelect value={site} onChange={(v) => set('site', v)} label={t('attendance.siteFilter')} allLabel={t('attendance.allSites')} options={workSites.map((x): [string, string] => [x.id, localName(x, i18n.language)])} />}
      </Card>
      {err !== undefined && <ErrorBanner err={err} shown={[]} />}
      {!data ? (
        err === undefined && <TableSkeleton rows={8} />
      ) : (
        <>
          {data.periods.map((p) => <PeriodTable key={`${p.group}|${p.period_start}`} p={p} site={!!site} />)}
          <Card data-testid="payroll-grand-total" className="flex flex-wrap items-center gap-x-8 gap-y-2 p-4 font-semibold">
            <span>{t('payroll.all.grandTotal')}</span>
            <span>{t('payroll.component.net')}: <bdi dir="ltr">{money(data.totals.net)}</bdi></span>
            <span>{t('payroll.payout.paid')}: <bdi dir="ltr">{money(data.totals.paid)}</bdi></span>
          </Card>
        </>
      )}
    </div>
  )
}

function PeriodTable({ p, site }: { p: Period; site: boolean }) {
  const { t, i18n } = useTranslation()
  const money = useMoney()
  const lines = p.lines.filter((l) => !l.not_in_sheet)
  const keys = Object.keys(lines[0]?.components ?? {}).filter((k) => k !== 'net')
  const paid = !!p.payout && p.payroll.state === 'approved'
  return (
    <Card className="overflow-hidden" data-testid={`payroll-all-${p.group}-${p.period_start}`}>
      <div className="flex flex-wrap items-center gap-3 border-b p-4">
        <h2 className="font-semibold">{t(`attendance.group.${p.group}`)}</h2>
        <span className="text-sm text-muted-foreground">{ltrDates(t('attendance.periodRange', { start: p.period_start, end: p.period_end }))}</span>
        <StatusBadge variant={TONE[p.payroll.state]} label={t(`payroll.status.${p.payroll.state}`)} />
      </div>
      {!lines.length ? (
        <EmptyState icon={Users} title={t(site ? 'payroll.emptySite' : 'payroll.empty')} />
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('attendance.employee')}</TableHead>
              <TableHead className="text-end font-semibold">{t('payroll.component.net')}</TableHead>
              {paid && <TableHead className="text-end">{t('payroll.payout.paid')}</TableHead>}
              {keys.map((k) => <TableHead key={k} className="text-end whitespace-normal">{t(`payroll.component.${k}`)}</TableHead>)}
            </TableRow>
          </TableHeader>
          <TableBody>
            {lines.map((l) => (
              <TableRow key={l.employee.id}>
                <TableCell>{localName(l.employee, i18n.language)}</TableCell>
                <TableCell className="text-end font-semibold">{money(l.components.net.final)}</TableCell>
                {paid && <TableCell className="text-end">{money(l.payout?.paid)}</TableCell>}
                {keys.map((k) => <TableCell key={k} className="text-end">{money(l.components[k].final)}</TableCell>)}
              </TableRow>
            ))}
          </TableBody>
          <tfoot className="bg-secondary font-semibold">
            <tr>
              <TableCell>{t('payroll.total')}</TableCell>
              <TableCell className="text-end">{money(p.totals.net)}</TableCell>
              {paid && <TableCell className="text-end">{money(p.payout?.paid)}</TableCell>}
              {keys.map((k) => <TableCell key={k} className="text-end">{money(p.totals[k])}</TableCell>)}
            </tr>
          </tfoot>
        </Table>
      )}
    </Card>
  )
}
