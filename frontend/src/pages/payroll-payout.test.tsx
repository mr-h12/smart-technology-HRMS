import { act, fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { queryClient } from '@/lib/query'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { PayrollPage } from './payroll'
import { PayoutBadge, type Payout } from './payroll-payout'

afterEach(() => i18n.changeLanguage('ar'))
const user = userEvent.setup()

const period = { group: 'engineer', start: '2026-09-26', end: '2026-10-25', prev_start: '2026-08-26', next_start: null, is_locked: true, lock: null, missing: 0 }
const blank = { version: null, deduction: null, deduction_reason: null, insurance_employee: null, insurance_company: null, income_tax: null, note: null }
const net = (v: string) => ({ computed: v, override: null, final: v })
const pay = (status: string | null, paid: string, extra: Partial<Payout> = {}): Payout => ({
  due: status ? '1000.000000' : null, paid, remaining: status ? '400.000000' : null, overpaid: status ? '0.000000' : null, status: status as Payout['status'], has_difference: false, payments: [], ...extra,
})
const real = (n: number, name: string, payout: Payout) => ({ employee: { id: `e${n}`, code: n, name_ar: name, name_en: null }, components: { salary: net('1000.000000'), net: net('1000.000000') }, entry: blank, flags: [] as string[], payout })
const synthetic = { employee: { id: 'x1', code: 99, name_ar: 'Gone-Employee', name_en: null }, not_in_sheet: true, payout: pay('overpaid', '250.000000', { due: '0.000000', remaining: '0.000000', overpaid: '250.000000', has_difference: true }) }
const totals = { due: '3000.000000', paid: '1850.000000', remaining: '1400.000000', overpaid: '250.000000', by_method: { cash: '1850.000000', bank_transfer: '0.000000' }, lines_unpaid: 1, lines_partial: 1, lines_difference: 2 }
const LONG = 'عبد الرحمن محمد إبراهيم عبد العزيز الشناوي السيد أحمد حسن علي'
const body = (state: string) => ({
  lines: [real(1, 'Unpaid-One', pay('unpaid', '0.000000', { remaining: '1000.000000' })), real(2, 'Partial-Two', pay('partial', '600.000000')), real(3, LONG, pay('paid', '1000.000000', { remaining: '0.000000', has_difference: true })), synthetic],
  totals: { salary: '3000.000000', net: '3000.000000' }, locked: true,
  payroll: { state, version: 3, number: 1, closed_by: null, closed_at: null, decided_by: null, decided_at: null, decision_reason: null, history: [] },
  payout: state === 'approved' ? totals : { ...totals, due: null, remaining: null, overpaid: null, lines_unpaid: null, lines_partial: null, lines_difference: null },
})
const BASE = '/api/v1/payroll/engineer/2026-09-26'
const open = (state: string, perms = ['payroll.view.all', 'attendance.view.all']) => {
  mockFetch({ 'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(200, { data: body(state) }), 'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }) })
  return renderWithAuth(<PayrollPage />, perms, { path: '/payroll?group=engineer' })
}
const heads = async () => within(await screen.findByRole('table')).getAllByRole('columnheader').map((h) => h.textContent)
const rowOf = (name: string) => within(screen.getByRole('table')).getByText(name).closest('tr')!

test('approved sheet shows the paid, remaining and status columns', async () => {
  open('approved')
  expect(await heads()).toEqual(expect.arrayContaining(['المصروف', 'المتبقي', 'حالة الصرف']))
  expect(rowOf('Partial-Two')).toHaveTextContent('600.00')
  expect(rowOf('Partial-Two')).toHaveTextContent('400.00')
  expect(rowOf('Partial-Two')).toHaveTextContent('صرف جزئي')
})

test.each(['open', 'closed'])('a %s sheet shows only the paid column', async (state) => {
  open(state)
  const h = await heads()
  expect(h).toContain('المصروف')
  expect(h).not.toContain('المتبقي')
  expect(h).not.toContain('حالة الصرف')
  expect(rowOf('Partial-Two')).toHaveTextContent('600.00')
  expect(rowOf('Partial-Two')).not.toHaveTextContent('صرف جزئي')
})

