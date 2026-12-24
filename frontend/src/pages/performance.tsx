import { ListChecks, Plus, Star } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { PageHeader } from '@/components/common/PageHeader'
import { RowActions } from '@/components/common/RowActions'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, type Errs, Field, FormDialog, localName, type Row, SelectField, selectCls, TextField } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { cn } from '@/lib/utils'
import { ListCard } from './sites'

export type Cycle = { id: string; year: number; half: 1 | 2; start: string; end: string; status: 'open' | 'closed'; approved: number; submitted: number; version: number }
export type Criterion = { id: string; name_ar: string; name_en: string | null; sort: number; active: boolean; version: number }
type Status = 'draft' | 'submitted' | 'returned' | 'approved'
export type Review = {
  id: string; employee_id: string; status: Status; scores: { criterion_id: string; name_ar: string; name_en: string | null; score: number }[]; score: string
  note: string | null; return_reason: string | null; edit_reason: string | null; rater_id: string; rater_name: string; version: number
}
export type RosterRow = { employee: { id: string; code: number; name_ar: string; name_en: string | null; type: string }; review: Review | null; rated_by_other: boolean }
type Roster = { cycle: Cycle & { reference_date: string }; items: RosterRow[] }

const PATH = '/performance'
const TONE: Record<Status, 'neutral' | 'info' | 'warning' | 'success'> = { draft: 'neutral', submitted: 'info', returned: 'warning', approved: 'success' }
const toastErr = (e: unknown) => toast.error(e instanceof Error ? e.message : String(e))
const SCORES = ['1', '2', '3', '4', '5'] as const

/**
 * `/performance` «تقييم الأداء» (owner, 2026-12-15): half-year cycles; the site manager rates the engineers and permanent workers they reach
 * and submits to HR, who approves or returns with a reason; HR rates anyone (office staff too) and edits any review, an approved one with
 * a reason; the CEO reads. Day laborers are not rated. URL state `?cycle=`.
 */
export function PerformancePage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const hr = can('performance.manage')
  const [params, setParams] = useSearchParams()
  const { data: cycles, err, ready } = useApi<{ items: Cycle[] }>(`${PATH}/cycles`)
  const list = cycles?.items ?? []
  const cycle = list.find((c) => c.id === params.get('cycle')) ?? list[0]
  const label = (c: Cycle) => t('performance.cycleName', { half: t(`performance.half.${c.half}`), year: c.year })
  return (
    <div className="space-y-6">
      <PageHeader title={t('performance.page')} description={t('performance.description')} />
      <div className="flex flex-wrap items-end gap-2">
        {list.length > 0 && cycle && (
          <select aria-label={t('performance.cycle')} value={cycle.id} onChange={(e) => setParams({ cycle: e.target.value }, { replace: true })} className={cn(selectCls, 'w-full sm:w-72')}>
            {list.map((c) => <option key={c.id} value={c.id}>{label(c)}</option>)}
          </select>
        )}
        {hr && <OpenCycleDialog onOpened={(id) => setParams({ cycle: id }, { replace: true })} />}
        {hr && cycle && <CycleStatusButton cycle={cycle} />}
        {hr && <CriteriaDialog />}
      </div>
      <div data-tour="performance-list">
        {cycle ? (
          <RosterCard key={cycle.id} cycle={cycle} title={label(cycle)} />
        ) : (
          <ListCard title={t('performance.list')} description={t(hr ? 'performance.noCycleHr' : 'performance.noCycle')} err={err} loading={!ready} empty icon={Star}>{null}</ListCard>
        )}
      </div>
    </div>
  )
}

function OpenCycleDialog({ onOpened }: { onOpened: (id: string) => void }) {
  const { t } = useTranslation()
  const save = useSave()
  const now = new Date()
  return (
    <FormDialog
      title={t('performance.openCycle')}
      trigger={<Button type="button" variant="outline" size="sm"><Plus aria-hidden />{t('performance.openCycle')}</Button>}
      init={{ year: String(now.getFullYear()), half: now.getMonth() < 6 ? '1' : '2' }}
      validate={(f): Errs => (/^\d{4}$/.test(f.year) && Number(f.year) >= 2026 ? {} : { year: t('performance.error.year') })}
      submit={(f) => save<Cycle>(`${PATH}/cycles`, { body: { year: Number(f.year), half: Number(f.half) } }, [`${PATH}/cycles`]).then((c) => onOpened(c.id))}
      shown={['year', 'half']}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField name="year" ns="cycle-" dir="ltr" inputMode="numeric" label={t('performance.field.year')} {...f} />
          <SelectField name="half" label={t('performance.field.half')} options={[['1', t('performance.half.1')], ['2', t('performance.half.2')]]} {...f} />
        </div>
      )}
    </FormDialog>
  )
}

