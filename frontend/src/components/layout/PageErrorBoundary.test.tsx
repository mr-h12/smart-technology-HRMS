import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import '@/i18n'
import { PageErrorBoundary } from './PageErrorBoundary'

afterEach(() => vi.restoreAllMocks())

let broken = true
function Page() {
  if (broken) throw new Error('render failed')
  return <p>Page content</p>
}

test('a page that throws shows the error card with try again and reload, and try again renders it once it works', async () => {
  vi.spyOn(console, 'error').mockImplementation(() => {}) // React reports the caught error; keep the test output clean
  broken = true
  render(<PageErrorBoundary><Page /></PageErrorBoundary>)
  expect(screen.getByRole('alert')).toHaveTextContent('تعذّر عرض هذه الصفحة')
  expect(screen.getByRole('button', { name: 'إعادة تحميل الصفحة' })).toBeInTheDocument()
  broken = false
  await userEvent.click(screen.getByRole('button', { name: 'حاول مرة أخرى' }))
  expect(screen.getByText('Page content')).toBeInTheDocument()
  expect(screen.queryByRole('alert')).toBeNull()
})
