import { useEffect, useId, useRef, useState } from 'react'
import { Download, Search, Upload } from 'lucide-react'
import { Trans, useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { downloadFile, PdfPanel } from '@/components/PdfPanel'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, Dates, ErrorBanner, Field, type FormApi, FormDialog, localName, ltrDates, type Row, SelectField, TextField, useCairoTime } from '@/components/form'
import type { BadgeVariant } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input, Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { useDebounced } from '@/hooks/useDebounced'
import { useAuth } from '@/lib/auth'
import { useApi, useList, useSave } from '@/lib/query'
import { cn } from '@/lib/utils'
import { kindLabel, type LeaveRequest } from './leave'

export const STATUS: Record<string, BadgeVariant> = { pending: 'warning', escalated: 'info', approved: 'success', refused: 'danger', cancelled: 'neutral' }

const KINDS = ['annual', 'casual', 'sick', 'unpaid'] as const

/** `GET /leave/requests/preview`: the server's count and split; the dialog shows these numbers and computes none. */
// a site manager's preview has the days only: the balance, what remains and the unpaid split are HR's (owner, 2026-11-19)
// `converted`: an annual request on short notice files as casual (leave decision 2026-12-09)
type Preview = { days: number; kind: string; converted: boolean; unpaid?: number; remaining_after?: number | null }

/** The medical document a sick request takes: a PDF or a picture (the server checks the type and the 10 MB limit). */
export const DOC_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp'

const toastErr = (e: unknown) => toast.error(e instanceof Error ? e.message : String(e))

const FIELDS = ['employee_id', 'kind', 'from_date', 'to_date', 'note']

