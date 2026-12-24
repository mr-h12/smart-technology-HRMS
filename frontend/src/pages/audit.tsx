import { ScrollText } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { PageHeader } from '@/components/common/PageHeader'
import { UserAvatar } from '@/components/common/UserAvatar'
import { ErrorBanner, type Row, SelectField, TextField, toErrs, useCairoTime, useForm, useList } from '@/components/form'
import { Badge, type BadgeVariant } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { useAuth } from '@/lib/auth'
import { cn } from '@/lib/utils'
import { USERS, useApi } from '@/lib/query'

const ENTITIES = [
  'employees', 'employee_type_changes', 'employee_pay_changes', 'employee_documents', 'employee_fare_overrides', 'employee_manager_assignments', 'employee_site_assignments',
  'sites', 'site_allowance_rules', 'residences', 'fares', 'users', 'roles', 'settings',
  'attendance_days', 'attendance_locks', 'official_holidays', 'notifications', 'payroll_entries', 'payroll_overrides',
  'attendance_requests', 'advance_installments', 'advance_repayments', 'attendance_signoffs', 'audit_log', 'candidate_interviews', 'candidates',
  'custody_items', 'custody_kinds', 'day_crew_changes', 'employee_advances', 'employee_messages', 'employee_offboardings',
  'employee_wage_proposals', 'employee_warnings', 'fare_change_requests', 'fingerprint_day_keeps', 'fingerprint_devices', 'hr_form_exports',
  'hr_signature_images', 'insurance_type_amounts', 'job_openings', 'leave_requests', 'leave_year_adjustments', 'leave_year_closes', 'leave_year_decisions',
  'missed_punch_decisions', 'payroll_payments', 'payroll_periods', 'performance_criteria', 'performance_cycles', 'performance_reviews',
  'probation_reviews', 'training_courses', 'training_enrolments', 'warning_templates', 'licence_gaps',
]
const PER_PAGE = 20
/** The first is every way in and out at once (AuditLogQuery::SIGN_INS). */
export const EVENTS = [
  'SIGN_INS', 'LOGIN_SUCCEEDED', 'LOGIN_FAILED', 'LOGIN_BLOCKED', 'ACCOUNT_LOCKED', 'LOGOUT', 'ADMIN_SESSION_TERMINATED', 'VIEW_AS_STARTED', 'VIEW_AS_ENDED',
  'CREATED', 'UPDATED', 'DELETED', 'REPLACED',
  'USER_CREATED', 'USER_UPDATED', 'USER_ACTIVATED', 'USER_DEACTIVATED', 'USER_DELETED', 'PASSWORD_SET',
  'ROLE_CREATED', 'ROLE_UPDATED', 'ROLE_PERMISSIONS_UPDATED', 'SITE_MANAGERS_UPDATED',
  'ATTENDANCE_LOCKED', 'ATTENDANCE_REOPENED', 'ATTENDANCE_SIGNED',
  'PAYROLL_PERIOD_CLOSED', 'PAYROLL_PERIOD_WITHDRAWN', 'PAYROLL_PERIOD_APPROVED', 'PAYROLL_PERIOD_REFUSED', 'PAYROLL_PERIOD_REOPENED',
  'PAYROLL_PAYMENT_RECORDED', 'PAYROLL_PAYMENT_CANCELLED', 'GENERATED', 'SIGNED', 'RETRIED', 'PRUNED',
]
const EVENT_VARIANT: Record<string, BadgeVariant> = { CREATED: 'success', UPDATED: 'info', DELETED: 'danger' }

/** A string shows as is (an empty one as ""), a missing side or null as a dash, anything else (objects, arrays, numbers) as indented JSON text. */
export const show = (v: unknown) => (v == null ? '—' : typeof v === 'string' ? v || '""' : JSON.stringify(v, null, 2))

