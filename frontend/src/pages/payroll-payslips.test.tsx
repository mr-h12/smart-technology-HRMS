import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import type { PdfExport } from '@/components/PdfPanel'
import type { PayslipList } from '@/lib/payslips'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { PayrollPage } from './payroll'
import { PayslipActions, PayslipRowAction } from './payroll-payslips'
import type { PayrollStatus } from './payroll-close'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() }, Toaster: () => null }))
import { toast } from 'sonner'

const BASE = '/api/v1/payroll/engineer/2026-09-26'
const PATH = '/payroll/engineer/2026-09-26'
const GEN = ['payroll.view.all', 'hr_forms.view.all', 'hr_forms.generate.all']
const status = (state: PayrollStatus['state'] = 'approved'): PayrollStatus => ({ state, version: 3, number: 1, closed_by: null, closed_at: null, decided_by: null, decided_at: null, decision_reason: null, history: [] })
const slip = (over: Partial<PdfExport> = {}): PdfExport => ({
  id: 'p1', type: 'payslip', serial_number: 7, stage: 'unsigned', status: 'ready', employee_id: 'e1', created_at: '2026-10-27T10:00:00Z',
  file_name: 'payslip-7.pdf', actions: ['download'], employee: { id: 'e1', code: 1, name_ar: 'Alpha', name_en: null }, ...over,
})
const list = (rows: PdfExport[] = [], bundle: PayslipList['bundle'] = { status: 'none', rows: 0 }) => ({ data: { rows, bundle } })
const sheet = { data: { lines: [{ employee: { id: 'e1', code: 1, name_ar: 'Alpha', name_en: null } }, { employee: { id: 'e2', code: 2, name_ar: 'Beta', name_en: null } }] } }
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
const sent = (fn: { mock: { calls: unknown[][] } }, n = 0) => JSON.parse((fn.mock.calls[n] as [string, RequestInit])[1].body as string)

// enabled once the list has answered (the trigger swaps to the confirm dialog's when a row exists)
const issueBtn = async () => {
  await waitFor(() => expect(screen.getByRole('button', { name: 'إصدار المفردات' })).toBeEnabled())
  return screen.getByRole('button', { name: 'إصدار المفردات' })
}
const show = (perms = GEN, group = 'engineer', state: PayrollStatus['state'] = 'approved') =>
  renderWithAuth(<PayslipActions group={group} start="2026-09-26" path={PATH} payroll={status(state)} />, perms)

beforeEach(() => vi.mocked(toast.error).mockClear())
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

test.each([
  ['open', GEN, 'engineer', 'open'],
  ['closed', GEN, 'engineer', 'closed'],
  ['a CEO without generate', ['payroll.view.all', 'hr_forms.view.all'], 'engineer', 'approved'],
  ['a manager', ['attendance.view'], 'engineer', 'approved'],
] as const)('the group actions are hidden for %s', async (_n, perms, group, state) => {
  const get = vi.fn(() => json(200, list()))
  mockFetch({ [`GET ${BASE}/payslips`]: get, [`GET ${BASE}`]: () => json(200, sheet) })
  show([...perms], group, state)
  await act(async () => { await new Promise((r) => setTimeout(r, 20)) })
  expect(screen.queryByRole('button', { name: 'إصدار المفردات' })).toBeNull()
  expect(get).not.toHaveBeenCalled()
})

test('the group actions show for an approved monthly group and a caller with the permissions', async () => {
  mockFetch({ [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet) })
  show()
  expect(await screen.findByRole('button', { name: 'إصدار المفردات' })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'تحميل الكل' })).toBeInTheDocument()
})

test('the group actions show for an approved day laborer half month too (owner, 2026-12-18)', async () => {
  const DL = '/api/v1/payroll/day_laborer/2026-10-01'
  mockFetch({ [`GET ${DL}/payslips`]: () => json(200, list()), [`GET ${DL}`]: () => json(200, sheet) })
  renderWithAuth(<PayslipActions group="day_laborer" start="2026-10-01" path="/payroll/day_laborer/2026-10-01" payroll={status()} />, GEN)
  expect(await screen.findByRole('button', { name: 'إصدار المفردات' })).toBeInTheDocument()
})

