import { ChevronLeft, ChevronRight, PenLine } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, localName, ltrDates, useCairoTime } from '@/components/form'
import { SegmentedControl } from '@/components/layout/SegmentedControl'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { useApi, useSave } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'

export type SignoffGroup = 'engineer' | 'permanent_worker' | 'day_laborer'
export type Signoff = { by: { id: string; name: string }; at: string }
type Row = { employee: { id: string; code: number; name_ar: string; name_en: string | null }; missing: number; open: number; signoff: Signoff | null }
type Period = { group: SignoffGroup; start: string; end: string; prev_start: string; next_start: string | null; can_sign: boolean; rows: Row[] }

const GROUPS: SignoffGroup[] = ['day_laborer', 'permanent_worker', 'engineer']
const PATH = '/attendance/sign-off'

/**
 * `/site-sign-off`: the site manager's «تم التوقيع» (owner, 2026-11-29 and 2026-12-02). Per group and period, the people they reach on the
 * period's last day, each signed on its own or with «توقيع الكل». Signing opens on the last day, and only for someone with no missing or
 * open day. After it, only HR edits the person's period, and it never comes back to the site manager.
 */
export function SiteSignoffPage() {
  const { t, i18n } = useTranslation()
  const time = useCairoTime({ dateStyle: 'medium', timeStyle: 'short' })
  const save = useSave()
  const [group, setGroup] = useState<SignoffGroup>('day_laborer')
  const [start, setStart] = useState<string | null>(null)
  const [ticked, setTicked] = useState<Set<string>>(new Set())
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<unknown>()
  const path = `${PATH}?${new URLSearchParams({ group, ...(start && { period_start: start }) })}`
  const { data: p, err: loadErr } = useApi<Period>(path, { keep: true })

  const rows = p?.rows ?? []
  const ready = (r: Row) => !r.signoff && r.missing === 0 && r.open === 0
  const signable = p?.can_sign ? rows.filter(ready) : []
  const move = (to: string | null) => { setStart(to); setTicked(new Set()); setErr(undefined) }
  const sign = (ids: string[]) => {
    if (!p || ids.length === 0) return
    setBusy(true)
    setErr(undefined)
    save<{ signed: number }>(PATH, { body: { group: p.group, period_start: p.start, employee_ids: ids } }, [PATH])
      .then((r) => { toast.success(t('signoff.done', { count: r.signed })); setTicked(new Set()) }, setErr)
      .finally(() => setBusy(false))
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t('signoff.page')} description={t('signoff.description')} />
      <Card data-tour="signoff-controls" className="grid gap-4 p-4">
        <SegmentedControl
          label={t('signoff.group')}
          value={group}
          onChange={(g) => { setGroup(g); move(null) }}
          className="inline-flex w-max max-w-full"
          options={GROUPS.map((g) => ({ value: g, label: t(`attendance.group.${g}`), content: <span aria-hidden className="px-2 whitespace-nowrap">{t(`attendance.group.${g}`)}</span> }))}
        />
        {p && (
          <div className="flex flex-wrap items-center gap-2">
            <Button type="button" variant="outline" size="icon" aria-label={t('attendance.prevPeriod')} onClick={() => move(p.prev_start)}><ChevronLeft aria-hidden className="rtl:-scale-x-100" /></Button>
            <p className="text-sm font-medium whitespace-nowrap">{ltrDates(t('attendance.periodRange', { start: p.start, end: p.end }))}</p>
            <Button type="button" variant="outline" size="icon" aria-label={t('attendance.nextPeriod')} disabled={!p.next_start} onClick={() => move(p.next_start)}><ChevronRight aria-hidden className="rtl:-scale-x-100" /></Button>
          </div>
        )}
        <ErrorBanner err={loadErr ?? err} shown={[]} />
        {p && !p.can_sign && <Alert tone="info"><p>{ltrDates(t('signoff.tooEarly', { end: p.end }))}</p></Alert>}
        {p && p.can_sign && (
          <div className="flex flex-wrap items-center gap-2">
            <Button type="button" disabled={busy || ticked.size === 0} onClick={() => sign([...ticked])}><PenLine aria-hidden /> {t('signoff.signChosen', { count: ticked.size })}</Button>
            <Button type="button" variant="outline" disabled={busy || signable.length === 0} onClick={() => sign(signable.map((r) => r.employee.id))}>{t('signoff.signAll', { count: signable.length })}</Button>
            <p className="text-sm text-muted-foreground">{t('signoff.after')}</p>
          </div>
        )}
      </Card>
      {p && (
        <Card data-tour="signoff-list" className="overflow-x-auto">
          <table className="w-full text-sm" aria-label={t('signoff.table')}>
            <thead className="bg-muted/50 text-muted-foreground">
              <tr>
                <th className="w-10 p-3" />
                <th className="p-3 text-start font-medium">{t('signoff.name')}</th>
                <th className="p-3 text-start font-medium">{t('signoff.days')}</th>
                <th className="p-3 text-start font-medium">{t('signoff.status')}</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && <tr><td colSpan={4} className="p-6 text-center text-muted-foreground">{t('signoff.empty')}</td></tr>}
              {rows.map((r) => {
                const name = localName(r.employee, i18n.language)
                const can = p.can_sign && ready(r)
                return (
                  <tr key={r.employee.id} className="border-t">
                    <td className="p-3">
                      {can && (
                        <input
                          type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} aria-label={t('signoff.choose', { name })}
                          checked={ticked.has(r.employee.id)}
                          onChange={(e) => setTicked((s) => { const n = new Set(s); if (e.target.checked) n.add(r.employee.id); else n.delete(r.employee.id); return n })}
                        />
                      )}
                    </td>
                    <td className="p-3"><bdi>{name}</bdi> <span className="text-muted-foreground">(<bdi dir="ltr">{r.employee.code}</bdi>)</span></td>
                    <td className="p-3">
                      {r.missing === 0 && r.open === 0 ? t('signoff.complete') : (
                        <span className="text-destructive">{[r.missing > 0 && t('signoff.missing', { count: r.missing }), r.open > 0 && t('signoff.open', { count: r.open })].filter(Boolean).join(' · ')}</span>
                      )}
                    </td>
                    <td className="p-3">
                      {r.signoff
                        ? <StatusBadge variant="success" label={t('signoff.signedAt', { time: time(r.signoff.at) })} />
                        : <StatusBadge variant="neutral" label={t('signoff.notSigned')} />}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </Card>
      )}
    </div>
  )
}
