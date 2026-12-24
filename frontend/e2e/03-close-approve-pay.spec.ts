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

  // the CEO's tour leads from the dashboard to this very period and stops at the decision
  const ceo = await as(browser, 'ceo')
  await ceo.getByRole('button', { name: 'مساعدة' }).click()
  await ceo.getByRole('button', { name: 'اعتماد المرتبات' }).click()
  await ceo.locator('[data-tour="dashboard-payroll"]').click()
  await expect(ceo).toHaveURL(new RegExp(`group=day_laborer&period=${previousLaborerPeriod()}`))
  const card = ceo.locator('.hrms-help__card')
  for (const title of ['إجماليات المراجعة', 'تفاصيل الموظفين']) {
    await expect(card).toContainText(title)
    await card.getByRole('button', { name: 'التالي' }).click()
  }
  await expect(card).toContainText('الاعتماد نهائي')
  await card.getByRole('button', { name: 'تم' }).click()
  await expect(ceo).toHaveURL(new RegExp(`period=${previousLaborerPeriod()}`))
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
