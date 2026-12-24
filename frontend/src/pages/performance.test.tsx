import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Criterion, type Cycle, PerformancePage, type Review, type RosterRow } from './performance'

afterEach(() => vi.unstubAllGlobals())
beforeEach(() => queryClient.clear())

const cycle: Cycle = { id: 'c1', year: 2026, half: 2, start: '2026-07-01', end: '2026-12-31', status: 'open', approved: 0, submitted: 1, version: 1 }
const criteria: Criterion[] = [
  { id: 'k1', name_ar: 'الالتزام بالمواعيد', name_en: null, sort: 1, active: true, version: 1 },
  { id: 'k2', name_ar: 'جودة الشغل', name_en: null, sort: 2, active: true, version: 1 },
  { id: 'k3', name_ar: 'معيار قديم', name_en: null, sort: 3, active: false, version: 2 },
]
const review = (over: Partial<Review>): Review => ({
  id: 'r1', employee_id: 'e1', status: 'draft', scores: [{ criterion_id: 'k1', name_ar: 'الالتزام بالمواعيد', name_en: null, score: 4 }, { criterion_id: 'k2', name_ar: 'جودة الشغل', name_en: null, score: 5 }],
  score: '4.50', note: null, return_reason: null, edit_reason: null, rater_id: 'm1', rater_name: 'مدير الموقع', version: 2, ...over,
})
const emp = (id: string, name: string, code: number, type = 'permanent_worker') => ({ id, code, name_ar: name, name_en: null, type })
const roster = (items: RosterRow[]) => () => json(200, { data: { cycle: { ...cycle, reference_date: '2026-12-15' }, items } })
const base = (items: RosterRow[]) => ({
  'GET /api/v1/performance/cycles': () => json(200, { data: { items: [cycle] } }),
  'GET /api/v1/performance/cycles/c1/roster': roster(items),
  'GET /api/v1/performance/criteria': () => json(200, { data: { items: criteria } }),
})
const row = (name: string) => screen.getByText(name).closest('tr') as HTMLElement
const menu = async (name: string) => {
  await userEvent.setup().click(within(row(name)).getByRole('button', { name: 'الإجراءات' }))
  return (await screen.findAllByRole('menuitem')).map((m) => m.textContent)
}

test('the site manager rates the employees they reach and sends the draft to HR', async () => {
  const user = userEvent.setup()
  const put = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: review({ employee_id: 'e2', version: 1 }) }))
  const submit = vi.fn(() => json(200, { data: review({ status: 'submitted', version: 3 }) }))
  mockFetch({
    ...base([
      { employee: emp('e1', 'عامل مسودة', 11), review: review({}), rated_by_other: false },
      { employee: emp('e2', 'عامل جديد', 12, 'engineer'), review: null, rated_by_other: false },
      { employee: emp('e3', 'عامل قيّمته HR', 13), review: null, rated_by_other: true },
    ]),
    'PUT /api/v1/performance/cycles/c1/reviews/e2': put,
    'POST /api/v1/performance/reviews/r1/submit': submit,
  })
  renderWithAuth(<PerformancePage />, ['performance.rate.own'])

  expect(await screen.findByText('قيّمه شخص آخر')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'فتح دورة' })).toBeNull()
  expect(await menu('عامل مسودة')).toEqual(['عرض التقييم', 'تعديل التقييم', 'إرسال للموارد البشرية'])
  await user.click(screen.getByRole('menuitem', { name: 'إرسال للموارد البشرية' }))
  await vi.waitFor(() => expect(submit).toHaveBeenCalled())
  expect(within(row('عامل قيّمته HR')).queryByRole('button', { name: 'الإجراءات' })).toBeNull()

  await user.click(within(row('عامل جديد')).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'تقييم' }))
  const dialog = await screen.findByRole('dialog', { name: 'تقييم' })
  expect(within(dialog).queryByRole('combobox', { name: 'معيار قديم' })).toBeNull()   // a stopped criterion leaves new reviews
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'الالتزام بالمواعيد' }), '3')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اختر درجة.')).toBeInTheDocument()
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'جودة الشغل' }), '4')
  expect(within(dialog).getByText('3.50')).toBeInTheDocument()
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(put).toHaveBeenCalled())
  expect(JSON.parse(String(put.mock.calls[0]?.[1]?.body))).toEqual({ scores: { k1: 3, k2: 4 }, note: null })
})

