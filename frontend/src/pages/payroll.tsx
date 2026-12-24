import { useQueryClient } from '@tanstack/react-query'
import type { TFunction } from 'i18next'
import { CircleDot, ExternalLink, PenLine, TriangleAlert, Users } from 'lucide-react'
import { useEffect, useId, useRef, useState } from 'react'
import { flushSync } from 'react-dom'
import { useTranslation } from 'react-i18next'
import { Link, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import type { PdfExport } from '@/components/PdfPanel'
import { EmptyState } from '@/components/common/EmptyState'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { PeriodArrows, type PeriodRange } from '@/components/common/PeriodArrows'
import { StatusBadge } from '@/components/common/StatusBadge'
import { asciiDigits, ErrorBanner, type Errs, Field, FormDialog, localName, type Row, SelectField, TextField, toErrs, useMoney, weekdayOf } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Card } from '@/components/ui/card'
import { Input, Textarea } from '@/components/ui/input'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { queryKey, SITES, useApi, useSave, WORK_SITES } from '@/lib/query'
import { advancesTab } from '@/lib/advances'
import { cn, FOCUS } from '@/lib/utils'
import { BulkDialog, owes, PayoutCells, PayoutFilter, type PayoutFilterValue, PayoutHead, type PayoutWrite, PayoutTotalCells, PayoutTotalsCard, type Payout, type PayoutTotals, filterLines } from './payroll-payout'
import { PayrollAll } from './payroll-all'
import { AttendancePrint } from './payroll-attendance-print'
import { PayslipActions, PayslipRowAction, payslipsOn, usePayslips } from './payroll-payslips'
import { PayrollActions, PayrollBanner, type PayrollStatus, ReviewTotals, staleToast, type Unsigned, UnsignedWarning } from './payroll-close'

const GROUPS = ['office', 'engineer', 'permanent_worker', 'day_laborer']
/** HR's entry fields per type besides `note`, as the payroll API takes them (PayrollRules::ENTRY_FIELDS); it refuses any other. */
const FIELDS: Record<string, string[]> = {
  office: ['bonus', 'negligence', 'lateness_exemption_minutes', 'travel_days', 'tower_days', 'ot_minutes', 'insurance_employee', 'insurance_company', 'income_tax'],
  engineer: ['bonus', 'deduction', 'deduction_reason', 'insurance_employee', 'insurance_company', 'income_tax'],
  permanent_worker: ['bonus', 'deduction', 'deduction_reason', 'insurance_employee', 'insurance_company', 'income_tax'],
  day_laborer: ['bonus', 'deduction', 'deduction_reason'],
}
const COUNTS = ['lateness_exemption_minutes', 'travel_days', 'tower_days', 'ot_minutes']
const TEXTS = ['deduction_reason', 'note']
/** An office count has no column of its own: it sits just before the component it feeds. */
const COUNT_OF: Record<string, string> = { travel: 'travel_days', tower: 'tower_days', overtime: 'ot_minutes', lateness: 'lateness_exemption_minutes' }
// The pinned columns (each cell adds its opaque background): the employee always, the net from md up (on a phone it would leave no
// room). An edge line and a short fade on the scrolling side show that the columns between them slide under.
const PIN_START = 'sticky start-0 z-10 border-e after:pointer-events-none after:absolute after:inset-y-0 after:start-full after:w-2 after:bg-linear-to-r after:from-muted-foreground/15 rtl:after:bg-linear-to-l'
const PIN_END = 'md:sticky md:end-0 md:z-10 md:border-s md:after:pointer-events-none md:after:absolute md:after:inset-y-0 md:after:end-full md:after:w-2 md:after:bg-linear-to-l md:after:from-muted-foreground/15 md:rtl:after:bg-linear-to-r'

type Override = { id: string; amount: string; reason: string; inputs_changed: boolean }
type Amount = { computed: string; override: Override | null; final: string }
type Entry = Record<string, string | number | null>
type Line = { employee: Row; components: Record<string, Amount>; entry: Entry; insurance_fixed?: boolean; flags: string[]; payout?: Payout; not_in_sheet?: undefined }
/** A payment kept for someone the sheet no longer lists: no components, no entry, never expandable. */
type Synthetic = { employee: Row; not_in_sheet: true; payout: Payout }
type Sheet = { lines: (Line | Synthetic)[]; totals: Record<string, string>; locked: boolean; payroll: PayrollStatus; payout?: PayoutTotals; unsigned?: Unsigned[] }
type Day = { date: string; state: string; leave_code: string | null; site_id: string | null; parts: Record<string, string>; day_cost: string; flags: string[] }
/** A column: a component (HR's input when the type's entry carries it, else computed), or an entry field with no component. */
type Col = ['component' | 'field', string]

