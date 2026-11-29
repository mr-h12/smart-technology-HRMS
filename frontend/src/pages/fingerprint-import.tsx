import { FileSearch, Save, Upload } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/common/Alert'
import { DataList } from '@/components/common/DataList'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, Field, localName, ltrDates } from '@/components/form'
import { Badge, type BadgeVariant } from '@/components/ui/badge'
import { Button, buttonVariants } from '@/components/ui/button'
import { Card, CardHeader, CardTitle } from '@/components/ui/card'
import { api, ApiError } from '@/lib/api'
import type { FingerprintConfirmResult, FingerprintDay, FingerprintDayStatus, FingerprintPreview, FingerprintReplacement } from '@/lib/fingerprint-import'
import { useSave } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'
import { errorKey, STEP } from './attendance-import'

const MAX_BYTES = 5 * 1024 * 1024 // the server's own limit (max:5120 KB)
const MAX_ROWS = 5000 // FingerprintImport::MAX_ROWS, for the too_many_rows message
const STATUS: Record<FingerprintDayStatus, BadgeVariant> = {
  new: 'success', refresh: 'info', unchanged: 'neutral', conflict: 'warning', leave: 'warning', locked: 'danger', not_office: 'neutral',
}
const STATUSES = Object.keys(STATUS) as FingerprintDayStatus[]
export const dayKey = (d: { employee: { id: string }; date: string } | { employee_id: string; date: string }) => `${'employee' in d ? d.employee.id : d.employee_id}|${d.date}`
const time = (v: string | null) => (v ? <bdi dir="ltr">{v}</bdi> : '—')
const tickable = (d: FingerprintDay) => d.status === 'conflict' || d.status === 'leave'

/**
 * The fingerprint device's Excel export for office staff (FP-5): pick the file, preview every office day it would write (nothing
 * is saved), tick the HR-typed and leave days it should replace, then confirm, which sends the same File and the ticks.
 */
