import { Lock, LockOpen } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { SearchInput } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { cairoToday, ErrorBanner, localName, selectCls, useMoney } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input, Textarea } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useDebounced } from '@/hooks/useDebounced'
import { useAuth } from '@/lib/auth'
import { useApi, useList, useSave } from '@/lib/query'
import { cn } from '@/lib/utils'

const BASE = '/leave/year-end'
const PAGE = 100
const CHOICES = ['carry', 'none', 'cashout'] as const
type Choice = (typeof CHOICES)[number]
const CASHOUT = { pending: 'warning', approved: 'success', refused: 'danger' } as const

/** `GET /leave/year-end/{year}`: the year's close and the rules the screen applies. */
export type YearStatus = { year: number; first_year: number; min_years: number; closed: boolean; version: number | null; reopen_reason: string | null; pending_cashouts: number }
export type Decision = { id: string; choice: Choice; days: number; balance_days: number | null; cashout_status: keyof typeof CASHOUT | null; amount: string | null; payroll_period_start: string | null; decision_reason: string | null; version: number }
/** A row of `GET /leave/year-end/{year}/employees`: every figure is the server's (docs/calculations.md §7, "Year end"). */
export type YearEndRow = {
  id: string
  code: number
  name_ar: string
  name_en: string | null
  entitlement: number | null
  carried_in: number
  used: number
  remaining: number | null
  service_years: number | null
  cashout_eligible: boolean
  decision: Decision | null
  stale: boolean
}

/**
 * `/leave-year-end` «رصيد آخر السنة»: HR chooses per employee, one by one or for the ticked rows, to carry the year's remaining balance
 * into the next, let it lapse, or ask to pay it out (3+ full years on Dec 31); the CEO approves or refuses each cash-out. A choice moves
 * the whole balance; HR then lowers a row's days, and the rest lapses (owner, 2026-12-14). HR closes the year and reopens it with a
 * reason. Nothing before the first year (2027) is decidable.
 */
export function LeaveYearEndPage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('leave_year_end.manage')
  const approve = can('leave_year_end.approve')
  const [params, setParams] = useSearchParams()
  const thisYear = Number(cairoToday().slice(0, 4))
  const year = params.get('year') ?? String(Math.max(thisYear, 2027))
  const [q, setQ] = useState('')
  const search = useDebounced(q.trim(), 250)
  // the CEO sees the cash-outs waiting for them first; HR the whole year
  const [pendingOnly, setPendingOnly] = useState(!manage)
  const status = useApi<YearStatus>(`${BASE}/${year}`)
  const qs = new URLSearchParams({ per_page: String(PAGE), ...(search && { q: search }), ...(pendingOnly && { pending: '1' }) })
  const list = useList(`${BASE}/${year}/employees?${qs}`)
  const rows = list.rows as YearEndRow[]
  const s = status.data
  const years = s ? Array.from({ length: Math.max(thisYear + 1, Number(year)) - s.first_year + 1 }, (_, i) => String(s.first_year + i)) : [year]
  const [reopening, setReopening] = useState(false)
  const [err, setErr] = useState<unknown>()
  const send = useSave()
  const write = async (path: string, body: unknown, done: string) => {
    setErr(undefined)
    try {
      await send(`${BASE}/${path}`, { method: path.endsWith('/decisions') ? 'PUT' : 'POST', body }, [BASE])
      toast.success(t(done))
      return true
    } catch (e) {
      setErr(e)
      return false
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title={t('yearEnd.title')}
        description={t('yearEnd.description', { year, next: Number(year) + 1 })}
        action={manage && s && !status.err ? (s.closed
          ? { label: t('yearEnd.reopen.open'), icon: LockOpen, onClick: () => setReopening(true) }
          : { label: t('yearEnd.close'), icon: Lock, onClick: () => void write(`${year}/close`, { version: s.version }, 'yearEnd.closed') })
          : undefined}
      />
      <ErrorBanner err={status.err ?? err} shown={[]} />
      {s?.closed && <Alert tone="info">{t('yearEnd.isClosed', { year })}</Alert>}
      {s && s.pending_cashouts > 0 && <Alert tone="warning">{t('yearEnd.pending', { count: s.pending_cashouts })}</Alert>}
      {reopening && s && <ReasonDialog title={t('yearEnd.reopen.title', { year })} confirm={t('yearEnd.reopen.yes')} close={() => setReopening(false)}
        submit={(reason) => write(`${year}/reopen`, { version: s.version, reason }, 'yearEnd.reopened')} />}
      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center gap-3 border-b p-4">
          <label className="flex items-center gap-2 text-sm">
            {t('leave.year')}
            <select className={cn(selectCls, 'w-28')} value={year} onChange={(e) => setParams({ year: e.target.value }, { replace: true })}>
              {years.map((y) => <option key={y} value={y}>{y}</option>)}
            </select>
          </label>
          <SearchInput value={q} onChange={setQ} placeholder={t('leave.search')} className="sm:w-full sm:max-w-md" />
          {approve && (
            <label className="flex min-h-tap items-center gap-2 text-sm">
              <input type="checkbox" checked={pendingOnly} onChange={(e) => setPendingOnly(e.target.checked)} />
              {t('yearEnd.pendingOnly')}
            </label>
          )}
        </div>
        {s && <Rows year={year} rows={rows} status={s} loading={list.loading} listErr={list.err} manage={manage} approve={approve} write={write} />}
        {!s && !status.err && <TableSkeleton rows={4} />}
      </Card>
    </div>
  )
}