/** The sheet's columns in the API's component order, each count before its component, the deduction's reason after it, the note last. */
function columns(group: string, components: string[]): Col[] {
  const fields = FIELDS[group]
  return [
    ...components.flatMap((c): Col[] => [
      ...(fields.includes(COUNT_OF[c]) ? [['field', COUNT_OF[c]] as Col] : []),
      ['component', c],
      ...(c === 'deduction' && fields.includes('deduction_reason') ? [['field', 'deduction_reason'] as Col] : []),
    ]),
    ['field', 'note'],
  ]
}

/** An entry value as its cell shows it: an amount "150.000000" → "150" by string surgery (money never goes through a float). */
const asText = (f: string, v: string | number | null | undefined) => (v == null ? '' : !TEXTS.includes(f) && typeof v === 'string' && /^\d+\.\d+$/.test(v) ? v.replace(/\.?0+$/, '') : String(v))
/** Blank → null; counts as JSON integers (anything else goes as typed, so the API names the field). */
const toBody = (f: string, v: string) => (v === '' ? null : COUNTS.includes(f) && /^\d+$/.test(v) ? Number.parseInt(v, 10) : v)
const colLabel = (t: TFunction, [kind, key]: Col) => t(kind === 'component' ? `payroll.component.${key}` : `payroll.field.${key}`)
/** A line or day flag; a day flag may carry a value after `:` (minutes early, the leave code to check). */
function flagText(t: TFunction, flag: string) {
  const [name, value] = flag.split(':')
  const label = t(`payroll.flag.${name}`, { defaultValue: name })
  if (!value) return label
  return `${label}: ${name === 'early_departure' ? t('payroll.minutes', { minutes: value }) : t(`attendance.leaveName.${value}`, { defaultValue: value })}`
}
const Flags = ({ flags }: { flags: string[] }) => {
  const { t } = useTranslation()
  return <span className="flex flex-wrap gap-1">{flags.map((f) => <StatusBadge key={f} variant={f === 'negative_net' ? 'danger' : 'warning'} dot={false} label={flagText(t, f)} />)}</span>
}

/**
 * HR's and the CEO's payroll page, URL state `?group=&period=&site=` (site: the work-site filter, kept across groups and periods; group defaults to engineers, the period to the current one): the
 * sheet in the shape of the Excel المجمع, one row per employee and a totals row. HR (payroll.manage) types the entry fields in their
 * cells and overrides or reverts a computed one; payroll.view alone reads. Every amount is the API's; the page computes nothing.
 */
export function PayrollPage() {
  const [params] = useSearchParams()
  return params.get('group') === 'all' ? <PayrollAll groups={GROUPS} /> : <GroupSheet />
}

