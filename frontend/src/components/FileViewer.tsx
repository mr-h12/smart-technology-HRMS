import { type ReactNode, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Button, buttonVariants } from '@/components/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { intlLocale } from '@/components/form'
import { Skeleton } from '@/components/ui/misc'
import { ApiError, apiBlob } from '@/lib/api'
import { cn } from '@/lib/utils'

type Props = { path: string; type: string; name: string; title: string; alt?: string; description?: ReactNode; onClose: () => void }

/**
 * Shows one file in the app, open while mounted: photos as an img, PDFs in an iframe where the browser can, otherwise an Open link; always a Download link.
 * `path` is the API route of the bytes; `type` an allow-listed mime the Blob is built with (never the response's, so a file can't turn itself into HTML); `name` the download file name.
 */
export function FileViewer({ path, type, name, title, alt, description, onClose }: Props) {
  // read before the dialog takes focus; a Radix modal with no Trigger focuses nothing when it closes
  const [opener] = useState(() => document.activeElement as HTMLElement | null)
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      {/* full screen under sm, below the notch (the close button sits at the top) */}
      <DialogContent
        className="top-[env(safe-area-inset-top)] max-h-none rounded-none sm:h-[85vh] sm:max-h-none sm:max-w-4xl"
        onCloseAutoFocus={(e) => {
          e.preventDefault()
          opener?.focus()
        }}
        {...(!description && { 'aria-describedby': undefined })}
      >
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description && <DialogDescription className="[overflow-wrap:anywhere]">{description}</DialogDescription>}
        </DialogHeader>
        <FileBody key={path} path={path} type={type} name={name} title={title} alt={alt ?? title} />
      </DialogContent>
    </Dialog>
  )
}

/** The dialog's body, keyed by `path`, so the object URL lives exactly as long as its file shows. */
function FileBody({ path, type, name, title, alt }: { path: string; type: string; name: string; title: string; alt: string }) {
  const { t, i18n } = useTranslation()
  const [url, setUrl] = useState<string>()
  const [share, setShare] = useState<number>()
  // gone: 404, the file was deleted or replaced (Retry cannot help); network: no answer reached us (fetch's TypeError)
  const [failed, setFailed] = useState<'gone' | 'network' | 'other'>()
  const [tries, setTries] = useState(0)

  useEffect(() => {
    let made: string | undefined
    let live = true
    setFailed(undefined)
    setShare(undefined)
    apiBlob(path, (s) => live && setShare(s)).then(
      (b) => live && setUrl((made = URL.createObjectURL(new Blob([b], { type })))),
      (e) => live && setFailed(e instanceof ApiError && e.status === 404 ? 'gone' : e instanceof TypeError ? 'network' : 'other'),
    )
    return () => {
      live = false
      if (made) URL.revokeObjectURL(made)
    }
  }, [path, type, tries])

  const center = 'm-auto grid justify-items-center gap-3 text-center'
  return (
    <>
      <DialogBody className="flex min-h-0 flex-col p-2 sm:p-4">
        {failed ? (
          <div className={center}>
            <p className="text-sm text-muted-foreground">{t(failed === 'gone' ? 'document.loadGone' : failed === 'network' ? 'document.loadNetwork' : 'document.loadFailed')}</p>
            {failed === 'gone' ? (
              <DialogClose asChild><Button type="button" variant="outline">{t('common.close')}</Button></DialogClose>
            ) : (
              <Button type="button" variant="outline" onClick={() => setTries((n) => n + 1)}>{t('document.retry')}</Button>
            )}
          </div>
        ) : !url ? (
          // the percent only when the server sent the file's size
          <Skeleton
            role="progressbar"
            aria-busy="true"
            aria-label={t('auth.loading')}
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={share === undefined ? undefined : Math.floor(share * 100)}
            className="grid min-h-64 flex-1 place-items-center text-sm text-muted-foreground"
          >
            {share !== undefined && new Intl.NumberFormat(intlLocale(i18n.language), { style: 'percent', maximumFractionDigits: 0, roundingMode: 'trunc' }).format(share)}
          </Skeleton>
        ) : type.startsWith('image/') ? (
          <img src={url} alt={alt} className="min-h-0 w-full flex-1 object-contain" />
        ) : type === 'application/pdf' && navigator.pdfViewerEnabled ? (
          // no sandbox: Chromium refuses to show a PDF inside one
          <iframe src={url} title={title} className="min-h-0 w-full flex-1 rounded-lg border" />
        ) : type === 'application/pdf' ? (
          // a link the user taps, not window.open: iOS blocks a window opened after an await
          <a href={url} target="_blank" rel="noopener" className={cn(buttonVariants(), center)}>{t('document.open')}</a>
        ) : null}
      </DialogBody>
      {url && (
        <DialogFooter>
          {/* iOS Safari may draw only page 1 of a PDF inside the iframe; Open shows the whole file */}
          {type === 'application/pdf' && navigator.pdfViewerEnabled && <a href={url} target="_blank" rel="noopener" className={buttonVariants({ variant: 'secondary' })}>{t('document.open')}</a>}
          <a href={url} download={name} className={buttonVariants({ variant: 'secondary' })}>{t('document.download')}</a>
        </DialogFooter>
      )}
    </>
  )
}
