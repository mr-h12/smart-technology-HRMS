import { Download, GraduationCap, Plus } from 'lucide-react'
import { useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { RowActions } from '@/components/common/RowActions'
import { PageHeader } from '@/components/common/PageHeader'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, ErrorBanner, type Errs, Field, FormDialog, localName, type Row, TextField } from '@/components/form'
import { downloadFile } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, usePagedList, useSave } from '@/lib/query'
import { EmployeeCombobox } from './leave-dialogs'
import { ListCard, PAGE } from './sites'

export type Course = { id: string; title: string; provider: string | null; start_date: string; end_date: string; location: string | null; note: string | null; enrolled: number; completed: number; version: number }
type Status = 'enrolled' | 'completed' | 'absent'
export type Enrolment = {
  id: string; course_id: string; status: Status; note: string | null; certificate: { name: string; mime: string; size_bytes: number } | null; version: number
  employee: { id: string; code: number; name_ar: string; name_en: string | null } | null; course?: Course
}

const COURSES = '/training/courses'
const TONE: Record<Status, 'info' | 'success' | 'neutral'> = { enrolled: 'info', completed: 'success', absent: 'neutral' }
const CERT_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp'
const toastErr = (e: unknown) => toast.error(e instanceof Error ? e.message : String(e))
const todayCairo = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo' }).format(new Date())

/**
 * `/training` «التدريب» (owner, 2026-12-15): HR's courses and who took them (enrolled, completed or absent, with an optional
 * certificate). Any employee not archived may be enrolled, day laborers too. The CEO reads; site managers do not see it.
 */
export function TrainingPage() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('training.manage')
  const save = useSave()
  const { rows, err, loading, page } = usePagedList<Course>(COURSES, PAGE)
  const [edit, setEdit] = useState<Course>()
  const [open, setOpen] = useState<Course>()
  const remove = (c: Course) => save(`${COURSES}/${c.id}`, { method: 'DELETE', body: { version: c.version } }, [COURSES]).then(() => toast.success(t('training.deleted'))).catch(toastErr)
  return (
    <div className="space-y-6">
      <PageHeader title={t('training.page')} description={t('training.description')} />
      <ListCard title={t('training.list')} description={t('training.listHint')} action={manage && <CourseDialog />} err={err} loading={loading} empty={!rows.length} icon={GraduationCap} page={page}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('training.field.title')}</TableHead>
              <TableHead>{t('training.field.provider')}</TableHead>
              <TableHead>{t('training.field.dates')}</TableHead>
              <TableHead>{t('training.field.location')}</TableHead>
              <TableHead>{t('training.field.people')}</TableHead>
              <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((c) => (
              <TableRow key={c.id}>
                <TableCell className="font-medium"><bdi>{c.title}</bdi></TableCell>
                <TableCell>{c.provider ? <bdi>{c.provider}</bdi> : t('training.internal')}</TableCell>
                <TableCell><bdi dir="ltr">{c.start_date === c.end_date ? c.start_date : `${c.start_date} → ${c.end_date}`}</bdi></TableCell>
                <TableCell>{c.location ? <bdi>{c.location}</bdi> : '—'}</TableCell>
                <TableCell>{t('training.completedOf', { completed: c.completed, enrolled: c.enrolled })}</TableCell>
                <TableCell className="text-end">
                  <RowActions items={[
                    { label: t('training.people'), onSelect: () => setOpen(c) },
                    ...(manage ? [
                      { label: t('training.edit'), onSelect: () => setEdit(c) },
                      ...(c.completed === 0 ? [{ label: t('training.delete'), onSelect: () => void remove(c) }] : []),
                    ] : []),
                  ]} />
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ListCard>
      {edit && <CourseDialog course={edit} open onOpenChange={() => setEdit(undefined)} />}
      {open && <PeopleDialog course={rows.find((c) => c.id === open.id) ?? open} onClose={() => setOpen(undefined)} />}
    </div>
  )
}

