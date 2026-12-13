import { CalendarOff, Lock, UserCheck } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { Alert } from '@/components/common/Alert'
import { EmptyState } from '@/components/common/EmptyState'
import { StatusBadge } from '@/components/common/StatusBadge'
import { cairoToday, ErrorBanner, Field, localName } from '@/components/form'
import { TableSkeleton } from '@/components/layout/PageSkeleton'
import { Button } from '@/components/ui/button'
import { Card, CardDescription, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'

const BASE = '/attendance/missed-punches'
const CHOICES = ['absent', 'mission', 'forgot'] as const
type Choice = (typeof CHOICES)[number]

export type MissedRow = {
  employee: { id: string; code: number; name_ar: string; name_en: string | null }
  kind: 'none' | 'half'
  in_time: string | null
  out_time: string | null
  shift: { start: string; end: string }
  day_version: number | null
  decision: { choice: Choice; note: string | null; deduction_days: string } | null
}
export type MissedList = { date: string; is_off_day: boolean; period: { start: string; end: string; is_locked: boolean }; deductions: { none: string; half: string }; rows: MissedRow[] }

/** A decimal string as typed: trailing zeros dropped ('0.250000' → '0.25'), never parsed into a float. */
const days = (d: string) => (d.includes('.') ? d.replace(/0+$/, '').replace(/\.$/, '') : d)

/**
 * The daily «لم يبصم» list (F5): office staff with no punch or half a punch on a date, and HR's choice per row or for the ticked
 * rows: absent, mission (with an optional note) or forgot to punch. The server decides who is listed and what each choice writes;
 * a choice can change until the period locks. Only HR (attendance view and edit at all scope) reaches it.
 */
export function MissedPunchTab({ date, onDate }: { date: string; onDate: (d: string) => void }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const edit = can('attendance.edit.all')
  const save = useSave()
  const { data, err, loading } = useApi<MissedList>(`${BASE}?${new URLSearchParams({ date })}`, { fresh: true })
  const [ticked, setTicked] = useState<Set<string>>(new Set())
  const [notes, setNotes] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const [actErr, setActErr] = useState<unknown>()
  const rows = data?.date === date ? data.rows : []
  const name = (r: MissedRow) => localName(r.employee, i18n.language)
  const note = (r: MissedRow) => notes[r.employee.id] ?? r.decision?.note ?? ''

  const decide = (choice: Choice, chosen: MissedRow[]) => {
    setBusy(true)
    setActErr(undefined)
    const body = { date, rows: chosen.map((r) => ({ employee_id: r.employee.id, choice, note: note(r) || null, version: r.day_version })) }
    save(BASE, { body }, [BASE])
      .then(() => { setTicked(new Set()); setNotes({}); toast.success(t('attendance.missed.saved')) }, setActErr)
      .finally(() => setBusy(false))
  }
  const toggle = (id: string, on: boolean) => setTicked((s) => {
    const next = new Set(s)
    if (on) next.add(id)
    else next.delete(id)
    return next
  })
  const label = (c: Choice, r?: MissedRow) =>
    c === 'forgot' && r ? t('attendance.missed.forgotDays', { days: days(r.decision?.choice === 'forgot' ? r.decision.deduction_days : data!.deductions[r.kind]) }) : t(`attendance.missed.choice.${c}`)
  const punch = (r: MissedRow) =>
    r.kind === 'none' ? '—' : r.in_time ? t('attendance.missed.inOnly', { time: r.in_time }) : t('attendance.missed.outOnly', { time: r.out_time })
  const chosen = rows.filter((r) => ticked.has(r.employee.id))
  const locked = !!data?.period.is_locked

  return (
    <Card className="grid gap-4 p-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="space-y-1">
          <CardTitle>{t('attendance.missed.title')}</CardTitle>
          <CardDescription>{t('attendance.missed.desc')}</CardDescription>
        </div>
        <div className="w-48">
          <Field name="missed_date" label={t('attendance.missed.date')} errs={{}}>
            {(p) => <Input {...p} type="date" dir="ltr" max={cairoToday()} value={date} onChange={(e) => e.target.value && onDate(e.target.value)} />}
          </Field>
        </div>
      </div>
      {data && !data.is_off_day && !locked && (
        <p className="text-sm text-muted-foreground">{t('attendance.missed.deductions', { none: days(data.deductions.none), half: days(data.deductions.half) })}</p>
      )}
      <ErrorBanner err={err ?? actErr} shown={[]} />
      {loading ? (
        <TableSkeleton rows={4} />
      ) : data?.is_off_day ? (
        <Alert tone="neutral" icon={CalendarOff}>{t('attendance.missed.offDay')}</Alert>
      ) : locked ? (
        <Alert tone="neutral" icon={Lock}>{t('attendance.missed.locked')}</Alert>
      ) : data && !rows.length ? (
        <EmptyState icon={UserCheck} title={t('attendance.missed.empty')} />
      ) : data && (
        <>
          {edit && (
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-sm text-muted-foreground">{t('attendance.missed.bulk', { count: chosen.length })}</span>
              {CHOICES.map((c) => (
                <Button key={c} type="button" size="sm" variant="outline" disabled={busy || !chosen.length} onClick={() => decide(c, chosen)}>{label(c)}</Button>
              ))}
            </div>
          )}
          <Table aria-label={t('attendance.missed.table', { date })}>
            <TableHeader>
              <TableRow>
                {edit && (
                  <TableHead className="w-10">
                    <input type="checkbox" aria-label={t('attendance.missed.selectAll')} className={cn(FOCUS, 'size-4 accent-primary')} checked={chosen.length === rows.length}
                      onChange={(e) => setTicked(new Set(e.target.checked ? rows.map((r) => r.employee.id) : []))} />
                  </TableHead>
                )}
                <TableHead>{t('attendance.missed.code')}</TableHead>
                <TableHead>{t('attendance.employee')}</TableHead>
                <TableHead>{t('attendance.missed.punch')}</TableHead>
                <TableHead>{t('attendance.missed.decision')}</TableHead>
                <TableHead>{t('attendance.missed.note')}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((r) => (
                <TableRow key={r.employee.id}>
                  {edit && (
                    <TableCell>
                      <input type="checkbox" aria-label={t('attendance.missed.select', { name: name(r) })} className={cn(FOCUS, 'size-4 accent-primary')}
                        checked={ticked.has(r.employee.id)} onChange={(e) => toggle(r.employee.id, e.target.checked)} />
                    </TableCell>
                  )}
                  <TableCell className="tabular-nums">{r.employee.code}</TableCell>
                  <TableCell className="font-medium">{name(r)}</TableCell>
                  <TableCell>
                    <div className="flex flex-col gap-1">
                      <StatusBadge variant={r.kind === 'none' ? 'warning' : 'info'} label={t(`attendance.missed.kind.${r.kind}`)} />
                      <span className="text-xs text-muted-foreground"><bdi>{punch(r)}</bdi></span>
                    </div>
                  </TableCell>
                  <TableCell>
                    {edit ? (
                      <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('attendance.missed.decision')}>
                        {CHOICES.map((c) => (
                          <Button key={c} type="button" size="sm" variant={r.decision?.choice === c ? 'default' : 'outline'} aria-pressed={r.decision?.choice === c}
                            aria-label={t('attendance.missed.choiceFor', { choice: t(`attendance.missed.choice.${c}`), name: name(r) })} disabled={busy} onClick={() => decide(c, [r])}>
                            {label(c, r)}
                          </Button>
                        ))}
                      </div>
                    ) : (
                      <StatusBadge variant={r.decision ? 'default' : 'neutral'} label={r.decision ? label(r.decision.choice, r) : t('attendance.missed.undecided')} />
                    )}
                  </TableCell>
                  <TableCell>
                    <Input aria-label={t('attendance.missed.noteFor', { name: name(r) })} maxLength={500} disabled={!edit} value={note(r)}
                      onChange={(e) => setNotes((n) => ({ ...n, [r.employee.id]: e.target.value }))} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </>
      )}
    </Card>
  )
}
