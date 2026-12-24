import { expect, type Page, test } from '@playwright/test'
import { as } from './fixtures.ts'

/** The help assistant's three tours on the real pages. They only look: nothing is saved. */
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

test('the site manager, on a phone, sees only the leave tour and can follow it', async ({ browser }) => {
  const page = await as(browser, 'manager')
  const seen = errors(page)
  await page.getByRole('button', { name: 'مساعدة' }).click()
  await expect(page.locator('.hrms-help__tour')).toHaveCount(1)
  await page.locator('.hrms-help__tour').tap()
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
