import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { SettingsPage } from './settings'

const user = userEvent.setup()
const PATH = { path: '/settings?tab=insurance' }
const types = [
  { type: 'office', insured: 10, uninsured: 2, amounts: [] },
  { type: 'engineer', insured: 6, uninsured: 0, amounts: [{ effective_from: '2026-11-26', amount: '300.000000' }] },
  { type: 'permanent_worker', insured: 4, uninsured: 1, amounts: [] },
]

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-23T10:00:00Z'))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

test('HR sees each type\'s amount and sets one from a payroll month', async () => {
  const put = vi.fn(() => json(200, { data: types }))
  mockFetch({ 'GET /api/v1/insurance-amounts': () => json(200, { data: types }), 'PUT /api/v1/insurance-amounts/office': put })
  renderWithAuth(<SettingsPage />, ['payroll.view.all', 'payroll.manage.all'], PATH)
  expect(await screen.findByRole('row', { name: /المهندسون/ })).toHaveTextContent('300.00 من مرتب ديسمبر 2026')
  const office = screen.getByRole('row', { name: /الموظفون المثبتون/ })
  expect(office).toHaveTextContent('لم يُحدد بعد')
  expect(office).toHaveTextContent('بدون رقم تأميني: 2')
  await user.click(within(office).getByRole('button', { name: 'تحديد المبلغ' }))
  const from = screen.getByLabelText('ابتداءً من مرتب شهر')
  expect(from).toHaveValue('2026-11-26') // no month before December 2026
  expect(within(from).getAllByRole('option')[0]).toHaveTextContent('ديسمبر 2026')
  await user.type(screen.getByLabelText('المبلغ الشهري'), '250')
  await user.selectOptions(from, 'يناير 2027')
  await user.click(screen.getByRole('button', { name: 'حفظ' }))
  await waitFor(() => expect(put).toHaveBeenCalledTimes(1))
  expect(JSON.parse((put.mock.calls[0] as unknown as [string, RequestInit])[1].body as string)).toEqual({ amount: '250', effective_from: '2026-12-26' })
})

test('a reader without payroll.manage sees the amounts only', async () => {
  mockFetch({ 'GET /api/v1/insurance-amounts': () => json(200, { data: types }) })
  renderWithAuth(<SettingsPage />, ['payroll.view.all'], PATH)
  await screen.findByRole('row', { name: /المهندسون/ })
  expect(screen.queryByRole('button', { name: 'تحديد المبلغ' })).toBeNull()
})
