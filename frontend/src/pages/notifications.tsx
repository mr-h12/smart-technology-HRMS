import { Bell } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { DataList } from '@/components/common/DataList'
import { PageHeader } from '@/components/common/PageHeader'
import { ltrDates } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Card } from '@/components/ui/card'
import { type Notification, useOpenNotification, view } from '@/lib/notifications'
import { useList } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'

const PAGE = 20

/** «التنبيهات»: every notification of the signed-in user, newest first; a line marks it read and opens what it is about. */
export function NotificationsPage() {
  const { t, i18n } = useTranslation()
  const [params, setParams] = useSearchParams()
  const page = Number(params.get('page')) || 1
  const open = useOpenNotification()
  const { rows, total, err, loading } = useList(`/notifications?page=${page}&per_page=${PAGE}`)
  return (
    <div className="space-y-6">
      <PageHeader title={t('notifications.pageTitle')} />
      <Card className="overflow-hidden">
        <DataList<Notification>
          label={t('notifications.pageTitle')}
          rows={rows as Notification[]}
          rowKey={(n) => n.id}
          loading={loading}
          error={err}
          empty={{ icon: Bell, title: t('notifications.empty') }}
          page={{ page, pageSize: PAGE, total, onPageChange: (p) => setParams(p > 1 ? { page: String(p) } : {}) }}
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
          status={{ header: t('common.status'), cell: (n) => (n.read_at ? <span className="text-muted-foreground">{t('notifications.read')}</span> : <Badge variant="info">{t('notifications.new')}</Badge>) }}
        />
      </Card>
    </div>
  )
}
