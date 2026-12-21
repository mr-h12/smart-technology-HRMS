import { Check, RefreshCw, Replace, Save } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/common/Alert'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, Field, toErrs } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Card, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { useAuth } from '@/lib/auth'
import type { FingerprintDay } from '@/lib/fingerprint-import'
import { useApi, useSave } from '@/lib/query'
import { cn, FOCUS } from '@/lib/utils'
import { errorKey } from './attendance-import'
import { dayKey, Days } from './fingerprint-import'

const BASE = '/attendance/fingerprint-device'

type Status = {
  enabled: boolean; configured: boolean; last_pull_at: string | null; last_success_at: string | null; last_error: string | null
  failures: number; device_time: string | null; server_time: string; punches: number; waiting: number
}
type Waiting = { days: FingerprintDay[] }
type Decision = { replaced: number; kept: number; errors: { employee_id: string; date: string; code: string; message: string }[] }
type Settings = { enabled: boolean; host: string | null; port: number; comm_key_set: boolean; version: number }

/** Cairo date and time as YYYY-MM-DD HH:MM, the same in both languages and beside the device's own clock. */
const when = (iso: string | null) =>
  iso ? <bdi dir="ltr">{new Date(iso).toLocaleString('en-CA', { timeZone: 'Africa/Cairo', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }).replace(',', '')}</bdi> : '—'

/**
 * The fingerprint device link (device link spec): the link's state and «سحب الآن» for HR, the days that wait for HR's decision, and
 * the Developer's device settings. Days the device makes are saved on their own; only conflict and leave days wait here.
 */
export function DeviceLink() {
  const { t } = useTranslation()
  const { can } = useAuth()
  const save = useSave()
  const { data: status, err, reload } = useApi<Status>(BASE)
  const { data: waiting, reload: reloadWaiting } = useApi<Waiting>(`${BASE}/waiting`)
  const [ticked, setTicked] = useState<Set<string>>(new Set())
  const [result, setResult] = useState<Decision>()
  const [busy, setBusy] = useState(false)
  const [actErr, setActErr] = useState<unknown>()

  const act = (work: () => Promise<unknown>) => {
    setBusy(true)
    setActErr(undefined)
    work().catch(setActErr).finally(() => { setBusy(false); reload(); reloadWaiting() })
  }
  const pull = () => act(() => save(`${BASE}/pull`, {}, [BASE]))
  const decide = (kind: 'replace' | 'keep') => act(async () => {
    const days = (waiting?.days ?? []).filter((d) => ticked.has(dayKey(d)) && d.existing)
      .map((d) => ({ employee_id: d.employee.id, date: d.date, version: d.existing!.version }))
    const r = await save<Decision>(`${BASE}/waiting`, { body: { [kind]: days } }, [BASE])
    setResult(r)
    setTicked(new Set())
  })
  const toggle = (d: FingerprintDay, on: boolean) => setTicked((s) => {
    const next = new Set(s)
    if (on) next.add(dayKey(d))
    else next.delete(dayKey(d))
    return next
  })

  const state = !status ? undefined : !status.configured ? 'unset' : !status.enabled ? 'off' : status.last_error ? 'down' : 'on'
  const variant = { on: 'success', off: 'neutral', unset: 'neutral', down: 'danger' } as const
  const days = waiting?.days ?? []

  return (
    <>
      <Card className="grid gap-3 p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <CardTitle>{t('attendance.fingerprint.device.title')}</CardTitle>
          {state && <StatusBadge variant={variant[state]} label={t(`attendance.fingerprint.device.state.${state}`)} />}
        </div>
        <ErrorBanner err={err ?? actErr} shown={[]} />
        {status && (
          <dl className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
            <div className="flex gap-2"><dt className="text-muted-foreground">{t('attendance.fingerprint.device.lastSuccess')}</dt><dd>{when(status.last_success_at)}</dd></div>
            <div className="flex gap-2"><dt className="text-muted-foreground">{t('attendance.fingerprint.device.punches')}</dt><dd>{status.punches}</dd></div>
            <div className="flex gap-2"><dt className="text-muted-foreground">{t('attendance.fingerprint.device.deviceTime')}</dt><dd>{status.device_time ? <bdi dir="ltr">{status.device_time}</bdi> : '—'}</dd></div>
            <div className="flex gap-2"><dt className="text-muted-foreground">{t('attendance.fingerprint.device.serverTime')}</dt><dd><bdi dir="ltr">{status.server_time}</bdi></dd></div>
          </dl>
        )}
        {status?.last_error && <p className="text-sm text-destructive">{t('attendance.fingerprint.device.down', { count: status.failures })}</p>}
        <p className="text-sm text-muted-foreground">{t('attendance.fingerprint.device.desc')}</p>
        <div>
          <Button type="button" variant="outline" disabled={busy || !status?.enabled} onClick={pull}>
            <RefreshCw aria-hidden /> {t('attendance.fingerprint.device.pull')}
          </Button>
        </div>
        {result && (
          <Alert tone={result.errors.length ? 'warning' : 'success'}>
            <p className="font-medium">{t('attendance.fingerprint.device.decided', result)}</p>
            {result.errors.map((e) => <p key={`${e.employee_id}|${e.date}`} className="text-sm">{t(errorKey(e.code), { defaultValue: e.message })}</p>)}
          </Alert>
        )}
      </Card>
      {days.length > 0 && (
        <div className="space-y-2">
          <div className="flex flex-wrap items-center gap-2">
            <p className="flex-1 text-sm text-muted-foreground">{t('attendance.fingerprint.device.waitingHint')}</p>
            <Button type="button" disabled={busy || ticked.size === 0} onClick={() => decide('replace')}><Replace aria-hidden /> {t('attendance.fingerprint.device.replaceChosen')}</Button>
            <Button type="button" variant="outline" disabled={busy || ticked.size === 0} onClick={() => decide('keep')}><Check aria-hidden /> {t('attendance.fingerprint.device.keepChosen')}</Button>
          </div>
          <Days days={days} ticked={ticked} onTick={toggle} title="attendance.fingerprint.device.waiting" tick="choose" />
        </div>
      )}
      {can('fingerprint_device.manage') && <DeviceSettings />}
    </>
  )
}

