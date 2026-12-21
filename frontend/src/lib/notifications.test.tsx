import { readFileSync } from 'node:fs'
import { render } from '@testing-library/react'
import { expect, test } from 'vitest'
import i18n from '@/i18n'
import { VIEWS, view, type Notification } from '@/lib/notifications'

// the backend lists only these types; a type on one side only is shown nowhere or never sent
test('the types the server lists are exactly the types VIEWS can show', () => {
  const php = readFileSync('../backend/app/Modules/Notifications/Domain/NotificationTypes.php', 'utf8')
  const known = [...php.slice(php.indexOf('KNOWN')).matchAll(/'([a-z_]+)'/g)].map((m) => m[1])
  expect([...known].sort()).toEqual(Object.keys(VIEWS).sort())
})

test('view resolves a known type to its lines and target', () => {
  const n: Notification = { id: 'a1', type: 'leave_anniversary', date: '2026-11-04', ref: 'e1', read_at: null, data: { employee_id: 'e1', hire_date: '2025-11-04' }, employee: { id: 'e1', code: 1042, name_ar: 'أحمد علي', name_en: null } }
  const { lines } = view(n, { t: i18n.t, lang: 'ar' })
  expect(lines).toHaveLength(1)
  expect(lines[0]?.to).toBe('/employees/e1?tab=leave&year=2026')
})

test('a due cash installment opens the employee’s advances tab', () => {
  const n: Notification = { id: 'a2', type: 'advance_cash_installment_due', date: '2027-02-26', ref: 'adv1', read_at: null, data: { employee_id: 'e1', advance_id: 'adv1', due_date: '2027-02-26', amount: '500.000000' }, employee: { id: 'e1', code: 7, name_ar: 'أحمد علي', name_en: null } }
  expect(view(n, { t: i18n.t, lang: 'ar' }).lines[0]?.to).toBe('/employees/e1?tab=advances')
})

test('the cash-installment date and amount are left-to-right isolates inside the Arabic sentence', () => {
  const n: Notification = { id: 'a3', type: 'advance_cash_installment_due', date: '2026-12-15', ref: 'adv1', read_at: null, data: { employee_id: 'e1', advance_id: 'adv1', due_date: '2026-12-15', amount: '500.000000' }, employee: { id: 'e1', code: 7, name_ar: 'أحمد علي', name_en: null } }
  const { container } = render(<>{view(n, { t: i18n.t, lang: 'ar' }).lines[0]?.text}</>)
  const ltr = [...container.querySelectorAll('bdi[dir="ltr"]')].map((b) => b.textContent)
  expect(ltr).toEqual(['500.00', '2026-12-15'])
})

test('every type the filter offers has its own label in both languages', () => {
  for (const lng of ['ar', 'en']) for (const k of Object.keys(VIEWS)) expect(i18n.exists(`notifications.types.${k}`, { lng }), `${lng} ${k}`).toBe(true)
})

test('a year-end request names a carry-over or a cash-out by its choice; an older notice without one is a cash-out', () => {
  const emp = { id: 'e1', code: 7, name_ar: 'أحمد علي', name_en: null }
  const text = (n: Notification) => render(<>{view(n, { t: i18n.t, lang: 'ar' }).lines[0]?.text}</>).container.textContent
  const base = { id: 'y1', date: '2027-12-20', ref: 'd1', read_at: null, employee: emp }
  expect(text({ ...base, type: 'leave_cashout_requested', data: { employee_id: 'e1', decision_id: 'd1', year: 2027, choice: 'carry' } })).toBe('طلب ترحيل رصيد إجازات ينتظر اعتمادك: أحمد علي (7)')
  expect(text({ ...base, type: 'leave_cashout_decided', data: { employee_id: 'e1', decision_id: 'd1', year: 2027, choice: 'carry', status: 'refused' } })).toBe('رُفض ترحيل رصيد الإجازات: أحمد علي (7)')
  expect(text({ ...base, type: 'leave_cashout_decided', data: { employee_id: 'e1', decision_id: 'd1', year: 2027, choice: 'cashout', status: 'approved', unpaid: true } })).toBe('اعتُمد الصرف النقدي للإجازات، وآخر فترة مرتب للموظف مقفولة: اصرفه في التسوية: أحمد علي (7)')
  expect(text({ ...base, type: 'leave_cashout_requested', data: { employee_id: 'e1', decision_id: 'd1', year: 2027 } })).toBe('طلب صرف نقدي للإجازات ينتظر اعتمادك: أحمد علي (7)')
})
