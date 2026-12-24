import { screen, waitFor, within } from '@testing-library/react'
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
  expect(rows[0]).toHaveTextContent('2026-09-26 – 2026-10-25')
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

// ---- actions (payroll.manage) ----
const MANAGE = [...VIEW, 'payroll.manage']
const fresh: Advance = { id: 'a1', source: 'manual', date: '2026-11-10', amount: '100.000000', installments: 1, version: 2, repaid: '0.000000', balance: '100.000000', schedule: [inst(1, '2026-11-26', '2026-12-25', '100.000000', 'due')] }
const repayment = { id: 'r1', advance_id: 'a1', date: '2026-11-15', amount: '20.000000', note: 'نقدًا', version: 3 }
const setup = (l: Ledger, extra: Record<string, (url: string, init?: RequestInit) => Response> = {}) => {
  const get = vi.fn(() => json(200, { data: l }))
  mockFetch({ [LEDGER]: get, ...extra })
  renderWithAuth(<Advances emp={emp} />, MANAGE, { router: false })
  return get
}
const rowOf = async (date: string) => (await screen.findByRole('button', { name: new RegExp(date) })).closest('tr') as HTMLElement
const body = (m: ReturnType<typeof vi.fn>) => JSON.parse(m.mock.calls[0][1].body)
const saved = () => json(200, { data: ledger() })
const dialog = async (name: RegExp | string) => within(await screen.findByRole('dialog', { name }))
const u = () => userEvent.setup()

test('without payroll.manage there is no action', async () => {
  serve(ledger([fresh]))
  renderWithAuth(<Advances emp={emp} />, VIEW, { router: false })
  await rowOf('2026-11-10')
  expect(screen.queryByRole('button', { name: /تقسيط|تسجيل سداد|حذف|إضافة سلفة/ })).toBeNull()
})

test('an archived employee has no action either', async () => {
  serve(ledger([fresh]))
  renderWithAuth(<Advances emp={emp} readOnly />, MANAGE, { router: false })
  await rowOf('2026-11-10')
  expect(screen.queryByRole('button', { name: /تقسيط|إضافة سلفة/ })).toBeNull()
})

test('«تقسيط» previews the schedule before saving (100 / 3) and sends the count with the advance version', async () => {
  const put = vi.fn(saved)
  setup(ledger([fresh]), { 'PUT /api/v1/advances/employees/e1/plan': put })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  const count = d.getByRole('textbox', { name: 'عدد الأقساط' })
  await user.clear(count)
  await user.type(count, '3')
  expect(d.getAllByText('33.33')).toHaveLength(3)
  expect(d.getAllByText(/^[123]$/)).toHaveLength(3) // the numbers are text, not list markers (which render ".1" in RTL)
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ advance_id: 'a1', installments: 3, version: 2 })
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
})

