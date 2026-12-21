import { FileText, Upload } from 'lucide-react'
import { Fragment, useEffect, useState } from 'react'
import type { TFunction } from 'i18next'
import { Trans, useTranslation } from 'react-i18next'
import { FileViewer } from '@/components/FileViewer'
import { DataList } from '@/components/common/DataList'
import { RowActions } from '@/components/common/RowActions'
import { cairoToday, ErrorBanner, Field, FormDialog, intlLocale, type Row, SelectField, TextField, toErrs, useForm } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Button, buttonVariants } from '@/components/ui/button'
import { Card, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import { useSave } from '@/lib/query'
import { cn } from '@/lib/utils'

const DOC_KINDS = ['national_id_copy', 'work_stub', 'criminal_record', 'qualification', 'birth_certificate', 'insurance_form_6', 'photos', 'military_status', 'other', 'attendance_signoff']
/** The only types the app accepts, uploads and renders, with their file extension (the server's EmployeeDocument::EXT; it checks the bytes against the same list). */
const EXT: Record<string, string> = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'application/pdf': 'pdf' }
const ACCEPT = Object.keys(EXT)
const MB = 1024 * 1024
const MAX_BYTES = 10 * MB // EmployeeDocumentController::MAX_KB
const SHRINK_OVER = 1.5 * MB
// ponytail: iOS Safari can kill the tab decoding a huge image instead of throwing; above this the size check refuses it unshrunk
const SHRINK_UNDER = 40 * MB
const EXPIRY_SOON_DAYS = 30 // until Release 3 makes it a setting: the lead time for ID and document expiry (docs/hrms-module-plan.md)
/** The one number format for every file size the tab shows. */
const sizeFormat = (lng: string) => new Intl.NumberFormat(intlLocale(lng), { maximumFractionDigits: 1 })
const isHeic = (f: File) => /^image\/hei[cf](-sequence)?$/.test(f.type) || /\.hei[cf]$/i.test(f.name)
/** The browser's type, or (when the OS gave none) the one its extension names. */
const typeOf = (f: File) => f.type || ACCEPT.find((m) => f.name.toLowerCase().replace(/\.jpeg$/, '.jpg').endsWith(`.${EXT[m]}`)) || ''

/** A big phone photo as a JPEG of at most 2400 px on its long edge (transparency on white); the original when that is not smaller or anything fails. */
async function shrinkPhoto(file: File): Promise<File> {
  try {
    const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' })
    const scale = Math.min(1, 2400 / Math.max(bmp.width, bmp.height))
    const canvas = document.createElement('canvas')
    canvas.width = Math.round(bmp.width * scale)
    canvas.height = Math.round(bmp.height * scale)
    const ctx = canvas.getContext('2d')!
    ctx.fillStyle = '#fff' // JPEG has no alpha: a PNG's transparent parts would turn black
    ctx.fillRect(0, 0, canvas.width, canvas.height)
    ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height)
    bmp.close()
    const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.85))
    return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' }) : file
  } catch {
    return file
  }
}

/** The trailing word of a list separator (ar « و», en ", and "), kept with the item after it; punctuation stays behind. */
const GLUE = /\p{L}+\s*$/u
const kindName = (t: TFunction, kind: string) => t(`enum.document.${kind}`)
/** A signed attendance sheet names its period (Release 3 item 8): «كشف حضور موقّع · 2026-09-26». */
const docName = (t: TFunction, d: { kind: string; period_start?: string | null }) => (d.period_start ? `${kindName(t, d.kind)} · ${d.period_start}` : kindName(t, d.kind))
const SIGNOFF = 'attendance_signoff'
const kindOptions = (t: TFunction): [string, string][] => DOC_KINDS.map((k) => [k, kindName(t, k)])

type Preset = { kind?: string; replaces?: Doc } | null
/** A document row from `GET /employees/{id}`: only id, kind and expiry without `employee_document.view`. */
type Doc = { id: string; kind: string; expires_at: string | null } & Partial<{ original_name: string; mime: string; size_bytes: number; note: string | null; period_start: string | null; created_at: string; uploader_name: string | null }>

