import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useLocation } from 'react-router-dom'
import { expect, test, vi } from 'vitest'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { NotificationsPage } from './notifications'

const row = { id: 'n1', type: 'attendance_missing_days', date: '2026-10-20', ref: null, read_at: null, data: { date: '2026-10-20', groups: [{ group: 'engineer', period_start: '2026-09-26', period_end: '2026-10-25', missing: 22 }] } }
function Where() {
  const { pathname, search } = useLocation()
  return <output>{pathname + search}</output>
}

test('the page lists the notifications; choosing a line marks it read and opens its target', async () => {
  const patch = vi.fn(() => json(200, { data: { ...row, read_at: '2026-10-20T09:00:00Z' } }))
  mockFetch({
    'GET /api/v1/notifications': () => json(200, { data: [row], meta: { pagination: { ...pagination, total: 1 } } }),
    'PATCH /api/v1/notifications/n1/read': patch,
  })
  renderWithAuth(<><NotificationsPage /><Where /></>, [])
  const lines = await screen.findAllByRole('button', { name: /المهندسون: 22/ })
  await userEvent.click(lines[0] as HTMLElement)
  expect(screen.getByRole('status')).toHaveTextContent('/attendance?group=engineer&period=2026-09-26&tab=grid')
  await waitFor(() => expect(patch).toHaveBeenCalledTimes(1))
})