test('a due date is sent with the plan, previewed as dated equal cents, and listed in the advance schedule', async () => {
  const put = vi.fn(saved)
  setup(ledger([{ ...manual, due_date: '2026-11-26', installments_schedule: [{ date: '2026-11-26', amount: '33.330000', deduct_from_salary: true }, { date: '2026-12-26', amount: '33.330000', deduct_from_salary: true }, { date: '2027-01-26', amount: '33.340000', deduct_from_salary: true }] }]), { 'PUT /api/v1/advances/employees/e1/plan': put })
  const user = u()
  await user.click(await screen.findByRole('button', { name: /2026-09-10/ }))
  expect(within(await screen.findByRole('table', { name: 'أقساط السلفة' })).getAllByText('2026-11-26')).toHaveLength(2) // the period's start and the due-date column
  await user.click(within(await rowOf('2026-09-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  const due = d.getByLabelText('تاريخ الاستحقاق')
  await user.clear(due)
  await user.type(due, '2026-12-26')
  expect(d.getAllByText('33.33')).toHaveLength(2)
  expect(d.getByText('33.34')).toBeInTheDocument()
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ advance_id: 'a1', installments: 3, due_date: '2026-12-26', version: 2 })
})

const row = (date: string, amount: string, deduct_from_salary = true) => ({ date, amount, deduct_from_salary })
const mixedRows = [row('2026-09-30', '33.330000'), row('2026-10-30', '33.330000', false), row('2026-11-30', '33.340000')]

test('a mixed advance shows the partial-cash badge and a method column; the plan shortcut starts unchecked with a note and sends only a change', async () => {
  const put = vi.fn(saved)
  setup(ledger([{ ...manual, due_date: '2026-09-30', installments_schedule: mixedRows }]), { 'PUT /api/v1/advances/employees/e1/plan': put })
  const user = u()
  expect(await within(await rowOf('2026-09-10')).findByText('سداد نقدي جزئي')).toBeInTheDocument()
  await user.click(await screen.findByRole('button', { name: /2026-09-10/ }))
  const table = await screen.findByRole('table', { name: 'أقساط السلفة' })
  expect(within(table).getAllByText('طريقة السداد').length).toBeGreaterThan(0)
  expect(within(table).getAllByText('من المرتب').length).toBeGreaterThan(0)
  expect(within(table).getAllByText('نقدي').length).toBeGreaterThan(0)
  await user.click(within(await rowOf('2026-09-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  const box = d.getByRole('checkbox', { name: 'الخصم من المرتب' })
  expect(box).not.toBeChecked()
  expect(d.getByText(/بعض الأقساط تُخصم من المرتب/)).toBeInTheDocument()
  expect(d.getAllByText('33.33')).toHaveLength(2) // the kept schedule, not an equal re-split
  expect(d.getByText('33.34')).toBeInTheDocument()
  await user.click(box)
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ advance_id: 'a1', installments: 3, due_date: '2026-09-30', deduct_from_salary: true, version: 2 })
})

test('an advance with only cash installments shows the cash badge; saving the plan untouched sends no flag', async () => {
  const put = vi.fn(saved)
  setup(ledger([{ ...manual, due_date: '2026-09-30', installments_schedule: mixedRows.map((r) => ({ ...r, deduct_from_salary: false })) }]), { 'PUT /api/v1/advances/employees/e1/plan': put })
  const user = u()
  expect(await within(await rowOf('2026-09-10')).findByText('سداد نقدي')).toBeInTheDocument()
  await user.click(within(await rowOf('2026-09-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  expect(d.getByRole('checkbox', { name: 'الخصم من المرتب' })).not.toBeChecked()
  expect(d.getByText(/تُسدَّد أقساط هذه السلفة نقدًا/)).toBeInTheDocument()
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ advance_id: 'a1', installments: 3, due_date: '2026-09-30', version: 2 })
})

test('a cash installment shows its own amount in the scheduled column while deducted stays 0', async () => {
  const cash: Advance = { ...manual, amount: '500.000000', installments: 1, due_date: '2026-11-30', installments_schedule: [row('2026-11-30', '500.000000', false)], schedule: [inst(1, '2026-11-26', '2026-12-25', '0.000000', 'due', false, '0.000000')] }
  setup(ledger([cash]))
  await u().click(await screen.findByRole('button', { name: /2026-09-10/ }))
  const table = await screen.findByRole('table', { name: 'أقساط السلفة' })
  expect(within(table).getByText('500.00')).toBeInTheDocument()
})

test('a salary period shows the scheduled amount payroll takes, not the rows own amount', async () => {
  const salary: Advance = { ...manual, amount: '500.000000', installments: 1, due_date: '2026-11-30', installments_schedule: [row('2026-11-30', '500.000000', true)], schedule: [inst(1, '2026-11-26', '2026-12-25', '120.000000', 'due')] }
  setup(ledger([salary]))
  await u().click(await screen.findByRole('button', { name: /2026-09-10/ }))
  const table = await screen.findByRole('table', { name: 'أقساط السلفة' })
  expect(within(table).queryByText('500.00')).not.toBeInTheDocument()
  expect(within(table).getAllByText('120.00').length).toBeGreaterThan(0)
})

test('the installments table totals exactly, warns and blocks the save until it equals the advance amount, then saves the rows', async () => {
  const put = vi.fn(saved)
  const rows = [row('2026-11-26', '33.330000'), row('2026-12-26', '33.330000'), row('2027-01-26', '33.340000')]
  setup(ledger([{ ...manual, due_date: '2026-11-26', installments_schedule: rows }]), { 'PUT /api/v1/advances/employees/e1/advances/a1/installments': put })
  const user = u()
  await user.click(within(await rowOf('2026-09-10')).getByRole('button', { name: 'تعديل الأقساط' }))
  const d = await dialog('تعديل الأقساط')
  expect(d.getByTestId('schedule-total')).toHaveTextContent('100.00') // 33.33 + 33.33 + 33.34 without float drift
  expect(d.queryByRole('alert')).toBeNull()
  const first = d.getByRole('textbox', { name: 'مبلغ القسط 1' })
  await user.clear(first)
  await user.type(first, '40')
  expect(d.getByRole('alert')).toBeInTheDocument()
  expect(d.getByRole('button', { name: 'حفظ' })).toBeDisabled()
  const last = d.getByRole('textbox', { name: 'مبلغ القسط 3' })
  await user.clear(last)
  await user.type(last, '26.67')
  expect(d.queryByRole('alert')).toBeNull()
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ version: 2, installments: [{ due_date: '2026-11-26', amount: '40', deduct_from_salary: true }, { due_date: '2026-12-26', amount: '33.33', deduct_from_salary: true }, { due_date: '2027-01-26', amount: '26.67', deduct_from_salary: true }] })
})

test('each installment row has its own «من المرتب» checkbox, prefilled and sent in the body', async () => {
  const put = vi.fn(saved)
  setup(ledger([{ ...manual, due_date: '2026-09-30', installments_schedule: mixedRows }]), { 'PUT /api/v1/advances/employees/e1/advances/a1/installments': put })
  const user = u()
  await user.click(within(await rowOf('2026-09-10')).getByRole('button', { name: 'تعديل الأقساط' }))
  const d = await dialog('تعديل الأقساط')
  expect(d.getByRole('checkbox', { name: 'القسط 1 من المرتب' })).toBeChecked()
  expect(d.getByRole('checkbox', { name: 'القسط 2 من المرتب' })).not.toBeChecked()
  await user.click(d.getByRole('checkbox', { name: 'القسط 2 من المرتب' }))
  await user.click(d.getByRole('checkbox', { name: 'القسط 3 من المرتب' }))
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ version: 2, installments: [{ due_date: '2026-09-30', amount: '33.33', deduct_from_salary: true }, { due_date: '2026-10-30', amount: '33.33', deduct_from_salary: true }, { due_date: '2026-11-30', amount: '33.34', deduct_from_salary: false }] })
})

