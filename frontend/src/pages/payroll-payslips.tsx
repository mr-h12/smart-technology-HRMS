import { useQueryClient } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/common/Alert'
import { StatusBadge } from '@/components/common/StatusBadge'
import { ErrorBanner, FormDialog, localName, type Row } from '@/components/form'
import { downloadFile, type PdfExport, STATUS } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { ApiError } from '@/lib/api'
import { useAuth } from '@/lib/auth'
import type { PayslipList, PayslipRun } from '@/lib/payslips'
import { queryKey, useApi, useSave } from '@/lib/query'
import { type PayrollStatus, staleToast } from './payroll-close'

/** The payslip UI exists for an approved monthly group, for who may issue them and read the payroll. */
export const payslipsOn = (can: (a: string) => boolean, group: string, state: string | undefined) =>
  state === 'approved' && group !== 'day_laborer' && can('hr_forms.generate') && can('payroll.view')

/** The period's current payslip rows and bundle state (one cache entry for the page and its row actions). */
export const usePayslips = (path: string | null, on: boolean) => useApi<PayslipList>(on && path ? `${path}/payslips` : null)

/** One line's issue button (re-issue when a row exists), the row's status and, once ready, its download. */
export function PayslipRowAction({ employeeId, row, path, version }: { employeeId: string; row: PdfExport | undefined; path: string; version: number | null }) {
  const { t } = useTranslation()
  const save = useSave()
  const key = useRef<string>(undefined)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<unknown>()
  async function run(job: () => Promise<unknown>) {
    setBusy(true)
    setError(undefined)
    try {
      await job()
    } catch (e) {
      if (!staleToast(e, t, [409, 423])) setError(e)
      else key.current = undefined
    } finally {
      setBusy(false)
    }
  }
  const issue = () => run(async () => {
    key.current ??= crypto.randomUUID()
    await save<PayslipRun>(`${path}/payslips`, { body: { version, idempotency_key: key.current, employee_id: employeeId } })
    key.current = undefined
  })
  return (
    <div className="grid justify-items-start gap-2">
      {row && <StatusBadge variant={STATUS[row.status]} label={t(`hrForms.${row.status}`)} />}
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant={row ? 'outline' : 'default'} disabled={busy || row?.status === 'pending'} onClick={() => void issue()}>
          {t(row ? 'payroll.payslip.reissue' : 'payroll.payslip.issueOne')}
        </Button>
        {row?.status === 'ready' && (
          <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void run(() => downloadFile(`/hr-form-exports/${row.id}/download`, row.file_name))}>
            <Download aria-hidden />{t('hrForms.download')}
          </Button>
        )}
      </div>
      <ErrorBanner err={error} shown={[]} />
    </div>
  )
}