const BROWSERS: [RegExp, string][] = [[/Edg/, 'Edge'], [/OPR\//, 'Opera'], [/SamsungBrowser/, 'Samsung Internet'], [/Firefox|FxiOS/, 'Firefox'], [/Chrome|CriOS/, 'Chrome'], [/Safari/, 'Safari']]
const SYSTEMS: [RegExp, string][] = [[/iPhone/, 'iPhone'], [/iPad/, 'iPad'], [/Android/, 'Android'], [/Windows/, 'Windows'], [/Macintosh/, 'Mac'], [/Linux/, 'Linux']]

/** `Chrome · Windows` out of a user agent; the agent itself when it names neither (a script, a command). */
export const device = (ua?: string | null) => {
  const names = [BROWSERS, SYSTEMS].map((list) => list.find(([re]) => re.test(ua ?? ''))?.[1]).filter(Boolean)
  return names.length ? names.join(' · ') : ua || '—'
}

/** Who or what the entry is about; the record's id when it has no name of its own. */
function Subject({ entry }: { entry: Row }) {
  const s = entry.subject
  if (!s) return entry.entity_id ? <bdi dir="ltr" className="font-mono text-xs text-muted-foreground">{entry.entity_id}</bdi> : '—'
  return (
    <div className="whitespace-normal">
      <bdi>{s.name}</bdi>
      {(s.code || s.date) && <div className="text-xs text-muted-foreground"><bdi dir="ltr">{[s.code, s.date].filter(Boolean).join(' · ')}</bdi></div>}
    </div>
  )
}

function useLabels() {
  const { t } = useTranslation()
  return {
    event: (e: Row) => t(`audit.event.${e.event}`, { defaultValue: e.event }),
    entity: (e: Row) => t(`audit.entity.${e.entity_type}`, { defaultValue: e.entity_type }),
  }
}

function Details({ entry, onClose }: { entry: Row; onClose: () => void }) {
  const { t } = useTranslation()
  const time = useCairoTime()
  const label = useLabels()
  const sides = (['old_values', 'new_values'] as const).map((k) => [k, (entry[k] ?? {}) as Row] as const)
  const keys = [...new Set(sides.flatMap(([, v]) => Object.keys(v)))]
  return (
    <Sheet open onOpenChange={(o) => !o && onClose()}>
      <SheetContent side="right" className="sm:max-w-[440px]">
        <SheetHeader>
          <SheetTitle>
            {label.event(entry)} · {label.entity(entry)}
          </SheetTitle>
          <SheetDescription>
            {time(entry.occurred_at)} · {entry.user?.name ?? '—'}
          </SheetDescription>
        </SheetHeader>
        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 border-b px-5 py-4 text-sm">
          <dt className="text-muted-foreground">{t('audit.subject')}</dt>
          <dd><Subject entry={entry} /></dd>
          <dt className="text-muted-foreground">{t('console.ip')}</dt>
          <dd><bdi dir="ltr">{entry.ip_address ?? '—'}</bdi></dd>
          <dt className="text-muted-foreground">{t('audit.device')}</dt>
          <dd title={entry.user_agent ?? undefined}><bdi dir="ltr">{device(entry.user_agent)}</bdi></dd>
        </dl>
        <div className="grid flex-1 content-start gap-4 overflow-y-auto overscroll-contain p-5 sm:grid-cols-2">
          {sides.map(([k, values]) => (
            <section key={k} aria-label={t(`audit.${k}`)} className="min-w-0 rounded-lg border p-3">
              <h3 className="mb-2 text-xs font-semibold text-muted-foreground">{t(`audit.${k}`)}</h3>
              {keys.length ? (
                <dl className="space-y-3">
                  {keys.map((key) => (
                    <div key={key}>
                      <dt dir="ltr" className="text-start font-mono text-xs text-muted-foreground">{key}</dt>
                      <dd dir="ltr" className="text-start text-sm break-words whitespace-pre-wrap">{show(values[key])}</dd>
                    </div>
                  ))}
                </dl>
              ) : (
                <p className="text-sm">—</p>
              )}
            </section>
          ))}
        </div>
      </SheetContent>
    </Sheet>
  )
}

export function Actor({ user, className }: { user?: Row | null; className?: string }) {
  return user ? (
    <span className={cn('inline-flex max-w-full items-center gap-2', className)}>
      <UserAvatar name={user.name} size="sm" />
      <span title={user.name} className="min-w-0 truncate font-medium">{user.name}</span>
    </span>
  ) : (
    '—'
  )
}

export function AuditPage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const time = useCairoTime()
  const label = useLabels()
  const { form, setForm, set } = useForm()
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<Row>()
  const canUsers = can('user.view')
  const { data: users = [], err: usersErr } = useApi<Row[]>(canUsers ? USERS : null) // shared with the accounts list
  const qs = new URLSearchParams({ ...Object.fromEntries(Object.entries(form).filter(([, v]) => v)), page: String(page), per_page: String(PER_PAGE) })
  const { rows, total, err, loading } = useList(`/audit-log?${qs}`)
  const f = { values: form, set: (k: string, v: string) => { set(k, v); setPage(1) }, errs: toErrs(err) }
  return (
    <div className="space-y-6">
      <PageHeader title={t('page.audit')} description={t('audit.subtitle')} />
      <Card className="overflow-hidden">
        <div className="space-y-3 border-b p-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            {canUsers && <SelectField name="user_id" label={t('audit.actor')} blank={t('common.all')} options={users.map((u) => [u.id, u.name])} {...f} />}
            <SelectField name="event" label={t('audit.action')} blank={t('common.all')} options={EVENTS.map((e) => [e, t(`audit.event.${e}`)])} {...f} />
            <SelectField name="entity_type" label={t('audit.entityType')} blank={t('common.all')} options={ENTITIES.map((e) => [e, t(`audit.entity.${e}`)])} {...f} />
            <TextField name="from" label={t('audit.from')} type="date" {...f} />
            <TextField name="to" label={t('audit.to')} type="date" {...f} />
          </div>
          {Object.values(form).some(Boolean) && (
            <Button variant="ghost" size="sm" onClick={() => { setForm({}); setPage(1) }}>
              {t('common.clearFilters')}
            </Button>
          )}
          <ErrorBanner err={err} shown={['user_id', 'event', 'entity_type', 'from', 'to']} />
          <ErrorBanner err={usersErr} shown={[]} />
        </div>
        <DataList
          label={t('page.audit')}
          rows={rows}
          rowKey={(r) => r.id}
          title={{ header: t('audit.time'), cell: (r) => <span className="whitespace-nowrap">{time(r.occurred_at)}</span> }}
          status={{ header: t('audit.action'), cell: (r) => <Badge variant={EVENT_VARIANT[r.event] ?? 'neutral'}>{label.event(r)}</Badge> }}
          fields={[
            {
              header: t('audit.actor'),
              cell: (r) => (
                <div className="flex flex-col items-start gap-1">
                  <Actor user={r.user} />
                  {r.on_behalf_of && <span className="text-xs text-muted-foreground">{t('audit.onBehalfOf', { name: r.on_behalf_of.name })}</span>}
                </div>
              ),
            },
            { header: t('audit.entityType'), cell: label.entity, tableFrom: 'md' },
            { header: t('audit.subject'), cell: (r) => <Subject entry={r} /> },
            { header: t('audit.device'), cell: (r) => <bdi dir="ltr" title={r.ip_address ?? undefined} className="text-muted-foreground">{device(r.user_agent)}</bdi>, tableFrom: 'xl' },
          ]}
          actions={(r) => (
            <Button variant="ghost" size="sm" onClick={() => setOpen(r)}>
              {t('audit.details')}
            </Button>
          )}
          loading={loading}
          empty={{ icon: ScrollText, title: t('common.noResults') }}
          page={{ page, pageSize: PER_PAGE, total, onPageChange: setPage }}
        />
      </Card>
      {open && <Details entry={open} onClose={() => setOpen(undefined)} />}
    </div>
  )
}
