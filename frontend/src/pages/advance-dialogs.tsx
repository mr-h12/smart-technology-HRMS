import { useTranslation } from 'react-i18next'
import { type Errs, Field, FormDialog, TextField, cairoToday, asciiDigits, type Row, useMoney } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Input, Textarea } from '@/components/ui/input'
import { Plus, X } from 'lucide-react'
import { ADVANCES, addsUp, type Advance, ledgerPath, sumMoney, previewSchedule, type Repayment, splitEqual } from '@/lib/advances'
import { ApiError } from '@/lib/api'
import { useSave } from '@/lib/query'

const REFUSALS = ['repayment_exceeds_balance', 'employee_not_employed', 'advance_has_repayments', 'date_out_of_range', 'due_date_before_advance', 'advances_override_exceeds_balance']
/** The «الخصم من المرتب» switch: on is the default; off says the advance is repaid in cash. */
function DeductSwitch({ on, set }: { on: boolean; set: (v: boolean) => void }) {
  const { t } = useTranslation()
  return (
    <div className="grid gap-1">
      <label className="flex min-h-tap items-center gap-2 text-sm">
        <input type="checkbox" checked={on} onChange={(e) => set(e.target.checked)} />
        {t('advances.field.deduct')}
      </label>
      {!on && <p className="text-[13px] text-muted-foreground">{t('advances.field.deductOffHint')}</p>}
    </div>
  )
}

const WHOLE = /^\d+$/
const MONEY = /^\d+(\.\d{1,6})?$/
// a whole number goes as a number; anything else goes as typed, so the server's 422 names the field
const whole = (v: string) => (WHOLE.test(v.trim()) ? Number(v) : v.trim())

/** The ledger writes, each refused write turned into this screen's own message: a frozen period names itself, a stale version says it reloaded. */
function useWrite(employeeId: string) {
  const { t } = useTranslation()
  const save = useSave()
  return async (tail: string, method: string, body: unknown) => {
    try {
      return await save(`${ledgerPath(employeeId)}${tail}`, { method, body }, [ADVANCES, '/payroll'])
    } catch (e) {
      if (!(e instanceof ApiError)) throw e
      let message: string | undefined
      if (e.status === 423) {
        const [group = '', start = ''] = (e.details.find((d) => d.field === 'period')?.message ?? '').split(' ')
        message = t('advances.frozen', { group: t(`enum.type.${group}`, { defaultValue: group }), start: `⁦${start}⁩` })
      } else if (e.code === 'concurrency_conflict' || REFUSALS.includes(e.code)) message = t(`advances.error.${e.code}`)
      throw message ? new ApiError(e.code, message, e.status, [], [], [], e.body) : e
    }
  }
}

/** An advance named for the API: by id, or by its day while a day advance has no plan row. */
const target = (a: Advance) => (a.id ? { advance_id: a.id } : { day: a.date })

function Preview({ amounts }: { amounts: string[] | null }) {
  const { t } = useTranslation()
  const money = useMoney()
  if (!amounts) return null
  return (
    <div className="grid gap-1 text-sm">
      <p className="text-muted-foreground">{t('advances.plan.preview')}</p>
      <ol>
        {amounts.map((x, i) => (
          <li key={i} className="flex gap-2">
            <span className="w-5 text-muted-foreground">{i + 1}</span>
            {money(x)}
          </li>
        ))}
      </ol>
    </div>
  )
}

export function AddAdvance({ employeeId }: { employeeId: string }) {
  const { t } = useTranslation()
  const write = useWrite(employeeId)
  const ns = 'add-'
  return (
    <FormDialog
      title={t('advances.add.title')}
      description={t('advances.add.description')}
      trigger={<Button type="button" variant="outline">{t('advances.add.open')}</Button>}
      init={{ date: cairoToday(), amount: '', installments: '1', due_date: '', note: '', deduct: 'true' }}
      validate={(f): Errs => (f.amount.trim() ? {} : { amount: t('advances.error.amount_required') })}
      submit={(f: Row) => write('/advances', 'POST', { date: f.date, amount: asciiDigits(f.amount).trim(), installments: whole(asciiDigits(f.installments)), ...(f.due_date && { due_date: f.due_date }), note: f.note.trim() || null, deduct_from_salary: f.deduct === 'true' })}
      shown={['date', 'amount', 'installments', 'due_date', 'note', 'deduct_from_salary']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="date" ns={ns} type="date" label={t('advances.field.date')} values={values} set={set} errs={errs} />
          <TextField name="amount" ns={ns} label={t('advances.field.amount')} inputMode="decimal" dir="ltr" values={values} set={set} errs={errs} />
          <TextField name="installments" ns={ns} label={t('advances.plan.count')} inputMode="numeric" dir="ltr" values={values} set={set} errs={errs} />
          <TextField name="due_date" ns={ns} type="date" label={t('advances.field.dueDate')} values={values} set={set} errs={errs} />
          <TextField name="note" ns={ns} label={t('advances.field.note')} values={values} set={set} errs={errs} />
          <DeductSwitch on={values.deduct === 'true'} set={(v) => set('deduct', v ? 'true' : '')} />
          <Preview amounts={values.due_date ? splitEqual(asciiDigits(values.amount).trim(), Number(asciiDigits(values.installments).trim())) : null} />
        </>
      )}
    </FormDialog>
  )
}

