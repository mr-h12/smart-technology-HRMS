import { readFileSync } from 'node:fs'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useLocation } from 'react-router-dom'
import { expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { CATEGORIES, NotificationsPage } from './notifications'

const row = { id: 'n1', type: 'attendance_missing_days', date: '2026-10-20', ref: null, read_at: null, data: { date: '2026-10-20', groups: [{ group: 'engineer', period_start: '2026-09-26', period_end: '2026-10-25', missing: 22 }] } }
function Where() {
  const { pathname, search } = useLocation()
  return <output>{pathname + search}</output>
}
const list = (unread_count = 1, seen?: (url: string) => void) => (url: string) => {
  seen?.(url)
  return json(200, { data: [row], meta: { pagination: { ...pagination, total: 45, total_pages: 3, has_next_page: true }, unread_count } })
}

test('the page lists the notifications; choosing a line marks it read and opens its target', async () => {
  const patch = vi.fn(() => json(200, { data: { ...row, read_at: '2026-10-20T09:00:00Z' } }))
  mockFetch({ 'GET /api/v1/notifications': list(), 'PATCH /api/v1/notifications/n1/read': patch })
  renderWithAuth(<><NotificationsPage /><Where /></>, [])
  const lines = await screen.findAllByRole('button', { name: /المهندسون: 22/ })
  await userEvent.click(lines[0] as HTMLElement)
  expect(screen.getByRole('status')).toHaveTextContent('/attendance?group=engineer&period=2026-09-26&tab=grid')
  await waitFor(() => expect(patch).toHaveBeenCalledTimes(1))
})

test('the filters live in the URL, reach the request, and send the list back to page 1', async () => {
  const urls: string[] = []
  mockFetch({ 'GET /api/v1/notifications': list(1, (u) => urls.push(u)) })
  renderWithAuth(<><NotificationsPage /><Where /></>, [], { path: '/notifications?page=3' })
  await screen.findAllByRole('button', { name: /المهندسون: 22/ })
  expect(urls.at(-1)).toContain('page=3')
  await userEvent.click(screen.getByRole('checkbox', { name: 'غير المقروء فقط' }))
  await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('/notifications?unread=1'))
  expect(urls.at(-1)).toContain('page=1')
  expect(urls.at(-1)).toContain('unread=1')
  await userEvent.selectOptions(screen.getByRole('combobox', { name: 'النوع' }), 'leave_requested')
  await waitFor(() => expect(urls.at(-1)).toContain('type=leave_requested'))
  expect(screen.getByRole('status')).toHaveTextContent('unread=1&type=leave_requested')
})

test('mark all read is disabled at 0 and otherwise posts read-all', async () => {
  const post = vi.fn(() => json(200, { data: { marked: 2 } }))
  mockFetch({ 'GET /api/v1/notifications': list(0), 'POST /api/v1/notifications/read-all': post })
  const first = renderWithAuth(<NotificationsPage />, [])
  expect(await screen.findByRole('button', { name: 'تعليم الكل كمقروء' })).toBeDisabled()
  first.unmount()
  queryClient.clear()
  mockFetch({ 'GET /api/v1/notifications': list(2), 'POST /api/v1/notifications/read-all': post })
  renderWithAuth(<NotificationsPage />, [])
  await waitFor(() => expect(screen.getByRole('button', { name: 'تعليم الكل كمقروء' })).toBeEnabled())
  await userEvent.click(screen.getByRole('button', { name: 'تعليم الكل كمقروء' }))
  await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
})

const withCounts = (data: Record<string, number>) => ({ 'GET /api/v1/notifications': list(), 'GET /api/v1/notifications/pending-counts': () => json(200, { data }) })