function CycleStatusButton({ cycle }: { cycle: Cycle }) {
  const { t } = useTranslation()
  const save = useSave()
  const open = cycle.status === 'open'
  const set = () =>
    save(`${PATH}/cycles/${cycle.id}`, { method: 'PATCH', body: { status: open ? 'closed' : 'open', version: cycle.version } }, [`${PATH}/cycles`, `${PATH}/cycles/${cycle.id}/roster`])
      .then(() => toast.success(t(open ? 'performance.closed' : 'performance.reopened')))
      .catch(toastErr)
  return <Button type="button" variant="outline" size="sm" onClick={() => void set()}>{t(open ? 'performance.closeCycle' : 'performance.reopenCycle')}</Button>
}

function CriteriaDialog() {
  const { t, i18n } = useTranslation()
  const save = useSave()
  const [open, setOpen] = useState(false)
  const { data } = useApi<{ items: Criterion[] }>(`${PATH}/criteria`)
  const [name, setName] = useState('')
  const key = [`${PATH}/criteria`]
  const add = () => {
    if (!name.trim()) return
    save(`${PATH}/criteria`, { body: { name_ar: name.trim() } }, key).then(() => setName('')).catch(toastErr)
  }
  const toggle = (c: Criterion) => save(`${PATH}/criteria/${c.id}`, { method: 'PATCH', body: { active: !c.active, version: c.version } }, key).catch(toastErr)
  return (
    <>
      <Button type="button" variant="outline" size="sm" onClick={() => setOpen(true)}><ListChecks aria-hidden />{t('performance.criteria')}</Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('performance.criteria')}</DialogTitle>
            <DialogDescription>{t('performance.criteriaHint')}</DialogDescription>
          </DialogHeader>
          <DialogBody className="space-y-4">
            <ul className="divide-y rounded-lg border text-sm">
              {(data?.items ?? []).map((c) => (
                <li key={c.id} className="flex items-center justify-between gap-2 p-3">
                  <span className={c.active ? '' : 'text-muted-foreground line-through'}><bdi>{localName({ name_ar: c.name_ar, name_en: c.name_en }, i18n.language)}</bdi></span>
                  <Button type="button" variant="ghost" size="sm" onClick={() => void toggle(c)}>{t(c.active ? 'performance.stopCriterion' : 'performance.useCriterion')}</Button>
                </li>
              ))}
            </ul>
            <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); add() }}>
              <label className="flex-1 space-y-1 text-sm">
                <span>{t('performance.newCriterion')}</span>
                <input className="h-9 w-full rounded-md border bg-transparent px-3" maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />
              </label>
              <Button type="submit" size="sm" disabled={!name.trim()}>{t('performance.addCriterion')}</Button>
            </form>
          </DialogBody>
        </DialogContent>
      </Dialog>
    </>
  )
}