export function FingerprintImportTab() {
  const { t, i18n } = useTranslation()
  const save = useSave()
  const [file, setFile] = useState<File>()
  const [bad, setBad] = useState(false)
  const [preview, setPreview] = useState<FingerprintPreview>()
  const [ticked, setTicked] = useState<Set<string>>(new Set())
  const [result, setResult] = useState<FingerprintConfirmResult>()
  const [err, setErr] = useState<unknown>()
  const [busy, setBusy] = useState(false)

  function run<T>(work: () => Promise<T>, done: (r: T) => void) {
    setBusy(true)
    setErr(undefined)
    work()
      .then(done, setErr)
      .finally(() => setBusy(false))
  }
  // a new file clears the preview, the ticks and the result, so confirm only ever sends the file that was previewed
  function pick(f: File | undefined) {
    const ok = !!f && f.size <= MAX_BYTES && f.name.toLowerCase().endsWith('.xlsx')
    setFile(ok ? f : undefined)
    setBad(!!f && !ok)
    setPreview(undefined)
    setTicked(new Set())
    setResult(undefined)
    setErr(undefined)
  }
  const check = () => {
    const body = new FormData()
    body.set('file', file!)
    run(() => api<FingerprintPreview>('/attendance/fingerprint-import/preview', { method: 'POST', body }), (p) => { setPreview(p); setTicked(new Set()); setResult(undefined) })
  }
  const confirm = () => {
    const body = new FormData()
    body.set('file', file!)
    const replace: FingerprintReplacement[] = (preview?.days ?? []).filter((d) => tickable(d) && ticked.has(dayKey(d)) && d.existing)
      .map((d) => ({ employee_id: d.employee.id, date: d.date, version: d.existing!.version }))
    replace.forEach((r, i) => {
      body.set(`replace[${i}][employee_id]`, r.employee_id)
      body.set(`replace[${i}][date]`, r.date)
      body.set(`replace[${i}][version]`, String(r.version))
    })
    run(() => save<FingerprintConfirmResult>('/attendance/fingerprint-import/confirm', { body }), (r) => { setResult(r); setPreview(undefined); setTicked(new Set()) })
  }
  const toggle = (d: FingerprintDay, on: boolean) => setTicked((s) => {
    const next = new Set(s)
    if (on) next.add(dayKey(d))
    else next.delete(dayKey(d))
    return next
  })
  // a whole-file refusal (not_fingerprint_file, unreadable_file, too_many_rows) follows the UI language
  const fileErr = err instanceof ApiError && i18n.exists(errorKey(err.code)) ? new Error(t(errorKey(err.code), { max: MAX_ROWS })) : err
  const names = Object.fromEntries((preview?.days ?? []).map((d) => [d.employee.id, d.employee]))

  return (
    <div className="space-y-4">
      <Card className="grid gap-4 p-5">
        <CardTitle>{t('attendance.fingerprint.fileTitle')}</CardTitle>
        <p className="text-sm text-muted-foreground">{t('attendance.fingerprint.desc')}</p>
        <ol role="list" className="grid gap-4">
          <li className="flex items-start gap-3">
            <span aria-hidden className={STEP}>1</span>
            <div className="min-w-0 flex-1">
              <Field name="fingerprint-file" label={t('attendance.fingerprint.file')} errs={bad ? { 'fingerprint-file': t('attendance.fingerprint.badFile') } : {}}>
                {(p) => (
                  <div className="flex min-w-0 items-center gap-3">
                    <input {...p} type="file" accept=".xlsx" className="peer sr-only" disabled={busy} onChange={(e) => pick(e.target.files?.[0])} />
                    <label htmlFor={p.id} aria-hidden className={cn(buttonVariants({ variant: 'outline' }), 'cursor-pointer peer-focus-visible:outline-2 peer-focus-visible:outline-solid peer-focus-visible:outline-offset-2 peer-focus-visible:outline-ring peer-disabled:pointer-events-none peer-disabled:opacity-50 peer-aria-invalid:border-destructive')}>
                      <Upload aria-hidden /> {t('attendance.import.choose')}
                    </label>
                    <span className="min-w-0 text-sm break-all text-muted-foreground">{file?.name ?? t('attendance.import.noFile')}</span>
                  </div>
                )}
              </Field>
            </div>
          </li>
          <li className="flex items-center gap-3">
            <span aria-hidden className={STEP}>2</span>
            <Button type="button" variant={preview ? 'outline' : 'default'} disabled={busy || !file} onClick={check}>
              <FileSearch aria-hidden /> {t('attendance.import.preview')}
            </Button>
          </li>
        </ol>
        <ErrorBanner err={fileErr} shown={[]} />
        {preview && (
          <div className="grid gap-3 border-t pt-4">
            {preview.from && preview.to && <p className="font-medium">{ltrDates(t('attendance.fingerprint.range', { from: preview.from, to: preview.to }))}</p>}
            <p className="text-sm">{t('attendance.fingerprint.summary', preview.summary)}</p>
            <ul role="list" className="flex flex-wrap gap-2" aria-label={t('attendance.fingerprint.statusCounts')}>
              {STATUSES.filter((s) => preview.summary[s] > 0).map((s) => (
                <li key={s}><StatusBadge variant={STATUS[s]} label={`${t(`attendance.fingerprint.status.${s}`)} ${preview.summary[s]}`} /></li>
              ))}
            </ul>
            {preview.days.length === 0 ? (
              <p className="text-sm text-muted-foreground">{t('attendance.fingerprint.nothing')}</p>
            ) : (
              <div className="grid gap-3 sm:flex sm:flex-wrap sm:items-center">
                <div className="grid flex-1 gap-1">
                  <p className="text-sm text-muted-foreground">{t('attendance.import.notSaved')}</p>
                  {(preview.summary.conflict > 0 || preview.summary.leave > 0) && <p className="text-sm text-muted-foreground">{t('attendance.fingerprint.tickHint')}</p>}
                </div>
                <Button type="button" disabled={busy} onClick={confirm}>
                  <Save aria-hidden /> {t('attendance.import.confirm')}
                </Button>
              </div>
            )}
          </div>
        )}
        {result && (
          <Alert tone={result.errors.length ? 'warning' : 'success'}>
            <p className="font-medium">{t('attendance.fingerprint.done', result)}</p>
          </Alert>
        )}
      </Card>
      {!!preview?.unmatched.length && <Unmatched preview={preview} />}
      {!!preview?.errors.length && <FileErrors preview={preview} />}
      {!!preview?.days.length && <Days days={preview.days} ticked={ticked} onTick={toggle} />}
      {!!result?.errors.length && <DayErrors result={result} names={names} />}
    </div>
  )
}