/** The count of installments, with the schedule the server will derive shown before the save. */
export function PlanDialog({ employeeId, advance: a }: { employeeId: string; advance: Advance }) {
  const { t } = useTranslation()
  const write = useWrite(employeeId)
  return (
    <FormDialog
      title={t('advances.plan.title')}
      trigger={<Button type="button" variant="outline" size="sm">{t('advances.plan.open')}</Button>}
      init={{ installments: String(a.installments), due_date: a.due_date ?? '', deduct: a.deduct_from_salary === false ? '' : 'true' }}
      reloadKey={a.version ?? 0}
      submit={(f: Row) => write('/plan', 'PUT', { ...target(a), installments: whole(asciiDigits(f.installments)), ...(f.due_date && { due_date: f.due_date }), deduct_from_salary: f.deduct === 'true', version: a.version })}
      shown={['installments', 'due_date', 'advance_id', 'day', 'deduct_from_salary']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="installments" ns="plan-" label={t('advances.plan.count')} inputMode="numeric" dir="ltr" values={values} set={set} errs={errs} />
          <TextField name="due_date" ns="plan-" type="date" label={t('advances.field.dueDate')} values={values} set={set} errs={errs} />
          <DeductSwitch on={values.deduct === 'true'} set={(v) => set('deduct', v ? 'true' : '')} />
          {/* ponytail: with a due date the preview splits the whole amount; repayments reach the stored rows only through the last one */}
          <Preview amounts={WHOLE.test(asciiDigits(values.installments).trim()) ? (values.due_date ? splitEqual(a.amount, Number(asciiDigits(values.installments))) : previewSchedule(a, '0', Number(asciiDigits(values.installments)))) : null} />
        </>
      )}
    </FormDialog>
  )
}

export function RepayDialog({ employeeId, advance: a }: { employeeId: string; advance: Advance }) {
  const { t } = useTranslation()
  const write = useWrite(employeeId)
  const ns = 'repay-'
  return (
    <FormDialog
      title={t('advances.repay.title')}
      description={t('advances.repay.description')}
      trigger={<Button type="button" variant="outline" size="sm">{t('advances.repay.open')}</Button>}
      init={{ date: cairoToday(), amount: '', note: '' }}
      reloadKey={a.version ?? 0}
      validate={(f): Errs => (f.amount.trim() ? {} : { amount: t('advances.error.amount_required') })}
      submit={(f: Row) => write('/repayments', 'POST', { ...target(a), date: f.date, amount: asciiDigits(f.amount).trim(), note: f.note.trim() || null })}
      shown={['date', 'amount', 'note', 'advance_id', 'day']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="date" ns={ns} type="date" label={t('advances.field.date')} values={values} set={set} errs={errs} />
          <TextField name="amount" ns={ns} label={t('advances.field.amount')} inputMode="decimal" dir="ltr" values={values} set={set} errs={errs} />
          <TextField name="note" ns={ns} label={t('advances.field.note')} values={values} set={set} errs={errs} />
          <Preview amounts={MONEY.test(asciiDigits(values.amount).trim()) ? previewSchedule(a, asciiDigits(values.amount).trim(), a.installments) : null} />
        </>
      )}
    </FormDialog>
  )
}

