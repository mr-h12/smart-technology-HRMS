import { act, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useLocation } from 'react-router-dom'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import type { PdfExport } from '@/components/PdfPanel'
import { navAbilities } from '@/components/layout/AppLayout'
import { json, me, mockFetch, pagination, renderApp, renderWithAuth } from '@/test-utils'
import { IssuedFormsPage, SignaturePage } from './hr-forms'

beforeEach(() => localStorage.clear())
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

const HR = ['hr_forms.view.all', 'hr_forms.generate.all', 'employee.view.all']
const LIST = 'GET /api/v1/hr-form-exports'

const row = (over: Partial<PdfExport> = {}): PdfExport => ({
  id: 'r1', type: 'experience_certificate', serial_number: 14, stage: 'unsigned', status: 'ready', employee_id: 'e1',
  created_at: '2026-11-14T15:05:00Z', file_name: 'experience-certificate-14-unsigned.pdf', actions: ['download'],
  employee: { id: 'e1', code: 1042, name_ar: 'سارة علي', name_en: 'Sara Ali' }, ...over,
})
const answer = (rows: PdfExport[]) => vi.fn((_url: string) => json(200, { data: rows, meta: { pagination: { ...pagination, total: rows.length } } }))
const urls = (list: ReturnType<typeof answer>) => list.mock.calls.map(([url]) => url)
const table = () => screen.findByRole('table', { name: 'النماذج الصادرة' })
const SEARCH = 'ابحث بالمسلسل أو الموظف'
function Url() {
  return <output data-testid="url">{useLocation().search}</output>
}
const url = () => new URLSearchParams(screen.getByTestId('url').textContent ?? '')

test('each row shows its serial, type, employee (linking to the file), stage, status and issue time', async () => {
  const list = answer([row(), row({ id: 'r2', serial_number: 3, type: 'advance_request', stage: 'signed', status: 'failed', actions: [], employee_id: null, employee: null })])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, HR)
  const [, first, second] = within(await table()).getAllByRole('row')
  expect(first).toHaveTextContent('مسلسل 14')
  expect(first).toHaveTextContent('شهادة خبرة')
  expect(within(first!).getByRole('link', { name: 'سارة علي' })).toHaveAttribute('href', '/employees/e1')
  expect(first).toHaveTextContent('1042')
  expect(first).toHaveTextContent('بدون توقيع')
  expect(first).toHaveTextContent('جاهز')
  expect(first).toHaveTextContent('14 نوفمبر 2026 5:05 م')
  expect(second).toHaveTextContent('نموذج طلب سلفة')
  expect(second).toHaveTextContent('موقّعة')
  expect(second).toHaveTextContent('تعذر إنشاء الملف')
  expect(within(second!).queryByRole('link')).toBeNull()
  expect(urls(list)[0]).toContain('/hr-form-exports?page=1&per_page=20')
})

test('the type, stage and status filters and the search each ask the server again', async () => {
  const user = userEvent.setup()
  const list = answer([row()])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, HR)
  await table()
  const last = () => urls(list).at(-1)
  await user.selectOptions(screen.getByRole('combobox', { name: 'النموذج' }), 'leave_request')
  await waitFor(() => expect(last()).toContain('type=leave_request'))
  await user.selectOptions(screen.getByRole('combobox', { name: 'المرحلة' }), 'signed')
  await waitFor(() => expect(last()).toContain('stage=signed'))
  await user.selectOptions(screen.getByRole('combobox', { name: 'الحالة' }), 'failed')
  await waitFor(() => expect(last()).toContain('status=failed'))
  await user.type(screen.getByRole('textbox', { name: SEARCH }), '14')
  await waitFor(() => expect(last()).toContain('q=14'))
  expect(last()).toMatch(/type=leave_request.*stage=signed.*status=failed/)
})

test('a filter and a search changed in the same tick both reach the request, and the controls show them at once', async () => {
  const list = answer([row()])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, HR)
  await table()
  const type = screen.getByRole('combobox', { name: 'النموذج' })
  const search = screen.getByRole('textbox', { name: SEARCH })
  act(() => {
    fireEvent.change(type, { target: { value: 'leave_request' } })
    fireEvent.change(search, { target: { value: '14' } })
  })
  expect(type).toHaveValue('leave_request')
  expect(search).toHaveValue('14')
  await waitFor(() => expect(urls(list).at(-1)).toMatch(/type=leave_request.*q=14/))
})

