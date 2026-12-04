import { expect, test } from '@playwright/test'
import { as, LABORER, previousLaborerPeriod } from './fixtures.ts'

/**
 * The period cycle on the day laborers' previous half-month, which the seeder recorded and locked: HR closes, the CEO approves, HR pays
 * the remaining amount, and the line shows paid (calculations §9).
 */
test('HR closes, the CEO approves, HR pays', async ({ browser }) => {
  const path = `/payroll?group=day_laborer&period=${previousLaborerPeriod()}`

  const hr = await as(browser, 'hr')
  await hr.goto(path)
  await hr.getByRole('button', { name: 'إغلاق الفترة' }).click()
  await hr.getByRole('dialog').getByRole('button', { name: 'إغلاق الفترة' }).click()
  await expect(hr.getByText('بانتظار اعتماد الرئيس التنفيذي')).toBeVisible()

  const ceo = await as(browser, 'ceo')
  await ceo.goto(path)
  await ceo.getByRole('button', { name: 'اعتماد' }).click()
  await ceo.getByRole('dialog').getByRole('button', { name: 'اعتماد' }).click()
  await expect(ceo.getByText('معتمدة').first()).toBeVisible()

  await hr.goto(path)
  const line = hr.getByRole('row').filter({ hasText: LABORER })
  await line.getByRole('button', { name: 'صرف' }).click()
  const dialog = hr.getByRole('dialog')
  await dialog.getByRole('button', { name: 'صرف' }).click()
  await expect(hr.getByRole('row').filter({ hasText: LABORER }).getByText('مصروف')).toBeVisible()
})
