import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { RemindersPage } from './reminders'

afterEach(() => vi.unstubAllGlobals())

const user = userEvent.setup()
const API = 'GET /api/v1/reminders'
const ahmed = { id: 'e1', code: 1042, name_ar: 'أحمد علي', name_en: 'Ahmed Ali' }
const mona = { id: 'e2', code: 1043, name_ar: 'منى حسن', name_en: null }
const row = (over: object) => ({ type: 'contract_end', event_date: '2026-06-20', reminder_date: '2026-05-21', days_left: 19, document_id: null, kind: null, employee: ahmed, ...over })
const due = [
  row({ type: 'probation_end', event_date: '2026-06-08', reminder_date: '2026-05-25', days_left: 7, employee: mona }),
  row({}),
]
const overdue = [row({ type: 'document_expiry', event_date: '2026-04-01', reminder_date: '2026-03-02', days_left: -61, document_id: 'd1', kind: 'national_id_copy' })]
const answer = (data: object) => () => json(200, { data })
const render = () => renderWithAuth(<Routes><Route path="reminders" element={<RemindersPage />} /></Routes>, ['reminder.view.all'], { path: '/reminders' })

test('due and overdue rows show the employee, the type, the date and the days left', async () => {
  mockFetch({ [API]: answer({ due, overdue }) })
  render()
  const dueTable = await screen.findByRole('table', { name: 'قادمة' })
  const [, probation, contract] = within(dueTable).getAllByRole('row')
  expect(probation).toHaveTextContent('منى حسن')
  expect(probation).toHaveTextContent('نهاية فترة الاختبار')
  expect(probation).toHaveTextContent('2026-06-08')
  expect(probation).toHaveTextContent('بعد 7 أيام')
  expect(contract).toHaveTextContent('نهاية العقد')
  expect(contract).toHaveTextContent('بعد 19 يومًا')

  const late = within(screen.getByRole('table', { name: 'متأخرة' })).getAllByRole('row')[1]!
  expect(late).toHaveTextContent('انتهاء مستند: صورة بطاقة الرقم القومي')
  expect(late).toHaveTextContent('منذ 61 يومًا')
})

test('a row opens the employee, and a document the employee’s Documents tab', async () => {
  mockFetch({ [API]: answer({ due, overdue }) })
  render()
  expect(await screen.findByRole('link', { name: 'منى حسن' })).toHaveAttribute('href', '/employees/e2')
  const [docLink] = within(screen.getByRole('table', { name: 'متأخرة' })).getAllByRole('link')
  expect(docLink).toHaveAttribute('href', '/employees/e1?tab=documents')
})

test('the type filter narrows both sections', async () => {
  mockFetch({ [API]: answer({ due, overdue }) })
  render()
  await screen.findByRole('table', { name: 'قادمة' })
  await user.selectOptions(screen.getByRole('combobox', { name: 'النوع' }), 'contract_end')
  expect(within(screen.getByRole('table', { name: 'قادمة' })).getAllByRole('row')).toHaveLength(2)
  expect(screen.queryByRole('table', { name: 'متأخرة' })).not.toBeInTheDocument()
  expect(screen.getByText('لا توجد تواريخ متأخرة')).toBeInTheDocument()
})

test('nothing due or overdue shows both empty states', async () => {
  mockFetch({ [API]: answer({ due: [], overdue: [] }) })
  render()
  expect(await screen.findByText('لا توجد تواريخ قادمة')).toBeInTheDocument()
  expect(screen.getByText('لا توجد تواريخ متأخرة')).toBeInTheDocument()
})

test('a load failure is shown', async () => {
  mockFetch({ [API]: () => json(500, { error: { code: 'server_error', message: 'تعذّر التحميل' } }) })
  render()
  expect(await screen.findAllByText('تعذّر التحميل')).not.toHaveLength(0)
})

test('the day itself reads as today', async () => {
  mockFetch({ [API]: answer({ due: [row({ days_left: 0, event_date: '2026-06-01' })], overdue: [] }) })
  render()
  expect(await screen.findByText('اليوم')).toBeInTheDocument()
})