test('the filters and page come from the URL; a filter change writes the URL and goes back to page 1', async () => {
  const user = userEvent.setup()
  const list = answer([row()])
  mockFetch({ [LIST]: list })
  renderWithAuth(<><IssuedFormsPage /><Url /></>, HR, { path: '/hr-forms?stage=signed&page=2' })
  await table()
  expect(urls(list)[0]).toContain('page=2&per_page=20&stage=signed')
  expect(screen.getByRole('combobox', { name: 'المرحلة' })).toHaveValue('signed')
  await user.click(screen.getByRole('checkbox', { name: 'بانتظار توقيعي' }))
  await waitFor(() => expect(url().get('awaiting_approval')).toBe('1'))
  expect(url().get('stage')).toBe('signed')
  expect(url().get('page')).toBeNull()
  await waitFor(() => expect(urls(list).at(-1)).toContain('page=1&per_page=20&stage=signed&awaiting_approval=1'))
})

test('the menu link to this page while it is open starts it again from a clean URL', async () => {
  const user = userEvent.setup()
  localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
  const list = answer([row()])
  mockFetch({ 'GET /api/v1/auth/me': () => json(200, { data: me(HR) }), [LIST]: list })
  renderApp('/hr-forms?type=leave_request')
  const nav = await screen.findByRole('navigation', { name: 'القائمة الرئيسية' })
  expect(await screen.findByRole('combobox', { name: 'النموذج' })).toHaveValue('leave_request')
  await user.click(within(nav).getByRole('link', { name: 'النماذج الصادرة' }))
  await waitFor(() => expect(screen.getByRole('combobox', { name: 'النموذج' })).toHaveValue(''))
  await waitFor(() => expect(urls(list).at(-1)).not.toContain('type='))
})

test('«بانتظار توقيعي» asks for the rows awaiting the caller', async () => {
  const user = userEvent.setup()
  const list = answer([row()])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, ['hr_forms.view.all', 'hr_forms.sign_ceo.all'])
  await table()
  expect(urls(list)[0]).not.toContain('awaiting_approval')
  await user.click(screen.getByRole('checkbox', { name: 'بانتظار توقيعي' }))
  await waitFor(() => expect(urls(list).at(-1)).toContain('awaiting_approval=1'))
})

test('a sign button on a row that allows it posts to its route and the list is asked again', async () => {
  const user = userEvent.setup()
  const list = answer([row({ actions: ['download', 'sign_ceo'] })])
  const approve = vi.fn(() => json(202, { data: row({ id: 's1', stage: 'signed', status: 'pending', actions: [] }) }))
  mockFetch({ [LIST]: list, 'POST /api/v1/hr-form-exports/r1/sign': approve })
  renderWithAuth(<IssuedFormsPage />, ['hr_forms.view.all', 'hr_forms.sign_ceo.all'])
  await user.click(within(await table()).getByRole('button', { name: 'توقيع مدير الشركة' }))
  expect(approve).toHaveBeenCalledOnce()
  await waitFor(() => expect(list.mock.calls.length).toBeGreaterThan(1))
})

test('a row whose actions are empty shows no button and «—» for its actions', async () => {
  mockFetch({ [LIST]: answer([row({ actions: [] })]) })
  renderWithAuth(<IssuedFormsPage />, HR)
  const [, only] = within(await table()).getAllByRole('row')
  expect(within(only!).queryAllByRole('button')).toEqual([])
  expect(within(only!).getAllByRole('cell').at(-1)).toHaveTextContent(/—$/)
})

test('an advance copy made without the salary carries «بدون الراتب»; the copy with it does not', async () => {
  mockFetch({ [LIST]: answer([row({ type: 'advance_request', shows_pay: false }), row({ id: 'r2', serial_number: 13, type: 'advance_request', shows_pay: true })]) })
  renderWithAuth(<IssuedFormsPage />, HR)
  const [, noPay, pay] = within(await table()).getAllByRole('row')
  expect(noPay).toHaveTextContent('بدون الراتب')
  expect(pay).not.toHaveTextContent('بدون الراتب')
})

