import { FilePlus, ScrollText } from 'lucide-react'
import { useEffect, useRef, useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, useLocation, useNavigationType, useSearchParams } from 'react-router-dom'
import { DataList } from '@/components/common/DataList'
import { FilterSelect, SearchInput } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, Field, localName, selectCls, useCairoTime, useMoney, type Row } from '@/components/form'
import { NoPayBadge, PDF_TYPES, PdfPanel, PdfRowActions, StageBadge, STATUS, ViewAsBadge, type PdfExport, type PdfType } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { useDebounced } from '@/hooks/useDebounced'
import { apiBlob } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { useApi, useList, useSave } from '@/lib/query'
import { drawSignature, loadSignatureFonts, SIGNATURE_HEIGHT, SIGNATURE_STYLES, SIGNATURE_WIDTH, signaturePng, type SignatureStyle } from '@/lib/typed-signature'
import { cn, FOCUS } from '@/lib/utils'
import { EmployeeCombobox, RequestDialog } from './leave-dialogs'

const exportsPath = '/hr-form-exports'
const signaturePath = '/me/hr-signature'
const PAGE = 20
const KEYS = ['type', 'stage', 'status', 'awaiting_approval', 'q', 'page'] as const
type Filters = Record<(typeof KEYS)[number], string>
// The table's cells keep one line; these may wrap between words, never inside one, so the row's buttons keep their room.
const WRAP = 'whitespace-normal wrap-normal'
type Signature = { signature: { version: number; created_at: string } | null }

/** `/hr-forms`: every issued form the caller may read, newest first (the server's order). The filters live in the URL, so Back from an employee keeps the list. */
export function IssuedFormsPage() {
  // A link or Back/forward to this page starts it again from the URL; the page's own writes replace the entry and keep it.
  const { key } = useLocation()
  const own = useNavigationType() === 'REPLACE'
  const [entry, setEntry] = useState(key)
  if (!own && key !== entry) setEntry(key)
  return <IssuedForms key={entry} />
}

