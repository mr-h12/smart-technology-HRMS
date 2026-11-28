import { useQueryClient } from '@tanstack/react-query'
import type { TFunction } from 'i18next'
import { Lock } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { Field, FormDialog, useCairoTime } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/input'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { queryKey, useSave } from '@/lib/query'

type Who = { id: string; name: string }
/** The period's close status, as the payroll API's `payroll` block gives it (PayrollSheet::status). */
export type PayrollStatus = {
  state: 'open' | 'closed' | 'approved'
  version: number | null
  number: number | null
  closed_by: Who | null
  closed_at: string | null
  decided_by: Who | null
  decided_at: string | null
  decision_reason: string | null
  history: { number: number; closed_at: string | null; outcome: string | null; decision_reason: string | null; decided_at: string | null }[]
}

/**
 * What the period's close state means for the reader: closed (awaiting the CEO) and approved are frozen, marked with a lock; an open
 * period shows nothing unless its last cycle was refused, then the CEO's reason until the next close. The page's own notLocked alert is separate.
 */
export function PayrollBanner({ payroll: p }: { payroll: PayrollStatus }) {
  const { t } = useTranslation()
  const time = useCairoTime({ dateStyle: 'medium', timeStyle: 'short' })
  const refused = p.state === 'open' && p.history.at(-1)?.outcome === 'refused'
  if (p.state === 'open' && !refused) return null
  const frozen = p.state !== 'open'
  const [tone, key, who, at] = refused ? (['warning', 'refused', p.decided_by, p.decided_at] as const) : p.state === 'approved' ? (['success', 'approved', p.decided_by, p.decided_at] as const) : (['info', 'closed', p.closed_by, p.closed_at] as const)
  return (
    <div data-testid="payroll-banner" className="border-b p-4">
      <Alert tone={tone} icon={frozen ? Lock : undefined} title={t(refused ? 'payroll.banner.refusedTitle' : `payroll.status.${p.state}`)}>
        <p>{t(`payroll.banner.${key}`, { name: who?.name ?? '—', time: time(at), number: p.number })}</p>
        {refused && <p className="break-words">{t('payroll.banner.reason', { reason: p.decision_reason })}</p>}
        {frozen && <p className="mt-1 text-xs text-muted-foreground">{t('payroll.frozen')}</p>}
      </Alert>
    </div>
  )
}

/**
 * A write refused because the page is stale (409 wrong state or version, 423 closed meanwhile) is a toast, not a form error: useSave has
 * already marked the sheet stale, so it reloads. True when it was one of `statuses` and is handled.
 */
export function staleToast(e: unknown, t: TFunction, statuses: number[]): boolean {
  if (!(e instanceof ApiError) || !statuses.includes(e.status)) return false
  toast.error(t(e.status === 423 ? 'errors.payroll_period_closed' : 'errors.payroll_wrong_state'))
  return true
}

const REASON_MAX = 500

/** One transition: a confirm dialog, or (with `reason`) a dialog asking the required reason. It sends the version read, then replaces the sheet with the envelope the API returns. */
function TransitionButton({ action, path, version, reason = false, disabled, describedBy, variant }: { action: string; path: string; version: number | null; reason?: boolean; disabled?: boolean; describedBy?: string; variant?: 'outline' | 'destructive' }) {
  const { t } = useTranslation()
  const send = useSave()
  const qc = useQueryClient()
  const k = (x: string) => t(`payroll.${action}.${x}`)
  return (
    <FormDialog
      title={k(reason ? 'title' : 'action')} description={k(reason ? 'body' : 'confirm')} footer={`payroll.${action}.action`} destructive={action === 'refuse'}
      trigger={<Button type="button" variant={variant} disabled={disabled} aria-describedby={describedBy}>{k('action')}</Button>}
      init={{ reason: '' }} shown={reason ? ['reason'] : []}
      validate={(f) => ({ ...(reason && !f.reason.trim() && { reason: k('reasonRequired') }) })}
      submit={async (f) => {
        try {
          const sheet = await send(`${path}/${action}`, { body: { version, ...(reason && { reason: f.reason }) } })
          qc.setQueryData(queryKey(path), (old: object | undefined) => old && { ...old, data: sheet })
        } catch (e) {
          if (!staleToast(e, t, [409, 423])) throw e
        }
      }}>
      {({ values, set, errs }) => reason && (
        <Field name="reason" label={k('reason')} errs={errs}>
          {(p) => <Textarea {...p} required maxLength={REASON_MAX} value={values.reason} onChange={(e) => set('reason', e.target.value)} />}
        </Field>
      )}
    </FormDialog>
  )
}

/** HR's transitions of the period: close, withdraw and reopen. Nothing renders when none applies. */
export function PayrollActions({ payroll: p, locked, path }: { payroll: PayrollStatus; locked: boolean; path: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const hr = can('payroll.close')
  const common = { path, version: p.version }
  const buttons = [
    hr && p.state === 'open' && <TransitionButton key="close" action="close" {...common} disabled={!locked} describedBy={locked ? undefined : 'payroll-close-blocked'} />,
    hr && p.state === 'closed' && <TransitionButton key="withdraw" action="withdraw" {...common} variant="outline" />,
    hr && p.state === 'approved' && <TransitionButton key="reopen" action="reopen" {...common} reason variant="outline" />,
  ].filter(Boolean)
  if (!buttons.length) return null
  return (
    <div className="flex flex-wrap items-center gap-2 border-b p-4">
      {buttons}
      {hr && p.state === 'open' && !locked && <p id="payroll-close-blocked" className="min-w-0 text-sm text-muted-foreground">{t('payroll.close.blockedNoLock')}</p>}
    </div>
  )
}