function CourseDialog({ course: c, ...dialog }: { course?: Course } & Partial<Controlled>) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      {...dialog}
      title={t(c ? 'training.edit' : 'training.add')}
      trigger={c ? undefined : <Button type="button" variant="outline" size="sm"><Plus aria-hidden />{t('training.add')}</Button>}
      init={{ title: c?.title ?? '', provider: c?.provider ?? '', start_date: c?.start_date ?? '', end_date: c?.end_date ?? '', location: c?.location ?? '', note: c?.note ?? '' }}
      reloadKey={c?.version}
      validate={(f): Errs => ({
        ...(f.title.trim() ? {} : { title: t('training.error.title') }),
        ...(f.start_date ? {} : { start_date: t('training.error.date') }),
        ...(!f.end_date ? { end_date: t('training.error.date') } : f.start_date && f.end_date < f.start_date ? { end_date: t('training.error.endBeforeStart') } : {}),
      })}
      submit={(f) => {
        const body = { title: f.title.trim(), provider: f.provider.trim() || null, start_date: f.start_date, end_date: f.end_date, location: f.location.trim() || null, note: f.note.trim() || null }
        return c ? save(`${COURSES}/${c.id}`, { method: 'PATCH', body: { ...body, version: c.version } }, [COURSES]) : save(COURSES, { body }, [COURSES])
      }}
      shown={['title', 'provider', 'start_date', 'end_date', 'location', 'note']}
    >
      {(f) => (
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2"><TextField name="title" ns="course-" label={t('training.field.title')} maxLength={120} {...f} /></div>
          <TextField name="provider" ns="course-" label={t('training.field.providerInput')} maxLength={120} {...f} />
          <TextField name="location" ns="course-" label={t('training.field.location')} maxLength={120} {...f} />
          <TextField name="start_date" ns="course-" type="date" label={t('training.field.start')} {...f} />
          <TextField name="end_date" ns="course-" type="date" label={t('training.field.end')} {...f} />
          <div className="sm:col-span-2">
            <Field name="note" id="course-note" label={t('training.field.note')} errs={f.errs}>
              {(p) => <Textarea {...p} rows={2} maxLength={1000} value={f.values.note} onChange={(e) => f.set('note', e.target.value)} />}
            </Field>
          </div>
        </div>
      )}
    </FormDialog>
  )
}

