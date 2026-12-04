import { Clock, FileText } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { ErrorBanner, isHhmm, TimeInput } from '@/components/form'
import { canUsePdf, PdfPanel } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Input, Textarea } from '@/components/ui/input'
import { useAuth } from '@/lib/auth'
import { useSave } from '@/lib/query'

/** A late permission as the API returns it (`in_time`/`out_time` are the permitted window). */
export type LatePermission = { id: string; status: 'pending' | 'approved' | 'refused'; date?: string; in_time: string | null; out_time: string | null; minutes: number | null; version: number }

const hhmm = (t: string | null) => (t ?? '').slice(0, 5)

/** «إذن تأخير · 09:00–10:30 · قيد المراجعة» */
export function LatePermissionLabel({ p }: { p: LatePermission }) {
  const { t } = useTranslation()
  return (
    <span className="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-1 text-xs">
      <Clock aria-hidden className="size-3.5" />
      {t('attendanceRequests.type.late')} · <bdi dir="ltr">{hhmm(p.in_time)}–{hhmm(p.out_time)}</bdi> · {t(`attendanceRequests.status.${p.status}`)}
    </span>
  )
}

/**
 * Asks for (site manager) or records (HR) a late permission: the window and a reason. The day's lateness counts only after the
 * window's end (owner, 2026-12-04). `date` fixed: the site day's; else HR picks it. HR's is approved at once; the site manager's
 * waits for HR.
 */
export function LatePermissionDialog({ open, onOpenChange, employeeId, name, date, siteId, defaultFrom, onDone }: {
  open: boolean; onOpenChange: (open: boolean) => void; employeeId: string; name: string; date?: string; siteId?: string; defaultFrom: string; onDone: () => void
}) {
  const { t } = useTranslation()
  const save = useSave()
  const [day, setDay] = useState(date ?? '')
  const [from, setFrom] = useState(defaultFrom)
  const [to, setTo] = useState('')
  const [reason, setReason] = useState('')
  // a 12-hour time with no AM/PM chosen yet (TimeInput): wait for the choice
  const [unclear, setUnclear] = useState({ from: false, to: false })
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<unknown>()
  const ready = !!day && isHhmm(from) && isHhmm(to) && to > from && !unclear.from && !unclear.to
  const submit = async () => {
    setBusy(true)
    setErr(undefined)
    try {
      await save('/attendance/late-permissions', { body: { employee_id: employeeId, date: day, from, to, reason: reason.trim() || null, ...(siteId && { site_id: siteId }) } }, ['/attendance', '/payroll'])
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
          <DialogTitle>{t('latePermission.title')}</DialogTitle>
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
          <p className="text-[13px] text-muted-foreground">{t('latePermission.effect')}</p>
        </DialogBody>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={() => onOpenChange(false)}>{t('attendanceRequests.back')}</Button>
          <Button type="button" disabled={busy || !ready} onClick={() => void submit()}>{t('latePermission.submit')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/** Takes a permission back: the site manager their pending one, HR a pending or approved one. */
export function useWithdrawLatePermission() {
  const save = useSave()
  return (p: LatePermission) => save(`/attendance/late-permissions/${p.id}`, { method: 'DELETE', body: { version: p.version } }, ['/attendance', '/payroll'])
}

/** «نموذج إذن التأخير»: the company's letter for a permission not refused, in a dialog with its PDF panel (owner, 2026-12-04, 3أ). */
export function LatePermissionPdfButton({ p, name }: { p: LatePermission; name: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  if (p.status === 'refused' || !canUsePdf(can, 'view', 'late_permission')) return null
  return (
    <Dialog>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" className="min-h-tap"><FileText aria-hidden />{t('hrForms.latePermission')}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('hrForms.latePermission')}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi></DialogDescription>
        </DialogHeader>
        <DialogBody><PdfPanel type="late_permission" subject={p.id} /></DialogBody>
      </DialogContent>
    </Dialog>
  )
}
