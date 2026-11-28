import { Lock } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/common/Alert'
import { useCairoTime } from '@/components/form'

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
