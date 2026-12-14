import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import type { Draft, SiteDayRow } from '@/lib/site-day'
import { PersonRow } from '@/pages/site-day-row'
import { json, mockFetch, renderWithAuth } from '@/test-utils'

afterEach(() => vi.unstubAllGlobals())

const row = (late: NonNullable<SiteDayRow['requests']>['late']): SiteDayRow => ({
  employee: { id: 'w1', code: 1043, name_ar: 'عامل موقع', name_en: 'Site worker', type: 'permanent_worker' },
  section: 'workers',
  shift: { start: '09:00', end: '16:00' },
  day: { state: 'stored', version: 1, site_id: 's1', leave_code: null, in_time: '10:40', out_time: '16:00', note: null },
  requests: { overtime: null, advance: null, late },
  can_edit: true,
  why_not: null,
  departure_only: false,
  open_date: null,
  open_site_id: null,
})
const stored: Draft = { site_id: 's1', in_time: '10:40', out_time: '16:00' }

function render(r: SiteDayRow, onChanged = () => {}) {
  renderWithAuth(
    <ul>
      <PersonRow r={r} draft={stored} siteId="s1" date="2026-11-10" leave={{}} sites={[]} set={() => {}} removable={false} onRemoved={() => {}} onChanged={onChanged} locked={false} onOpenDay={() => {}} nightWindow={240} />
    </ul>,
    ['attendance.record.own'],
  )
}

test('the site manager asks for a late permission: the window from the shift start, a reason, the site and the day', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'l1', status: 'pending' } }))
  mockFetch({ 'POST /api/v1/attendance/late-permissions': post })
  const changed = vi.fn()
  render(row(null), changed)

  await user.click(screen.getByRole('button', { name: 'إذن تأخير لـ عامل موقع' }))
  const dialog = await screen.findByRole('dialog', { name: 'إذن تأخير' })
  const send = within(dialog).getByRole('button', { name: 'إرسال' })
  expect(send).toBeDisabled()   // no end yet
  await user.type(within(dialog).getByRole('textbox', { name: 'إلى الساعة' }), '10:30')
  expect(send).toBeDisabled()   // 10:30 waits for AM/PM
  await user.click(within(within(dialog).getByRole('group', { name: 'صباحًا أو مساءً: إلى الساعة' })).getByRole('button', { name: 'صباحًا' }))
  await user.type(within(dialog).getByRole('textbox', { name: 'السبب' }), 'زحمة')
  await user.click(send)

  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ employee_id: 'w1', date: '2026-11-10', from: '09:00', to: '10:30', reason: 'زحمة', site_id: 's1' })
  await vi.waitFor(() => expect(changed).toHaveBeenCalled())
})

test('a pending permission shows its window and can be withdrawn; no second one is offered', async () => {
  const user = userEvent.setup()
  const del = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { id: 'l1' } }))
  mockFetch({ 'DELETE /api/v1/attendance/late-permissions/l1': del })
  render(row({ id: 'l1', status: 'pending', minutes: 90, amount: null, in_time: '09:00:00', out_time: '10:30:00', version: 1 }))

  expect(screen.getByText(/إذن تأخير ·/)).toHaveTextContent('إذن تأخير · 09:00–10:30 · قيد المراجعة')
  expect(screen.queryByRole('button', { name: 'إذن تأخير لـ عامل موقع' })).toBeNull()
  await user.click(screen.getByRole('button', { name: 'سحب الإذن' }))
  await vi.waitFor(() => expect(del).toHaveBeenCalled())
  expect(JSON.parse(String(del.mock.calls[0]?.[1]?.body))).toEqual({ version: 1 })
})

test('a refused permission may be asked again; an approved one cannot be withdrawn by the site manager', () => {
  render(row({ id: 'l1', status: 'refused', minutes: 90, amount: null, in_time: '09:00:00', out_time: '10:30:00', version: 2 }))
  expect(screen.getByRole('button', { name: 'إذن تأخير لـ عامل موقع' })).toBeInTheDocument()
})

test('an approved permission: no withdraw, no new ask', () => {
  render(row({ id: 'l1', status: 'approved', minutes: 90, amount: null, in_time: '09:00:00', out_time: '10:30:00', version: 2 }))
  expect(screen.queryByRole('button', { name: 'سحب الإذن' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'إذن تأخير لـ عامل موقع' })).toBeNull()
})

const withEarly = (early: NonNullable<SiteDayRow['requests']>['early']): SiteDayRow => ({ ...row(null), requests: { overtime: null, advance: null, late: null, early } })

