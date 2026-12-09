import { Copy, MessageCircle, Send } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { type Errs, ErrorBanner, FormDialog, type Row } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/misc'
import { useApi, useSave } from '@/lib/query'
import { type Message, MessageFields, NAME_TOKEN, openWhatsApp } from './employee-messages'

const TYPES = ['office', 'engineer', 'permanent_worker', 'day_laborer'] as const
type Result = { batch_id: string; sent: Message[]; skipped: { id: string; name_ar: string }[] }

const copy = (text: string) => void navigator.clipboard?.writeText(text)

/**
 * Group send (Release 3 item 3): HR filters employees by type or site, picks them, and writes one message. Each is logged on its file;
 * the answer lists each chat to open in turn (wa.me, HR presses send) and copy buttons for the numbers and the text, to paste into a
 * WhatsApp broadcast list. No bulk-sending tool.
 */
export function MessagesPage() {
  const { t } = useTranslation()
  const [type, setType] = useState('')
  const [site, setSite] = useState('')
  const [picked, setPicked] = useState<Set<string>>(new Set())
  const [result, setResult] = useState<Result | null>(null)
  const [text, setText] = useState('')
  const sites = useApi<Row[]>('/sites?kind=work&active=true&per_page=100')
  const query = new URLSearchParams({ per_page: '300', ...(type && { type }), ...(site && { site_id: site }) })
  const { data: employees, err, ready } = useApi<Row[]>(`/employees?${query}`, { keep: true })
  const withPhone = (employees ?? []).filter((e) => e.phone)
  const all = withPhone.length > 0 && withPhone.every((e) => picked.has(e.id))
  const toggle = (id: string) => setPicked((s) => { const n = new Set(s); if (n.has(id)) n.delete(id); else n.add(id); return n })
  const save = useSave()

  return (
    <div className="space-y-4">
      <Card>
        <CardHeader className="flex-wrap items-center">
          <CardTitle>{t('hrMessages.group.title')}</CardTitle>
          <FormDialog
            title={t('hrMessages.group.compose', { count: picked.size })}
            trigger={<Button type="button" disabled={picked.size === 0}><Send aria-hidden />{t('hrMessages.group.compose', { count: picked.size })}</Button>}
            init={{ kind: 'general', body: '' }}
            footer="hrMessages.group.submit"
            validate={(f): Errs => (f.body.trim().length >= 2 ? {} : { body: t('hrMessages.error.body') })}
            submit={(f) => {
              setText(f.body.trim())
              return save<Result>('/messages/group', { method: 'POST', body: { kind: f.kind, body: f.body.trim(), employee_ids: [...picked] } }, ['/employees/'])
            }}
            onDone={(r) => { setResult(r); setPicked(new Set()) }}
            shown={['kind', 'body', 'employee_ids']}
          >
            {(f) => <MessageFields ns="group-" f={f} />}
          </FormDialog>
        </CardHeader>
        <CardContent className="space-y-3">
          <p className="text-sm text-muted-foreground">{t('hrMessages.group.hint')}</p>
          <div className="flex flex-wrap gap-3">
            <label className="grid gap-1 text-sm">
              {t('employee.type')}
              <select className="h-10 rounded-md border bg-background px-2" value={type} onChange={(e) => { setType(e.target.value); setPicked(new Set()) }}>
                <option value="">{t('employee.allTypes')}</option>
                {TYPES.map((v) => <option key={v} value={v}>{t(`enum.type.${v}`)}</option>)}
              </select>
            </label>
            <label className="grid gap-1 text-sm">
              {t('hrMessages.group.site')}
              <select className="h-10 rounded-md border bg-background px-2" value={site} onChange={(e) => { setSite(e.target.value); setPicked(new Set()) }}>
                <option value="">{t('hrMessages.group.allSites')}</option>
                {(sites.data ?? []).map((s) => <option key={s.id} value={s.id}>{String(s.name_ar)}</option>)}
              </select>
            </label>
          </div>
          <ErrorBanner err={err} shown={[]} />
          {!ready ? <Skeleton className="h-40" /> : (
            <div className="max-h-[28rem] overflow-auto rounded-md border">
              <label className="flex items-center gap-2 border-b bg-muted/50 px-3 py-2 text-sm font-medium">
                <input type="checkbox" checked={all} onChange={() => setPicked(all ? new Set() : new Set(withPhone.map((e) => e.id)))} />
                {t('hrMessages.group.pickAll', { count: withPhone.length })}
              </label>
              <ul>
                {(employees ?? []).map((e) => (
                  <li key={e.id} className="flex items-center gap-2 border-b px-3 py-2 text-sm last:border-0">
                    <input type="checkbox" aria-label={String(e.name_ar)} disabled={!e.phone} checked={picked.has(e.id)} onChange={() => toggle(e.id)} />
                    <span className="flex-1">{String(e.name_ar)}</span>
                    {e.phone ? <bdi dir="ltr" className="text-muted-foreground">{String(e.phone)}</bdi> : <Badge variant="warning">{t('hrMessages.noPhoneShort')}</Badge>}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </CardContent>
      </Card>

      {result && (
        <Card>
          <CardHeader className="flex-wrap items-center">
            <CardTitle>{t('hrMessages.group.logged', { count: result.sent.length })}</CardTitle>
            <div className="flex flex-wrap gap-2">
              <Button type="button" variant="outline" onClick={() => copy(result.sent.map((m) => m.phone).join('\n'))}><Copy aria-hidden />{t('hrMessages.group.copyNumbers')}</Button>
              <Button type="button" variant="outline" onClick={() => copy(text)}><Copy aria-hidden />{t('hrMessages.group.copyText')}</Button>
            </div>
          </CardHeader>
          <CardContent className="space-y-3">
            {text.includes(NAME_TOKEN) && <p className="text-sm text-muted-foreground">{t('hrMessages.group.nameInBroadcast', { token: NAME_TOKEN })}</p>}
            {result.skipped.length > 0 && <p className="text-sm text-warning">{t('hrMessages.group.skipped', { names: result.skipped.map((s) => s.name_ar).join('، ') })}</p>}
            <ul className="divide-y rounded-md border">
              {result.sent.map((m) => (
                <li key={m.id} className="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                  <span className="flex-1">{m.name_ar}</span>
                  <bdi dir="ltr" className="text-muted-foreground">{m.phone}</bdi>
                  {m.wa_url && <Button type="button" size="sm" variant="outline" onClick={() => openWhatsApp(m.wa_url!)}><MessageCircle aria-hidden />{t('hrMessages.group.open')}</Button>}
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
    </div>
  )
}
