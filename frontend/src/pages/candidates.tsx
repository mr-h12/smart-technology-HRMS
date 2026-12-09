import { UserPlus } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { RowActions } from '@/components/common/RowActions'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, type Errs, Field, FormDialog, type Row, SelectField, TextField, useMoney } from '@/components/form'
import { canUsePdf, PdfPanel } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { ListCard } from './sites'

export const CANDIDATE_STATUSES = ['offered', 'accepted', 'declined', 'hired'] as const
type Status = (typeof CANDIDATE_STATUSES)[number]

/** A candidate as `GET /candidates` returns it. */
export type Candidate = {
  id: string; name_ar: string; gender: 'male' | 'female'; phone: string | null; address: string | null; job_title: string; salary: string
  start_date: string; reply_by: string; status: Status; employee_id: string | null; note: string | null; version: number
}

/** What «تعيين» hands the new-employee form in the router state (never the URL: it carries personal data and the salary). */
export type HireFrom = { candidate: Pick<Candidate, 'id' | 'name_ar' | 'gender' | 'phone' | 'address' | 'salary' | 'start_date' | 'version'> }

export const CANDIDATES_PATH = '/candidates'
const TONE: Record<Status, 'info' | 'success' | 'neutral' | 'warning'> = { offered: 'info', accepted: 'warning', declined: 'neutral', hired: 'success' }
const FIELDS = ['name_ar', 'gender', 'phone', 'address', 'job_title', 'salary', 'start_date', 'reply_by', 'note']

/**
 * `/candidates` «المرشحين» (owner 2026-12-09, onboarding س1 ب, س2 ب): the people HR offers a job before they are employees. HR types
 * the offer (job, salary, start date, reply deadline), prints the «خطاب قبول توظيف» from it, records the answer, and «تعيين» opens the
 * new-employee form filled from the candidate. The CEO reads.
 */
export function CandidatesPage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('candidate.manage')
  const money = useMoney()
  const navigate = useNavigate()
  const save = useSave()
  const [status, setStatus] = useState('')
  const { data, err, ready } = useApi<{ items: Candidate[] }>(status ? `${CANDIDATES_PATH}?status=${status}` : CANDIDATES_PATH)
  const [edit, setEdit] = useState<Candidate>()
  const [offer, setOffer] = useState<Candidate>()
  const rows = data?.items ?? []
  const answer = (c: Candidate, to: Status) =>
    save<Row>(`${CANDIDATES_PATH}/${c.id}`, { method: 'PATCH', body: { status: to, version: c.version } }, [CANDIDATES_PATH])
      .then(() => toast.success(t('candidates.marked', { name: c.name_ar, status: t(`candidates.status.${to}`) })))
      .catch((e: unknown) => toast.error(e instanceof Error ? e.message : String(e)))
  const hire = (c: Candidate) => navigate('/employees/new', { state: { candidate: c } satisfies HireFrom })
  return (
    <div className="space-y-6">
      <PageHeader title={t('candidates.page')} description={t('candidates.description')} />
      <FilterSelect value={status} onChange={setStatus} label={t('candidates.field.status')} allLabel={t('candidates.all')} options={CANDIDATE_STATUSES.map((s) => [s, t(`candidates.status.${s}`)])} />
      <ListCard title={t('candidates.list')} description={t('candidates.listHint')} action={manage && <CandidateDialog />} err={err} loading={!ready} empty={!rows.length} icon={UserPlus}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('candidates.field.name')}</TableHead>
              <TableHead>{t('candidates.field.job')}</TableHead>
              <TableHead>{t('candidates.field.salary')}</TableHead>
              <TableHead>{t('candidates.field.startDate')}</TableHead>
              <TableHead>{t('candidates.field.replyBy')}</TableHead>
              <TableHead>{t('candidates.field.status')}</TableHead>
              <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((c) => {
              const open = c.status !== 'hired'
              return (
                <TableRow key={c.id}>
                  <TableCell className="font-medium"><bdi>{c.name_ar}</bdi>{c.phone && <div className="text-muted-foreground"><bdi dir="ltr">{c.phone}</bdi></div>}</TableCell>
                  <TableCell>{c.job_title}</TableCell>
                  <TableCell><bdi dir="ltr">{money(c.salary)}</bdi></TableCell>
                  <TableCell><bdi dir="ltr">{c.start_date}</bdi></TableCell>
                  <TableCell><bdi dir="ltr">{c.reply_by}</bdi></TableCell>
                  <TableCell><StatusBadge variant={TONE[c.status]} label={t(`candidates.status.${c.status}`)} /></TableCell>
                  <TableCell className="text-end">
                    <div className="flex items-center justify-end gap-1">
                      {manage && open && can('employee.create') && c.status !== 'declined' && (
                        <Button type="button" size="sm" onClick={() => hire(c)}><UserPlus aria-hidden />{t('candidates.hire')}</Button>
                      )}
                      <RowActions items={[
                        ...(canUsePdf(can, 'view', 'job_offer_letter') ? [{ label: t('hrForms.jobOffer'), onSelect: () => setOffer(c) }] : []),
                        ...(c.employee_id ? [{ label: t('candidates.openEmployee'), onSelect: () => navigate(`/employees/${c.employee_id}`) }] : []),
                        ...(manage && open ? [
                          { label: t('candidates.edit'), onSelect: () => setEdit(c) },
                          ...(['offered', 'accepted', 'declined'] as const).filter((s) => s !== c.status).map((s) => ({ label: t(`candidates.mark.${s}`), onSelect: () => void answer(c, s) })),
                        ] : []),
                      ]} />
                    </div>
                  </TableCell>
                </TableRow>
              )
            })}
          </TableBody>
        </Table>
      </ListCard>
      {edit && <CandidateDialog candidate={edit} open onOpenChange={() => setEdit(undefined)} />}
      <Dialog open={!!offer} onOpenChange={(o) => !o && setOffer(undefined)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('hrForms.jobOffer')}</DialogTitle>
            <DialogDescription><bdi>{offer?.name_ar}</bdi> · {t('candidates.offerHint')}</DialogDescription>
          </DialogHeader>
          <DialogBody>{offer && <PdfPanel type="job_offer_letter" subject={offer.id} />}</DialogBody>
        </DialogContent>
      </Dialog>
    </div>
  )
}

