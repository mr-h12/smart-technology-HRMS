import { ChevronLeft, ChevronRight } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Link, useSearchParams } from 'react-router-dom'
import { Alert } from '@/components/common/Alert'
import { DataList } from '@/components/common/DataList'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { StatRow } from '@/components/common/StatRow'
import { cairoToday, ErrorBanner, ltrDates, useMoney } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { useAuth } from '@/lib/auth'
import { useApi } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'
import { NotFoundPage } from './pages'

type Group = 'office' | 'engineer' | 'permanent_worker' | 'day_laborer'
type DashPeriod = { group: Group; start: string; end: string; state: 'open' | 'closed' | 'approved'; included: boolean; estimate: boolean }
type PayGroup = { group: Group; amount: string; previous: string; estimate: boolean; included: boolean }
type TopSite = { site_id: string; name_ar: string | null; name_en: string | null; days: number; people: number; cost: string }
type TodayGroup = { group: Group; present: number; absent: number; leave: number; missing: number }
type Compared = { now: string; previous: string; change: string }
type LaborRow = {
  key: 'day_laborer' | 'permanent_worker' | 'workers' | 'engineer' | 'office' | 'total'
  estimate: boolean
  people: { now: number; previous: number; change: number }
  net: Compared
  paid: Compared & { settled: boolean; previous_settled: boolean }
  advances: Compared
}
export type Dashboard = {
  month: string
  previous_month: string
  site_id: string | null
  periods: DashPeriod[]
  headcount: { groups: { group: Group; count: number }[]; total: number; previous: number; hired: number | null; left: number | null }
  payroll: { groups: PayGroup[]; total: string; previous: string }
  labor: LaborRow[] | null
  top_sites: TopSite[]
  site_total: string
  site_total_previous: string
  today: { date: string; groups: TodayGroup[] } | null
  approvals: { escalated_leave: number; pending_cashouts: number; payroll: { group: Group; start: string; end: string }[] }
}
type Site = { id: string; name_ar: string; name_en: string | null }