/** The employee's documents (API order: kind, then newest); editors upload, and see which kinds are still missing. `readOnly` (archived): open and download only. */
export function Documents({ emp, readOnly = false }: { emp: Row; readOnly?: boolean }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const [preset, setPreset] = useState<Preset>(null)
  const [dlg, setDlg] = useState<{ type: 'edit' | 'delete'; doc: Doc } | null>(null)
  const [viewing, setViewing] = useState<Doc | null>(null)
  const send = useSave()
  const docs: Doc[] = emp.documents
  // the server decides per employee (view.all, or view.own within reach today): a row carries its file fields only if this user may open it
  const hasFile = (d: Doc) => 'original_name' in d
  const editor = can('employee_document.edit') && !readOnly
  const lng = intlLocale(i18n.language)
  const date = new Intl.DateTimeFormat(lng, { dateStyle: 'medium', timeZone: 'UTC' })
  const num = sizeFormat(i18n.language)
  const size = (b = 0) => (b < MB ? t('document.sizeKb', { size: num.format(b / 1024) }) : t('document.size', { size: num.format(b / MB) }))
  const today = Date.parse(cairoToday())
  // this render's dialog only: a save that answers after its dialog closed must not close one opened since
  const closeDlg = () => setDlg((d) => (d === dlg ? null : d))
  const missing = DOC_KINDS.filter((k) => k !== 'other' && k !== SIGNOFF && !docs.some((d) => d.kind === k))
  const upload = (
    <Button type="button" onClick={() => setPreset({})}>
      <Upload aria-hidden /> {t('document.upload')}
    </Button>
  )

  function expiry(d: Doc) {
    if (!d.expires_at) return '—'
    const days = (Date.parse(d.expires_at) - today) / 86_400_000
    const badge =
      days < 0 ? <Badge variant="danger">{t('document.expired')}</Badge>
      : days === 0 ? <Badge variant="warning">{t('document.expiresToday')}</Badge>
      : days <= EXPIRY_SOON_DAYS && <Badge variant="warning">{t('document.expiresIn', { count: days })}</Badge>
    return (
      <span className="inline-flex flex-wrap items-center justify-end gap-2">
        {date.format(new Date(d.expires_at))}
        {badge}
      </span>
    )
  }

  return (
    <Card className="overflow-hidden">
      <CardHeader>
        <CardTitle>{t('document.title', { count: docs.length })}</CardTitle>
        {docs.length > 0 && editor && upload}
      </CardHeader>
      <DataList
        label={t('document.title', { count: docs.length })}
        rows={docs}
        rowKey={(d) => d.id}
        title={{
          header: t('document.kind'),
          cell: (d) => (hasFile(d) ? <button type="button" className="inline-flex min-h-tap items-center text-start font-medium text-primary underline underline-offset-4" onClick={() => setViewing(d)}>{docName(t, d)}</button> : docName(t, d)),
        }}
        fields={[
          ...(docs.some(hasFile)
            ? [{ header: t('document.file'), cell: (d: Doc) => hasFile(d) && (
                <span className="inline-flex min-w-0 items-baseline gap-2">
                  <bdi className="block max-w-56 truncate" title={d.original_name}>{d.original_name}</bdi>
                  <span className="shrink-0 text-muted-foreground">{size(d.size_bytes)}</span>
                </span>
              ) }]
            : []),
          { header: t('document.expires_at'), cell: expiry },
        ]}
        actions={editor ? (d) => (
          <RowActions
            items={[
              { label: t('document.replace'), onSelect: () => setPreset({ replaces: d }) },
              { label: t('document.editDetails'), onSelect: () => setDlg({ type: 'edit', doc: d }) },
              { label: t('document.delete'), onSelect: () => setDlg({ type: 'delete', doc: d }), destructive: true },
            ]}
          />
        ) : undefined}
        empty={{ icon: FileText, title: t('document.empty'), action: editor ? upload : undefined }}
      />
      {docs.length > 0 && editor && missing.length > 0 && (
        <p className="border-t px-5 py-3 text-sm text-muted-foreground">
          {t('document.missing')}{' '}
          {new Intl.ListFormat(lng, { type: 'conjunction' }).formatToParts(missing).map((part, a, parts) =>
            part.type === 'literal' ? (
              <Fragment key={a}>{part.value.replace(GLUE, '')}</Fragment>
            ) : (
              // the literal's last word («و», "and") sticks to the kind after it; a long kind can still wrap inside its button
              <span key={a} className="whitespace-nowrap">
                {parts[a - 1]?.value.match(GLUE)?.[0]}
                {/* a link inside a sentence: exempt from the 44 px target (WCAG 2.5.8) */}
                <button type="button" className="whitespace-normal text-primary underline-offset-4 hover:underline" onClick={() => setPreset({ kind: part.value })}>
                  {kindName(t, part.value)}
                </button>
              </span>
            ),
          )}
        </p>
      )}
      <UploadDialog empId={emp.id} preset={preset} onClose={() => setPreset(null)} />
      {/* closes once a refetch drops the document (deleted or replaced): its file route would 404 */}
      {viewing && docs.some((d) => d.id === viewing.id) && <DocumentViewer empId={emp.id} doc={viewing} onClose={() => setViewing(null)} />}
      {dlg?.type === 'edit' && (
        <FormDialog
          title={t('document.editDetails')}
          description={kindName(t, dlg.doc.kind)}
          open
          onOpenChange={(o) => !o && closeDlg()}
          init={{ kind: dlg.doc.kind, expires_at: dlg.doc.expires_at ?? '', note: dlg.doc.note ?? '', period_start: dlg.doc.period_start ?? '' }}
          // without employee_document.view the row has no note: leave it out rather than erase a note this user never saw
          submit={(f) => send(`/employees/${emp.id}/documents/${dlg.doc.id}`, { method: 'PATCH', body: { kind: f.kind, expires_at: f.expires_at || null, ...('note' in dlg.doc && { note: f.note || null }), ...((f.kind === SIGNOFF || dlg.doc.period_start) && { period_start: f.kind === SIGNOFF ? f.period_start || null : null }) } })}
          onDone={closeDlg}
          shown={['kind', 'expires_at', 'note', 'period_start']}
        >
          {(p) => (
            <>
              <SelectField name="kind" label={t('document.kind')} options={kindOptions(t)} {...p} />
              {p.values.kind === SIGNOFF && 'note' in dlg.doc && <TextField name="period_start" label={t('document.periodStart')} type="date" {...p} />}
              <TextField name="expires_at" label={t('document.expires_at')} type="date" {...p} />
              {'note' in dlg.doc && <TextField name="note" label={t('document.note')} enterKeyHint="done" {...p} />}
            </>
          )}
        </FormDialog>
      )}
      {dlg?.type === 'delete' && (
        <FormDialog
          title={t('document.deleteTitle', { name: kindName(t, dlg.doc.kind) })}
          open
          onOpenChange={(o) => !o && closeDlg()}
          init={{}}
          submit={() => send(`/employees/${emp.id}/documents/${dlg.doc.id}`, { method: 'DELETE' })}
          onDone={closeDlg}
          shown={[]}
          footer="document.delete"
          destructive
          description={
            <span className="grid gap-1 text-foreground">
              {dlg.doc.original_name && <bdi className="font-medium [overflow-wrap:anywhere]">{dlg.doc.original_name}</bdi>}
              <span>{t('document.deleteConfirm')}</span>
            </span>
          }
        >
          {() => null}
        </FormDialog>
      )}
    </Card>
  )
}