function IssuedForms() {
  const { t, i18n } = useTranslation()
  const date = useCairoTime({ dateStyle: 'long' })
  const time = useCairoTime({ timeStyle: 'short' })
  const [params, setParams] = useSearchParams()
  // The controls and the request read this state and the URL follows it: the router writes the URL in a transition (a control
  // bound to it lags) and builds each write from the last render's params (two writes in one tick keep only the second).
  const [filters, setFilters] = useState(() => Object.fromEntries(KEYS.map((k) => [k, params.get(k) ?? ''])) as Filters)
  const url = new URLSearchParams(Object.entries(filters).filter(([, v]) => v)).toString()
  useEffect(() => {
    if (url !== params.toString()) setParams(url, { replace: true })
  }, [url, params, setParams])
  const set = (patch: Partial<Filters>) => setFilters((f) => ({ ...f, ...patch }))
  const filter = (patch: Partial<Filters>) => set({ ...patch, page: '' })
  const { q, page: pageParam, ...chosen } = filters
  const search = useDebounced(q, 250)
  const page = Number(pageParam) || 1
  const qs = new URLSearchParams(Object.entries({ page: String(page), per_page: String(PAGE), ...chosen, q: search }).filter(([, v]) => v))
  const { can } = useAuth()
  const [issuing, setIssuing] = useState(false)
  const { rows, total, err, loading, reload } = useList(`${exportsPath}?${qs}`)
  const polling = rows.some((r) => r.status === 'pending')
  useEffect(() => {
    if (!polling) return
    const timer = window.setInterval(reload, 3000)
    return () => window.clearInterval(timer)
  }, [polling, reload])

  return (
    <div className="space-y-6">
      <PageHeader title={t('hrForms.issued')} {...(can('hr_forms.generate.all') && { action: { label: t('hrForms.issue'), icon: FilePlus, onClick: () => setIssuing(true) } })} />
      {issuing && <IssueFormDialog close={() => setIssuing(false)} />}
      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center gap-3 border-b p-4">
          <SearchInput value={q} onChange={(v) => filter({ q: v })} placeholder={t('hrForms.search')} maxLength={100} className="sm:w-full sm:max-w-md" />
          <FilterSelect value={chosen.type} onChange={(v) => filter({ type: v })} label={t('hrForms.form')} allLabel={t('hrForms.allForms')} options={(Object.keys(PDF_TYPES) as PdfType[]).map((k) => [k, t(PDF_TYPES[k].title)])} />
          <FilterSelect value={chosen.stage} onChange={(v) => filter({ stage: v })} label={t('hrForms.stage')} allLabel={t('hrForms.allStages')} options={['unsigned', 'signed'].map((s) => [s, t(`hrForms.${s}`)])} />
          <FilterSelect value={chosen.status} onChange={(v) => filter({ status: v })} label={t('common.status')} allLabel={t('hrForms.allStatuses')} options={Object.keys(STATUS).map((s) => [s, t(`hrForms.${s}`)])} />
          <label className="flex min-h-tap items-center gap-3 text-sm font-medium">
            <input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} checked={!!chosen.awaiting_approval} onChange={(e) => filter({ awaiting_approval: e.target.checked ? '1' : '' })} />
            {t('hrForms.awaitingMine')}
          </label>
          {(q || Object.values(chosen).some(Boolean)) && (
            <Button variant="ghost" size="sm" onClick={() => filter({ q: '', type: '', stage: '', status: '', awaiting_approval: '' })} className="lg:ms-auto">
              {t('common.clearFilters')}
            </Button>
          )}
        </div>
        <DataList<PdfExport>
          label={t('hrForms.issued')}
          rows={rows as PdfExport[]}
          rowKey={(r) => r.id}
          loading={loading}
          error={err}
          empty={{ icon: ScrollText, title: t('hrForms.none') }}
          page={{ page, pageSize: PAGE, total, onPageChange: (p) => set({ page: p > 1 ? String(p) : '' }) }}
          title={{ header: t('hrForms.serialNumber'), cell: (r) => t('hrForms.serial', { serial: r.serial_number }) }}
          fields={[
            // its badges wrap too, so they never set the column's width (the English table scrolled sideways from 640 to 767 px)
            { header: t('hrForms.form'), cell: (r) => <span className={cn('inline-flex flex-wrap items-center gap-2 text-balance [&>*]:whitespace-normal', WRAP)}>{t(PDF_TYPES[r.type].title)}<NoPayBadge row={r} /><ViewAsBadge row={r} /></span> },
            {
              header: t('employee.employee'),
              cell: (r) => r.employee ? (
                <span className="inline-flex flex-wrap items-center gap-x-2">
                  <Link to={`/employees/${r.employee.id}`} className={cn('inline-flex min-h-tap items-center rounded font-medium text-primary hover:underline', WRAP, FOCUS)}>{localName(r.employee, i18n.language)}</Link>
                  <bdi dir="ltr" className="font-mono text-xs text-muted-foreground">{r.employee.code}</bdi>
                </span>
              ) : '—',
            },
            // the table shows the stage and the issue time from 1280 px only (with the stage at 1024 a long English row
            // scrolls), so a narrower table keeps room for the buttons; cards show both
            { header: t('hrForms.stage'), tableFrom: 'xl', cell: (r) => <StageBadge row={r} /> },
            // between words, and only from 640 to 767 px, where the English table had no room for it on one line
            { header: t('common.status'), cell: (r) => <StatusBadge variant={STATUS[r.status]} label={t(`hrForms.${r.status}`)} className="wrap-normal sm:max-md:whitespace-normal" /> },
            // the date and the time may sit on two lines, but neither splits (an AM/PM mark alone on a line misreads)
            { header: t('hrForms.issuedAt'), tableFrom: 'xl', cell: (r) => <span className={WRAP}><span className="whitespace-nowrap">{date(r.created_at)}</span> <span className="whitespace-nowrap">{time(r.created_at)}</span></span> },
            // a field, not the actions slot: on a phone card the buttons need the full width. One line from 1440 px, where the
            // widest English row still fits; narrower, they wrap rather than push the table sideways. From 640 to 767 px the
            // table has no room for their icons (the labels stay); cards keep them.
            { header: t('common.actions'), cell: (r) => (r.actions.length ? <PdfRowActions row={r} onChanged={reload} className="min-[1440px]:flex-nowrap sm:max-md:[&_svg]:hidden" /> : '—') },
          ]}
        />
      </Card>
    </div>
  )
}