test('issue posts the version and a stable key, and a retry after a failure replays the same key', async () => {
  const user = userEvent.setup()
  let n = 0
  const post = vi.fn(() => (n++ === 0 ? json(500, { error: { code: 'server_error', message: 'تعذر' } }) : json(202, { data: { rows: [], skipped: [] } })))
  mockFetch({ [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet), [`POST ${BASE}/payslips`]: post })
  show()
  await user.click(await issueBtn())
  await screen.findByText('تعذر')
  await user.click(screen.getByRole('button', { name: 'إصدار المفردات' }))
  await waitFor(() => expect(post).toHaveBeenCalledTimes(2))
  const [a, b] = [sent(post, 0), sent(post, 1)]
  expect(a).toEqual({ version: 3, idempotency_key: expect.stringMatching(uuid) })
  expect(b.idempotency_key).toBe(a.idempotency_key)
})

test('a stale-version 409 shows the reload toast', async () => {
  const user = userEvent.setup()
  mockFetch({
    [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet),
    [`POST ${BASE}/payslips`]: () => json(409, { error: { code: 'payroll_wrong_state', message: 'x' } }),
  })
  show()
  await user.click(await issueBtn())
  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('تغيّرت حالة هذه الفترة؛ أُعيد تحميل الكشف.'))
})

test('a second issue asks for confirmation before posting', async () => {
  const user = userEvent.setup()
  const post = vi.fn(() => json(202, { data: { rows: [], skipped: [] } }))
  mockFetch({ [`GET ${BASE}/payslips`]: () => json(200, list([slip()])), [`GET ${BASE}`]: () => json(200, sheet), [`POST ${BASE}/payslips`]: post })
  show()
  await user.click(await issueBtn())
  const dialog = await screen.findByRole('dialog')
  expect(dialog).toHaveTextContent('سيصدر رقم مسلسل جديد لكل موظف')
  expect(post).not.toHaveBeenCalled()
  await user.click(within(dialog).getByRole('button', { name: 'إصدار' }))
  await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
})

test('a bulk answer with skipped shows an alert naming each skipped employee, and none when empty', async () => {
  const user = userEvent.setup()
  const answers = [
    { rows: [], skipped: [{ employee_id: 'e2', code: 'net_overridden' }] },
    { rows: [], skipped: [] },
  ]
  const post = vi.fn(() => json(202, { data: answers.shift() }))
  mockFetch({ [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet), [`POST ${BASE}/payslips`]: post })
  show()
  await user.click(await issueBtn())
  const alert = await screen.findByTestId('payslip-skipped')
  expect(alert).toHaveTextContent('Beta')
  expect(alert).not.toHaveTextContent('Alpha')
  expect(alert).toHaveTextContent('صافي الراتب معدّل يدويًا')
  await user.click(screen.getByRole('button', { name: 'إصدار المفردات' }))
  await waitFor(() => expect(screen.queryByTestId('payslip-skipped')).toBeNull())
})

test('the skipped alert stays until dismissed', async () => {
  const user = userEvent.setup()
  mockFetch({
    [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet),
    [`POST ${BASE}/payslips`]: () => json(202, { data: { rows: [], skipped: [{ employee_id: 'e2', code: 'net_overridden' }] } }),
  })
  show()
  await user.click(await issueBtn())
  const alert = await screen.findByTestId('payslip-skipped')
  await user.click(within(alert).getByRole('button', { name: 'إغلاق' }))
  expect(screen.queryByTestId('payslip-skipped')).toBeNull()
})

