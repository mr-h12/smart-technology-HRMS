import { expect, type Page, test } from '@playwright/test'
import { as, cairoToday, ENGINEER } from './fixtures.ts'

/** The help assistant's tours on the real pages. They only look; the one request to decide is filed through the API. */
const card = (page: Page) => page.locator('.hrms-help__card')
const lit = (page: Page) => page.locator('.hrms-help__light')
const start = async (page: Page, tour: string) => {
  await page.getByRole('button', { name: 'مساعدة' }).click()
  await page.getByRole('button', { name: tour }).click()
}
const errors = (page: Page) => {
  const seen: string[] = []
  page.on('console', (m) => m.type() === 'error' && seen.push(m.text()))
  page.on('pageerror', (e) => seen.push(String(e)))
  return seen
}
/** The light lies around the element, on the screen, and the card covers none of it. */
async function litAround(page: Page, hook: string) {
  await expect(async () => {
    const [light, target, box] = await Promise.all([lit(page), page.locator(`[data-tour="${hook}"]`), card(page)].map((l) => l.boundingBox()))
    expect(Math.abs(light!.x + light!.width / 2 - (target!.x + target!.width / 2))).toBeLessThan(8)
    expect(Math.abs(light!.y + light!.height / 2 - (target!.y + target!.height / 2))).toBeLessThan(8)
    expect(box!.y >= light!.y + light!.height || box!.y + box!.height <= light!.y || box!.x >= light!.x + light!.width || box!.x + box!.width <= light!.x).toBe(true)
  }).toPass({ timeout: 5000 })
}

test('adding an employee: a real click, a second page, and a reload in the middle', async ({ browser }) => {
  const page = await as(browser, 'hr')
  const seen = errors(page)
  await page.goto('/leave')
  await start(page, 'إضافة موظف')
  await expect(page).toHaveURL(/\/employees$/)
  await litAround(page, 'employee-add')
  await page.getByRole('link', { name: 'إضافة موظف' }).click()
  await expect(page).toHaveURL(/\/employees\/new$/)
  await expect(card(page)).toContainText('اسم الموظف')
  await litAround(page, 'field-name_ar')
  await page.reload()
  await expect(card(page)).toContainText('اسم الموظف')
  await card(page).getByRole('button', { name: 'التالي' }).click()
  await litAround(page, 'field-type')
  await card(page).getByRole('button', { name: 'التالي' }).click()
  await litAround(page, 'employee-save')
  await card(page).getByRole('button', { name: 'تم' }).click()
  await expect(card(page)).toHaveCount(0)
  expect(seen).toEqual([])
})

test('requesting leave: the page dialog stays open under the tour, by keyboard alone', async ({ browser }) => {
  const page = await as(browser, 'hr')
  const seen = errors(page)
  await start(page, 'تقديم طلب إجازة')
  await litAround(page, 'leave-request')
  await page.keyboard.press('Tab')
  await expect(page.locator('[data-tour="leave-request"]')).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(card(page)).toContainText('بيانات الإجازة')
  await expect(card(page)).toBeFocused()
  await litAround(page, 'form-dialog')
  await expect(page.getByRole('dialog', { name: 'بيانات الإجازة' }), 'not hidden from screen readers').toBeVisible()
  await card(page).getByRole('button', { name: 'التالي' }).click()
  await litAround(page, 'form-submit')
  await page.keyboard.press('Escape')
  await expect(card(page)).toHaveCount(0)
  await expect(page.locator('[data-tour="form-dialog"]')).toBeVisible()
  expect(seen).toEqual([])
})

test('the payroll sheet: explained only, and nothing on the page moves', async ({ browser }) => {
  const page = await as(browser, 'hr')
  const seen = errors(page)
  await page.goto('/payroll')
  const sheet = page.locator('[data-tour="payroll-sheet"]')
  await sheet.waitFor()
  const width = () => page.evaluate<number[]>("[document.documentElement.scrollWidth, document.documentElement.scrollHeight, document.querySelector('#page-content').clientWidth]")
  const before = await width()
  await start(page, 'التعرف على كشف المرتبات')
  await litAround(page, 'field-group')
  expect(await width()).toEqual(before)
  await card(page).getByRole('button', { name: 'التالي' }).click()
  await expect(card(page)).toContainText('كشف المرتبات')
  await card(page).getByRole('checkbox').check()
  await card(page).getByRole('button', { name: 'تم' }).click()
  await page.getByRole('button', { name: 'مساعدة' }).click()
  await expect(page.getByRole('button', { name: /التعرف على كشف المرتبات/ })).toHaveCount(0)
  await page.getByRole('button', { name: 'عرض الجولات المخفية' }).click()
  await expect(page.getByRole('button', { name: /التعرف على كشف المرتبات/ })).toBeVisible()
  expect(seen).toEqual([])
})

test('the site manager, on a phone, sees only the tours for their work and can follow the leave one', async ({ browser }) => {
  const page = await as(browser, 'manager')
  const seen = errors(page)
  await page.getByRole('button', { name: 'مساعدة' }).click()
  expect(await page.locator('.hrms-help__tour').allTextContents()).toEqual(
    ['تسجيل حضور اليوم', 'إضافة عامل إلى الموقع', 'توقيع حضور الفترة', 'تقديم طلب إجازة', 'اقتراح أجر لعامل', 'تقييم أداء العاملين', 'إعداد توقيعي'])
  await page.getByRole('button', { name: 'تقديم طلب إجازة' }).tap()
  await litAround(page, 'leave-request')
  await page.locator('[data-tour="leave-request"]').tap()
  await expect(card(page)).toContainText('بيانات الإجازة')
  const box = (await card(page).boundingBox())!
  expect(box.x).toBeGreaterThanOrEqual(0)
  expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize()!.width)
  await card(page).getByRole('button', { name: 'التالي' }).tap()
  await litAround(page, 'form-submit')
  expect(seen).toEqual([])
})