// the mobile-line receipt, the warning and the offboarding forms are issued from the employee's tabs, where their subject is picked
const OUTSIDE: PdfType[] = ['payslip', 'attendance_sheet', 'mobile_line_receipt', 'warning', 'resignation_letter', 'clearance', 'end_of_service_bonus', 'job_offer_letter']
type Kind = Exclude<PdfType, 'payslip' | 'attendance_sheet' | 'mobile_line_receipt' | 'warning' | 'resignation_letter' | 'clearance' | 'end_of_service_bonus' | 'job_offer_letter'>

/** Issues one of the four HR forms: the form, the employee, and (leave, advance, overtime) one of that employee's recorded requests. */
function IssueFormDialog({ close }: { close: () => void }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const [type, setType] = useState('')
  const [employee, setEmployee] = useState('')
  const [archived, setArchived] = useState(false)
  const [request, setRequest] = useState('')
  const kinds = (Object.keys(PDF_TYPES) as PdfType[]).filter((k): k is Kind => !OUTSIDE.includes(k) && (k === 'experience_certificate' || (k === 'leave_request' ? can('leave.view.all') : can('attendance_request.decide'))))
  const needsRequest = !!type && type !== 'experience_certificate'
  const subject = needsRequest ? request : employee
  const pick = (patch: { type?: string; employee?: string; archived?: boolean }) => {
    if (patch.type !== undefined) setType(patch.type)
    if (patch.archived !== undefined) setArchived(patch.archived)
    setEmployee(patch.employee ?? '')
    setRequest('')
  }
  return (
    <Dialog open onOpenChange={(open) => { if (!open) close() }}>
      <DialogContent aria-describedby={undefined}>
        <DialogHeader><DialogTitle>{t('hrForms.issue')}</DialogTitle></DialogHeader>
        <DialogBody className="grid gap-4">
          <Field name="type" label={t('hrForms.form')} errs={{}}>
            {(p) => (
              <select {...p} className={selectCls} value={type} onChange={(e) => pick({ type: e.target.value, archived: false })}>
                <option value="" />
                {kinds.map((k) => <option key={k} value={k}>{t(PDF_TYPES[k].title)}</option>)}
              </select>
            )}
          </Field>
          {type && (
            <EmployeeCombobox key={`${type}:${archived}`} name="employee" label={t('employee.employee')} values={{ employee }} set={(_, v) => pick({ employee: String(v) })} errs={{}} archived={archived} />
          )}
          {type === 'experience_certificate' && (
            <label className="flex min-h-tap items-center gap-3 text-sm font-medium">
              <input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} checked={archived} onChange={(e) => pick({ archived: e.target.checked })} />
              {t('hrForms.issueArchived')}
            </label>
          )}
          {needsRequest && employee && <RequestPicker key={`${type}:${employee}`} type={type as Kind} employee={employee} value={request} onChange={setRequest} />}
          {subject && <PdfPanel key={`${type}:${subject}`} type={type as PdfType} subject={subject} />}
        </DialogBody>
      </DialogContent>
    </Dialog>
  )
}