test('the row action posts the employee id and shows re-issue when a row exists', async () => {
  const user = userEvent.setup()
  const post = vi.fn(() => json(202, { data: { rows: [], skipped: [] } }))
  mockFetch({ [`POST ${BASE}/payslips`]: post })
  const { unmount } = renderWithAuth(<PayslipRowAction employeeId="e2" row={undefined} path={PATH} version={3} />, GEN)
  await user.click(screen.getByRole('button', { name: 'إصدار مفردات' }))
  await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
  expect(sent(post)).toEqual({ version: 3, idempotency_key: expect.stringMatching(uuid), employee_id: 'e2' })
  unmount()
  renderWithAuth(<PayslipRowAction employeeId="e1" row={slip()} path={PATH} version={3} />, GEN)
  expect(screen.getByRole('button', { name: 'إعادة إصدار' })).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إصدار مفردات' })).toBeNull()
})

test('the row status shows pending, ready (with the download) and failed', async () => {
  const user = userEvent.setup()
  const click = vi.fn()
  vi.stubGlobal('URL', class extends URL { static createObjectURL = vi.fn(() => 'blob:pdf'); static revokeObjectURL = vi.fn() })
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(click)
  const get = vi.fn(() => new Response('%PDF-1.7'))
  mockFetch({ 'GET /api/v1/hr-form-exports/p1/download': get })
  const as = (row: PdfExport) => renderWithAuth(<PayslipRowAction employeeId="e1" row={row} path={PATH} version={3} />, GEN)
  let view = as(slip({ status: 'pending', actions: [] }))
  expect(screen.getByText('جارٍ إنشاء الملف')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'تنزيل PDF' })).toBeNull()
  view.unmount()
  view = as(slip({ status: 'failed', actions: ['retry'] }))
  expect(screen.getByText('تعذر إنشاء الملف')).toBeInTheDocument()
  view.unmount()
  as(slip())
  expect(screen.getByText('جاهز')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'تنزيل PDF' }))
  await waitFor(() => expect(get).toHaveBeenCalledTimes(1))
  expect(click).toHaveBeenCalled()
})

test('download all polls while the bundle is pending, then downloads the file', async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTimeAsync })
  vi.stubGlobal('URL', class extends URL { static createObjectURL = vi.fn(() => 'blob:pdf'); static revokeObjectURL = vi.fn() })
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
  let bundle: PayslipList['bundle'] = { status: 'none', rows: 0 }
  const get = vi.fn(() => json(200, list([slip()], bundle)))
  const file = vi.fn(() => new Response('%PDF-1.7'))
  mockFetch({
    [`GET ${BASE}/payslips`]: get, [`GET ${BASE}`]: () => json(200, sheet),
    [`POST ${BASE}/payslips/bundle`]: () => { bundle = { status: 'pending', rows: 1 }; return json(202, { data: { status: 'pending' } }) },
    [`GET ${BASE}/payslips/bundle/download`]: file,
  })
  show()
  await user.click(await screen.findByRole('button', { name: 'تحميل الكل' }))
  expect(await screen.findByText('جارٍ تجهيز الملف…')).toBeInTheDocument()
  const before = get.mock.calls.length
  await act(() => vi.advanceTimersByTimeAsync(3000))
  await waitFor(() => expect(get.mock.calls.length).toBeGreaterThan(before))
  expect(file).not.toHaveBeenCalled()
  bundle = { status: 'ready', rows: 1 }
  await act(() => vi.advanceTimersByTimeAsync(3000))
  await waitFor(() => expect(file).toHaveBeenCalledTimes(1))
  expect(click).toHaveBeenCalled()
  click.mockRestore()
})

test('download all explains a 409 payslips_not_ready and downloads nothing', async () => {
  const user = userEvent.setup()
  const file = vi.fn(() => new Response('%PDF-1.7'))
  mockFetch({
    [`GET ${BASE}/payslips`]: () => json(200, list()), [`GET ${BASE}`]: () => json(200, sheet),
    [`POST ${BASE}/payslips/bundle`]: () => json(409, { error: { code: 'payslips_not_ready', message: 'x' } }),
    [`GET ${BASE}/payslips/bundle/download`]: file,
  })
  show()
  await user.click(await screen.findByRole('button', { name: 'تحميل الكل' }))
  expect(await screen.findByText('لم تصدر المفردات لكل موظفي الكشف بعد.')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'تحميل الكل' })).toBeDisabled()
  expect(file).not.toHaveBeenCalled()
  expect(toast.error).not.toHaveBeenCalled()
})

