import { DoorOpen, FileText } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { EmptyState } from '@/components/common/EmptyState'
import { cairoToday, type Errs, ErrorBanner, Field, FormDialog, type Row, SelectField, TextField } from '@/components/form'
import { canUsePdf, PdfPanel, type PdfType } from '@/components/PdfPanel'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { round2 } from '@/lib/advances'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import type { CustodyItem } from './employee-custody'

export const OFFBOARDING_KINDS = ['resignation', 'termination', 'contract_end'] as const

/** The case as `GET /employees/{id}/offboarding` returns it. */
export type OffboardingCase = {
  id: string; kind: (typeof OFFBOARDING_KINDS)[number]; submitted_on: string; last_day: string; reason: string | null
  eos_amount: string | null; eos_note: string | null; cleared_on: string | null; version: number
}
type OpenItem = { kind: 'leave_request' | 'advance_balance' | 'wage_proposal'; id: string; amount?: string }
type Summary = {
  custody_held: CustodyItem[]; open_items: OpenItem[]; hire_date: string | null
  service: { years: number; months: number; days: number } | null; last_wage: string | null; eos_suggested: string | null
}

const pathOf = (emp: string) => `/employees/${emp}/offboarding`
const money = (v: string | null) => (v === null ? '—' : Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

/**
 * The employee's offboarding (إنهاء الخدمة, Release 3 item 4): one case from the resignation (or the company's decision, or the
 * contract's end) to the last day. It lists what must be settled first, gates the clearance on the custody, suggests the end-of-service
 * bonus (HR settles the figure), saves the last day as the termination date and prints «إستقالة», «شهادة إخلاء طرف» and
 * «مكافأة نهاية الخدمة».
 */
export function Offboarding({ emp }: { emp: Row }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('offboarding.manage')
  const { data, err, ready } = useApi<{ case: OffboardingCase | null; summary: Summary | null }>(pathOf(emp.id), { fresh: true })
  const c = data?.case ?? null
  const s = data?.summary ?? null
  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('offboarding.title')}</CardTitle>
        {manage && ready && data && !c && <CaseDialog emp={emp.id} />}
      </CardHeader>
      <CardContent className="space-y-4">
        <ErrorBanner err={err} shown={[]} />
        {!(ready && data) ? (
          !err && <Skeleton className="h-40" />
        ) : !c || !s ? (
          <EmptyState icon={DoorOpen} title={t('offboarding.empty')} />
        ) : (
          <>
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
              <Item label={t('offboarding.field.kind')}>{t(`offboarding.kind.${c.kind}`)}</Item>
              <Item label={t('offboarding.field.submittedOn')}><bdi dir="ltr">{c.submitted_on}</bdi></Item>
              <Item label={t('offboarding.field.lastDay')}><bdi dir="ltr">{c.last_day}</bdi></Item>
              <Item label={t('offboarding.field.reason')}>{c.reason ?? '—'}</Item>
              <Item label={t('offboarding.field.service')}>
                {s.service ? serviceLength(t, s.service) : '—'}
                {s.hire_date && <> · <bdi dir="ltr">{s.hire_date}</bdi></>}
              </Item>
              <Item label={t('offboarding.field.lastWage')}><bdi dir="ltr">{money(s.last_wage)}</bdi></Item>
              <Item label={t('offboarding.field.eosSuggested')}><bdi dir="ltr">{money(s.eos_suggested)}</bdi></Item>
              <Item label={t('offboarding.field.eosAmount')}>
                <bdi dir="ltr">{money(c.eos_amount)}</bdi>{c.eos_note && <span className="text-muted-foreground"> · {c.eos_note}</span>}
              </Item>
            </dl>

            <section className="space-y-2" aria-label={t('offboarding.settle')}>
              <h3 className="text-sm font-semibold">{t('offboarding.settle')}</h3>
              <ul className="space-y-1 text-sm">
                <li>
                  {s.custody_held.length === 0
                    ? <Badge variant="success">{t('offboarding.custodyBack')}</Badge>
                    : <><Badge variant="warning">{t('offboarding.custodyHeld', { count: s.custody_held.length })}</Badge> <span className="text-muted-foreground">{s.custody_held.map((i) => i.description).join(t('common.listSeparator'))}</span></>}
                </li>
                {s.open_items.length === 0
                  ? <li><Badge variant="success">{t('offboarding.noOpenItems')}</Badge></li>
                  : s.open_items.map((i) => (
                    <li key={`${i.kind}-${i.id}`}>
                      <Badge variant="warning">{t(`offboarding.openItem.${i.kind}`)}</Badge>
                      {i.amount && <> <bdi dir="ltr">{money(i.amount)}</bdi></>}
                    </li>
                  ))}
                <li>
                  {c.cleared_on
                    ? <Badge variant="success">{t('offboarding.clearedOn')} <bdi dir="ltr">{c.cleared_on}</bdi></Badge>
                    : <Badge variant="info">{t('offboarding.notCleared')}</Badge>}
                </li>
              </ul>
            </section>

            <div className="flex flex-wrap gap-2">
              {c.kind === 'resignation' && <FormButton type="resignation_letter" c={c} name={String(emp.name_ar)} />}
              {c.cleared_on && <FormButton type="clearance" c={c} name={String(emp.name_ar)} />}
              {c.eos_amount !== null && <FormButton type="end_of_service_bonus" c={c} name={String(emp.name_ar)} />}
            </div>
            {manage && (
              <div className="flex flex-wrap gap-2 border-t pt-4">
                <CaseDialog emp={emp.id} c={c} />
                <BonusDialog emp={emp.id} c={c} suggested={s.eos_suggested} />
                {c.cleared_on
                  ? <Confirm emp={emp.id} c={c} kind="unclear" />
                  : s.custody_held.length === 0 && <ClearDialog emp={emp.id} c={c} />}
                {emp.termination_date !== c.last_day && <Confirm emp={emp.id} c={c} kind="terminate" />}
                <Confirm emp={emp.id} c={c} kind="remove" />
              </div>
            )}
          </>
        )}
      </CardContent>
    </Card>
  )
}

