import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import i18n from '@/i18n'
import { Offboarding, serviceLength } from './employee-offboarding'

afterEach(() => vi.unstubAllGlobals())

const emp = { id: 'e1', name_ar: 'هدى مثال', termination_date: null }
const PATH = 'GET /api/v1/employees/e1/offboarding'
const CASE = { id: 'o1', kind: 'resignation', submitted_on: '2026-10-01', last_day: '2026-10-13', reason: null, eos_amount: null, eos_note: null, cleared_on: null, version: 1 }
const summary = (held: number) => ({
  custody_held: Array.from({ length: held }, (_, i) => (i === 1 ? { id: 'c1', description: 'خط فودافون' } : { id: `c${i}`, description: `لابتوب ${i}` })), open_items: [], hire_date: '2025-05-01',
  service: { years: 1, months: 5, days: 13 }, last_wage: '11000.000000', eos_suggested: '5500.00',
})

test('HR opens a case with the reason and the two dates', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: CASE }))
  mockFetch({ [PATH]: () => json(200, { data: { case: null, summary: null } }), 'POST /api/v1/employees/e1/offboarding': post })
  renderWithAuth(<Offboarding emp={emp} />, ['offboarding.view.all', 'offboarding.manage.all'])

  expect(await screen.findByText('لم يُفتح ملف إنهاء خدمة لهذا الموظف')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'فتح ملف إنهاء خدمة' }))
  const dialog = await screen.findByRole('dialog', { name: 'فتح ملف إنهاء خدمة' })
  await user.type(within(dialog).getByRole('textbox', { name: 'ملاحظات' }), 'ظروف عائلية')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ kind: 'resignation', reason: 'ظروف عائلية' })
})

test('the clearance stays closed while custody is held, and the bonus suggestion shows', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { case: CASE, summary: summary(1) } }) })
  renderWithAuth(<Offboarding emp={emp} />, ['offboarding.view.all', 'offboarding.manage.all', 'hr_forms.view.all'])
  expect(await screen.findByText('عهدة لم تُسلَّم')).toBeInTheDocument()
  expect(screen.getByText('5,500.00')).toBeInTheDocument()
  expect(screen.getByText(/سنة واحدة و5 أشهر و13 يومًا/)).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إخلاء الطرف' })).toBeNull()
  expect(screen.getByRole('button', { name: 'استقالة' })).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'شهادة إخلاء طرف' })).toBeNull()
})

test('the summary lists the custody still held', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { case: CASE, summary: summary(2) } }) })
  renderWithAuth(<Offboarding emp={emp} />, ['offboarding.view.all', 'offboarding.manage.all'])
  expect(await screen.findByText('لابتوب 0، خط فودافون')).toBeInTheDocument()
})

test('once everything is back HR clears, and the CEO only reads', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { case: CASE, summary: summary(0) } }) })
  const { unmount } = renderWithAuth(<Offboarding emp={emp} />, ['offboarding.view.all', 'offboarding.manage.all'])
  expect(await screen.findByRole('button', { name: 'إخلاء الطرف' })).toBeInTheDocument()
  unmount()
  renderWithAuth(<Offboarding emp={emp} />, ['offboarding.view.all'])
  expect(await screen.findByText('كل العهد مستلمة')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إخلاء الطرف' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'تعديل' })).toBeNull()
})

test('the service length names only the parts that are not zero, in their Arabic number forms', () => {
  const t = i18n.getFixedT('ar')
  expect(serviceLength(t, { years: 1, months: 0, days: 0 })).toBe('سنة واحدة')
  expect(serviceLength(t, { years: 2, months: 2, days: 2 })).toBe('سنتان وشهران ويومان')
  expect(serviceLength(t, { years: 3, months: 11, days: 1 })).toBe('3 سنوات و11 شهرًا ويوم واحد')
  expect(serviceLength(t, { years: 0, months: 0, days: 0 })).toBe('أقل من يوم')
})
