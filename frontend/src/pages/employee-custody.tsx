import { FileText, Package } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { EmptyState } from '@/components/common/EmptyState'
import { cairoToday, ErrorBanner, Field, FormDialog, localName, type Row, SelectField, TextField, useMoney } from '@/components/form'
import { canUsePdf, PdfPanel } from '@/components/PdfPanel'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'

/** A custody kind from HR's list in Settings; `mobile_line` and `money` are the built-in codes with their own fields. */
export type CustodyKind = { id: string; code: string; name_ar: string; name_en: string | null; active: boolean; version: number }
export const CUSTODY_KINDS_PATH = '/custody-kinds'

/** A custody item as `GET /employees/{id}/custody` returns it; `returned_on` null while the employee still holds it. */
export type CustodyItem = {
  id: string; kind: string; kind_name_ar: string | null; kind_name_en: string | null; description: string; identifier: string | null
  amount: string | null; handed_on: string; returned_on: string | null; return_note: string | null; note: string | null; version: number
}

const pathOf = (emp: string) => `/employees/${emp}/custody`

/**
 * The employee's custody (عهدة, Release 3 item 5): what they hold and what came back. HR hands items, records returns (after the
 * employee left too), corrects and removes a wrong entry; the CEO reads. A mobile line prints its receipt «استلام خط موبايل».
 * Clearance waits until every item is back.
 */
export function Custody({ emp, archived }: { emp: Row; archived: boolean }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const money = useMoney()
  const manage = can('custody.manage')
  const { data, err, ready } = useApi<{ items: CustodyItem[] }>(pathOf(emp.id), { fresh: true })
  const held = data?.items.filter((i) => i.returned_on === null).length ?? 0
  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('custody.title')}</CardTitle>
        {manage && !archived && <HandDialog emp={emp.id} />}
      </CardHeader>
      <CardContent className="space-y-4 p-0">
        <div className="px-5"><ErrorBanner err={err} shown={[]} /></div>
        {!(ready && data) ? (
          !err && <Skeleton className="mx-5 h-40" />
        ) : data.items.length === 0 ? (
          <EmptyState icon={Package} title={t('custody.empty')} />
        ) : (
          <>
            <p className="px-5 text-sm text-muted-foreground">{t(held ? 'custody.heldCount' : 'custody.allBack', { count: held })}</p>
            <DataList<CustodyItem>
              label={t('custody.title')}
              rows={data.items}
              rowKey={(i) => i.id}
              title={{ header: t('custody.field.description'), cell: (i) => <span>{i.description}{i.identifier && <> · <bdi dir="ltr">{i.identifier}</bdi></>}{i.amount !== null && <> · <bdi>{money(i.amount)}</bdi></>}</span> }}
              fields={[
                { header: t('custody.field.kind'), cell: (i) => localName({ name_ar: i.kind_name_ar ?? i.kind, name_en: i.kind_name_en }, i18n.language) },
                { header: t('custody.field.handedOn'), cell: (i) => <bdi dir="ltr">{i.handed_on}</bdi> },
                {
                  header: t('common.status'),
                  cell: (i) => i.returned_on === null
                    ? <Badge variant="warning">{t('custody.held')}</Badge>
                    : <Badge variant="success">{t('custody.returnedOn')} <bdi dir="ltr">{i.returned_on}</bdi></Badge>,
                },
              ]}
              actions={(i) => (
                <div className="flex flex-wrap justify-end gap-1">
                  {i.kind === 'mobile_line' && canUsePdf(can, 'view', 'mobile_line_receipt') && <ReceiptButton item={i} name={String(emp.name_ar)} />}
                  {manage && i.returned_on === null && <ReturnDialog emp={emp.id} item={i} />}
                  {manage && i.returned_on !== null && <UndoReturnDialog emp={emp.id} item={i} />}
                  {manage && <EditDialog emp={emp.id} item={i} />}
                  {manage && <RemoveDialog emp={emp.id} item={i} />}
                </div>
              )}
            />
          </>
        )}
      </CardContent>
    </Card>
  )
}

function useWrite(emp: string) {
  const save = useSave()
  return (tail: string, method: string, body: unknown) => save<Row>(`${pathOf(emp)}${tail}`, { method, body }, [pathOf(emp)])
}

/** The kinds a new item may take (the active ones), plus the item's own kind when HR stopped it since. */
function useKindOptions(current?: string): [string, string][] {
  const { i18n } = useTranslation()
  const { data } = useApi<{ items: CustodyKind[] }>(CUSTODY_KINDS_PATH)
  return (data?.items ?? []).filter((k) => k.active || k.code === current).map((k) => [k.code, localName(k, i18n.language)])
}

function ItemFields({ ns, f, current }: { ns: string; f: { values: Row; set: (k: string, v: string) => void; errs: Record<string, string> }; current?: string }) {
  const { t } = useTranslation()
  const options = useKindOptions(current)
  return (
    <>
      <SelectField name="kind" label={t('custody.field.kind')} options={options} {...f} />
      <TextField name="description" ns={ns} label={t('custody.field.description')} maxLength={255} {...f} />
      <TextField name="identifier" ns={ns} dir="ltr" label={t(f.values.kind === 'mobile_line' ? 'custody.field.lineNumber' : 'custody.field.identifier')} maxLength={100} {...f} />
      {f.values.kind === 'money' && <TextField name="amount" ns={ns} dir="ltr" inputMode="decimal" label={t('custody.field.amount')} {...f} />}
      <TextField name="handed_on" ns={ns} type="date" label={t('custody.field.handedOn')} {...f} />
      <TextField name="note" ns={ns} label={t('custody.field.note')} {...f} />
    </>
  )
}