test('a day advance with stored installments changes its day amount and its rows together (#187)', async () => {
  const put = vi.fn(saved)
  const planned: Advance = { ...day, id: 'p1', amount: '300.000000', installments: 3, version: 2, balance: '300.000000', due_date: '2026-11-26', installments_schedule: [row('2026-11-26', '100.000000'), row('2026-12-26', '100.000000'), row('2027-01-26', '100.000000')] }
  setup(ledger([planned]), { 'PUT /api/v1/advances/employees/e1/advances/p1/installments': put })
  const user = u()
  await user.click(within(await rowOf('2026-11-20')).getByRole('button', { name: 'تعديل الأقساط' }))
  const d = await dialog('تعديل الأقساط')
  const dayAmount = d.getByRole('textbox', { name: 'مبلغ سلفة اليوم' })
  expect(dayAmount).toHaveValue('300')
  await user.clear(dayAmount)
  await user.type(dayAmount, '٦٠٠')
  expect(d.getByRole('alert')).toBeInTheDocument() // the rows still add up to 300
  expect(d.getByRole('button', { name: 'حفظ' })).toBeDisabled()
  for (const n of [1, 2, 3]) {
    const box = d.getByRole('textbox', { name: `مبلغ القسط ${n}` })
    await user.clear(box)
    await user.type(box, '200')
  }
  expect(d.getByTestId('schedule-total')).toHaveTextContent('600.00')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ version: 2, day_amount: '600', installments: [{ due_date: '2026-11-26', amount: '200', deduct_from_salary: true }, { due_date: '2026-12-26', amount: '200', deduct_from_salary: true }, { due_date: '2027-01-26', amount: '200', deduct_from_salary: true }] })
})