/** The bar under the close/payout bar: issue every line's payslip and download them as one PDF. */
export function PayslipActions({ group, start, path, payroll }: { group: string; start: string; path: string; payroll: PayrollStatus }) {
  const { t, i18n } = useTranslation()
  const { can } = useAuth()
  const qc = useQueryClient()
  const save = useSave()
  const on = payslipsOn(can, group, payroll.state)
  const { data, reload } = usePayslips(path, on)
  const { data: sheet } = useApi<{ lines: { employee: Row }[] }>(on ? path : null)
  const key = useRef<string>(undefined)
  const [skipped, setSkipped] = useState<PayslipRun['skipped']>([])
  const [error, setError] = useState<unknown>()
  const [busy, setBusy] = useState(false)
  const [waiting, setWaiting] = useState(false)
  const [notReady, setNotReady] = useState(false)
  const bundle = data?.bundle.status
  const polling = bundle === 'pending' || waiting || !!data?.rows.some((r) => r.status === 'pending')
  const fileName = `payslips-${group}-${start}.pdf`
  const fetchFile = () => downloadFile(`${path}/payslips/bundle/download`, fileName)

  useEffect(() => {
    if (!polling) return
    const timer = window.setInterval(reload, 3000)
    return () => window.clearInterval(timer)
  }, [polling, reload])
  // a payslip issued elsewhere (a row action) may be the one the not-ready answer named
  const issued = data?.rows.map((r) => `${r.id}:${r.status}`).join()
  useEffect(() => setNotReady(false), [issued])
  useEffect(() => {
    if (!waiting || (bundle !== 'ready' && bundle !== 'failed')) return
    setWaiting(false)
    if (bundle === 'ready') void fetchFile().catch(setError)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fetchFile only closes over path and fileName
  }, [waiting, bundle])

  if (!on) return null

  async function issue() {
    key.current ??= crypto.randomUUID()
    try {
      const run = await save<PayslipRun>(`${path}/payslips`, { body: { version: payroll.version, idempotency_key: key.current } })
      key.current = undefined
      setNotReady(false)
      setSkipped(run.skipped)
    } catch (e) {
      if (!staleToast(e, t, [409, 423])) throw e
      key.current = undefined
    }
  }
  async function build() {
    setBusy(true)
    setError(undefined)
    setNotReady(false)
    try {
      const { status } = await save<{ status: 'ready' | 'pending' }>(`${path}/payslips/bundle`)
      if (status === 'ready') await fetchFile()
      else {
        // the list must say what the job does now, or a failure from an earlier run would end the wait at once
        await qc.refetchQueries({ queryKey: queryKey(`${path}/payslips`) })
        setWaiting(true)
      }
    } catch (e) {
      if (e instanceof ApiError && e.status === 409 && e.code === 'payslips_not_ready') setNotReady(true)
      else if (!staleToast(e, t, [409, 423])) setError(e)
    } finally {
      setBusy(false)
    }
  }
  const names = skipped.map((s) => sheet?.lines.find((l) => l.employee.id === s.employee_id)?.employee).map((e, i) => (e ? localName(e, i18n.language) : skipped[i]!.employee_id))
  const again = !!data?.rows.length // before the list answers the plain button stays disabled, so a second run is never sent unconfirmed
  const k = (x: string) => t(`payroll.payslip.${x}`)

  return (
    <div className="grid gap-3 border-b p-4">
      <div className="flex flex-wrap items-center gap-2">
        {again ? (
          <FormDialog title={k('confirmTitle')} description={k('confirm')} footer="payroll.payslip.issueAction" init={{}} shown={[]} submit={issue}
            trigger={<Button type="button">{k('issue')}</Button>}>
            {() => null}
          </FormDialog>
        ) : (
          <Button type="button" disabled={busy || !data} onClick={() => { setBusy(true); setError(undefined); issue().catch(setError).finally(() => setBusy(false)) }}>{k('issue')}</Button>
        )}
        {can('hr_forms.view') && (
          <Button type="button" variant="outline" disabled={busy || waiting || bundle === 'pending' || notReady} onClick={() => void build()}>
            {bundle === 'failed' ? k('retry') : k('downloadAll')}
          </Button>
        )}
        {(waiting || bundle === 'pending') && <p role="status" className="text-sm text-muted-foreground">{k('building')}</p>}
        {bundle === 'failed' && !waiting && <p role="alert" className="text-sm text-destructive">{k('failed')}</p>}
        {notReady && <p role="alert" className="text-sm text-muted-foreground">{k('notReady')}</p>}
      </div>
      <ErrorBanner err={error} shown={[]} />
      {skipped.length > 0 && (
        <div data-testid="payslip-skipped" className="grid gap-2">
          <Alert tone="warning" title={k('skipped')}>
            <ul className="list-disc ps-4">{names.map((n, i) => <li key={i} className="break-words">{n}: {k('skippedNetOverridden')}</li>)}</ul>
          </Alert>
          <Button type="button" size="sm" variant="ghost" className="justify-self-start" onClick={() => setSkipped([])}>{k('dismiss')}</Button>
        </div>
      )}
    </div>
  )
}
