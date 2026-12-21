import { HandCoins } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { PageHeader } from '@/components/common/PageHeader'
import { SearchInput } from '@/components/common/Filters'
import { localName, ltrDates, type Row, useMoney } from '@/components/form'
import { DataList } from '@/components/common/DataList'
import { Badge } from '@/components/ui/badge'
import { Card } from '@/components/ui/card'
import { useDebounced } from '@/hooks/useDebounced'
import { ADVANCES, advancesTab, type OpenBalance } from '@/lib/advances'
import { useList } from '@/lib/query'

const PAGE = 20

/** Everyone who still owes, with the balance as of today and the next installment (`GET /advances/open`, payroll.view). */
export function OpenAdvancesPage() {
  const { t, i18n } = useTranslation()
  const money = useMoney()
  const [q, setQ] = useState('')
  const [page, setPage] = useState(1)
  const search = useDebounced(q.trim(), 250)
  const { rows, total, err, loading } = useList(`${ADVANCES}/open?${new URLSearchParams({ page: String(page), per_page: String(PAGE), ...(search && { q: search }) })}`)
  const name = (r: OpenBalance) => localName(r.employee as Row, i18n.language)

  return (
    <div className="space-y-6">
      <PageHeader title={t('advances.open.title')} description={t('advances.open.subtitle')} />
      <Card className="overflow-hidden">
        <div className="border-b p-4">
          <SearchInput value={q} onChange={(v) => { setQ(v); setPage(1) }} placeholder={t('advances.open.search')} className="sm:w-full sm:max-w-md" />
        </div>
        <DataList<OpenBalance>
          label={t('advances.open.title')}
          rows={rows as OpenBalance[]}
          rowKey={(r) => r.employee.id}
          to={(r) => advancesTab(r.employee.id)}
          loading={loading}
          error={err}
          empty={{ icon: HandCoins, title: t('advances.empty') }}
          title={{ header: t('advances.open.employee'), cell: (r) => `${r.employee.code} · ${name(r)}` }}
          fields={[{
            header: t('advances.open.next'),
            cell: (r) => (
              <>
                {r.next_installment ? ltrDates(t('advances.open.nextOf', { from: r.next_installment.period_start, to: r.next_installment.period_end, amount: money(r.next_installment.amount) })) : !r.cash_repayment && '—'}
                {r.cash_repayment && (
                  <span className="block">
                    <Badge variant="info">{t('advances.open.cash')}</Badge>
                    {r.cash_repayment.next_due && <> {ltrDates(t('advances.open.cashNext', { date: r.cash_repayment.next_due }))}</>}
                  </span>
                )}
              </>
            ),
          }]}
          hero={{ header: t('advances.balance'), cell: (r) => money(r.balance) }}
          page={{ page, pageSize: PAGE, total, onPageChange: setPage }}
        />
      </Card>
    </div>
  )
}