/** Uploads one file for an employee; open while `preset` is not null. `replaces` prefills kind, expiry and note and sends the old document's id. */
export function UploadDialog({ empId, preset, onClose }: { empId: string; preset: Preset; onClose: () => void }) {
  const { t } = useTranslation()
  // here, not in the form: Escape, ✕ and the scrim are ignored while a photo shrinks or the file uploads
  const [busy, setBusy] = useState(false)
  return (
    <Dialog open={preset !== null} onOpenChange={(o) => !o && !busy && onClose()}>
      <DialogContent aria-describedby={undefined}>
        <DialogHeader>
          <DialogTitle>{t(preset?.replaces ? 'document.replace' : 'document.upload')}</DialogTitle>
        </DialogHeader>
        {preset && <UploadForm empId={empId} preset={preset} onClose={onClose} busy={busy} setBusy={setBusy} />}
      </DialogContent>
    </Dialog>
  )
}

/** The dialog's body: mounted only while open, so every open starts empty (or from the preset). */
function UploadForm({ empId, preset, onClose, busy, setBusy }: { empId: string; preset: NonNullable<Preset>; onClose: () => void; busy: boolean; setBusy: (b: boolean) => void }) {
  const { t, i18n } = useTranslation()
  const send = useSave()
  const old = preset.replaces
  const { form, set } = useForm({ kind: old?.kind ?? preset.kind ?? '', expires_at: old?.expires_at ?? '', note: old?.note ?? '', period_start: old?.period_start ?? '' })
  const [file, setFile] = useState<File>()
  const [fileErr, setFileErr] = useState<string>()
  const [err, setErr] = useState<unknown>()
  const [network, setNetwork] = useState(false)
  const [preview, setPreview] = useState<string>()

  useEffect(() => {
    if (!file?.type.startsWith('image/')) return setPreview(undefined)
    const url = URL.createObjectURL(file)
    setPreview(url)
    return () => URL.revokeObjectURL(url)
  }, [file])

  const mb = sizeFormat(i18n.language)
  const tooLarge = (f: File) =>
    [t('document.tooLarge', { size: mb.format(f.size / MB), max: mb.format(MAX_BYTES / MB) }), f.type === 'application/pdf' && t('document.tooLargePdf')].filter(Boolean).join(' ')

  // check the type, then shrink a big photo, then check the size: the limit must not refuse the photos the shrink is for
  async function pick(chosen: File | undefined) {
    setFile(undefined)
    setErr(undefined)
    setNetwork(false)
    if (!chosen) return setFileErr(undefined)
    if (isHeic(chosen)) return setFileErr(t('document.heic'))
    const type = typeOf(chosen)
    if (!ACCEPT.includes(type)) return setFileErr(t('document.badType'))
    const picked = type === chosen.type ? chosen : new File([chosen], chosen.name, { type })
    setBusy(true)
    const f = type.startsWith('image/') && picked.size > SHRINK_OVER && picked.size <= SHRINK_UNDER ? await shrinkPhoto(picked) : picked
    setBusy(false)
    if (f.size > MAX_BYTES) return setFileErr(tooLarge(f))
    setFileErr(undefined)
    setFile(f)
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    if (!file || busy) return
    const body = new FormData()
    body.set('file', file)
    body.set('kind', form.kind)
    if (form.expires_at) body.set('expires_at', form.expires_at)
    if (form.kind === SIGNOFF && form.period_start) body.set('period_start', form.period_start)
    if (form.note) body.set('note', form.note)
    if (old) body.set('replaces', old.id)
    const retry = network
    setBusy(true)
    setErr(undefined)
    setNetwork(false)
    try {
      await send(`/employees/${empId}/documents`, { body })
      onClose()
    } catch (e) {
      // no answer (or a gateway's): the upload may still have landed, so a Retry can add a duplicate (HR deletes it) or 404 on a replace
      if (retry && old && e instanceof ApiError && e.status === 404) return onClose() // the first replace landed and hid the old row
      if (e instanceof ApiError && e.status === 413) {
        setFile(undefined) // the server's limit is below ours: resending the same file cannot work
        setFileErr(t('document.tooLargeServer'))
      } else if (e instanceof ApiError && e.status < 500) setErr(e)
      else setNetwork(true)
    } finally {
      setBusy(false)
    }
  }

  const errs = { ...toErrs(err), ...(fileErr && { file: fileErr }) }
  return (
    <form className="contents" onSubmit={submit}>
      <DialogBody className="grid gap-4">
        <ErrorBanner err={network ? new Error(t('document.network')) : err} shown={['file', 'kind', 'expires_at', 'note', 'period_start']} />
        <Field name="file" label={t('document.file')} errs={errs}>
          {(p) => (
            // the real input stays (named by the field label) but hidden: its own "Choose File" text is in the browser's language
            <div className="flex min-w-0 items-center gap-3">
              <input {...p} type="file" accept={ACCEPT.join(',')} className="peer sr-only" disabled={busy} onChange={(e) => void pick(e.target.files?.[0])} />
              <label htmlFor={p.id} aria-hidden className={cn(buttonVariants({ variant: 'outline' }), 'shrink-0 cursor-pointer peer-focus-visible:outline-2 peer-focus-visible:outline-solid peer-focus-visible:outline-offset-2 peer-focus-visible:outline-ring peer-disabled:pointer-events-none peer-disabled:opacity-50 peer-aria-invalid:border-destructive')}>
                <Upload aria-hidden /> {t('document.choose')}
              </label>
              <bdi className="min-w-0 truncate text-sm text-muted-foreground" title={file?.name}>{file?.name ?? t('document.noFile')}</bdi>
            </div>
          )}
        </Field>
        {preview && <img src={preview} alt="" className="max-h-48 w-full rounded-lg border object-contain" />}
        <SelectField name="kind" label={t('document.kind')} options={kindOptions(t)} blank={t('document.pickKind')} values={form} set={set} errs={errs} />
        {form.kind === SIGNOFF && <TextField name="period_start" label={t('document.periodStart')} type="date" values={form} set={set} errs={errs} />}
        <TextField name="expires_at" label={t('document.expires_at')} type="date" values={form} set={set} errs={errs} />
        <TextField name="note" label={t('document.note')} enterKeyHint="done" values={form} set={set} errs={errs} />
      </DialogBody>
      <DialogFooter>
        <Button type="submit" disabled={busy || !file || !form.kind}>
          {t(busy ? 'document.uploading' : network ? 'document.retry' : 'document.upload')}
        </Button>
      </DialogFooter>
    </form>
  )
}