test('a day advance saved with its day amount untouched sends no day_amount', async () => {
  const put = vi.fn(saved)
  const planned: Advance = { ...day, id: 'p1', amount: '300.000000', installments: 2, version: 2, balance: '300.000000', due_date: '2026-11-26', installments_schedule: [row('2026-11-26', '150.000000'), row('2026-12-26', '150.000000')] }
  setup(ledger([planned]), { 'PUT /api/v1/advances/employees/e1/advances/p1/installments': put })
  const user = u()
  await user.click(within(await rowOf('2026-11-20')).getByRole('button', { name: 'تعديل الأقساط' }))
  const d = await dialog('تعديل الأقساط')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).not.toHaveProperty('day_amount')
})

test('a day advance with no plan is planned by its day', async () => {
  const put = vi.fn(saved)
  setup(ledger([day]), { 'PUT /api/v1/advances/employees/e1/plan': put })
  const user = u()
  await user.click(within(await rowOf('2026-11-20')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  const count = d.getByRole('textbox', { name: 'عدد الأقساط' })
  await user.clear(count)
  await user.type(count, '2')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalled())
  expect(body(put)).toEqual({ day: '2026-11-20', installments: 2, version: null })
  expect(within(await rowOf('2026-11-20')).queryByRole('button', { name: 'حذف' })).toBeNull() // only a manual advance is deleted
})

test('«تسجيل سداد» previews the new schedule and posts date, amount and note', async () => {
  const post = vi.fn(() => json(201, { data: ledger() }))
  setup(ledger([fresh]), { 'POST /api/v1/advances/employees/e1/repayments': post })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: 'تسجيل سداد' }))
  const d = await dialog('تسجيل سداد')
  await user.type(d.getByRole('textbox', { name: 'المبلغ' }), '40')
  expect(d.getByText('60.00')).toBeInTheDocument()
  await user.type(d.getByRole('textbox', { name: 'ملاحظة' }), 'نقدًا')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(post).toHaveBeenCalled())
  expect(body(post)).toEqual({ advance_id: 'a1', date: '2026-11-28', amount: '40', note: 'نقدًا', idempotency_key: expect.any(String) })
})

test('«إضافة سلفة» posts date, amount, installments and note', async () => {
  const post = vi.fn(() => json(201, { data: ledger() }))
  setup(ledger([]), { 'POST /api/v1/advances/employees/e1/advances': post })
  const user = u()
  await user.click(await screen.findByRole('button', { name: 'إضافة سلفة' }))
  const d = await dialog('إضافة سلفة')
  await user.type(d.getByRole('textbox', { name: 'المبلغ' }), '300')
  const n = d.getByRole('textbox', { name: 'عدد الأقساط' })
  await user.clear(n)
  await user.type(n, '3')
  await user.type(d.getByRole('textbox', { name: 'ملاحظة' }), 'رصيد افتتاحي')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(post).toHaveBeenCalled())
  expect(body(post)).toEqual({ date: '2026-11-28', amount: '300', installments: 3, note: 'رصيد افتتاحي', deduct_from_salary: true, idempotency_key: expect.any(String) })
})