test('badge for each status and the difference marker', () => {
  for (const [status, label] of [['unpaid', 'لم يُصرف'], ['partial', 'صرف جزئي'], ['paid', 'مصروف'], ['overpaid', 'مدفوع زيادة']] as const) {
    const { unmount } = render(<PayoutBadge status={status} difference={false} />)
    expect(screen.getByText(label)).toBeInTheDocument()
    expect(screen.queryByText('فرق')).toBeNull()
    unmount()
  }
  render(<PayoutBadge status="paid" difference />)
  expect(screen.getByText('فرق')).toBeInTheDocument()
})

test('filter keeps only unpaid, partial or difference lines', async () => {
  open('approved')
  await screen.findByRole('table')
  const filter = screen.getByRole('combobox', { name: 'تصفية الصرف' })
  const names = () => ['Unpaid-One', 'Partial-Two', LONG, 'Gone-Employee'].filter((n) => screen.queryByText(n))
  expect(names()).toHaveLength(4)
  await user.selectOptions(filter, 'unpaid')
  expect(names()).toEqual(['Unpaid-One'])
  await user.selectOptions(filter, 'partial')
  expect(names()).toEqual(['Partial-Two'])
  await user.selectOptions(filter, 'difference')
  expect(names()).toEqual([LONG, 'Gone-Employee'])
  await user.selectOptions(filter, 'all')
  expect(names()).toHaveLength(4)
})

test('synthetic row shows its paid amount, status overpaid, and cannot be expanded', async () => {
  open('approved')
  await screen.findByRole('table')
  const row = rowOf('Gone-Employee')
  expect(row).toHaveTextContent('250.00')
  expect(row).toHaveTextContent('مدفوع زيادة')
  expect(within(row).queryByRole('button')).toBeNull()
  expect(within(row).queryByRole('textbox')).toBeNull()
})

test('a user without payroll.view sees nothing: the API refuses and no sheet renders', async () => {
  mockFetch({ 'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(403, { error: { code: 'forbidden', message: 'No.', details: [] } }) })
  renderWithAuth(<PayrollPage />, ['attendance.view.all'], { path: '/payroll?group=engineer' })
  await screen.findByRole('alert')
  expect(screen.queryByRole('table')).toBeNull()
  expect(screen.queryByText('المصروف')).toBeNull()
})

test('payout columns of a long Arabic name row do not break the pinned columns', async () => {
  open('approved')
  await screen.findByRole('table')
  const row = rowOf(LONG)
  const cells = within(row).getAllByRole('cell')
  expect(cells[0]).toHaveClass('sticky')
  expect(within(row).getByText(LONG)).toHaveClass('truncate')
  expect(cells.filter((c) => c.classList.contains('md:sticky'))).toHaveLength(1) // the net only
  expect(row).toHaveTextContent('مصروف')
})

// ---- Task 10: record and cancel
const PAY = ['payroll.view.all', 'attendance.view.all', 'payroll.pay']
const live = (id: string, extra: object = {}) => ({ id, amount: '600.000000', paid_on: '2026-10-01', method: 'cash', note: null, snapshot_number: 1, created_by: { id: 'u1', name: 'Hana-HR' }, created_at: '2026-10-01T10:00:00Z', cancelled_at: null, cancelled_by: null, cancel_reason: null, ...extra })
const withPayments = (state: string, payments: object[]) => {
  const b = body(state)
  b.lines[1] = real(2, 'Partial-Two', pay('partial', '600.000000', { payments: payments as Payout['payments'] }))
  return b
}
const openWith = (state: string, perms: string[], payments: object[] = [], extra: Record<string, (u: string, i?: RequestInit) => Response> = {}) => {
  mockFetch({ 'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(200, { data: withPayments(state, payments) }), 'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }), ...extra })
  return renderWithAuth(<PayrollPage />, perms, { path: '/payroll?group=engineer' })
}
const sent = (calls: { url: string; init?: RequestInit }[], suffix: string) => calls.find((c) => c.url.endsWith(suffix) && c.init?.method === 'POST')
const track = () => {
  const calls: { url: string; init?: RequestInit }[] = []
  return { calls, route: (res: () => Response) => (url: string, init?: RequestInit) => { calls.push({ url, init }); return res() } }
}
const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Cairo' })
const payBtn = (row: HTMLElement) => within(row).getByRole('button', { name: 'صرف' })