// ponytail: every row renders on one page; the client's month is about 450 days, pass DataList a page if files grow past that
/** The days table, shared with the device link's waiting list; a conflict or leave day takes a tick labelled by `tick`. */
export function Days({ days, ticked, onTick, title: titleKey = 'attendance.fingerprint.days', tick = 'replace' }: { days: FingerprintDay[]; ticked: Set<string>; onTick: (d: FingerprintDay, on: boolean) => void; title?: string; tick?: 'replace' | 'choose' }) {
  const { t, i18n } = useTranslation()
  const title = t(titleKey)
  const who = (d: FingerprintDay) => localName(d.employee, i18n.language)
  return (
    <Card className="overflow-hidden">
      <CardHeader className="border-b">
        <CardTitle>{title}</CardTitle>
      </CardHeader>
      <DataList
        label={title}
        rows={days}
        rowKey={dayKey}
        title={{
          header: t('attendance.employee'),
          cell: (d) => (
            <span className="inline-flex items-center gap-2 whitespace-normal">
              <span className="text-muted-foreground">{d.employee.code}</span>
              <bdi>{who(d)}</bdi>
            </span>
          ),
        }}
        fields={[
          { header: t('attendance.import.date'), cell: (d) => ltrDates(d.date) },
          { header: t('attendance.fingerprint.in'), cell: (d) => time(d.in_time) },
          { header: t('attendance.fingerprint.out'), cell: (d) => time(d.out_time) },
          { header: t('attendance.fingerprint.punches'), cell: (d) => d.punch_count, numeric: true, tableFrom: 'lg' },
          { header: t('attendance.fingerprint.late'), cell: (d) => d.late_minutes ?? '—', numeric: true },
          {
            header: t('attendance.fingerprint.flags'),
            cell: (d) => d.flags.length ? (
              <span className="flex flex-wrap gap-1">{d.flags.map((f) => <Badge key={f} variant="warning">{t(`attendance.fingerprint.flag.${f}`)}</Badge>)}</span>
            ) : '—',
          },
          {
            header: t('attendance.fingerprint.stored'),
            tableFrom: 'md',
            cell: (d) => d.existing ? (
              <span className="whitespace-normal text-muted-foreground">
                {d.existing.leave_code ? t(`attendance.leaveName.${d.existing.leave_code}`) : <>{time(d.existing.in_time)} – {time(d.existing.out_time)}</>}
                {' · '}{t(`attendance.source.${d.existing.source}`)}
              </span>
            ) : '—',
          },
        ]}
        status={{ header: t('attendance.fingerprint.statusHeader'), cell: (d) => <StatusBadge variant={STATUS[d.status]} label={t(`attendance.fingerprint.status.${d.status}`)} /> }}
        actions={(d) => tickable(d) ? (
          <label className="inline-flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              className={cn(FOCUS, 'size-4 accent-primary')}
              checked={ticked.has(dayKey(d))}
              onChange={(e) => onTick(d, e.target.checked)}
              aria-label={t(tick === 'replace' ? 'attendance.fingerprint.replaceFor' : 'attendance.fingerprint.chooseFor', { name: who(d), date: d.date })}
            />
            <span aria-hidden>{t(`attendance.fingerprint.${tick}`)}</span>
          </label>
        ) : null}
      />
    </Card>
  )
}

function Unmatched({ preview }: { preview: FingerprintPreview }) {
  const { t } = useTranslation()
  const title = t('attendance.fingerprint.unmatched')
  return (
    <Card className="overflow-hidden">
      <CardHeader className="border-b">
        <CardTitle>{title}</CardTitle>
        <p className="text-sm text-muted-foreground">{t('attendance.fingerprint.unmatchedHint')}</p>
      </CardHeader>
      <DataList
        label={title}
        rows={preview.unmatched}
        rowKey={(u) => u.device_name}
        title={{ header: t('attendance.fingerprint.deviceName'), cell: (u) => <bdi dir="ltr">{u.device_name}</bdi> }}
        fields={[
          { header: t('attendance.fingerprint.deviceIds'), cell: (u) => <bdi dir="ltr">{u.device_user_ids.join(', ')}</bdi> },
          { header: t('attendance.fingerprint.dayCount'), cell: (u) => u.days, numeric: true },
        ]}
      />
    </Card>
  )
}

function FileErrors({ preview }: { preview: FingerprintPreview }) {
  const { t } = useTranslation()
  const title = t('attendance.import.errors')
  return (
    <Card className="overflow-hidden">
      <CardHeader className="border-b">
        <CardTitle className="text-destructive">{title}</CardTitle>
      </CardHeader>
      <DataList
        label={title}
        rows={preview.errors}
        rowKey={(e) => `${e.sheet}|${e.row}`}
        title={{ header: t('attendance.fingerprint.where'), cell: (e) => <bdi>{t('attendance.fingerprint.sheetRow', { sheet: e.sheet, row: e.row })}</bdi> }}
        fields={[{ header: t('attendance.import.message'), cell: (e) => <bdi className="whitespace-normal text-destructive">{t(`attendance.fingerprint.rowError.${e.code}`, { defaultValue: e.message })}</bdi> }]}
      />
    </Card>
  )
}

function DayErrors({ result, names }: { result: FingerprintConfirmResult; names: Record<string, FingerprintDay['employee']> }) {
  const { t, i18n } = useTranslation()
  const title = t('attendance.fingerprint.notSaved')
  return (
    <Card className="overflow-hidden">
      <CardHeader className="border-b">
        <CardTitle className="text-destructive">{title}</CardTitle>
      </CardHeader>
      <DataList
        label={title}
        rows={result.errors}
        rowKey={dayKey}
        title={{ header: t('attendance.employee'), cell: (e) => <bdi>{names[e.employee_id] ? localName(names[e.employee_id], i18n.language) : e.employee_id}</bdi> }}
        fields={[
          { header: t('attendance.import.date'), cell: (e) => ltrDates(e.date) },
          { header: t('attendance.import.message'), cell: (e) => <bdi className="whitespace-normal text-destructive">{t(errorKey(e.code), { defaultValue: e.message })}</bdi> },
        ]}
      />
    </Card>
  )
}