function CandidateDialog({ candidate, ...dialog }: { candidate?: Candidate } & Partial<Controlled>) {
  const { t } = useTranslation()
  const save = useSave()
  const c = candidate
  return (
    <FormDialog
      {...dialog}
      title={t(c ? 'candidates.edit' : 'candidates.add')}
      trigger={c ? undefined : <Button type="button" variant="outline" size="sm"><UserPlus />{t('candidates.add')}</Button>}
      init={{
        name_ar: c?.name_ar ?? '', gender: c?.gender ?? 'male', phone: c?.phone ?? '', address: c?.address ?? '', job_title: c?.job_title ?? '',
        salary: c ? String(Number(c.salary)) : '', start_date: c?.start_date ?? '', reply_by: c?.reply_by ?? '', note: c?.note ?? '',
      }}
      reloadKey={c?.version}
      validate={(f): Errs => ({
        ...(f.name_ar.trim() ? {} : { name_ar: t('candidates.error.name') }),
        ...(f.job_title.trim() ? {} : { job_title: t('candidates.error.job') }),
        ...(/^\d+(\.\d{1,2})?$/.test(f.salary) && Number(f.salary) > 0 ? {} : { salary: t('candidates.error.salary') }),
        ...(f.start_date ? {} : { start_date: t('candidates.error.date') }),
        ...(!f.reply_by ? { reply_by: t('candidates.error.date') } : f.start_date && f.reply_by > f.start_date ? { reply_by: t('candidates.error.replyBy') } : {}),
      })}
      submit={(f) => {
        const body = { ...Object.fromEntries(FIELDS.map((k) => [k, f[k].trim()])), phone: f.phone.trim() || null, address: f.address.trim() || null, note: f.note.trim() || null }
        return c
          ? save(`${CANDIDATES_PATH}/${c.id}`, { method: 'PATCH', body: { ...body, version: c.version } }, [CANDIDATES_PATH])
          : save(CANDIDATES_PATH, { body }, [CANDIDATES_PATH])
      }}
      shown={FIELDS}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField name="name_ar" ns="cand-" label={t('candidates.field.name')} maxLength={120} {...f} />
          <SelectField name="gender" label={t('candidates.field.gender')} options={[['male', t('enum.gender.male')], ['female', t('enum.gender.female')]]} {...f} />
          <TextField name="phone" ns="cand-" dir="ltr" inputMode="tel" label={t('candidates.field.phone')} maxLength={20} {...f} />
          <TextField name="address" ns="cand-" label={t('candidates.field.address')} maxLength={255} {...f} />
          <TextField name="job_title" ns="cand-" label={t('candidates.field.job')} maxLength={80} {...f} />
          <TextField name="salary" ns="cand-" dir="ltr" inputMode="decimal" label={t('candidates.field.salary')} {...f} />
          <TextField name="start_date" ns="cand-" type="date" label={t('candidates.field.startDate')} {...f} />
          <TextField name="reply_by" ns="cand-" type="date" label={t('candidates.field.replyBy')} {...f} />
          <div className="sm:col-span-2">
            <Field name="note" id="cand-note" label={t('candidates.field.note')} errs={f.errs}>
              {(p) => <Textarea {...p} rows={3} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
            </Field>
          </div>
        </div>
      )}
    </FormDialog>
  )
}