/** The Developer's device address, port and key (owner, 2026-11-29). The key is write only: the page shows whether one is set. */
function DeviceSettings() {
  const { t } = useTranslation()
  const save = useSave()
  const { data, reload } = useApi<Settings>(`${BASE}/settings`, { fresh: true })
  const [form, setForm] = useState<{ enabled?: boolean; host?: string; port?: string; comm_key?: string }>({})
  const [err, setErr] = useState<unknown>()
  const [saved, setSaved] = useState(false)
  if (!data) return null
  const v = { enabled: form.enabled ?? data.enabled, host: form.host ?? data.host ?? '', port: form.port ?? String(data.port), comm_key: form.comm_key ?? '' }
  const errs = toErrs(err)
  const submit = () => {
    setErr(undefined)
    setSaved(false)
    save(`${BASE}/settings`, { method: 'PUT', body: { enabled: v.enabled, host: v.host || null, port: Number(v.port), ...(v.comm_key !== '' && { comm_key: Number(v.comm_key) }), version: data.version } }, [BASE])
      .then(() => { setForm({}); setSaved(true) }, setErr)
      .finally(reload)
  }
  return (
    <Card className="grid gap-4 p-5">
      <CardTitle>{t('attendance.fingerprint.device.settings')}</CardTitle>
      <label className="inline-flex items-center gap-2 text-sm">
        <input type="checkbox" className={cn(FOCUS, 'size-4 accent-primary')} checked={v.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} />
        {t('attendance.fingerprint.device.enabled')}
      </label>
      <div className="grid gap-4 sm:grid-cols-3">
        <Field name="host" label={t('attendance.fingerprint.device.host')} errs={errs}>{(p) => <Input {...p} dir="ltr" value={v.host} onChange={(e) => setForm({ ...form, host: e.target.value })} />}</Field>
        <Field name="port" label={t('attendance.fingerprint.device.port')} errs={errs}>{(p) => <Input {...p} dir="ltr" inputMode="numeric" value={v.port} onChange={(e) => setForm({ ...form, port: e.target.value })} />}</Field>
        <Field name="comm_key" label={t('attendance.fingerprint.device.commKey')} errs={errs}>
          {(p) => <Input {...p} type="password" autoComplete="off" dir="ltr" inputMode="numeric" placeholder={data.comm_key_set ? t('attendance.fingerprint.device.commKeySet') : ''} value={v.comm_key} onChange={(e) => setForm({ ...form, comm_key: e.target.value })} />}
        </Field>
      </div>
      <ErrorBanner err={err} shown={['host', 'port', 'comm_key']} />
      {saved && <Alert tone="success"><p>{t('attendance.fingerprint.device.saved')}</p></Alert>}
      <div><Button type="button" onClick={submit}><Save aria-hidden /> {t('common.save')}</Button></div>
    </Card>
  )
}