test('a retry after a lost answer sends the same key, and another amount or the next advance a new one', async () => {
  const keys: string[] = []
  let fail = true
  const post = vi.fn((_url: string, init?: RequestInit) => {
    keys.push((JSON.parse(String(init?.body)) as { idempotency_key: string }).idempotency_key)
    return fail ? json(500, { error: { code: 'internal', message: 'خطأ' } }) : json(201, { data: ledger() })
  })
  setup(ledger([]), { 'POST /api/v1/advances/employees/e1/advances': post })
  const user = u()
  const open = async (amount: string) => {
    await user.click(await screen.findByRole('button', { name: 'إضافة سلفة' }))
    const d = await dialog('إضافة سلفة')
    await user.type(d.getByRole('textbox', { name: 'المبلغ' }), amount)
    return d
  }
  const d = await open('300')
  const save = async (n: number) => { await user.click(d.getByRole('button', { name: 'حفظ' })); await waitFor(() => expect(keys).toHaveLength(n)); await waitFor(() => expect(d.getByRole('button', { name: 'حفظ' })).toBeEnabled()) }
  await save(1)
  await save(2)
  await user.type(d.getByRole('textbox', { name: 'المبلغ' }), '0')
  fail = false
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
  const again = await open('3000')
  await user.click(again.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(keys).toHaveLength(4))
  expect(keys[1]).toBe(keys[0])
  expect(new Set(keys).size).toBe(3)
})

test('deleting an advance needs a reason and sends it with the version', async () => {
  const del = vi.fn(saved)
  setup(ledger([fresh]), { 'DELETE /api/v1/advances/employees/e1/advances/a1': del })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: 'حذف' }))
  const d = await dialog('حذف السلفة')
  await user.click(d.getByRole('button', { name: 'حذف' }))
  expect(d.getByText('اكتب سبب الحذف.')).toBeInTheDocument()
  expect(del).not.toHaveBeenCalled()
  await user.type(d.getByRole('textbox', { name: 'السبب' }), 'أُدخلت بالخطأ')
  await user.click(d.getByRole('button', { name: 'حذف' }))
  await waitFor(() => expect(del).toHaveBeenCalled())
  expect(body(del)).toEqual({ reason: 'أُدخلت بالخطأ', version: 2 })
})

test('the repayments list shows each and deletes one with a reason', async () => {
  const del = vi.fn(saved)
  setup({ ...ledger([fresh]), repayments: [repayment] }, { 'DELETE /api/v1/advances/employees/e1/repayments/r1': del })
  const user = u()
  const list = (await screen.findByRole('table', { name: 'عمليات السداد' })).closest('div')!
  expect(within(list).getByText('2026-11-15')).toBeInTheDocument()
  expect(within(list).getByText('20.00')).toBeInTheDocument()
  expect(within(list).getByText('نقدًا')).toBeInTheDocument()
  await user.click(within(list).getByRole('button', { name: 'حذف' }))
  const d = await dialog('حذف السداد')
  await user.type(d.getByRole('textbox', { name: 'السبب' }), 'سُجل مرتين')
  await user.click(d.getByRole('button', { name: 'حذف' }))
  await waitFor(() => expect(del).toHaveBeenCalled())
  expect(body(del)).toEqual({ reason: 'سُجل مرتين', version: 3 })
})

const refuse = (status: number, code: string, details: object[] = []) => () => json(status, { error: { code, message: 'x', details } })

test('a frozen period (423) is refused with the period named, and the dialog stays open', async () => {
  setup(ledger([fresh]), { 'PUT /api/v1/advances/employees/e1/plan': refuse(423, 'period_locked', [{ field: 'period', code: 'period_locked', message: 'engineer 2026-09-26' }]) })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  expect(await d.findByText(/فترة الحضور \(مهندس\) .*2026-09-26.* مقفلة/)).toBeInTheDocument()
  expect(screen.getByRole('dialog')).toBeInTheDocument()
})