function GroupSheet() {
  const { t, i18n } = useTranslation()
  const [params, setParams] = useSearchParams()
  const { can } = useAuth()
  const money = useMoney()
  const group = GROUPS.find((g) => g === params.get('group')) ?? 'engineer'
  const site = params.get('site') ?? ''
  const chosen = params.get('period')
  const [payoutFilter, setPayoutFilter] = useState<PayoutFilterValue>('all')
  const [selected, setSelected] = useState<Set<string>>(new Set())
  const go = (g: string, start?: string) => { setPayoutFilter('all'); setSelected(new Set()); setParams({ group: g, ...(start && { period: start }), ...(site && { site }) }, { replace: true }) }
  const pickSite = (v: string) => { setSelected(new Set()); setParams((p) => { const n = new URLSearchParams(p); if (v) n.set('site', v); else n.delete('site'); return n }, { replace: true }) }
  const { data: workSites } = useApi<Row[]>(can('site.view') ? WORK_SITES : null)
  const { data: period, err: periodErr } = useApi<PeriodRange>(`/attendance/period?${new URLSearchParams({ group, ...(chosen && { period_start: chosen }) })}`)
  const start = chosen ?? period?.start
  const path = start ? `/payroll/${group}/${start}` : null
  // the filter only reads: every write and refresh goes by `path`, whose query key is the prefix of the filtered one
  const { data: sheet, err } = useApi<Sheet>(path && site ? `${path}?${new URLSearchParams({ site_id: site })}` : path)
  const [panel, setPanel] = useState<Row>()
  const [overriding, setOverriding] = useState<{ id: string; component: string }>()
  const pressed = useRef(false)
  // read from the sheet, not kept from the click: a row saved on the way to the dialog refetches the line it shows
  const overridden = overriding && sheet?.lines.find((l): l is Line => !l.not_in_sheet && l.employee.id === overriding.id)
  // a closed or approved period is frozen: the API refuses every write (423), so the sheet offers none
  const editable = can('payroll.manage') && sheet?.payroll.state === 'open'
  const first = sheet?.lines.find((l): l is Line => !l.not_in_sheet)
  const cols = first ? columns(group, Object.keys(first.components)) : []
  const state = sheet?.payroll.state
  // the payout columns come with the sheet's payout block; the filter is over statuses that exist only once approved
  const payoutOn = !!sheet?.payout && !!state
  const write = path && start && sheet ? { path, version: sheet.payroll.version, period: start } : undefined
  // bulk: approved sheets only, for who may pay; only real lines with something left to pay can be ticked
  const bulk = payoutOn && state === 'approved' && can('payroll.pay')
  const pickable = (l: Line | Synthetic): l is Line => !l.not_in_sheet && owes(l.payout)
  const ticked = (sheet?.lines ?? []).filter((l): l is Line => pickable(l) && selected.has(l.employee.id))
  const visible = sheet ? (state === 'approved' ? filterLines(sheet.lines, payoutFilter) : sheet.lines).filter(pickable) : []
  const allTicked = visible.length > 0 && visible.every((l) => selected.has(l.employee.id))
  const toggle = (id: string) => setSelected((s) => { const n = new Set(s); if (!n.delete(id)) n.add(id); return n })
  const toggleAll = () => setSelected(allTicked ? new Set() : new Set(visible.map((l) => l.employee.id)))
  // the payslip column: the period's current rows by employee, only once the list has answered
  const slips = usePayslips(path, payslipsOn(can, state))
  const slip = payslipsOn(can, state) && sheet ? { rows: new Map((slips.data?.rows ?? []).map((r) => [r.employee_id, r])), loaded: !!slips.data, version: sheet.payroll.version } : undefined
  const shown = sheet ? (state === 'approved' ? filterLines(sheet.lines, payoutFilter) : sheet.lines) : []

  return (
    // ponytail: the page is capped at the viewport so the card is the one scroller (both axes) and its sticky head and totals stay in
    // view; 6rem / 7rem = the navbar (4rem, hardcoded, as in AppLayout) + main's vertical padding (2rem, 3rem from sm).
    <div className="flex max-h-[calc(100dvh-6rem)] flex-col sm:max-h-[calc(100dvh-7rem)]">
      <PageHeader title={t('nav.payroll')} description={t('payroll.subtitle')} />
      <Card tabIndex={0} role="region" aria-label={t('nav.payroll')} className={cn('@container isolate min-h-80 overflow-auto', FOCUS)}>
        <div className="w-min min-w-full">
        {/* the blocks above the table stay as wide as the card while it scrolls sideways */}
        <div className="sticky start-0 w-[100cqi]">
        <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:flex-wrap sm:items-end">
          <div className="sm:w-56">
            <SelectField name="group" label={t('attendance.groupLabel')} values={{ group }} set={(_, v) => go(v)} errs={{}} options={[['all', t('attendance.group.all')], ...GROUPS.map((g): [string, string] => [g, t(`attendance.group.${g}`)])]} />
          </div>
          <PeriodArrows period={period} onMove={(s) => go(group, s)} />
          {workSites && <FilterSelect value={site} onChange={pickSite} label={t('attendance.siteFilter')} allLabel={t('attendance.allSites')} options={workSites.map((x): [string, string] => [x.id, localName(x, i18n.language)])} />}
          {payoutOn && state === 'approved' && <PayoutFilter value={payoutFilter} onChange={(v) => { setPayoutFilter(v); setSelected(new Set()) }} />}
          {bulk && write && <BulkDialog key={path} lines={ticked.map((l) => ({ employee: l.employee, payout: l.payout! }))} path={write.path} version={write.version} period={write.period} onDone={() => setSelected(new Set())} />}
        </div>
        {(err ?? periodErr) !== undefined && <div className="border-b p-4"><ErrorBanner err={err ?? periodErr} shown={[]} /></div>}
        {sheet && <PayrollBanner payroll={sheet.payroll} />}
        {sheet && path && <PayrollActions payroll={sheet.payroll} locked={sheet.locked} path={path} />}
        {sheet && sheet.payroll.state === 'open' && <UnsignedWarning unsigned={sheet.unsigned ?? []} />}
        {sheet && path && start && <PayslipActions key={path} group={group} start={start} path={path} payroll={sheet.payroll} />}
        {sheet?.payout && state === 'approved' && <PayoutTotalsCard payout={sheet.payout} />}
        {sheet && !can('payroll.manage') && <ReviewTotals totals={sheet.totals} lines={sheet.lines.filter((l): l is Line => !l.not_in_sheet)} />}
        {sheet && !sheet.locked && <div className="border-b p-4"><Alert tone="warning">{t('payroll.notLocked')}</Alert></div>}
        </div>
        {!sheet ? (
          (err ?? periodErr) === undefined && <TableSkeleton rows={8} />
        ) : !sheet.lines.length ? (
          <EmptyState icon={Users} title={t(site ? 'payroll.emptySite' : 'payroll.empty')} />
        ) : (
          // each cell owns its row line, as the attendance grid: collapsed borders leave a band under a sticky cell. Head and
          // totals sit on `secondary`, which equals `muted` in light mode and stands out from the card in dark mode. Their cells
          // (never the thead, tfoot or tr) are sticky to the card, the only scroller; the table's own wrapper does not scroll.
          // The scroll margin on the body cells keeps a focused cell clear of the sticky head and totals (80 / 48 px: the head
          // wraps to 2-3 lines in the payout layout, 65 px measured) and columns (their widths: the name button's max plus the
          // column's 1 px edge line, 145 / 241 px; the widest net cell, an override with both icons, about 140 px).
          <Table data-tour="payroll-sheet" scroller="overflow-visible" className="border-separate border-spacing-0 [&_td]:border-b [&_th]:border-b [&_th]:tracking-normal [&_th]:normal-case">
            <TableHeader className="bg-secondary [&_th]:sticky [&_th]:top-0 [&_th]:z-20 [&_th]:bg-secondary">
              <TableRow className="hover:bg-transparent">
                <TableHead className={cn(PIN_START, 'z-30! bg-secondary')}>{t('attendance.employee')}</TableHead>
                <TableHead>{t('payroll.flags')}</TableHead>
                {payoutOn && <PayoutHead state={state!} pick={bulk ? { checked: allTicked, toggle: toggleAll } : undefined} />}
                {slip && <TableHead className="min-w-40 whitespace-normal">{t('payroll.payslip.head')}</TableHead>}
                {cols.map((col) => <TableHead key={col.join(':')} className={cn('min-w-24 whitespace-normal', !TEXTS.includes(col[1]) && 'text-end', col[1] === 'net' && cn(PIN_END, 'md:z-30! bg-secondary'))}>{colLabel(t, col)}</TableHead>)}
              </TableRow>
            </TableHeader>
            {/* Keyboard (or script) focus, either direction:
                - the input's onFocus has just swapped its cell to the value to edit, which drops a select-all the browser made
                  (Chromium most likely makes it before the focus handlers); this select() selects that value whole, so typing
                  replaces a stored amount whatever order the browser selects in;
                - the control's cell (its padding holds the focus ring; a message under an input can be wider than the input) is
                  brought inside its scroll margin, clear of the sticky head, totals and pinned columns, which the browser's own focus
                  scroll does not do for a control already inside the box. Instant, so it cannot race that scroll.
                A mouse or touch press focuses within its own mousedown, so `pressed` lasts that long: the caret goes where HR pressed,
                and the table does not move under the pointer. */}
            <TableBody className="[&_td]:scroll-mt-20 [&_td]:scroll-mb-12 [&_td]:scroll-ms-36.25 sm:[&_td]:scroll-ms-60.25 md:[&_td]:scroll-me-40" onMouseDown={() => { pressed.current = true; setTimeout(() => { pressed.current = false }) }}
              onFocus={(e) => {
                if (pressed.current) return
                if (e.target instanceof HTMLInputElement) e.target.select()
                e.target.closest('td')?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
              }}>
              {shown.map((line) => line.not_in_sheet ? (
                <SyntheticRow key={`${path}|${line.employee.id}`} line={line} cols={cols.length} state={state!} write={write!} pick={bulk ? null : undefined} payslip={!!slip} />
              ) : (
                <LineRow key={`${path}|${line.employee.id}`} line={line} cols={cols} group={group} path={path!} editable={editable} payoutState={payoutOn ? state : undefined} write={write} slip={slip} pick={bulk ? (pickable(line) ? { checked: selected.has(line.employee.id), toggle: () => toggle(line.employee.id) } : null) : undefined}
                  onOpen={() => setPanel(line.employee)} onOverride={(component) => setOverriding({ id: line.employee.id, component })} />
              ))}
            </TableBody>
            <tfoot className="bg-secondary font-semibold [&_td]:sticky [&_td]:bottom-0 [&_td]:z-20 [&_td]:border-t [&_td]:bg-secondary">
              <tr>
                <TableCell className={cn(PIN_START, 'z-30! bg-secondary')}>{t('payroll.total')}</TableCell>
                <TableCell />
                {payoutOn && <PayoutTotalCells totals={sheet.payout!} state={state!} pick={bulk} />}
                {slip && <TableCell />}
                {cols.map(([kind, key]) => <TableCell key={`${kind}:${key}`} className={cn('text-end', key === 'net' && cn(PIN_END, 'md:z-30! bg-secondary'))}>{kind === 'component' && money(sheet.totals[key])}</TableCell>)}
              </tr>
            </tfoot>
          </Table>
        )}
        {sheet && sheet.lines.length > 0 && !shown.length && <p data-testid="payout-no-match" className="sticky start-0 w-[100cqi] p-4 text-sm text-muted-foreground">{t('payroll.payout.noMatch')}</p>}
        </div>
      </Card>
      {panel && path && <DaysPanel employee={panel} path={path} onClose={() => setPanel(undefined)} />}
      {overriding && overridden && path && <OverrideDialog line={overridden} component={overriding.component} path={path} onClose={() => setOverriding(undefined)} />}
    </div>
  )
}

