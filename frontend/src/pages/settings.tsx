import { Bus, CalendarDays, CalendarOff, House, MapPin, Package, ShieldCheck, SlidersHorizontal, TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { PageHeader } from '@/components/common/PageHeader'
import { ErrorBanner, type Row, stopAtMissingPeriod, TextField, toErrs, useForm } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { CustodyKindsTab } from './custody-kinds'
import { HolidaysTab } from './holidays'
import { InsuranceTab } from './insurance-amounts'
import { FaresTab, LeaveTypesTab, ResidencesTab, SitesTab } from './sites'
import { WarningTemplatesTab } from './warning-templates'

const GROUPS: [string, string[]][] = [
  ['time', ['month_days', 'day_hours', 'overtime_multiplier', 'tower_transport_divisor', 'night_shift_window_minutes']],
  ['overtimeApproval', ['overtime_needs_approval_engineer', 'overtime_needs_approval_permanent_worker', 'overtime_needs_approval_day_laborer']],
  ['lateness', ['lateness_multiplier_office', 'lateness_multiplier_engineer', 'lateness_multiplier_permanent_worker', 'lateness_multiplier_day_laborer', 'office_grace_minutes', 'late_permission_max_minutes', 'late_permission_max_per_month', 'early_leave_permission_max_minutes', 'early_leave_permission_max_per_month', 'early_leave_hr_signs_office']],
  ['advanceLimit', ['advance_limit_percent_same_period', 'advance_limit_percent_installments']],
  ['missedPunch', ['missed_punch_deduction_days']],
  ['schedule', ['office_shift_start', 'office_shift_end', 'worker_shift_start', 'worker_shift_end', 'manager_yesterday_until', 'weekly_off_office', 'weekly_off_field']],
  ['leave', ['leave_days_under_one_year', 'leave_days_one_year_plus', 'leave_casual_days', 'leave_days_under_one_year_2027', 'leave_days_one_year_plus_2027', 'leave_days_casual_2027', 'leave_annual_notice_days', 'sick_leave_pay_percent', 'leave_cashout_min_years', 'leave_cashout_day_value_office', 'leave_cashout_day_value_engineer', 'leave_cashout_day_value_permanent_worker']],
  ['reminders', ['reminder_days_contract_end', 'reminder_days_probation_end', 'reminder_days_document_expiry', 'probation_days', 'notification_overdue_working_days']],
  ['company', ['company_insurance_number']],
]
const KEYS = GROUPS.flatMap(([, keys]) => keys)
const INTEGER = ['month_days', 'night_shift_window_minutes', 'office_grace_minutes', 'leave_days_under_one_year', 'leave_days_one_year_plus', 'leave_casual_days', 'leave_days_under_one_year_2027', 'leave_days_one_year_plus_2027', 'leave_days_casual_2027', 'leave_annual_notice_days', 'sick_leave_pay_percent', 'leave_cashout_min_years', 'company_insurance_number', 'late_permission_max_minutes', 'late_permission_max_per_month', 'early_leave_permission_max_minutes', 'early_leave_permission_max_per_month', 'advance_limit_percent_same_period', 'advance_limit_percent_installments', 'reminder_days_contract_end', 'reminder_days_probation_end', 'reminder_days_document_expiry', 'probation_days', 'notification_overdue_working_days']
const DAYS = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday']

/** The business-rule settings: loads them fresh (never from the cache), then shows the form, which stays open if a later refetch fails. */
function RulesTab() {
  const { t } = useTranslation()
  const { data, err, ready } = useApi<Row>('/settings', { fresh: true })
  return (
    <Card>
      <CardHeader>
        <div>
          <CardTitle>{t('settings.tab.rules')}</CardTitle>
          <CardDescription>{t('settings.desc.rules')}</CardDescription>
        </div>
      </CardHeader>
      {ready && data ? (
        <RulesForm initial={data} loadErr={err} />
      ) : (
        <CardContent className="space-y-6">
          <ErrorBanner err={err} shown={[]} />
          {!err && <TableSkeleton rows={4} />}
        </CardContent>
      )}
    </Card>
  )
}

/** One form; values stay strings, weekly-off days are a comma list. It starts from the loaded settings and keeps its own `saved` baseline after a save. */
function RulesForm({ initial, loadErr }: { initial: Row; loadErr?: unknown }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('setting.manage')
  const send = useSave()
  const [saved, setSaved] = useState(initial)
  const { form, setForm, set } = useForm(initial)
  const [err, setErr] = useState<unknown>()
  const [busy, setBusy] = useState(false)
  const dirty = JSON.stringify(form) !== JSON.stringify(saved)
  const errs = toErrs(err)
  function save(e: React.MouseEvent<HTMLElement>) {
    if (stopAtMissingPeriod(e.currentTarget)) return
    setBusy(true)
    setErr(undefined)
    send<Row>('/settings', { method: 'PUT', body: form })
      .then((d) => { setSaved(d); setForm(d); toast.success(t('common.saved')) }, setErr)
      .finally(() => setBusy(false))
  }
  const days = (k: string) => (form[k] ? form[k].split(',') : []) as string[]
  const field = (k: string) =>
    k.startsWith('overtime_needs_approval_') || k === 'early_leave_hr_signs_office' ? (
      // a switch: '1' the site manager's overtime waits for HR, '0' it counts at once (owner, 2026-12-04); '1' HR signs office
      // staff's early-leave permissions for them, '0' the line stays blank for a pen (owner, 2026-12-06)
      <label key={k} className="flex min-h-tap items-center gap-2 text-sm">
        <input type="checkbox" checked={form[k] === '1'} onChange={(e) => set(k, e.target.checked ? '1' : '0')} />
        {t(`rule.${k}`)}
      </label>
    ) : k.startsWith('weekly_off_') ? (
      <fieldset key={k} aria-describedby={errs[k] ? `${k}-err` : undefined} className="flex flex-col gap-1.5">
        <legend className="mb-1.5 text-[13px] font-medium leading-none text-foreground">{t(`rule.${k}`)}</legend>
        <div className="flex flex-wrap gap-x-4 gap-y-2">
          {DAYS.map((d) => (
            <label key={d} className="flex min-h-tap items-center gap-2 text-sm">
              <input type="checkbox" checked={days(k).includes(d)} onChange={(e) => set(k, (e.target.checked ? [...days(k), d] : days(k).filter((x) => x !== d)).join(','))} />
              {t(`weekday.${d}`)}
            </label>
          ))}
        </div>
        {errs[k] && <p id={`${k}-err`} className="text-[13px] text-destructive">{errs[k]}</p>}
      </fieldset>
    ) : (
      <TextField
        key={k}
        name={k}
        label={t(`rule.${k}`)}
        {...(k.endsWith('_shift_start') || k.endsWith('_shift_end') || k === 'manager_yesterday_until' ? { type: 'time' } : { inputMode: INTEGER.includes(k) ? 'numeric' : 'decimal' })}
        values={form}
        set={set}
        errs={errs}
      />
    )
  return (
    <>
      <CardContent className="space-y-6">
        <ErrorBanner err={loadErr} shown={[]} />
        <ErrorBanner err={err} shown={KEYS} />
        {GROUPS.map(([group, keys]) => (
          <fieldset key={group} disabled={!manage}>
            <legend className="mb-3 text-sm font-semibold">{t(`rule.group.${group}`)}</legend>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{keys.map(field)}</div>
          </fieldset>
        ))}
      </CardContent>
      {manage && (
        <CardFooter className="justify-end">
          <Button type="button" disabled={!dirty || busy} onClick={save}>
            {t('common.saveChanges')}
          </Button>
        </CardFooter>
      )}
    </>
  )
}

const TABS = [
  { value: 'sites', key: 'settings.tab.sites', icon: MapPin, ability: 'site.view.all', Body: SitesTab },
  { value: 'residences', key: 'settings.tab.residences', icon: House, ability: 'site.view.all', Body: ResidencesTab },
  { value: 'leave-types', key: 'settings.tab.leaveTypes', icon: CalendarOff, ability: 'site.view.all', Body: LeaveTypesTab },
  { value: 'fares', key: 'settings.tab.fares', icon: Bus, ability: 'site.view.all', Body: FaresTab },
  { value: 'holidays', key: 'settings.tab.holidays', icon: CalendarDays, ability: 'attendance.view', Body: HolidaysTab },
  { value: 'custody-kinds', key: 'settings.tab.custodyKinds', icon: Package, ability: 'custody.view.all', Body: CustodyKindsTab },
  { value: 'warning-templates', key: 'settings.tab.warningTemplates', icon: TriangleAlert, ability: 'warning.view.all', Body: WarningTemplatesTab },
  { value: 'insurance', key: 'settings.tab.insurance', icon: ShieldCheck, ability: 'payroll.view', Body: InsuranceTab },
  { value: 'rules', key: 'settings.tab.rules', icon: SlidersHorizontal, ability: 'setting.view', Body: RulesTab },
]
/** One page of tabs synced to `?tab=`; a missing, unknown or hidden tab shows the first visible one. */
export function SettingsPage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const [params, setParams] = useSearchParams()
  const tabs = TABS.filter((x) => can(x.ability))
  const tab = (tabs.find((x) => x.value === params.get('tab')) ?? tabs[0])?.value
  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.settings')} description={t('settings.subtitle')} />
      {tab && (
        <Tabs value={tab} onValueChange={(v) => setParams({ tab: v }, { replace: true })}>
          <TabsList className="sm:h-auto sm:flex-wrap">
            {tabs.map(({ value, key, icon: Icon }) => (
              <TabsTrigger key={value} value={value}>
                <Icon className="size-4" aria-hidden /> {t(key)}
              </TabsTrigger>
            ))}
          </TabsList>
          {tabs.map(({ value, Body }) => (
            <TabsContent key={value} value={value}>
              <Body />
            </TabsContent>
          ))}
        </Tabs>
      )}
    </div>
  )
}
