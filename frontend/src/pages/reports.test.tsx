import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Reports, ReportsPage } from './reports'

const user = userEvent.setup()
const VIEW = ['report.view.all', 'site.view.all']
const urls = (part: string) => vi.mocked(fetch).mock.calls.map(([u]) => String(u)).filter((u) => u.includes(part))
const codes = { friday: 4, saturday: 0, official_holiday: 0, sick: 0, rest: 0, absent: 1, other: 0, annual: 2, casual: 0, unpaid: 0 }

const DATA: Reports = {
  from: '2026-09',
  to: '2026-11',
  groups: ['engineer'],
  months: [{ month: '2026-11', periods: [{ group: 'engineer', start: '2026-10-26', end: '2026-11-25', state: 'open', included: true, estimate: true }] }],
  headcount: [{ month: '2026-11', groups: [{ group: 'engineer', count: 6 }], total: 6 }],
  attendance: [{ month: '2026-11', groups: [{ group: 'engineer', work: 120, missing: 3, codes }] }],
  leave: {
    months: [{ month: '2026-11', groups: [{ group: 'engineer', annual: 2, casual: 1, sick: 0, unpaid: 0 }] }],
    year: 2026,
    balances: [{ id: 'e1', code: 7, name_ar: 'أحمد علي', name_en: null, type: 'engineer', entitlement: 21, carried_in: 0, used: 5, remaining: 16, casual_remaining: 4 }],
  },
  payroll: { site: false, months: [{ month: '2026-11', groups: [{ group: 'engineer', estimate: true, included: true, people: 6, earnings: '60000', deductions: '2000', net: '58000', due: '58000', paid: '0', remaining: '58000', cost: '0' }] }] },
  turnover: [{ month: '2026-11', groups: [{ group: 'engineer', hired: 1, left: 0 }] }],
  totals: {
    headcount: { months: 1, groups: [{ group: 'engineer', average: '6.00' }], average: '6.00' },
    attendance: [{ group: 'engineer', work: 120, missing: 3, codes }],
    leave: [{ group: 'engineer', annual: 2, casual: 1, sick: 0, unpaid: 0 }],
    payroll: [{ group: 'engineer', estimate: true, included: true, people: null, earnings: '60000', deductions: '2000', net: '58000', due: '58000', paid: '0', remaining: '58000', cost: '0' }],
    turnover: [{ group: 'engineer', hired: 1, left: 0 }],
  },
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-11-20T10:00:00Z'))
  queryClient.clear()
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

test('opens on the last three months and shows each report in its tab, with the estimate note', async () => {
  mockFetch({ 'GET /api/v1/reports': () => json(200, { data: DATA }), 'GET /api/v1/sites': () => json(200, { data: [] }) })
  renderWithAuth(<ReportsPage />, VIEW)
  const head = await screen.findByRole('table', { name: 'عدد الموظفين' })
  expect(urls('/reports?')).toEqual(['/api/v1/reports?from=2026-09&to=2026-11'])
  expect(within(head).getByRole('row', { name: /2026-11/ })).toHaveTextContent('2026-1166')
  expect(screen.getByText(/أرقام تقديرية لفترات ما زالت مفتوحة/)).toHaveTextContent('أرقام تقديرية لفترات ما زالت مفتوحة: 2026-11')

  await user.click(screen.getByRole('tab', { name: 'الحضور' }))
  expect(screen.getByRole('table', { name: 'الحضور' })).toHaveTextContent('120')
  await user.click(screen.getByRole('tab', { name: 'الإجازات' }))
  expect(screen.getByRole('table', { name: 'أرصدة الإجازات لسنة 2026' })).toHaveTextContent('أحمد علي')
  await user.click(screen.getByRole('tab', { name: 'المرتبات' }))
  expect(screen.getByRole('table', { name: 'المرتبات' })).toHaveTextContent('تقديري')
  await user.click(screen.getByRole('tab', { name: 'دوران الموظفين' }))
  expect(screen.getByRole('table', { name: 'دوران الموظفين' })).toHaveTextContent('المهندسون10')
})

test('a site hides turnover and the type filter goes to the query', async () => {
  mockFetch({
    'GET /api/v1/reports': () => json(200, { data: { ...DATA, turnover: null, payroll: { ...DATA.payroll, site: true } } }),
    'GET /api/v1/sites': () => json(200, { data: [{ id: 's1', name_ar: 'العامرية', name_en: null }] }),
  })
  renderWithAuth(<ReportsPage />, VIEW)
  await screen.findByRole('table', { name: 'عدد الموظفين' })
  await user.selectOptions(screen.getByRole('combobox', { name: 'الموقع' }), 's1')
  await user.selectOptions(screen.getByRole('combobox', { name: 'نوع الموظف' }), 'engineer')
  expect(urls('/reports?').at(-1)).toBe('/api/v1/reports?from=2026-09&to=2026-11&type=engineer&site_id=s1')
  expect(screen.queryByRole('tab', { name: 'دوران الموظفين' })).not.toBeInTheDocument()
  await user.click(screen.getByRole('tab', { name: 'المرتبات' }))
  expect(screen.getByRole('columnheader', { name: 'تكلفة الموقع' })).toBeInTheDocument()
})

test('the open tab downloads as a PDF of the same filters', async () => {
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
  mockFetch({
    'GET /api/v1/reports': () => json(200, { data: DATA }),
    'GET /api/v1/sites': () => json(200, { data: [] }),
    'GET /api/v1/reports/pdf': () => json(200, { data: { status: 'ready' } }),
    'POST /api/v1/reports/pdf': () => json(200, { data: { status: 'ready' } }),
    'GET /api/v1/reports/pdf/download': () => new Response('%PDF'),
  })
  renderWithAuth(<ReportsPage />, VIEW)
  await screen.findByRole('table', { name: 'عدد الموظفين' })
  await user.click(screen.getByRole('tab', { name: 'الحضور' }))
  await user.click(screen.getByRole('button', { name: 'تصدير PDF' }))
  await waitFor(() => expect(urls('/reports/pdf/download')).toEqual(['/api/v1/reports/pdf/download?report=attendance&from=2026-09&to=2026-11']))
  expect(click).toHaveBeenCalled()
  click.mockRestore()
})

test('without the permission the page is not found', () => {
  mockFetch({})
  renderWithAuth(<ReportsPage />, [])
  expect(urls('/reports')).toEqual([])
})

test('each report ends with the range total, and headcount with the monthly average', async () => {
  mockFetch({ 'GET /api/v1/reports': () => json(200, { data: DATA }), 'GET /api/v1/sites': () => json(200, { data: [] }) })
  renderWithAuth(<ReportsPage />, VIEW)
  const headcount = await screen.findByRole('table', { name: 'عدد الموظفين' })
  expect(within(headcount).getByRole('row', { name: /متوسط الشهر/ })).toHaveTextContent('6.00')
  await user.click(screen.getByRole('tab', { name: 'المرتبات' }))
  const total = within(await screen.findByRole('table', { name: 'المرتبات' })).getByRole('row', { name: /إجمالي الفترة/ })
  expect(total).toHaveTextContent('تقديري')
  expect(total).toHaveTextContent('—')   // no people count over months
})
