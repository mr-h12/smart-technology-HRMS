import { Plus, TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { RowActions } from '@/components/common/RowActions'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, type Errs, Field, FormDialog, type Row, TextField } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Textarea } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { MAX_BODY } from './employee-warnings'
import { ListCard } from './sites'

/** A ready-made violation text as `GET /warning-templates` returns it. */
export type WarningTemplate = { id: string; title: string; body: string; active: boolean; version: number }
export const WARNING_TEMPLATES_PATH = '/warning-templates'

function TemplateDialog({ template, ...dialog }: { template?: WarningTemplate } & Partial<Controlled>) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      {...dialog}
      title={t(template ? 'warningTemplates.edit' : 'warningTemplates.add')}
      trigger={template ? undefined : <Button type="button" variant="outline" size="sm"><Plus />{t('warningTemplates.add')}</Button>}
      init={{ title: template?.title ?? '', body: template?.body ?? '' }}
      reloadKey={template?.version}
      validate={(f): Errs => ({
        ...(f.title.trim() ? {} : { title: t('warningTemplates.error.title') }),
        ...(f.body.trim().length >= 10 ? {} : { body: t('warnings.error.body') }),
      })}
      submit={(f) => {
        const body = { title: f.title.trim(), body: f.body.trim() }
        return template
          ? save(`${WARNING_TEMPLATES_PATH}/${template.id}`, { method: 'PATCH', body: { ...body, version: template.version } }, [WARNING_TEMPLATES_PATH])
          : save(WARNING_TEMPLATES_PATH, { body }, [WARNING_TEMPLATES_PATH])
      }}
      shown={['title', 'body']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="title" ns="tpl-" label={t('warningTemplates.title')} maxLength={80} values={values} set={set} errs={errs} />
          <Field name="body" id="tpl-body" label={t('warningTemplates.body')} errs={errs}>
            {(p) => <Textarea {...p} rows={6} maxLength={MAX_BODY} value={values.body} onChange={(e) => set('body', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

/**
 * HR's ready-made violation texts (owner 2026-12-09, warnings س1 ب): add, edit, stop and restart. A warning copies the text when it
 * is written, so a change here never touches a warning already given.
 */
export function WarningTemplatesTab() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('warning.manage')
  const save = useSave()
  const { data, err, ready } = useApi<{ items: WarningTemplate[] }>(WARNING_TEMPLATES_PATH)
  const [edit, setEdit] = useState<WarningTemplate>()
  const rows = data?.items ?? []
  const toggle = (w: WarningTemplate) =>
    save<Row>(`${WARNING_TEMPLATES_PATH}/${w.id}`, { method: 'PATCH', body: { active: !w.active, version: w.version } }, [WARNING_TEMPLATES_PATH])
      .then(() => toast.success(t(w.active ? 'warningTemplates.stopped' : 'warningTemplates.started', { name: w.title })))
      .catch((e: unknown) => toast.error(e instanceof Error ? e.message : String(e)))
  return (
    <ListCard
      title={t('settings.tab.warningTemplates')}
      description={t('settings.desc.warningTemplates')}
      action={manage && <TemplateDialog />}
      err={err}
      loading={!ready}
      empty={!rows.length}
      icon={TriangleAlert}
    >
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{t('warningTemplates.title')}</TableHead>
            <TableHead>{t('warningTemplates.body')}</TableHead>
            <TableHead>{t('common.status')}</TableHead>
            <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((w) => (
            <TableRow key={w.id}>
              <TableCell className="font-medium">{w.title}</TableCell>
              <TableCell><span className="line-clamp-2 whitespace-pre-line">{w.body}</span></TableCell>
              <TableCell><StatusBadge variant={w.active ? 'success' : 'neutral'} label={t(w.active ? 'warningTemplates.active' : 'warningTemplates.inactive')} /></TableCell>
              <TableCell className="text-end">
                <RowActions items={manage ? [{ label: t('warningTemplates.edit'), onSelect: () => setEdit(w) }, { label: t(w.active ? 'warningTemplates.stop' : 'warningTemplates.start'), onSelect: () => void toggle(w) }] : []} />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
      {edit && <TemplateDialog template={edit} open onOpenChange={() => setEdit(undefined)} />}
    </ListCard>
  )
}