type Write = (path: string, body: unknown, done: string) => Promise<boolean>

function Rows({ year, rows, status, loading, listErr, manage, approve, write }: { year: string; rows: YearEndRow[]; status: YearStatus; loading: boolean; listErr: unknown; manage: boolean; approve: boolean; write: Write }) {
  const { t, i18n } = useTranslation()
  const money = useMoney()
  const [ticked, setTicked] = useState<string[]>([])
  const [refusing, setRefusing] = useState<YearEndRow | null>(null)
  const editable = manage && !status.closed
  // an approved carry or cash-out is final; every other row can be chosen again
  const open = (r: YearEndRow) => editable && r.decision?.cashout_status !== 'approved'
  // no days: the whole remaining balance moves (the bulk buttons, and a new choice on one row)
  const decide = async (choice: Choice, targets: YearEndRow[], days?: number) => {
    const ok = await write(`${year}/decisions`, { decisions: targets.map((r) => ({ employee_id: r.id, choice, version: r.decision?.version ?? null, ...(days && { days }) })) }, 'yearEnd.saved')
    if (ok) setTicked([])
    return ok
  }
  const picked = rows.filter((r) => ticked.includes(r.id) && open(r))
  // a bulk cash-out sends only the eligible rows; the others stay as they are
  const bulk = (choice: Choice) => void decide(choice, choice === 'cashout' ? picked.filter((r) => r.cashout_eligible) : picked)

  if (loading) return <TableSkeleton rows={4} />
  if (listErr) return <div className="p-4"><ErrorBanner err={listErr} shown={[]} /></div>
  if (rows.length === 0) return <p className="p-6 text-sm text-muted-foreground">{t('common.noResults')}</p>
  return (
    <>
      {editable && (
        <div role="toolbar" aria-label={t('yearEnd.bulk')} className="flex flex-wrap items-center gap-2 border-b p-3 text-sm">
          <span className="text-muted-foreground">{t('yearEnd.ticked', { count: picked.length })}</span>
          {CHOICES.map((c) => <Button key={c} type="button" size="sm" variant="outline" disabled={picked.length === 0} onClick={() => bulk(c)}>{t(`yearEnd.choice.${c}`)}</Button>)}
        </div>
      )}
      <Table aria-label={t('yearEnd.title')}>
        <TableHeader>
          <TableRow>
            {editable && <TableHead><span className="sr-only">{t('yearEnd.tick')}</span></TableHead>}
            <TableHead>{t('employee.employee')}</TableHead>
            <TableHead>{t('leave.entitlementShort')}</TableHead>
            <TableHead>{t('yearEnd.carriedIn')}</TableHead>
            <TableHead>{t('leave.used')}</TableHead>
            <TableHead>{t('leave.remaining')}</TableHead>
            <TableHead>{t('yearEnd.serviceYears')}</TableHead>
            <TableHead>{t('yearEnd.choiceLabel')}</TableHead>
            <TableHead>{t('yearEnd.approval')}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((r) => {
            const name = `${r.code} · ${localName(r, i18n.language)}`
            const d = r.decision
            return (
              <TableRow key={r.id}>
                {editable && (
                  <TableCell>
                    <input type="checkbox" aria-label={t('yearEnd.tickRow', { name })} disabled={!open(r)} checked={ticked.includes(r.id)}
                      onChange={(e) => setTicked((x) => (e.target.checked ? [...x, r.id] : x.filter((id) => id !== r.id)))} />
                  </TableCell>
                )}
                <TableCell>{name}</TableCell>
                <TableCell>{r.entitlement ?? '—'}</TableCell>
                <TableCell>{r.carried_in}</TableCell>
                <TableCell>{r.used}</TableCell>
                <TableCell><bdi dir="ltr" className={cn(r.remaining !== null && r.remaining < 0 && 'text-destructive')}>{r.remaining ?? '—'}</bdi></TableCell>
                <TableCell>{r.service_years ?? '—'}</TableCell>
                <TableCell>
                  {open(r) ? (
                    <select aria-label={t('yearEnd.choiceFor', { name })} className={cn(selectCls, 'w-36')} value={d?.choice ?? ''} onChange={(e) => e.target.value && void decide(e.target.value as Choice, [r])}>
                      <option value="">{t('yearEnd.choice.undecided')}</option>
                      {CHOICES.map((c) => <option key={c} value={c} disabled={c === 'cashout' && !r.cashout_eligible}>{t(`yearEnd.choice.${c}`)}</option>)}
                    </select>
                  ) : (
                    t(`yearEnd.choice.${d?.choice ?? 'undecided'}`)
                  )}
                  {open(r) && d && d.choice !== 'none' && r.remaining !== null && r.remaining > 0 && (
                    <DaysField key={`${d.id}-${d.version}`} name={name} days={d.days} max={r.remaining} save={(days) => decide(d.choice, [r], days)} />
                  )}
                  {!open(r) && d && d.choice !== 'none' && <span className="block text-xs text-muted-foreground">{t('yearEnd.days')}: {d.days}</span>}
                  {r.stale && <span className="block text-xs text-muted-foreground">{t('yearEnd.stale', { days: d?.days })}</span>}
                </TableCell>
                <TableCell>
                  {d?.cashout_status ? (
                    <div className="flex flex-wrap items-center gap-2">
                      <StatusBadge variant={CASHOUT[d.cashout_status]} label={t(`yearEnd.status.${d.cashout_status}`)} />
                      {d.amount !== null && <span>{money(d.amount)}</span>}
                      {approve && d.cashout_status === 'pending' && (
                        <>
                          <Button type="button" size="sm" onClick={() => void write(`decisions/${d.id}/approve`, { version: d.version }, 'yearEnd.approved')}>{t('yearEnd.approve')}</Button>
                          <Button type="button" size="sm" variant="outline" onClick={() => setRefusing(r)}>{t('yearEnd.refuse.open')}</Button>
                        </>
                      )}
                      {d.cashout_status === 'refused' && d.decision_reason && <span className="text-xs text-muted-foreground">{d.decision_reason}</span>}
                    </div>
                  ) : '—'}
                </TableCell>
              </TableRow>
            )
          })}
        </TableBody>
      </Table>
      {refusing?.decision && (
        <ReasonDialog title={t('yearEnd.refuse.title', { name: localName(refusing, i18n.language) })} confirm={t('yearEnd.refuse.yes')} close={() => setRefusing(null)}
          submit={(reason) => write(`decisions/${refusing.decision!.id}/refuse`, { version: refusing.decision!.version, reason }, 'yearEnd.refused')} />
      )}
    </>
  )
}

