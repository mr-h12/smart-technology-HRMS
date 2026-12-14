import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type SiteCost, SiteCostPage } from './site-cost'

const user = userEvent.setup()
const VIEW = ['site_cost.view.all', 'attendance.view.all']
const urls = (part: string) => vi.mocked(fetch).mock.calls.map(([u]) => String(u)).filter((u) => u.includes(part))
const fmt = (v: number) => new Intl.NumberFormat('ar-EG-u-nu-latn', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(v)

const REPORT: SiteCost = {
  periods: [
    { group: 'engineer', start: '2026-10-26', end: '2026-11-25', state: 'approved', included: true },
    { group: 'permanent_worker', start: '2026-10-26', end: '2026-11-25', state: 'open', included: false },
  ],
  rows: [
    { key: 'site:s1', kind: 'site', site_id: 's1', leave_code: null, name_ar: 'العامرية', name_en: 'Amreya', days: 3, cost: '1160.500000', people: [{ employee_id: 'e1', days: 2, cost: '1000.000000' }, { employee_id: 'e2', days: 1, cost: '160.500000' }] },
    { key: 'leave:friday', kind: 'leave', site_id: null, leave_code: 'friday', name_ar: null, name_en: null, days: 2, cost: '0.000000', people: [{ employee_id: 'e1', days: 2, cost: '0.000000' }] },
    { key: 'unallocated', kind: 'unallocated', site_id: null, leave_code: null, name_ar: null, name_en: null, days: 0, cost: '-30.000000', people: [{ employee_id: 'e2', days: 0, cost: '-30.000000' }] },
  ],
  employees: [{ id: 'e1', code: 1042, name_ar: 'أحمد علي', name_en: null, group: 'engineer' }, { id: 'e2', code: 7, name_ar: 'سيد حسن', name_en: null, group: 'engineer' }],
  total: '1130.500000',
}
const report = (r: SiteCost = REPORT) => () => json(200, { data: r })
const bodyRows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-11-20T10:00:00Z'))
  queryClient.clear()
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

test('opens on the current month of every group, names the periods left out, and lists the rows with the total', async () => {
  mockFetch({ 'GET /api/v1/site-cost': report() })
  renderWithAuth(<SiteCostPage />, VIEW)
  expect(await screen.findByRole('button', { name: /العامرية/ })).toBeInTheDocument()
  expect(urls('/site-cost?')).toEqual(['/api/v1/site-cost?month=2026-11'])
  expect(screen.getByText('فترات لسه ما اتقفلتش ومش محسوبة في التقرير:')).toBeInTheDocument()
  expect(screen.getByText(/العمال المثبتون/)).toHaveTextContent('2026-10-26')
  const rows = bodyRows()
  expect(within(rows[0]).getByText(fmt(1160.5))).toBeInTheDocument()
  // a leave type with no stored name reads its label; the unallocated row its own
  expect(within(rows[1]).getByRole('button', { name: /إجازة الجمعة/ })).toBeInTheDocument()
  expect(within(rows[2]).getByRole('button', { name: /غير موزع على موقع/ })).toBeInTheDocument()
  expect(within(rows[3]).getByText('الإجمالي')).toBeInTheDocument()
  expect(within(rows[3]).getByText(fmt(1130.5))).toBeInTheDocument()
})

test('a row opens its people with their days and cost, and closes again', async () => {
  mockFetch({ 'GET /api/v1/site-cost': report() })
  renderWithAuth(<SiteCostPage />, VIEW)
  const site = await screen.findByRole('button', { name: /العامرية/ })
  expect(site).toHaveAttribute('aria-expanded', 'false')
  await user.click(site)
  expect(site).toHaveAttribute('aria-expanded', 'true')
  expect(screen.getByText('أحمد علي (1042)')).toBeInTheDocument()
  expect(screen.getByText('سيد حسن (7)')).toBeInTheDocument()
  expect(bodyRows()).toHaveLength(6)
  await user.click(site)
  expect(screen.queryByText('أحمد علي (1042)')).toBeNull()
})

test('the month arrows move the month', async () => {
  mockFetch({ 'GET /api/v1/site-cost': report() })
  renderWithAuth(<SiteCostPage />, VIEW)
  await screen.findByRole('button', { name: /العامرية/ })
  await user.click(screen.getByRole('button', { name: 'الشهر اللي قبله' }))
  await screen.findByText('2026-10')
  expect(urls('/site-cost')).toContain('/api/v1/site-cost?month=2026-10')
})

test('the group period view reads the period of the group and asks for that period', async () => {
  mockFetch({
    'GET /api/v1/attendance/period': () => json(200, { data: { start: '2026-11-16', end: '2026-11-30', prev_start: '2026-11-01', next_start: null } }),
    'GET /api/v1/site-cost': report({ ...REPORT, periods: [{ group: 'day_laborer', start: '2026-11-16', end: '2026-11-30', state: 'closed', included: true }] }),
  })
  renderWithAuth(<SiteCostPage />, VIEW, { path: '/?mode=period&group=day_laborer' })
  await screen.findByRole('button', { name: /العامرية/ })
  expect(urls('/site-cost?')).toEqual(['/api/v1/site-cost?group=day_laborer&period_start=2026-11-16'])
  expect(screen.queryByText('فترات لسه ما اتقفلتش ومش محسوبة في التقرير:')).toBeNull()
})

test('nothing closed says so and offers no export', async () => {
  mockFetch({ 'GET /api/v1/site-cost': report({ ...REPORT, rows: [], employees: [], total: '0.000000' }) })
  renderWithAuth(<SiteCostPage />, VIEW)
  expect(await screen.findByText('مفيش ولا فترة مقفولة لسه في الاختيار ده.')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: /تصدير Excel/ })).toBeDisabled()
})