function RosterCard({ cycle, title }: { cycle: Cycle; title: string }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const hr = can('performance.manage')
  const rater = can('performance.rate')
  const save = useSave()
  const path = `${PATH}/cycles/${cycle.id}/roster`
  const { data, err, ready } = useApi<Roster>(path)
  const [rate, setRate] = useState<RosterRow>()
  const [view, setView] = useState<RosterRow>()
  const [back, setBack] = useState<Review>()
  const rows = data?.items ?? []
  const open = cycle.status === 'open'
  const keys = [path, `${PATH}/cycles`]
  const act = (r: Review, what: 'submit' | 'approve', done: string) =>
    save(`${PATH}/reviews/${r.id}/${what}`, { body: { version: r.version } }, keys).then(() => toast.success(t(done))).catch(toastErr)
  return (
    <>
      <ListCard
        title={title}
        description={t(open ? 'performance.listHint' : 'performance.closedHint', { start: cycle.start, end: cycle.end })}
        err={err}
        loading={!ready}
        empty={!rows.length}
        icon={Star}
      >
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('performance.field.employee')}</TableHead>
              <TableHead>{t('performance.field.type')}</TableHead>
              <TableHead>{t('performance.field.status')}</TableHead>
              <TableHead>{t('performance.field.score')}</TableHead>
              <TableHead>{t('performance.field.rater')}</TableHead>
              <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((row) => {
              const r = row.review
              const mineToEdit = rater && !row.rated_by_other && (!r || r.status === 'draft' || r.status === 'returned')
              return (
                <TableRow key={row.employee.id}>
                  <TableCell className="font-medium"><bdi>{localName(row.employee, i18n.language)}</bdi> <span className="text-muted-foreground"><bdi dir="ltr">{row.employee.code}</bdi></span></TableCell>
                  <TableCell>{t(`attendance.group.${row.employee.type}`)}</TableCell>
                  <TableCell>
                    {r ? <StatusBadge variant={TONE[r.status]} label={t(`performance.status.${r.status}`)} /> : <span className="text-muted-foreground">{t(row.rated_by_other ? 'performance.ratedByOther' : 'performance.notRated')}</span>}
                    {r?.status === 'returned' && r.return_reason && <div className="mt-1 text-xs text-muted-foreground"><bdi>{r.return_reason}</bdi></div>}
                  </TableCell>
                  <TableCell>{r ? <bdi dir="ltr">{Number(r.score).toFixed(2)}</bdi> : '—'}</TableCell>
                  <TableCell>{r ? <bdi>{r.rater_name}</bdi> : '—'}</TableCell>
                  <TableCell className="text-end">
                    <RowActions items={[
                      ...(r ? [{ label: t('performance.view'), onSelect: () => setView(row) }] : []),
                      ...(open && (hr || mineToEdit) ? [{ label: t(r ? 'performance.edit' : 'performance.rate'), onSelect: () => setRate(row) }] : []),
                      ...(open && mineToEdit && r ? [{ label: t('performance.submit'), onSelect: () => void act(r, 'submit', 'performance.submitted') }] : []),
                      ...(open && hr && r?.status === 'submitted' ? [
                        { label: t('performance.approve'), onSelect: () => void act(r, 'approve', 'performance.approved') },
                        { label: t('performance.return'), onSelect: () => setBack(r) },
                      ] : []),
                    ]} />
                  </TableCell>
                </TableRow>
              )
            })}
          </TableBody>
        </Table>
      </ListCard>
      {rate && <ReviewDialog cycle={cycle} row={rate} hr={hr} keys={keys} onClose={() => setRate(undefined)} />}
      {back && <ReturnDialog review={back} keys={keys} onClose={() => setBack(undefined)} />}
      <Dialog open={!!view} onOpenChange={(o) => !o && setView(undefined)}>
        <DialogContent>
          {view?.review && (
            <>
              <DialogHeader>
                <DialogTitle><bdi>{localName(view.employee, i18n.language)}</bdi></DialogTitle>
                <DialogDescription>{title} · {t(`performance.status.${view.review.status}`)} · <bdi>{view.review.rater_name}</bdi></DialogDescription>
              </DialogHeader>
              <DialogBody className="space-y-3 text-sm">
                <ul className="divide-y rounded-lg border">
                  {view.review.scores.map((s) => (
                    <li key={s.criterion_id} className="flex justify-between gap-2 p-3"><bdi>{localName(s, i18n.language)}</bdi><bdi dir="ltr">{s.score} / 5</bdi></li>
                  ))}
                  <li className="flex justify-between gap-2 p-3 font-semibold"><span>{t('performance.field.score')}</span><bdi dir="ltr">{Number(view.review.score).toFixed(2)}</bdi></li>
                </ul>
                {view.review.note && <p><span className="text-muted-foreground">{t('performance.field.note')}: </span><bdi>{view.review.note}</bdi></p>}
                {view.review.edit_reason && <p><span className="text-muted-foreground">{t('performance.field.editReason')}: </span><bdi>{view.review.edit_reason}</bdi></p>}
              </DialogBody>
            </>
          )}
        </DialogContent>
      </Dialog>
    </>
  )
}

