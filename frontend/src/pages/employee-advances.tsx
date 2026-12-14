import { ChevronDown, ChevronRight, HandCoins } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { EmptyState } from '@/components/common/EmptyState'
import { ErrorBanner, ltrDates, type Row, useMoney } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/misc'
import { type Advance, type Installment, type Ledger, ledgerPath, repayKind, type Repayment, sumMoney } from '@/lib/advances'
import { AddAdvance, DeleteDialog, PlanDialog, RepayDialog, ScheduleDialog } from './advance-dialogs'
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
  // one advance's installments at a time: a table row cannot hold a table on a phone card
  const [selected, setSelected] = useState<string | null>(null)
  const chosen = data?.advances.find((a) => keyOf(a) === selected)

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
                <>
                <DataList<Advance>
                  label={t('advances.title')}
                  rows={data.advances}
                  rowKey={keyOf}
                  title={{
                    header: t('advances.col.date'),
                    cell: (a) => {
                      const k = keyOf(a)
                      const shown = selected === k
                      const Chevron = shown ? ChevronDown : ChevronRight
                      return (
                        <>
                        <button type="button" aria-expanded={shown} aria-controls={`adv-${k}`} title={t(shown ? 'advances.schedule.hide' : 'advances.schedule.show')} className="inline-flex min-h-tap items-center gap-1" onClick={() => setSelected(shown ? null : k)}>
                          <Chevron aria-hidden className="size-4 rtl:-scale-x-100" />
                          <bdi dir="ltr" className="whitespace-nowrap">{a.date}</bdi>
                        </button>
                        {repayKind(a) !== 'salary' && <Badge variant="info" className="ms-2">{t(repayKind(a) === 'cash' ? 'advances.open.cash' : 'advances.open.cashPartial')}</Badge>}
                        </>
                      )
                    },
                  }}
                  fields={[
                    { header: t('advances.col.source'), cell: (a) => t(`advances.source.${a.source}`) },
                    { header: t('advances.col.amount'), numeric: true, cell: (a) => money(a.amount) },
                    { header: t('advances.col.installments'), numeric: true, tableFrom: 'xl', cell: (a) => (a.id === null ? t('advances.onePayment') : a.installments) },
                    { header: t('advances.col.repaid'), numeric: true, tableFrom: 'xl', cell: (a) => money(a.repaid) },
                    { header: t('advances.col.balance'), numeric: true, cell: (a) => money(a.balance) },
                    ...(manage
                      ? [{
                          header: t('common.actions'),
                          cell: (a: Advance) => (
                            <div className="flex flex-wrap justify-end gap-1">
                              <PlanDialog employeeId={emp.id} advance={a} />
                              {a.id && a.installments_schedule?.length ? <ScheduleDialog employeeId={emp.id} advance={{ ...a, id: a.id }} /> : null}
                              <RepayDialog employeeId={emp.id} advance={a} />
                              {a.source === 'manual' && <DeleteDialog employeeId={emp.id} row={a} kind="advance" />}
                            </div>
                          ),
                        }]
                      : []),
                  ]}
                />
                {chosen && (
                  <div id={`adv-${selected}`} className="space-y-2 border-t pt-4">
                    <h3 className="px-5 text-sm font-medium">{t('advances.schedule.title')} · <bdi dir="ltr">{chosen.date}</bdi></h3>
                    <Schedule advance={chosen} />
                  </div>
                )}
                </>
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
        <DataList<Repayment>
          label={t('advances.repayments.title')}
          rows={ledger.repayments}
          rowKey={(r) => r.id}
          title={{ header: t('advances.field.date'), cell: (r) => <bdi dir="ltr">{r.date}</bdi> }}
          fields={[
            { header: t('advances.repayments.advance'), cell: (r) => <bdi dir="ltr">{dateOf(r) ?? '—'}</bdi> },
            { header: t('advances.field.amount'), numeric: true, cell: (r) => money(r.amount) },
            { header: t('advances.field.note'), cell: (r) => r.note ?? '—' },
          ]}
          actions={manage ? (r) => <DeleteDialog employeeId={employeeId} row={r} kind="repayment" /> : undefined}
        />
      </CardContent>
    </Card>
  )
}

function Schedule({ advance: a }: { advance: Advance }) {
  const { t } = useTranslation()
  const money = useMoney()
  return (
    <DataList<Installment>
      label={t('advances.schedule.title')}
      rows={a.schedule}
      rowKey={(s) => String(s.n)}
      title={{
        header: t('advances.schedule.period'),
        cell: (s) => (
          <>
            <span className="me-2 text-muted-foreground">{s.n}</span>
            {ltrDates(t('advances.schedule.range', { from: s.period_start, to: s.period_end }))}
          </>
        ),
      }}
      fields={[
        ...(a.installments_schedule?.length
          ? [{ header: t('advances.field.dueDate'), cell: (s: Installment) => <bdi dir="ltr">{a.installments_schedule?.filter((r) => r.date >= s.period_start && r.date <= s.period_end).map((r) => r.date).join(' ') || '—'}</bdi> }]
          : []),
        ...(a.installments_schedule?.length
          ? [{ header: t('advances.schedule.method'), cell: (s: Installment) => a.installments_schedule?.filter((r) => r.date >= s.period_start && r.date <= s.period_end).map((r) => t(r.deduct_from_salary ? 'advances.schedule.fromSalary' : 'advances.schedule.cash')).join(' / ') || '—' }]
          : []),
        // A salary period shows what payroll takes (the scheduled amount); a period whose rows are all cash shows their own amount (their planned payroll amount is 0).
        { header: t('advances.schedule.amount'), numeric: true, cell: (s) => { const own = a.installments_schedule?.filter((r) => r.date >= s.period_start && r.date <= s.period_end); return money(own?.length && own.every((r) => !r.deduct_from_salary) ? sumMoney(own.map((r) => r.amount)) ?? s.amount : s.amount) } },
        { header: t('advances.schedule.deducted'), numeric: true, cell: (s) => money(s.deducted) },
      ]}
      status={{
        header: t('advances.schedule.status'),
        cell: (s) => (
          <>
            {t(`advances.status.${s.status}`)} {s.overridden && <Badge variant="info">{t('advances.overridden')}</Badge>}
          </>
        ),
      }}
    />
  )
}
