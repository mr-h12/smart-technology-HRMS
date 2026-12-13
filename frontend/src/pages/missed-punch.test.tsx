import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { AttendancePage } from './attendance'
import { type MissedList, MissedPunchTab } from './missed-punch'

const user = userEvent.setup()
afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  return i18n.changeLanguage('ar')
})

const HR = ['attendance.view.all', 'attendance.edit.all']
const DATE = '2026-10-04'
const emp = (n: number) => ({ id: `0193a000-0000-7000-8000-00000000010${n}`, code: n, name_ar: `Office-${n}`, name_en: `Office-${n}` })
const list: MissedList = {
  date: DATE, is_off_day: false, period: { start: '2026-10-01', end: '2026-10-31', is_locked: false }, deductions: { none: '0.5', half: '0.25' },
  rows: [
    { employee: emp(1), kind: 'none', in_time: null, out_time: null, shift: { start: '09:00', end: '17:00' }, day_version: null, decision: null },
    { employee: emp(2), kind: 'half', in_time: '10:05', out_time: null, shift: { start: '09:00', end: '17:00' }, day_version: 1, decision: null },
    { employee: emp(3), kind: 'half', in_time: null, out_time: '17:10', shift: { start: '09:00', end: '17:00' }, day_version: 3, decision: { choice: 'forgot', note: null, deduction_days: '0.250000' } },
  ],
}
const sent = (f: ReturnType<typeof vi.fn>) => JSON.parse((f.mock.calls[0] as [string, RequestInit])[1].body as string)

function routes(data: MissedList = list, post?: ReturnType<typeof vi.fn>) {
  mockFetch({
    'GET /api/v1/attendance/missed-punches': () => json(200, { data }),
    ...(post && { 'POST /api/v1/attendance/missed-punches': post as unknown as () => Response }),
  })
}

test('HR sees no punch and half punch rows with the punch, the deduction setting and the current choice', async () => {
  routes()
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  const table = await screen.findByRole('table', { name: `من لم يبصم يوم ${DATE}` })
  expect(within(table).getAllByText('لم يبصم')).toHaveLength(1)
  expect(within(table).getAllByText('نصف بصمة')).toHaveLength(2)
  expect(within(table).getByText('حضور 10:05 بلا انصراف')).toBeInTheDocument()
  expect(within(table).getByText('انصراف 17:10 بلا حضور')).toBeInTheDocument()
  expect(screen.getByText('نسي البصمة يخصم 0.5 يوم لمن لم يبصم و0.25 يوم لنصف البصمة (من الإعدادات).')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'نسي البصمة: Office-3' })).toHaveAttribute('aria-pressed', 'true')
  expect(screen.getByRole('button', { name: 'غياب: Office-3' })).toHaveAttribute('aria-pressed', 'false')
})

test('a row choice sends the day version HR saw and the typed note', async () => {
  const post = vi.fn(() => json(200, { data: list }))
  routes(list, post)
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  await user.type(await screen.findByRole('textbox', { name: 'ملاحظة Office-2' }), 'Client visit')
  await user.click(screen.getByRole('button', { name: 'مأمورية: Office-2' }))
  expect(sent(post)).toEqual({ date: DATE, rows: [{ employee_id: emp(2).id, choice: 'mission', note: 'Client visit', version: 1 }] })
  expect(screen.queryByRole('alert')).not.toBeInTheDocument()
})

test('the ticked rows take one choice in bulk', async () => {
  const post = vi.fn(() => json(200, { data: list }))
  routes(list, post)
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  const bulk = await screen.findByRole('button', { name: 'غياب' })
  expect(bulk).toBeDisabled()
  await user.click(screen.getByRole('checkbox', { name: 'اختيار Office-1' }))
  await user.click(screen.getByRole('checkbox', { name: 'اختيار Office-2' }))
  expect(screen.getByText('للمختارين (2):')).toBeInTheDocument()
  await user.click(bulk)
  expect(sent(post).rows).toEqual([
    { employee_id: emp(1).id, choice: 'absent', note: null, version: null },
    { employee_id: emp(2).id, choice: 'absent', note: null, version: 1 },
  ])
})

test('a stale row shows the conflict and keeps the list', async () => {
  const post = vi.fn(() => json(409, { error: { code: 'concurrency_conflict', message: 'stale', details: [] } }))
  routes(list, post)
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  await user.click(await screen.findByRole('button', { name: 'غياب: Office-1' }))
  expect(await screen.findByRole('alert')).toBeInTheDocument()
  expect(screen.getByRole('table')).toBeInTheDocument()
})

test.each([
  [{ ...list, is_off_day: true, rows: [] }, 'هذا اليوم راحة أسبوعية أو عطلة رسمية، فلا توجد قائمة.'],
  [{ ...list, period: { ...list.period, is_locked: true }, rows: [] }, 'الشهر مقفل، فلا يمكن تغيير اختيارات هذا اليوم.'],
  [{ ...list, rows: [] }, 'لا أحد في القائمة: الكل بصم أو سُجّل يومه.'],
])('an off day, a locked month and an empty list each say so', async (data, text) => {
  routes(data)
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  expect(await screen.findByText(text)).toBeInTheDocument()
  expect(screen.queryByRole('table')).not.toBeInTheDocument()
})

test('view only (the CEO) reads the choices and cannot change them', async () => {
  routes()
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, ['attendance.view.all'])
  await screen.findByRole('table')
  expect(screen.queryByRole('button', { name: /غياب/ })).not.toBeInTheDocument()
  expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
  expect(screen.getByText('نسي البصمة (خصم 0.25 يوم)')).toBeInTheDocument()
  expect(screen.getAllByText('لم يُحدد')).toHaveLength(2)
})

test('the English page reads left to right with the same choices', async () => {
  await i18n.changeLanguage('en')
  routes()
  renderWithAuth(<MissedPunchTab date={DATE} onDate={() => {}} />, HR)
  expect(await screen.findByRole('button', { name: 'Forgot to punch: Office-3' })).toHaveTextContent('Forgot to punch (0.25 day deducted)')
  expect(screen.getByText('In 10:05, no out')).toBeInTheDocument()
})

test('the attendance page offers the tab to all scope only, never to a site manager', async () => {
  mockFetch({
    'GET /api/v1/attendance/missed-punches': () => json(200, { data: list }),
    'GET /api/v1/attendance/period': () => json(200, { data: { group: 'engineer', start: '2026-09-26', end: '2026-10-25', prev_start: '2026-08-26', next_start: null, is_locked: false, lock: null, missing: 0 } }),
    'GET /api/v1/attendance/sheet': () => new Promise<Response>(() => {}) as unknown as Response, // the sheet is not under test
    'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }),
  })
  const { unmount } = renderWithAuth(<AttendancePage />, HR, { path: `/attendance?tab=missed&date=${DATE}` })
  expect(await screen.findByRole('tab', { name: 'لم يبصم', selected: true })).toBeInTheDocument()
  expect(await screen.findByRole('table', { name: `من لم يبصم يوم ${DATE}` })).toBeInTheDocument()
  unmount()

  renderWithAuth(<AttendancePage />, ['attendance.view.own', 'attendance.record.own'], { path: `/attendance?tab=missed&date=${DATE}` })
  expect(await screen.findByRole('tab', { name: /كشف اليوم/, selected: true })).toBeInTheDocument()
  expect(screen.queryByRole('tab', { name: 'لم يبصم' })).not.toBeInTheDocument()
})
