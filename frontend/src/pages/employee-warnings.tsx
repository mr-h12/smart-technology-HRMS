import { FileText, TriangleAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { EmptyState } from '@/components/common/EmptyState'
import { cairoToday, type Errs, ErrorBanner, Field, FormDialog, type Row, SelectField, TextField } from '@/components/form'
import { canUsePdf, PdfPanel } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { WARNING_TEMPLATES_PATH, type WarningTemplate } from './warning-templates'

/** A warning as `GET /employees/{id}/warnings` returns it. */
export type Warning = { id: string; issued_on: string; body: string; version: number }

export const MAX_BODY = 1200 // EmployeeWarnings::MAX_BODY: the form's one page
const pathOf = (emp: string) => `/employees/${emp}/warnings`

/** The employee's warnings (إنذار, Release 3 item 2): HR writes each case's text and prints «نموذج انذار»; the CEO reads. */
export function Warnings({ emp, archived }: { emp: Row; archived: boolean }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('warning.manage')
  const { data, err, ready } = useApi<{ items: Warning[] }>(pathOf(emp.id), { fresh: true })
  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('warnings.title')}</CardTitle>
        {manage && !archived && <WarningDialog emp={emp.id} />}
      </CardHeader>
      <CardContent className="space-y-4 p-0">
        <div className="px-5"><ErrorBanner err={err} shown={[]} /></div>
        {!(ready && data) ? (
          !err && <Skeleton className="mx-5 h-40" />
        ) : data.items.length === 0 ? (
          <EmptyState icon={TriangleAlert} title={t('warnings.empty')} />
        ) : (
          <DataList<Warning>
            label={t('warnings.title')}
            rows={data.items}
            rowKey={(w) => w.id}
            title={{ header: t('warnings.field.issuedOn'), cell: (w) => <bdi dir="ltr">{w.issued_on}</bdi> }}
            fields={[{ header: t('warnings.field.body'), cell: (w) => <span className="line-clamp-2 whitespace-pre-line">{w.body}</span> }]}
            actions={(w) => (
              <div className="flex flex-wrap justify-end gap-1">
                {canUsePdf(can, 'view', 'warning') && <FormButton warning={w} name={String(emp.name_ar)} />}
                {manage && !archived && <WarningDialog emp={emp.id} warning={w} />}
                {manage && <RemoveDialog emp={emp.id} warning={w} />}
              </div>
            )}
          />
        )}
      </CardContent>
    </Card>
  )
}

function useWrite(emp: string) {
  const save = useSave()
  return (tail: string, method: string, body: unknown) => save<Row>(`${pathOf(emp)}${tail}`, { method, body }, [pathOf(emp)])
}

function WarningDialog({ emp, warning }: { emp: string; warning?: Warning }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  const { data: templates } = useApi<{ items: WarningTemplate[] }>(WARNING_TEMPLATES_PATH)
  const ready = (templates?.items ?? []).filter((x) => x.active)
  const ns = warning ? `w-${warning.id}-` : 'w-new-'
  return (
    <FormDialog
      title={t(warning ? 'warnings.edit.title' : 'warnings.give.title')}
      trigger={<Button type="button" variant={warning ? 'ghost' : 'outline'} size={warning ? 'sm' : 'default'}>{t(warning ? 'warnings.edit.open' : 'warnings.give.open')}</Button>}
      init={{ issued_on: warning?.issued_on ?? cairoToday(), template: '', body: warning?.body ?? '' }}
      reloadKey={warning?.version ?? 0}
      validate={(f): Errs => (f.body.trim().length >= 10 ? {} : { body: t('warnings.error.body') })}
      submit={(f) => (warning
        ? write(`/${warning.id}`, 'PUT', { issued_on: f.issued_on, body: f.body.trim(), version: warning.version })
        : write('', 'POST', { issued_on: f.issued_on, body: f.body.trim() }))}
      shown={['issued_on', 'body']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="issued_on" ns={ns} type="date" label={t('warnings.field.issuedOn')} values={values} set={set} errs={errs} />
          {ready.length > 0 && (
            <SelectField
              name="template"
              label={t('warnings.field.template')}
              blank={t('warnings.freeText')}
              options={ready.map((x) => [x.id, x.title])}
              values={values}
              errs={errs}
              set={(k, v) => {
                set(k, v)
                const picked = ready.find((x) => x.id === v)
                if (picked) set('body', picked.body)   // the text stays free to edit
              }}
            />
          )}
          <Field name="body" id={`${ns}body`} label={t('warnings.field.body')} errs={errs}>
            {(p) => <Textarea {...p} rows={6} maxLength={MAX_BODY} value={values.body} onChange={(e) => set('body', e.target.value)} />}
          </Field>
          <p className="text-[13px] text-muted-foreground">{t('warnings.bodyHint')}</p>
        </>
      )}
    </FormDialog>
  )
}

function RemoveDialog({ emp, warning }: { emp: string; warning: Warning }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('warnings.remove.title')}
      description={t('warnings.remove.description')}
      trigger={<Button type="button" variant="ghost" size="sm">{t('warnings.remove.open')}</Button>}
      init={{}}
      reloadKey={warning.version}
      footer="warnings.remove.open"
      destructive
      submit={() => write(`/${warning.id}`, 'DELETE', { version: warning.version })}
      shown={[]}
    >
      {() => null}
    </FormDialog>
  )
}

function FormButton({ warning, name }: { warning: Warning; name: string }) {
  const { t } = useTranslation()
  return (
    <Dialog>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" size="sm"><FileText aria-hidden />{t('hrForms.warning')}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('hrForms.warning')}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi> · <bdi dir="ltr">{warning.issued_on}</bdi></DialogDescription>
        </DialogHeader>
        <DialogBody><PdfPanel type="warning" subject={warning.id} /></DialogBody>
      </DialogContent>
    </Dialog>
  )
}