test('download all is enabled again once a row action issues the missing payslip', async () => {
  const user = userEvent.setup()
  let rows: PdfExport[] = []
  mockFetch({
    [`GET ${BASE}/payslips`]: () => json(200, list(rows)), [`GET ${BASE}`]: () => json(200, sheet),
    [`POST ${BASE}/payslips/bundle`]: () => json(409, { error: { code: 'payslips_not_ready', message: 'x' } }),
    [`POST ${BASE}/payslips`]: () => { rows = [slip()]; return json(202, { data: { rows, skipped: [] } }) },
  })
  renderWithAuth(<><PayslipActions group="engineer" start="2026-09-26" path={PATH} payroll={status()} /><PayslipRowAction employeeId="e1" row={undefined} path={PATH} version={3} /></>, GEN)
  await user.click(await screen.findByRole('button', { name: 'تحميل الكل' }))
  await screen.findByText('لم تصدر المفردات لكل موظفي الكشف بعد.')
  expect(screen.getByRole('button', { name: 'تحميل الكل' })).toBeDisabled()
  await user.click(screen.getByRole('button', { name: 'إصدار مفردات' }))
  await waitFor(() => expect(screen.getByRole('button', { name: 'تحميل الكل' })).toBeEnabled())
  expect(screen.queryByText('لم تصدر المفردات لكل موظفي الكشف بعد.')).toBeNull()
})

test('a failed bundle shows the failure and a retry', async () => {
  mockFetch({ [`GET ${BASE}/payslips`]: () => json(200, list([slip()], { status: 'failed', rows: 1 })), [`GET ${BASE}`]: () => json(200, sheet) })
  show()
  expect(await screen.findByText('تعذر تجهيز الملف.')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toBeInTheDocument()
})

test('the payroll page mounts the group bar and a payslip cell per line, and none for a caller without generate', async () => {
  const period = { group: 'engineer', start: '2026-09-26', end: '2026-10-25', prev_start: null, next_start: null, is_locked: true, lock: null, missing: 0 }
  const blank = { version: null, deduction: null, deduction_reason: null, insurance_employee: null, insurance_company: null, income_tax: null, note: null }
  const line = (id: string, name: string) => ({ employee: { id, code: 1, name_ar: name, name_en: null }, components: { net: { computed: '1.000000', override: null, final: '1.000000' } }, entry: blank, flags: [] })
  const page = { lines: [line('e1', 'Alpha'), line('e2', 'Beta')], totals: { net: '2.000000' }, locked: true, payroll: status() }
  const routes = {
    'GET /api/v1/attendance/period': () => json(200, { data: period }), [`GET ${BASE}`]: () => json(200, { data: page }),
    [`GET ${BASE}/payslips`]: () => json(200, list([slip()])), 'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination: { page: 1, per_page: 20, total: 0, total_pages: 1, has_next_page: false, has_previous_page: false } } }),
  }
  mockFetch(routes)
  const { unmount } = renderWithAuth(<PayrollPage />, [...GEN, 'attendance.view.all'], { path: '/payroll?group=engineer' })
  expect(await screen.findByRole('columnheader', { name: 'مفردات المرتب' })).toBeInTheDocument()
  expect(await screen.findByRole('button', { name: 'إعادة إصدار' })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'إصدار مفردات' })).toBeInTheDocument()
  unmount()
  mockFetch(routes)
  renderWithAuth(<PayrollPage />, ['payroll.view.all', 'attendance.view.all'], { path: '/payroll?group=engineer' })
  await screen.findByRole('table')
  expect(screen.queryByRole('columnheader', { name: 'مفردات المرتب' })).toBeNull()
})
