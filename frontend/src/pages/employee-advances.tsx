import { ChevronDown, ChevronRight, HandCoins } from 'lucide-react'
import { Fragment, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { EmptyState } from '@/components/common/EmptyState'
import { ErrorBanner, ltrDates, type Row, useMoney } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/misc'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { type Advance, type Ledger, ledgerPath } from '@/lib/advances'
import { useApi } from '@/lib/query'
import { cn } from '@/lib/utils'

const keyOf = (a: Advance) => a.id ?? `day:${a.date}`

/** The employee's advances: the balance as of today, each advance with its installments (`GET /advances/employees/{id}`, payroll.view). `readOnly` (archived): no action. */
export function Advances({ emp }: { emp: Row; readOnly?: boolean }) {
  const { t } = useTranslation()
  const money = useMoney()
  // fresh: attendance edits (a day's advance) change the ledger without refreshing this query
  const { data, err, ready } = useApi<Ledger>(ledgerPath(emp.id), { fresh: true })
  const [open, setOpen] = useState<Set<string>>(new Set())
  const toggle = (k: string) => setOpen((s) => (s.delete(k) ? new Set(s) : new Set(s.add(k))))

  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('advances.title')}</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4 p-0">
        <div className="px-5">
          <ErrorBanner err={err} shown={[]} />
        </div>
        {!(ready && data) ? (
          !err && <Skeleton className="mx-5 h-48" />
        ) : (
          <>
            <div className="px-5">
              <p className="text-sm text-muted-foreground">{t('advances.balance')}</p>
              <p className={cn('text-kpi', Number(data.balance) > 0 && 'text-destructive')}>{money(data.balance)}</p>
              <p className="text-xs text-muted-foreground">{ltrDates(t('advances.asOf', { date: data.as_of }))}</p>
            </div>
            {data.advances.length === 0 ? (
              <EmptyState icon={HandCoins} title={t('advances.empty')} />
            ) : (
              <Table aria-label={t('advances.title')}>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t('advances.col.date')}</TableHead>
                    <TableHead>{t('advances.col.source')}</TableHead>
                    <TableHead className="text-end">{t('advances.col.amount')}</TableHead>
                    <TableHead className="text-end">{t('advances.col.installments')}</TableHead>
                    <TableHead className="text-end">{t('advances.col.repaid')}</TableHead>
                    <TableHead className="text-end">{t('advances.col.balance')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {data.advances.map((a) => {
                    const k = keyOf(a)
                    const shown = open.has(k)
                    const Chevron = shown ? ChevronDown : ChevronRight
                    return (
                      <Fragment key={k}>
                        <TableRow>
                          <TableCell>
                            <button type="button" aria-expanded={shown} aria-controls={`adv-${k}`} title={t(shown ? 'advances.schedule.hide' : 'advances.schedule.show')} className="inline-flex min-h-tap items-center gap-1" onClick={() => toggle(k)}>
                              <Chevron aria-hidden className="size-4 rtl:-scale-x-100" />
                              <bdi dir="ltr">{a.date}</bdi>
                            </button>
                          </TableCell>
                          <TableCell>{t(`advances.source.${a.source}`)}</TableCell>
                          <TableCell className="text-end">{money(a.amount)}</TableCell>
                          <TableCell className="text-end">{a.id === null ? t('advances.onePayment') : a.installments}</TableCell>
                          <TableCell className="text-end">{money(a.repaid)}</TableCell>
                          <TableCell className="text-end">{money(a.balance)}</TableCell>
                        </TableRow>
                        {shown && (
                          <TableRow id={`adv-${k}`} className="bg-muted/30">
                            <TableCell colSpan={6} className="whitespace-normal">
                              <Schedule advance={a} />
                            </TableCell>
                          </TableRow>
                        )}
                      </Fragment>
                    )
                  })}
                </TableBody>
              </Table>
            )}
          </>
        )}
      </CardContent>
    </Card>
  )
}

function Schedule({ advance: a }: { advance: Advance }) {
  const { t } = useTranslation()
  const money = useMoney()
  return (
    <Table aria-label={t('advances.schedule.title')}>
      <TableHeader>
        <TableRow>
          <TableHead>{t('advances.schedule.n')}</TableHead>
          <TableHead>{t('advances.schedule.period')}</TableHead>
          <TableHead className="text-end">{t('advances.schedule.amount')}</TableHead>
          <TableHead className="text-end">{t('advances.schedule.deducted')}</TableHead>
          <TableHead>{t('advances.schedule.status')}</TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {a.schedule.map((s) => (
          <TableRow key={s.n}>
            <TableCell>{s.n}</TableCell>
            <TableCell>{ltrDates(`${s.period_start} → ${s.period_end}`)}</TableCell>
            <TableCell className="text-end">{money(s.amount)}</TableCell>
            <TableCell className="text-end">{money(s.deducted)}</TableCell>
            <TableCell>
              {t(`advances.status.${s.status}`)} {s.overridden && <Badge variant="info">{t('advances.overridden')}</Badge>}
            </TableCell>
          </TableRow>
        ))}
      </TableBody>
    </Table>
  )
}