test('a copy approved through View as says so in its form cell, which the table and the phone card always show', async () => {
  mockFetch({ [LIST]: answer([row({ stage: 'signed', impersonator_id: 'dev-1' }), row({ id: 'r2', serial_number: 13, stage: 'signed' })]) })
  renderWithAuth(<IssuedFormsPage />, HR)
  const [, viewAs, normal] = within(await table()).getAllByRole('row')
  expect(within(viewAs!).getAllByRole('cell')[1]).toHaveTextContent(/^النموذجشهادة خبرةاعتُمدت بالعرض بحساب آخر$/)
  expect(normal).not.toHaveTextContent('اعتُمدت بالعرض بحساب آخر')
})

test('a listed pending row makes the list ask again every 3 s; closing the viewer meanwhile gives focus back to View', async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime })
  vi.stubGlobal('URL', class extends URL { static createObjectURL = vi.fn(() => 'blob:pdf'); static revokeObjectURL = vi.fn() })
  const list = answer([row(), row({ id: 'r2', serial_number: 15, status: 'pending', actions: [] })])
  mockFetch({ [LIST]: list, 'GET /api/v1/hr-form-exports/r1/download': () => new Response('%PDF-1.7') })
  renderWithAuth(<IssuedFormsPage />, HR)
  const view = within(await table()).getByRole('button', { name: 'عرض' })
  await user.click(view)
  await screen.findByRole('dialog', { name: 'شهادة خبرة · مسلسل 14 · بدون توقيع' })
  const before = list.mock.calls.length
  await act(() => vi.advanceTimersByTimeAsync(3000))
  await waitFor(() => expect(list.mock.calls.length).toBeGreaterThan(before))
  await user.keyboard('{Escape}')
  await vi.waitFor(() => expect(document.activeElement).toBe(view))
})

test('a page with no pending row does not poll', async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true })
  const list = answer([row()])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, HR)
  await table()
  const before = list.mock.calls.length
  await act(() => vi.advanceTimersByTimeAsync(9000))
  expect(list.mock.calls.length).toBe(before)
})

test('no rows shows the empty state', async () => {
  mockFetch({ [LIST]: answer([]) })
  renderWithAuth(<IssuedFormsPage />, HR)
  expect(await screen.findByText('لا توجد نماذج صادرة')).toBeInTheDocument()
})

test('a list the server refuses shows its error', async () => {
  mockFetch({ [LIST]: () => json(500, { error: { code: 'server_error', message: 'تعذر تحميل القائمة' } }) })
  renderWithAuth(<IssuedFormsPage />, HR)
  expect(await screen.findByRole('alert')).toHaveTextContent('تعذر تحميل القائمة')
})

test.each([
  [['hr_forms.view.all'], true],
  [['hr_forms.view.own', 'hr_forms.generate.own'], false],
])('the nav entry and the page need hr_forms.view.all (%j)', async (permissions, shown) => {
  expect(navAbilities('/hr-forms')).toEqual(['hr_forms.view.all'])
  localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
  mockFetch({ 'GET /api/v1/auth/me': () => json(200, { data: me(permissions) }), [LIST]: answer([row()]) })
  renderApp('/hr-forms')
  const nav = await screen.findByRole('navigation', { name: 'القائمة الرئيسية' })
  if (shown) {
    expect(await screen.findByRole('heading', { name: 'النماذج الصادرة' })).toBeInTheDocument()
    expect(within(nav).getByRole('link', { name: 'النماذج الصادرة' })).toHaveAttribute('href', '/hr-forms')
  } else {
    expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument()
    expect(within(nav).queryByRole('link', { name: 'النماذج الصادرة' })).toBeNull()
  }
})

test('payslip rows are listed with the type label, can be downloaded, and the type is a filter option', async () => {
  const list = answer([row({ id: 'p1', type: 'payslip', serial_number: 7, file_name: 'payslip-7.pdf' })])
  mockFetch({ [LIST]: list })
  renderWithAuth(<IssuedFormsPage />, HR)
  const [, first] = within(await table()).getAllByRole('row')
  expect(first).toHaveTextContent('مفردات المرتب')
  expect(within(first!).getByRole('button', { name: 'تنزيل PDF' })).toBeInTheDocument()
  expect(within(screen.getByRole('combobox', { name: 'النموذج' })).getByRole('option', { name: 'مفردات المرتب' })).toHaveValue('payslip')
})

