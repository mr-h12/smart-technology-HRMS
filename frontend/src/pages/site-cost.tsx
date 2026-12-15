import { ChevronDown, ChevronLeft, ChevronRight, Download, FileText, MapPin } from 'lucide-react'
import { Fragment, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { Alert } from '@/components/common/Alert'
import { downloadFile } from '@/components/PdfPanel'
import { EmptyState } from '@/components/common/EmptyState'
import { PageHeader } from '@/components/common/PageHeader'
import { PeriodArrows, type PeriodRange } from '@/components/common/PeriodArrows'
import { cairoToday, ErrorBanner, ltrDates, SelectField, useMoney } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { SegmentedControl } from '@/components/layout/SegmentedControl'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { apiBlob } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { cn } from '@/lib/utils'
import { NotFoundPage } from './pages'

const GROUPS = ['engineer', 'permanent_worker', 'day_laborer'] as const
type Mode = 'month' | 'period'
type CostPeriod = { group: string; start: string; end: string; state: 'open' | 'closed' | 'approved'; included: boolean }
type Person = { employee_id: string; days: number; cost: string }
type CostRow = { key: string; kind: 'site' | 'leave' | 'unrecorded' | 'unallocated'; site_id: string | null; leave_code: string | null; name_ar: string | null; name_en: string | null; days: number; cost: string; people: Person[] }
type Employee = { id: string; code: number; name_ar: string; name_en: string | null; group: string }
export type SiteCost = { periods: CostPeriod[]; rows: CostRow[]; employees: Employee[]; total: string }

/** "2026-11" moved by `by` months. */
const shiftMonth = (month: string, by: number) => {
  const [y, m] = month.split('-').map(Number)
  const d = new Date(Date.UTC(y, m - 1 + by, 1))
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`
}

/**
 * «ملخص المواقع» (design 2026-12-15): labor cost per site from closed or approved payroll only. URL state `?mode=month&month=` (every
 * group of the month, the default) or `?mode=period&group=&period=` (one group period, as the Excel). A row opens its people.
 */
export function SiteCostPage() {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const money = useMoney()
  const [params, setParams] = useSearchParams()
  const mode: Mode = params.get('mode') === 'period' ? 'period' : 'month'
  const month = /^\d{4}-\d{2}$/.test(params.get('month') ?? '') ? params.get('month')! : cairoToday().slice(0, 7)
  const group = GROUPS.find((g) => g === params.get('group')) ?? 'engineer'
  const chosen = params.get('period')
  const allowed = can('site_cost.view')
  const { data: period, err: periodErr } = useApi<PeriodRange>(allowed && mode === 'period' ? `/attendance/period?${new URLSearchParams({ group, ...(chosen && { period_start: chosen }) })}` : null)
  const start = chosen ?? period?.start
  const query = mode === 'month' ? new URLSearchParams({ month }) : start ? new URLSearchParams({ group, period_start: start }) : null
  const { data, err, loading } = useApi<SiteCost>(allowed && query ? `/site-cost?${query}` : null)
  const [open, setOpen] = useState<Set<string>>(new Set())
  const [busy, setBusy] = useState(false)
  const [downloadErr, setDownloadErr] = useState<Error>()
  if (!allowed) return <NotFoundPage />

  const go = (next: Record<string, string>) => { setOpen(new Set()); setParams(next, { replace: true }) }
  const name = (r: CostRow) => {
    if (r.kind === 'unrecorded' || r.kind === 'unallocated') return t(`siteCost.kind.${r.kind}`)
    if (r.kind === 'leave' && !r.name_ar && r.leave_code) return t(`attendance.leaveName.${r.leave_code}`)
    return (i18n.language === 'en' ? r.name_en || r.name_ar : r.name_ar) ?? '—'
  }
  const people = new Map((data?.employees ?? []).map((e) => [e.id, e]))
  const person = (id: string) => {
    const e = people.get(id)
    return e ? `${(i18n.language === 'en' && e.name_en) || e.name_ar} (${e.code})` : id
  }
  const left = (data?.periods ?? []).filter((p) => !p.included)
  const toggle = (key: string) => setOpen((s) => { const n = new Set(s); if (n.has(key)) n.delete(key); else n.add(key); return n })
  const download = async () => {
    if (!query) return
    setBusy(true)
    setDownloadErr(undefined)
    try {
      const blob = await apiBlob(`/site-cost/export?${query}`)
      const a = document.createElement('a')
      a.href = URL.createObjectURL(blob)
      a.download = mode === 'month' ? `site-cost-${month}.xlsx` : `site-cost-${group}-${start}.xlsx`
      a.click()
      setTimeout(() => URL.revokeObjectURL(a.href), 1000) // after the browser has started reading it
    } catch (e) {
      setDownloadErr(e as Error)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-4">
      <PageHeader title={t('siteCost.title')} description={t('siteCost.subtitle')} />
      <Card className="flex flex-wrap items-end gap-3 p-4">
        <SegmentedControl
          label={t('siteCost.modeLabel')}
          value={mode}
          onChange={(m) => go(m === 'month' ? { mode: 'month', month } : { mode: 'period', group })}
          options={(['month', 'period'] as const).map((m) => ({ value: m, label: t(`siteCost.mode.${m}`), content: <span aria-hidden className="px-2 whitespace-nowrap">{t(`siteCost.mode.${m}`)}</span> }))}
        />
        {mode === 'month' ? (
          <div className="flex items-center gap-1">
            <Button variant="outline" size="icon" onClick={() => go({ mode, month: shiftMonth(month, -1) })} aria-label={t('siteCost.prevMonth')}>
              <ChevronLeft className="rtl:-scale-x-100" aria-hidden />
            </Button>
            <span className="px-1 text-sm font-medium whitespace-nowrap" dir="ltr">{month}</span>
            <Button variant="outline" size="icon" onClick={() => go({ mode, month: shiftMonth(month, 1) })} aria-label={t('siteCost.nextMonth')}>
              <ChevronRight className="rtl:-scale-x-100" aria-hidden />
            </Button>
          </div>
        ) : (
          <>
            <div className="w-48">
              <SelectField name="group" label={t('attendance.groupLabel')} values={{ group }} set={(_, v) => go({ mode, group: v })} errs={{}} options={GROUPS.map((g) => [g, t(`attendance.group.${g}`)])} />
            </div>
            <PeriodArrows period={period} onMove={(s) => go({ mode, group, period: s })} />
          </>
        )}
        <div className="ms-auto flex flex-wrap items-center gap-2">
          {query && data && data.rows.length > 0 && <PdfButton query={String(query)} fileName={mode === 'month' ? `site-cost-${month}.pdf` : `site-cost-${group}-${start}.pdf`} />}
          <Button type="button" variant="outline" disabled={busy || !data || !data.rows.length} onClick={() => void download()}>
            <Download aria-hidden /> {t('siteCost.export')}
          </Button>
        </div>
      </Card>
      <ErrorBanner err={err ?? periodErr ?? downloadErr} shown={[]} />
      {left.length > 0 && (
        <Alert tone="warning" title={t('siteCost.leftOut')}>
          <ul className="list-inside list-disc">
            {left.map((p) => (
              <li key={`${p.group}|${p.start}`}>{ltrDates(t('siteCost.leftOutItem', { group: t(`attendance.group.${p.group}`), start: p.start, end: p.end }))}</li>
            ))}
          </ul>
        </Alert>
      )}
      {loading || !data ? (
        !(err ?? periodErr) && <TableSkeleton rows={8} />
      ) : !data.rows.length ? (
        <EmptyState icon={MapPin} title={t(left.length ? 'siteCost.nothingClosed' : 'siteCost.empty')} />
      ) : (
        <Card className="overflow-x-auto p-0">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{t('siteCost.col.site')}</TableHead>
                <TableHead className="text-end">{t('siteCost.col.days')}</TableHead>
                <TableHead className="text-end">{t('siteCost.col.people')}</TableHead>
                <TableHead className="text-end">{t('siteCost.col.cost')}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {data.rows.map((r) => {
                const expanded = open.has(r.key)
                return (
                  <Fragment key={r.key}>
                    <TableRow className={cn(r.kind !== 'site' && 'text-muted-foreground')}>
                      <TableCell>
                        <button type="button" aria-expanded={expanded} onClick={() => toggle(r.key)} className="inline-flex min-h-tap items-center gap-1 text-start font-medium">
                          <ChevronDown aria-hidden className={cn('size-4 transition-transform', !expanded && 'ltr:-rotate-90 rtl:rotate-90')} />
                          {name(r)}
                        </button>
                      </TableCell>
                      <TableCell className="text-end">{r.days}</TableCell>
                      <TableCell className="text-end">{r.people.length}</TableCell>
                      <TableCell className="text-end">{money(r.cost)}</TableCell>
                    </TableRow>
                    {expanded && r.people.map((p) => (
                      <TableRow key={`${r.key}|${p.employee_id}`} className="bg-muted/40 text-[13px]">
                        <TableCell className="ps-10">{person(p.employee_id)}</TableCell>
                        <TableCell className="text-end">{p.days}</TableCell>
                        <TableCell />
                        <TableCell className="text-end">{money(p.cost)}</TableCell>
                      </TableRow>
                    ))}
                  </Fragment>
                )
              })}
              <TableRow className="font-semibold">
                <TableCell>{t('siteCost.total')}</TableCell>
                <TableCell className="text-end">{data.rows.reduce((n, r) => n + r.days, 0)}</TableCell>
                <TableCell className="text-end">{data.employees.length}</TableCell>
                <TableCell className="text-end">{money(data.total)}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </Card>
      )}
    </div>
  )
}

/**
 * The report as a PDF (design 2026-12-15, "PDF"): asks for it, and when the file of these figures is not stored yet, waits for the
 * `pdf` queue (polling its state every 3 s) and downloads it once ready. A failed render says so and offers a retry.
 */
function PdfButton({ query, fileName }: { query: string; fileName: string }) {
  const { t } = useTranslation()
  const save = useSave()
  const { data, reload } = useApi<{ status: 'none' | 'pending' | 'ready' | 'failed' }>(`/site-cost/pdf?${query}`)
  const [waiting, setWaiting] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<Error>()
  const status = data?.status
  const polling = waiting || status === 'pending'
  const fetchFile = () => downloadFile(`/site-cost/pdf/download?${query}`, fileName)

  useEffect(() => {
    if (!polling) return
    const timer = window.setInterval(reload, 3000)
    return () => window.clearInterval(timer)
  }, [polling, reload])
  useEffect(() => {
    if (!waiting || (status !== 'ready' && status !== 'failed')) return
    setWaiting(false)
    if (status === 'ready') void fetchFile().catch(setError)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fetchFile only closes over query and fileName
  }, [waiting, status])

  async function build() {
    setBusy(true)
    setError(undefined)
    try {
      const res = await save<{ status: 'ready' | 'pending' }>(`/site-cost/pdf?${query}`, {}, [`/site-cost/pdf?${query}`])
      if (res.status === 'ready') await fetchFile()
      else setWaiting(true)
    } catch (e) {
      setError(e as Error)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      {polling && <p role="status" className="text-sm text-muted-foreground">{t('siteCost.pdfBuilding')}</p>}
      {status === 'failed' && !waiting && <p role="alert" className="text-sm text-destructive">{t('siteCost.pdfFailed')}</p>}
      {error && <p role="alert" className="text-sm text-destructive">{error.message}</p>}
      <Button type="button" variant="outline" disabled={busy || polling} onClick={() => void build()}>
        <FileText aria-hidden /> {t(status === 'failed' ? 'siteCost.pdfRetry' : 'siteCost.pdf')}
      </Button>
    </>
  )
}
