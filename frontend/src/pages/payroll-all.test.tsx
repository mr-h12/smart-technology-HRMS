import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { PayrollPage } from './payroll'
import type { Payout } from './payroll-payout'

afterEach(() => i18n.changeLanguage('ar'))
const user = userEvent.setup()

const st = (state: string, version: number | null) => ({ state, version, number: 1, closed_by: null, closed_at: null, decided_by: null, decided_at: null, decision_reason: null, history: [] })
const pay = (paid: string, remaining: string, status: Payout['status'], payments: object[] = []): Payout => ({ due: '1000.000000', paid, remaining, overpaid: '0.000000', status, has_difference: false, payments: payments as Payout['payments'] })
const net = { computed: '1000.000000', override: null, final: '1000.000000' }
const real = (id: string, name: string, payout: Payout) => ({ employee: { id, code: id, name_ar: name, name_en: null }, components: { salary: net, net }, payout })
const gone = { employee: { id: 'x1', code: 'x1', name_ar: 'Gone-Employee', name_en: null }, not_in_sheet: true, payout: pay('250.000000', '0.000000', 'overpaid', [{ id: 'p9', amount: '250.000000', paid_on: '2026-11-02', method: 'cash', note: null, snapshot_number: 1, created_by: null, created_at: null, cancelled_at: null, cancelled_by: null, cancel_reason: null }]) }
const tot = (paid: string) => ({ due: '1000.000000', paid, remaining: '1000.000000', overpaid: '0.000000', by_method: { cash: paid, bank_transfer: '0.000000' } })
const summary = (paid: string) => ({
  month: '2026-11',
  periods: [
    { group: 'office', period_start: '2026-11-01', period_end: '2026-11-30', lines: [real('a1', 'Office-One', pay(paid, '1000.000000', 'unpaid'))], totals: { salary: '1000.000000', net: '1000.000000' }, payroll: st('approved', 7), payout: tot(paid) },
    { group: 'engineer', period_start: '2026-10-26', period_end: '2026-11-25', lines: [real('b1', 'Eng-One', pay('0.000000', '1000.000000', 'unpaid'))], totals: { salary: '1000.000000', net: '1000.000000' }, payroll: st('closed', 2), payout: tot('0.000000') },
    { group: 'permanent_worker', period_start: '2026-10-26', period_end: '2026-11-25', lines: [gone], totals: { net: '0.000000' }, payroll: st('open', null), payout: tot('250.000000') },
  ],
  totals: { net: '2000.000000', paid },
})
const SUMMARY = '/api/v1/payroll/summary?month=2026-11'
const setup = (perms: string[]) => {
  let paid = '0.000000'
  const posts: { url: string; body: Record<string, unknown> }[] = []
  mockFetch({
    'GET /api/v1/attendance/period': () => json(200, { data: { group: 'office', start: '2026-11-01', end: '2026-11-30', prev_start: null, next_start: null, is_locked: true, lock: null, missing: 0 } }),
    'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }),
    'GET /api/v1/payroll/summary': () => json(200, { data: summary(paid) }),
    'POST /api/v1/payroll/office/2026-11-01/payments': (url: string, init?: RequestInit) => {
      posts.push({ url, body: JSON.parse(String(init!.body)) })
      paid = '1000.000000'
      return json(200, { data: { payroll: st('approved', 7) } })
    },
  })
  renderWithAuth(<PayrollPage />, perms, { path: '/payroll?group=all&month=2026-11' })
  return { posts, summaryCalls: () => vi.mocked(fetch).mock.calls.filter(([u]) => String(u) === SUMMARY).length }
}
const card = (id: string) => within(screen.getByTestId(id))
const PAY = ['payroll.view.all', 'attendance.view.all', 'payroll.pay']

test('the pay button shows only on an approved period and only with payroll.pay', async () => {
  setup(PAY)
  await screen.findByTestId('payroll-all-office-2026-11-01')
  expect(card('payroll-all-office-2026-11-01').getByRole('button', { name: 'صرف' })).toBeInTheDocument()
  expect(card('payroll-all-engineer-2026-10-26').queryByRole('button', { name: 'صرف' })).toBeNull()
  expect(card('payroll-all-engineer-2026-10-26').queryByText('المتبقي')).toBeNull()
})

test('no pay button without payroll.pay', async () => {
  setup(['payroll.view.all', 'attendance.view.all'])
  await screen.findByTestId('payroll-all-office-2026-11-01')
  expect(card('payroll-all-office-2026-11-01').queryByRole('button', { name: 'صرف' })).toBeNull()
})

test('paying posts to the row\'s own period path and version, then the summary refetches and the figures change', async () => {
  const s = setup(PAY)
  const office = await screen.findByTestId('payroll-all-office-2026-11-01')
  expect(screen.getByTestId('payroll-grand-total')).toHaveTextContent('0.00')
  const before = s.summaryCalls()
  await user.click(within(office).getByRole('button', { name: 'صرف' }))
  const dlg = await screen.findByRole('dialog')
  expect(within(dlg).getByLabelText('المبلغ')).toHaveValue('1000.00')
  await user.click(within(dlg).getByRole('button', { name: 'صرف' }))
  await waitFor(() => expect(s.posts).toHaveLength(1))
  expect(s.posts[0].url).toBe('/api/v1/payroll/office/2026-11-01/payments')
  expect(s.posts[0].body).toMatchObject({ version: 7, employee_id: 'a1', amount: '1000.00' })
  await waitFor(() => expect(s.summaryCalls()).toBeGreaterThan(before))
  await waitFor(() => expect(screen.getByTestId('payroll-grand-total')).toHaveTextContent('1,000.00'))
  expect(within(screen.getByTestId('payroll-all-office-2026-11-01')).getAllByText('1,000.00').length).toBeGreaterThan(1)
})

test('a not_in_sheet line shows in its period, which then is not empty, and an unapproved period holding payments shows the paid column', async () => {
  setup(PAY)
  const t = await screen.findByTestId('payroll-all-permanent_worker-2026-10-26')
  expect(within(t).getByText('Gone-Employee')).toBeInTheDocument()
  expect(within(t).getByText('ليس في الكشف')).toBeInTheDocument()
  expect(within(t).getAllByText('250.00')).toHaveLength(2) // the row and the totals
  expect(within(t).queryByRole('button', { name: 'صرف' })).toBeNull()
  expect(within(t).getAllByRole('columnheader').map((h) => h.textContent)).toContain('المصروف')
})
