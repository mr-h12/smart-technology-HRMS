import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, me, mockFetch, pagination, renderApp, renderWithAuth } from '@/test-utils'
import { OpenAdvancesPage } from './open-advances'

afterEach(() => vi.unstubAllGlobals())

const row = (code: number, name: string, balance: string, next: object | null = { period_group: 'engineer', period_start: '2026-11-26', period_end: '2026-12-25', amount: '250.500000' }) => ({
  employee: { id: `e${code}`, code, name_ar: name, name_en: null },
  balance,
  next_installment: next,
})
const OPEN = 'GET /api/v1/advances/open'
const list = (rows: object[]) => () => json(200, { data: rows, meta: { pagination: { ...pagination, total: rows.length } } })

test('each row shows the employee, the balance and the next installment date, and opens the advances tab', async () => {
  mockFetch({ [OPEN]: list([row(7, 'سامي فؤاد', '1500.500000'), row(9, 'منى علي', '80.000000', null)]) })
  renderWithAuth(<OpenAdvancesPage />, ['payroll.view'])
  const first = (await screen.findByText(/سامي فؤاد/)).closest('tr')!
  expect(first).toHaveTextContent('1,500.50')
  expect(first).toHaveTextContent('2026-11-26')
  expect(first).toHaveTextContent('250.50')
  expect(screen.getByText(/منى علي/).closest('tr')).toHaveTextContent('80.00')
  expect(screen.getByRole('link', { name: /سامي فؤاد/ })).toHaveAttribute('href', '/employees/e7?tab=advances')
})

test('an employee with an advance repaid in cash shows the badge and its next installment date', async () => {
  mockFetch({ [OPEN]: list([{ ...row(7, 'سامي فؤاد', '900.000000', null), cash_repayment: { next_due: '2027-01-26' } }]) })
  renderWithAuth(<OpenAdvancesPage />, ['payroll.view'])
  const r = (await screen.findByText(/سامي فؤاد/)).closest('tr')!
  expect(r).toHaveTextContent('سداد نقدي')
  expect(r).toHaveTextContent('القسط القادم: 2027-01-26')
})

test('the search box sends q to the API', async () => {
  const get = vi.fn((_url: string) => list([row(7, 'سامي فؤاد', '10.000000')])())
  mockFetch({ [OPEN]: get })
  renderWithAuth(<OpenAdvancesPage />, ['payroll.view'])
  await screen.findByText(/سامي فؤاد/)
  await userEvent.setup().type(screen.getByRole('textbox'), 'سامي')
  await waitFor(() => expect(get.mock.calls.some(([u]) => String(u).includes('q=' + encodeURIComponent('سامي')))).toBe(true))
})

test('no one owes: the empty state', async () => {
  mockFetch({ [OPEN]: list([]) })
  renderWithAuth(<OpenAdvancesPage />, ['payroll.view'])
  expect(await screen.findByText('لا توجد سلف')).toBeInTheDocument()
})

test('the nav item and /advances need payroll.view', async () => {
  const signedIn = (permissions: string[]) => {
    localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
    mockFetch({ [OPEN]: list([]), 'GET /api/v1/auth/me': () => json(200, { data: me(permissions) }), 'GET /api/v1/employees': list([]) })
  }
  signedIn(['employee.view.all', 'attendance.view.all'])
  const first = renderApp('/advances')
  expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument()
  expect(screen.queryByRole('link', { name: 'أرصدة السلف' })).toBeNull()
  first.unmount()
  signedIn(['employee.view.all', 'payroll.view'])
  renderApp('/advances')
  expect(await screen.findByRole('link', { name: 'أرصدة السلف' })).toHaveAttribute('href', '/advances')
})
