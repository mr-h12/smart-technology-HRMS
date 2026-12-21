import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { Messages } from './employee-messages'
import { MessagesPage } from './messages'

afterEach(() => vi.unstubAllGlobals())

const emp = { id: 'e1', name_ar: 'منى مثال', phone: '01012345678' }
const PATH = 'GET /api/v1/employees/e1/messages'

test('a kind fills its starter text, and sending logs the message then opens WhatsApp', async () => {
  const user = userEvent.setup()
  const open = vi.spyOn(window, 'open').mockReturnValue(null)
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { id: 'm1', wa_url: 'https://wa.me/201012345678?text=x' } }))
  mockFetch({ [PATH]: () => json(200, { data: { items: [] } }), 'POST /api/v1/employees/e1/messages': post })
  renderWithAuth(<Messages emp={emp} archived={false} />, ['message.view.all', 'message.send.all'])

  await user.click(await screen.findByRole('button', { name: 'رسالة جديدة' }))
  const dialog = await screen.findByRole('dialog', { name: 'رسالة واتساب' })
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'نوع الرسالة' }), 'congratulation')
  expect(within(dialog).getByRole('textbox', { name: 'نص الرسالة' })).toHaveValue('مبروك يا {الاسم}، خالص التهاني من إدارة سمارت تكنولوجي.')
  await user.click(within(dialog).getByRole('button', { name: 'سجّل وافتح واتساب' }))
  await vi.waitFor(() => expect(open).toHaveBeenCalledWith('https://wa.me/201012345678?text=x', '_blank', 'noopener,noreferrer'))
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ kind: 'congratulation' })
  open.mockRestore()
})

test('the group page sends to the picked employees and skips those without a number', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { batch_id: 'b1', sent: [{ id: 'm1', name_ar: 'منى مثال', phone: '01012345678', wa_url: 'https://wa.me/x' }], skipped: [] } }))
  mockFetch({
    'GET /api/v1/sites': () => json(200, { data: [] }),
    'GET /api/v1/employees': () => json(200, { data: [emp, { id: 'e2', name_ar: 'بلا رقم', phone: null }] }),
    'POST /api/v1/messages/group': post,
  })
  renderWithAuth(<MessagesPage />, ['message.send.all'])
  expect(await screen.findByRole('checkbox', { name: 'بلا رقم' })).toBeDisabled()
  await user.click(screen.getByRole('checkbox', { name: 'منى مثال' }))
  await user.click(screen.getByRole('button', { name: 'رسالة لموظف واحد' }))
  const dialog = await screen.findByRole('dialog')
  await user.type(within(dialog).getByRole('textbox', { name: 'نص الرسالة' }), 'اجتماع غدًا')
  await user.click(within(dialog).getByRole('button', { name: 'سجّل الرسائل' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toMatchObject({ employee_ids: ['e1'], body: 'اجتماع غدًا' })
  expect(await screen.findByText('سُجّلت رسالة واحدة')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'فتح واتساب' })).toBeInTheDocument()
})

test('HR sends the payslips of an approved period, and an overridden net is named', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { batch_id: 'b2', sent: [{ id: 'm2', kind: 'payslip', name_ar: 'منى مثال', phone: '01012345678', wa_url: 'https://wa.me/y' }], skipped: [{ id: 'e3', name_ar: 'كريم', reason: 'net_overridden' }] } }))
  mockFetch({
    'GET /api/v1/sites': () => json(200, { data: [] }),
    'GET /api/v1/employees': () => json(200, { data: [emp] }),
    'GET /api/v1/messages/payslips/periods': () => json(200, { data: { items: [{ group: 'engineer', start: '2026-09-26', end: '2026-10-25' }] } }),
    'POST /api/v1/messages/payslips': post,
  })
  renderWithAuth(<MessagesPage />, ['message.send.all', 'payroll.view.all'])
  await user.click(await screen.findByRole('button', { name: 'إرسال المفردات' }))
  const dialog = await screen.findByRole('dialog', { name: 'إرسال مفردات المرتب' })
  expect(within(dialog).getByRole('combobox', { name: 'فترة المرتبات' })).toHaveTextContent('2026-09-26 → 2026-10-25')
  await user.click(within(dialog).getByRole('button', { name: 'سجّل الرسائل' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(JSON.parse(String(post.mock.calls[0]?.[1]?.body))).toEqual({ group: 'engineer', period_start: '2026-09-26', idempotency_key: expect.stringMatching(/^[0-9a-f-]{36}$/) })
  expect(await screen.findByText('سُجّلت رسالة واحدة')).toBeInTheDocument()
  expect(screen.getByText(/عُدِّل الصافي يدويًا/)).toHaveTextContent('كريم')
  expect(screen.queryByRole('button', { name: 'نسخ النص' })).toBeNull()   // each payslip has its own text
})

test('without payroll access the payslip section is not shown', async () => {
  mockFetch({ 'GET /api/v1/sites': () => json(200, { data: [] }), 'GET /api/v1/employees': () => json(200, { data: [emp] }) })
  renderWithAuth(<MessagesPage />, ['message.send.all'])
  await screen.findByRole('checkbox', { name: 'منى مثال' })
  expect(screen.queryByRole('button', { name: 'إرسال المفردات' })).toBeNull()
})

test('HR emails the payslips: the email route, queued statuses and those without an email named', async () => {
  const user = userEvent.setup()
  const post = vi.fn((_url: string, _init?: RequestInit) => json(201, { data: { batch_id: 'b3', sent: [{ id: 'm3', kind: 'payslip', channel: 'email', name_ar: 'منى مثال', phone: null, email: 'mona@example.test', status: 'queued' }], skipped: [{ id: 'e4', name_ar: 'سامي', reason: 'no_email' }] } }))
  mockFetch({
    'GET /api/v1/sites': () => json(200, { data: [] }),
    'GET /api/v1/employees': () => json(200, { data: [emp] }),
    'GET /api/v1/messages/payslips/periods': () => json(200, { data: { items: [{ group: 'engineer', start: '2026-09-26', end: '2026-10-25', emailed: 3 }] } }),
    'POST /api/v1/messages/payslips/email': post,
  })
  renderWithAuth(<MessagesPage />, ['message.send.all', 'payroll.view.all'])
  await user.click(await screen.findByRole('button', { name: 'إرسال المفردات' }))
  const dialog = await screen.findByRole('dialog', { name: 'إرسال مفردات المرتب' })
  expect(within(dialog).queryByRole('alert')).toBeNull()   // WhatsApp: no warning
  await user.selectOptions(within(dialog).getByRole('combobox', { name: 'طريقة الإرسال' }), 'email')
  expect(within(dialog).getByText(/ومعها ملف المفردات/)).toBeInTheDocument()
  expect(within(dialog).getByRole('alert')).toHaveTextContent('من قبل إلى 3 موظف')
  await user.click(within(dialog).getByRole('button', { name: 'سجّل الرسائل' }))
  await vi.waitFor(() => expect(post).toHaveBeenCalled())
  expect(await screen.findByText('mona@example.test')).toBeInTheDocument()
  expect(screen.getByText('في الانتظار')).toBeInTheDocument()
  expect(screen.getByText(/ليس لهم بريد إلكتروني/)).toHaveTextContent('سامي')
  expect(screen.queryByRole('button', { name: 'نسخ الأرقام' })).toBeNull()
  expect(screen.queryByRole('button', { name: 'فتح واتساب' })).toBeNull()
})
