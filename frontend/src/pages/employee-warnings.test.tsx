import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { Warnings } from './employee-warnings'

afterEach(() => vi.unstubAllGlobals())

const emp = { id: 'e1', name_ar: 'منى مثال' }
const PATH = 'GET /api/v1/employees/e1/warnings'

test('HR writes a warning and its text is sent as typed', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'w1', issued_on: '2026-12-07', body: 'x', version: 1 } }))
  mockFetch({ [PATH]: () => json(200, { data: { items: [] } }), 'GET /api/v1/warning-templates': () => json(200, { data: { items: [] } }), 'POST /api/v1/employees/e1/warnings': post })
  renderWithAuth(<Warnings emp={emp} archived={false} />, ['warning.view.all', 'warning.manage.all'])

  expect(await screen.findByText('لا توجد إنذارات لهذا الموظف')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'إنذار جديد' }))
  const dialog = await screen.findByRole('dialog', { name: 'إنذار جديد' })
  await user.type(within(dialog).getByRole('textbox', { name: 'نص الإنذار (المخالفة وما هو مطلوب من الموظف)' }), 'تأخر عن العمل ثلاثة أيام متتالية دون إذن')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ body: 'تأخر عن العمل ثلاثة أيام متتالية دون إذن' })
})

test('the CEO reads and opens the form, with no write', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { items: [{ id: 'w1', issued_on: '2026-09-23', body: 'نص', version: 1 }] } }) })
  renderWithAuth(<Warnings emp={emp} archived={false} />, ['warning.view.all', 'hr_forms.view.all'])
  expect(await screen.findByRole('button', { name: 'نموذج إنذار' })).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إنذار جديد' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'حذف' })).toBeNull()
})

test('picking a ready-made violation fills the text, which stays editable', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'w1', issued_on: '2026-12-07', body: 'x', version: 1 } }))
  const templates = { items: [
    { id: 't1', title: 'تأخير متكرر', body: 'تأخر عن مواعيد العمل أكثر من ثلاث مرات.', active: true, version: 1 },
    { id: 't2', title: 'قديم', body: 'نص قديم موقوف لا يظهر.', active: false, version: 2 },
  ] }
  mockFetch({ [PATH]: () => json(200, { data: { items: [] } }), 'GET /api/v1/warning-templates': () => json(200, { data: templates }), 'POST /api/v1/employees/e1/warnings': post })
  renderWithAuth(<Warnings emp={emp} archived={false} />, ['warning.view.all', 'warning.manage.all'])

  await user.click(await screen.findByRole('button', { name: 'إنذار جديد' }))
  const dialog = await screen.findByRole('dialog', { name: 'إنذار جديد' })
  const pick = await within(dialog).findByRole('combobox', { name: 'نوع المخالفة' })
  expect(within(pick).getAllByRole('option').map((o) => o.textContent)).toEqual(['نص حر', 'تأخير متكرر'])
  await user.selectOptions(pick, 't1')
  const body = within(dialog).getByRole('textbox', { name: 'نص الإنذار (المخالفة وما هو مطلوب من الموظف)' })
  expect(body).toHaveValue('تأخر عن مواعيد العمل أكثر من ثلاث مرات.')
  await user.type(body, ' وتم التنبيه شفهياً.')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ issued_on: expect.any(String), body: 'تأخر عن مواعيد العمل أكثر من ثلاث مرات. وتم التنبيه شفهياً.' })
})