test('pay dialog defaults amount to the remaining and date to today and posts version, employee, amount, date, method', async () => {
  const t = track()
  openWith('approved', PAY, [], { 'POST /api/v1/payroll/engineer/2026-09-26/payments': t.route(() => json(200, { data: body('approved') })) })
  await screen.findByRole('table')
  await user.click(payBtn(rowOf('Partial-Two')))
  const dlg = await screen.findByRole('dialog')
  expect(within(dlg).getByLabelText('المبلغ')).toHaveValue('400.00')
  expect(within(dlg).getByLabelText('تاريخ الصرف')).toHaveValue(today)
  await user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  await vi.waitFor(() => expect(sent(t.calls, '/payments')).toBeTruthy())
  expect(JSON.parse(String(sent(t.calls, '/payments')!.init!.body))).toEqual({ version: 3, employee_id: 'e2', amount: '400.00', paid_on: today, method: 'cash' })
})

test('pay dialog refuses a third decimal, a future date and a date before the period start before posting', async () => {
  const t = track()
  openWith('approved', PAY, [], { 'POST /api/v1/payroll/engineer/2026-09-26/payments': t.route(() => json(200, { data: body('approved') })) })
  await screen.findByRole('table')
  await user.click(payBtn(rowOf('Partial-Two')))
  const dlg = await screen.findByRole('dialog')
  const submit = () => user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  await user.clear(within(dlg).getByLabelText('المبلغ'))
  await user.type(within(dlg).getByLabelText('المبلغ'), '10.123')
  await submit()
  expect(within(dlg).getByText(/خانتين عشريتين/)).toBeInTheDocument()
  await user.clear(within(dlg).getByLabelText('المبلغ'))
  await user.type(within(dlg).getByLabelText('المبلغ'), '10.12')
  fireEvent.change(within(dlg).getByLabelText('تاريخ الصرف'), { target: { value: '2999-01-01' } })
  await submit()
  expect(within(dlg).getByText(/ضمن الفترة/)).toBeInTheDocument()
  fireEvent.change(within(dlg).getByLabelText('تاريخ الصرف'), { target: { value: '2026-09-25' } })
  await submit()
  expect(within(dlg).getByText(/ضمن الفترة/)).toBeInTheDocument()
  expect(t.calls.filter((c) => c.init?.method === 'POST')).toHaveLength(0)
})

test('pay action is absent for the CEO and when nothing remains', async () => {
  openWith('approved', ['payroll.view.all', 'attendance.view.all', 'payroll.approve'])
  await screen.findByRole('table')
  expect(within(screen.getByRole('table')).queryByRole('button', { name: 'صرف' })).toBeNull()
})

test('pay action shows only on lines with something remaining', async () => {
  openWith('approved', PAY)
  await screen.findByRole('table')
  expect(within(rowOf('Partial-Two')).getByRole('button', { name: 'صرف' })).toBeInTheDocument()
  expect(within(rowOf(LONG)).queryByRole('button', { name: 'صرف' })).toBeNull() // paid: remaining 0
})

test('pay action is absent outside approved', async () => {
  openWith('closed', PAY)
  await screen.findByRole('table')
  expect(within(screen.getByRole('table')).queryByRole('button', { name: 'صرف' })).toBeNull()
})

test('payments list strikes cancelled rows and shows who and when', async () => {
  openWith('approved', PAY, [live('p1'), live('p2', { amount: '50.000000', cancelled_at: '2026-10-02T10:00:00Z', cancelled_by: { id: 'u2', name: 'Omar-CEO' }, cancel_reason: 'wrong person' })])
  await screen.findByRole('table')
  await user.click(within(rowOf('Partial-Two')).getByRole('button', { name: /الدفعات/ }))
  const dlg = await screen.findByRole('dialog')
  const items = within(dlg).getAllByRole('listitem')
  expect(items[0]).toHaveTextContent('Hana-HR')
  expect(within(items[0]).getByRole('button', { name: 'إلغاء' })).toBeInTheDocument()
  expect(items[1]).toHaveTextContent('Omar-CEO')
  expect(items[1]).toHaveTextContent('wrong person')
  expect(items[1].querySelector('.line-through')).not.toBeNull()
  // bidi: each user name and the reason sit in their own <bdi>, so Arabic text does not scramble them
  expect([...items[1].querySelectorAll('bdi')].map((b) => b.textContent)).toEqual(expect.arrayContaining(['Hana-HR', 'Omar-CEO', 'wrong person']))
  expect(within(items[1]).queryByRole('button', { name: 'إلغاء' })).toBeNull()
})

