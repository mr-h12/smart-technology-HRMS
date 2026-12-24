import { Check, Copy, TriangleAlert } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { useCairoTime } from '@/components/form'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { useApi } from '@/lib/query'
import { BrandMark, BrandName, LanguageToggle, ThemeToggle } from './AppLayout'

type Licence = { state: 'not_required' | 'valid' | 'grace' | 'locked'; server_code: string | null; locks_at: string | null }

/** The code people read out to the vendor: always left to right, with a button that copies it. */
function ServerCode({ code }: { code: string | null }) {
  const { t } = useTranslation()
  const [copied, setCopied] = useState(false)
  if (!code) return null
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <span>{t('licence.serverCode')}</span>
      <bdi dir="ltr" className="font-mono font-semibold select-all">{code}</bdi>
      <Button type="button" size="sm" variant="outline" onClick={() => void navigator.clipboard?.writeText(code).then(() => setCopied(true), () => {})}>
        {copied ? <Check aria-hidden /> : <Copy aria-hidden />} {t(copied ? 'licence.copied' : 'licence.copy')}
      </Button>
    </span>
  )
}

/** In place of the whole system: the server refuses every call by now, the sign-in included. */
function LockedPage({ code }: { code: string | null }) {
  const { t } = useTranslation()
  return (
    <div className="flex min-h-dvh flex-col bg-background text-foreground pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)]">
      <header className="flex justify-end gap-2 p-3 pt-[max(0.75rem,env(safe-area-inset-top))] sm:p-4">
        <LanguageToggle />
        <ThemeToggle />
      </header>
      <main className="flex flex-1 items-start justify-center px-4 pt-[10svh]">
        <Card className="w-full max-w-md">
          <CardContent className="space-y-5 p-6">
            <div className="flex items-center gap-3">
              <BrandMark className="size-9" />
              <BrandName product={t('app.product')} />
            </div>
            <h1 className="text-section-title">{t('licence.locked.title')}</h1>
            <p>{t('licence.locked.data')}</p>
            <p>{t('licence.locked.next')}</p>
            <ServerCode code={code} />
          </CardContent>
        </Card>
      </main>
    </div>
  )
}

/**
 * The server version's licence. While a server without one still works, a notice above the page says until when; after that the locked page
 * replaces it. Wraps the sign-in page and the app's frame each on their own: signing in clears the query cache, and a new mount asks again.
 */
export function LicenceGate({ children }: { children: ReactNode }) {
  const { t } = useTranslation()
  const { data } = useApi<Licence>('/licence')
  const time = useCairoTime({ dateStyle: 'full', timeStyle: 'short' })
  if (data?.state === 'locked') return <LockedPage code={data.server_code} />
  return (
    <>
      {data?.state === 'grace' && (
        <div role="status" className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-warning-border bg-warning-bg px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top))] text-sm text-foreground sm:px-4">
          <TriangleAlert aria-hidden className="size-4 shrink-0 text-warning" />
          <p className="min-w-0 flex-1 basis-64 font-medium">{t('licence.grace', { time: time(data.locks_at) })}</p>
          <ServerCode code={data.server_code} />
        </div>
      )}
      {children}
    </>
  )
}
