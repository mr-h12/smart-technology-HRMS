import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { queryClient } from '@/lib/query'
import { json, me, mockFetch, pagination, renderApp } from '@/test-utils'

const CODE = '0123-4567-89AB-CDEF'
const licence = (state: string, locks_at: string | null = '2027-01-17T08:00:00+00:00') => ({
  'GET /api/v1/licence': () => json(200, { data: { state, server_code: state === 'not_required' ? null : CODE, locks_at } }),
})
const signedIn = {
  'GET /api/v1/auth/me': () => json(200, { data: me(['employee.view.all']) }),
  'GET /api/v1/employees': () => json(200, { data: [], meta: { pagination } }),
}

beforeEach(() => {
  localStorage.clear()
  queryClient.clear()
})
afterEach(async () => {
  vi.unstubAllGlobals()
  await i18n.changeLanguage('ar')
})

test('without a licence the sign-in page still works, under a notice with the day it stops and the code to send', async () => {
  const user = userEvent.setup()
  const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue()
  mockFetch(licence('grace'))
  renderApp('/login')

  const notice = await screen.findByRole('status')
  expect(notice).toHaveTextContent('هذه النسخة غير مرخصة على هذا الخادم')
  expect(notice).toHaveTextContent(/17 يناير 2027.*10:00/) // Cairo time
  expect(notice).toHaveTextContent(CODE)
  expect(screen.getByRole('button', { name: 'تسجيل الدخول' })).toBeInTheDocument()
  await user.click(screen.getByRole('button', { name: 'نسخ الكود' }))
  expect(writeText).toHaveBeenCalledWith(CODE)
  expect(await screen.findByRole('button', { name: 'تم النسخ' })).toBeInTheDocument()
})

test('the notice is on the pages inside too', async () => {
  localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
  mockFetch({ ...signedIn, ...licence('grace') })
  renderApp('/employees')

  expect(await screen.findByText(/هذه النسخة غير مرخصة على هذا الخادم/)).toBeInTheDocument()
  expect(screen.getByRole('link', { name: 'الموظفون' })).toBeInTheDocument()
})

test.each([
  ['ar', 'توقف العمل على النظام: هذه النسخة غير مرخصة على هذا الخادم', /كل البيانات محفوظة كما هي/],
  ['en', 'The system has stopped: this copy is not licensed on this server', /All data is kept as it is/],
])('once it stops, a signed-in user finds the locked page and no sign-in form (%s)', async (lang, title, data) => {
  await i18n.changeLanguage(lang)
  localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
  const refused = () => json(423, { error: { code: 'licence_required', message: 'x' } })
  mockFetch({ 'GET /api/v1/auth/me': refused, 'GET /api/v1/employees': refused, ...licence('locked') })
  renderApp('/employees')

  expect(await screen.findByRole('heading', { name: title })).toBeInTheDocument()
  expect(screen.getByText(data)).toBeInTheDocument()
  expect(screen.getByText(CODE)).toBeInTheDocument()
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
})

test('it takes over an open page as well', async () => {
  localStorage.setItem('hrms.auth.token.v1', 't'.repeat(64))
  mockFetch({ ...signedIn, ...licence('locked') })
  renderApp('/employees')

  expect(await screen.findByRole('heading', { name: /توقف العمل على النظام/ })).toBeInTheDocument()
  expect(screen.queryByRole('link', { name: 'الموظفون' })).not.toBeInTheDocument()
})

test.each(['valid', 'not_required'])('nothing shows when the licence is %s', async (state) => {
  mockFetch(licence(state, null))
  renderApp('/login')
  await vi.waitFor(() => expect(queryClient.getQueryState(['licence'])?.status).toBe('success'))

  expect(screen.getByRole('button', { name: 'تسجيل الدخول' })).toBeInTheDocument()
  expect(screen.queryByRole('status')).not.toBeInTheDocument()
  expect(screen.queryByText(CODE)).not.toBeInTheDocument()
})

test('a sign-in refused for the licence says why', async () => {
  const user = userEvent.setup()
  mockFetch({ 'POST /api/v1/auth/login': () => json(423, { error: { code: 'licence_required', message: 'x' } }) })
  renderApp('/login')
  await user.type(screen.getByLabelText('البريد الإلكتروني'), 'hr@smart.test')
  await user.type(screen.getByLabelText('كلمة المرور'), 'secret123')
  await user.click(screen.getByRole('button', { name: 'تسجيل الدخول' }))

  expect(await screen.findByRole('alert')).toHaveTextContent('توقف العمل على النظام: هذه النسخة غير مرخصة على هذا الخادم.')
})
