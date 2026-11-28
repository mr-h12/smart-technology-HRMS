import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import type { Advance, Installment, Ledger } from '@/lib/advances'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { Advances } from './employee-advances'
import { EmployeeFormPage } from './employees'

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] }) // only the clock: user-event keeps its real timers
  vi.setSystemTime(new Date('2026-11-28T10:00:00Z'))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

const emp = { id: 'e1', name_ar: 'سامي فؤاد', current_type: 'engineer', type_changes: [], pay_changes: [], documents: [], current_manager: null, manager_assignments: [] }
const inst = (n: number, start: string, end: string, amount: string, status: Installment['status'], overridden = false, deducted = amount): Installment => ({ n, period_group: 'engineer', period_start: start, period_end: end, amount, deducted, overridden, status })
const manual: Advance = {
  id: 'a1', source: 'manual', date: '2026-09-10', amount: '100.000000', installments: 3, version: 2, repaid: '0.000000', balance: '33.333334',
  schedule: [
    inst(1, '2026-09-26', '2026-10-25', '33.333333', 'deducted'),
    inst(2, '2026-10-26', '2026-11-25', '33.333333', 'deducted', true, '30.000000'),
    inst(3, '2026-11-26', '2026-12-25', '33.333334', 'due'),
  ],
}
const day: Advance = { id: null, source: 'day', date: '2026-11-20', amount: '50.000000', installments: 1, version: null, repaid: '0.000000', balance: '50.000000', schedule: [inst(1, '2026-11-26', '2026-12-25', '50.000000', 'due')] }
const ledger = (advances: Advance[] = [day, manual], balance = '83.333334'): Ledger => ({ advances, repayments: [], balance, as_of: '2026-11-28' })
const LEDGER = 'GET /api/v1/advances/employees/e1'
const VIEW = ['employee.view.all', 'payroll.view']
const serve = (l: Ledger) => mockFetch({ [LEDGER]: () => json(200, { data: l }) })

test('the header shows the balance in red and the date it is as of', async () => {
  serve(ledger())
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  const balance = await screen.findByText('83.33')
  expect(balance).toHaveClass('text-destructive')
  expect(screen.getByText(/2026-11-28/)).toBeInTheDocument()
})

test('a zero balance is not red', async () => {
  serve(ledger([], '0.000000'))
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  expect(await screen.findByText('0.00')).not.toHaveClass('text-destructive')
})

test('one row per advance, newest first: date, source, amount, installments, repaid, balance; a day advance with no plan is one payment', async () => {
  serve(ledger())
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  await screen.findByRole('table', { name: 'السلف' })
  const [, first, second] = screen.getAllByRole('row')
  expect(first).toHaveTextContent('2026-11-20')
  expect(first).toHaveTextContent('على اليوم')
  expect(first).toHaveTextContent('50.00')
  expect(first).toHaveTextContent('دفعة واحدة')
  expect(second).toHaveTextContent('2026-09-10')
  expect(second).toHaveTextContent('يدوية')
  expect(second).toHaveTextContent('100.00')
  expect(second).toHaveTextContent('3')
  expect(second).toHaveTextContent('0.00') // repaid
  expect(second).toHaveTextContent('33.33') // balance
})

test('a row opens its installments: number, period, amounts, status and a mark where HR overrode the period', async () => {
  serve(ledger())
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  const toggle = await screen.findByRole('button', { name: /2026-09-10/ })
  expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await userEvent.setup().click(toggle)
  expect(toggle).toHaveAttribute('aria-expanded', 'true')
  const plan = screen.getByRole('table', { name: 'أقساط السلفة' })
  const rows = within(plan).getAllByRole('row').slice(1)
  expect(rows).toHaveLength(3)
  expect(rows[0]).toHaveTextContent('مخصوم')
  expect(rows[0]).toHaveTextContent('2026-09-26')
  expect(rows[1]).toHaveTextContent('30.00')
  expect(rows[1]).toHaveTextContent('معدّل')
  expect(rows[0]).not.toHaveTextContent('معدّل')
  expect(rows[2]).toHaveTextContent('مستحق')
})

test('nothing owed: the empty state', async () => {
  serve(ledger([], '0.000000'))
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  expect(await screen.findByText('لا توجد سلف')).toBeInTheDocument()
})

test('while the ledger loads there is a skeleton and no table', async () => {
  mockFetch({ [LEDGER]: () => new Promise<Response>(() => {}) as unknown as Response })
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  expect(screen.queryByRole('table')).toBeNull()
  expect(screen.queryByText('لا توجد سلف')).toBeNull()
})

const detail = (
  <MemoryRouter initialEntries={['/employees/e1?tab=advances']}>
    <Routes><Route path="employees/:id" element={<EmployeeFormPage />} /></Routes>
  </MemoryRouter>
)
const page = () => mockFetch({
  'GET /api/v1/employees/e1': () => json(200, { data: { ...emp, current_site: null, site_assignments: [] } }),
  'GET /api/v1/residences': () => json(200, { data: [], meta: { pagination } }),
  [LEDGER]: () => json(200, { data: ledger() }),
})

test('the employee page has the advances tab with payroll.view', async () => {
  page()
  renderWithAuth(detail, VIEW, { router: false })
  expect(await screen.findByRole('tab', { name: 'السلف' })).toHaveAttribute('aria-selected', 'true')
  expect(await screen.findByText('83.33')).toBeInTheDocument()
})

test('without payroll.view there is no tab and the ledger is never requested', async () => {
  page()
  renderWithAuth(detail, ['employee.view.all'], { router: false })
  await screen.findByRole('tab', { name: 'البيانات' })
  expect(screen.queryByRole('tab', { name: 'السلف' })).toBeNull()
  expect(vi.mocked(fetch).mock.calls.some(([u]) => String(u).includes('/advances'))).toBe(false)
})
