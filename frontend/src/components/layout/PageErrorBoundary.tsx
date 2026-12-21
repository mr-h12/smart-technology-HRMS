import { Component, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Alert } from '@/components/common/Alert'
import { Button } from '@/components/ui/button'

type Props = { children: ReactNode }
type State = { failed: boolean }

/**
 * Catches a page that throws while rendering, or whose code chunk fails to load, so the menu and header stay and the user
 * can try again or reload instead of facing a blank screen. Keyed by the route in AppLayout: moving to another page starts clean.
 */
export class PageErrorBoundary extends Component<Props, State> {
  state: State = { failed: false }

  static getDerivedStateFromError(): State {
    return { failed: true }
  }

  render() {
    return this.state.failed ? <PageError onRetry={() => this.setState({ failed: false })} /> : this.props.children
  }
}

function PageError({ onRetry }: { onRetry: () => void }) {
  const { t } = useTranslation()
  return (
    <div className="max-w-xl space-y-3">
      <Alert tone="danger" title={t('pageError.title')}>
        <p>{t('pageError.body')}</p>
      </Alert>
      <div className="flex flex-wrap gap-2">
        <Button type="button" onClick={onRetry}>{t('pageError.retry')}</Button>
        <Button type="button" variant="outline" onClick={() => window.location.reload()}>{t('pageError.reload')}</Button>
      </div>
    </div>
  )
}
