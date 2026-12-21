import { Printer } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { ErrorBanner } from '@/components/form'
import { downloadFile, type PdfExport } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { ApiError } from '@/lib/api'
import { useApi, useSave } from '@/lib/query'

/** The days panel's «طباعة» (E1, #170), and the employee's attendance tab's «طباعة كشف الحضور» (design 2026-12-15): queues the employee's attendance PDF for the period, waits for the render and downloads it. */
export function AttendancePrint({ path, employeeId, name, label }: { path: string; employeeId: string; name: string; label?: string }) {
  const { t } = useTranslation()
  const save = useSave()
  const key = useRef<string>(undefined)
  const [id, setId] = useState<string>()
  const [error, setError] = useState<unknown>()
  const { data: row, err: statusErr, reload } = useApi<PdfExport>(id ? `/hr-form-exports/${id}` : null, { fresh: true })
  const waiting = !!id && (!row || row.status === 'pending')

  useEffect(() => {
    if (!waiting) return
    const timer = window.setInterval(reload, 2000)
    return () => window.clearInterval(timer)
  }, [waiting, reload])
  useEffect(() => {
    if (!statusErr) return
    setId(undefined)   // the status read failed: stop polling and free the button
    setError(statusErr)
  }, [statusErr])
  useEffect(() => {
    if (!id || !row || row.id !== id || row.status === 'pending') return
    setId(undefined)
    key.current = undefined
    if (row.status === 'failed') setError(new Error(t('hrForms.failed')))
    else void downloadFile(`/hr-form-exports/${row.id}/download`, row.file_name).catch(setError)
  }, [id, row, t])

  async function print() {
    setError(undefined)
    key.current ??= crypto.randomUUID()   // a retry after a lost answer reuses the key and gets the same export
    try {
      const made = await save<PdfExport>(`${path}/employees/${employeeId}/attendance-pdf`, { body: { idempotency_key: key.current } }, ['/hr-form-exports'])
      setId(made.id)
    } catch (e) {
      if (e instanceof ApiError && e.status < 500) key.current = undefined   // else the server may have made the export: a retry must find it
      setError(e)
    }
  }

  return (
    <div className="grid gap-2">
      <Button type="button" size="sm" variant="outline" className="justify-self-start" disabled={waiting} aria-label={t('payroll.printAria', { name })} onClick={() => void print()}>
        <Printer aria-hidden />{waiting ? t('hrForms.pending') : (label ?? t('payroll.print'))}
      </Button>
      <ErrorBanner err={error} shown={[]} />
    </div>
  )
}
