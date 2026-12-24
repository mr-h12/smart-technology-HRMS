import { Download } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { Alert } from '@/components/common/Alert'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { QueuedPdfButton } from '@/components/common/QueuedPdfButton'
import { cairoToday, ErrorBanner, localName, type Row, useMoney } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { apiBlob } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { useApi, WORK_SITES } from '@/lib/query'
import { NotFoundPage } from './pages'

type Group = 'office' | 'engineer' | 'permanent_worker' | 'day_laborer'
const GROUPS: Group[] = ['office', 'engineer', 'permanent_worker', 'day_laborer']
const CODES = ['friday', 'saturday', 'official_holiday', 'sick', 'rest', 'absent', 'other', 'annual', 'casual', 'unpaid'] as const
const KINDS = ['annual', 'casual', 'sick', 'unpaid'] as const
export const REPORTS = ['headcount', 'attendance', 'leave', 'payroll', 'turnover'] as const
type Report = (typeof REPORTS)[number]

type Period = { group: Group; start: string; end: string; state: string; included: boolean; estimate: boolean }
type PayGroup = { group: Group; estimate: boolean; included: boolean; people: number; earnings: string; deductions: string; net: string; due: string; paid: string; remaining: string; cost: string }
type Balance = { id: string; code: number; name_ar: string; name_en: string | null; type: Group | null; entitlement: number | null; carried_in: number; used: number; remaining: number | null; casual_remaining: number | null }
export type Reports = {
  from: string
  to: string
  groups: Group[]
  months: { month: string; periods: Period[] }[]
  headcount: { month: string; groups: { group: Group; count: number }[]; total: number }[]
  attendance: { month: string; groups: { group: Group; work: number; missing: number; codes: Record<string, number> }[] }[]
  leave: { months: { month: string; groups: ({ group: Group } & Record<(typeof KINDS)[number], number>)[] }[]; year: number; balances: Balance[] }
  payroll: { site: boolean; months: { month: string; groups: PayGroup[] }[] }
  turnover: { month: string; groups: { group: Group; hired: number; left: number }[] }[] | null
  /** The range's total row of each report (owner 2026-12-16); headcount is the monthly average of the months with people. */
  totals: {
    headcount: { months: number; groups: { group: Group; average: string | null }[]; average: string | null }
    attendance: { group: Group; work: number; missing: number; codes: Record<string, number> }[]
    leave: ({ group: Group } & Record<(typeof KINDS)[number], number>)[]
    payroll: (Omit<PayGroup, 'people'> & { people: null })[]
    turnover: { group: Group; hired: number; left: number }[] | null
  }
}

/** The range total rows: shaded and bold, under the months. */
const TOTAL = 'bg-muted/60 font-semibold'

