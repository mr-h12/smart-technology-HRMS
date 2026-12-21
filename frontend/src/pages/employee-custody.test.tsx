import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { Custody, type CustodyItem } from './employee-custody'

afterEach(() => vi.unstubAllGlobals())

const emp = { id: 'e1', name_ar: 'منى مثال' }
const line: CustodyItem = { id: 'c1', kind: 'mobile_line', kind_name_ar: 'خط موبايل', kind_name_en: 'Mobile line', description: 'خط فودافون', identifier: '01001234567', handed_on: '2026-11-01', status: 'held', returned_on: null, return_note: null, note: null, version: 1 }
const laptop: CustodyItem = { ...line, id: 'c2', kind: 'laptop', kind_name_ar: 'لابتوب', description: 'لابتوب', identifier: 'SN-1', status: 'returned', returned_on: '2026-12-01' }
const KINDS = 'GET /api/v1/custody-kinds'
const kinds = { items: [
  { id: 'k1', code: 'mobile_line', name_ar: 'خط موبايل', name_en: 'Mobile line', active: true, version: 1 },
  { id: 'k2', code: 'laptop', name_ar: 'لابتوب', name_en: 'Laptop', active: true, version: 1 },
  { id: 'k3', code: 'k-camera', name_ar: 'كاميرا', name_en: null, active: false, version: 2 },
] }
const PATH = 'GET /api/v1/employees/e1/custody'

test('HR sees what is held and what came back, and records a return', async () => {
  const user = userEvent.setup()
  const ret = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...line, returned_on: '2026-12-07', version: 2 } }))
  mockFetch({ [PATH]: () => json(200, { data: { items: [line, laptop] } }), [KINDS]: () => json(200, { data: kinds }), 'POST /api/v1/employees/e1/custody/c1/return': ret })
  renderWithAuth(<Custody emp={emp} archived={false} />, ['custody.view.all', 'custody.manage.all', 'hr_forms.view.all', 'hr_forms.generate.all'])

  expect(await screen.findByText('معه 1 عهدة لم تُرجع بعد')).toBeInTheDocument()
  expect(screen.getByText('مع الموظف')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'استلام خط موبايل' })).toBeInTheDocument()   // only the line has a receipt
  expect(screen.getAllByRole('button', { name: 'استلام خط موبايل' })).toHaveLength(1)
  expect(screen.getByText('أُعيدت')).toHaveTextContent('أُعيدت 2026-12-01')
  await user.click(screen.getByRole('button', { name: 'إقفال العهدة' }))
  const dialog = await screen.findByRole('dialog', { name: 'إقفال العهدة' })
  await user.type(within(dialog).getByRole('textbox', { name: 'ملاحظة الإرجاع (الحالة)' }), 'سليم')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(ret).toHaveBeenCalled())
  expect(JSON.parse(String(ret.mock.calls[0]?.[1]?.body))).toMatchObject({ status: 'returned', return_note: 'سليم', version: 1 })
})

test('the CEO reads only; an archived employee gets no new item', async () => {
  mockFetch({ [PATH]: () => json(200, { data: { items: [line] } }) })
  renderWithAuth(<Custody emp={emp} archived />, ['custody.view.all'])
  expect(await screen.findByText('معه 1 عهدة لم تُرجع بعد')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'تسليم عهدة' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'إقفال العهدة' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'إرسال للصيانة' })).toBeNull()
})

test('custody has no amount field and a stopped kind is not offered', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { ...line, id: 'c9' } }))
  mockFetch({ [PATH]: () => json(200, { data: { items: [] } }), [KINDS]: () => json(200, { data: kinds }), 'POST /api/v1/employees/e1/custody': post })
  renderWithAuth(<Custody emp={emp} archived={false} />, ['custody.view.all', 'custody.manage.all'])

  await user.click(await screen.findByRole('button', { name: 'تسليم عهدة' }))
  const dialog = await screen.findByRole('dialog', { name: 'تسليم عهدة' })
  const kind = within(dialog).getByRole('combobox', { name: 'النوع' })
  await vi.waitFor(() => expect(within(kind).getAllByRole('option').map((o) => o.textContent)).toEqual(['خط موبايل', 'لابتوب']))
  await user.selectOptions(kind, 'laptop')
  // owner 2026-12-14: custody is things only, so no kind asks for an amount
  expect(within(dialog).queryByRole('textbox', { name: 'المبلغ' })).toBeNull()
  await user.type(within(dialog).getByRole('textbox', { name: 'الوصف' }), 'لابتوب ديل')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  const body = JSON.parse(String(post.mock.calls[0]?.[1]?.body))
  expect(body).toMatchObject({ kind: 'laptop', description: 'لابتوب ديل' })
  expect(body).not.toHaveProperty('amount')
})

test('a lost item needs a reason, and an open one goes to repair', async () => {
  const user = userEvent.setup()
  const ret = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...line, status: 'lost', returned_on: '2026-12-07', version: 2 } }))
  const repair = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...line, status: 'in_repair', version: 2 } }))
  mockFetch({ [PATH]: () => json(200, { data: { items: [line] } }), 'POST /api/v1/employees/e1/custody/c1/return': ret, 'POST /api/v1/employees/e1/custody/c1/repair': repair })
  renderWithAuth(<Custody emp={emp} archived={false} />, ['custody.view.all', 'custody.manage.all'])

  await user.click(await screen.findByRole('button', { name: 'إرسال للصيانة' }))
  await user.click(within(await screen.findByRole('dialog', { name: 'إرسال للصيانة' })).getByRole('button', { name: 'إرسال للصيانة' }))
  await vi.waitFor(() => expect(repair).toHaveBeenCalled())
  expect(JSON.parse(String(repair.mock.calls[0]?.[1]?.body))).toEqual({ in_repair: true, version: 1 })

  await user.click(screen.getByRole('button', { name: 'إقفال العهدة' }))
  const dialog = await screen.findByRole('dialog', { name: 'إقفال العهدة' })
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'الحالة' }), 'lost')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اكتب السبب.')).toBeInTheDocument()
  expect(ret).not.toHaveBeenCalled()
  await user.type(within(dialog).getByRole('textbox', { name: 'السبب' }), 'اتسرق')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(ret).toHaveBeenCalled())
  expect(JSON.parse(String(ret.mock.calls[0]?.[1]?.body))).toMatchObject({ status: 'lost', return_note: 'اتسرق' })
})