test('cancel dialog blocks an empty reason and posts version and reason', async () => {
  const t = track()
  openWith('approved', PAY, [live('p1')], { 'POST /api/v1/payroll/engineer/2026-09-26/payments/p1/cancel': t.route(() => json(200, { data: body('approved') })) })
  await screen.findByRole('table')
  await user.click(within(rowOf('Partial-Two')).getByRole('button', { name: /الدفعات/ }))
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'إلغاء' }))
  const dlg = (await screen.findAllByRole('dialog')).at(-1)!
  await user.click(within(dlg).getByRole('button', { name: 'إلغاء' }))
  expect(within(dlg).getByText('اكتب سبب الإلغاء.')).toBeInTheDocument()
  expect(t.calls).toHaveLength(0)
  await user.type(within(dlg).getByLabelText('السبب'), 'typo')
  await user.click(within(dlg).getByRole('button', { name: 'إلغاء' }))
  await vi.waitFor(() => expect(t.calls).toHaveLength(1))
  expect(JSON.parse(String(t.calls[0].init!.body))).toEqual({ version: 3, reason: 'typo' })
})

test('cancel works on an open period', async () => {
  openWith('open', PAY, [live('p1')])
  await screen.findByRole('table')
  await user.click(within(rowOf('Partial-Two')).getByRole('button', { name: /الدفعات/ }))
  expect(within(await screen.findByRole('dialog')).getByRole('button', { name: 'إلغاء' })).toBeInTheDocument()
})

test('the synthetic row opens its payments in the same dialog, with cancel', async () => {
  const b = body('approved')
  b.lines[3] = { ...synthetic, payout: { ...synthetic.payout, payments: [live('p9', { amount: '250.000000' })] as Payout['payments'] } }
  mockFetch({ 'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(200, { data: b }), 'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }) })
  renderWithAuth(<PayrollPage />, PAY, { path: '/payroll?group=engineer' })
  await screen.findByRole('table')
  expect(within(rowOf('Gone-Employee')).queryByRole('button', { name: 'إلغاء' })).toBeNull()
  await user.click(within(rowOf('Gone-Employee')).getByRole('button', { name: /الدفعات/ }))
  const dialog = await screen.findByRole('dialog')
  expect(within(dialog).getByRole('button', { name: 'إلغاء' })).toBeInTheDocument()
})

const fail = (status: number, code: string, message = 'msg') => json(status, { error: { code, message, details: [] } })

test('a 409 concurrency_conflict reloads the sheet', async () => {
  const t = track()
  let gets = 0
  openWith('approved', PAY, [], {
    [`GET ${BASE}`]: () => { gets++; return json(200, { data: body('approved') }) },
    'POST /api/v1/payroll/engineer/2026-09-26/payments': t.route(() => fail(409, 'concurrency_conflict')),
  })
  await screen.findByRole('table')
  const before = gets
  await user.click(payBtn(rowOf('Partial-Two')))
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'صرف' }))
  await vi.waitFor(() => expect(gets).toBeGreaterThan(before))
  await vi.waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
})

test('a 422 payment_exceeds_remaining shows the error in the dialog', async () => {
  const t = track()
  openWith('approved', PAY, [], { 'POST /api/v1/payroll/engineer/2026-09-26/payments': t.route(() => fail(422, 'payment_exceeds_remaining', 'More than the remaining.')) })
  await screen.findByRole('table')
  await user.click(payBtn(rowOf('Partial-Two')))
  const dlg = await screen.findByRole('dialog')
  await user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  expect(await within(dlg).findByText('More than the remaining.')).toBeInTheDocument()
})