/** "2026-11" moved by `by` months. */
const shiftMonth = (month: string, by: number) => {
  const [y, m] = month.split('-').map(Number)
  const d = new Date(Date.UTC(y, m - 1 + by, 1))
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`
}

/** The change from `before` to `now` in percent, or null when there is nothing to compare with. */
const change = (now: number, before: number) => (before === 0 ? null : Math.round(((now - before) / Math.abs(before)) * 100))

/**
 * «لوحة المدير العام» (design 2026-12-15-ceo-dashboard): a calendar month's headcount, payroll and site cost against the month before,
 * the costliest sites, and on the current month today's days and what waits for the CEO. An open period is an estimate. URL state
 * `?month=&site=`; a site counts who worked there.
 */
export function DashboardPage() {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const money = useMoney()
  const [params, setParams] = useSearchParams()
  const current = cairoToday().slice(0, 7)
  const asked = params.get('month') ?? ''
  const month = /^\d{4}-\d{2}$/.test(asked) && asked <= current ? asked : current
  const site = params.get('site') ?? ''
  const allowed = can('dashboard.view')
  const { data: sites } = useApi<Site[]>(allowed ? '/sites?kind=work&per_page=100' : null)
  const query = new URLSearchParams({ month, ...(site && { site_id: site }) })
  const { data, err, loading } = useApi<Dashboard>(allowed ? `/dashboard?${query}` : null, { keep: true })
  if (!allowed) return <NotFoundPage />

  const go = (next: { month?: string; site?: string }) => {
    const m = next.month ?? month
    const s = next.site ?? site
    setParams({ ...(m !== current && { month: m }), ...(s && { site: s }) }, { replace: true })
  }
  const named = (s: { name_ar: string | null; name_en: string | null }) => (i18n.language === 'en' ? s.name_en || s.name_ar : s.name_ar) ?? '—'
  const versus = (now: number, before: number) => {
    const c = change(now, before)
    return c === null ? undefined : t('dashboard.versus', { change: `${c > 0 ? '+' : ''}${c}%` })
  }
  const estimated = (data?.periods ?? []).filter((p) => p.estimate)
  const topMax = Math.max(0, ...(data?.top_sites ?? []).map((s) => Number(s.cost)))

  return (
    <div className="space-y-4">
      <PageHeader title={t('dashboard.title')} description={t('dashboard.subtitle')} />
      <Card data-tour="dashboard-filters" className="flex flex-wrap items-center gap-3 p-4">
        <div className="flex items-center gap-1">
          <Button variant="outline" size="icon" onClick={() => go({ month: shiftMonth(month, -1) })} aria-label={t('dashboard.prevMonth')}>
            <ChevronLeft className="rtl:-scale-x-100" aria-hidden />
          </Button>
          <span className="px-1 text-sm font-medium whitespace-nowrap" dir="ltr">{month}</span>
          <Button variant="outline" size="icon" disabled={month >= current} onClick={() => go({ month: shiftMonth(month, 1) })} aria-label={t('dashboard.nextMonth')}>
            <ChevronRight className="rtl:-scale-x-100" aria-hidden />
          </Button>
        </div>
        <FilterSelect value={site} onChange={(s) => go({ site: s })} label={t('dashboard.site')} allLabel={t('dashboard.allSites')} options={(sites ?? []).map((s) => [s.id, named(s)])} />
      </Card>
      <ErrorBanner err={err} shown={[]} />
      {estimated.length > 0 && (
        <Alert tone="info" title={t('dashboard.estimate')}>
          <ul className="list-inside list-disc">
            {estimated.map((p) => (
              <li key={`${p.group}|${p.start}`}>{ltrDates(t('siteCost.leftOutItem', { group: t(`attendance.group.${p.group}`), start: p.start, end: p.end }))}</li>
            ))}
          </ul>
        </Alert>
      )}
      {loading || !data ? (
        !err && <TableSkeleton rows={8} />
      ) : (
        <>
          <div className={cn('grid gap-4', data.labor && 'md:grid-cols-2')}>
            <StatRow
              layout="strip"
              label={t('dashboard.headcount')}
              hero={{ label: t(site ? 'dashboard.headcountSite' : 'dashboard.headcount'), value: data.headcount.total, detail: versus(data.headcount.total, data.headcount.previous) }}
              stats={[
                ...(data.labor ? [] : data.headcount.groups.map((g) => ({ label: t(`attendance.group.${g.group}`), value: g.count }))),
                ...(data.headcount.hired === null ? [] : [{ label: t('dashboard.hired'), value: data.headcount.hired }, { label: t('dashboard.left'), value: data.headcount.left ?? 0 }]),
              ]}
            />
            <StatRow
              layout="strip"
              label={t(site ? 'dashboard.siteCost' : 'dashboard.payroll')}
              hero={{ label: t(site ? 'dashboard.siteCost' : 'dashboard.payroll'), value: money(data.payroll.total), detail: versus(Number(data.payroll.total), Number(data.payroll.previous)) }}
              stats={data.labor ? undefined : data.payroll.groups.map((g) => ({
                label: `${t(`attendance.group.${g.group}`)}${g.estimate ? ` (${t('dashboard.estimateShort')})` : ''}`,
                value: g.included ? money(g.amount) : '—',
              }))}
            />
          </div>
          {data.labor && <LaborMoney rows={data.labor} previousMonth={data.previous_month} />}
          {!site && (
            <Card data-tour="dashboard-sites" className="space-y-3 p-4">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="font-semibold">{t('dashboard.topSites')}</h2>
                <Link to={`/site-cost?${new URLSearchParams({ mode: 'month', month })}`} className={cn('text-sm text-primary underline-offset-4 hover:underline', FOCUS)}>
                  {t('dashboard.allSitesReport')}
                </Link>
              </div>
              <p className="text-sm text-muted-foreground">
                {t('dashboard.siteTotal')}: <span className="font-semibold text-foreground">{money(data.site_total)}</span>
                {versus(Number(data.site_total), Number(data.site_total_previous)) && <> · {versus(Number(data.site_total), Number(data.site_total_previous))}</>}
              </p>
              {data.top_sites.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t('dashboard.noSites')}</p>
              ) : (
                <ol aria-label={t('dashboard.topSites')} className="space-y-2">
                  {data.top_sites.map((s) => (
                    <li key={s.site_id} className="space-y-1">
                      <div className="flex items-baseline justify-between gap-3 text-sm">
                        <span className="truncate">{named(s)}</span>
                        <span className="font-semibold whitespace-nowrap">{money(s.cost)}</span>
                      </div>
                      <div aria-hidden className="h-1.5 rounded-full bg-muted">
                        <div className="h-full rounded-full bg-primary" style={{ width: `${topMax > 0 ? Math.max(0, Number(s.cost) / topMax) * 100 : 0}%` }} />
                      </div>
                    </li>
                  ))}
                </ol>
              )}
            </Card>
          )}
          {data.today && (
            <Card className="space-y-3 p-4">
              <h2 className="font-semibold">{t('dashboard.today')} <span className="text-sm font-normal text-muted-foreground" dir="ltr">{data.today.date}</span></h2>
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-muted-foreground">
                    <th className="py-1 text-start font-normal">{t('dashboard.group')}</th>
                    <th className="py-1 text-start font-normal">{t(site ? 'dashboard.presentSite' : 'dashboard.present')}</th>
                    {!site && (['absent', 'leave', 'missing'] as const).map((k) => <th key={k} className="py-1 text-start font-normal">{t(`dashboard.${k}`)}</th>)}
                  </tr>
                </thead>
                <tbody>
                  {data.today.groups.map((g) => (
                    <tr key={g.group} className="border-t">
                      <td className="py-1.5">{t(`attendance.group.${g.group}`)}</td>
                      <td className="py-1.5 font-semibold">{g.present}</td>
                      {!site && <><td className="py-1.5">{g.absent}</td><td className="py-1.5">{g.leave}</td><td className="py-1.5">{g.missing}</td></>}
                    </tr>
                  ))}
                </tbody>
              </table>
            </Card>
          )}
          {data.today && (
            <Card data-tour="dashboard-awaiting" className="space-y-2 p-4">
              <h2 className="font-semibold">{t('dashboard.awaiting')}</h2>
              <ul className="space-y-1 text-sm">
                <li><Link to="/leave" className={cn('text-primary underline-offset-4 hover:underline', FOCUS)}>{t('dashboard.escalatedLeave', { n: data.approvals.escalated_leave })}</Link></li>
                <li><Link to="/leave-year-end" className={cn('text-primary underline-offset-4 hover:underline', FOCUS)}>{t('dashboard.pendingCashouts', { n: data.approvals.pending_cashouts })}</Link></li>
                {data.approvals.payroll.map((p) => (
                  <li key={`${p.group}|${p.start}`}>
                    <Link data-tour="dashboard-payroll" to={`/payroll?${new URLSearchParams({ group: p.group, period: p.start })}`} className={cn('text-primary underline-offset-4 hover:underline', FOCUS)}>
                      {ltrDates(t('dashboard.payrollAwaiting', { group: t(`attendance.group.${p.group}`), start: p.start, end: p.end }))}
                    </Link>
                  </li>
                ))}
              </ul>
            </Card>
          )}
        </>
      )}
    </div>
  )
}

/** «العمالة والفلوس»: each group, the workers together and everyone; the people, their net, what was paid and the advances taken, each over the month before. */
function LaborMoney({ rows, previousMonth }: { rows: LaborRow[]; previousMonth: string }) {
  const { t } = useTranslation()
  const money = useMoney()
  const signed = (v: number, text: string) => (v > 0 ? `+${text}` : text)
  const cell = (now: string, previous: string, difference: string | null) => (
    <span className="block">
      <span className="block font-semibold">{now}</span>
      <span className="block text-xs text-muted-foreground">{t('dashboard.labor.previous')} <bdi dir="ltr">{previous}</bdi></span>
      {difference !== null && <span className="block text-xs text-muted-foreground">{t('dashboard.labor.change')} <bdi dir="ltr">{difference}</bdi></span>}
    </span>
  )
  const percent = (now: number, before: number) => {
    const c = change(now, before)
    return c === null || c === 0 ? '' : ` (${signed(c, `${c}%`)})`
  }
  const compared = (c: Compared) => Number(c.change) === 0 ? null : signed(Number(c.change), money(c.change)) + percent(Number(c.now), Number(c.previous))
  // a group with nobody and no money in either month says nothing
  const empty = (r: LaborRow) => r.people.now + r.people.previous === 0 && [r.net, r.paid, r.advances].every((c) => Number(c.now) === 0 && Number(c.previous) === 0)
  const paid = (amount: string, settled: boolean) => (!settled && Number(amount) === 0 ? t('dashboard.labor.notPaid') : money(amount))
  return (
    <Card className="space-y-3 pt-4">
      <div className="px-4">
        <h2 className="font-semibold">{t('dashboard.labor.title')}</h2>
        <p className="text-sm text-muted-foreground">{ltrDates(t('dashboard.labor.note', { month: previousMonth }))}</p>
      </div>
      <DataList
        label={t('dashboard.labor.title')}
        rows={rows.filter((r) => r.key === 'workers' || r.key === 'total' || !empty(r))}
        rowKey={(r) => r.key}
        title={{
          header: t('dashboard.group'),
          cell: (r) => (
            <span className={cn((r.key === 'workers' || r.key === 'total') && 'font-semibold')}>
              {r.key === 'workers' || r.key === 'total' ? t(`dashboard.labor.${r.key}`) : t(`attendance.group.${r.key}`)}
              {r.estimate && <span className="ms-1 text-xs font-normal text-muted-foreground">({t('dashboard.estimateShort')})</span>}
            </span>
          ),
        }}
        fields={[
          { header: t('dashboard.labor.people'), numeric: true, cell: (r) => cell(String(r.people.now), String(r.people.previous), r.people.change === 0 ? null : signed(r.people.change, String(r.people.change))) },
          { header: t('dashboard.labor.net'), numeric: true, cell: (r) => cell(money(r.net.now), money(r.net.previous), compared(r.net)) },
          {
            header: t('dashboard.labor.paid'),
            numeric: true,
            // a month not wholly approved is not paid yet, so its difference would read as a drop
            cell: (r) => cell(paid(r.paid.now, r.paid.settled), paid(r.paid.previous, r.paid.previous_settled), r.paid.settled && r.paid.previous_settled ? compared(r.paid) : null),
          },
          { header: t('dashboard.labor.advances'), numeric: true, cell: (r) => cell(money(r.advances.now), money(r.advances.previous), compared(r.advances)) },
        ]}
      />
    </Card>
  )
}
