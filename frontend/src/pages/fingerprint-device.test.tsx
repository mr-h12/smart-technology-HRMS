import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { fingerprintPreview } from '@/lib/fingerprint-import.fixture'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { DeviceLink } from './fingerprint-device'

afterEach(async () => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  await i18n.changeLanguage('ar')
})

const hr = ['attendance.view.all', 'attendance.edit.all']
const status = { enabled: true, configured: true, last_pull_at: '2026-10-05T09:00:00Z', last_success_at: '2026-10-05T09:00:00Z', last_error: null, failures: 0, device_time: '2026-10-05 12:00:10', server_time: '2026-10-05 12:00:00', punches: 857, waiting: 2 }
const waiting = { days: fingerprintPreview.days.filter((d) => d.status === 'conflict' || d.status === 'leave'), unmatched: [] }
const settings = { enabled: true, host: '192.0.2.10', port: 4370, comm_key_set: true, version: 3 }
const sent = (f: ReturnType<typeof vi.fn>) => JSON.parse((f.mock.calls[0] as [string, RequestInit])[1].body as string)

function routes(extra: Record<string, (url: string, init?: RequestInit) => Response> = {}) {
  mockFetch({
    'GET /api/v1/attendance/fingerprint-device': () => json(200, { data: status }),
    'GET /api/v1/attendance/fingerprint-device/waiting': () => json(200, { data: waiting }),
    'GET /api/v1/attendance/fingerprint-device/settings': () => json(200, { data: settings }),
    ...extra,
  })
}

test('HR sees the link state, the device and system clocks, and pulls now', async () => {
  const user = userEvent.setup()
  const pull = vi.fn(() => json(200, { data: status }))
  routes({ 'POST /api/v1/attendance/fingerprint-device/pull': pull })
  renderWithAuth(<DeviceLink />, hr)
  expect(await screen.findByText('متصل')).toBeInTheDocument()
  expect(screen.getByText('2026-10-05 12:00:10')).toHaveAttribute('dir', 'ltr')
  expect(screen.getByText('857')).toBeInTheDocument()
  expect(screen.queryByText('إعدادات جهاز البصمة')).not.toBeInTheDocument() // the Developer's only
  await user.click(screen.getByRole('button', { name: 'سحب الآن' }))
  expect(pull).toHaveBeenCalledTimes(1)
})

test('waiting days are chosen, then replaced or kept with the version HR saw', async () => {
  const user = userEvent.setup()
  const decide = vi.fn(() => json(200, { data: { replaced: 1, kept: 0, errors: [] } }))
  routes({ 'POST /api/v1/attendance/fingerprint-device/waiting': decide })
  renderWithAuth(<DeviceLink />, hr)
  expect(await screen.findByRole('table', { name: 'أيام بصمة تنتظر المراجعة' })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'استبدال المختار' })).toBeDisabled()
  await user.click(screen.getByRole('checkbox', { name: 'اختيار يوم سارة نبيل بتاريخ 2026-09-29' }))
  await user.click(screen.getByRole('button', { name: 'استبدال المختار' }))
  expect(sent(decide)).toEqual({ replace: [{ employee_id: '0193a000-0000-7000-8000-000000000101', date: '2026-09-29', version: 2 }] })
  expect(await screen.findByText('تم: 1 استبدال، 0 إبقاء.')).toBeInTheDocument()
})

test('the Developer sets the device; the key is write only', async () => {
  const user = userEvent.setup()
  const put = vi.fn(() => json(200, { data: { ...settings, version: 4 } }))
  routes({ 'PUT /api/v1/attendance/fingerprint-device/settings': put })
  renderWithAuth(<DeviceLink />, [...hr, 'fingerprint_device.manage.all'])
  const key = await screen.findByLabelText('كلمة سر الاتصال')
  expect(key).toHaveValue('')
  expect(key).toHaveAttribute('placeholder', 'محفوظة، اكتب جديدة لتغييرها')
  await user.click(screen.getByRole('button', { name: 'حفظ' }))
  expect(sent(put)).toEqual({ enabled: true, host: '192.0.2.10', port: 4370, version: 3 }) // no key sent when left empty
  expect(await screen.findByText('تم حفظ الإعدادات.')).toBeInTheDocument()
})