// ── «إصدار نموذج» ──
const ALL = [...HR, 'leave.view.all', 'attendance_request.decide.all']
const EMP = { id: 'e1', code: 1042, name_ar: 'سارة علي', name_en: 'Sara Ali' }
const page = (rows: unknown[]) => json(200, { data: rows, meta: { pagination: { ...pagination, total: rows.length } } })
const calls = (fn: { mock: { calls: unknown[][] } }) => fn.mock.calls.map(([u]) => String(u))
function issueRoutes(extra: Record<string, (url: string) => Response> = {}) {
  const employees = vi.fn((_url: string) => page([EMP]))
  const exports = answer([])
  mockFetch({ [LIST]: exports, 'GET /api/v1/employees': employees, ...extra })
  return { employees, exports }
}
async function openIssue(user: ReturnType<typeof userEvent.setup>, type?: string) {
  await user.click(await screen.findByRole('button', { name: 'إصدار نموذج' }))
  const dialog = await screen.findByRole('dialog', { name: 'إصدار نموذج' })
  if (type) await user.selectOptions(within(dialog).getByRole('combobox', { name: 'النموذج' }), type)
  return dialog
}
async function pickEmployee(user: ReturnType<typeof userEvent.setup>, dialog: HTMLElement) {
  await user.click(within(dialog).getByRole('combobox', { name: 'الموظف' }))
  await user.click(await within(dialog).findByRole('option', { name: /سارة علي/ }))
}

test('the issue button shows with hr_forms.generate.all and is hidden for the CEO', async () => {
  issueRoutes()
  const { unmount } = renderWithAuth(<IssuedFormsPage />, ALL)
  expect(await screen.findByRole('button', { name: 'إصدار نموذج' })).toBeInTheDocument()
  unmount()
  renderWithAuth(<IssuedFormsPage />, ['hr_forms.view.all'])
  await screen.findByText('لا توجد نماذج صادرة')
  expect(screen.queryByRole('button', { name: 'إصدار نموذج' })).toBeNull()
})

test.each([
  [HR, ['experience_certificate']],
  [[...HR, 'leave.view.all'], ['experience_certificate', 'leave_request']],
  [[...HR, 'attendance_request.decide.all'], ['experience_certificate', 'advance_request', 'overtime_request', 'late_permission', 'early_leave_permission', 'early_leave_letter']],
])('the form choices follow the pickers the caller may read (%j), never the payslip', async (permissions, kinds) => {
  const user = userEvent.setup()
  issueRoutes()
  renderWithAuth(<IssuedFormsPage />, permissions)
  const dialog = await openIssue(user)
  const select = within(dialog).getByRole('combobox', { name: 'النموذج' })
  expect(within(select).getAllByRole('option').map((o) => (o as HTMLOptionElement).value).filter(Boolean)).toEqual(kinds)
})

test('certificate: the employee is the subject, former employees are asked for only when ticked, and the list refetches after Generate', async () => {
  const user = userEvent.setup()
  const post = vi.fn(() => json(202, { data: row({ id: 'n1' }) }))
  const { employees, exports } = issueRoutes({ 'POST /api/v1/hr-form-exports': post })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'experience_certificate')
  expect(calls(employees).some((u) => u.includes('archived'))).toBe(false)
  await user.click(within(dialog).getByRole('checkbox', { name: 'من الموظفين السابقين (المؤرشفين) فقط' }))
  await waitFor(() => expect(calls(employees).at(-1)).toContain('archived=true'))
  await pickEmployee(user, dialog)
  await waitFor(() => expect(calls(exports).at(-1)).toContain('subject_id=e1'))
  expect(calls(exports).at(-1)).toContain('type=experience_certificate')
  const before = exports.mock.calls.length
  await user.type(await within(dialog).findByRole('textbox', { name: 'المسمى الوظيفي' }), 'محاسبة')
  await user.click(within(dialog).getByRole('button', { name: 'إنشاء' }))
  expect(post).toHaveBeenCalledOnce()
  await waitFor(() => expect(exports.mock.calls.length).toBeGreaterThan(before + 1))
})

