import { Package, Plus } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { toast } from 'sonner'
import { RowActions } from '@/components/common/RowActions'
import { StatusBadge } from '@/components/common/StatusBadge'
import { type Controlled, FormDialog, type Row, TextField } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'
import { CUSTODY_KINDS_PATH, type CustodyKind } from './employee-custody'
import { ListCard } from './sites'

/** The built-in kinds; their codes never change, and a mobile line keeps its number field. No cash custody (owner 2026-12-14). */
const BUILT_IN = ['mobile_line', 'mobile_phone', 'laptop', 'tool', 'vehicle', 'document', 'other']

function KindDialog({ kind, ...dialog }: { kind?: CustodyKind } & Partial<Controlled>) {
  const { t } = useTranslation()
  const save = useSave()
  return (
    <FormDialog
      {...dialog}
      title={t(kind ? 'custodyKinds.edit' : 'custodyKinds.add')}
      trigger={kind ? undefined : <Button type="button" variant="outline" size="sm"><Plus />{t('custodyKinds.add')}</Button>}
      init={{ name_ar: kind?.name_ar ?? '', name_en: kind?.name_en ?? '' }}
      reloadKey={kind?.version}
      validate={(f): Record<string, string> => (f.name_ar.trim() ? {} : { name_ar: t('custodyKinds.error.nameAr') })}
      submit={(f) => {
        const body = { name_ar: f.name_ar.trim(), name_en: f.name_en.trim() || null }
        return kind
          ? save(`${CUSTODY_KINDS_PATH}/${kind.id}`, { method: 'PATCH', body: { ...body, version: kind.version } }, [CUSTODY_KINDS_PATH])
          : save(CUSTODY_KINDS_PATH, { body }, [CUSTODY_KINDS_PATH])
      }}
      shown={['name_ar', 'name_en']}
    >
      {(f) => (
        <>
          <TextField name="name_ar" ns="kind-" label={t('custodyKinds.nameAr')} maxLength={60} {...f} />
          <TextField name="name_en" ns="kind-" dir="ltr" label={t('custodyKinds.nameEn')} maxLength={60} {...f} />
        </>
      )}
    </FormDialog>
  )
}

/**
 * HR's list of custody kinds (owner 2026-12-09): add, rename, stop and restart. A kind is never deleted, so an old item keeps its kind;
 * a stopped kind is not offered for a new item.
 */
export function CustodyKindsTab() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const manage = can('custody.manage')
  const save = useSave()
  const { data, err, ready } = useApi<{ items: CustodyKind[] }>(CUSTODY_KINDS_PATH)
  const [edit, setEdit] = useState<CustodyKind>()
  const rows = data?.items ?? []
  const toggle = (k: CustodyKind) =>
    save<Row>(`${CUSTODY_KINDS_PATH}/${k.id}`, { method: 'PATCH', body: { active: !k.active, version: k.version } }, [CUSTODY_KINDS_PATH])
      .then(() => toast.success(t(k.active ? 'custodyKinds.stopped' : 'custodyKinds.started', { name: k.name_ar })))
      .catch((e: unknown) => toast.error(e instanceof Error ? e.message : String(e)))
  return (
    <ListCard
      title={t('settings.tab.custodyKinds')}
      description={t('settings.desc.custodyKinds')}
      action={manage && <KindDialog />}
      err={err}
      loading={!ready}
      empty={!rows.length}
      icon={Package}
    >
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{t('custodyKinds.nameAr')}</TableHead>
            <TableHead>{t('custodyKinds.nameEn')}</TableHead>
            <TableHead>{t('common.status')}</TableHead>
            <TableHead><span className="sr-only">{t('common.actions')}</span></TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {rows.map((k) => (
            <TableRow key={k.id}>
              <TableCell className="font-medium">{k.name_ar}{BUILT_IN.includes(k.code) && <span className="ms-2 text-xs text-muted-foreground">{t('custodyKinds.builtIn')}</span>}</TableCell>
              <TableCell><bdi dir="ltr">{k.name_en ?? '—'}</bdi></TableCell>
              <TableCell><StatusBadge variant={k.active ? 'success' : 'neutral'} label={t(k.active ? 'custodyKinds.active' : 'custodyKinds.inactive')} /></TableCell>
              <TableCell className="text-end">
                <RowActions items={manage ? [{ label: t('custodyKinds.edit'), onSelect: () => setEdit(k) }, { label: t(k.active ? 'custodyKinds.stop' : 'custodyKinds.start'), onSelect: () => void toggle(k) }] : []} />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
      {edit && <KindDialog kind={edit} open onOpenChange={() => setEdit(undefined)} />}
    </ListCard>
  )
}
