import { Clock, FileText, PenLine } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { ErrorBanner, isHhmm, TimeInput } from '@/components/form'
import { canUsePdf, PdfPanel, type PdfType } from '@/components/PdfPanel'
import { SignaturePad } from '@/components/signature-pad'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input, Textarea } from '@/components/ui/input'
import { useAuth } from '@/lib/auth'
import { useSave } from '@/lib/query'

/** A time permission as the API returns it (`in_time`/`out_time` are the permitted window). */
export type LatePermission = { id: string; status: 'pending' | 'approved' | 'refused'; date?: string; in_time: string | null; out_time: string | null; minutes: number | null; version: number; employee_signed?: boolean }

/** The two one-day time permissions: late (إذن تأخير) and early leave (إذن انصراف, owner 2026-12-05). */
export type PermissionKind = 'late' | 'early'

export const PERMISSION_KINDS = {
  late: { path: '/attendance/late-permissions', text: 'latePermission', pdf: 'late_permission', pdfTitle: 'hrForms.latePermission' },
  early: { path: '/attendance/early-leave-permissions', text: 'earlyLeavePermission', pdf: 'early_leave_permission', pdfTitle: 'hrForms.earlyLeavePermission', letter: { pdf: 'early_leave_letter', pdfTitle: 'hrForms.earlyLeaveLetter' } },
} as const

const hhmm = (t: string | null) => (t ?? '').slice(0, 5)

/** «إذن تأخير · 09:00–10:30 · قيد المراجعة» */
export function LatePermissionLabel({ p, kind = 'late' }: { p: LatePermission; kind?: PermissionKind }) {
  const { t } = useTranslation()
  return (
    <span className="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-1 text-xs">
      <Clock aria-hidden className="size-3.5" />
      {t(`attendanceRequests.type.${kind}`)} · <bdi dir="ltr">{hhmm(p.in_time)}–{hhmm(p.out_time)}</bdi> · {t(`attendanceRequests.status.${p.status}`)}
      {p.employee_signed && <> · {t('earlyLeavePermission.signed')}</>}
    </span>
  )
}

/**
 * Asks for (site manager) or records (HR) a time permission: the window and a reason. A late one: the day's lateness counts only
 * after the window's end (owner, 2026-12-04). An early-leave one: the early-departure minutes from its start are not deducted
 * (owner, 2026-12-05). `date` fixed: the site day's; else HR picks it. HR's is approved at once; the site manager's waits for HR.
 * `signable`: the employee may sign it here, optional (an early-leave one, owner 2026-12-06).
 */
