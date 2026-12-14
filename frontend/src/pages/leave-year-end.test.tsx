import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { afterEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { LeaveYearEndPage, type YearEndRow, type YearStatus } from './leave-year-end'

afterEach(() => {
  vi.unstubAllGlobals()
  queryClient.clear()
})

const user = userEvent.setup()
const HR = ['leave_year_end.manage.all', 'leave.view.all']
const CEO = ['leave_year_end.approve.all', 'leave.view.all']
const status = (over: Partial<YearStatus> = {}): YearStatus => ({ year: 2027, first_year: 2027, min_years: 3, closed: false, version: null, reopen_reason: null, pending_cashouts: 0, ...over })
const row = (over: Partial<YearEndRow> = {}): YearEndRow => ({
  id: 'e1', code: 101, name_ar: 'موظف-1', name_en: null, entitlement: 21, carried_in: 0, used: 1, remaining: 20, service_years: 5, cashout_eligible: true,
  decision: null, stale: false, ...over,
})
const routes = (rows: YearEndRow[], s = status(), extra: Record<string, (u: string, i?: RequestInit) => Response> = {}) => ({
  'GET /api/v1/leave/year-end/2027': () => json(200, { data: s }),
  'GET /api/v1/leave/year-end/2027/employees': () => json(200, { data: rows, meta: { pagination: { ...pagination, total: rows.length } } }),
  ...extra,
})
const render = (permissions: string[]) =>
  renderWithAuth(<Routes><Route path="leave-year-end" element={<LeaveYearEndPage />} /></Routes>, permissions, { path: '/leave-year-end?year=2027' })
const body = (fn: ReturnType<typeof vi.fn>) => JSON.parse(String((fn.mock.calls[0] as [string, RequestInit])[1].body))

test('each row shows the balance, the carried-in line and the full years of service', async () => {
  mockFetch(routes([row({ carried_in: 4, remaining: 24 })]))
  render(HR)
  const tr = (await screen.findByText(/موظف-1/)).closest('tr')!
  const cells = within(tr).getAllByRole('cell').map((c) => c.textContent)
  expect(cells.slice(2, 7)).toEqual(['21', '4', '1', '24', '5'])
})

test('a single choice sends the employee, the choice and the version', async () => {
  const put = vi.fn(() => json(200, { data: { decisions: [] } }))
  mockFetch(routes([row()], status(), { 'PUT /api/v1/leave/year-end/2027/decisions': put }))
  render(HR)
  await user.selectOptions(await screen.findByRole('combobox', { name: /قرار 101/ }), 'carry')
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ decisions: [{ employee_id: 'e1', choice: 'carry', version: null }] })
})

test('HR lowers the days a carry moves, from 1 to the remaining balance, and saves them on their own', async () => {
  const put = vi.fn(() => json(200, { data: { decisions: [] } }))
  const carried = row({ decision: { id: 'd1', choice: 'carry', days: 20, balance_days: 20, cashout_status: null, amount: null, payroll_period_start: null, decision_reason: null, version: 1 } })
  mockFetch(routes([carried], status(), { 'PUT /api/v1/leave/year-end/2027/decisions': put }))
  render(HR)
  const days = await screen.findByRole('textbox', { name: /عدد أيام 101/ })
  expect(days).toHaveValue('20')
  expect(screen.getByText('من 20')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'حفظ' })).toBeNull()   // nothing changed yet

  await user.clear(days)
  await user.type(days, '21')
  expect(screen.getByRole('button', { name: 'حفظ' })).toBeDisabled()   // above the balance
  await user.clear(days)
  await user.type(days, '٧')   // Arabic digits read as 7
  await user.click(screen.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ decisions: [{ employee_id: 'e1', choice: 'carry', version: 1, days: 7 }] })
})

test('a row with no choice or with «عدم ترحيل» has no days field', async () => {
  const none = row({ id: 'e2', code: 102, decision: { id: 'd2', choice: 'none', days: 0, balance_days: null, cashout_status: null, amount: null, payroll_period_start: null, decision_reason: null, version: 1 } })
  mockFetch(routes([row(), none]))
  render(HR)
  await screen.findByRole('combobox', { name: /قرار 102/ })
  expect(screen.queryByRole('textbox', { name: /عدد أيام/ })).toBeNull()
})

test('cash-out is offered only with the full years of service', async () => {
  mockFetch(routes([row({ id: 'e2', code: 102, service_years: 2, cashout_eligible: false })]))
  render(HR)
  const select = await screen.findByRole('combobox', { name: /قرار 102/ })
  expect(within(select).getByRole('option', { name: 'صرف نقدي' })).toBeDisabled()
  expect(within(select).getByRole('option', { name: 'ترحيل' })).toBeEnabled()
})

