import { Briefcase, Download, Upload, UserPlus } from 'lucide-react'
import { useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { FilterSelect } from '@/components/common/Filters'
import { PageHeader } from '@/components/common/PageHeader'
import { RowActions } from '@/components/common/RowActions'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, ErrorBanner, type Errs, Field, FormDialog, type Row, SelectField, TextField, useMoney } from '@/components/form'
import { canUsePdf, downloadFile, PdfPanel } from '@/components/PdfPanel'
import { SegmentedControl } from '@/components/layout/SegmentedControl'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useList, usePagedList, useSave } from '@/lib/query'
import { ListCard, PAGE } from './sites'

export const CANDIDATE_STATUSES = ['applied', 'interview', 'offered', 'accepted', 'hired', 'rejected', 'declined'] as const
type Status = (typeof CANDIDATE_STATUSES)[number]
/** The moves a stage allows (the server's CandidateStatus::next()); «تعيين» is not one of them. */
const NEXT: Record<Status, Status[]> = {
  applied: ['interview', 'offered', 'rejected', 'declined'],
  interview: ['offered', 'rejected', 'declined'],
  offered: ['accepted', 'rejected', 'declined'],
  accepted: ['rejected', 'declined'],
  rejected: ['applied'],
  declined: ['applied'],
  hired: [],
}
const HAS_OFFER: Status[] = ['offered', 'accepted', 'hired']
const TYPES = ['office', 'engineer', 'permanent_worker', 'day_laborer'] as const

/** A candidate as `GET /candidates` returns it; the offer fields are null until the offer is made. */
export type Candidate = {
  id: string; name_ar: string; gender: 'male' | 'female'; phone: string | null; address: string | null; job_id: string | null; job_title: string
  salary: string | null; start_date: string | null; reply_by: string | null; status: Status; reason: string | null; employee_id: string | null
  note: string | null; cv: { name: string; mime: string; size_bytes: number } | null; version: number
}
export type Job = {
  id: string; title: string; employee_type: (typeof TYPES)[number]; site_id: string | null; site_name_ar: string | null; site_name_en: string | null
  openings: number; status: 'open' | 'closed'; note: string | null; hired: number; active: number; candidates: number; version: number
}
type Interview = { id: string; at: string; interviewer: string; result: 'pending' | 'passed' | 'failed'; note: string | null; version: number }

/** What «تعيين» hands the new-employee form in the router state (never the URL: it carries personal data and the salary). */
export type HireFrom = { candidate: Pick<Candidate, 'id' | 'name_ar' | 'gender' | 'phone' | 'address' | 'version'> & { salary: string; start_date: string; type?: string } }

export const CANDIDATES_PATH = '/candidates'
const JOBS_PATH = '/jobs'
const ALL_JOBS = `${JOBS_PATH}?per_page=100` // the whole list, for the selects
const TONE: Record<Status, 'info' | 'success' | 'neutral' | 'warning'> = { applied: 'neutral', interview: 'info', offered: 'info', accepted: 'warning', hired: 'success', rejected: 'neutral', declined: 'neutral' }
const FIELDS = ['name_ar', 'gender', 'phone', 'address', 'job_id', 'note', 'salary', 'start_date', 'reply_by']
const toastErr = (e: unknown) => toast.error(e instanceof Error ? e.message : String(e))

/**
 * `/candidates` «التوظيف» (recruitment, owner 2026-12-15; candidates since 2026-12-09): the jobs HR recruits for, and the candidates moving
 * through the stages applied → interview → offered → accepted → hired, or rejected / declined with a reason. «تعيين» opens the
 * new-employee form filled from the candidate. URL state `?tab=jobs`. The CEO reads.
 */
export function CandidatesPage() {
  const { t } = useTranslation()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'jobs' ? 'jobs' : 'candidates'
  const job = params.get('job') ?? ''
  return (
    <div className="space-y-6">
      <PageHeader title={t('candidates.page')} description={t('candidates.description')} />
      <SegmentedControl
        label={t('candidates.tabLabel')}
        value={tab}
        onChange={(v) => setParams(v === 'jobs' ? { tab: 'jobs' } : {}, { replace: true })}
        options={(['candidates', 'jobs'] as const).map((v) => ({ value: v, label: t(`candidates.tab.${v}`), content: <span aria-hidden className="px-2 whitespace-nowrap">{t(`candidates.tab.${v}`)}</span> }))}
      />
      {tab === 'jobs' ? <JobsPanel onCandidates={(id) => setParams({ job: id }, { replace: true })} /> : <CandidatesPanel job={job} setJob={(id) => setParams(id ? { job: id } : {}, { replace: true })} />}
    </div>
  )
}