/** "2026-11" moved by `by` months. */
const shiftMonth = (month: string, by: number) => {
  const [y, m] = month.split('-').map(Number)
  const d = new Date(Date.UTC(y, m - 1 + by, 1))
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`
}

/**
 * «التقارير» (design 2026-12-16-hr-reports): headcount, attendance, leave, payroll and turnover for a month-to-month range (12 months at
 * most), by the month's payroll periods; an open period is an estimate. Filters: type and work site (who worked there). Each report
 * downloads as Excel or as a PDF rendered on the `pdf` queue. URL state `?from=&to=&type=&site=&tab=`.
 */
export function ReportsPage() {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const money = useMoney()
  const [params, setParams] = useSearchParams()
  const current = cairoToday().slice(0, 7)
  const ok = (m: string | null) => (m && /^\d{4}-\d{2}$/.test(m) && m <= current ? m : null)
  const to = ok(params.get('to')) ?? current
  const from = ok(params.get('from')) ?? shiftMonth(to, -2)
  const type = GROUPS.find((g) => g === params.get('type')) ?? ''
  const site = params.get('site') ?? ''
  const tab: Report = REPORTS.find((r) => r === params.get('tab')) ?? 'headcount'
  const allowed = can('report.view')
  const [busy, setBusy] = useState(false)
  const [downloadErr, setDownloadErr] = useState<Error>()
  const { data: sites } = useApi<Row[]>(allowed && can('site.view') ? WORK_SITES : null)
  const query = new URLSearchParams({ from, to, ...(type && { type }), ...(site && { site_id: site }) })
  const { data, err, loading } = useApi<Reports>(allowed ? `/reports?${query}` : null, { keep: true })
  if (!allowed) return <NotFoundPage />

  const set = (next: Partial<Record<'from' | 'to' | 'type' | 'site' | 'tab', string>>) => {
    const v = { from, to, type, site, tab, ...next }
    setParams({ from: v.from, to: v.to, ...(v.type && { type: v.type }), ...(v.site && { site: v.site }), ...(v.tab !== 'headcount' && { tab: v.tab }) }, { replace: true })
  }
  const group = (g: Group) => t(`attendance.group.${g}`)
  const estimated = [...new Set((data?.months ?? []).filter((m) => m.periods.some((p) => p.estimate)).map((m) => m.month))]
  const download = async (report: Report) => {
    setBusy(true)
    setDownloadErr(undefined)
    try {
      const blob = await apiBlob(`/reports/export?${new URLSearchParams({ report, ...Object.fromEntries(query) })}`)
      const a = document.createElement('a')
      a.href = URL.createObjectURL(blob)
      a.download = `${report}-${from}-${to}.xlsx`
      a.click()
      setTimeout(() => URL.revokeObjectURL(a.href), 1000) // after the browser has started reading it
    } catch (e) {
      setDownloadErr(e as Error)
    } finally {
      setBusy(false)
    }
  }
  const shown = REPORTS.filter((r) => r !== 'turnover' || !site)
  const num = (v: number | null) => (v === null ? '—' : v)

  return (
    <div className="space-y-4">
      <PageHeader title={t('reports.title')} description={t('reports.subtitle')} />
      <Card data-tour="report-filters" className="flex flex-col gap-3 p-4 sm:flex-row sm:flex-wrap sm:items-end">
        <label className="space-y-1 text-sm">
          <span className="text-muted-foreground">{t('reports.from')}</span>
          <Input type="month" value={from} max={to} onChange={(e) => e.target.value && set({ from: e.target.value })} className="sm:w-44" />
        </label>
        <label className="space-y-1 text-sm">
          <span className="text-muted-foreground">{t('reports.to')}</span>
          <Input type="month" value={to} min={from} max={current} onChange={(e) => e.target.value && set({ to: e.target.value })} className="sm:w-44" />
        </label>
        <FilterSelect value={type} onChange={(v) => set({ type: v })} label={t('reports.type')} allLabel={t('reports.allTypes')} options={GROUPS.map((g): [string, string] => [g, group(g)])} />
        {sites && <FilterSelect value={site} onChange={(v) => set({ site: v, ...(v && tab === 'turnover' && { tab: 'headcount' }) })} label={t('reports.site')} allLabel={t('reports.allSites')} options={sites.map((s): [string, string] => [s.id, localName(s, i18n.language)])} />}
      </Card>
      <ErrorBanner err={err ?? downloadErr} shown={[]} />
      {estimated.length > 0 && tab !== 'turnover' && <Alert tone="info" title={t('reports.estimateTitle')}>
          {t('reports.estimate')}{' '}
          {estimated.map((m, i) => <span key={m}>{i > 0 && t('common.listSeparator')}<bdi dir="ltr">{m}</bdi></span>)}
        </Alert>}
      <Tabs value={tab} onValueChange={(v) => set({ tab: v })}>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <TabsList data-tour="report-tabs" className="h-auto max-w-full flex-wrap">
            {shown.map((r) => <TabsTrigger key={r} value={r}>{t(`reports.tab.${r}`)}</TabsTrigger>)}
          </TabsList>
          <div data-tour="report-export" className="flex flex-wrap items-center gap-2">
            <Button type="button" variant="outline" disabled={busy || !data} onClick={() => void download(tab)}>
              <Download aria-hidden /> {t('reports.export')}
            </Button>
            {data && <QueuedPdfButton key={`${tab}?${query}`} path="/reports/pdf" query={String(new URLSearchParams({ report: tab, ...Object.fromEntries(query) }))} fileName={`${tab}-${from}-${to}.pdf`} />}
          </div>
        </div>
        {loading || !data ? (
          !err && <TableSkeleton rows={6} />
        ) : (
          <>
            <TabsContent value="headcount">
              <Card className="overflow-x-auto p-0">
                <Table aria-label={t('reports.tab.headcount')}>
                  <TableHeader><TableRow><TableHead>{t('reports.month')}</TableHead>{data.groups.map((g) => <TableHead key={g}>{group(g)}</TableHead>)}<TableHead>{t('reports.total')}</TableHead></TableRow></TableHeader>
                  <TableBody>
                    {data.headcount.map((m) => (
                      <TableRow key={m.month}><TableCell dir="ltr" className="text-start">{m.month}</TableCell>{m.groups.map((g) => <TableCell key={g.group}>{g.count}</TableCell>)}<TableCell className="font-semibold">{m.total}</TableCell></TableRow>
                    ))}
                    <TableRow className={TOTAL}><TableCell>{t('reports.monthlyAverage')}</TableCell>{data.totals.headcount.groups.map((g) => <TableCell key={g.group}><bdi dir="ltr">{g.average ?? '—'}</bdi></TableCell>)}<TableCell><bdi dir="ltr">{data.totals.headcount.average ?? '—'}</bdi></TableCell></TableRow>
                  </TableBody>
                </Table>
              </Card>
            </TabsContent>
            <TabsContent value="attendance">
              <Card className="overflow-x-auto p-0">
                <Table aria-label={t('reports.tab.attendance')}>
                  <TableHeader><TableRow><TableHead>{t('reports.month')}</TableHead><TableHead>{t('reports.group')}</TableHead><TableHead>{t('reports.work')}</TableHead>{CODES.map((c) => <TableHead key={c}>{t(`attendance.leaveName.${c}`)}</TableHead>)}<TableHead>{t('reports.missing')}</TableHead></TableRow></TableHeader>
                  <TableBody>
                    {data.attendance.flatMap((m) => m.groups.map((g) => (
                      <TableRow key={`${m.month}|${g.group}`}><TableCell dir="ltr" className="text-start">{m.month}</TableCell><TableCell>{group(g.group)}</TableCell><TableCell className="font-semibold">{g.work}</TableCell>{CODES.map((c) => <TableCell key={c}>{g.codes[c] ?? 0}</TableCell>)}<TableCell>{g.missing}</TableCell></TableRow>
                    )))}
                    {data.totals.attendance.map((g) => (
                      <TableRow key={`total|${g.group}`} className={TOTAL}><TableCell>{t('reports.rangeTotal')}</TableCell><TableCell>{group(g.group)}</TableCell><TableCell>{g.work}</TableCell>{CODES.map((c) => <TableCell key={c}>{g.codes[c] ?? 0}</TableCell>)}<TableCell>{g.missing}</TableCell></TableRow>
                    ))}
                  </TableBody>
                </Table>
              </Card>
            </TabsContent>
            <TabsContent value="leave" className="space-y-4">
              <Card className="overflow-x-auto p-0">
                <Table aria-label={t('reports.leaveTaken')}>
                  <TableHeader><TableRow><TableHead>{t('reports.month')}</TableHead><TableHead>{t('reports.group')}</TableHead>{KINDS.map((k) => <TableHead key={k}>{t(`attendance.leaveName.${k}`)}</TableHead>)}</TableRow></TableHeader>
                  <TableBody>
                    {data.leave.months.flatMap((m) => m.groups.map((g) => (
                      <TableRow key={`${m.month}|${g.group}`}><TableCell dir="ltr" className="text-start">{m.month}</TableCell><TableCell>{group(g.group)}</TableCell>{KINDS.map((k) => <TableCell key={k}>{g[k]}</TableCell>)}</TableRow>
                    )))}
                    {data.totals.leave.map((g) => (
                      <TableRow key={`total|${g.group}`} className={TOTAL}><TableCell>{t('reports.rangeTotal')}</TableCell><TableCell>{group(g.group)}</TableCell>{KINDS.map((k) => <TableCell key={k}>{g[k]}</TableCell>)}</TableRow>
                    ))}
                  </TableBody>
                </Table>
              </Card>
              <Card className="space-y-2 overflow-x-auto p-0">
                <h2 className="px-4 pt-4 font-semibold">{t('reports.balances', { year: data.leave.year })}</h2>
                {data.leave.balances.length === 0 ? (
                  <p className="px-4 pb-4 text-sm text-muted-foreground">{t('reports.noBalances')}</p>
                ) : (
                  <Table aria-label={t('reports.balances', { year: data.leave.year })}>
                    <TableHeader><TableRow>{(['code', 'name', 'group', 'entitlement', 'carriedIn', 'used', 'remaining', 'casualRemaining'] as const).map((k) => <TableHead key={k}>{t(`reports.${k}`)}</TableHead>)}</TableRow></TableHeader>
                    <TableBody>
                      {data.leave.balances.map((b) => (
                        <TableRow key={b.id}>
                          <TableCell>{b.code}</TableCell><TableCell>{localName(b, i18n.language)}</TableCell><TableCell>{b.type ? group(b.type) : '—'}</TableCell>
                          <TableCell>{num(b.entitlement)}</TableCell><TableCell>{b.carried_in}</TableCell><TableCell>{b.used}</TableCell><TableCell className="font-semibold">{num(b.remaining)}</TableCell><TableCell>{num(b.casual_remaining)}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                )}
              </Card>
            </TabsContent>
            <TabsContent value="payroll">
              <Card className="overflow-x-auto p-0">
                <Table aria-label={t('reports.tab.payroll')}>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t('reports.month')}</TableHead><TableHead>{t('reports.group')}</TableHead><TableHead>{t('reports.people')}</TableHead>
                      {(data.payroll.site ? (['siteCost'] as const) : (['earnings', 'deductions', 'net', 'due', 'paid', 'remainingPay'] as const)).map((k) => <TableHead key={k}>{t(`reports.${k}`)}</TableHead>)}
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {data.payroll.months.flatMap((m) => m.groups.map((g) => (
                      <PayRow key={`${m.month}|${g.group}`} label={<span dir="ltr">{m.month}</span>} g={g} site={data.payroll.site} group={group} money={money} />
                    )))}
                    {data.totals.payroll.map((g) => (
                      <PayRow key={`total|${g.group}`} className={TOTAL} label={t('reports.rangeTotal')} g={g} site={data.payroll.site} group={group} money={money} />
                    ))}
                  </TableBody>
                </Table>
              </Card>
            </TabsContent>
            {data.turnover && (
              <TabsContent value="turnover">
                <Card className="overflow-x-auto p-0">
                  <Table aria-label={t('reports.tab.turnover')}>
                    <TableHeader><TableRow><TableHead>{t('reports.month')}</TableHead><TableHead>{t('reports.group')}</TableHead><TableHead>{t('reports.hired')}</TableHead><TableHead>{t('reports.left')}</TableHead></TableRow></TableHeader>
                    <TableBody>
                      {data.turnover.flatMap((m) => m.groups.map((g) => (
                        <TableRow key={`${m.month}|${g.group}`}><TableCell dir="ltr" className="text-start">{m.month}</TableCell><TableCell>{group(g.group)}</TableCell><TableCell>{g.hired}</TableCell><TableCell>{g.left}</TableCell></TableRow>
                      )))}
                      {(data.totals.turnover ?? []).map((g) => (
                        <TableRow key={`total|${g.group}`} className={TOTAL}><TableCell>{t('reports.rangeTotal')}</TableCell><TableCell>{group(g.group)}</TableCell><TableCell>{g.hired}</TableCell><TableCell>{g.left}</TableCell></TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </Card>
              </TabsContent>
            )}
          </>
        )}
      </Tabs>
    </div>
  )
}

/** One payroll row: a month's group, or the range total (no people count: the same person is in every month). */
function PayRow({ label, g, site, group, money, className }: {
  label: React.ReactNode; g: Omit<PayGroup, 'people'> & { people: number | null }; site: boolean; group: (g: Group) => string; money: (v: string) => string; className?: string
}) {
  const { t } = useTranslation()
  return (
    <TableRow className={className}>
      <TableCell className="text-start">{label}</TableCell>
      <TableCell>{group(g.group)}{g.estimate && <span className="ms-1 text-xs text-muted-foreground">({t('reports.estimateShort')})</span>}</TableCell>
      <TableCell>{g.people ?? '—'}</TableCell>
      {site ? (
        <TableCell className="font-semibold">{money(g.cost)}</TableCell>
      ) : (
        <>
          <TableCell>{money(g.earnings)}</TableCell><TableCell>{money(g.deductions)}</TableCell><TableCell className="font-semibold">{money(g.net)}</TableCell>
          <TableCell>{money(g.due)}</TableCell><TableCell>{money(g.paid)}</TableCell><TableCell>{money(g.remaining)}</TableCell>
        </>
      )}
    </TableRow>
  )
}
