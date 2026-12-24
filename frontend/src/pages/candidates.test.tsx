import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Candidate, CandidatesPage, type Job } from './candidates'

afterEach(() => vi.unstubAllGlobals())
beforeEach(() => queryClient.clear())

const page = (rows: unknown[]) => json(200, { data: rows, meta: { pagination: { current_page: 1, per_page: 12, total: rows.length, last_page: 1 } } })
const LIST = 'GET /api/v1/candidates'
const JOBS = 'GET /api/v1/jobs'
const HR = ['candidate.view.all', 'candidate.manage.all', 'employee.create.all']
const job: Job = { id: 'j1', title: 'محاسبة', employee_type: 'office', site_id: null, site_name_ar: null, site_name_en: null, openings: 2, status: 'open', note: null, hired: 1, active: 2, candidates: 3, version: 1 }
const closedJob: Job = { ...job, id: 'j2', title: 'سائق', status: 'closed', hired: 0, active: 0, candidates: 0 }
const mona: Candidate = { id: 'c1', name_ar: 'منى مرشحة', gender: 'female', phone: null, address: 'سموحة', job_id: 'j1', job_title: 'محاسبة', salary: null, start_date: null, reply_by: null, status: 'applied', reason: null, employee_id: null, note: null, cv: null, version: 1 }
const accepted: Candidate = { ...mona, id: 'c2', name_ar: 'سارة قبلت', salary: '9250.500000', start_date: '2027-01-01', reply_by: '2026-12-15', status: 'accepted' }
const hired: Candidate = { ...accepted, id: 'c3', name_ar: 'علي معيّن', status: 'hired', employee_id: 'e5' }
const rejected: Candidate = { ...mona, id: 'c4', name_ar: 'كريم', status: 'rejected', reason: 'خبرة غير كافية' }
const row = (name: string) => screen.getByText(name).closest('tr') as HTMLElement

test('candidates show their stage, «تعيين» only once accepted, and a hired one is read-only', async () => {
  const user = userEvent.setup()
  mockFetch({ [LIST]: () => page([accepted, mona, hired, rejected]), [JOBS]: () => page([job]) })
  renderWithAuth(<CandidatesPage />, HR)

  expect(await screen.findByText('منى مرشحة')).toBeInTheDocument()
  expect(within(row('سارة قبلت')).getByText('9,250.50')).toBeInTheDocument()
  expect(within(row('سارة قبلت')).getByRole('button', { name: 'تعيين' })).toBeInTheDocument()
  expect(within(row('منى مرشحة')).queryByRole('button', { name: 'تعيين' })).toBeNull()
  expect(within(row('كريم')).getByText('خبرة غير كافية')).toBeInTheDocument()
  await user.click(within(row('منى مرشحة')).getByRole('button', { name: 'الإجراءات' }))
  expect((await screen.findAllByRole('menuitem')).map((m) => m.textContent)).toEqual(['المقابلات والسيرة الذاتية', 'تعديل المرشح', 'نقل لـ«مقابلة»', 'عمل عرض', 'رفض المرشح', 'المرشح اعتذر'])
  await user.keyboard('{Escape}')
  await user.click(within(row('علي معيّن')).getByRole('button', { name: 'الإجراءات' }))
  expect(await screen.findByRole('menuitem', { name: 'ملف الموظف' })).toBeInTheDocument()
  expect(screen.queryByRole('menuitem', { name: 'تعديل المرشح' })).toBeNull()
})

test('HR adds a candidate on an open job, with no offer fields', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { ...mona, id: 'c9' } }))
  mockFetch({ [LIST]: () => page([]), [JOBS]: () => page([job, closedJob]), 'POST /api/v1/candidates': post })
  renderWithAuth(<CandidatesPage />, HR)
  await user.click(await screen.findByRole('button', { name: 'إضافة مرشح' }))
  const dialog = await screen.findByRole('dialog', { name: 'إضافة مرشح' })
  expect(within(dialog).queryByLabelText('الراتب الشهري')).toBeNull()
  const select = within(dialog).getByRole('combobox', { name: 'الوظيفة' })
  expect(within(select).getAllByRole('option').map((o) => o.textContent)).toEqual(['', 'محاسبة'])   // a closed job takes no one new
  await user.type(within(dialog).getByRole('textbox', { name: 'الاسم' }), 'سامي')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اختر الوظيفة.')).toBeInTheDocument()
  await user.selectOptions(select, 'j1')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ name_ar: 'سامي', gender: 'male', phone: null, address: null, note: null, job_id: 'j1' })
})

