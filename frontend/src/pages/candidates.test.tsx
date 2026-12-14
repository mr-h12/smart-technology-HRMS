import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { CandidatesPage } from './candidates'

afterEach(() => vi.unstubAllGlobals())

const LIST = 'GET /api/v1/candidates'
const mona = { id: 'c1', name_ar: 'منى مرشحة', gender: 'female', phone: null, address: 'سموحة', job_title: 'محاسبة', salary: '9250.500000', start_date: '2027-01-01', reply_by: '2026-12-15', status: 'offered', employee_id: null, note: null, version: 1 }
const hired = { ...mona, id: 'c2', name_ar: 'علي معيّن', status: 'hired', employee_id: 'e5' }

test('HR adds a candidate with the salary HR types, and a hired one is read-only', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { ...mona, id: 'c3' } }))
  mockFetch({ [LIST]: () => json(200, { data: { items: [mona, hired] } }), 'POST /api/v1/candidates': post })
  renderWithAuth(<CandidatesPage />, ['candidate.view.all', 'candidate.manage.all', 'employee.create.all'])

  expect(await screen.findByText('منى مرشحة')).toBeInTheDocument()
  expect(within(screen.getByText('منى مرشحة').closest('tr') as HTMLElement).getByText('9,250.50')).toBeInTheDocument()
  const done = screen.getByText('علي معيّن').closest('tr') as HTMLElement
  expect(within(done).queryByRole('button', { name: 'تعيين' })).toBeNull()
  await user.click(within(done).getByRole('button', { name: 'الإجراءات' }))
  expect(await screen.findByRole('menuitem', { name: 'ملف الموظف' })).toBeInTheDocument()
  expect(screen.queryByRole('menuitem', { name: 'تعديل العرض' })).toBeNull()   // a hired candidate's offer is kept as it was
  await user.keyboard('{Escape}')
  expect(within(screen.getByText('منى مرشحة').closest('tr') as HTMLElement).getByRole('button', { name: 'تعيين' })).toBeInTheDocument()

  await user.click(screen.getByRole('button', { name: 'إضافة مرشح' }))
  const dialog = await screen.findByRole('dialog', { name: 'إضافة مرشح' })
  await user.type(within(dialog).getByRole('textbox', { name: 'الاسم' }), 'سامي')
  await user.type(within(dialog).getByRole('textbox', { name: 'الوظيفة' }), 'فني')
  await user.type(within(dialog).getByRole('textbox', { name: 'الراتب الشهري' }), '7000')
  await user.type(within(dialog).getByLabelText('تاريخ بداية العمل'), '2027-02-01')
  await user.type(within(dialog).getByLabelText('آخر موعد للرد'), '2027-02-05')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('آخر موعد للرد يجب أن يكون قبل تاريخ بداية العمل أو فيه.')).toBeInTheDocument()
  expect(post).not.toHaveBeenCalled()
  await user.clear(within(dialog).getByLabelText('آخر موعد للرد'))
  await user.type(within(dialog).getByLabelText('آخر موعد للرد'), '2027-01-20')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({
    name_ar: 'سامي', gender: 'male', phone: null, address: null, job_title: 'فني', salary: '7000', start_date: '2027-02-01', reply_by: '2027-01-20', note: null,
  })
})

test('the CEO reads the offers without actions', async () => {
  mockFetch({ [LIST]: () => json(200, { data: { items: [mona] } }) })
  renderWithAuth(<CandidatesPage />, ['candidate.view.all'])
  expect(await screen.findByText('منى مرشحة')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إضافة مرشح' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'تعيين' })).toBeNull()
})
