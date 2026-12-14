import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { WarningTemplatesTab } from './warning-templates'

afterEach(() => vi.unstubAllGlobals())

const LIST = 'GET /api/v1/warning-templates'
const rows = { items: [{ id: 't1', title: 'تأخير متكرر', body: 'تأخر عن مواعيد العمل أكثر من ثلاث مرات.', active: true, version: 1 }] }

test('HR adds a ready-made text and stops one', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 't9', title: 'غياب', body: 'غياب بدون إذن مسبق.', active: true, version: 1 } }))
  const patch = vi.fn((_url: string, _init?: RequestInit) => json(200, { data: { ...rows.items[0], active: false, version: 2 } }))
  mockFetch({ [LIST]: () => json(200, { data: rows }), 'POST /api/v1/warning-templates': post, 'PATCH /api/v1/warning-templates/t1': patch })
  renderWithAuth(<WarningTemplatesTab />, ['warning.view.all', 'warning.manage.all'])

  expect(await screen.findByText('تأخير متكرر')).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'إضافة نص' }))
  const dialog = await screen.findByRole('dialog', { name: 'إضافة نص' })
  await user.type(within(dialog).getByRole('textbox', { name: 'المخالفة' }), 'غياب')
  await user.type(within(dialog).getByRole('textbox', { name: 'نص الإنذار' }), 'غياب بدون إذن مسبق.')
  await user.click(within(dialog).getByRole('button', { name: 'حفظ' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ title: 'غياب', body: 'غياب بدون إذن مسبق.' })

  const row = screen.getByText('تأخير متكرر').closest('tr') as HTMLElement
  await user.click(within(row).getByRole('button'))
  await user.click(await screen.findByRole('menuitem', { name: 'إيقاف' }))
  await vi.waitFor(() => expect(patch).toHaveBeenCalled())
  expect(JSON.parse(String(patch.mock.calls[0]?.[1]?.body))).toEqual({ active: false, version: 1 })
})
