import { ChevronDown, ChevronRight, HandCoins } from 'lucide-react'
import { Fragment, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { EmptyState } from '@/components/common/EmptyState'
import { ErrorBanner, ltrDates, type Row, useMoney } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/misc'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { type Advance, type Ledger, ledgerPath, type Repayment } from '@/lib/advances'
import { AddAdvance, DeleteDialog, PlanDialog, RepayDialog } from './advance-dialogs'
import { useAuth } from '@/lib/auth'
import { useApi } from '@/lib/query'
import { cn } from '@/lib/utils'

const keyOf = (a: Advance) => a.id ?? `day:${a.date}`

/** The employee's advances: the balance as of today, each advance with its installments (`GET /advances/employees/{id}`, payroll.view). `readOnly` (archived): no action. */
export function Advances({ emp, readOnly = false }: { emp: Row; readOnly?: boolean }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('payroll.manage') && !readOnly
  const money = useMoney()
  // fresh: attendance edits (a day's advance) change the ledger without refreshing this query
  const { data, err, ready } = useApi<Ledger>(ledgerPath(emp.id), { fresh: true })
  const [open, setOpen] = useState<Set<string>>(new Set())
  const toggle = (k: string) => setOpen((s) => (s.delete(k) ? new Set(s) : new Set(s.add(k))))

  return (
    <div className="space-y-6">
      <Card className="overflow-hidden">
        <CardHeader className="flex-wrap items-center">
          <CardTitle>{t('advances.title')}</CardTitle>
          {manage && <AddAdvance employeeId={emp.id} />}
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
                      {manage && <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>}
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
                            {manage && (
                              <TableCell className="text-end">
                                <div className="flex flex-wrap justify-end gap-1">
                                  <PlanDialog employeeId={emp.id} advance={a} />
                                  <RepayDialog employeeId={emp.id} advance={a} />
                                  {a.source === 'manual' && <DeleteDialog employeeId={emp.id} row={a} kind="advance" />}
                                </div>
                              </TableCell>
                            )}
                          </TableRow>
                          {shown && (
                            <TableRow id={`adv-${k}`} className="bg-muted/30">
                              <TableCell colSpan={manage ? 7 : 6} className="whitespace-normal">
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
      {ready && data && data.repayments.length > 0 && <Repayments ledger={data} employeeId={emp.id} manage={manage} />}
    </div>
  )
}

function Repayments({ ledger, employeeId, manage }: { ledger: Ledger; employeeId: string; manage: boolean }) {
  const { t } = useTranslation()
  const money = useMoney()
  const dateOf = (r: Repayment) => ledger.advances.find((a) => a.id === r.advance_id)?.date
  return (
    <Card className="overflow-hidden">
      <CardHeader>
        <CardTitle>{t('advances.repayments.title')}</CardTitle>
      </CardHeader>
      <CardContent className="p-0">
        <Table aria-label={t('advances.repayments.title')}>
          <TableHeader>
            <TableRow>
              <TableHead>{t('advances.field.date')}</TableHead>
              <TableHead>{t('advances.repayments.advance')}</TableHead>
              <TableHead className="text-end">{t('advances.field.amount')}</TableHead>
              <TableHead>{t('advances.field.note')}</TableHead>
              {manage && <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>}
            </TableRow>
          </TableHeader>
          <TableBody>
            {ledger.repayments.map((r) => (
              <TableRow key={r.id}>
                <TableCell><bdi dir="ltr">{r.date}</bdi></TableCell>
                <TableCell><bdi dir="ltr">{dateOf(r) ?? '—'}</bdi></TableCell>
                <TableCell className="text-end">{money(r.amount)}</TableCell>
                <TableCell className="whitespace-normal">{r.note ?? '—'}</TableCell>
                {manage && <TableCell className="text-end"><DeleteDialog employeeId={employeeId} row={r} kind="repayment" /></TableCell>}
              </TableRow>
            ))}
          </TableBody>
        </Table>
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