function JobsPanel({ onCandidates }: { onCandidates: (jobId: string) => void }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const manage = can('candidate.manage')
  const save = useSave()
  const { rows, err, loading, page } = usePagedList<Job>(JOBS_PATH, PAGE)
  const [edit, setEdit] = useState<Job>()
  const act = (j: Job, body: Row | null) =>
    (body ? save(`${JOBS_PATH}/${j.id}`, { method: 'PATCH', body: { ...body, version: j.version } }, [JOBS_PATH]) : save(`${JOBS_PATH}/${j.id}`, { method: 'DELETE', body: { version: j.version } }, [JOBS_PATH]))
      .catch(toastErr)
  return (
    <>
      <ListCard title={t('jobs.list')} description={t('jobs.listHint')} action={manage && <JobDialog />} err={err} loading={loading} empty={!rows.length} icon={Briefcase} page={page}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('jobs.field.title')}</TableHead>
              <TableHead>{t('jobs.field.type')}</TableHead>
              <TableHead>{t('jobs.field.site')}</TableHead>
              <TableHead>{t('jobs.field.hired')}</TableHead>
              <TableHead>{t('jobs.field.active')}</TableHead>
              <TableHead>{t('jobs.field.status')}</TableHead>
              <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((j) => (
              <TableRow key={j.id}>
                <TableCell className="font-medium"><bdi>{j.title}</bdi></TableCell>
                <TableCell>{t(`attendance.group.${j.employee_type}`)}</TableCell>
                <TableCell>{(i18n.language === 'en' ? j.site_name_en || j.site_name_ar : j.site_name_ar) ?? '—'}</TableCell>
                <TableCell>{t('jobs.hiredOf', { hired: j.hired, openings: j.openings })}</TableCell>
                <TableCell>{j.active}</TableCell>
                <TableCell><StatusBadge variant={j.status === 'open' ? 'success' : 'neutral'} label={t(`jobs.status.${j.status}`)} /></TableCell>
                <TableCell className="text-end">
                  <RowActions items={[
                    { label: t('jobs.showCandidates'), onSelect: () => onCandidates(j.id) },
                    ...(manage ? [
                      { label: t('jobs.edit'), onSelect: () => setEdit(j) },
                      { label: t(j.status === 'open' ? 'jobs.close' : 'jobs.reopen'), onSelect: () => void act(j, { status: j.status === 'open' ? 'closed' : 'open' }) },
                      ...(j.candidates === 0 ? [{ label: t('jobs.delete'), onSelect: () => void act(j, null) }] : []),
                    ] : []),
                  ]} />
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListCard>
      {edit && <JobDialog job={edit} open onOpenChange={() => setEdit(undefined)} />}
    </>
  )
}

function JobDialog({ job, ...dialog }: { job?: Job } & Partial<Controlled>) {
  const { t, i18n } = useTranslation()
  const save = useSave()
  const { data: sites } = useApi<{ id: string; name_ar: string; name_en: string | null }[]>('/sites?kind=work&per_page=100')
  const j = job
  return (
    <FormDialog
      {...dialog}
      title={t(j ? 'jobs.edit' : 'jobs.add')}
      trigger={j ? undefined : <Button type="button" variant="outline" size="sm"><Briefcase />{t('jobs.add')}</Button>}
      init={{ title: j?.title ?? '', employee_type: j?.employee_type ?? 'engineer', site_id: j?.site_id ?? '', openings: String(j?.openings ?? 1), note: j?.note ?? '' }}
      reloadKey={j?.version}
      validate={(f): Errs => ({
        ...(f.title.trim() ? {} : { title: t('jobs.error.title') }),
        ...(/^\d+$/.test(f.openings) && Number(f.openings) >= 1 && Number(f.openings) <= 999 ? {} : { openings: t('jobs.error.openings') }),
      })}
      submit={(f) => {
        const body = { title: f.title.trim(), employee_type: f.employee_type, site_id: f.site_id || null, openings: Number(f.openings), note: f.note.trim() || null }
        return j ? save(`${JOBS_PATH}/${j.id}`, { method: 'PATCH', body: { ...body, version: j.version } }, [JOBS_PATH]) : save(JOBS_PATH, { body }, [JOBS_PATH])
      }}
      shown={['title', 'employee_type', 'site_id', 'openings', 'note']}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField name="title" ns="job-" label={t('jobs.field.title')} maxLength={80} {...f} />
          <SelectField name="employee_type" label={t('jobs.field.type')} options={TYPES.map((v) => [v, t(`attendance.group.${v}`)])} {...f} />
          <SelectField name="site_id" label={t('jobs.field.site')} blank={t('jobs.noSite')} options={(sites ?? []).map((s) => [s.id, (i18n.language === 'en' && s.name_en) || s.name_ar])} {...f} />
          <TextField name="openings" ns="job-" dir="ltr" inputMode="numeric" label={t('jobs.field.openings')} {...f} />
          <div className="sm:col-span-2">
            <Field name="note" id="job-note" label={t('candidates.field.note')} errs={f.errs}>
              {(p) => <Textarea {...p} rows={2} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
            </Field>
          </div>
        </div>
      )}
    </FormDialog>
  )
}