/** Who is enrolled in the course, their result and certificate; HR enrols, records results and removes. */
function PeopleDialog({ course: c, onClose }: { course: Course; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const manage = can('training.manage')
  const save = useSave()
  const path = `${COURSES}/${c.id}/enrolments`
  const { data, err } = useApi<{ items: Enrolment[] }>(path)
  const [adding, setAdding] = useState(false)
  const input = useRef<HTMLInputElement>(null)
  const [uploadFor, setUploadFor] = useState<Enrolment>()
  const keys = [path, COURSES]
  const started = todayCairo() >= c.start_date
  const set = (e: Enrolment, status: Status) =>
    save(`/training/enrolments/${e.id}`, { method: 'PATCH', body: { status, version: e.version } }, keys).catch(toastErr)
  const remove = (e: Enrolment) => save(`/training/enrolments/${e.id}`, { method: 'DELETE', body: { version: e.version } }, keys).catch(toastErr)
  const upload = (file: File) => {
    const e = uploadFor
    if (!e) return
    const body = new FormData()
    body.append('file', file)
    body.append('version', String(e.version))
    save(`/training/enrolments/${e.id}/certificate`, { body }, keys).then(() => toast.success(t('training.certSaved'))).catch(toastErr)
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle><bdi>{c.title}</bdi></DialogTitle>
          <DialogDescription><bdi dir="ltr">{c.start_date}</bdi> · {c.provider ?? t('training.internal')}</DialogDescription>
        </DialogHeader>
        <DialogBody className="space-y-4">
          {manage && <div className="flex justify-end"><Button type="button" variant="outline" size="sm" onClick={() => setAdding(true)}><Plus aria-hidden />{t('training.enrol')}</Button></div>}
          {manage && <input ref={input} type="file" accept={CERT_ACCEPT} className="sr-only" aria-label={t('training.uploadCert')} onChange={(ev) => { const f = ev.target.files?.[0]; if (f) upload(f); ev.target.value = '' }} />}
          <ErrorBanner err={err} shown={[]} />
          {!data ? !err && <Skeleton className="h-16" /> : !data.items.length ? (
            <p className="text-sm text-muted-foreground">{t('training.noPeople')}</p>
          ) : (
            <ul className="divide-y rounded-lg border text-sm">
              {data.items.map((e) => (
                <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 p-3">
                  <div className="space-y-1">
                    <div><bdi>{e.employee ? localName(e.employee, i18n.language) : '—'}</bdi> <span className="text-muted-foreground"><bdi dir="ltr">{e.employee?.code}</bdi></span></div>
                    <StatusBadge variant={TONE[e.status]} label={t(`training.status.${e.status}`)} />
                  </div>
                  <div className="flex items-center gap-1">
                    {e.certificate && (
                      <Button type="button" variant="ghost" size="sm" onClick={() => void downloadFile(`/training/enrolments/${e.id}/certificate`, e.certificate?.name ?? 'certificate').catch(toastErr)}>
                        <Download aria-hidden />{t('training.cert')}
                      </Button>
                    )}
                    {manage && (
                      <RowActions items={[
                        ...(started ? (['completed', 'absent', 'enrolled'] as const).filter((s) => s !== e.status).map((s) => ({ label: t(`training.mark.${s}`), onSelect: () => void set(e, s) })) : []),
                        ...(e.status === 'completed' ? [{ label: t(e.certificate ? 'training.replaceCert' : 'training.uploadCert'), onSelect: () => { setUploadFor(e); input.current?.click() } }] : []),
                        ...(e.status !== 'completed' ? [{ label: t('training.remove'), onSelect: () => void remove(e) }] : []),
                      ]} />
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
          {!started && manage && <p className="text-xs text-muted-foreground">{t('training.notStarted')}</p>}
        </DialogBody>
        {adding && <EnrolDialog path={path} keys={keys} onClose={() => setAdding(false)} />}
      </DialogContent>
    </Dialog>
  )
}

function EnrolDialog({ path, keys, onClose }: { path: string; keys: string[]; onClose: () => void }) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      open
      onOpenChange={(o) => !o && onClose()}
      title={t('training.enrol')}
      init={{ employee: '' }}
      validate={(f): Errs => (f.employee ? {} : { employee: t('training.error.employee') })}
      submit={(f) => save(path, { body: { employee_ids: [f.employee] } }, keys)}
      onDone={() => toast.success(t('training.enrolled'))}
      shown={['employee']}
    >
      {(f) => <EmployeeCombobox name="employee" label={t('employee.employee')} {...f} />}
    </FormDialog>
  )
}

/** The «التدريب» tab of an employee: their courses and results, read-only. */
export function EmployeeTraining({ emp }: { emp: Row }) {
  const { t } = useTranslation()
  const { data, err, ready } = useApi<{ items: Enrolment[] }>(`/employees/${String(emp.id)}/training`)
  const rows = data?.items ?? []
  return (
    <ListCard title={t('training.tabTitle')} description={t('training.tabHint')} err={err} loading={!ready} empty={!rows.length} icon={GraduationCap}>
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{t('training.field.title')}</TableHead>
            <TableHead>{t('training.field.dates')}</TableHead>
            <TableHead>{t('training.field.status')}</TableHead>
            <TableHead><span className="sr-only">{t('training.cert')}</span></TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((e) => (
            <TableRow key={e.id}>
              <TableCell className="font-medium"><bdi>{e.course?.title}</bdi>{e.course?.provider && <div className="text-muted-foreground"><bdi>{e.course.provider}</bdi></div>}</TableCell>
              <TableCell><bdi dir="ltr">{e.course?.start_date}</bdi></TableCell>
              <TableCell><StatusBadge variant={TONE[e.status]} label={t(`training.status.${e.status}`)} /></TableCell>
              <TableCell className="text-end">
                {e.certificate && (
                  <Button type="button" variant="ghost" size="sm" onClick={() => void downloadFile(`/training/enrolments/${e.id}/certificate`, e.certificate?.name ?? 'certificate').catch(toastErr)}>
                    <Download aria-hidden />{t('training.cert')}
                  </Button>
                )}
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </ListCard>
  )
}
