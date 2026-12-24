import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import ar from '@/locales/ar.json'
import { AuditPage, device, EVENTS } from './audit'

const user = userEvent.setup()

beforeEach(() => localStorage.clear())
afterEach(() => {
  vi.unstubAllGlobals()
  return i18n.changeLanguage('ar')
})

test('filters become the query string and times show in Cairo', async () => {
  const list = vi.fn<(url: string) => Response>(() => json(200, { data: [{ id: 'a1', event: 'CREATED', entity_type: 'sites', entity_id: 's1', occurred_at: '2026-10-16T22:30:00Z', user: { id: 'u1', name: 'منى' }, old_values: null, new_values: { name_ar: 'سموحة' } }], meta: { pagination } }))
  mockFetch({ 'GET /api/v1/audit-log': list, 'GET /api/v1/users': () => json(200, { data: [{ id: 'u1', name: 'منى' }], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all', 'user.view.all'])
  await i18n.changeLanguage('en')
  expect(await screen.findByText(/10\/17\/26, 1:30:00/)).toBeInTheDocument()
  await user.selectOptions(screen.getByLabelText('User'), 'u1')
  await user.type(screen.getByLabelText('From'), '2026-10-17')
  await waitFor(() => expect(String(list.mock.lastCall?.[0])).toContain('user_id=u1'))
  expect(String(list.mock.lastCall?.[0])).toContain('from=2026-10-17')
})

test('without user.view there is no actor filter and no account list call', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  expect(await screen.findByLabelText('نوع السجل')).toBeInTheDocument()
  expect(screen.queryByLabelText('المنفِّذ')).toBeNull()
  expect(within(screen.getByLabelText('نوع السجل')).getByRole('option', { name: 'الكل' })).toBeInTheDocument()
  expect(vi.mocked(fetch).mock.calls.some(([u]) => String(u).includes('/users'))).toBe(false)
})

const entry = (over: Record<string, unknown>) => ({ id: 'a1', event: 'UPDATED', entity_type: 'sites', entity_id: 's1', occurred_at: '2026-10-16T22:30:00Z', user: { id: 'u1', name: 'منى' }, old_values: null, new_values: null, ...over })

test('details sheet shows previous and new values side by side', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ event: 'CREATED', new_values: { name_ar: 'سموحة', meta: { a: 1 } } })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.click(await screen.findByRole('button', { name: 'عرض التفاصيل' }))
  const sheet = await screen.findByRole('dialog')
  const before = within(sheet).getByRole('region', { name: 'القيمة السابقة' })
  const after = within(sheet).getByRole('region', { name: 'القيمة الجديدة' })
  expect(within(before).getByText('name_ar')).toBeInTheDocument()
  expect(within(before).getAllByText('—')).toHaveLength(2)
  expect(within(after).getByText('سموحة')).toBeInTheDocument()
  expect(within(after).getByText('{ "a": 1 }')).toBeInTheDocument()
  expect(sheet).not.toHaveTextContent('null')
  expect(sheet).not.toHaveTextContent('[object Object]')
})

test('details sheet renders null fields as a dash and nested nulls as JSON text', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ old_values: { name_ar: null, rule: { share: null } }, new_values: { name_ar: 'سموحة', rule: { share: '0.5' }, active: true } })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.click(await screen.findByRole('button', { name: 'عرض التفاصيل' }))
  const sheet = await screen.findByRole('dialog')
  const before = within(sheet).getByRole('region', { name: 'القيمة السابقة' })
  const after = within(sheet).getByRole('region', { name: 'القيمة الجديدة' })
  expect(within(before).getByText('{ "share": null }')).toBeInTheDocument()
  expect(within(before).getAllByText('—')).toHaveLength(2) // name_ar: null, active: missing
  expect(within(after).getByText('{ "share": "0.5" }')).toBeInTheDocument()
  expect(within(after).getByText('true')).toBeInTheDocument()
  expect(sheet).not.toHaveTextContent('[object Object]')
})

test('an empty string value shows as quotes and objects are indented', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ old_values: { note: '' }, new_values: { note: 'x', perms: ['a', 'b'] } })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.click(await screen.findByRole('button', { name: 'عرض التفاصيل' }))
  const sheet = await screen.findByRole('dialog')
  expect(within(within(sheet).getByRole('region', { name: 'القيمة السابقة' })).getByText('""')).toBeInTheDocument()
  expect(within(sheet).getByText(/"a",\s*"b"/).textContent).toBe('[\n  "a",\n  "b"\n]')
})

test('an entry with no values on either side still opens, with a dash in each section', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ event: 'LOGOUT', entity_type: 'users' })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.click(await screen.findByRole('button', { name: 'عرض التفاصيل' }))
  const sheet = await screen.findByRole('dialog')
  for (const name of ['القيمة السابقة', 'القيمة الجديدة']) expect(within(within(sheet).getByRole('region', { name })).getByText('—')).toBeInTheDocument()
})

