import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Course, type Enrolment, EmployeeTraining, TrainingPage } from './training'

afterEach(() => vi.unstubAllGlobals())
beforeEach(() => queryClient.clear())

const COURSES = 'GET /api/v1/training/courses'
const HR = ['training.view.all', 'training.manage.all']
const past: Course = { id: 'c1', title: 'السلامة في المواقع', provider: null, start_date: '2026-01-10', end_date: '2026-01-11', location: 'برج العرب', note: null, enrolled: 2, completed: 1, version: 1 }
const future: Course = { ...past, id: 'c2', title: 'إكسل متقدم', provider: 'مركز التدريب', start_date: '2099-01-01', end_date: '2099-01-02', enrolled: 1, completed: 0 }
const sara = { id: 'e1', code: 11, name_ar: 'سارة علي', name_en: null }
const enrol = (over: Partial<Enrolment>): Enrolment => ({ id: 'n1', course_id: 'c1', status: 'enrolled', note: null, certificate: null, version: 1, employee: sara, ...over })
const page = (rows: unknown[]) => json(200, { data: rows, meta: { pagination: { current_page: 1, per_page: 20, total: rows.length, last_page: 1 } } })
const row = (name: string) => screen.getByText(name).closest('tr') as HTMLElement

test('HR adds a course, and only one no one completed can be deleted', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: future }))
  mockFetch({ [COURSES]: () => page([past, future]), 'POST /api/v1/training/courses': post })
  renderWithAuth(<TrainingPage />, HR)

  expect(await screen.findByText('أتمّ 1 من 2')).toBeInTheDocument()
  expect(within(row('إكسل متقدم')).getByText('مركز التدريب')).toBeInTheDocument()
  expect(within(row('السلامة في المواقع')).getByText('داخلي')).toBeInTheDocument()
  await user.click(within(row('السلامة في المواقع')).getByRole('button', { name: 'الإجراءات' }))
  expect((await screen.findAllByRole('menuitem')).map((m) => m.textContent)).toEqual(['المتدربون', 'تعديل الدورة'])
  await user.keyboard('{Escape}')

  await user.click(screen.getByRole('button', { name: 'إضافة دورة' }))
  const dialog = await screen.findByRole('dialog', { name: 'إضافة دورة' })
  await user.type(within(dialog).getByRole('textbox', { name: 'اسم الدورة' }), 'إسعافات أولية')
  await user.type(within(dialog).getByLabelText('من'), '2027-01-10')
  await user.type(within(dialog).getByLabelText('إلى'), '2027-01-09')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('يجب أن يكون تاريخ النهاية في يوم البداية أو بعده.')).toBeInTheDocument()
  await user.clear(within(dialog).getByLabelText('إلى'))
  await user.type(within(dialog).getByLabelText('إلى'), '2027-01-10')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ title: 'إسعافات أولية', provider: null, start_date: '2027-01-10', end_date: '2027-01-10', location: null, note: null })
})

