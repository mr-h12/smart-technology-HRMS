import { expect, test } from '@playwright/test'
import { as } from './fixtures.ts'

/** Each role signs in and lands where its work is, and sees only its own menu. */
test('the site manager lands on the site day, on a phone, without payroll', async ({ browser }) => {
  const page = await as(browser, 'manager')
  await expect(page).toHaveURL(/\/site-day/)
  await expect(page.getByRole('link', { name: 'المرتبات' })).toHaveCount(0)
})

test('HR reaches attendance and payroll', async ({ browser }) => {
  const page = await as(browser, 'hr')
  await expect(page.getByRole('link', { name: 'الحضور والانصراف' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'المرتبات' })).toBeVisible()
})

test('the CEO reaches payroll', async ({ browser }) => {
  const page = await as(browser, 'ceo')
  await page.goto('/payroll')
  await expect(page.getByRole('heading', { name: 'المرتبات' })).toBeVisible()
})