test('leave: the request list is asked for the employee and the chosen request is the subject; no archived box', async () => {
  const user = userEvent.setup()
  const leave = vi.fn((_url: string) => page([{ id: 'l1', kind: 'annual', from_date: '2026-11-01', to_date: '2026-11-03', days: 3, status: 'approved' }]))
  const { exports } = issueRoutes({ 'GET /api/v1/leave/requests': leave })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'leave_request')
  expect(within(dialog).queryByRole('checkbox')).toBeNull()
  await pickEmployee(user, dialog)
  await waitFor(() => expect(calls(leave)[0]).toContain('employee_id=e1'))
  await user.selectOptions(await within(dialog).findByRole('combobox', { name: 'الطلب المسجل' }), 'l1')
  await waitFor(() => expect(calls(exports).at(-1)).toContain('type=leave_request&subject_id=l1'))
})

test('advance: the request list carries type=advance and every status', async () => {
  const user = userEvent.setup()
  const reqs = vi.fn((_url: string) => page([{ id: 'a1', type: 'advance', status: 'approved', date: '2026-11-05', amount: '500.000000', minutes: null }]))
  const { exports } = issueRoutes({ 'GET /api/v1/attendance/requests': reqs })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'advance_request')
  await pickEmployee(user, dialog)
  await user.selectOptions(await within(dialog).findByRole('combobox', { name: 'الطلب المسجل' }), 'a1')
  expect(calls(reqs)[0]).toContain('employee_id=e1')
  expect(calls(reqs)[0]).toContain('type=advance')
  expect(calls(reqs)[0]).toContain('status=all')
  await waitFor(() => expect(calls(exports).at(-1)).toContain('type=advance_request&subject_id=a1'))
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'النموذج' }), 'overtime_request')
  await pickEmployee(user, dialog)
  await waitFor(() => expect(calls(reqs).at(-1)).toContain('type=overtime'))
})

test('changing the form or the employee clears the picks after it', async () => {
  const user = userEvent.setup()
  const leave = vi.fn((_url: string) => page([{ id: 'l1', kind: 'annual', from_date: '2026-11-01', to_date: '2026-11-03', days: 3, status: 'approved' }]))
  const { exports } = issueRoutes({ 'GET /api/v1/leave/requests': leave })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'leave_request')
  await pickEmployee(user, dialog)
  await user.selectOptions(await within(dialog).findByRole('combobox', { name: 'الطلب المسجل' }), 'l1')
  await waitFor(() => expect(calls(exports).at(-1)).toContain('subject_id=l1'))
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'النموذج' }), 'experience_certificate')
  expect(within(dialog).getByRole('combobox', { name: 'الموظف' })).toHaveValue('')
  expect(within(dialog).queryByRole('combobox', { name: 'الطلب المسجل' })).toBeNull()
  const seen = exports.mock.calls.length
  await act(async () => {})
  expect(exports.mock.calls.length).toBe(seen)
})

test('a failed request list shows the banner; an empty one says there are no requests', async () => {
  const user = userEvent.setup()
  issueRoutes({ 'GET /api/v1/leave/requests': () => json(403, { error: { code: 'forbidden', message: 'ممنوع' } }), 'GET /api/v1/attendance/requests': () => page([]) })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'leave_request')
  await pickEmployee(user, dialog)
  expect(await within(dialog).findByRole('alert')).toHaveTextContent('ممنوع')
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'النموذج' }), 'overtime_request')
  await pickEmployee(user, dialog)
  expect(await within(dialog).findByText('لا توجد طلبات مسجلة لهذا الموظف')).toBeInTheDocument()
})