// ponytail: the newest 100 requests of one employee, enough for a year's worth; add paging when someone has more.
function RequestPicker({ type, employee, value, onChange }: { type: Kind; employee: string; value: string; onChange: (id: string) => void }) {
  const { t } = useTranslation()
  const money = useMoney()
  const leave = type === 'leave_request'
  const { can } = useAuth()
  const [creating, setCreating] = useState(false)
  // Leave has its own create dialog. Advance and overtime are created only by saving a day (no create endpoint); HR does that in the employee's Attendance tab (attendance.edit, held by HR and the Developer).
  const create = leave
    ? can('leave.request') && (
      <>
        <Button type="button" variant="outline" size="sm" onClick={() => setCreating(true)}>{t('hrForms.newRequest')}</Button>
        {creating && <RequestDialog open onOpenChange={setCreating} employee={{ id: employee }} onCreated={onChange} />}
      </>
    )
    : can('attendance.edit') && <Link to={`/employees/${employee}?tab=attendance`} className={cn('inline-flex min-h-tap items-center rounded text-sm font-medium text-primary hover:underline', FOCUS)}>{t('hrForms.recordOnSiteDay')}</Link>
  // the same requests the leave and attendance-request pages open a form for: every status
  const query = new URLSearchParams({ employee_id: employee, per_page: '100', ...(!leave && { type: type === 'advance_request' ? 'advance' : type === 'late_permission' ? 'late' : type === 'early_leave_permission' || type === 'early_leave_letter' ? 'early' : 'overtime', status: 'all' }) })
  const { rows, err, loading } = useList(`${leave ? '/leave/requests' : '/attendance/requests'}?${query}`)
  const dates = (s: string) => `\u2066${s}\u2069`
  const label = (r: Row) => leave
    ? `${t(`attendance.leaveName.${r.kind}`)} · ${dates(r.from_date)} – ${dates(r.to_date)} · ${t('leave.request.days', { count: r.days })} · ${t(`leave.status.${r.status}`)}`
    : `${dates(r.date)} · ${type === 'advance_request' ? money(r.amount) : type === 'late_permission' || type === 'early_leave_permission' || type === 'early_leave_letter' ? `${dates(`${String(r.in_time).slice(0, 5)}–${String(r.out_time).slice(0, 5)}`)}` : t('attendanceRequests.minutes', { count: r.minutes ?? 0 })} · ${t(type === 'advance_request' && r.status === 'approved' ? 'attendanceRequests.paid' : `attendanceRequests.status.${r.status}`)}`
  return (
    <>
      <ErrorBanner err={err} shown={[]} />
      {!err && !loading && !rows.length && <p className="text-sm text-muted-foreground">{t('hrForms.noRequests')}</p>}
      {!err && !loading && !rows.length && create}
      {!err && !!rows.length && (
        <Field name="request" label={t('hrForms.issueFor')} errs={{}}>
          {(p) => (
            <select {...p} className={selectCls} value={value} onChange={(e) => onChange(e.target.value)}>
              <option value="" />
              {rows.map((r) => <option key={r.id} value={r.id}>{label(r)}</option>)}
            </select>
          )}
        </Field>
      )}
      {!!rows.length && create}
    </>
  )
}

/** One style of the typed name: the canvas shown is the picture that is stored. */
function StyleChoice({ name, style, checked, disabled, onPick }: { name: string; style: SignatureStyle; checked: boolean; disabled: boolean; onPick: () => void }) {
  const { t } = useTranslation()
  const label = t(`hrForms.signatureStyle.${style}`)
  const canvas = useRef<HTMLCanvasElement>(null)
  useEffect(() => { if (canvas.current) drawSignature(canvas.current, name, style) }, [name, style])
  return (
    <label className={cn('grid cursor-pointer gap-2 rounded-md border p-3 text-sm font-medium has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring', checked && 'border-primary ring-1 ring-primary')}>
      <canvas ref={canvas} data-style={style} width={SIGNATURE_WIDTH} height={SIGNATURE_HEIGHT} aria-hidden className="h-auto w-full rounded bg-white" />
      <span className="flex items-center gap-2">
        <input type="radio" name="signature-style" value={style} className="size-4 accent-primary" checked={checked} disabled={disabled} onChange={onPick} />
        {label}
      </span>
    </label>
  )
}

