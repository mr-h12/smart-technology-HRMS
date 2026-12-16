import { Package, Plus } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { DataList } from '@/components/common/DataList'
import { FilterSelect, SearchInput } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { localName, useList } from '@/components/form'
import { Card } from '@/components/ui/card'
import { useAuth } from '@/lib/auth'
import { useApi } from '@/lib/query'
import { CUSTODY_KINDS_PATH, CUSTODY_STATUSES, type CustodyItem, type CustodyKind, CustodyStatusBadge, type CustodyStatus, HandDialog } from './employee-custody'
import { NotFoundPage } from './pages'

/** A row of `GET /custody`: the item and the employee who holds or held it. */
export type Asset = CustodyItem & { employee: { id: string; code: number | null; name_ar: string; name_en: string | null } }

const PER_PAGE = 25

/**
 * «العهد» (Release 4 item 4, design 2026-12-16-assets): every custody item across employees, archived ones too, with its status.
 * HR hands a new item from here, picking the employee; every other action is on the employee's «العهدة» tab, which each row opens. URL state `?kind=&status=&q=&page=`.
 */
export function AssetsPage() {
  const { can } = useAuth()
  return can('custody.view') ? <Assets /> : <NotFoundPage />
}

function Assets() {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const [handing, setHanding] = useState(false)
  const [params, setParams] = useSearchParams()
  const kind = params.get('kind') ?? ''
  const status = CUSTODY_STATUSES.find((s) => s === params.get('status')) ?? ''
  const q = params.get('q') ?? ''
  const page = Math.max(1, Number(params.get('page')) || 1)
  const { data: kinds } = useApi<{ items: CustodyKind[] }>(CUSTODY_KINDS_PATH)
  const qs = new URLSearchParams({ ...(kind && { kind }), ...(status && { status }), ...(q && { q }), page: String(page), per_page: String(PER_PAGE) })
  const { rows, total, err, loading, meta } = useList(`/custody?${qs}`)
  const set = (next: Partial<Record<'kind' | 'status' | 'q' | 'page', string>>) => {
    const v = { kind, status, q, page: '1', ...next }
    setParams({ ...(v.kind && { kind: v.kind }), ...(v.status && { status: v.status }), ...(v.q && { q: v.q }), ...(v.page !== '1' && { page: v.page }) }, { replace: true })
  }
  const counts = (meta?.counts ?? {}) as Partial<Record<CustodyStatus, number>>

  return (
    <div className="space-y-6">
      <PageHeader title={t('assets.title')} description={t('assets.subtitle')} action={can('custody.manage') ? { label: t('custody.hand.open'), icon: Plus, onClick: () => setHanding(true) } : undefined} />
      {handing && <HandDialog open onClose={() => setHanding(false)} />}
      <ul aria-label={t('assets.status')} className="flex flex-wrap gap-2">
        {CUSTODY_STATUSES.map((s) => (
          <li key={s}>
            <button type="button" aria-pressed={status === s} onClick={() => set({ status: status === s ? '' : s })}
              className="rounded-full border px-3 py-1 text-sm aria-pressed:border-primary aria-pressed:bg-primary/5">
              {t(`custody.status.${s}`)} <span className="font-semibold">{counts[s] ?? 0}</span>
            </button>
          </li>
        ))}
      </ul>
      <Card className="overflow-hidden">
        <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:flex-wrap">
          <SearchInput value={q} onChange={(v) => set({ q: v })} placeholder={t('assets.search')} maxLength={100} className="sm:w-72" />
          <FilterSelect value={kind} onChange={(v) => set({ kind: v })} label={t('assets.kind')} allLabel={t('assets.allKinds')}
            options={(kinds?.items ?? []).map((k): [string, string] => [k.code, localName(k, i18n.language)])} />
          <FilterSelect value={status} onChange={(v) => set({ status: v })} label={t('assets.status')} allLabel={t('assets.allStatuses')}
            options={CUSTODY_STATUSES.map((s): [string, string] => [s, t(`custody.status.${s}`)])} />
        </div>
        <DataList<Asset>
          label={t('assets.title')}
          rows={rows as Asset[]}
          rowKey={(a) => a.id}
          loading={loading}
          error={err}
          empty={{ icon: Package, title: t('assets.empty') }}
          to={(a) => `/employees/${a.employee.id}?tab=custody`}
          title={{ header: t('custody.field.description'), cell: (a) => <span>{a.description}{a.identifier && <> · <bdi dir="ltr">{a.identifier}</bdi></>}</span> }}
          status={{ header: t('assets.status'), cell: (a) => <CustodyStatusBadge item={a} /> }}
          fields={[
            { header: t('assets.kind'), cell: (a) => localName({ name_ar: a.kind_name_ar ?? a.kind, name_en: a.kind_name_en }, i18n.language) },
            { header: t('assets.employee'), cell: (a) => <span><bdi>{localName(a.employee, i18n.language)}</bdi>{a.employee.code !== null && <> · <bdi dir="ltr">{a.employee.code}</bdi></>}</span> },
            { header: t('custody.field.handedOn'), cell: (a) => <bdi dir="ltr">{a.handed_on}</bdi>, tableFrom: 'md' },
          ]}
          page={{ page, pageSize: PER_PAGE, total, onPageChange: (p) => set({ page: String(p) }) }}
        />
      </Card>
    </div>
  )
}