/** Deleting a manual advance or a repayment: the reason is required and the row's version goes with it. */
export function DeleteDialog({ employeeId, row, kind }: { employeeId: string; row: Advance | Repayment; kind: 'advance' | 'repayment' }) {
  const { t } = useTranslation()
  const write = useWrite(employeeId)
  const version = row.version
  return (
    <FormDialog
      title={t(`advances.del.${kind}`)}
      trigger={<Button type="button" variant="ghost" size="sm">{t('advances.del.open')}</Button>}
      init={{ reason: '' }}
      reloadKey={version ?? 0}
      footer="advances.del.open"
      destructive
      validate={(f): Errs => (f.reason.trim() ? {} : { reason: t('advances.del.reasonRequired') })}
      submit={(f: Row) => write(`/${kind === 'advance' ? 'advances' : 'repayments'}/${row.id}`, 'DELETE', { reason: f.reason.trim(), version })}
      shown={['reason']}
    >
      {({ values, set, errs }) => (
        <Field name="reason" id={`${kind}-reason`} label={t('advances.del.reason')} errs={errs}>
          {(p) => <Textarea {...p} value={values.reason} onChange={(e) => set('reason', e.target.value)} />}
        </Field>
      )}
    </FormDialog>
  )
}

// 1500.000000 is typed as 1500, 33.330000 as 33.33
const typed = (x: string) => (x.includes('.') ? x.replace(/\.?0+$/, '') : x)

/** HR's own date and amount for every installment of an advance that has stored ones; the total must equal the advance's amount before it saves. */
export function ScheduleDialog({ employeeId, advance: a }: { employeeId: string; advance: Advance & { id: string } }) {
  const { t } = useTranslation()
  const money = useMoney()
  const write = useWrite(employeeId)
  const rows = a.installments_schedule ?? []
  const amountsOf = (f: Row) => (f.amounts as string[]).map((x) => asciiDigits(x).trim())
  return (
    <FormDialog
      title={t('advances.scheduleEdit.title')}
      description={t('advances.scheduleEdit.description')}
      trigger={<Button type="button" variant="outline" size="sm">{t('advances.scheduleEdit.open')}</Button>}
      init={{ dates: rows.map((r) => r.date), amounts: rows.map((r) => typed(r.amount)) }}
      reloadKey={a.version ?? 0}
      disableSave={(f) => !addsUp(amountsOf(f), a.amount) || (f.dates as string[]).some((d) => !d)}
      submit={(f: Row) => write(`/advances/${a.id}/installments`, 'PUT', { installments: (f.dates as string[]).map((due_date, i) => ({ due_date, amount: amountsOf(f)[i] })) })}
      shown={[]}
    >
      {({ values, set }) => {
        const dates = values.dates as string[]
        const amounts = values.amounts as string[]
        const sum = sumMoney(amountsOf(values))
        const ok = addsUp(amountsOf(values), a.amount)
        return (
          <div className="grid gap-2">
            {dates.map((d, i) => (
              <div key={i} className="flex items-center gap-2">
                <Input type="date" dir="ltr" aria-label={t('advances.scheduleEdit.date', { n: i + 1 })} value={d} onChange={(e) => set('dates', dates.map((x, j) => (j === i ? e.target.value : x)))} />
                <Input inputMode="decimal" dir="ltr" aria-label={t('advances.scheduleEdit.amount', { n: i + 1 })} value={amounts[i]} onChange={(e) => set('amounts', amounts.map((x, j) => (j === i ? e.target.value : x)))} />
                <Button type="button" variant="ghost" size="sm" aria-label={t('advances.scheduleEdit.remove', { n: i + 1 })} disabled={dates.length === 1} onClick={() => { set('dates', dates.filter((_, j) => j !== i)); set('amounts', amounts.filter((_, j) => j !== i)) }}>
                  <X aria-hidden className="size-4" />
                </Button>
              </div>
            ))}
            <Button type="button" variant="outline" size="sm" className="justify-self-start" onClick={() => { set('dates', [...dates, '']); set('amounts', [...amounts, '']) }}>
              <Plus aria-hidden className="size-4" />
              {t('advances.scheduleEdit.add')}
            </Button>
            <p className="text-sm" data-testid="schedule-total">
              {t('advances.scheduleEdit.total')}: <bdi dir="ltr">{sum === null ? '—' : money(sum)}</bdi> / <bdi dir="ltr">{money(a.amount)}</bdi>
            </p>
            {!ok && (
              <p role="alert" className="text-[13px] text-destructive">
                {t('advances.scheduleEdit.mismatch', { amount: money(a.amount) })}
              </p>
            )}
          </div>
        )
      }}
    </FormDialog>
  )
}
