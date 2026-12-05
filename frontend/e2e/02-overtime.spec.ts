import { expect, test } from '@playwright/test'
import { as, ENGINEER } from './fixtures.ts'

/**
 * The site manager's overtime goes to HR as a request and reaches payroll only once HR approves it (calculations §2b): on a phone the
 * site manager marks the engineer present (09:00, the field shift start) and leaves at 17:30, 90 minutes after the 16:00 shift end.
 * Engineer salary 7,200: 90 × 7,200 ÷ 14,400 × 1.5 = 67.50.
 */
test('overtime the site manager writes waits for HR, then reaches payroll', async ({ browser }) => {
  const manager = await as(browser, 'manager')
  await manager.goto('/site-day')
  await manager.getByRole('button', { name: 'متابعة' }).click()   // the day's sites: the seeded one is already ticked
  const row = manager.getByRole('group', { name: ENGINEER })
  await row.getByRole('button', { name: 'حاضر' }).click()
  await manager.getByRole('textbox', { name: `انصراف ${ENGINEER}` }).fill('17:30')
  await manager.getByRole('button', { name: 'حفظ اليوم' }).click()
  await expect(row.getByText(/90 دقيقة/)).toBeVisible()

  const hr = await as(browser, 'hr')
  await hr.goto('/payroll?group=engineer')
  const line = hr.getByRole('row').filter({ hasText: ENGINEER })
  await expect(line).toBeVisible()
  await expect(line.getByText('67.50')).toHaveCount(0)   // not paid before HR approves

  await hr.goto('/attendance-requests')
  await hr.getByRole('row').filter({ hasText: ENGINEER }).click()
  await hr.getByRole('button', { name: 'اعتماد الإضافي' }).click()
  await expect(hr.getByRole('button', { name: 'اعتماد الإضافي' })).toHaveCount(0)   // decided: the button is gone

  await hr.goto('/payroll?group=engineer')
  await expect(hr.getByRole('row').filter({ hasText: ENGINEER }).getByText('67.50').first()).toBeVisible()
})