/** One document's file in the shared viewer: the stored mime, allow-listed, and the server's download name. */
function DocumentViewer({ empId, doc, onClose }: { empId: string; doc: Doc; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const date = new Intl.DateTimeFormat(intlLocale(i18n.language), { dateStyle: 'medium', timeZone: 'Africa/Cairo' })
  const kind = kindName(t, doc.kind)
  // the Blob's type comes from the stored mime, allow-listed; never from the response, so a file can't turn itself into HTML
  const type = doc.mime && Object.hasOwn(EXT, doc.mime) ? doc.mime : 'application/octet-stream'
  // as the server's file route: the base name (or "document") plus the extension of the stored type, so x.html stored as a PDF saves as x.pdf
  const base = (doc.original_name?.includes('.') ? doc.original_name.slice(0, doc.original_name.lastIndexOf('.')) : doc.original_name) || 'document'
  return (
    <FileViewer
      path={`/employees/${empId}/documents/${doc.id}/file`}
      type={type}
      name={`${base}.${Object.hasOwn(EXT, type) ? EXT[type] : 'bin'}`}
      title={kind}
      alt={t('document.imageAlt', { kind, name: doc.original_name })}
      // the names are React children, never parsed as markup; <bdi> keeps a Latin name from reordering the Arabic
      description={<Trans i18nKey="document.uploadedBy" values={{ date: doc.created_at ? date.format(new Date(doc.created_at)) : '—' }} components={{ file: <bdi>{doc.original_name}</bdi>, name: <bdi>{doc.uploader_name ?? '—'}</bdi> }} />}
      onClose={onClose}
    />
  )
}