test('the site manager asks for an early-leave permission: from the departure to the shift end, on its own path', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'e1', status: 'pending' } }))
  mockFetch({ 'POST /api/v1/attendance/early-leave-permissions': post })
  renderWithAuth(
    <ul>
      <PersonRow r={withEarly(null)} draft={{ ...stored, out_time: '14:30' }} siteId="s1" date="2026-11-10" leave={{}} sites={[]} set={() => {}} removable={false} onRemoved={() => {}} onChanged={() => {}} locked={false} onOpenDay={() => {}} nightWindow={240} />
    </ul>,
    ['attendance.record.own'],
  )

  await user.click(screen.getByRole('button', { name: 'إذن انصراف لـ عامل موقع' }))
  const dialog = await screen.findByRole('dialog', { name: 'إذن انصراف' })
  await user.click(within(dialog).getByRole('button', { name: 'إرسال' }))

  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ employee_id: 'w1', date: '2026-11-10', from: '14:30', to: '16:00', reason: null, site_id: 's1' })
})

test('a pending early-leave permission shows beside the late one and is withdrawn on its own path', async () => {
  const user = userEvent.setup()
  const del = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { id: 'e1' } }))
  mockFetch({ 'DELETE /api/v1/attendance/early-leave-permissions/e1': del })
  render(withEarly({ id: 'e1', status: 'pending', minutes: 90, amount: null, in_time: '14:30:00', out_time: '16:00:00', version: 1 }))

  expect(screen.getByText(/إذن انصراف ·/)).toHaveTextContent('إذن انصراف · 14:30–16:00 · قيد المراجعة')
  expect(screen.getByRole('button', { name: 'إذن تأخير لـ عامل موقع' })).toBeInTheDocument()   // the other kind is still offered
  expect(screen.queryByRole('button', { name: 'إذن انصراف لـ عامل موقع' })).toBeNull()
  await user.click(screen.getByRole('button', { name: 'سحب الإذن' }))
  await vi.waitFor(() => expect(del).toHaveBeenCalled())
})

test('the early-leave dialog offers the employee signature, optional; the late one does not', async () => {
  const user = userEvent.setup()
  render(withEarly(null))

  await user.click(screen.getByRole('button', { name: 'إذن انصراف لـ عامل موقع' }))
  const early = await screen.findByRole('dialog', { name: 'إذن انصراف' })
  expect(within(early).getByRole('img', { name: 'توقيع الموظف (اختياري)' })).toBeInTheDocument()
  await user.click(within(early).getByRole('button', { name: 'رجوع' }))

  await user.click(screen.getByRole('button', { name: 'إذن تأخير لـ عامل موقع' }))
  const late = await screen.findByRole('dialog', { name: 'إذن تأخير' })
  expect(within(late).queryByRole('img', { name: 'توقيع الموظف (اختياري)' })).toBeNull()
})

test('an unsigned early-leave permission offers «إضافة توقيع»; a signed or refused one does not', () => {
  const early = { id: 'e1', status: 'pending' as const, minutes: 90, amount: null, in_time: '14:30:00', out_time: '16:00:00', version: 1 }
  const { unmount } = renderWithAuth(<ul><PersonRow r={withEarly(early)} draft={stored} siteId="s1" date="2026-11-10" leave={{}} sites={[]} set={() => {}} removable={false} onRemoved={() => {}} onChanged={() => {}} locked={false} onOpenDay={() => {}} nightWindow={240} /></ul>, ['attendance.record.own'])
  expect(screen.getByRole('button', { name: 'إضافة توقيع' })).toBeInTheDocument()
  unmount()
  render(withEarly({ ...early, employee_signed: true }))
  expect(screen.queryByRole('button', { name: 'إضافة توقيع' })).toBeNull()
  expect(screen.getByText(/إذن انصراف ·/)).toHaveTextContent('· موقّع')
})

test('an early-leave permission prints both papers, «نموذج إذن الانصراف» and «طلب انصراف باكراً»; a late one only its own', () => {
  const early = { id: 'e1', status: 'pending' as const, minutes: 90, amount: null, in_time: '14:30:00', out_time: '16:00:00', version: 1 }
  const papers = ['hr_forms.view.own', 'hr_forms.generate.own']
  const person = (r: SiteDayRow) => <ul><PersonRow r={r} draft={stored} siteId="s1" date="2026-11-10" leave={{}} sites={[]} set={() => {}} removable={false} onRemoved={() => {}} onChanged={() => {}} locked={false} onOpenDay={() => {}} nightWindow={240} /></ul>
  const { unmount } = renderWithAuth(person(withEarly(early)), ['attendance.record.own', ...papers])
  expect(screen.getByRole('button', { name: 'نموذج إذن الانصراف' })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'طلب انصراف باكراً' })).toBeInTheDocument()
  unmount()
  renderWithAuth(person(row({ ...early, id: 'l1' })), ['attendance.record.own', ...papers])
  expect(screen.queryByRole('button', { name: 'طلب انصراف باكراً' })).toBeNull()
})