test('a bulk cash-out sends only the ticked rows that may cash out', async () => {
  const put = vi.fn(() => json(200, { data: { decisions: [] } }))
  const rows = [row(), row({ id: 'e2', code: 102, service_years: 1, cashout_eligible: false }), row({ id: 'e3', code: 103, decision: { id: 'd3', choice: 'none', days: 0, balance_days: null, cashout_status: null, amount: null, payroll_period_start: null, decision_reason: null, version: 2 } })]
  mockFetch(routes(rows, status(), { 'PUT /api/v1/leave/year-end/2027/decisions': put }))
  render(HR)
  for (const code of [101, 102, 103]) await user.click(await screen.findByRole('checkbox', { name: new RegExp(`تحديد ${code}`) }))
  await user.click(within(screen.getByRole('toolbar')).getByRole('button', { name: 'صرف نقدي' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ decisions: [{ employee_id: 'e1', choice: 'cashout', version: null }, { employee_id: 'e3', choice: 'cashout', version: 2 }] })
})

test('a closed year is read-only and HR reopens it with a reason', async () => {
  const reopen = vi.fn(() => json(200, { data: status({ version: 2 }) }))
  mockFetch(routes([row()], status({ closed: true, version: 1 }), { 'POST /api/v1/leave/year-end/2027/reopen': reopen }))
  render(HR)
  await screen.findByText(/موظف-1/)
  expect(screen.queryByRole('combobox', { name: /قرار 101/ })).toBeNull()
  expect(screen.queryByRole('toolbar')).toBeNull()
  await user.click(screen.getByRole('button', { name: 'إعادة فتح السنة' }))
  const dialog = await screen.findByRole('dialog')
  expect(within(dialog).getByRole('button', { name: 'إعادة الفتح' })).toBeDisabled()
  await user.type(within(dialog).getByRole('textbox'), 'سبب-1')
  await user.click(within(dialog).getByRole('button', { name: 'إعادة الفتح' }))
  await waitFor(() => expect(reopen).toHaveBeenCalled())
  expect(body(reopen)).toEqual({ version: 1, reason: 'سبب-1' })
})

test('the CEO sees the waiting cash-outs and approves one; they make no choices', async () => {
  const approve = vi.fn(() => json(200, { data: {} }))
  const pending = row({ decision: { id: 'd1', choice: 'cashout', days: 20, balance_days: 20, cashout_status: 'pending', amount: '6010.000000', payroll_period_start: null, decision_reason: null, version: 1 } })
  mockFetch(routes([pending], status({ pending_cashouts: 1 }), { 'POST /api/v1/leave/year-end/decisions/d1/approve': approve }))
  render(CEO)
  const tr = (await screen.findByText(/موظف-1/)).closest('tr')!
  expect(tr).toHaveTextContent('6,010.00')
  expect(within(tr).queryByRole('combobox')).toBeNull()
  expect(screen.getByRole('checkbox', { name: 'طلبات الصرف المنتظرة فقط' })).toBeChecked()
  const list = vi.mocked(fetch).mock.calls.map(([u]) => String(u)).find((u) => u.includes('/employees'))!
  expect(new URL(list, 'http://x').searchParams.get('pending')).toBe('1')
  await user.click(within(tr).getByRole('button', { name: 'اعتماد' }))
  await waitFor(() => expect(approve).toHaveBeenCalled())
  expect(body(approve)).toEqual({ version: 1 })
})

test('the CEO refuses a cash-out with a reason', async () => {
  const refuse = vi.fn(() => json(200, { data: {} }))
  const pending = row({ decision: { id: 'd1', choice: 'cashout', days: 20, balance_days: 20, cashout_status: 'pending', amount: '6010.000000', payroll_period_start: null, decision_reason: null, version: 3 } })
  mockFetch(routes([pending], status(), { 'POST /api/v1/leave/year-end/decisions/d1/refuse': refuse }))
  render(CEO)
  await user.click(await screen.findByRole('button', { name: 'رفض' }))
  const dialog = await screen.findByRole('dialog')
  await user.type(within(dialog).getByRole('textbox'), 'سبب-2')
  await user.click(within(dialog).getByRole('button', { name: 'رفض الطلب' }))
  await waitFor(() => expect(refuse).toHaveBeenCalled())
  expect(body(refuse)).toEqual({ version: 3, reason: 'سبب-2' })
})

test('a refused write shows the server message', async () => {
  const put = vi.fn(() => json(423, { error: { code: 'leave_year_closed', message: 'رصيد آخر السنة لسنة 2027 مقفل.' } }))
  mockFetch(routes([row()], status(), { 'PUT /api/v1/leave/year-end/2027/decisions': put }))
  render(HR)
  await user.selectOptions(await screen.findByRole('combobox', { name: /قرار 101/ }), 'none')
  expect(await screen.findByText('رصيد آخر السنة لسنة 2027 مقفل.')).toBeInTheDocument()
})