test('leave: the new-request button needs leave.request, opens the leave dialog for the employee, and the saved request is picked and mounts the panel', async () => {
  const user = userEvent.setup()
  const made = { id: 'l9', kind: 'annual', from_date: '2026-12-01', to_date: '2026-12-02', days: 2, status: 'pending' }
  let saved = false
  const leave = vi.fn((_url: string) => page(saved ? [made] : []))
  const post = vi.fn(() => { saved = true; return json(201, { data: made }) })
  const { exports } = issueRoutes({
    'GET /api/v1/leave/requests': leave,
    'GET /api/v1/leave/requests/preview': () => json(200, { data: { days: 2 } }),
    'POST /api/v1/leave/requests': post,
  })
  const { unmount } = renderWithAuth(<IssuedFormsPage />, ALL)
  let dialog = await openIssue(user, 'leave_request')
  await pickEmployee(user, dialog)
  expect(await within(dialog).findByText('لا توجد طلبات مسجلة لهذا الموظف')).toBeInTheDocument()
  expect(within(dialog).queryByRole('button', { name: 'تسجيل طلب جديد' })).toBeNull()
  unmount()

  renderWithAuth(<IssuedFormsPage />, [...ALL, 'leave.request'])
  dialog = await openIssue(user, 'leave_request')
  await pickEmployee(user, dialog)
  await user.click(await within(dialog).findByRole('button', { name: 'تسجيل طلب جديد' }))
  const form = await screen.findByRole('dialog', { name: 'طلب إجازة' })
  // the employee is fixed: no employee field in the existing dialog
  expect(within(form).queryByRole('combobox', { name: 'الموظف' })).toBeNull()
  fireEvent.change(within(form).getByLabelText('من'), { target: { value: '2026-12-01' } })
  fireEvent.change(within(form).getByLabelText('إلى'), { target: { value: '2026-12-02' } })
  await user.click(within(form).getByRole('button', { name: 'إرسال الطلب' }))
  expect(post).toHaveBeenCalledOnce()
  expect(JSON.parse((post.mock.calls[0] as unknown as [string, RequestInit])[1].body as string)).toMatchObject({ employee_id: 'e1' })
  await waitFor(() => expect(calls(exports).at(-1)).toContain('type=leave_request&subject_id=l9'))
  expect(await within(dialog).findByRole('combobox', { name: 'الطلب المسجل' })).toHaveValue('l9')
})

test.each(['advance_request', 'overtime_request'])('%s: a link to the Attendance tab replaces the create button, empty list or not, and needs attendance.edit', async (type) => {
  const user = userEvent.setup()
  issueRoutes({ 'GET /api/v1/attendance/requests': () => page([]) })
  renderWithAuth(<IssuedFormsPage />, [...ALL, 'leave.request', 'attendance.edit.all'])
  const dialog = await openIssue(user, type)
  await pickEmployee(user, dialog)
  await within(dialog).findByText('لا توجد طلبات مسجلة لهذا الموظف')
  expect(within(dialog).getByRole('link', { name: 'سجّلها من الحضور والانصراف' })).toHaveAttribute('href', '/employees/e1?tab=attendance')
  expect(within(dialog).queryByRole('button', { name: 'تسجيل طلب جديد' })).toBeNull()
})

test('advance: the Attendance link also shows next to the picker', async () => {
  const user = userEvent.setup()
  issueRoutes({ 'GET /api/v1/attendance/requests': () => page([{ id: 'a1', type: 'advance', status: 'approved', date: '2026-11-05', amount: '500.000000', minutes: null }]) })
  renderWithAuth(<IssuedFormsPage />, [...ALL, 'attendance.edit.all'])
  const dialog = await openIssue(user, 'advance_request')
  await pickEmployee(user, dialog)
  await within(dialog).findByRole('combobox', { name: 'الطلب المسجل' })
  expect(within(dialog).getByRole('link', { name: 'سجّلها من الحضور والانصراف' })).toHaveAttribute('href', '/employees/e1?tab=attendance')
})

test('the Attendance link is hidden without attendance.edit', async () => {
  const user = userEvent.setup()
  issueRoutes({ 'GET /api/v1/attendance/requests': () => page([]) })
  renderWithAuth(<IssuedFormsPage />, ALL)
  const dialog = await openIssue(user, 'advance_request')
  await pickEmployee(user, dialog)
  await within(dialog).findByText('لا توجد طلبات مسجلة لهذا الموظف')
  expect(within(dialog).queryByRole('link', { name: 'سجّلها من الحضور والانصراف' })).toBeNull()
})

const SIGN = ['hr_signatures.manage.own']

