import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { Onboarding } from './employee-onboarding'

afterEach(() => vi.unstubAllGlobals())

const emp = { id: 'e1', name_ar: 'سارة مثال' }
const PATH = 'GET /api/v1/employees/e1/probation'

test('HR extends the probation, and the end date is asked only then', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'p1' } }))
  mockFetch({ [PATH]: () => json(200, { data: { hire_date: '2026-09-01', ends_on: '2026-11-30', review: null } }), 'POST /api/v1/employees/e1/probation': post })
  renderWithAuth(<Onboarding emp={emp} archived={false} />, ['probation.view.all', 'probation.decide.all'])

  expect(await screen.findByText('لم يُقرَّر بعد')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'تسجيل قرار التجربة' }))
  const dialog = await screen.findByRole('dialog', { name: 'تقييم فترة التجربة' })
  expect(within(dialog).queryByLabelText('تمديد التجربة حتى')).toBeNull()
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'القرار' }), 'extended')
  await user.type(within(dialog).getByLabelText('تمديد التجربة حتى'), '2026-12-30')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ outcome: 'extended', decided_on: '2026-11-30', extended_to: '2026-12-30' })
})

test('the CEO reads the decision and prints no offer without the forms permission', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { hire_date: '2026-09-01', ends_on: '2026-11-30', review: { id: 'p1', outcome: 'confirmed', decided_on: '2026-11-30', extended_to: null, note: null, version: 1 } } }) })
  renderWithAuth(<Onboarding emp={emp} archived={false} />, ['probation.view.all'])
  expect(await screen.findByText('تثبيت')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'تعديل القرار' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'خطاب قبول توظيف' })).toBeNull()
})
