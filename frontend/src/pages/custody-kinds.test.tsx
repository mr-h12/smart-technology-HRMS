import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { CustodyKindsTab } from './custody-kinds'

afterEach(() => vi.unstubAllGlobals())

const LIST = 'GET /api/v1/custody-kinds'
const kinds = { items: [
  { id: 'k1', code: 'laptop', name_ar: 'لابتوب', name_en: 'Laptop', active: true, version: 1 },
  { id: 'k3', code: 'k-camera', name_ar: 'كاميرا', name_en: null, active: false, version: 2 },
] }

test('HR adds a kind and stops one in use', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'k9', code: 'k-9', name_ar: 'طابعة', name_en: null, active: true, version: 1 } }))
  const patch = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...kinds.items[0], active: false, version: 2 } }))
  mockFetch({ [LIST]: () => json(200, { data: kinds }), 'POST /api/v1/custody-kinds': post, 'PATCH /api/v1/custody-kinds/k1': patch })
  renderWithAuth(<CustodyKindsTab />, ['custody.view.all', 'custody.manage.all'])

  expect(await screen.findByText('كاميرا')).toBeInTheDocument()
  expect(screen.getByText('موقوف')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'إضافة نوع' }))
  const dialog = await screen.findByRole('dialog', { name: 'إضافة نوع' })
  await user.type(within(dialog).getByRole('textbox', { name: 'الاسم بالعربية' }), ' طابعة ')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ name_ar: 'طابعة', name_en: null })

  const row = screen.getByText('لابتوب').closest('tr') as HTMLElement
  await user.click(within(row).getByRole('button'))
  await user.click(await screen.findByRole('menuitem', { name: 'إيقاف' }))
  await vi.waitFor(() => expect(patch).toHaveBeenCalled())
  expect(JSON.parse(String(patch.mock.calls[0]?.[1]?.body))).toEqual({ active: false, version: 1 })
})

test('the CEO reads the list without actions', async () => {
  mockFetch({ [LIST]: () => json(200, { data: kinds }) })
  renderWithAuth(<CustodyKindsTab />, ['custody.view.all'])
  expect(await screen.findByText('لابتوب')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'إضافة نوع' })).toBeNull()
})