export function SignaturePage() {
  const { t } = useTranslation()
  const { me } = useAuth()
  const { data, err } = useApi<Signature>(me?.view_as ? null : signaturePath)
  const save = useSave()
  const when = useCairoTime({ dateStyle: 'medium', timeStyle: 'short' })
  const [error, setError] = useState<Error>()
  const [busy, setBusy] = useState(false)
  const [image, setImage] = useState('')
  const [typed, setTyped] = useState('')
  const [style, setStyle] = useState<SignatureStyle | null>(null)
  const [fonts, setFonts] = useState(false)
  const styles = useRef<HTMLFieldSetElement>(null)
  const name = typed.trim().replace(/\s+/g, ' ')
  const current = data?.signature
  const version = current?.version
  useEffect(() => {
    if (!version || me?.view_as) return
    let active = true
    let url = ''
    void apiBlob(`${signaturePath}/file`).then((blob) => {
      if (!active) return
      url = URL.createObjectURL(blob)
      setImage(url)
    }).catch((err: Error) => { if (active) setError(err) })
    return () => { active = false; if (url) URL.revokeObjectURL(url) }
  }, [version, me?.view_as])

  useEffect(() => {
    if (me?.view_as) return
    let active = true
    loadSignatureFonts().then(() => { if (active) setFonts(true) }, () => { if (active) setError(new Error(t('hrForms.signatureFontsFailed'))) })
    return () => { active = false }
  }, [me?.view_as, t])

  // The picture of the chosen style goes up as a PNG file (owner, 2026-12-23: a typed name instead of a drawing or an upload).
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const canvas = styles.current?.querySelector<HTMLCanvasElement>(`canvas[data-style="${style}"]`)
    if (!canvas) return
    setBusy(true)
    setError(undefined)
    try {
      const png = await signaturePng(canvas)
      if (!png) throw new Error(t('hrForms.signatureEmpty'))
      const body = new FormData()
      body.append('file', png, 'signature.png')
      await save(signaturePath, { body })
      setTyped('')
      setStyle(null)
    } catch (err) {
      setError(err as Error)
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="space-y-4">
      <PageHeader title={t('hrForms.signature')} description={t('hrForms.signatureHint')} />
      {me?.view_as ? <p>{t('hrForms.viewAsBlocked')}</p> : (
        <>
          <ErrorBanner shown={[]} err={error ?? err} />
          <Card className="space-y-3 p-4">
            <h2 className="font-semibold">{t('hrForms.currentSignature')}</h2>
            {current && image ? (
              <>
                <img src={image} alt={t('hrForms.currentSignature')} className="h-28 max-w-full rounded border bg-white p-2 object-contain" />
                <p className="text-sm text-muted-foreground">{t('hrForms.signatureVersion', { version: current.version, date: when(current.created_at) })}</p>
              </>
            ) : <p className="text-sm text-muted-foreground">{current ? '…' : t('hrForms.noSignature')}</p>}
          </Card>
          <Card className="p-4">
            <form onSubmit={(e) => void submit(e)} className="space-y-4">
              <Field name="signature-name" label={t('hrForms.signatureName')} errs={{}}>
                {(p) => <Input {...p} dir="auto" autoComplete="off" maxLength={60} className="sm:max-w-md" value={typed} disabled={busy} onChange={(e) => setTyped(e.target.value)} />}
              </Field>
              {name && fonts ? (
                <fieldset ref={styles} className="space-y-3">
                  <legend className="mb-3 text-sm font-medium">{t('hrForms.signatureStyles')}</legend>
                  <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {SIGNATURE_STYLES.map((k) => <StyleChoice key={k} name={name} style={k} checked={style === k} disabled={busy} onPick={() => setStyle(k)} />)}
                  </div>
                </fieldset>
              ) : <p className="text-sm text-muted-foreground">{t('hrForms.signatureNameHint')}</p>}
              <Button disabled={busy || !name || !fonts || !style}>{t('hrForms.saveSignature')}</Button>
            </form>
          </Card>
          <p className="text-[13px] text-muted-foreground">{t('hrForms.signatureReplaceNote')}</p>
        </>
      )}
    </section>
  )
}