const SHOWN = ['kind', 'description', 'identifier', 'amount', 'handed_on', 'note']
const clean = (f: Row) => ({
  kind: f.kind, description: f.description.trim(), identifier: f.identifier.trim() || null, amount: f.kind === 'money' ? f.amount.trim() || null : null,
  handed_on: f.handed_on, note: f.note.trim() || null,
})

const validate = (t: (k: string) => string) => (f: Row) => ({
  ...(f.description.trim() ? {} : { description: t('custody.error.description') }),
  ...(f.kind === 'mobile_line' && !f.identifier.trim() ? { identifier: t('custody.error.lineNumber') } : {}),
  ...(f.kind === 'money' && !/^\d+(\.\d{1,2})?$/.test(f.amount.trim()) ? { amount: t('custody.error.amount') } : {}),
})

function HandDialog({ emp }: { emp: string }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('custody.hand.title')}
      trigger={<Button type="button" variant="outline">{t('custody.hand.open')}</Button>}
      init={{ kind: 'mobile_line', description: '', identifier: '', amount: '', handed_on: cairoToday(), note: '' }}
      validate={validate(t)}
      submit={(f) => write('', 'POST', clean(f))}
      shown={SHOWN}
    >
      {(f) => <ItemFields ns="hand-" f={f} />}
    </FormDialog>
  )
}

function EditDialog({ emp, item }: { emp: string; item: CustodyItem }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('custody.edit.title')}
      trigger={<Button type="button" variant="ghost" size="sm">{t('custody.edit.open')}</Button>}
      init={{ kind: item.kind, description: item.description, identifier: item.identifier ?? '', amount: item.amount === null ? '' : String(Number(item.amount)), handed_on: item.handed_on, note: item.note ?? '' }}
      reloadKey={item.version}
      validate={validate(t)}
      submit={(f) => write(`/${item.id}`, 'PUT', { ...clean(f), version: item.version })}
      shown={SHOWN}
    >
      {(f) => <ItemFields ns={`edit-${item.id}-`} f={f} current={item.kind} />}
    </FormDialog>
  )
}

function ReturnDialog({ emp, item }: { emp: string; item: CustodyItem }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('custody.return.title')}
      description={item.description}
      trigger={<Button type="button" variant="outline" size="sm">{t('custody.return.open')}</Button>}
      init={{ returned_on: cairoToday(), return_note: '' }}
      reloadKey={item.version}
      submit={(f) => write(`/${item.id}/return`, 'POST', { returned_on: f.returned_on, return_note: f.return_note.trim() || null, version: item.version })}
      shown={['returned_on', 'return_note']}
    >
      {({ values, set, errs }) => (
        <>
          <TextField name="returned_on" ns={`ret-${item.id}-`} type="date" label={t('custody.field.returnedOn')} values={values} set={set} errs={errs} />
          <Field name="return_note" id={`ret-${item.id}-note`} label={t('custody.field.returnNote')} errs={errs}>
            {(p) => <Textarea {...p} maxLength={500} value={values.return_note} onChange={(e) => set('return_note', e.target.value)} />}
          </Field>
        </>
      )}
    </FormDialog>
  )
}

function UndoReturnDialog({ emp, item }: { emp: string; item: CustodyItem }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('custody.undo.title')}
      description={t('custody.undo.description')}
      trigger={<Button type="button" variant="ghost" size="sm">{t('custody.undo.open')}</Button>}
      init={{}}
      reloadKey={item.version}
      footer="custody.undo.open"
      submit={() => write(`/${item.id}/return`, 'DELETE', { version: item.version })}
      shown={[]}
    >
      {() => null}
    </FormDialog>
  )
}

function RemoveDialog({ emp, item }: { emp: string; item: CustodyItem }) {
  const { t } = useTranslation()
  const write = useWrite(emp)
  return (
    <FormDialog
      title={t('custody.remove.title')}
      description={t('custody.remove.description')}
      trigger={<Button type="button" variant="ghost" size="sm">{t('custody.remove.open')}</Button>}
      init={{}}
      reloadKey={item.version}
      footer="custody.remove.open"
      destructive
      submit={() => write(`/${item.id}`, 'DELETE', { version: item.version })}
      shown={[]}
    >
      {() => null}
    </FormDialog>
  )
}

function ReceiptButton({ item, name }: { item: CustodyItem; name: string }) {
  const { t } = useTranslation()
  return (
    <Dialog>
      <DialogTrigger asChild>
        <Button type="button" variant="outline" size="sm"><FileText aria-hidden />{t('hrForms.mobileLineReceipt')}</Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('hrForms.mobileLineReceipt')}</DialogTitle>
          <DialogDescription><bdi>{name}</bdi> · <bdi dir="ltr">{item.identifier}</bdi></DialogDescription>
        </DialogHeader>
        <DialogBody><PdfPanel type="mobile_line_receipt" subject={item.id} /></DialogBody>
      </DialogContent>
    </Dialog>
  )
}