/** The days a carry or a cash-out moves, 1 up to the remaining balance; saved on its own button (owner, 2026-12-14). */
function DaysField({ name, days, max, save }: { name: string; days: number; max: number; save: (days: number) => Promise<boolean> }) {
  const { t } = useTranslation()
  const [value, setValue] = useState(String(days))
  const [busy, setBusy] = useState(false)
  const n = Number(value)
  const valid = Number.isInteger(n) && n >= 1 && n <= max
  const go = async () => {
    setBusy(true)
    await save(n)
    setBusy(false)
  }
  return (
    <div className="mt-2 flex items-center gap-2 text-xs">
      <label className="flex items-center gap-1.5">
        {t('yearEnd.days')}
        <Input type="text" inputMode="numeric" aria-label={t('yearEnd.daysFor', { name })} aria-invalid={!valid}
          className="h-8 w-16" value={value} disabled={busy} onChange={(e) => setValue(e.target.value)} />
      </label>
      <span className="text-muted-foreground">{t('yearEnd.daysOf', { max })}</span>
      {n !== days && <Button type="button" size="sm" disabled={busy || !valid} onClick={() => void go()}>{t('common.save')}</Button>}
    </div>
  )
}

/** A required reason: the CEO's refusal of a cash-out, or HR's reopen of a closed year. */
function ReasonDialog({ title, confirm, close, submit }: { title: string; confirm: string; close: () => void; submit: (reason: string) => Promise<boolean> }) {
  const { t } = useTranslation()
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const go = async () => {
    setBusy(true)
    const ok = await submit(reason.trim())
    setBusy(false)
    if (ok) close()
  }
  return (
    <Dialog open onOpenChange={(o) => o || busy || close()}>
      <DialogContent aria-describedby={undefined}>
        <DialogHeader><DialogTitle>{title}</DialogTitle></DialogHeader>
        <DialogBody>
          <label className="grid gap-1.5 text-sm font-medium">
            {t('yearEnd.reason')}
            <Textarea value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} disabled={busy} />
          </label>
        </DialogBody>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={close}>{t('common.cancel')}</Button>
          <Button type="button" disabled={busy || !reason.trim()} onClick={() => void go()}>{confirm}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
