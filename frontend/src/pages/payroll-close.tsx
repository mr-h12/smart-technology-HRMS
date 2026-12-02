import { useQueryClient } from '@tanstack/react-query'
import type { TFunction } from 'i18next'
import { Lock } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { Field, FormDialog, localName, useCairoTime, useMoney } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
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
      {({ values, set, errs }) => (
        <>
          {action === 'reopen' && <p className="text-sm text-muted-foreground">{t('payroll.reopen.paymentsStay')}</p>}
          {reason && (
            <Field name="reason" label={k('reason')} errs={errs}>
              {(p) => <Textarea {...p} required maxLength={REASON_MAX} value={values.reason} onChange={(e) => set('reason', e.target.value)} />}
            </Field>
          )}
        </>
      )}
    </FormDialog>
  )
}

/** The period's transitions for who may make them: HR close, withdraw and reopen; the CEO approve and refuse. Nothing renders when none applies. */
export function PayrollActions({ payroll: p, locked, path }: { payroll: PayrollStatus; locked: boolean; path: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const hr = can('payroll.close')
  const ceo = can('payroll.approve') && p.state === 'closed'
  const common = { path, version: p.version }
  const buttons = [
    hr && p.state === 'open' && <TransitionButton key="close" action="close" {...common} disabled={!locked} describedBy={locked ? undefined : 'payroll-close-blocked'} />,
    hr && p.state === 'closed' && <TransitionButton key="withdraw" action="withdraw" {...common} variant="outline" />,
    hr && p.state === 'approved' && <TransitionButton key="reopen" action="reopen" {...common} reason variant="outline" />,
    ceo && <TransitionButton key="approve" action="approve" {...common} />,
    ceo && <TransitionButton key="refuse" action="refuse" {...common} reason variant="outline" />,
  ].filter(Boolean)
  if (!buttons.length) return null
  return (
    <div className="flex flex-wrap items-center gap-2 border-b p-4">
      {buttons}
      {hr && p.state === 'open' && !locked && <p id="payroll-close-blocked" className="min-w-0 text-sm text-muted-foreground">{t('payroll.close.blockedNoLock')}</p>}
    </div>
  )
}

type Named = { id: string; code: number; name_ar: string; name_en: string | null }
/** A line no site manager signed (AttendanceSignoffs::unsigned): manager is who reaches them on the period's last day, null when nobody does. */
export type Unsigned = { employee: Named; manager: { id: string; name: string } | null }

/** HR's warning before closing a field group (owner, 2026-12-02): who is not signed, and by whom they should be. It never blocks the close. */
export function UnsignedWarning({ unsigned }: { unsigned: Unsigned[] }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  if (!can('payroll.close') || unsigned.length === 0) return null
  return (
    <div data-testid="payroll-unsigned" className="border-b p-4">
      <Alert tone="warning" title={t('signoff.warning.title', { count: unsigned.length })}>
        <p className="text-sm">{t('signoff.warning.body')}</p>
        <ul className="mt-2 grid gap-1 text-sm sm:grid-cols-2">
          {unsigned.map((u) => (
            <li key={u.employee.id} className="min-w-0">
              <bdi>{localName(u.employee, i18n.language)}</bdi> <span className="text-muted-foreground">(<bdi dir="ltr">{u.employee.code}</bdi>) · {u.manager ? <bdi>{u.manager.name}</bdi> : t('signoff.warning.noManager')}</span>
            </li>
          ))}
        </ul>
      </Alert>
    </div>
  )
}

/** Components that reduce the net (Component::sign() = -1); every other total but the net counts toward the gross side. */
const DEDUCTIONS = ['lateness', 'absence', 'unpaid_leave', 'sick_cut', 'not_employed', 'deduction', 'negligence', 'insurance_employee', 'income_tax', 'advances']
/** Display-only components: the company's insurance share and the insured-basic split are in no side of the net. */
const SHOWN_ONLY = ['insurance_company', 'insured_basic', 'incentives']

/** The CEO's review summary: the sheet's own column totals grouped by side, the net, how many employees and how many overridden cells. Adds nothing up. */
export function ReviewTotals({ totals, lines }: { totals: Record<string, string>; lines: { components: Record<string, { override: unknown }> }[] }) {
  const { t } = useTranslation()
  const money = useMoney()
  const keys = Object.keys(totals).filter((c) => c !== 'net' && !SHOWN_ONLY.includes(c))
  const overrides = lines.reduce((n, l) => n + Object.values(l.components).filter((a) => a.override).length, 0)
  const side = (title: string, cs: string[]) => (
    <section className="min-w-0">
      <h3 className="mb-1 text-sm font-semibold">{title}</h3>
      <dl className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-0.5 text-sm">
        {cs.map((c) => <div key={c} className="contents"><dt className="min-w-0 text-muted-foreground">{t(`payroll.component.${c}`)}</dt><dd className="text-end">{money(totals[c])}</dd></div>)}
      </dl>
    </section>
  )
  return (
    <Card data-testid="payroll-review" className="m-4 grid gap-4 p-4">
      <h2 className="text-base font-semibold">{t('payroll.review.totals')}</h2>
      <div className="grid gap-4 sm:grid-cols-2">
        {side(t('payroll.review.gross'), keys.filter((c) => !DEDUCTIONS.includes(c)))}
        {side(t('payroll.review.deductions'), keys.filter((c) => DEDUCTIONS.includes(c)))}
      </div>
      <p className="flex flex-wrap items-baseline justify-between gap-2 border-t pt-3 font-semibold"><span>{t('payroll.component.net')}</span><span>{money(totals.net)}</span></p>
      <p className="text-sm text-muted-foreground">{t('payroll.review.employees', { count: lines.length })} · {t('payroll.review.overrides', { count: overrides })}</p>
    </Card>
  )
}