/**
 * One employee's line. HR's typed values stay on the row until it is written: the row saves when the focus leaves it, from any of its
 * controls (so opening the panel or a dialog, or a group, period or nav change, saves first), or on Enter. A deduction and its reason
 * thus go in one `PUT …/entry` (PUT semantics: every field of the type, from the entry the typing started on, with that entry's
 * version, so a refetch meanwhile cannot turn the write into an overwrite). A 409 drops the typing and reloads. A refusal that
 * arrives once the row is gone is a toast naming the employee; closing the tab with typing on a row asks first.
 */
function LineRow({ line, cols, group, path, editable, payoutState, write, slip, pick, onOpen, onOverride }: { line: Line; cols: Col[]; group: string; path: string; editable: boolean; payoutState?: string; write?: PayoutWrite; slip?: { rows: Map<string | null, PdfExport>; loaded: boolean; version: number | null }; pick?: { checked: boolean; toggle: () => void } | null; onOpen: () => void; onOverride: (component: string) => void }) {
  const { t, i18n } = useTranslation()
  const qc = useQueryClient()
  const save = useSave()
  const money = useMoney()
  const ids = useId()
  const name = localName(line.employee, i18n.language)
  const [edit, setEdit] = useState<{ base: Entry; drafts: Record<string, string> }>()
  const [errs, setErrs] = useState<Errs>({})
  const [busy, setBusy] = useState(false)
  const [focused, setFocused] = useState<string>()
  const flight = useRef(false)
  const alive = useRef(true)
  const row = useRef<HTMLTableRowElement>(null)
  useEffect(() => {
    alive.current = true
    return () => { alive.current = false }
  }, [])
  const dirty = !!edit
  useEffect(() => {
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty])
  const fields = [...FIELDS[group], 'note']
  const value = (f: string) => edit?.drafts[f] ?? asText(f, (edit?.base ?? line.entry)[f])
  const typed = (f: string) => !!edit && f in edit.drafts
  /** What a cell shows: an untouched amount reads like the computed cells (the stored decimal string, formatted); focused or typed, the value to edit. */
  const display = (f: string) => {
    const stored = (edit?.base ?? line.entry)[f]
    return stored != null && f !== focused && !typed(f) && !COUNTS.includes(f) && !TEXTS.includes(f) ? money(String(stored)) : value(f)
  }
  const change = (f: string, v: string) => setEdit((e) => ({ base: e?.base ?? line.entry, drafts: { ...e?.drafts, [f]: TEXTS.includes(f) ? v : asciiDigits(v) } }))
  const unsavedId = `${ids}-unsaved`

  async function commit() {
    if (!edit || flight.current) return
    if (Object.entries(edit.drafts).every(([f, v]) => v === asText(f, edit.base[f]))) {
      // typed back to what it was: nothing to send, and a refusal of the typing goes with it
      setEdit(undefined)
      setErrs({})
      return
    }
    flight.current = true
    setBusy(true)
    let done = false
    try {
      await save(`${path}/employees/${line.employee.id}/entry`, { method: 'PUT', body: { version: edit.base.version, ...Object.fromEntries(fields.map((f) => [f, toBody(f, value(f))])) } })
      toast.success(t('common.saved'))
      done = true
    } catch (e) {
      const message = e instanceof ApiError && e.details.length ? e.details.map((d) => d.message).join(' ') : e instanceof Error ? e.message : String(e)
      if (e instanceof ApiError && e.status === 409) {
        toast.error(t('payroll.conflict', { name }))
        done = true
      } else if (e instanceof ApiError && e.status === 423) {
        // closed meanwhile: drop the typing; the refetch below brings the frozen sheet
        toast.error(t('errors.payroll_period_closed'))
        done = true
      } else if (alive.current && e instanceof ApiError && e.details.some((d) => d.field && fields.includes(d.field))) {
        flushSync(() => setErrs(toErrs(e)))
        // the first refused field may sit under a pinned column or past the edge: when HR is still on this row (or on no control),
        // it takes the focus, which brings it into view and reads its message; a control HR has moved to (another row, the panel,
        // a dialog) keeps the focus, and the refusal is also a toast
        const at = document.activeElement
        if (at === document.body || row.current?.contains(at)) row.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
        else toast.error(t('payroll.notSaved', { name, message }))
      }
      // the row is gone (another group or period, another page) or no cell of it is named: the refusal as a toast, naming the employee
      else toast.error(t('payroll.notSaved', { name, message }))
    } finally {
      // useSave has started the refetch; the typing stays on screen until it lands, so the row never flashes the old values
      await qc.invalidateQueries({ queryKey: queryKey(path) }, { cancelRefetch: false })
      if (done) {
        setEdit(undefined)
        setErrs({})
      }
      flight.current = false
      setBusy(false)
    }
  }

  function cell(col: Col) {
    const [kind, key] = col
    const label = t('payroll.cellLabel', { label: colLabel(t, col), name })
    const text = TEXTS.includes(key)
    // the employee's fixed insurance deduction comes from their pay: a computed cell HR overrides with a reason, not an input
    const fixed = key === 'insurance_employee' && (line.insurance_fixed || line.components[key].override)
    if (kind === 'field' || (FIELDS[group].includes(key) && !fixed)) {
      if (!editable) {
        const shown = kind === 'component' ? money(line.components[key].final) : asText(key, line.entry[key])
        return <TableCell key={key} className={cn(text ? 'max-w-48 truncate' : 'text-end')} title={text ? shown : undefined}>{shown}</TableCell>
      }
      const errId = `${ids}-${key}`
      return (
        <TableCell key={key} className="px-1.5 py-1.5 first:ps-1.5 last:pe-1.5">
          <Input aria-label={label} value={display(key)} readOnly={busy} dir={text ? 'auto' : 'ltr'} inputMode={text ? undefined : COUNTS.includes(key) ? 'numeric' : 'decimal'} maxLength={text ? 500 : undefined}
            aria-invalid={!!errs[key] || undefined} aria-describedby={[errs[key] && errId, typed(key) && unsavedId].filter(Boolean).join(' ') || undefined}
            className={cn(text ? 'w-44' : 'w-28 text-end', typed(key) && 'border-primary')}
            // the cell swaps to the value to edit inside the event, so the table body's select(), which runs next, selects that value
            onChange={(e) => change(key, e.target.value)} onFocus={() => flushSync(() => setFocused(key))} onBlur={() => setFocused(undefined)} onKeyDown={(e) => e.key === 'Enter' && void commit()} />
          {errs[key] && <p id={errId} className="mt-1 max-w-44 text-xs whitespace-normal text-destructive">{errs[key]}</p>}
        </TableCell>
      )
    }
    const a = line.components[key]
    const o = a.override
    const shown = money(a.final)
    // the override's reason: the title on hover, the accessible name for screen readers; a click shows it in full (the dialog or the side panel)
    const note = o && [t('payroll.overridden', { reason: o.reason }), ...(o.inputs_changed ? [t('payroll.inputsChanged')] : [])].join(' — ')
    const look = cn('inline-flex min-h-tap items-center gap-1 rounded-md px-1.5', o && 'bg-info-bg text-info ring-1 ring-info-border', key === 'net' && 'font-semibold', a.final.startsWith('-') && 'text-destructive')
    const body = (
      <>
        {o && <PenLine aria-hidden className="size-3.5 shrink-0" />}
        {o?.inputs_changed && <TriangleAlert aria-hidden className="size-3.5 shrink-0 text-warning" />}
        {shown}
      </>
    )
    return (
      <TableCell key={key} className={cn('px-2 py-1 text-end', key === 'net' && cn(PIN_END, 'bg-card group-hover:bg-muted'))}>
        {editable || o ? (
          <button type="button" className={cn(FOCUS, look, 'hover:bg-muted')} title={note || undefined} aria-label={`${label}: ${shown}${note ? ` — ${note}` : ''}`}
            onClick={() => (editable ? onOverride(key) : onOpen())}>
            {body}
          </button>
        ) : (
          <span className={look}>{body}</span>
        )}
        {key === 'advances' && (
          <Link to={advancesTab(line.employee.id)} title={t('advances.payrollLink', { name })} aria-label={t('advances.payrollLink', { name })} className={cn(FOCUS, 'inline-flex min-h-tap min-w-tap items-center justify-center rounded-md text-muted-foreground hover:bg-muted')}>
            <ExternalLink aria-hidden className="size-3.5" />
          </Link>
        )}
      </TableCell>
    )
  }

  return (
    // the row's own focus-out: leaving it from an input or a button (the panel, a cell's dialog) saves it first
    <TableRow ref={row} className="group hover:bg-muted" onBlur={(e) => !e.currentTarget.contains(e.relatedTarget as Node | null) && void commit()}>
      <TableCell className={cn(PIN_START, 'bg-card p-0 group-hover:bg-muted first:ps-0')}>
        <button type="button" title={name} aria-label={t('payroll.openDays', { name })} onClick={onOpen}
          className={cn(FOCUS, 'flex min-h-tap w-full max-w-36 items-center gap-2 px-3 text-start sm:max-w-60')}>
          <span className="text-muted-foreground">{line.employee.code}</span>
          <bdi className="truncate font-medium text-primary underline-offset-4 hover:underline">{name}</bdi>
          {/* typed and not saved yet: an icon, not only the cells' border colour; the typed cells are described by its text */}
          {dirty && (
            <span id={unsavedId} title={t('payroll.unsaved')} className="shrink-0 text-primary">
              <CircleDot aria-hidden className="size-3.5" />
              <span className="sr-only">{t('payroll.unsaved')}</span>
            </span>
          )}
        </button>
      </TableCell>
      <TableCell className="min-w-32 whitespace-normal"><Flags flags={line.flags} /></TableCell>
      {payoutState && write && <PayoutCells line={line} state={payoutState} write={write} pick={pick} />}
      {slip && <TableCell className="min-w-40 whitespace-normal">{slip.loaded && <PayslipRowAction employeeId={line.employee.id} row={slip.rows.get(line.employee.id)} path={path} version={slip.version} />}</TableCell>}
      {cols.map(cell)}
    </TableRow>
  )
}

