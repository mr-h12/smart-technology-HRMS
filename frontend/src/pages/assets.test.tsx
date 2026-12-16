import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { queryClient } from '@/lib/query'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { type Asset, AssetsPage } from './assets'

afterEach(() => {
  queryClient.clear()
  vi.unstubAllGlobals()
})

const urls = (part: string) => vi.mocked(fetch).mock.calls.map(([u]) => String(u)).filter((u) => u.includes(part))
const laptop: Asset = {
  id: 'c1', kind: 'laptop', kind_name_ar: 'لابتوب', kind_name_en: 'Laptop', description: 'لابتوب ديل', identifier: 'SN-77', handed_on: '2026-06-01',
  status: 'in_repair', returned_on: null, return_note: null, note: null, version: 2, employee: { id: 'e1', code: 12, name_ar: 'منى مثال', name_en: null },
}
const phone: Asset = { ...laptop, id: 'c2', kind: 'mobile_phone', kind_name_ar: 'موبايل', description: 'موبايل', identifier: null, status: 'lost', returned_on: '2026-12-01' }
const page = () => json(200, { data: [laptop, phone], meta: { counts: { held: 3, in_repair: 1, returned: 0, lost: 1, retired: 0 }, pagination: { page: 1, per_page: 25, total: 2, total_pages: 1, has_next_page: false, has_previous_page: false } } })
const kinds = () => json(200, { data: { items: [{ id: 'k1', code: 'laptop', name_ar: 'لابتوب', name_en: 'Laptop', active: true, version: 1 }] } })

test('lists every item with its employee and status, and the filters go to the query', async () => {
  const user = userEvent.setup()
  mockFetch({ 'GET /api/v1/custody': page, 'GET /api/v1/custody-kinds': kinds })
  renderWithAuth(<AssetsPage />, ['custody.view.all'])

  const table = await screen.findByRole('table', { name: 'العهد' })
  expect(within(table).getByRole('link', { name: /لابتوب ديل/ })).toHaveAttribute('href', '/employees/e1?tab=custody')
  expect(within(table).getByText('في الصيانة')).toBeInTheDocument()
  expect(within(table).getByText('ضاعت أو اتلفت')).toHaveTextContent('ضاعت أو اتلفت 2026-12-01')
  expect(screen.getByRole('button', { name: 'مع الموظف 3' })).toHaveAttribute('aria-pressed', 'false')

  await user.click(screen.getByRole('button', { name: 'ضاعت أو اتلفت 1' }))
  expect(urls('/custody?').at(-1)).toBe('/api/v1/custody?status=lost&page=1&per_page=25')
  await user.selectOptions(screen.getByRole('combobox', { name: 'النوع' }), 'laptop')
  expect(urls('/custody?').at(-1)).toBe('/api/v1/custody?kind=laptop&status=lost&page=1&per_page=25')
})

test('HR hands a new item from the page after picking the employee', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { ...laptop, id: 'c9', status: 'held' } }))
  mockFetch({
    'GET /api/v1/custody': page, 'GET /api/v1/custody-kinds': kinds,
    'GET /api/v1/employees': () => json(200, { data: [{ id: 'e9', code: 19, name_ar: 'كريم مثال', name_en: null }], meta: { pagination: { page: 1, per_page: 20, total: 1, total_pages: 1, has_next_page: false, has_previous_page: false } } }),
    'POST /api/v1/employees/e9/custody': post,
  })
  renderWithAuth(<AssetsPage />, ['custody.view.all', 'custody.manage.all'])

  await user.click(await screen.findByRole('button', { name: 'تسليم عهدة' }))
  const dialog = await screen.findByRole('dialog', { name: 'تسليم عهدة' })
  await user.type(within(dialog).getByRole('textbox', { name: 'الوصف' }), 'لابتوب لينوفو')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  expect(await within(dialog).findByText('اختار الموظف.')).toBeInTheDocument()   // the employee comes first
  await user.click(within(dialog).getByRole('combobox', { name: 'الموظف' }))
  await user.click(await within(dialog).findByRole('option', { name: /كريم مثال/ }))
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'النوع' }), 'laptop')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ kind: 'laptop', description: 'لابتوب لينوفو' })
})

test('the CEO reads the page with no hand-over button', async () => {
  mockFetch({ 'GET /api/v1/custody': page, 'GET /api/v1/custody-kinds': kinds })
  renderWithAuth(<AssetsPage />, ['custody.view.all'])
  await screen.findByRole('table', { name: 'العهد' })
  expect(screen.queryByRole('button', { name: 'تسليم عهدة' })).toBeNull()
})

test('without the permission the page is not found', () => {
  mockFetch({})
  renderWithAuth(<AssetsPage />, [])
  expect(urls('/custody')).toEqual([])
})
