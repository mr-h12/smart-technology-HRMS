import { FileText } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { downloadFile } from '@/components/PdfPanel'
import { Button } from '@/components/ui/button'
import { useApi, useSave } from '@/lib/query'

/**
 * A report PDF rendered on the server's `pdf` queue («ملخص المواقع», «التقارير»): `GET {path}?{query}` reads its state, `POST` asks for
 * it, `GET {path}/download?{query}` serves it. When the file of these figures is not stored yet it waits (polling the state every 3 s)
 * and downloads it once ready. A failed render says so and offers a retry.
 */
export function QueuedPdfButton({ path, query, fileName }: { path: string; query: string; fileName: string }) {
  const { t } = useTranslation()
  const save = useSave()
  const { data, reload } = useApi<{ status: 'none' | 'pending' | 'ready' | 'failed' }>(`${path}?${query}`)
  const [waiting, setWaiting] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<Error>()
  const status = data?.status
  const polling = waiting || status === 'pending'
  const fetchFile = () => downloadFile(`${path}/download?${query}`, fileName)

  useEffect(() => {
    if (!polling) return
    const timer = window.setInterval(reload, 3000)
    return () => window.clearInterval(timer)
  }, [polling, reload])
  useEffect(() => {
    if (!waiting || (status !== 'ready' && status !== 'failed')) return
    setWaiting(false)
    if (status === 'ready') void fetchFile().catch(setError)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fetchFile only closes over path, query and fileName
  }, [waiting, status])

  async function build() {
    setBusy(true)
    setError(undefined)
    try {
      const res = await save<{ status: 'ready' | 'pending' }>(`${path}?${query}`, {}, [`${path}?${query}`])
      if (res.status === 'ready') await fetchFile()
      else setWaiting(true)
    } catch (e) {
      setError(e as Error)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      {polling && <p role="status" className="text-sm text-muted-foreground">{t('common.pdfBuilding')}</p>}
      {status === 'failed' && !waiting && <p role="alert" className="text-sm text-destructive">{t('common.pdfFailed')}</p>}
      {error && <p role="alert" className="text-sm text-destructive">{error.message}</p>}
      <Button type="button" variant="outline" disabled={busy || polling} onClick={() => void build()}>
        <FileText aria-hidden /> {t(status === 'failed' ? 'common.pdfRetry' : 'common.pdf')}
      </Button>
    </>
  )
}