/** One 1–5 choice per active criterion and a note; the average shows as it is typed. HR changing an approved review gives a reason. */
function ReviewDialog({ cycle, row, hr, keys, onClose }: { cycle: Cycle; row: RosterRow; hr: boolean; keys: string[]; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const save = useSave()
  const { data, err } = useApi<{ items: Criterion[] }>(`${PATH}/criteria`)
  const criteria = (data?.items ?? []).filter((c) => c.active).sort((a, b) => a.sort - b.sort)
  const r = row.review
  const reason = hr && r?.status === 'approved'
  if (!data)
    return (
      <Dialog open onOpenChange={(o) => !o && onClose()}>
        <DialogContent aria-describedby={undefined}>
          <DialogHeader><DialogTitle>{t(r ? 'performance.edit' : 'performance.rate')}</DialogTitle></DialogHeader>
          <DialogBody>{err ? <ErrorBanner err={err} shown={[]} /> : <Skeleton className="h-40" />}</DialogBody>
        </DialogContent>
      </Dialog>
    )
  const was = Object.fromEntries((r?.scores ?? []).map((s) => [`c_${s.criterion_id}`, String(s.score)]))
  const init: Row = { ...Object.fromEntries(criteria.map((c) => [`c_${c.id}`, was[`c_${c.id}`] ?? ''])), note: r?.note ?? '', edit_reason: '' }
  const avg = (f: Row) => {
    const got = criteria.map((c) => Number(f[`c_${c.id}`])).filter((n) => n > 0)
    return got.length === criteria.length && got.length ? (got.reduce((a, b) => a + b, 0) / got.length).toFixed(2) : '—'
  }
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={t(r ? 'performance.edit' : 'performance.rate')}
      description={localName(row.employee, i18n.language)}
      init={init}
      validate={(f): Errs => ({
        ...Object.fromEntries(criteria.filter((c) => !f[`c_${c.id}`]).map((c) => [`c_${c.id}`, t('performance.error.score')])),
        ...(reason && !f.edit_reason.trim() ? { edit_reason: t('performance.error.editReason') } : {}),
      })}
      submit={(f) =>
        save(`${PATH}/cycles/${cycle.id}/reviews/${row.employee.id}`, {
          method: 'PUT',
          body: {
            scores: Object.fromEntries(criteria.map((c) => [c.id, Number(f[`c_${c.id}`])])), note: f.note.trim() || null,
            ...(r && { version: r.version }), ...(reason && { edit_reason: f.edit_reason.trim() }),
          },
        }, keys)
      }
      onDone={() => toast.success(t(hr ? 'performance.savedHr' : 'performance.saved'))}
      shown={[...criteria.map((c) => `c_${c.id}`), 'note', 'edit_reason']}
    >
      {(f) => (
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            {criteria.map((c) => (
              <SelectField key={c.id} name={`c_${c.id}`} label={localName(c, i18n.language)} blank options={SCORES.map((s) => [s, t(`performance.score.${s}`)])} {...f} />
            ))}
          </div>
          <p className="text-sm">{t('performance.field.score')}: <bdi dir="ltr" className="font-semibold">{avg(f.values)}</bdi></p>
          <Field name="note" id="perf-note" label={t('performance.field.note')} errs={f.errs}>
            {(p) => <Textarea {...p} rows={2} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
          </Field>
          {reason && (
            <Field name="edit_reason" id="perf-reason" label={t('performance.field.editReason')} errs={f.errs}>
              {(p) => <Textarea {...p} rows={2} maxLength={1000} value={f.values.edit_reason} onChange={(e) => f.set('edit_reason', e.target.value)} />}
            </Field>
          )}
        </div>
      )}
    </FormDialog>
  )
}

function ReturnDialog({ review, keys, onClose }: { review: Review; keys: string[]; onClose: () => void }) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={t('performance.return')}
      init={{ reason: '' }}
      validate={(f): Errs => (f.reason.trim() ? {} : { reason: t('performance.error.reason') })}
      submit={(f) => save(`${PATH}/reviews/${review.id}/return`, { body: { reason: f.reason.trim(), version: review.version } }, keys)}
      onDone={() => toast.success(t('performance.returned'))}
      shown={['reason']}
    >
      {(f) => (
        <Field name="reason" id="perf-return" label={t('performance.field.reason')} errs={f.errs}>
          {(p) => <Textarea {...p} rows={3} maxLength={1000} value={f.values.reason} onChange={(e) => f.set('reason', e.target.value)} />}
        </Field>
      )}
    </FormDialog>
  )
}
