import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Dashboard, DashboardPage } from './dashboard'

const user = userEvent.setup()
const VIEW = ['dashboard.view.all']
const urls = (part: string) => vi.mocked(fetch).mock.calls.map(([u]) => String(u)).filter((u) => u.includes(part))
const fmt = (v: number) => new Intl.NumberFormat('ar-EG-u-nu-latn', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(v)

const DATA: Dashboard = {
  month: '2026-11',
  previous_month: '2026-10',
  site_id: null,
  periods: [
    { group: 'office', start: '2026-11-01', end: '2026-11-30', state: 'approved', included: true, estimate: false },
    { group: 'engineer', start: '2026-10-26', end: '2026-11-25', state: 'open', included: true, estimate: true },
  ],
  headcount: { groups: [{ group: 'office', count: 4 }, { group: 'engineer', count: 6 }, { group: 'permanent_worker', count: 0 }, { group: 'day_laborer', count: 0 }], total: 10, previous: 8, hired: 2, left: 1 },
  payroll: {
    groups: [
      { group: 'office', amount: '40000.000000', previous: '40000.000000', estimate: false, included: true },
      { group: 'engineer', amount: '60000.000000', previous: '50000.000000', estimate: true, included: true },
      { group: 'permanent_worker', amount: '0.000000', previous: '0.000000', estimate: false, included: false },
      { group: 'day_laborer', amount: '0.000000', previous: '0.000000', estimate: false, included: false },
    ],
    total: '100000.000000',
    previous: '80000.000000',
  },
  labor: [
    {
      key: 'day_laborer', estimate: false, people: { now: 12, previous: 10, change: 2 },
      net: { now: '30000.000000', previous: '20000.000000', change: '10000.000000' },
      paid: { now: '30000.000000', previous: '20000.000000', change: '10000.000000', settled: true, previous_settled: true },
      advances: { now: '500.000000', previous: '1000.000000', change: '-500.000000' },
    },
    {
      key: 'office', estimate: false, people: { now: 0, previous: 0, change: 0 },
      net: { now: '0.000000', previous: '0.000000', change: '0.000000' },
      paid: { now: '0.000000', previous: '0.000000', change: '0.000000', settled: true, previous_settled: true },
      advances: { now: '0.000000', previous: '0.000000', change: '0.000000' },
    },
    {
      key: 'workers', estimate: true, people: { now: 12, previous: 10, change: 2 },
      net: { now: '30000.000000', previous: '0.000000', change: '30000.000000' },
      paid: { now: '0.000000', previous: '20000.000000', change: '-20000.000000', settled: false, previous_settled: true },
      advances: { now: '0.000000', previous: '0.000000', change: '0.000000' },
    },
  ],
  top_sites: [
    { site_id: 's1', name_ar: 'العامرية', name_en: 'Amreya', days: 30, people: 3, cost: '9000.000000' },
    { site_id: 's2', name_ar: 'برج العرب', name_en: null, days: 10, people: 1, cost: '3000.000000' },
  ],
  site_total: '12000.000000',
  site_total_previous: '0.000000',
  today: { date: '2026-11-20', groups: [{ group: 'engineer', present: 5, absent: 1, leave: 0, missing: 0 }] },
  approvals: { escalated_leave: 2, pending_cashouts: 0, payroll: [{ group: 'engineer', start: '2026-09-26', end: '2026-10-25' }] },
}
const SITES = [{ id: 's1', name_ar: 'العامرية', name_en: 'Amreya' }]

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-11-20T10:00:00Z'))
  queryClient.clear()
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

test('opens on the current month: headcount, payroll against last month, the estimate note, top sites, today and approvals', async () => {
  mockFetch({ 'GET /api/v1/dashboard': () => json(200, { data: DATA }), 'GET /api/v1/sites': () => json(200, { data: SITES }) })
  renderWithAuth(<DashboardPage />, VIEW)
  const head = await screen.findByRole('group', { name: 'عدد الموظفين' })
  expect(urls('/dashboard')).toEqual(['/api/v1/dashboard?month=2026-11'])
  expect(head).toHaveTextContent('+25% عن الشهر السابق')
  expect(within(head).getByText('عُيّنوا').parentElement).toHaveTextContent(/^عُيّنوا2$/)
  const pay = screen.getByRole('group', { name: 'صافي المرتبات' })
  expect(pay).toHaveTextContent(fmt(100000))
  expect(pay).not.toHaveTextContent('المهندسون') // the groups are rows of «العمالة والفلوس»
  expect(screen.getByText(/أرقام تقديرية/)).toBeInTheDocument()
  expect(within(screen.getByRole('list', { name: 'أعلى المواقع تكلفة' })).getAllByRole('listitem').map((li) => li.textContent)).toEqual([`العامرية${fmt(9000)}`, `برج العرب${fmt(3000)}`])
  expect(screen.getByRole('link', { name: 'ملخص المواقع كامل' })).toHaveAttribute('href', '/site-cost?mode=month&month=2026-11')
  expect(screen.getByRole('link', { name: 'إجازات مرفوعة: 2' })).toHaveAttribute('href', '/leave')
  expect(screen.getByRole('heading', { name: /^اليوم / })).toBeInTheDocument()
  expect(screen.getByRole('link', { name: /اعتماد المرتب، المهندسون/ })).toHaveAttribute('href', '/payroll?group=engineer&period=2026-09-26')
})

test('labour and money compares each figure with the month before, and an unpaid month shows no drop', async () => {
  mockFetch({ 'GET /api/v1/dashboard': () => json(200, { data: DATA }), 'GET /api/v1/sites': () => json(200, { data: SITES }) })
  renderWithAuth(<DashboardPage />, VIEW)
  const [, laborers, workers, ...rest] = within(await screen.findByRole('table', { name: 'العمالة والفلوس' })).getAllByRole('row')
  expect(rest).toEqual([]) // office has nobody and no money: no row
  expect(laborers).toHaveTextContent('عمال اليومية')
  expect(laborers).toHaveTextContent(`${fmt(30000)}الشهر السابق: ${fmt(20000)}الفرق: +${fmt(10000)} (+50%)`)
  expect(laborers).toHaveTextContent('12الشهر السابق: 10الفرق: +2')
  expect(laborers).toHaveTextContent('(-50%)')
  expect(workers).toHaveTextContent('إجمالي العمال(تقديري)')
  expect(workers).toHaveTextContent(`لم يُصرف بعدالشهر السابق: ${fmt(20000)}السلف`) // no difference line
})

test('a site asks for that site and shows who worked there, without the top sites', async () => {
  mockFetch({
    'GET /api/v1/dashboard': (url) => json(200, { data: url.includes('site_id=s1') ? { ...DATA, site_id: 's1', top_sites: [], labor: null, headcount: { ...DATA.headcount, hired: null, left: null } } : DATA }),
    'GET /api/v1/sites': () => json(200, { data: SITES }),
  })
  renderWithAuth(<DashboardPage />, VIEW)
  await screen.findByText('أعلى المواقع تكلفة')
  await user.selectOptions(screen.getByRole('combobox', { name: 'الموقع' }), 's1')
  expect(await screen.findByRole('group', { name: 'تكلفة الموقع' })).toHaveTextContent('المهندسون (تقديري)')
  expect(screen.queryByRole('table', { name: 'العمالة والفلوس' })).not.toBeInTheDocument()
  expect(urls('/dashboard')).toContain('/api/v1/dashboard?month=2026-11&site_id=s1')
  expect(screen.queryByText('أعلى المواقع تكلفة')).not.toBeInTheDocument()
  expect(screen.getByText('عملوا في الموقع')).toBeInTheDocument()
  expect(screen.queryByText('عُيّنوا')).not.toBeInTheDocument()
})

test('an earlier month has no today and the next arrow stops at the current month', async () => {
  mockFetch({ 'GET /api/v1/dashboard': () => json(200, { data: { ...DATA, month: '2026-10', today: null } }), 'GET /api/v1/sites': () => json(200, { data: SITES }) })
  renderWithAuth(<DashboardPage />, VIEW)
  await screen.findByText('أعلى المواقع تكلفة')
  expect(screen.getByRole('button', { name: 'الشهر التالي' })).toBeDisabled()
  await user.click(screen.getByRole('button', { name: 'الشهر السابق' }))
  expect(urls('/dashboard')).toContain('/api/v1/dashboard?month=2026-10')
  expect(await screen.findByRole('button', { name: 'الشهر التالي' })).toBeEnabled()
  expect(screen.queryByRole('heading', { name: /^اليوم / })).not.toBeInTheDocument()
})

test('without the permission the page is not found', async () => {
  mockFetch({})
  renderWithAuth(<DashboardPage />, ['site_cost.view.all'])
  expect(await screen.findByText(/الصفحة غير موجودة|غير موجودة/)).toBeInTheDocument()
  expect(urls('/dashboard')).toEqual([])
})