test('the payout filter resets to all when the group changes', async () => {
  openWith('approved', PAY, [], { 'GET /api/v1/payroll/office/2026-09-26': () => json(200, { data: body('approved') }) })
  await screen.findByRole('table')
  const filter = () => screen.getByRole('combobox', { name: 'تصفية الصرف' })
  await user.selectOptions(filter(), 'unpaid')
  expect(filter()).toHaveValue('unpaid')
  await user.selectOptions(screen.getByRole('combobox', { name: 'المجموعة' }), 'office')
  await user.selectOptions(screen.getByRole('combobox', { name: 'المجموعة' }), 'engineer')
  expect(await screen.findByRole('combobox', { name: 'تصفية الصرف' })).toHaveValue('all')
})

// ---- Task 11: bulk, totals card, reopen warning
const bulkBtn = () => screen.getByRole('button', { name: /صرف المحدد/ })
const BULK = 'POST /api/v1/payroll/engineer/2026-09-26/payments/bulk'

test('bulk needs a selection and posts employee_ids, date, method, note', async () => {
  const t = track()
  openWith('approved', PAY, [], { [BULK]: t.route(() => json(200, { data: body('approved'), meta: { skipped: [] } })) })
  await screen.findByRole('table')
  expect(bulkBtn()).toBeDisabled()
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Unpaid-One' }))
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Partial-Two' }))
  await user.click(bulkBtn())
  const dlg = await screen.findByRole('dialog')
  expect(within(dlg).getByLabelText('تاريخ الصرف')).toHaveValue(today)
  await user.selectOptions(within(dlg).getByLabelText('الطريقة'), 'bank_transfer')
  await user.type(within(dlg).getByLabelText('ملاحظة (اختياري)'), 'Oct batch')
  await user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  await vi.waitFor(() => expect(sent(t.calls, '/payments/bulk')).toBeTruthy())
  expect(JSON.parse(String(sent(t.calls, '/payments/bulk')!.init!.body))).toEqual({ version: 3, employee_ids: ['e1', 'e2'], paid_on: today, method: 'bank_transfer', note: 'Oct batch' })
})

test('bulk result lists skipped lines', async () => {
  openWith('approved', PAY, [], { [BULK]: () => json(200, { data: body('approved'), meta: { skipped: [{ employee_id: 'e2', reason: 'nothing_remaining' }] } }) })
  await screen.findByRole('table')
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Unpaid-One' }))
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Partial-Two' }))
  await user.click(bulkBtn())
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'صرف' }))
  const note = await screen.findByTestId('payout-skipped')
  expect(note).toHaveTextContent('Partial-Two')
  expect(note).not.toHaveTextContent('Unpaid-One')
})

test('select-all skips lines with nothing remaining and the synthetic row', async () => {
  openWith('approved', PAY)
  await screen.findByRole('table')
  await user.click(screen.getByRole('checkbox', { name: 'تحديد الكل' }))
  expect(screen.getByRole('checkbox', { name: 'تحديد Unpaid-One' })).toBeChecked()
  expect(screen.getByRole('checkbox', { name: 'تحديد Partial-Two' })).toBeChecked()
  expect(screen.queryByRole('checkbox', { name: `تحديد ${LONG}` })).toBeNull()
  expect(within(rowOf('Gone-Employee')).queryByRole('checkbox')).toBeNull()
})

test('the checkbox column and bulk button need payroll.pay and an approved period', async () => {
  openWith('closed', PAY)
  await screen.findByRole('table')
  expect(screen.queryByRole('checkbox')).toBeNull()
  expect(screen.queryByRole('button', { name: /صرف المحدد/ })).toBeNull()
})

test('totals card shows paid, remaining, overpaid and each method for HR and the CEO', async () => {
  for (const perms of [PAY, ['payroll.view.all', 'attendance.view.all', 'payroll.approve']]) {
    const { unmount } = open('approved', perms)
    const card = await screen.findByTestId('payout-totals')
    expect(card).toHaveTextContent('3,000.00')
    expect(card).toHaveTextContent('1,850.00')
    expect(card).toHaveTextContent('1,400.00')
    expect(card).toHaveTextContent('250.00')
    expect(within(card).getByText('نقدًا')).toBeInTheDocument()
    expect(within(card).getByText('تحويل بنكي')).toBeInTheDocument()
    unmount()
  }
})

test('totals card is absent outside approved', async () => {
  open('closed', PAY)
  await screen.findByRole('table')
  expect(screen.queryByTestId('payout-totals')).toBeNull()
})