const fakeFonts = (load: () => Promise<unknown> = async () => ({})) => {
  vi.stubGlobal('FontFace', class { load = load })
  Object.defineProperty(document, 'fonts', { configurable: true, value: { add: vi.fn() } })
}
/** jsdom has no canvas: record what is drawn, and hand back one inked pixel. */
const fakeCanvas = () => {
  const drawn: { text: string; font: string; direction: string }[] = []
  const metrics = { actualBoundingBoxLeft: 100, actualBoundingBoxRight: 100, actualBoundingBoxAscent: 50, actualBoundingBoxDescent: 20 }
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation((() => {
    const c: Record<string, unknown> = {
      measureText: () => metrics,
      fillText: (text: string) => drawn.push({ text, font: String(c.font), direction: String(c.direction) }),
      getImageData: (_x: number, _y: number, w: number, h: number) => { const data = new Uint8ClampedArray(w * h * 4); data[3] = 255; return { data } },
    }
    for (const k of ['scale', 'translate', 'transform', 'save', 'restore', 'beginPath', 'moveTo', 'lineTo', 'stroke', 'drawImage']) c[k] = vi.fn()
    return c
  }) as never)
  vi.spyOn(HTMLCanvasElement.prototype, 'toDataURL').mockReturnValue('data:image/png;base64,')
  vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done) => done(new Blob(['png'], { type: 'image/png' })))
  return drawn
}

test('«توقيعي» offers no style when the signature fonts do not load', async () => {
  fakeFonts(() => Promise.reject(new Error('404')))
  mockFetch({ 'GET /api/v1/me/hr-signature': () => json(200, { data: { signature: null } }) })
  renderWithAuth(<SignaturePage />, SIGN)
  expect(await screen.findByText('لا يوجد توقيع محفوظ بعد.')).toBeInTheDocument()
  expect(await screen.findByText(/تعذر تحميل خطوط التوقيع/)).toBeInTheDocument()
  await userEvent.type(screen.getByRole('textbox', { name: 'الاسم في التوقيع' }), 'Fatma')
  expect(screen.queryByRole('radio')).toBeNull()
  expect(screen.getByRole('button', { name: 'حفظ التوقيع' })).toBeDisabled()
})

test('«توقيعي»: a typed name shows five styles, and the picked one goes up as the new signature (owner 2026-12-23)', async () => {
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:sig'), revokeObjectURL: vi.fn() }))
  fakeFonts()
  const drawn = fakeCanvas()
  const store = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { signature: { version: 3, created_at: '2026-12-23T10:00:00Z' } } }))
  mockFetch({
    'GET /api/v1/me/hr-signature': () => json(200, { data: { signature: { version: 2, created_at: '2026-12-01T09:30:00Z' } } }),
    'GET /api/v1/me/hr-signature/file': () => new Response('png', { status: 200, headers: { 'Content-Type': 'image/png' } }), // a string body: jsdom's Blob has no stream() under Node 22
    'POST /api/v1/me/hr-signature': store,
  })
  const { container } = renderWithAuth(<SignaturePage />, SIGN)
  expect(await screen.findByRole('img', { name: 'التوقيع الحالي' })).toHaveAttribute('src', 'blob:sig')
  expect(screen.getByText(/النسخة 2/)).toBeInTheDocument()
  expect(container.querySelector('input[type="file"]')).toBeNull()
  expect(screen.queryByRole('radio')).toBeNull()
  const button = screen.getByRole('button', { name: 'حفظ التوقيع' })
  const name = screen.getByRole('textbox', { name: 'الاسم في التوقيع' })
  await userEvent.type(name, ' فاطمة  علي ')
  expect(screen.getAllByRole('radio')).toHaveLength(5)
  const last = drawn.slice(-5)
  expect(last.every((d) => d.text === 'فاطمة علي' && d.direction === 'rtl')).toBe(true)
  expect(button).toBeDisabled()
  await userEvent.click(screen.getByRole('radio', { name: 'بذيل ملفوف' }))
  await userEvent.click(button)
  await waitFor(() => expect(store).toHaveBeenCalledOnce())
  const file = (store.mock.calls[0]![1]!.body as FormData).get('file') as File
  expect([file.name, file.type]).toEqual(['signature.png', 'image/png'])
  await waitFor(() => expect(name).toHaveValue(''))
  expect(screen.queryByRole('radio')).toBeNull()
})