function Item({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="font-medium">{children}</dd>
    </div>
  )
}

function useWrite(emp: string) {
  const save = useSave()
  return (tail: string, method: string, body: unknown) => save<Row>(`${pathOf(emp)}${tail}`, { method, body }, [pathOf(emp), `/employees/${emp}`])
}

function CaseDialog({ emp, c }: { emp: string; c?: OffboardingCase }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  const ns = c ? `off-${c.id}-` : 'off-new-'
  return (
    <FormDialog
      title={t(c ? 'offboarding.edit.title' : 'offboarding.open.title')}
      trigger={<Button type="button" variant="outline">{t(c ? 'offboarding.edit.open' : 'offboarding.open.open')}</Button>}
      init={{ kind: c?.kind ?? 'resignation', submitted_on: c?.submitted_on ?? cairoToday(), last_day: c?.last_day ?? cairoToday(), reason: c?.reason ?? '' }}
      reloadKey={c?.version ?? 0}
      validate={(f): Errs => (f.last_day && f.last_day < f.submitted_on ? { last_day: t('offboarding.error.lastDay') } : {})}
      submit={(f) => {
        const body = { kind: f.kind, submitted_on: f.submitted_on, last_day: f.last_day, reason: f.reason.trim() || null }
        return c ? write(`/${c.id}`, 'PUT', { ...body, version: c.version }) : write('', 'POST', body)
      }}
      shown={['kind', 'submitted_on', 'last_day', 'reason']}
    >
      {(f) => (
        <>
          <SelectField name="kind" label={t('offboarding.field.kind')} options={OFFBOARDING_KINDS.map((k) => [k, t(`offboarding.kind.${k}`)])} {...f} />
          <TextField name="submitted_on" ns={ns} type="date" label={t('offboarding.field.submittedOn')} {...f} />
          <TextField name="last_day" ns={ns} type="date" label={t('offboarding.field.lastDay')} {...f} />
          <Field name="reason" id={`${ns}reason`} label={t('offboarding.field.reason')} errs={f.errs}>
            {(p) => <Textarea {...p} maxLength={500} value={f.values.reason} onChange={(e) => f.set('reason', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

function BonusDialog({ emp, c, suggested }: { emp: string; c: OffboardingCase; suggested: string | null }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  const start = c.eos_amount ?? suggested
  return (
    <FormDialog
      title={t('offboarding.bonus.title')}
      description={suggested !== null ? t('offboarding.bonus.suggested', { amount: money(suggested) }) : t('offboarding.bonus.noSuggestion')}
      trigger={<Button type="button" variant="outline">{t('offboarding.bonus.open')}</Button>}
      init={{ eos_amount: start === null ? '' : round2(start), eos_note: c.eos_note ?? '' }}
      reloadKey={c.version}
      validate={(f): Errs => (f.eos_amount === '' || /^\d+(\.\d{1,2})?$/.test(f.eos_amount) ? {} : { eos_amount: t('offboarding.error.amount') })}
      submit={(f) => write(`/${c.id}`, 'PUT', { eos_amount: f.eos_amount === '' ? null : f.eos_amount, eos_note: f.eos_note.trim() || null, version: c.version })}
      shown={['eos_amount', 'eos_note']}
    >
      {(f) => (
        <>
          <TextField name="eos_amount" ns={`bonus-${c.id}-`} dir="ltr" inputMode="decimal" label={t('offboarding.field.eosAmount')} {...f} />
          <TextField name="eos_note" ns={`bonus-${c.id}-`} maxLength={500} label={t('offboarding.field.eosNote')} {...f} />
        </>
      )}
    </FormDialog>
  )
}

function ClearDialog({ emp, c }: { emp: string; c: OffboardingCase }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('offboarding.clear.title')}
      description={t('offboarding.clear.description')}
      trigger={<Button type="button">{t('offboarding.clear.open')}</Button>}
      init={{ cleared_on: c.last_day < cairoToday() ? c.last_day : cairoToday() }}
      reloadKey={c.version}
      submit={(f) => write(`/${c.id}/clearance`, 'POST', { cleared_on: f.cleared_on, version: c.version })}
      shown={['cleared_on']}
    >
      {(f) => <TextField name="cleared_on" ns={`clear-${c.id}-`} type="date" label={t('offboarding.field.clearedOn')} {...f} />}
    </FormDialog>
  )
}

/** A confirmation without fields: undo the clearance, save the last day as the termination date, or remove the case. */
function Confirm({ emp, c, kind }: { emp: string; c: OffboardingCase; kind: 'unclear' | 'terminate' | 'remove' }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  const call = { unclear: ['/clearance', 'DELETE'], terminate: ['/terminate', 'POST'], remove: ['', 'DELETE'] }[kind]
  return (
    <FormDialog
      title={t(`offboarding.${kind}.title`)}
      description={t(`offboarding.${kind}.description`, { date: c.last_day })}
      trigger={<Button type="button" variant={kind === 'terminate' ? 'default' : 'ghost'}>{t(`offboarding.${kind}.open`)}</Button>}
      init={{}}
      reloadKey={c.version}
      footer={`offboarding.${kind}.open`}
      destructive={kind === 'remove'}
      submit={() => write(`/${c.id}${call[0]}`, call[1], { version: c.version })}
      shown={[]}
    >
      {() => null}
    </FormDialog>
  )
}

/** «سنة واحدة وشهران»: only the parts that are not zero, each in its Arabic number form (owner 2026-12-14). */
export function serviceLength(t: (key: string, o?: Record<string, unknown>) => string, s: { years: number; months: number; days: number }): string {
  const parts = ([['serviceYears', s.years], ['serviceMonths', s.months], ['serviceDays', s.days]] as const)
    .filter(([, n]) => n > 0).map(([key, n]) => t(`offboarding.${key}`, { count: n }))
  return parts.length ? parts.join(t('offboarding.serviceAnd')) : t('offboarding.serviceNone')
}

const FORM_TITLE: Record<'resignation_letter' | 'clearance' | 'end_of_service_bonus', string> = {
  resignation_letter: 'hrForms.resignation', clearance: 'hrForms.clearance', end_of_service_bonus: 'hrForms.endOfServiceBonus',
}

function FormButton({ type, c, name }: { type: Extract<PdfType, 'resignation_letter' | 'clearance' | 'end_of_service_bonus'>; c: OffboardingCase; name: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  if (!canUsePdf(can, 'view', type)) return null
  return (
    <Dialog>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" size="sm"><FileText aria-hidden />{t(FORM_TITLE[type])}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(FORM_TITLE[type])}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi></DialogDescription>
        </DialogHeader>
        <DialogBody><PdfPanel type={type} subject={c.id} /></DialogBody>
      </DialogContent>
    </Dialog>
  )
}
