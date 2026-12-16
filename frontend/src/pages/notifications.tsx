import { Bell } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Link, useSearchParams } from 'react-router-dom'
import { DataList } from '@/components/common/DataList'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { ltrDates } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { KNOWN_TYPES, type Notification, useOpenNotification, view } from '@/lib/notifications'
import { useApi, useList, useSave } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'

const PAGE = 20
/** The tabs (design 2026-12-15), as the server's NotificationCategories; «الكل» first, then «متأخر», which the server computes. */
export const CATEGORIES = {
  action: ['leave_requested', 'leave_escalated', 'leave_cashout_requested', 'attendance_request_created', 'wage_proposed', 'fare_requested', 'payroll_closed', 'performance_submitted', 'performance_returned'],
  daily: ['attendance_missing_days', 'attendance_past_edit', 'attendance_signed'],
  upcoming: ['reminder_contract_end', 'reminder_probation_end', 'reminder_document_expiry', 'leave_anniversary', 'advance_cash_installment_due'],
  decisions: ['leave_decided', 'leave_cancelled', 'leave_cashout_decided', 'attendance_request_decided', 'fare_approved', 'fare_refused', 'payroll_approved', 'payroll_refused', 'wage_approved', 'wage_refused'],
} as const satisfies Record<string, readonly Notification['type'][]>
const TABS = ['all', 'action', 'overdue', 'daily', 'upcoming', 'decisions'] as const
type Tab = (typeof TABS)[number]
type Row = Notification & { overdue?: boolean }
/** Each request kind the server may count, and the screen that decides it (no pending filter in those URLs). */
const PENDING_KINDS = [['leave', '/leave'], ['wage_proposals', '/wage-proposals'], ['attendance_requests', '/attendance-requests'], ['performance_reviews', '/performance']] as const

/** `GET /notifications/pending-counts`: only the kinds the account decides come back; none, no strip. A zero stays, muted. */
function PendingCards() {
  const { t } = useTranslation()
  const { data } = useApi<Record<string, number>>('/notifications/pending-counts', { fresh: true })
  const cards = PENDING_KINDS.filter(([k]) => data?.[k] !== undefined)
  if (cards.length === 0) return null
  return (
    <section aria-labelledby="pending-heading" className="space-y-2">
      <h2 id="pending-heading" className="text-sm font-medium text-muted-foreground">{t('notifications.pending.label')}</h2>
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {cards.map(([k, to]) => {
          const zero = data?.[k] === 0
          return (
            <Link key={k} to={to} className={cn(FOCUS, 'flex min-h-tap flex-col rounded-xl border p-4 transition-colors hover:bg-muted/60', zero ? 'bg-muted/30 text-muted-foreground' : 'bg-card')}>
              <span className="text-xs text-muted-foreground">{t(`notifications.pending.${k}`)}</span>
              <span className={cn('mt-1 text-lg leading-tight', zero ? 'font-normal' : 'font-semibold')}>{data?.[k]}</span>
            </Link>
          )
        })}
      </div>
    </section>
  )
}