/** A payment kept for an employee the sheet no longer lists: name and payout cells only, no days panel, no entry, no override. */
function SyntheticRow({ line, cols, state, write, pick, payslip }: { line: Synthetic; cols: number; state: string; write: PayoutWrite; pick?: null; payslip: boolean }) {
  const { t, i18n } = useTranslation()
  const name = localName(line.employee, i18n.language)
  return (
    <TableRow className="group hover:bg-muted">
      <TableCell className={cn(PIN_START, 'bg-card group-hover:bg-muted')}>
        <span title={name} className="flex max-w-36 items-center gap-2 sm:max-w-60">
          <span className="text-muted-foreground">{line.employee.code}</span>
          <bdi className="truncate font-medium">{name}</bdi>
        </span>
      </TableCell>
      <TableCell className="min-w-32 whitespace-normal"><StatusBadge variant="warning" dot={false} label={t('payroll.payout.notInSheet')} /></TableCell>
      <PayoutCells line={line} state={state} write={write} pick={pick} />
      {payslip && <TableCell />}
      <TableCell colSpan={cols} />
    </TableRow>
  )
}

/** HR's override of one computed component (amount and reason), or, on an overridden one, its revert (reason): one live override per component. */
function OverrideDialog({ line, component, path, onClose }: { line: Line; component: string; path: string; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const send = useSave()
  const money = useMoney()
  const a = line.components[component]
  const o = a.override
  const names = { label: t(`payroll.component.${component}`), name: localName(line.employee, i18n.language) }
  const base = `${path}/employees/${line.employee.id}/overrides`
  return (
    <FormDialog open onOpenChange={(v) => !v && onClose()} title={t(o ? 'payroll.override.revertTitle' : 'payroll.override.title', names)} description={t(o ? 'payroll.override.revertBody' : 'payroll.override.body')}
      init={{ amount: '', reason: '' }} shown={['amount', 'reason']} footer={o ? 'payroll.override.revert' : 'payroll.override.save'}
      validate={(f) => ({ ...(!o && !f.amount.trim() && { amount: t('payroll.override.amountRequired') }), ...(!f.reason.trim() && { reason: t(o ? 'payroll.override.revertReasonRequired' : 'payroll.override.reasonRequired') }) })}
      submit={async (f) => {
        try {
          return await (o ? send(`${base}/${o.id}`, { method: 'DELETE', body: { reason: f.reason } }) : send(base, { body: { component, amount: f.amount, reason: f.reason } }))
        } catch (e) {
          if (staleToast(e, t, [423])) return false as const // closed meanwhile: a toast, and the sheet reloads frozen
          throw e
        }
      }}
      onDone={(r) => r !== false && toast.success(t('common.saved'))}>
      {({ values, set, errs }) => (
        <>
          <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            <dt className="text-muted-foreground">{t('payroll.override.computed')}</dt>
            <dd>{money(a.computed)}</dd>
            {o && (
              <>
                <dt className="text-muted-foreground">{t('payroll.override.current')}</dt>
                <dd>{money(o.amount)}</dd>
                <dt className="text-muted-foreground">{t('payroll.override.reasonWas')}</dt>
                <dd className="break-words">{o.reason}</dd>
              </>
            )}
          </dl>
          {o?.inputs_changed && <Alert tone="warning">{t('payroll.inputsChanged')}</Alert>}
          {!o && <TextField name="amount" label={t('payroll.override.amount')} inputMode="decimal" dir="ltr" values={values} set={set} errs={errs} />}
          <Field name="reason" label={t('payroll.override.reason')} errs={errs}>
            {(p) => <Textarea {...p} required maxLength={500} value={values.reason} onChange={(e) => set('reason', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

/** One employee's line opened beside the sheet: its flags, its overrides with their reasons, and every day of the period with what it earned. */
function DaysPanel({ employee, path, onClose }: { employee: Row; path: string; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const money = useMoney()
  const { can } = useAuth()
  const lang = i18n.language
  const { data: line, err } = useApi<Line & { days: Day[] }>(`${path}/employees/${employee.id}`)
  const { data: sites = [] } = useApi<Row[]>(SITES)
  const daysId = useId()
  const overridesId = useId()
  const place = (d: Day) => {
    if (d.state === 'leave') return t(`attendance.leaveName.${d.leave_code}`, { defaultValue: d.leave_code ?? '—' })
    if (d.state !== 'work' && d.state !== 'open') return t(`attendance.state.${d.state === 'not_employed' ? 'notEmployed' : d.state}`)
    const s = sites.find((x) => x.id === d.site_id)
    return s ? localName(s, lang) : '—'
  }
  const overrides = line ? Object.entries(line.components).filter(([, a]) => a.override) : []
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()}>
      <SheetContent side="right" aria-describedby={undefined}>
        <SheetHeader>
          <SheetTitle>{t('payroll.daysOf', { name: localName(employee, lang) })}</SheetTitle>
          {can('hr_forms.generate.all') && can('hr_forms.view.all') && can('payroll.view') && <AttendancePrint path={path} employeeId={String(employee.id)} name={localName(employee, lang)} />}
        </SheetHeader>
        <div className="grid flex-1 content-start gap-4 overflow-y-auto overscroll-contain p-5">
          <ErrorBanner err={err} shown={[]} />
          {!line ? (
            !err && <TableSkeleton rows={6} />
          ) : (
            <>
              {line.flags.length > 0 && <Flags flags={line.flags} />}
              {overrides.length > 0 && (
                <section aria-labelledby={overridesId} className="grid gap-2">
                  <h3 id={overridesId} className="text-sm font-semibold">{t('payroll.overrides')}</h3>
                  <ul className="grid gap-2 text-sm">
                    {overrides.map(([c, a]) => (
                      <li key={c} className="rounded-lg border border-info-border bg-info-bg p-3">
                        <p className="font-medium">{t(`payroll.component.${c}`)}: {money(a.final)} <span className="text-muted-foreground">({t('payroll.override.computed')}: {money(a.computed)})</span></p>
                        <p className="break-words">{t('payroll.overridden', { reason: a.override!.reason })}</p>
                        {a.override!.inputs_changed && <p className="text-warning">{t('payroll.inputsChanged')}</p>}
                      </li>
                    ))}
                  </ul>
                </section>
              )}
              <h3 id={daysId} className="text-sm font-semibold">{t('payroll.days')}</h3>
              <ul aria-labelledby={daysId} className="divide-y rounded-lg border text-sm">
                {line.days.map((d) => {
                  const parts = Object.entries(d.parts).filter(([, v]) => !/^-?0(\.0*)?$/.test(v)) // string test: money never goes through a float
                  const flags = d.flags.filter((f) => f !== 'missing') // the day's state already says it
                  return (
                    <li key={d.date} className="grid gap-1 px-3 py-2">
                      <div className="flex flex-wrap items-center gap-x-3">
                        <bdi dir="ltr" className="font-medium">{d.date}</bdi>
                        <span className="text-muted-foreground">{t(`weekdayShort.${weekdayOf(d.date)}`)}</span>
                        <span className="min-w-0 flex-1 truncate">{place(d)}</span>
                        <span title={t('payroll.dayCost')}><span className="sr-only">{t('payroll.dayCost')} </span>{money(d.day_cost)}</span>
                      </div>
                      {(parts.length > 0 || flags.length > 0) && (
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                          {parts.map(([c, v]) => <span key={c}>{t(`payroll.component.${c}`)} <span className="text-foreground">{money(v)}</span></span>)}
                          {flags.length > 0 && <Flags flags={flags} />}
                        </div>
                      )}
                    </li>
                  )
                })}
              </ul>
            </>
          )}
        </div>
      </SheetContent>
    </Sheet>
  )
}
