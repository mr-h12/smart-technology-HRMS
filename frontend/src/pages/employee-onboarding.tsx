import { UserCheck } from 'lucide-react'
import { toast } from 'sonner'
import { useTranslation } from 'react-i18next'
import { cairoToday, type Errs, ErrorBanner, Field, FormDialog, type Row, SelectField, TextField } from '@/components/form'
import { Badge, type BadgeVariant } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'

export const PROBATION_OUTCOMES = ['confirmed', 'extended', 'ended'] as const

/** The decision as `GET /employees/{id}/probation` returns it. */
export type ProbationReview = { id: string; outcome: (typeof PROBATION_OUTCOMES)[number]; decided_on: string; extended_to: string | null; note: string | null; version: number }

const pathOf = (emp: string) => `/employees/${emp}/probation`
const TONE: Record<ProbationReview['outcome'], BadgeVariant> = { confirmed: 'success', extended: 'warning', ended: 'danger' }

/**
 * Onboarding (التعيين, Release 3 item 6): the 90-day probation review. The «خطاب قبول توظيف» prints from the candidates page (owner
 * 2026-12-09); the documents checklist stays on the documents tab, which lists the kinds still missing. An «ended» decision opens the
 * offboarding case, and a toast says so.
 */
export function Onboarding({ emp, archived }: { emp: Row; archived: boolean }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const decide = can('probation.decide')
  const { data, err, ready } = useApi<{ hire_date: string | null; ends_on: string | null; review: ProbationReview | null }>(pathOf(emp.id), { fresh: true })
  const r = data?.review ?? null
  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('onboarding.title')}</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <ErrorBanner err={err} shown={[]} />
        {!(ready && data) ? (
          !err && <Skeleton className="h-24" />
        ) : (
          <section className="space-y-3" aria-label={t('onboarding.probation')}>
            <h3 className="flex items-center gap-2 text-sm font-semibold"><UserCheck className="size-4" aria-hidden />{t('onboarding.probation')}</h3>
            <dl className="grid gap-3 text-sm sm:grid-cols-3">
              <div><dt className="text-muted-foreground">{t('onboarding.field.hireDate')}</dt><dd className="font-medium"><bdi dir="ltr">{data.hire_date ?? '—'}</bdi></dd></div>
              <div><dt className="text-muted-foreground">{t('onboarding.field.endsOn')}</dt><dd className="font-medium"><bdi dir="ltr">{data.ends_on ?? '—'}</bdi></dd></div>
              <div>
                <dt className="text-muted-foreground">{t('onboarding.field.outcome')}</dt>
                <dd>
                  {r ? (
                    <Badge variant={TONE[r.outcome]}>
                      {t(`onboarding.outcome.${r.outcome}`)}
                      {r.extended_to && <> {t('onboarding.until')} <bdi dir="ltr">{r.extended_to}</bdi></>}
                    </Badge>
                  ) : <Badge variant={data.ends_on && data.ends_on <= cairoToday() ? 'warning' : 'info'}>{t('onboarding.pending')}</Badge>}
                </dd>
              </div>
            </dl>
            {r && (
              <p className="text-sm text-muted-foreground">
                {t('onboarding.decidedOn')} <bdi dir="ltr">{r.decided_on}</bdi>{r.note && <> · {r.note}</>}
              </p>
            )}
            {decide && (
              <div className="flex flex-wrap gap-2">
                {(!archived || r) && <ReviewDialog emp={emp.id} r={r} endsOn={data.ends_on} />}
                {r && <RemoveDialog emp={emp.id} r={r} />}
              </div>
            )}
          </section>
        )}
      </CardContent>
    </Card>
  )
}

function useWrite(emp: string) {
  const save = useSave()
  return (tail: string, method: string, body: unknown) => save<Row>(`${pathOf(emp)}${tail}`, { method, body }, [pathOf(emp)])
}

function ReviewDialog({ emp, r, endsOn }: { emp: string; r: ProbationReview | null; endsOn: string | null }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  const today = cairoToday()
  return (
    <FormDialog
      title={t(r ? 'onboarding.edit.title' : 'onboarding.decide.title')}
      trigger={<Button type="button" variant={r ? 'ghost' : 'outline'}>{t(r ? 'onboarding.edit.open' : 'onboarding.decide.open')}</Button>}
      init={{ outcome: r?.outcome ?? 'confirmed', decided_on: r?.decided_on ?? (endsOn && endsOn < today ? endsOn : today), extended_to: r?.extended_to ?? '', note: r?.note ?? '' }}
      reloadKey={r?.version ?? 0}
      validate={(f): Errs => (f.outcome === 'extended' && !(f.extended_to > f.decided_on) ? { extended_to: t('onboarding.error.extendedTo') } : {})}
      submit={(f) => {
        const body = { outcome: f.outcome, decided_on: f.decided_on, extended_to: f.outcome === 'extended' ? f.extended_to : null, note: f.note.trim() || null }
        return (r ? write(`/${r.id}`, 'PUT', { ...body, version: r.version }) : write('', 'POST', body))
          .then((saved) => { if (saved.offboarding_opened === true) toast.info(t('onboarding.offboardingOpened')) })
      }}
      shown={['outcome', 'decided_on', 'extended_to', 'note']}
    >
      {(f) => (
        <>
          <SelectField name="outcome" label={t('onboarding.field.outcome')} options={PROBATION_OUTCOMES.map((o) => [o, t(`onboarding.outcome.${o}`)])} {...f} />
          <TextField name="decided_on" ns="prob-" type="date" label={t('onboarding.field.decidedOn')} {...f} />
          {f.values.outcome === 'extended' && <TextField name="extended_to" ns="prob-" type="date" label={t('onboarding.field.extendedTo')} {...f} />}
          <Field name="note" id="prob-note" label={t('onboarding.field.note')} errs={f.errs}>
            {(p) => <Textarea {...p} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

function RemoveDialog({ emp, r }: { emp: string; r: ProbationReview }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('onboarding.remove.title')}
      description={t('onboarding.remove.description')}
      trigger={<Button type="button" variant="ghost">{t('onboarding.remove.open')}</Button>}
      init={{}}
      reloadKey={r.version}
      footer="onboarding.remove.open"
      destructive
      submit={() => write(`/${r.id}`, 'DELETE', { version: r.version })}
      shown={[]}
    >
      {() => null}
    </FormDialog>
  )
}