/** «التنبيهات»: every notification of the signed-in user, newest first; a line marks it read and opens what it is about. */
export function NotificationsPage() {
  const { t, i18n } = useTranslation()
  const [params, setParams] = useSearchParams()
  const page = Number(params.get('page')) || 1
  const unreadOnly = params.get('unread') === '1'
  const tab: Tab = (TABS as readonly string[]).includes(params.get('tab') ?? '') ? params.get('tab') as Tab : 'all'
  const type = params.get('type') ?? ''
  // a filter change starts again from page 1
  const filter = (patch: Record<string, string>) => setParams((p) => {
    const next = new URLSearchParams(p)
    next.delete('page')
    for (const [k, v] of Object.entries(patch)) if (v) next.set(k, v)
    else next.delete(k)
    return next
  })
  const open = useOpenNotification()
  const save = useSave()
  const qs = new URLSearchParams({ page: String(page), per_page: String(PAGE), tabs: '1', ...(tab !== 'all' && { category: tab }), ...(unreadOnly && { unread: '1' }), ...(type && { type }) })
  const { rows, total, err, loading, meta } = useList(`/notifications?${qs}`)
  const unreadCount = Number(meta?.unread_count ?? 0)
  const counts = (meta?.counts ?? {}) as Partial<Record<Tab, number>>
  const types: readonly Notification['type'][] = tab === 'all' || tab === 'overdue' ? KNOWN_TYPES : CATEGORIES[tab]
  const readAll = () => save('/notifications/read-all').catch((e: Error) => toast.error(e.message))
  return (
    <div className="space-y-6">
      <PageHeader title={t('notifications.pageTitle')} />
      <PendingCards />
      <Tabs value={tab} onValueChange={(v) => filter({ tab: v === 'all' ? '' : v, type: '' })}>
        <TabsList aria-label={t('notifications.tabs.label')}>
          {TABS.map((k) => (
            <TabsTrigger key={k} value={k}>
              {t(`notifications.tabs.${k}`)}
              {!!counts[k] && <Badge variant={k === 'overdue' ? 'danger' : 'info'}><bdi>{counts[k]}</bdi><span className="sr-only"> {t(k === 'overdue' ? 'notifications.tabs.items' : 'notifications.tabs.unread')}</span></Badge>}
            </TabsTrigger>
          ))}
        </TabsList>
      </Tabs>
      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center gap-3 border-b p-4">
          <FilterSelect value={type} onChange={(v) => filter({ type: v })} label={t('notifications.type')} allLabel={t('notifications.allTypes')} options={types.map((k) => [k, t(`notifications.types.${k}`)])} />
          <label className="flex min-h-tap items-center gap-3 text-sm font-medium">
            <input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} checked={unreadOnly} onChange={(e) => filter({ unread: e.target.checked ? '1' : '' })} />
            {t('notifications.unreadOnly')}
          </label>
          <Button type="button" variant="outline" size="sm" disabled={unreadCount === 0} onClick={readAll} className="lg:ms-auto">
            {t('notifications.markAllRead')}
          </Button>
        </div>
        <DataList<Row>
          label={t('notifications.pageTitle')}
          rows={rows as Row[]}
          rowKey={(n) => n.id}
          loading={loading}
          error={err}
          empty={{ icon: Bell, title: t(tab === 'overdue' ? 'notifications.tabs.noneOverdue' : 'notifications.empty') }}
          page={{ page, pageSize: PAGE, total, onPageChange: (p) => setParams((q) => {
            const next = new URLSearchParams(q)
            if (p > 1) next.set('page', String(p))
            else next.delete('page')
            return next
          }) }}
          title={{
            header: t('notifications.title'),
            cell: (n) => {
              const { title, lines } = view(n, { t, lang: i18n.language })
              return (
                <div className="space-y-1">
                  {title && <p className="text-xs text-muted-foreground">{ltrDates(title)}</p>}
                  {lines.map((l) => (
                    <button key={l.key} type="button" onClick={() => open(n, l.to)} className={cn('block min-h-tap rounded text-start', FOCUS, !n.read_at && 'font-semibold')}>
                      {!n.read_at && <span className="sr-only">{t('notifications.unread')} </span>}
                      {l.text}
                      <span className="sr-only">{t('notifications.pause')}</span>
                      <span className="block text-xs font-normal text-muted-foreground">{ltrDates(l.detail)}</span>
                    </button>
                  ))}
                </div>
              )
            },
          }}
          fields={[{ header: t('notifications.date'), cell: (n) => <bdi dir="ltr">{n.date}</bdi> }]}
          status={{ header: t('common.status'), cell: (n) => (
            <span className="flex flex-wrap items-center gap-1.5">
              {n.read_at ? <span className="text-muted-foreground">{t('notifications.read')}</span> : <Badge variant="info">{t('notifications.new')}</Badge>}
              {n.overdue && <Badge variant="danger">{t('notifications.tabs.overdue')}</Badge>}
            </span>
          ) }}
        />
      </Card>
    </div>
  )
}
