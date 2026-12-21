import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { fingerprintConfirmResult, fingerprintEmptyPreview, fingerprintPreview } from '@/lib/fingerprint-import.fixture'
import { json, mockFetch, renderWithAuth } from '@/test-utils'
import { FingerprintImportTab } from './fingerprint-import'

afterEach(async () => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  await i18n.changeLanguage('ar')
})

const perms = ['attendance.view.all', 'attendance.edit.all']
const PREVIEW = 'POST /api/v1/attendance/fingerprint-import/preview'
const CONFIRM = 'POST /api/v1/attendance/fingerprint-import/confirm'
const xlsx = (name = 'سحب بصمه.xlsx', size = 2) => new File(['P'.repeat(size)], name, { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
const sent = (f: ReturnType<typeof vi.fn>, i = 0) => (f.mock.calls[i] as [string, RequestInit])[1].body as FormData

async function previewed(data: object = fingerprintPreview, confirm = () => json(200, { data: fingerprintConfirmResult }), en = false) {
  const user = userEvent.setup()
  const previewCall = vi.fn(() => json(200, { data }))
  const confirmCall = vi.fn(confirm)
  mockFetch({ [PREVIEW]: previewCall, [CONFIRM]: confirmCall })
  renderWithAuth(<FingerprintImportTab />, perms)
  const file = xlsx()
  await user.upload(screen.getByLabelText(en ? 'Fingerprint device file' : 'ملف جهاز البصمة'), file)
  await user.click(screen.getByRole('button', { name: en ? 'Preview changes' : 'معاينة التغييرات' }))
  return { user, file, previewCall, confirmCall }
}

test('the preview shows the range, the counts, every status and flag, the unmatched name and the file error', async () => {
  const { file, previewCall, confirmCall } = await previewed()
  expect([...sent(previewCall).keys()]).toEqual(['file'])
  expect(sent(previewCall).get('file')).toBe(file)

  const range = await screen.findByText((_, el) => el?.tagName === 'P' && el.textContent === 'من 2026-08-31 إلى 2026-09-30')
  expect(within(range).getByText('2026-08-31')).toHaveAttribute('dir', 'ltr')
  expect(screen.getByText('23 بصمة، 9 يوم لموظفي المكتب، 1 اسم بدون موظف، 1 خطأ في الملف.')).toBeInTheDocument()
  const days = screen.getByRole('table', { name: 'أيام الملف' })
  for (const s of ['جديد', 'تحديث', 'بدون تغيير', 'تعارض', 'إجازة', 'فترة مقفلة', 'ليس موظف مكتب']) {
    expect(within(days).getAllByText(s).length).toBeGreaterThan(0)
  }
  expect(within(days).getAllByText('بصمة ناقصة')).toHaveLength(1)
  expect(within(days).getAllByText('انصراف مبكر')).toHaveLength(2)
  expect(within(days).getByText('إجازة اعتيادية · إجازة معتمدة', { exact: false })).toBeInTheDocument()
  expect(within(days).getAllByText(/· جهاز البصمة/).length).toBeGreaterThan(0) // the stored source of the refresh and unchanged rows

  const unmatched = screen.getByRole('table', { name: 'أسماء بدون موظف' })
  expect(within(unmatched).getByText('Guest01')).toHaveAttribute('dir', 'ltr')
  expect(within(screen.getByRole('table', { name: 'الأخطاء' })).getByText('ورقة Sheet1، صف 9')).toBeInTheDocument()
  expect(screen.getByText('وقت غير صحيح في هذا الصف.')).toBeInTheDocument() // the UI's words, not the server's
  expect(confirmCall).not.toHaveBeenCalled()
})

test('only conflict and leave days take a tick, and confirm sends the same file with the ticked days and their versions', async () => {
  const { user, file, confirmCall } = await previewed()
  const boxes = screen.getAllByRole('checkbox')
  expect(boxes).toHaveLength(2)
  await user.click(screen.getByRole('checkbox', { name: 'استبدال يوم سارة نبيل بتاريخ 2026-09-29' }))
  await user.click(screen.getByRole('button', { name: 'تأكيد الحفظ' }))

  const body = sent(confirmCall)
  expect([...body.keys()]).toEqual(['file', 'replace[0][employee_id]', 'replace[0][date]', 'replace[0][version]'])
  expect(body.get('file')).toBe(file)
  expect([body.get('replace[0][employee_id]'), body.get('replace[0][date]'), body.get('replace[0][version]')]).toEqual(['0193a000-0000-7000-8000-000000000101', '2026-09-29', '2'])
  expect(await screen.findByText(/^تم الحفظ:/)).toBeInTheDocument()
  expect(screen.queryByRole('table', { name: 'أيام الملف' })).not.toBeInTheDocument()
})

test('an empty preview hides the days and the confirm button', async () => {
  await previewed(fingerprintEmptyPreview)
  expect(await screen.findByText('الملف لا يحتوي على أي يوم لموظفي المكتب.')).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: 'تأكيد الحفظ' })).not.toBeInTheDocument()
  expect(screen.queryByRole('table', { name: 'أيام الملف' })).not.toBeInTheDocument()
})

test('a file that is not the device\'s shows the refusal in the UI language, and a wrong file type is refused before any call', async () => {
  const user = userEvent.setup()
  mockFetch({ [PREVIEW]: () => json(422, { error: { code: 'not_fingerprint_file', message: 'server words' } }) })
  renderWithAuth(<FingerprintImportTab />, perms)
  await user.upload(screen.getByLabelText('ملف جهاز البصمة'), xlsx())
  await user.click(screen.getByRole('button', { name: 'معاينة التغييرات' }))
  expect(await screen.findByText('الملف ليس ملف جهاز البصمة: لا توجد ورقة يبدأ صفها الأول بعناوين الجهاز.')).toBeInTheDocument()

  await user.upload(screen.getByLabelText('ملف جهاز البصمة'), xlsx('big.xlsx', 5 * 1024 * 1024 + 1))
  expect(screen.getByText('اختر ملف إكسل لا يزيد عن 5 ميجابايت.')).toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'معاينة التغييرات' })).toBeDisabled()
})

test('in English the names and labels follow the UI language', async () => {
  await i18n.changeLanguage('en')
  await previewed(fingerprintPreview, undefined, true)
  const days = await screen.findByRole('table', { name: 'Days in the file' })
  expect(within(days).getAllByText('Sara Nabil').length).toBeGreaterThan(0)
  expect(within(days).getAllByText('منى عادل').length).toBeGreaterThan(0) // no English name: the Arabic one
  expect(within(days).getAllByText('Missing punch')).toHaveLength(1)
})