function CandidatesPanel({ job, setJob }: { job: string; setJob: (id: string) => void }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('candidate.manage')
  const money = useMoney()
  const navigate = useNavigate()
  const save = useSave()
  const [status, setStatus] = useState('')
  const qs = new URLSearchParams({ ...(status && { status }), ...(job && { job_id: job }) })
  const { rows, err, loading, page } = usePagedList<Candidate>(`${CANDIDATES_PATH}${qs.size ? `?${qs}` : ''}`, PAGE)
  const jobList = useList(ALL_JOBS)
  const jobs = jobList.rows as unknown as Job[]
  const [edit, setEdit] = useState<Candidate>()
  const [offer, setOffer] = useState<Candidate>()
  const [details, setDetails] = useState<Candidate>()
  const [move, setMove] = useState<{ c: Candidate; to: Status }>()
  const typeOf = (c: Candidate) => jobs.find((j) => j.id === c.job_id)?.employee_type
  const go = (c: Candidate, to: Status) => {
    if (to === 'offered' || to === 'rejected' || to === 'declined') return setMove({ c, to })
    save<Row>(`${CANDIDATES_PATH}/${c.id}/stage`, { body: { status: to, version: c.version } }, [CANDIDATES_PATH, JOBS_PATH])
      .then(() => toast.success(t('candidates.marked', { name: c.name_ar, status: t(`candidates.status.${to}`) })))
      .catch(toastErr)
  }
  const hire = (c: Candidate) =>
    navigate('/employees/new', { state: { candidate: { ...c, salary: c.salary ?? '', start_date: c.start_date ?? '', type: typeOf(c) } } satisfies HireFrom })
  return (
    <>
      <div className="flex flex-wrap gap-2">
        <FilterSelect value={status} onChange={setStatus} label={t('candidates.field.status')} allLabel={t('candidates.all')} options={CANDIDATE_STATUSES.map((s) => [s, t(`candidates.status.${s}`)])} />
        <FilterSelect value={job} onChange={setJob} label={t('candidates.field.job')} allLabel={t('candidates.allJobs')} options={jobs.map((j) => [j.id, j.title])} />
      </div>
      <ListCard title={t('candidates.list')} description={t('candidates.listHint')} action={manage && <CandidateDialog jobs={jobs} />} err={err ?? jobList.err} loading={loading} empty={!rows.length} icon={UserPlus} page={page}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('candidates.field.name')}</TableHead>
              <TableHead>{t('candidates.field.job')}</TableHead>
              <TableHead>{t('candidates.field.status')}</TableHead>
              <TableHead>{t('candidates.field.salary')}</TableHead>
              <TableHead>{t('candidates.field.startDate')}</TableHead>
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
                  <TableCell>
                    <StatusBadge variant={TONE[c.status]} label={t(`candidates.status.${c.status}`)} />
                    {c.reason && <div className="mt-1 text-xs text-muted-foreground"><bdi>{c.reason}</bdi></div>}
                  </TableCell>
                  <TableCell>{c.salary ? <bdi dir="ltr">{money(c.salary)}</bdi> : '—'}</TableCell>
                  <TableCell>{c.start_date ? <bdi dir="ltr">{c.start_date}</bdi> : '—'}</TableCell>
                  <TableCell className="text-end">
                    <div className="flex items-center justify-end gap-1">
                      {manage && c.status === 'accepted' && can('employee.create') && (
                        <Button type="button" size="sm" onClick={() => hire(c)}><UserPlus aria-hidden />{t('candidates.hire')}</Button>
                      )}
                      <RowActions items={[
                        { label: t('candidates.details'), onSelect: () => setDetails(c) },
                        ...(HAS_OFFER.includes(c.status) && canUsePdf(can, 'view', 'job_offer_letter') ? [{ label: t('hrForms.jobOffer'), onSelect: () => setOffer(c) }] : []),
                        ...(c.employee_id ? [{ label: t('candidates.openEmployee'), onSelect: () => navigate(`/employees/${c.employee_id}`) }] : []),
                        ...(manage && open ? [
                          { label: t('candidates.edit'), onSelect: () => setEdit(c) },
                          ...NEXT[c.status].map((s) => ({ label: t(`candidates.mark.${s}`), onSelect: () => go(c, s) })),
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
      {edit && <CandidateDialog jobs={jobs} candidate={edit} open onOpenChange={() => setEdit(undefined)} />}
      {move && <StageDialog {...move} onClose={() => setMove(undefined)} />}
      {details && <DetailsDialog candidate={rows.find((r) => r.id === details.id) ?? details} onClose={() => setDetails(undefined)} />}
      <Dialog open={!!offer} onOpenChange={(o) => !o && setOffer(undefined)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('hrForms.jobOffer')}</DialogTitle>
            <DialogDescription><bdi>{offer?.name_ar}</bdi> · {t('candidates.offerHint')}</DialogDescription>
          </DialogHeader>
          <DialogBody>{offer && <PdfPanel type="job_offer_letter" subject={offer.id} />}</DialogBody>
        </DialogContent>
      </Dialog>
    </>
  )
}

const offerErrs = (t: (k: string) => string, f: Row): Errs => ({
  ...(/^\d+(\.\d{1,2})?$/.test(f.salary) && Number(f.salary) > 0 ? {} : { salary: t('candidates.error.salary') }),
  ...(f.start_date ? {} : { start_date: t('candidates.error.date') }),
  ...(!f.reply_by ? { reply_by: t('candidates.error.date') } : f.start_date && f.reply_by > f.start_date ? { reply_by: t('candidates.error.replyBy') } : {}),
})

/** The move to «عرض» types the offer; rejected and declined need a reason. */
function StageDialog({ c, to, onClose }: { c: Candidate; to: Status; onClose: () => void }) {
  const { t } = useTranslation()
  const save = useSave()
  const offer = to === 'offered'
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={t(`candidates.mark.${to}`)}
      description={c.name_ar}
      init={{ salary: c.salary ? String(Number(c.salary)) : '', start_date: c.start_date ?? '', reply_by: c.reply_by ?? '', reason: '' }}
      validate={(f): Errs => (offer ? offerErrs(t, f) : f.reason.trim() ? {} : { reason: t('candidates.error.reason') })}
      submit={(f) =>
        save(`${CANDIDATES_PATH}/${c.id}/stage`, {
          body: { status: to, version: c.version, ...(offer ? { salary: f.salary.trim(), start_date: f.start_date, reply_by: f.reply_by } : { reason: f.reason.trim() }) },
        }, [CANDIDATES_PATH, JOBS_PATH])
      }
      onDone={() => toast.success(t('candidates.marked', { name: c.name_ar, status: t(`candidates.status.${to}`) }))}
      shown={offer ? ['salary', 'start_date', 'reply_by'] : ['reason']}
    >
      {(f) =>
        offer ? (
          <div className="grid gap-4 sm:grid-cols-3">
            <TextField name="salary" ns="stage-" dir="ltr" inputMode="decimal" label={t('candidates.field.salary')} {...f} />
            <TextField name="start_date" ns="stage-" type="date" label={t('candidates.field.startDate')} {...f} />
            <TextField name="reply_by" ns="stage-" type="date" label={t('candidates.field.replyBy')} {...f} />
          </div>
        ) : (
          <Field name="reason" id="stage-reason" label={t('candidates.field.reason')} errs={f.errs}>
            {(p) => <Textarea {...p} rows={3} maxLength={1000} value={f.values.reason} onChange={(e) => f.set('reason', e.target.value)} />}
          </Field>
        )
      }
    </FormDialog>
  )
}

function CandidateDialog({ candidate, jobs, ...dialog }: { candidate?: Candidate; jobs: Job[] } & Partial<Controlled>) {
  const { t } = useTranslation()
  const save = useSave()
  const c = candidate
  const offer = !!c && HAS_OFFER.includes(c.status)
  // a closed job is offered only as the candidate's own, so it is not lost from the select
  const options = jobs.filter((j) => j.status === 'open' || j.id === c?.job_id).map((j): [string, string] => [j.id, j.title])
  return (
    <FormDialog
      {...dialog}
      title={t(c ? 'candidates.edit' : 'candidates.add')}
      trigger={c ? undefined : <Button type="button" variant="outline" size="sm"><UserPlus />{t('candidates.add')}</Button>}
      init={{
        name_ar: c?.name_ar ?? '', gender: c?.gender ?? 'male', phone: c?.phone ?? '', address: c?.address ?? '', job_id: c?.job_id ?? '', note: c?.note ?? '',
        salary: c?.salary ? String(Number(c.salary)) : '', start_date: c?.start_date ?? '', reply_by: c?.reply_by ?? '',
      }}
      reloadKey={c?.version}
      validate={(f): Errs => ({
        ...(f.name_ar.trim() ? {} : { name_ar: t('candidates.error.name') }),
        ...(f.job_id || (c && !c.job_id) ? {} : { job_id: t('candidates.error.job') }),
        ...(offer ? offerErrs(t, f) : {}),
      })}
      submit={(f) => {
        const body = {
          name_ar: f.name_ar.trim(), gender: f.gender, phone: f.phone.trim() || null, address: f.address.trim() || null, note: f.note.trim() || null,
          ...(f.job_id && f.job_id !== c?.job_id && { job_id: f.job_id }),
          ...(offer && { salary: f.salary.trim(), start_date: f.start_date, reply_by: f.reply_by }),
        }
        return c
          ? save(`${CANDIDATES_PATH}/${c.id}`, { method: 'PATCH', body: { ...body, version: c.version } }, [CANDIDATES_PATH, JOBS_PATH])
          : save(CANDIDATES_PATH, { body }, [CANDIDATES_PATH, JOBS_PATH])
      }}
      shown={FIELDS}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField name="name_ar" ns="cand-" label={t('candidates.field.name')} maxLength={120} {...f} />
          <SelectField name="gender" label={t('candidates.field.gender')} options={[['male', t('enum.gender.male')], ['female', t('enum.gender.female')]]} {...f} />
          <TextField name="phone" ns="cand-" dir="ltr" inputMode="tel" label={t('candidates.field.phone')} maxLength={20} {...f} />
          <TextField name="address" ns="cand-" label={t('candidates.field.address')} maxLength={255} {...f} />
          <SelectField name="job_id" label={t('candidates.field.job')} blank={c && !c.job_id ? c.job_title : true} options={options} {...f} />
          {offer && (
            <>
              <TextField name="salary" ns="cand-" dir="ltr" inputMode="decimal" label={t('candidates.field.salary')} {...f} />
              <TextField name="start_date" ns="cand-" type="date" label={t('candidates.field.startDate')} {...f} />
              <TextField name="reply_by" ns="cand-" type="date" label={t('candidates.field.replyBy')} {...f} />
            </>
          )}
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

const CV_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp'

/** The candidate's CV and interviews. HR uploads the one CV and records interviews; the CEO reads. A hired candidate's are kept as they were. */
function DetailsDialog({ candidate: c, onClose }: { candidate: Candidate; onClose: () => void }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('candidate.manage') && c.status !== 'hired'
  const save = useSave()
  const path = `${CANDIDATES_PATH}/${c.id}/interviews`
  const { data, err } = useApi<{ items: Interview[] }>(path)
  const [edit, setEdit] = useState<Interview | 'new'>()
  const input = useRef<HTMLInputElement>(null)
  const upload = (file: File) => {
    const body = new FormData()
    body.append('file', file)
    body.append('version', String(c.version))
    save(`${CANDIDATES_PATH}/${c.id}/cv`, { body }, [CANDIDATES_PATH]).then(() => toast.success(t('candidates.cvSaved'))).catch(toastErr)
  }
  const remove = (i: Interview) => save(`${path}/${i.id}`, { method: 'DELETE', body: { version: i.version } }, [path]).catch(toastErr)
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle><bdi>{c.name_ar}</bdi></DialogTitle>
          <DialogDescription>{c.job_title} · {t(`candidates.status.${c.status}`)}</DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-6">
          <section className="space-y-2">
            <h3 className="font-semibold">{t('candidates.cv')}</h3>
            <div className="flex flex-wrap items-center gap-2 text-sm">
              {c.cv ? (
                <Button type="button" variant="outline" size="sm" onClick={() => void downloadFile(`${CANDIDATES_PATH}/${c.id}/cv`, c.cv?.name ?? 'cv').catch(toastErr)}>
                  <Download aria-hidden /> <bdi>{c.cv.name}</bdi>
                </Button>
              ) : (
                <span className="text-muted-foreground">{t('candidates.noCv')}</span>
              )}
              {manage && (
                <>
                  <input ref={input} type="file" accept={CV_ACCEPT} className="sr-only" aria-label={t('candidates.uploadCv')} onChange={(e) => { const f = e.target.files?.[0]; if (f) upload(f); e.target.value = '' }} />
                  <Button type="button" variant="outline" size="sm" onClick={() => input.current?.click()}><Upload aria-hidden />{t(c.cv ? 'candidates.replaceCv' : 'candidates.uploadCv')}</Button>
                </>
              )}
            </div>
          </section>
          <section className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <h3 className="font-semibold">{t('interviews.title')}</h3>
              {manage && <Button type="button" variant="outline" size="sm" onClick={() => setEdit('new')}>{t('interviews.add')}</Button>}
            </div>
            <ErrorBanner err={err} shown={[]} />
            {!data ? !err && <Skeleton className="h-16" /> : !data.items.length ? (
              <p className="text-sm text-muted-foreground">{t('interviews.empty')}</p>
            ) : (
              <ul className="divide-y rounded-lg border text-sm">
                {data.items.map((i) => (
                  <li key={i.id} className="flex flex-wrap items-start justify-between gap-2 p-3">
                    <div className="space-y-1">
                      <div><bdi dir="ltr">{i.at}</bdi> · <bdi>{i.interviewer}</bdi></div>
                      <StatusBadge variant={i.result === 'passed' ? 'success' : i.result === 'failed' ? 'neutral' : 'info'} label={t(`interviews.result.${i.result}`)} />
                      {i.note && <div className="text-muted-foreground"><bdi>{i.note}</bdi></div>}
                    </div>
                    {manage && <RowActions items={[{ label: t('interviews.edit'), onSelect: () => setEdit(i) }, { label: t('interviews.delete'), onSelect: () => void remove(i) }]} />}
                  </li>
                ))}
              </ul>
            )}
          </section>
        </DialogBody>
        {edit && <InterviewDialog path={path} interview={edit === 'new' ? undefined : edit} onClose={() => setEdit(undefined)} />}
      </DialogContent>
    </Dialog>
  )
}

function InterviewDialog({ path, interview: i, onClose }: { path: string; interview?: Interview; onClose: () => void }) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={t(i ? 'interviews.edit' : 'interviews.add')}
      init={{ at: i ? i.at.replace(' ', 'T') : '', interviewer: i?.interviewer ?? '', result: i?.result ?? 'pending', note: i?.note ?? '' }}
      validate={(f): Errs => ({
        ...(f.at ? {} : { at: t('interviews.error.at') }),
        ...(f.interviewer.trim() ? {} : { interviewer: t('interviews.error.interviewer') }),
      })}
      submit={(f) => {
        const body = { at: f.at.replace('T', ' ').slice(0, 16), interviewer: f.interviewer.trim(), result: f.result, note: f.note.trim() || null }
        return i ? save(`${path}/${i.id}`, { method: 'PATCH', body: { ...body, version: i.version } }, [path]) : save(path, { body }, [path])
      }}
      shown={['at', 'interviewer', 'result', 'note']}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField name="at" ns="int-" type="datetime-local" label={t('interviews.field.at')} {...f} />
          <TextField name="interviewer" ns="int-" label={t('interviews.field.interviewer')} maxLength={120} {...f} />
          <SelectField name="result" label={t('interviews.field.result')} options={(['pending', 'passed', 'failed'] as const).map((r) => [r, t(`interviews.result.${r}`)])} {...f} />
          <div className="sm:col-span-2">
            <Field name="note" id="int-note" label={t('candidates.field.note')} errs={f.errs}>
              {(p) => <Textarea {...p} rows={2} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
            </Field>
          </div>
        </div>
      )}
    </FormDialog>
  )
}
