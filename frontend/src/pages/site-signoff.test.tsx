import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { UnsignedWarning } from './payroll-close'
import { SiteSignoffPage } from './site-signoff'

afterEach(async () => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  await i18n.changeLanguage('ar')
})

const person = (id: string, name: string, code: number) => ({ id, code, name_ar: name, name_en: name })
const period = (rows: unknown[], extra = {}) => ({ group: 'day_laborer', start: '2026-10-16', end: '2026-10-31', prev_start: '2026-10-01', next_start: null, can_sign: true, rows, ...extra })
const rows = [
  { employee: person('l1', 'Laborer-1', 11), missing: 0, open: 0, signoff: null },
  { employee: person('l2', 'Laborer-2', 12), missing: 2, open: 1, signoff: null },
  { employee: person('l3', 'Laborer-3', 13), missing: 0, open: 0, signoff: { by: { id: 'm', name: 'Manager-1' }, at: '2026-10-31T08:00:00Z' } },
  { employee: person('l4', 'Laborer-4', 14), missing: 0, open: 0, signoff: null },
]
const sent = (f: ReturnType<typeof vi.fn>) => JSON.parse((f.mock.calls[0] as [string, RequestInit])[1].body as string)

test('only complete, unsigned people can be chosen; «توقيع الكل» sends them all', async () => {
  const user = userEvent.setup()
  const post = vi.fn(() => json(200, { data: { signed: 2, ...period(rows) } }))
  mockFetch({ 'GET /api/v1/attendance/sign-off': () => json(200, { data: period(rows) }), 'POST /api/v1/attendance/sign-off': post })
  renderWithAuth(<SiteSignoffPage />, ['attendance.record.own'])

  expect(await screen.findByRole('table', { name: 'توقيع حضور الفترة' })).toBeInTheDocument()
  expect(screen.getByRole('checkbox', { name: 'اختيار Laborer-1' })).toBeInTheDocument()
  expect(screen.queryByRole('checkbox', { name: 'اختيار Laborer-2' })).not.toBeInTheDocument()   // incomplete days
  expect(screen.queryByRole('checkbox', { name: 'اختيار Laborer-3' })).not.toBeInTheDocument()   // already signed
  expect(screen.getByText('أيام غير مسجلة: 2 · حضور بلا انصراف: 1')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: /توقيع المختار/ })).toBeDisabled()

  await user.click(screen.getByRole('button', { name: 'توقيع الكل (2)' }))
  expect(sent(post)).toEqual({ group: 'day_laborer', period_start: '2026-10-16', employee_ids: ['l1', 'l4'] })
})

test('before the last day nobody can be signed', async () => {
  mockFetch({ 'GET /api/v1/attendance/sign-off': () => json(200, { data: period(rows, { can_sign: false }) }) })
  renderWithAuth(<SiteSignoffPage />, ['attendance.record.own'])
  expect(await screen.findByText(/يبدأ التوقيع من آخر يوم في الفترة/)).toBeInTheDocument()
  expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
  expect(screen.queryByRole('button', { name: /توقيع الكل/ })).not.toBeInTheDocument()
})

test('each group button is named once, by its label alone', async () => {
  mockFetch({ 'GET /api/v1/attendance/sign-off': () => json(200, { data: period(rows) }) })
  renderWithAuth(<SiteSignoffPage />, ['attendance.record.own'])
  await screen.findByRole('table', { name: 'توقيع حضور الفترة' })
  const group = screen.getByRole('button', { pressed: true })
  expect(group).toHaveAccessibleName(group.getAttribute('title')!)
})

test('payroll warns HR of the unsigned, with whoever signs for each, and only HR sees it', () => {
  const unsigned = [{ employee: person('l2', 'Laborer-2', 12), manager: { id: 'm', name: 'Manager-1' } }, { employee: person('l9', 'Laborer-9', 19), manager: null }]
  const { unmount } = renderWithAuth(<UnsignedWarning unsigned={unsigned} />, ['payroll.close.all'])
  expect(screen.getByText('لم يوقّع مدير الموقع حضور هؤلاء (2)')).toBeInTheDocument()
  expect(screen.getByText('Manager-1')).toBeInTheDocument()
  expect(screen.getByText(/لا يتبع مدير موقع/)).toBeInTheDocument()
  unmount()
  renderWithAuth(<UnsignedWarning unsigned={unsigned} />, ['payroll.view.all'])
  expect(screen.queryByTestId('payroll-unsigned')).not.toBeInTheDocument()
})
