import type { TFunction } from 'i18next'
import { CalendarCheck2, CalendarX2 } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { localName } from '@/components/form'
import { Card } from '@/components/ui/card'
import { useApi } from '@/lib/query'
import { reminderPath } from '@/lib/reminders'

export const REMINDER_TYPES = ['contract_end', 'probation_end', 'document_expiry'] as const
type ReminderType = (typeof REMINDER_TYPES)[number]

/** A row of `GET /reminders`: a dated event of one employee, with its reminder date (event − the type's lead days) and the days left from today in Cairo. */
export type Reminder = {
  type: ReminderType
  event_date: string
  reminder_date: string
  days_left: number
  document_id: string | null
  kind: string | null
  employee: { id: string; code: number; name_ar: string; name_en: string | null }
}

/**
 * `/reminders` «تواريخ قادمة» (`reminder.view.all`): the contract ends, probation ends and document expiries inside their lead days,
 * and the contract ends and document expiries already past whose employee is still employed (spec 2026-11-26-date-reminders-design.md).
 */
export function RemindersPage() {
  const { t } = useTranslation()
  const [type, setType] = useState('')
  const { data, err, loading } = useApi<{ due: Reminder[]; overdue: Reminder[] }>('/reminders')
  const only = (rows: Reminder[] | undefined) => (rows ?? []).filter((r) => type === '' || r.type === type)

  return (
    <div className="space-y-6">
      <PageHeader title={t('reminder.page')} description={t('reminder.description')} />
      <FilterSelect value={type} onChange={setType} label={t('reminder.type')} allLabel={t('reminder.allTypes')} options={REMINDER_TYPES.map((v) => [v, t(`reminder.kind.${v}`)])} />
      <Section title={t('reminder.overdue')} rows={only(data?.overdue)} err={err} loading={loading} empty={t('reminder.noOverdue')} icon={CalendarX2} />
      <Section title={t('reminder.due')} rows={only(data?.due)} err={err} loading={loading} empty={t('reminder.noDue')} icon={CalendarCheck2} />
    </div>
  )
}

function Section({ title, rows, err, loading, empty, icon }: { title: string; rows: Reminder[]; err: unknown; loading: boolean; empty: string; icon: typeof CalendarX2 }) {
  const { t, i18n } = useTranslation()
  return (
    <section className="space-y-3">
      <h2 className="text-base font-semibold">{title}</h2>
      <Card className="overflow-hidden">
        <DataList<Reminder>
          label={title}
          rows={rows}
          rowKey={(r) => `${r.type}-${r.document_id ?? r.employee.id}-${r.event_date}`}
          to={reminderPath}
          loading={loading}
          error={err}
          empty={{ icon, title: empty }}
          title={{ header: t('employee.employee'), cell: (r) => localName(r.employee, i18n.language) }}
          fields={[
            { header: t('employee.code'), tableFrom: 'lg', cell: (r) => <bdi dir="ltr" className="font-mono text-xs text-muted-foreground">{r.employee.code}</bdi> },
            { header: t('reminder.type'), cell: (r) => (r.type === 'document_expiry' ? t('reminder.document', { kind: t(`enum.document.${r.kind}`) }) : t(`reminder.kind.${r.type}`)) },
            { header: t('reminder.date'), cell: (r) => <bdi dir="ltr">{r.event_date}</bdi> },
          ]}
          status={{ header: t('reminder.left'), cell: (r) => <StatusBadge variant={r.days_left < 0 ? 'danger' : r.days_left <= 7 ? 'warning' : 'info'} label={daysLabel(t, r.days_left)} /> }}
        />
      </Card>
    </section>
  )
}

const daysLabel = (t: TFunction, days: number) =>
  days === 0 ? t('reminder.today') : days > 0 ? t('reminder.daysLeft', { count: days }) : t('reminder.daysAgo', { count: -days })