export function LatePermissionDialog({ kind = 'late', open, onOpenChange, employeeId, name, date, siteId, defaultFrom, defaultTo = '', signable = false, onDone }: {
  kind?: PermissionKind; open: boolean; onOpenChange: (open: boolean) => void; employeeId: string; name: string; date?: string; siteId?: string; defaultFrom: string; defaultTo?: string; signable?: boolean; onDone: () => void
}) {
  const { t } = useTranslation()
  const k = PERMISSION_KINDS[kind]
  const save = useSave()
  const [day, setDay] = useState(date ?? '')
  const [from, setFrom] = useState(defaultFrom)
  const [to, setTo] = useState(defaultTo)
  const [reason, setReason] = useState('')
  const [signature, setSignature] = useState<string | null>(null)
  // a 12-hour time with no AM/PM chosen yet (TimeInput): wait for the choice
  const [unclear, setUnclear] = useState({ from: false, to: false })
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<unknown>()
  const ready = !!day && isHhmm(from) && isHhmm(to) && to > from && !unclear.from && !unclear.to
  const submit = async () => {
    setBusy(true)
    setErr(undefined)
    try {
      await save(k.path, { body: { employee_id: employeeId, date: day, from, to, reason: reason.trim() || null, ...(siteId && { site_id: siteId }), ...(signable && signature && { signature }) } }, ['/attendance', '/payroll'])
      onDone()
      onOpenChange(false)
    } catch (e) {
      setErr(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog open={open} onOpenChange={(o) => { if (!busy) onOpenChange(o) }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(`${k.text}.title`)}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi>{date && <> · <bdi>{date}</bdi></>}</DialogDescription>
        </DialogHeader>
        <DialogBody className="grid gap-3">
          <ErrorBanner err={err} shown={[]} />
          {!date && (
            <label className="grid gap-1 text-sm">
              {t('attendanceRequests.date')}
              <Input type="date" value={day} disabled={busy} onChange={(e) => setDay(e.target.value)} />
            </label>
          )}
          <div className="grid grid-cols-2 gap-2">
            <div className="grid gap-1 text-sm">
              <span aria-hidden>{t('latePermission.from')}</span>
              <TimeInput label={t('latePermission.from')} aria-label={t('latePermission.from')} value={from} disabled={busy} onChange={(v, needsPeriod) => { setFrom(v); setUnclear((u) => ({ ...u, from: needsPeriod })) }} quietHint />
            </div>
            <div className="grid gap-1 text-sm">
              <span aria-hidden>{t('latePermission.to')}</span>
              <TimeInput label={t('latePermission.to')} aria-label={t('latePermission.to')} value={to} disabled={busy} onChange={(v, needsPeriod) => { setTo(v); setUnclear((u) => ({ ...u, to: needsPeriod })) }} quietHint />
            </div>
          </div>
          {isHhmm(from) && isHhmm(to) && to <= from && <p className="text-[13px] text-warning">{t('latePermission.toAfterFrom')}</p>}
          <label className="grid gap-1 text-sm">
            {t('latePermission.reason')}
            <Textarea maxLength={500} rows={2} value={reason} disabled={busy} onChange={(e) => setReason(e.target.value)} />
          </label>
          {signable && <SignaturePad label={t('earlyLeavePermission.signature')} disabled={busy} onChange={setSignature} />}
          <p className="text-[13px] text-muted-foreground">{t(`${k.text}.effect`)}</p>
        </DialogBody>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={() => onOpenChange(false)}>{t('attendanceRequests.back')}</Button>
          <Button type="button" disabled={busy || !ready} onClick={() => void submit()}>{t('latePermission.submit')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/**
 * «إضافة توقيع»: the employee's signature on an early-leave permission asked for without one, while it is not refused (owner,
 * 2026-12-06). A copy already printed keeps no signature: «إنشاء نسخة جديدة» prints it.
 */
export function AddSignatureButton({ p, name, onDone }: { p: LatePermission; name: string; onDone: () => void }) {
  const { t } = useTranslation()
  const save = useSave()
  const [open, setOpen] = useState(false)
  const [signature, setSignature] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<unknown>()
  if (p.status === 'refused' || p.employee_signed) return null
  const submit = async () => {
    setBusy(true)
    setErr(undefined)
    try {
      await save(`${PERMISSION_KINDS.early.path}/${p.id}/signature`, { method: 'PUT', body: { version: p.version, signature } }, ['/attendance'])
      onDone()
      setOpen(false)
    } catch (e) {
      setErr(e)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog open={open} onOpenChange={(o) => { if (!busy) { setOpen(o); setSignature(null); setErr(undefined) } }}>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" className="min-h-tap"><PenLine aria-hidden />{t('earlyLeavePermission.addSignature')}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('earlyLeavePermission.addSignature')}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi>{p.date && <> · <bdi>{p.date}</bdi></>}</DialogDescription>
        </DialogHeader>
        <DialogBody className="grid gap-3">
          <ErrorBanner err={err} shown={[]} />
          <SignaturePad label={t('earlyLeavePermission.employeeSignature')} disabled={busy} onChange={setSignature} />
          <p className="text-[13px] text-muted-foreground">{t('earlyLeavePermission.newCopy')}</p>
        </DialogBody>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={() => setOpen(false)}>{t('attendanceRequests.back')}</Button>
          <Button type="button" disabled={busy || !signature} onClick={() => void submit()}>{t('earlyLeavePermission.saveSignature')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** Takes a permission back: the site manager their pending one, HR a pending or approved one. */
export function useWithdrawLatePermission(kind: PermissionKind = 'late') {
  const save = useSave()
  return (p: LatePermission) => save(`${PERMISSION_KINDS[kind].path}/${p.id}`, { method: 'DELETE', body: { version: p.version } }, ['/attendance', '/payroll'])
}

/**
 * «نموذج إذن التأخير» / «نموذج إذن الانصراف»: the company's letter for a permission not refused, in a dialog with its PDF panel (owner,
 * 2026-12-04, 3أ). The early-leave permission has a second paper, «طلب انصراف باكراً» (owner 2026-12-09), with its own button.
 */
export function LatePermissionPdfButton({ p, name, kind = 'late' }: { p: LatePermission; name: string; kind?: PermissionKind }) {
  const k: { pdf: PdfType; pdfTitle: string; letter?: { pdf: PdfType; pdfTitle: string } } = PERMISSION_KINDS[kind]
  if (p.status === 'refused') return null
  return (
    <>
      <PaperButton p={p} name={name} pdf={k.pdf} title={k.pdfTitle} />
      {k.letter && <PaperButton p={p} name={name} pdf={k.letter.pdf} title={k.letter.pdfTitle} />}
    </>
  )
}

function PaperButton({ p, name, pdf, title }: { p: LatePermission; name: string; pdf: PdfType; title: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  if (!canUsePdf(can, 'view', pdf)) return null
  const k = { pdf, pdfTitle: title }
  return (
    <Dialog>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" className="min-h-tap"><FileText aria-hidden />{t(k.pdfTitle)}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(k.pdfTitle)}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi></DialogDescription>
        </DialogHeader>
        <DialogBody><PdfPanel type={k.pdf} subject={p.id} /></DialogBody>
      </DialogContent>
    </Dialog>
  )
}

/**
 * One kind's permission on a site-day row: its chip, its PDF, «سحب الإذن» while pending, and the button that asks for one. Asked
 * for any day of an open period, one of a kind a day; a refused one may be asked again (owner, 2026-12-04 and 2026-12-05).
 */
export function SiteDayPermission({ kind, permit, open, employeeId, name, date, siteId, defaultFrom, defaultTo, onChanged }: {
  kind: PermissionKind; permit: LatePermission | null | undefined; open: boolean; employeeId: string; name: string; date: string; siteId: string; defaultFrom: string; defaultTo?: string; onChanged: () => void
}) {
  const { t } = useTranslation()
  const k = PERMISSION_KINDS[kind]
  const [asking, setAsking] = useState(false)
  const [err, setErr] = useState<unknown>()
  const withdraw = useWithdrawLatePermission(kind)
  const takeBack = async () => {
    if (!permit) return
    setErr(undefined)
    try {
      await withdraw(permit)
      onChanged()
    } catch (e) {
      setErr(e)
    }
  }
  return (
    <>
      {permit && <LatePermissionLabel p={permit} kind={kind} />}
      {permit && <LatePermissionPdfButton p={permit} name={name} kind={kind} />}
      {permit && kind === 'early' && <AddSignatureButton p={permit} name={name} onDone={onChanged} />}
      {permit?.status === 'pending' && open && <Button type="button" variant="ghost" className="min-h-tap" onClick={() => void takeBack()}>{t('latePermission.withdraw')}</Button>}
      {open && (!permit || permit.status === 'refused') && (
        <Button type="button" variant="outline" className="min-h-tap" aria-label={t(`${k.text}.askFor`, { name })} onClick={() => setAsking(true)}>{t(`${k.text}.ask`)}</Button>
      )}
      {asking && (
        <LatePermissionDialog kind={kind} open onOpenChange={setAsking} employeeId={employeeId} name={name} date={date} siteId={siteId} defaultFrom={defaultFrom} defaultTo={defaultTo} signable={kind === 'early'} onDone={onChanged} />
      )}
      {err !== undefined && <div className="basis-full"><ErrorBanner err={err} shown={[]} /></div>}
    </>
  )
}
