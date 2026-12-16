import { MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { DataList } from '@/components/common/DataList'
import { EmptyState } from '@/components/common/EmptyState'
import { type Errs, ErrorBanner, Field, FormDialog, type Row, SelectField } from '@/components/form'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Textarea } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/misc'
import { useAuth } from '@/lib/auth'
import { useApi, useSave } from '@/lib/query'

export const MESSAGE_KINDS = ['congratulation', 'condolence', 'alert', 'warning', 'general'] as const
export const MAX_BODY = 2000 // EmployeeMessages::MAX_BODY
/** «{الاسم}» in a message becomes each employee's name (EmployeeMessages::NAME). */
export const NAME_TOKEN = '{الاسم}'

/** A logged message as the API answers it; a send also answers its `wa_url`. */
export type Message = {
  id: string; employee_id: string; kind: (typeof MESSAGE_KINDS)[number] | 'payslip'; channel: 'whatsapp' | 'email'; phone: string | null; body: string
  email?: string | null; status?: 'queued' | 'sent' | 'failed' | null
  batch_id: string | null; sent_at: string; sent_by: string | null; name_ar?: string; wa_url?: string
}

const pathOf = (emp: string) => `/employees/${emp}/messages`

/** Opens the chat in a new tab, with the text filled in; HR presses send in WhatsApp. */
export const openWhatsApp = (url: string) => window.open(url, '_blank', 'noopener,noreferrer')

/** The fields of a message: its kind (picking one fills its starter text while the text is still a starter or empty) and the text. */
export function MessageFields({ ns, f }: { ns: string; f: { values: Row; set: (k: string, v: string) => void; errs: Errs } }) {
  const { t } = useTranslation()
  const starters = MESSAGE_KINDS.map((k) => t(`hrMessages.starter.${k}`))
  return (
    <>
      <SelectField
        name="kind"
        label={t('hrMessages.field.kind')}
        options={MESSAGE_KINDS.map((k) => [k, t(`hrMessages.kind.${k}`)])}
        values={f.values}
        errs={f.errs}
        set={(k, v) => {
          f.set(k, v)
          if (!f.values.body.trim() || starters.includes(f.values.body)) f.set('body', t(`hrMessages.starter.${v}`))
        }}
      />
      <Field name="body" id={`${ns}body`} label={t('hrMessages.field.body')} errs={f.errs}>
        {(p) => <Textarea {...p} rows={5} maxLength={MAX_BODY} value={f.values.body} onChange={(e) => f.set('body', e.target.value)} />}
      </Field>
      <p className="text-xs text-muted-foreground">{t('hrMessages.nameHint', { token: NAME_TOKEN })}</p>
    </>
  )
}

/**
 * The employee's messages (Release 3 item 3): every message HR sent, logged on the file. A new message is logged, then its WhatsApp
 * chat opens with the text filled in (wa.me; HR presses send). The CEO reads the log.
 */
export function Messages({ emp, archived }: { emp: Row; archived: boolean }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  const { data, err, ready } = useApi<{ items: Message[] }>(pathOf(emp.id), { fresh: true })
  return (
    <Card className="overflow-hidden">
      <CardHeader className="flex-wrap items-center">
        <CardTitle>{t('hrMessages.title')}</CardTitle>
        {can('message.send') && !archived && <SendDialog emp={emp} />}
      </CardHeader>
      <CardContent className="space-y-4 p-0">
        <div className="px-5"><ErrorBanner err={err} shown={[]} /></div>
        {!(ready && data) ? (
          !err && <Skeleton className="mx-5 h-40" />
        ) : data.items.length === 0 ? (
          <EmptyState icon={MessageCircle} title={t('hrMessages.empty')} />
        ) : (
          <DataList<Message>
            label={t('hrMessages.title')}
            rows={data.items}
            rowKey={(m) => m.id}
            title={{ header: t('hrMessages.field.body'), cell: (m) => <span className="line-clamp-3 whitespace-pre-line">{m.body}</span> }}
            fields={[
              { header: t('hrMessages.field.kind'), cell: (m) => <Badge variant="info">{t(`hrMessages.kind.${m.kind}`)}</Badge> },
              { header: t('hrMessages.field.sentAt'), cell: (m) => <bdi dir="ltr">{m.sent_at.slice(0, 16).replace('T', ' ')}</bdi> },
              { header: t('hrMessages.field.to'), cell: (m) => <span><bdi dir="ltr">{m.channel === 'email' ? m.email : m.phone}</bdi>{m.sent_by && <span className="text-muted-foreground"> · {m.sent_by}</span>}</span> },
              { header: t('hrMessages.field.channel'), cell: (m) => <span className="flex flex-wrap gap-1">{t(`hrMessages.channel.${m.channel}`)}{m.status && <EmailStatus status={m.status} />}</span> },
            ]}
          />
        )}
      </CardContent>
    </Card>
  )
}

const STATUS_VARIANT = { queued: 'info', sent: 'success', failed: 'danger' } as const

/** Where a payslip email stands: queued (waits for its PDF and the mail queue), sent, or failed. */
export function EmailStatus({ status }: { status: 'queued' | 'sent' | 'failed' }) {
  const { t } = useTranslation()
  return <Badge variant={STATUS_VARIANT[status]}>{t(`hrMessages.emailStatus.${status}`)}</Badge>
}

function SendDialog({ emp }: { emp: Row }) {
  const { t } = useTranslation()
  const save = useSave()
  const noPhone = !emp.phone
  return (
    <FormDialog
      title={t('hrMessages.send.title')}
      description={noPhone ? t('hrMessages.noPhone') : <bdi dir="ltr">{String(emp.phone)}</bdi>}
      trigger={<Button type="button" variant="outline"><MessageCircle aria-hidden />{t('hrMessages.send.open')}</Button>}
      init={{ kind: 'general', body: '' }}
      footer="hrMessages.send.submit"
      validate={(f): Errs => (f.body.trim().length >= 2 ? {} : { body: t('hrMessages.error.body') })}
      submit={(f) => save<Message>(pathOf(emp.id), { method: 'POST', body: { kind: f.kind, body: f.body.trim() } }, [pathOf(emp.id)])}
      onDone={(m) => m.wa_url && openWhatsApp(m.wa_url)}
      shown={['kind', 'body', 'employee_id']}
    >
      {(f) => <MessageFields ns={`msg-${emp.id}-`} f={f} />}
    </FormDialog>
  )
}