test('making the offer types its fields, and a rejection needs a reason', async () => {
  const user = userEvent.setup()
  const stage = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: mona }))
  mockFetch({ [LIST]: () => page([mona]), [JOBS]: () => page([job]), 'POST /api/v1/candidates/c1/stage': stage })
  renderWithAuth(<CandidatesPage />, HR)
  await user.click(within(await screen.findByRole('row', { name: /منى مرشحة/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'عمل عرض' }))
  let dialog = await screen.findByRole('dialog', { name: 'عمل عرض' })
  await user.type(within(dialog).getByRole('textbox', { name: 'الراتب الشهري' }), '7000')
  await user.type(within(dialog).getByLabelText('تاريخ بداية العمل'), '2027-02-01')
  await user.type(within(dialog).getByLabelText('آخر موعد للرد'), '2027-02-05')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('آخر موعد للرد يجب أن يكون قبل تاريخ بداية العمل أو فيه.')).toBeInTheDocument()
  await user.clear(within(dialog).getByLabelText('آخر موعد للرد'))
  await user.type(within(dialog).getByLabelText('آخر موعد للرد'), '2027-01-20')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(stage).toHaveBeenCalledTimes(1))
  expect(JSON.parse(String(stage.mock.calls[0]?.[1]?.body))).toEqual({ status: 'offered', version: 1, salary: '7000', start_date: '2027-02-01', reply_by: '2027-01-20' })

  await user.click(within(screen.getByRole('row', { name: /منى مرشحة/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'رفض المرشح' }))
  dialog = await screen.findByRole('dialog', { name: 'رفض المرشح' })
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اكتب السبب.')).toBeInTheDocument()
  await user.type(within(dialog).getByRole('textbox', { name: 'السبب' }), 'خبرة غير كافية')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(stage).toHaveBeenCalledTimes(2))
  expect(JSON.parse(String(stage.mock.calls[1]?.[1]?.body))).toEqual({ status: 'rejected', version: 1, reason: 'خبرة غير كافية' })
})

test('the jobs tab lists hires against openings and HR closes a job', async () => {
  const user = userEvent.setup()
  const patch = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...job, status: 'closed' } }))
  mockFetch({ [JOBS]: () => page([job, closedJob]), 'PATCH /api/v1/jobs/j1': patch })
  renderWithAuth(<CandidatesPage />, HR, { path: '/candidates?tab=jobs' })
  expect(await screen.findByText('عُيّن 1 من 2')).toBeInTheDocument()
  await user.click(within(row('محاسبة')).getByRole('button', { name: 'الإجراءات' }))
  expect(screen.queryByRole('menuitem', { name: 'حذف الوظيفة' })).toBeNull()   // it has candidates
  await user.click(await screen.findByRole('menuitem', { name: 'قفل الوظيفة' }))
  await vi.waitFor(() => expect(patch).toHaveBeenCalled())
  expect(JSON.parse(String(patch.mock.calls[0]?.[1]?.body))).toEqual({ status: 'closed', version: 1 })
  await user.click(within(row('سائق')).getByRole('button', { name: 'الإجراءات' }))
  expect(await screen.findByRole('menuitem', { name: 'إعادة فتح الوظيفة' })).toBeInTheDocument()
  expect(screen.getByRole('menuitem', { name: 'حذف الوظيفة' })).toBeInTheDocument()
})

test('the CEO reads without actions', async () => {
  mockFetch({ [LIST]: () => page([accepted]), [JOBS]: () => page([job]) })
  renderWithAuth(<CandidatesPage />, ['candidate.view.all'])
  expect(await screen.findByText('سارة قبلت')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إضافة مرشح' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'تعيين' })).toBeNull()
})

test('the candidates and the jobs come a page at a time, and a filter starts from the first page', async () => {
  const user = userEvent.setup()
  const list = vi.fn((_url: string) => json(200, { data: [mona], meta: { pagination: { page: 1, per_page: 12, total: 30, total_pages: 3 } } }))
  mockFetch({ [LIST]: list, [JOBS]: () => page([job]) })
  renderWithAuth(<CandidatesPage />, HR)
  await screen.findByText('منى مرشحة')
  const asked = () => new URLSearchParams(String(list.mock.calls.at(-1)?.[0]).split('?')[1])
  expect([asked().get('page'), asked().get('per_page')]).toEqual(['1', '12'])
  await user.click(screen.getByRole('button', { name: 'التالي' }))
  await vi.waitFor(() => expect(asked().get('page')).toBe('2'))
  await user.selectOptions(screen.getByRole('combobox', { name: 'الوظيفة' }), 'j1')
  await vi.waitFor(() => expect([asked().get('job_id'), asked().get('page')]).toEqual(['j1', '1']))
})