test('export downloads the same scope as .xlsx', async () => {
  const createObjectURL = vi.fn(() => 'blob:x')
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }))
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
  mockFetch({ 'GET /api/v1/site-cost/export': () => new Response(new Blob(['x'])), 'GET /api/v1/site-cost': report() })
  renderWithAuth(<SiteCostPage />, VIEW)
  await user.click(await screen.findByRole('button', { name: /تصدير Excel/ }))
  expect(urls('/site-cost/export')).toEqual(['/api/v1/site-cost/export?month=2026-11'])
  expect(click).toHaveBeenCalled()
  click.mockRestore()
})

test('without site_cost.view the page is not found and asks for nothing', () => {
  mockFetch({ 'GET /api/v1/site-cost': report() })
  renderWithAuth(<SiteCostPage />, ['payroll.view.all'])
  expect(screen.getByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument()
  expect(urls('/site-cost')).toEqual([])
})

test('PDF: figures already rendered download at once', async () => {
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
  mockFetch({
    'GET /api/v1/site-cost': report(),
    'GET /api/v1/site-cost/pdf': () => json(200, { data: { status: 'ready' } }),
    'POST /api/v1/site-cost/pdf': () => json(200, { data: { status: 'ready' } }),
    'GET /api/v1/site-cost/pdf/download': () => new Response(new Blob(['%PDF'])),
  })
  renderWithAuth(<SiteCostPage />, VIEW)
  await user.click(await screen.findByRole('button', { name: /تصدير PDF/ }))
  expect(urls('/site-cost/pdf/download')).toEqual(['/api/v1/site-cost/pdf/download?month=2026-11'])
  expect(click).toHaveBeenCalled()
  click.mockRestore()
})

test('PDF: a queued render shows it is building and offers a retry once it failed', async () => {
  let status = 'none'
  mockFetch({
    'GET /api/v1/site-cost': report(),
    'GET /api/v1/site-cost/pdf': () => json(200, { data: { status } }),
    'POST /api/v1/site-cost/pdf': () => { status = 'pending'; return json(202, { data: { status: 'pending' } }) },
  })
  renderWithAuth(<SiteCostPage />, VIEW)
  await user.click(await screen.findByRole('button', { name: /تصدير PDF/ }))
  expect(await screen.findByRole('status')).toHaveTextContent('جاري تجهيز الـ PDF')
  expect(screen.getByRole('button', { name: /تصدير PDF/ })).toBeDisabled()
  status = 'failed'
  queryClient.invalidateQueries()
  expect(await screen.findByRole('alert')).toHaveTextContent('تجهيز الـ PDF فشل')
  expect(screen.getByRole('button', { name: /إعادة تجهيز الـ PDF/ })).toBeEnabled()
  expect(urls('/site-cost/pdf/download')).toEqual([])
})