test('a stale version (409) says so, reloads the ledger and keeps the dialog open', async () => {
  const get = setup(ledger([fresh]), { 'PUT /api/v1/advances/employees/e1/plan': refuse(409, 'concurrency_conflict') })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: 'تقسيط' }))
  const d = await dialog('تقسيط السلفة')
  const before = get.mock.calls.length
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  expect(await d.findByText(/عدّله شخص آخر/)).toBeInTheDocument()
  await waitFor(() => expect(get.mock.calls.length).toBeGreaterThan(before))
  expect(screen.getByRole('dialog')).toBeInTheDocument()
})

test.each([
  ['repayment_exceeds_balance', 'POST', '/repayments', 'تسجيل سداد', 'المبلغ الذي تكتبه أكبر من الرصيد.'],
  ['advance_overpaid', 'DELETE', '/advances/a1', 'حذف', 'هذا التغيير يجعل المخصوم من المرتب مع المسدَّد نقدًا أكبر من مبلغ السلفة. احذف السداد الزائد أولاً.'],
  ['advance_has_repayments', 'DELETE', '/advances/a1', 'حذف', 'احذف عمليات سداد هذه السلفة أولاً.'],
])('a refused save (%s) keeps the dialog open with its message', async (code, method, tail, button, message) => {
  setup(ledger([fresh]), { [`${method} /api/v1/advances/employees/e1${tail}`]: refuse(422, code) })
  const user = u()
  await user.click(within(await rowOf('2026-11-10')).getByRole('button', { name: button }))
  const d = await dialog(/./)
  if (button === 'حذف') await user.type(d.getByRole('textbox', { name: 'السبب' }), 'سبب')
  else await user.type(d.getByRole('textbox', { name: 'المبلغ' }), '5')
  await user.click(d.getByRole('button', { name: button === 'حذف' ? 'حذف' : 'حفظ' }))
  expect(await d.findByText(message)).toBeInTheDocument()
  expect(screen.getByRole('dialog')).toBeInTheDocument()
})

test('an advance dated outside the employment (employee_not_employed) shows its message in the add dialog', async () => {
  setup(ledger([]), { 'POST /api/v1/advances/employees/e1/advances': refuse(422, 'employee_not_employed') })
  const user = u()
  await user.click(await screen.findByRole('button', { name: 'إضافة سلفة' }))
  const d = await dialog('إضافة سلفة')
  await user.type(d.getByRole('textbox', { name: 'المبلغ' }), '10')
  await user.click(d.getByRole('button', { name: 'حفظ' }))
  expect(await d.findByText('الموظف غير مُعيَّن في هذا التاريخ.')).toBeInTheDocument()
})

test('the add dialog shows what the employee may still take on the date, per kind, and nothing without a limit', async () => {
  const kind = (limit: string, available: string) => ({ percent: '50', limit, available })
  let limit: unknown = { date: '2026-11-28', base: '9000.000000', owed: '1000.000000', same_period: kind('4500.00', '3500.000000'), installments: null }
  mockFetch({ [LEDGER]: () => json(200, { data: ledger() }), 'GET /api/v1/advances/employees/e1/limit': () => json(200, { data: limit }) })
  const { unmount } = renderWithAuth(<Advances emp={emp} />, [...VIEW, 'payroll.manage'], { router: false })
  await userEvent.setup().click(await screen.findByRole('button', { name: 'إضافة سلفة' }))
  const box = await screen.findByTestId('advance-limit')
  expect(box).toHaveTextContent('3,500.00 (الحد 4,500.00)')
  expect(box).toHaveTextContent('بدون حد')
  unmount()
  limit = { date: '2026-11-28', base: '9000.000000', owed: '0', same_period: null, installments: null }
  renderWithAuth(<Advances emp={emp} />, [...VIEW, 'payroll.manage'], { router: false })
  await userEvent.setup().click(await screen.findByRole('button', { name: 'إضافة سلفة' }))
  expect(screen.queryByTestId('advance-limit')).not.toBeInTheDocument()
})