/** Presses Next through steps that only explain, checking the light on each. */
async function explain(page: Page, hooks: string[]) {
  for (const [i, hook] of hooks.entries()) {
    await litAround(page, hook)
    await card(page).getByRole('button', { name: i < hooks.length - 1 ? 'التالي' : 'تم' }).click()
  }
}

test("the site manager's day: the picker is used under the light, and passed over once a site is open", async ({ browser }) => {
  const page = await as(browser, 'manager')
  const seen = errors(page)
  await page.goto('/leave')
  await start(page, 'تسجيل حضور اليوم')
  await litAround(page, 'site-picker')
  const site = page.getByRole('checkbox', { name: 'موقع E2E' })
  await site.tap()
  await expect(card(page)).toContainText('اختيار الموقع')
  if ((await site.getAttribute('aria-checked')) === 'false') await site.tap()
  await page.locator('[data-tour="site-continue"]').tap()
  await litAround(page, 'site-day-bulk')
  await card(page).getByRole('button', { name: 'التالي' }).tap()
  await expect(card(page)).toContainText('تعديل كل شخص')
  await card(page).getByRole('button', { name: 'التالي' }).tap()
  await litAround(page, 'site-day-save')
  await card(page).getByRole('button', { name: 'تم' }).tap()
  const [help, bell, account] = await Promise.all([page.locator('.hrms-help__launcher'), page.getByRole('button', { name: /فتح الإشعارات/ }), page.getByRole('button', { name: 'قائمة الحساب' })].map((l) => l.boundingBox()))
  expect([help!.width, help!.height, help!.y], 'the help button is one of the top bar\'s icon buttons').toEqual([bell!.width, bell!.height, bell!.y])
  expect(account!.x < bell!.x && bell!.x < help!.x, 'in order: help, bell, and the account last').toBe(true)
  await start(page, 'إضافة عامل إلى الموقع')
  await litAround(page, 'laborer-add')
  await page.locator('[data-tour="laborer-add"]').tap()
  await explain(page, ['laborer-dialog'])
  expect(seen).toEqual([])
})

test("the site manager's other tours", async ({ browser }) => {
  const page = await as(browser, 'manager')
  const seen = errors(page)
  await start(page, 'توقيع حضور الفترة')
  await explain(page, ['signoff-controls', 'signoff-list', 'signoff-controls'])
  await start(page, 'اقتراح أجر لعامل')
  await page.locator('[data-tour="wage-propose"]').tap()
  await expect(card(page)).toContainText('بيانات الاقتراح')
  await card(page).getByRole('button', { name: 'التالي' }).tap()
  await explain(page, ['wage-send'])
  await page.keyboard.press('Escape')
  await start(page, 'تقييم أداء العاملين')
  await explain(page, ['performance-list'])
  await start(page, 'إعداد توقيعي')
  await explain(page, ['signature-current', 'signature-form'])
  expect(seen).toEqual([])
})

test('the general manager reads the dashboard and the reports, and is told when nothing waits', async ({ browser }) => {
  const page = await as(browser, 'ceo')
  const seen = errors(page)
  await start(page, 'قراءة لوحة المدير العام')
  await explain(page, ['dashboard-filters', 'dashboard-sites', 'dashboard-awaiting'])
  await start(page, 'عرض التقارير')
  await explain(page, ['report-filters', 'report-tabs', 'report-export'])
  await start(page, 'اعتماد إجازة')
  await expect(page.locator('.hrms-help__notice')).toHaveText('لم يظهر طلب إجازة ينتظر قرارك.')
  expect(seen).toEqual([])
})

test('HR approves a leave and runs payroll under the tours', async ({ browser }) => {
  const page = await as(browser, 'hr')
  const seen = errors(page)
  const token = await page.evaluate<string>("localStorage.getItem('hrms.auth.token.v1')")
  const api = { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } }
  const people = (await (await page.request.get('/api/v1/employees?per_page=50', api)).json()).data as { id: string; name_ar: string }[]
  const day = cairoToday()
  const filed = await page.request.post('/api/v1/leave/requests', { ...api, data: { employee_id: people.find((p) => p.name_ar === ENGINEER)!.id, kind: 'unpaid', from_date: day, to_date: day, note: null } })
  expect(filed.ok(), await filed.text()).toBe(true)

  await start(page, 'اعتماد إجازة')
  await litAround(page, 'leave-pending')
  await page.locator('[data-tour="leave-pending"]').first().click()
  await explain(page, ['leave-details', 'leave-decide'])
  await expect(page.getByRole('dialog'), 'the request stays open').toBeVisible()
  await page.keyboard.press('Escape')
  await start(page, 'تشغيل المرتبات')
  for (const hook of ['field-group', 'period-arrows']) {
    await litAround(page, hook)
    await card(page).getByRole('button', { name: 'التالي' }).click()
  }
  await expect(card(page)).toContainText('مراجعة الكشف') // the sheet is wider than the screen, so its light stops at the edge
  await card(page).getByRole('button', { name: 'التالي' }).click()
  await explain(page, ['payroll-close'])
  expect(seen).toEqual([])
})