test('the count cards show only the kinds the server returns, a zero muted, each linking to its screen', async () => {
  queryClient.clear()
  mockFetch(withCounts({ leave: 3, wage_proposals: 0 }))
  renderWithAuth(<><NotificationsPage /><Where /></>, [])
  const leave = await screen.findByRole('link', { name: /الإجازات/ })
  expect(leave).toHaveTextContent('3')
  expect(leave).toHaveAttribute('href', '/leave')
  const wages = screen.getByRole('link', { name: /الأجور المقترحة/ })
  expect(wages).toHaveTextContent('0')
  expect(wages).toHaveClass('text-muted-foreground')
  expect(screen.getByRole('heading', { name: 'طلبات بانتظار قرارك' })).toBeVisible()
  expect(screen.getByText('0')).toHaveClass('font-normal')
  expect(screen.getByText('3')).toHaveClass('font-semibold')
  expect(wages).toHaveAttribute('href', '/wage-proposals')
  expect(screen.queryByRole('link', { name: /طلبات المواصلات/ })).not.toBeInTheDocument()
  expect(screen.queryByRole('link', { name: /طلبات الحضور/ })).not.toBeInTheDocument()
})

test('every card has its own route and no card means no strip', async () => {
  queryClient.clear()
  mockFetch(withCounts({ leave: 1, wage_proposals: 2, attendance_requests: 4 }))
  const first = renderWithAuth(<NotificationsPage />, [])
  await screen.findByRole('link', { name: /طلبات الحضور/ })
  expect(screen.getAllByRole('link').map((a) => a.getAttribute('href'))).toEqual(['/leave', '/wage-proposals', '/attendance-requests'])
  first.unmount()
  queryClient.clear()
  mockFetch(withCounts({}))
  renderWithAuth(<NotificationsPage />, [])
  await screen.findAllByRole('button', { name: /المهندسون: 22/ })
  expect(screen.queryByRole('group', { name: 'طلبات بانتظار قرارك' })).not.toBeInTheDocument()
})

test('the tabs are the server\'s categories, type for type', () => {
  const php = readFileSync('../backend/app/Modules/Notifications/Domain/NotificationCategories.php', 'utf8')
  const block = php.slice(php.indexOf('TYPES = ['), php.indexOf('DATED_REMINDERS'))
  const server = Object.fromEntries([...block.matchAll(/'([a-z]+)' => \[([^\]]*)\]/g)].map((m) => [m[1], [...(m[2] ?? '').matchAll(/'([a-z_]+)'/g)].map((x) => x[1])]))
  expect(server).toEqual(CATEGORIES)
})

test('a tab shows its count, asks the server for its category, narrows the type filter and marks an overdue row', async () => {
  const urls: string[] = []
  mockFetch({ 'GET /api/v1/notifications': (url: string) => {
    urls.push(url)
    return json(200, { data: [{ ...row, overdue: true }], meta: { pagination, unread_count: 1, counts: { action: 3, daily: 1, upcoming: 0, decisions: 0, overdue: 2 } } })
  } })
  renderWithAuth(<><NotificationsPage /><Where /></>, [], { path: '/notifications?type=leave_requested&page=2' })
  const overdueTab = await screen.findByRole('tab', { name: /متأخر/ })
  await waitFor(() => expect(overdueTab).toHaveTextContent('2'))
  expect(screen.getByRole('tab', { name: /الكل/ })).toHaveAttribute('data-state', 'active')
  expect(urls.at(-1)).toContain('tabs=1')
  expect(urls.at(-1)).not.toContain('category=')
  expect(screen.getAllByText('متأخر').length).toBeGreaterThan(1)   // the tab and the row's badge

  await userEvent.click(screen.getByRole('tab', { name: /تنبيهات يومية/ }))
  await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('/notifications?tab=daily'))   // page and type cleared
  expect(urls.at(-1)).toContain('category=daily')
  const types = within(screen.getByRole('combobox', { name: 'النوع' })).getAllByRole('option').map((o) => o.getAttribute('value'))
  expect(types).toEqual(['', 'attendance_missing_days', 'attendance_past_edit', 'attendance_signed'])
})
