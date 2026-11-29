import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test } from 'vitest'
import i18n from '@/i18n'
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
  for (const [status, label] of [['unpaid', 'لم يُصرف'], ['partial', 'صرف جزئي'], ['paid', 'مصروف'], ['overpaid', 'صرف زائد']] as const) {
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
  expect(row).toHaveTextContent('صرف زائد')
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