/** Filing a leave request. `employee` fixes and hides the employee (the employee page); without it one field searches the employees in reach. */
export function RequestDialog({ open, onOpenChange, employee, onCreated }: Required<Controlled> & { employee?: Row; onCreated?: (id: string) => void }) {
  const { t } = useTranslation()
  const send = useSave()
  // a sick request's medical document, uploaded right after the request is filed
  const [doc, setDoc] = useState<File>()
  const submit = async (f: Row) => {
    const body = { employee_id: f.employee_id, kind: f.kind, from_date: f.from_date, to_date: f.to_date, note: f.note.trim() || null }
    const keys = ['/leave/requests', `/employees/${f.employee_id}/leave`]
    const r = await send('/leave/requests', { body }, keys)
    if (doc && f.kind === 'sick') {
      const form = new FormData()
      form.append('file', doc)
      form.append('version', String(r.version))
      // the request is filed either way: a failed upload is said, and the file can be added from the request
      await send(`/leave/requests/${r.id}/document`, { body: form }, keys).catch((e: unknown) => toast.error(t('leave.document.failed', { error: e instanceof Error ? e.message : String(e) })))
    }
    return r
  }
  return (
    <FormDialog
      title={t('leave.request.title')}
      open={open}
      onOpenChange={onOpenChange}
      init={{ employee_id: employee?.id ?? '', kind: 'annual', from_date: '', to_date: '', note: '' }}
      submit={submit}
      onDone={(r) => { setDoc(undefined); toast.success(t('leave.request.sent')); onCreated?.(r.id) }}
      shown={FIELDS}
      footer="leave.request.submit"
      clearErrOnEdit
    >
      {(f) => (
        <>
          {!employee && <EmployeeCombobox name="employee_id" label={t('employee.employee')} {...f} />}
          <SelectField name="kind" label={t('leave.request.kind')} options={KINDS.map((k) => [k, t(`attendance.leaveName.${k}`)])} {...f} />
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField name="from_date" label={t('leave.request.from')} type="date" {...f} />
            <TextField name="to_date" label={t('leave.request.to')} type="date" {...f} />
          </div>
          <PreviewLine values={f.values} />
          {f.values.kind === 'sick' && (
            <div className="grid gap-1.5">
              <label htmlFor="leave-doc" className="text-sm font-medium">{t('leave.document.label')}</label>
              <Input id="leave-doc" type="file" accept={DOC_ACCEPT} onChange={(e) => setDoc(e.target.files?.[0])} />
              <p className="text-xs text-muted-foreground">{t('leave.document.hint')}</p>
            </div>
          )}
          <Field name="note" id="note" label={t('leave.request.note')} errs={f.errs}>
            {(props) => <Textarea {...props} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

/** The server's count, balance after and unpaid days (or its refusal) for the values as they are now; nothing while the answer is for older values. */
function PreviewLine({ values: v }: { values: Row }) {
  const { t } = useTranslation()
  const live = v.employee_id && v.kind && v.from_date && v.to_date ? new URLSearchParams({ employee_id: v.employee_id, kind: v.kind, from_date: v.from_date, to_date: v.to_date }).toString() : null
  const query = useDebounced(live, 300)
  const preview = useApi<Preview>(query && `/leave/requests/preview?${query}`)
  if (!live || query !== live) return null
  if (preview.err) return <ErrorBanner err={preview.err} shown={[]} />
  const p = preview.data
  if (!p) return null
  return (
    <>
      {p.converted && <Alert tone="info">{t('leave.request.converted')}</Alert>}
      <p role="status" className="text-sm">
        {t('leave.request.days', { count: p.days })} {t('leave.request.excluded')}
        {/* ltr: in Arabic text a leading minus would otherwise land after the digits */}
        {p.remaining_after != null && <Trans i18nKey="leave.request.after" components={{ n: <bdi dir="ltr">{String(p.remaining_after)}</bdi> }} />}
      </p>
      {!!p.unpaid && <Alert tone="warning">{t('leave.request.unpaid', { count: p.unpaid })}</Alert>}
    </>
  )
}

/**
 * One field over `GET /employees` (the server keeps a site manager to the employees in reach and reads Arabic digits): focusing
 * it opens the list inline under it, typing searches, and a pick sets `name` to the employee's id. A combobox per the WAI-ARIA
 * pattern: the arrow keys move the highlight, Enter picks, and Escape closes the list before the dialog.
 */
export function EmployeeCombobox({ name, label, values, set, errs, archived = false }: FormApi & { name: string; label: string; archived?: boolean }) {
  const { t, i18n } = useTranslation()
  const [text, setText] = useState('')
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(-1)
  const input = useRef<HTMLInputElement>(null)
  const listId = useId()
  const search = useDebounced(text, 250)
  // while a pick is shown the text is its label, not a search
  const [picked, setPicked] = useState<Row>()
  const { rows, loading, err } = useList(`/employees?${new URLSearchParams({ per_page: '20', ...(archived && { archived: 'true' }), ...(search && !picked && { search }) })}`)
  const labelOf = (r: Row) => `${localName(r, i18n.language)} (${r.code})`
  // Radix closes the dialog on an Escape it hears on the document (capture phase); the window hears it first
  useEffect(() => {
    if (!open) return
    const close = (e: KeyboardEvent) => {
      if (e.key !== 'Escape' || e.target !== input.current) return
      e.stopPropagation()
      setOpen(false)
    }
    window.addEventListener('keydown', close, { capture: true })
    return () => window.removeEventListener('keydown', close, { capture: true })
  }, [open])
  const pick = (r: Row) => {
    setPicked(r)
    setText(labelOf(r))
    set(name, r.id)
    setOpen(false)
  }
  const onType = (v: string) => {
    // letters typed after a pick search on their own, not the label they were added to (Backspace and Delete clear a pick in onKeyDown)
    const label = picked && labelOf(picked)
    setText(label && v.startsWith(label) ? v.slice(label.length) : v)
    setPicked(undefined)
    setActive(-1)
    setOpen(true)
    if (values[name]) set(name, '')
  }
  const onKeys = (e: React.KeyboardEvent) => {
    if (picked && (e.key === 'Backspace' || e.key === 'Delete')) {
      // a half-deleted label would search for nothing; deleting from a pick starts the search again
      e.preventDefault()
      onType('')
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault()
      setOpen(true)
      if (rows.length) setActive((i) => (e.key === 'ArrowDown' ? Math.min(i + 1, rows.length - 1) : Math.max(i - 1, 0)))
    } else if (e.key === 'Enter' && open && rows[active]) {
      e.preventDefault()
      pick(rows[active])
    }
  }
  // typing over a pick replaces it
  const openList = (el: HTMLInputElement) => {
    setOpen(true)
    if (picked) el.select()
  }
  const optionId = (i: number) => `${listId}-${i}`
  return (
    <Field name={name} label={label} errs={errs}>
      {(p) => (
        <div className="grid gap-1">
          <div className="relative">
            <Search className="pointer-events-none absolute top-1/2 start-3 size-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              {...p}
              ref={input}
              role="combobox"
              aria-expanded={open}
              aria-controls={listId}
              aria-autocomplete="list"
              aria-activedescendant={open && rows[active] ? optionId(active) : undefined}
              autoComplete="off"
              enterKeyHint="search"
              placeholder={t('leave.search')}
              className="ps-9"
              value={text}
              onChange={(e) => onType(e.target.value)}
              onFocus={(e) => openList(e.currentTarget)}
              onClick={(e) => openList(e.currentTarget)}
              onBlur={() => setOpen(false)}
              onKeyDown={onKeys}
            />
          </div>
          {open && err ? (
            <ErrorBanner err={err} shown={[]} />
          ) : open && (
            <ul id={listId} role="listbox" aria-label={label} className="max-h-64 overflow-y-auto rounded-md border bg-card py-1 text-sm">
              {loading ? (
                <li className="flex min-h-tap items-center px-3 text-muted-foreground">{t('leave.request.loading')}</li>
              ) : rows.length === 0 ? (
                <li className="flex min-h-tap items-center px-3 text-muted-foreground">{t('common.noResults')}</li>
              ) : (
                rows.map((r, i) => (
                  <li
                    key={r.id}
                    id={optionId(i)}
                    role="option"
                    aria-selected={values[name] === r.id}
                    // keeps focus in the field, so the list does not close before the click lands
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => pick(r)}
                    onMouseMove={() => setActive(i)}
                    className={cn('flex min-h-tap cursor-pointer items-center px-3', i === active && 'bg-accent text-accent-foreground', values[name] === r.id && 'font-medium')}
                  >
                    {localName(r, i18n.language)} (<bdi dir="ltr">{r.code}</bdi>)
                  </li>
                ))
              )}
            </ul>
          )}
        </div>
      )}
    </Field>
  )
}

/** `GET /leave/requests/{id}`: the list row, the decision so far, and while pending or escalated the approval the server would make now. */
type Shown = LeaveRequest & {
  /** a sick leave from the decision's go-live day waits for its medical document before it can be approved */
  needs_document: boolean
  decision_reason: string | null
  decided_by: { id: string; name: string } | null
  decided_at: string | null
  approval: { days: number; balance: { remaining: number | null; casual_remaining: number | null } | null; keep: number; unpaid: number; remaining_after: number | null; blocked: string[]; replaced: { date: string; leave_code: string }[] } | null
}
type Action = 'approve' | 'refuse' | 'escalate' | 'cancel'

/** One request by id (a link may point past the loaded list page): its details, and the decisions (cancelling included) the reader may take on it now. */
export function DecideDialog({ id, open, onOpenChange }: { id: string } & Required<Controlled>) {
  const { t } = useTranslation()
  // a decision in flight keeps the dialog open, so its outcome (or its refusal) is seen
  const [busy, setBusy] = useState(false)
  return (
    <Dialog open={open} onOpenChange={(o) => busy || onOpenChange(o)}>
      <DialogContent aria-describedby={undefined}>
        <DialogHeader>
          <DialogTitle>{t('leave.decide.title')}</DialogTitle>
        </DialogHeader>
        <DecideBody id={id} close={() => onOpenChange(false)} busy={busy} setBusy={setBusy} />
      </DialogContent>
    </Dialog>
  )
}

function DecideBody({ id, close, busy, setBusy }: { id: string; close: () => void; busy: boolean; setBusy: (b: boolean) => void }) {
  const { t, i18n } = useTranslation()
  const { me, can } = useAuth()
  const time = useCairoTime()
  const send = useSave()
  const path = `/leave/requests/${id}`
  const { data: r, err: loadErr } = useApi<Shown>(path, { fresh: true })
  const [err, setErr] = useState<unknown>()
  const [asking, setAsking] = useState<Action>()
  // the dates HR ticked to replace: a reload listing other dates leaves the tick off
  const [ticked, setTicked] = useState<string>()
  const docInput = useRef<HTMLInputElement>(null)
  if (!r) return <DialogBody>{loadErr ? <ErrorBanner err={loadErr} shown={[]} /> : <Skeleton className="h-40" />}</DialogBody>

  const a = r.approval
  const actions: Action[] = r.status === 'pending' && can('leave.decide') ? ['escalate', 'refuse', 'approve'] : r.status === 'escalated' && can('leave.decide_escalated') ? ['refuse', 'approve'] : []
  const undecided = r.status === 'pending' || r.status === 'escalated'
  const cancellable = undecided ? (!!me && r.requested_by?.id === me.id) || can('leave.request.all') : r.status === 'approved' && can('leave.decide.all')
  const replaceDates = a?.replaced.map((d) => d.date) ?? []
  const replace = !!replaceDates.length && ticked === replaceDates.join()
  const asks = (['cancel', 'refuse', 'escalate'] as const).filter((x) => (x === 'cancel' ? cancellable : actions.includes(x)))
  // a refusal (409 stale or blocked days) also marks the request stale, so it reloads with the server's current status and blocked dates
  const decide = (action: Action, reason?: string) =>
    send(`${path}/${action}`, { body: { version: r.version, ...(reason && { reason }), ...(action === 'approve' && replace && { replace_dates: replaceDates }) } }, ['/leave', '/attendance', '/hr-form-exports', ...(r.employee ? [`/employees/${r.employee.id}/leave`] : [])])
  // every decision lands here, so a refusal shows in the one banner above the request (the reason form has closed by then)
  const run = async (action: Action, reason?: string) => {
    setBusy(true)
    setErr(undefined)
    try {
      await decide(action, reason)
      toast.success(t(`leave.decide.${action}.done`))
      close()
    } catch (e) {
      setErr(e)
    } finally {
      setBusy(false)
    }
  }
  const kind = t(`attendance.leaveName.${r.kind}`)
  const label = LABELS[r.status] ?? LABELS.decided
  // the requester (a site manager on their own request) or HR (leave.request.all) adds or replaces the medical document while undecided
  const uploadDoc = undecided && r.kind === 'sick' && ((!!me && r.requested_by?.id === me.id) || can('leave.request.all'))
  const upload = (file: File) => {
    const body = new FormData()
    body.append('file', file)
    body.append('version', String(r.version))
    send(`${path}/document`, { body }, ['/leave/requests']).then(() => toast.success(t('leave.document.saved'))).catch(toastErr)
  }

  return (
    <>
      <DialogBody className="grid gap-4">
        <ErrorBanner err={err} shown={[]} />
        <dl data-tour="leave-details" className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
          <Item label={t('employee.employee')}>{r.employee ? <>{localName(r.employee, i18n.language)} (<bdi dir="ltr">{r.employee.code}</bdi>)</> : '—'}</Item>
          <Item label={t('leave.requests.kind')}>{kindLabel(t, r)}</Item>
          <Item label={t('leave.requests.dates')}>{ltrDates(t('leave.requests.range', { from: r.from_date, to: r.to_date }))}</Item>
          <Item label={t('leave.requests.days')}>{a?.days ?? r.days}</Item>
          <Item label={t('leave.decide.requestedBy')}>{r.requested_by?.name ?? '—'}</Item>
          <Item label={t('common.status')}><StatusBadge variant={STATUS[r.status] ?? 'neutral'} label={t(`leave.status.${r.status}`)} /></Item>
          {a?.balance && a.remaining_after !== null && (
            <>
              <Item label={t('leave.decide.before')}><Count n={a.balance.remaining} /></Item>
              {r.kind === 'casual' && <Item label={t('leave.decide.casualBefore')}><Count n={a.balance.casual_remaining} /></Item>}
              <Item label={t('leave.decide.after')}><Count n={a.remaining_after} /></Item>
            </>
          )}
          {r.decided_by && <Item label={t(label.by)}>{r.decided_by.name}</Item>}
          {r.decided_at && <Item label={t(label.at)}>{time(r.decided_at)}</Item>}
          {r.note && <Item label={t('leave.request.note')} wide>{r.note}</Item>}
          {r.decision_reason && <Item label={t(label.reason)} wide>{r.decision_reason}</Item>}
          {(r.document || uploadDoc) && (
            <Item label={t('leave.document.label')} wide>
              <span className="flex flex-wrap items-center gap-2">
                {r.document ? (
                  <Button type="button" variant="ghost" size="sm" onClick={() => void downloadFile(`${path}/document`, r.document?.name ?? 'medical').catch(toastErr)}>
                    <Download aria-hidden />
                    <bdi>{r.document.name}</bdi>
                  </Button>
                ) : (
                  <span className="text-muted-foreground">{t('leave.document.none')}</span>
                )}
                {uploadDoc && (
                  <>
                    <input ref={docInput} type="file" accept={DOC_ACCEPT} className="sr-only" aria-label={t(r.document ? 'leave.document.replace' : 'leave.document.upload')} onChange={(e) => { const f = e.target.files?.[0]; if (f) upload(f); e.target.value = '' }} />
                    <Button type="button" variant="outline" size="sm" disabled={busy} onClick={() => docInput.current?.click()}>
                      <Upload aria-hidden />
                      {t(r.document ? 'leave.document.replace' : 'leave.document.upload')}
                    </Button>
                  </>
                )}
              </span>
            </Item>
          )}
        </dl>
        {r.needs_document && <Alert tone="warning">{t('leave.document.needed')}</Alert>}
        {a && a.unpaid > 0 && (
          <Alert tone="warning">
            <p className="font-semibold">{t('leave.decide.split', { keep: a.keep, kind, unpaid: a.unpaid })}</p>
            <p>{t('leave.decide.short')}</p>
          </Alert>
        )}
        {a && a.remaining_after === null && (r.kind === 'annual' || r.kind === 'casual') && <Alert tone="warning">{t('leave.noHireDate')}</Alert>}
        {!!a?.blocked.length && (
          <Alert tone="danger">
            <p>{t('leave.decide.blocked')}</p>
            <Dates dates={a.blocked} />
          </Alert>
        )}
        {!!replaceDates.length && (
          <Alert tone="warning">
            <p>{t('leave.decide.replaced')}</p>
            <ul className="flex flex-wrap gap-x-4">{a?.replaced.map((d) => <li key={d.date}><bdi dir="ltr">{d.date}</bdi> {t(`attendance.leaveName.${d.leave_code}`)}</li>)}</ul>
          </Alert>
        )}
        {!!replaceDates.length && actions.includes('approve') && (
          <label className="flex min-h-tap items-center gap-3 text-sm font-medium">
            <input type="checkbox" className="size-4" checked={replace} onChange={(e) => setTicked(e.target.checked ? replaceDates.join() : undefined)} />
            {t('leave.decide.replace')}
          </label>
        )}
        {r.employee && <PdfPanel key={r.id} type="leave_request" subject={r.id} />}
      </DialogBody>
      {(!!actions.length || cancellable) && (
        <DialogFooter data-tour="leave-decide">
          {/* cancelling is not a decision: set apart at the start, and red so it is not taken for the dialog's own close */}
          {cancellable && <Button type="button" variant="outline" className="text-destructive hover:text-destructive sm:me-auto" disabled={busy} onClick={() => setAsking('cancel')}>{t('leave.decide.cancel.action')}</Button>}
          {actions.map((action) =>
            action === 'approve' ? (
              <Button key={action} type="button" disabled={busy || r.needs_document || (!!replaceDates.length && !replace)} onClick={() => run('approve')}>{t('leave.decide.approve.action')}</Button>
            ) : (
              <Button key={action} type="button" variant="outline" disabled={busy} onClick={() => setAsking(action)}>{t(`leave.decide.${action}.action`)}</Button>
            ),
          )}
        </DialogFooter>
      )}
      {asks.map((action) => (
        <FormDialog
          key={action}
          title={t(`leave.decide.${action}.title`)}
          description={action === 'cancel' ? t(`leave.decide.cancel.${undecided ? 'withdraw' : 'clear'}`) : undefined}
          open={asking === action}
          onOpenChange={(o) => setAsking(o ? action : undefined)}
          init={{ reason: '' }}
          reloadKey={r.version}
          validate={(f): Record<string, string> => (action === 'refuse' && !f.reason.trim() ? { reason: t('leave.decide.refuse.required') } : {})}
          submit={async (f) => f.reason.trim()}
          onDone={(reason) => run(action, reason)}
          shown={['reason']}
          footer={`leave.decide.${action}.submit`}
          destructive={action !== 'escalate'}
          clearErrOnEdit
        >
          {(f) => (
            <Field name="reason" id={`${action}-reason`} label={t(`leave.decide.${action}.reason`)} errs={f.errs}>
              {(props) => <Textarea {...props} maxLength={1000} value={f.values.reason} onChange={(e) => f.set('reason', e.target.value)} />}
            </Field>
          )}
        </FormDialog>
      ))}
    </>
  )
}

const decided = { by: 'leave.decide.decidedBy', at: 'leave.decide.decidedAt', reason: 'leave.decide.escalationNote' }
/** The decider, date and reason row labels by status; any other status's reason is HR's escalation note. */
const LABELS: Record<string, typeof decided> = {
  decided,
  refused: { ...decided, reason: 'leave.decide.refuse.reason' },
  cancelled: { by: 'leave.decide.cancelledBy', at: 'leave.decide.cancelledAt', reason: 'leave.decide.cancelReason' },
}

function Item({ label, wide, children }: { label: string; wide?: boolean; children: React.ReactNode }) {
  return (
    <div className={cn('min-w-0', wide && 'sm:col-span-2')}>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="font-medium [overflow-wrap:anywhere]">{children}</dd>
    </div>
  )
}

/** ltr: in Arabic text a leading minus would otherwise land after the digits. */
const Count = ({ n }: { n: number | null }) => <bdi dir="ltr" className={cn(n !== null && n < 0 && 'text-destructive')}>{n ?? '—'}</bdi>