test('without user.view the rows still show and there is no error banner', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ event: 'DELETED' })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  expect(await screen.findByText('حذف')).toBeInTheDocument()
  expect(screen.queryByRole('alert')).toBeNull()
})

test('clear filters resets the query and the page', async () => {
  const list = vi.fn<(url: string) => Response>(() => json(200, { data: [entry({})], meta: { pagination: { ...pagination, total: 45, total_pages: 3, has_next_page: true } } }))
  mockFetch({ 'GET /api/v1/audit-log': list })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.click(await screen.findByRole('button', { name: 'التالي' }))
  await waitFor(() => expect(String(list.mock.lastCall?.[0])).toContain('page=2'))
  expect(String(list.mock.lastCall?.[0])).toContain('per_page=20')
  expect(screen.queryByRole('button', { name: 'مسح عوامل التصفية' })).toBeNull()
  await user.selectOptions(screen.getByLabelText('نوع السجل'), 'sites')
  await waitFor(() => expect(String(list.mock.lastCall?.[0])).toMatch(/entity_type=sites.*page=1|page=1.*entity_type=sites/))
  await user.click(screen.getByRole('button', { name: 'مسح عوامل التصفية' }))
  // back on the first query, which the cache answers without a new request
  expect(screen.getByLabelText('نوع السجل')).toHaveValue('')
  expect(screen.getByText('صفحة 1 من 3')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'مسح عوامل التصفية' })).toBeNull()
  expect(String(list.mock.calls[0][0])).not.toContain('entity_type')
})

test('each entry is a row of the audit table whose phone card labels the actor and, for a record with no name, its id', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ entity_id: 'abc-123' })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  const table = await screen.findByRole('table', { name: 'سجل التدقيق' })
  const row = within(table).getAllByRole('row')[1]
  const actor = within(row).getAllByRole('cell').find((c) => c.textContent?.includes('منى'))!
  expect(within(actor).getByText('المنفِّذ')).toHaveAttribute('aria-hidden', 'true')
  expect(within(row).getByText('يخص')).toBeInTheDocument()
  expect(within(row).getByText('abc-123')).toBeInTheDocument()
})

test('an entry made while viewing as another account names that account under the actor', async () => {
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ id: 'a1', on_behalf_of: { id: 'u2', name: 'سارة' } }), entry({ id: 'a2', on_behalf_of: null })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  const rows = within(await screen.findByRole('table', { name: 'سجل التدقيق' })).getAllByRole('row')
  expect(within(rows[1]).getByText('نيابة عن سارة')).toBeInTheDocument()
  expect(rows[2]).not.toHaveTextContent('نيابة عن')
})

test('an entry names the employee and the day it is about, and its details the address and device', async () => {
  const ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'
  mockFetch({ 'GET /api/v1/audit-log': () => json(200, { data: [entry({ entity_type: 'attendance_days', entity_id: 'abc-123', subject: { name: 'أحمد علي', code: '17', date: '2026-12-03' }, ip_address: '10.0.0.7', user_agent: ua })], meta: { pagination } }) })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  const row = within(await screen.findByRole('table', { name: 'سجل التدقيق' })).getAllByRole('row')[1]
  expect(within(row).getByText('أحمد علي')).toBeInTheDocument()
  expect(within(row).getByText('17 · 2026-12-03')).toBeInTheDocument()
  expect(row).not.toHaveTextContent('abc-123')
  await user.click(within(row).getByRole('button', { name: 'عرض التفاصيل' }))
  const sheet = await screen.findByRole('dialog')
  expect(within(sheet).getByText('10.0.0.7')).toBeInTheDocument()
  expect(within(sheet).getByText('Chrome · Windows')).toBeInTheDocument()
})

test('the event filter asks for every sign-in and sign-out, and each choice has its words', async () => {
  const list = vi.fn<(url: string) => Response>(() => json(200, { data: [], meta: { pagination } }))
  mockFetch({ 'GET /api/v1/audit-log': list })
  renderWithAuth(<AuditPage />, ['audit_log.view.all'])
  await user.selectOptions(await screen.findByLabelText('الحدث'), 'كل الدخول والخروج')
  await waitFor(() => expect(String(list.mock.lastCall?.[0])).toContain('event=SIGN_INS'))
  expect([...EVENTS].sort()).toEqual(Object.keys(ar.audit.event).sort())
})

test.each([
  ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1', 'Safari · iPhone'],
  ['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36', 'Chrome · Android'],
  ['Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/130.0 Safari/537.36 Edg/130.0', 'Edge · Windows'],
  ['curl/8.7.1', 'curl/8.7.1'],
  [null, '—'],
])('the device of %s reads %s', (ua, name) => expect(device(ua)).toBe(name))