test('HR enrols an employee and records the result once the course started', async () => {
  const user = userEvent.setup()
  const enrolPost = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { items: [enrol({})] } }))
  const patch = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: enrol({ status: 'completed', version: 2 }) }))
  mockFetch({
    [COURSES]: () => page([past, future]),
    'GET /api/v1/training/courses/c1/enrolments': () => json(200, { data: { items: [enrol({}), enrol({ id: 'n2', status: 'completed', certificate: { name: 'شهادة.pdf', mime: 'application/pdf', size_bytes: 10 }, employee: { ...sara, id: 'e2', code: 12, name_ar: 'كريم' } })] } }),
    'GET /api/v1/training/courses/c2/enrolments': () => json(200, { data: { items: [enrol({ course_id: 'c2' })] } }),
    'POST /api/v1/training/courses/c1/enrolments': enrolPost,
    'PATCH /api/v1/training/enrolments/n1': patch,
    'GET /api/v1/employees': () => page([{ id: 'e9', code: 19, name_ar: 'منى عامل', name_en: null }]),
  })
  renderWithAuth(<TrainingPage />, HR)

  await user.click(within(await screen.findByRole('row', { name: /السلامة في المواقع/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'المتدربون' }))
  const dialog = await screen.findByRole('dialog', { name: 'السلامة في المواقع' })
  expect(await within(dialog).findByRole('button', { name: 'الشهادة' })).toBeInTheDocument()
  const people = within(dialog).getAllByRole('listitem')
  await user.click(within(people[0] as HTMLElement).getByRole('button', { name: 'الإجراءات' }))
  expect((await screen.findAllByRole('menuitem')).map((m) => m.textContent)).toEqual(['أتمّ الدورة', 'لم يحضر', 'إزالته من الدورة'])
  await user.click(screen.getByRole('menuitem', { name: 'أتمّ الدورة' }))
  await vi.waitFor(() => expect(patch).toHaveBeenCalled())
  expect(JSON.parse(String(patch.mock.calls[0]?.[1]?.body))).toEqual({ status: 'completed', version: 1 })
  await user.click(within(people[1] as HTMLElement).getByRole('button', { name: 'الإجراءات' }))
  expect((await screen.findAllByRole('menuitem')).map((m) => m.textContent)).toEqual(['لم يحضر', 'إرجاع لـ«مسجّل»', 'استبدال الشهادة'])
  await user.keyboard('{Escape}')

  await user.click(within(dialog).getByRole('button', { name: 'تسجيل موظف' }))
  const add = await screen.findByRole('dialog', { name: 'تسجيل موظف' })
  await user.click(within(add).getByRole('combobox', { name: 'الموظف' }))
  await user.click(await within(add).findByRole('option', { name: /منى عامل/ }))
  await user.click(within(add).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(enrolPost).toHaveBeenCalled())
  expect(JSON.parse(String(enrolPost.mock.calls[0]?.[1]?.body))).toEqual({ employee_ids: ['e9'] })
})

test('before the start only removing is offered, and the CEO and the profile tab only read', async () => {
  const user = userEvent.setup()
  mockFetch({
    [COURSES]: () => page([future]),
    'GET /api/v1/training/courses/c2/enrolments': () => json(200, { data: { items: [enrol({ course_id: 'c2' })] } }),
    'GET /api/v1/employees/e1/training': () => json(200, { data: { items: [enrol({ status: 'completed', course: past })] } }),
  })
  const { unmount } = renderWithAuth(<TrainingPage />, HR)
  await user.click(within(await screen.findByRole('row', { name: /إكسل متقدم/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'المتدربون' }))
  const dialog = await screen.findByRole('dialog', { name: 'إكسل متقدم' })
  expect(await within(dialog).findByText('تُسجَّل النتيجة بدءًا من يوم بداية الدورة.')).toBeInTheDocument()
  await user.click(within(within(dialog).getByRole('listitem')).getByRole('button', { name: 'الإجراءات' }))
  expect((await screen.findAllByRole('menuitem')).map((m) => m.textContent)).toEqual(['إزالته من الدورة'])
  unmount()

  queryClient.clear()
  const ceo = renderWithAuth(<TrainingPage />, ['training.view.all'])
  expect(await screen.findByText('إكسل متقدم')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إضافة دورة' })).toBeNull()
  ceo.unmount()

  renderWithAuth(<EmployeeTraining emp={{ id: 'e1' }} />, ['training.view.all'])
  expect(await screen.findByText('السلامة في المواقع')).toBeInTheDocument()
  expect(screen.getByText('أتمّ')).toBeInTheDocument()
})

test('a list of people that fails to load is not shown as empty', async () => {
  const user = userEvent.setup()
  mockFetch({ [COURSES]: () => page([past]), 'GET /api/v1/training/courses/c1/enrolments': () => json(403, { error: { code: 'permission_denied', message: 'تعذّر التحميل' } }) })
  renderWithAuth(<TrainingPage />, HR)
  await user.click(within(await screen.findByRole('row', { name: /السلامة في المواقع/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'المتدربون' }))
  const d = within(await screen.findByRole('dialog'))
  expect(await d.findByText(/تعذّر التحميل/)).toBeInTheDocument()
  expect(d.queryByRole('list')).toBeNull()
})