test('HR approves or returns a submitted review and gives a reason to change an approved one', async () => {
  const user = userEvent.setup()
  const back = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: review({ status: 'returned' }) }))
  const put = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: review({ status: 'approved' }) }))
  mockFetch({
    ...base([
      { employee: emp('e1', 'عامل مبعوت', 11), review: review({ status: 'submitted' }), rated_by_other: false },
      { employee: emp('e4', 'موظف معتمد', 14, 'office'), review: review({ id: 'r4', employee_id: 'e4', status: 'approved', rater_name: 'HR', version: 5 }), rated_by_other: false },
    ]),
    'POST /api/v1/performance/reviews/r1/return': back,
    'PUT /api/v1/performance/cycles/c1/reviews/e4': put,
  })
  renderWithAuth(<PerformancePage />, ['performance.view.all', 'performance.manage.all'])

  expect(await screen.findByText('عامل مبعوت')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'قفل الدورة' })).toBeInTheDocument()
  expect(await menu('عامل مبعوت')).toEqual(['عرض التقييم', 'تعديل التقييم', 'اعتماد', 'إرجاع للتعديل'])
  await user.click(screen.getByRole('menuitem', { name: 'إرجاع للتعديل' }))
  let dialog = await screen.findByRole('dialog', { name: 'إرجاع للتعديل' })
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اكتب السبب.')).toBeInTheDocument()
  await user.type(within(dialog).getByRole('textbox', { name: 'السبب' }), 'راجع السلامة')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(back).toHaveBeenCalled())
  expect(JSON.parse(String(back.mock.calls[0]?.[1]?.body))).toEqual({ reason: 'راجع السلامة', version: 2 })

  await user.click(within(row('موظف معتمد')).getByRole('button', { name: 'الإجراءات' }))
  await user.click(await screen.findByRole('menuitem', { name: 'تعديل التقييم' }))
  dialog = await screen.findByRole('dialog', { name: 'تعديل التقييم' })
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اكتب سبب تعديل تقييم معتمد.')).toBeInTheDocument()
  await user.type(within(dialog).getByRole('textbox', { name: 'سبب التعديل' }), 'غياب')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(put).toHaveBeenCalled())
  expect(JSON.parse(String(put.mock.calls[0]?.[1]?.body))).toEqual({ scores: { k1: 4, k2: 5 }, note: null, version: 5, edit_reason: 'غياب' })
})

test('the CEO reads the reviews without actions', async () => {
  mockFetch(base([{ employee: emp('e1', 'عامل معتمد', 11), review: review({ status: 'approved' }), rated_by_other: false }]))
  renderWithAuth(<PerformancePage />, ['performance.view.all'])
  expect(await screen.findByText('4.50')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'فتح دورة' })).toBeNull()
  expect(await menu('عامل معتمد')).toEqual(['عرض التقييم'])
})

test('criteria that fail to load say so instead of opening nothing', async () => {
  const user = userEvent.setup()
  mockFetch({ ...base([{ employee: emp('e3', 'عامل جديد', 13), review: null, rated_by_other: false }]), 'GET /api/v1/performance/criteria': () => json(403, { error: { code: 'permission_denied', message: 'تعذّر التحميل' } }) })
  renderWithAuth(<PerformancePage />, ['performance.view.own', 'performance.rate.own'])
  await user.click(within(await screen.findByRole('row', { name: /عامل جديد/ })).getByRole('button', { name: 'الإجراءات' }))
  await user.click((await screen.findAllByRole('menuitem'))[0])
  expect(await within(await screen.findByRole('dialog')).findByText(/تعذّر التحميل/)).toBeInTheDocument()
})