test('CEO sees the totals card and columns but no pay, bulk or cancel action', async () => {
  openWith('approved', ['payroll.view.all', 'attendance.view.all', 'payroll.approve'], [live('p1')])
  await screen.findByRole('table')
  expect(screen.getByTestId('payout-totals')).toBeInTheDocument()
  expect(await heads()).toContain('المتبقي')
  expect(screen.queryByRole('checkbox')).toBeNull()
  expect(screen.queryByRole('button', { name: /صرف المحدد/ })).toBeNull()
  expect(within(screen.getByRole('table')).queryByRole('button', { name: 'صرف' })).toBeNull()
  await user.click(within(rowOf('Partial-Two')).getByRole('button', { name: /الدفعات/ }))
  expect(within(await screen.findByRole('dialog')).queryByRole('button', { name: 'إلغاء' })).toBeNull()
})

test('reopen dialog shows that recorded payments stay', async () => {
  openWith('approved', [...PAY, 'payroll.close.all'])
  await screen.findByRole('table')
  await user.click(screen.getByRole('button', { name: 'إعادة الفتح' }))
  expect(await within(await screen.findByRole('dialog')).findByText(/الدفعات المسجلة تبقى/)).toBeInTheDocument()
})

test('bulk never includes a ticked line the filter now hides', async () => {
  const t = track()
  openWith('approved', PAY, [], { [BULK]: t.route(() => json(200, { data: body('approved'), meta: { skipped: [] } })) })
  await screen.findByRole('table')
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Unpaid-One' }))
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Partial-Two' }))
  await user.selectOptions(screen.getByRole('combobox', { name: 'تصفية الصرف' }), 'partial')
  await user.click(screen.getByRole('checkbox', { name: 'تحديد Partial-Two' }))
  await user.click(bulkBtn())
  await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'صرف' }))
  await vi.waitFor(() => expect(sent(t.calls, '/payments/bulk')).toBeTruthy())
  expect(JSON.parse(String(sent(t.calls, '/payments/bulk')!.init!.body)).employee_ids).toEqual(['e2'])
})

test('a filter with no matching line says so', async () => {
  const b = body('approved')
  b.lines = b.lines.map((l) => ({ ...l, payout: { ...l.payout, has_difference: false } }))
  mockFetch({ 'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(200, { data: b }), 'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }) })
  renderWithAuth(<PayrollPage />, PAY, { path: '/payroll?group=engineer' })
  await screen.findByRole('table')
  expect(screen.queryByTestId('payout-no-match')).toBeNull()
  await user.selectOptions(screen.getByRole('combobox', { name: 'تصفية الصرف' }), 'difference')
  expect(screen.getByTestId('payout-no-match')).toHaveTextContent('لا توجد سطور تطابق هذه التصفية')
})

test('the pay amount takes Arabic-Indic digits', async () => {
  const t = track()
  openWith('approved', PAY, [], { 'POST /api/v1/payroll/engineer/2026-09-26/payments': t.route(() => json(200, { data: body('approved') })) })
  await screen.findByRole('table')
  await user.click(payBtn(rowOf('Partial-Two')))
  const dlg = await screen.findByRole('dialog')
  await user.clear(within(dlg).getByLabelText('المبلغ'))
  await user.type(within(dlg).getByLabelText('المبلغ'), '٤٠٫٥')
  await user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  await vi.waitFor(() => expect(sent(t.calls, '/payments')).toBeTruthy())
  expect(JSON.parse(String(sent(t.calls, '/payments')!.init!.body)).amount).toBe('40.5')
})

test('the pay amount follows the remaining when the sheet reloads while the dialog is open', async () => {
  let remaining = '400.000000'
  openWith('approved', PAY, [], {
    [`GET ${BASE}`]: () => { const b = body('approved'); b.lines[1] = real(2, 'Partial-Two', pay('partial', '600.000000', { remaining })); return json(200, { data: b }) },
  })
  await screen.findByRole('table')
  await user.click(payBtn(rowOf('Partial-Two')))
  const dlg = await screen.findByRole('dialog')
  expect(within(dlg).getByLabelText('المبلغ')).toHaveValue('400.00')
  remaining = '150.000000'
  await act(() => queryClient.invalidateQueries())
  await vi.waitFor(() => expect(within(screen.getByRole('dialog')).getByLabelText('المبلغ')).toHaveValue('150.00'))
})
