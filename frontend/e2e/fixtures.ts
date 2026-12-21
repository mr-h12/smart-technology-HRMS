import { type Browser, devices, expect, type Page } from '@playwright/test'

/** The accounts of backend/database/seeders/E2eSeeder.php: fake, public test values for the hrms_e2e database only. */
export const PASSWORD = 'e2e-password-1234'
export const USERS = { hr: 'hr@e2e.test', ceo: 'ceo@e2e.test', manager: 'manager@e2e.test' } as const
export type Role = keyof typeof USERS

/** The seeded people and site (fake names). */
export const ENGINEER = 'مهندس E2E'
export const LABORER = 'عامل يومية E2E'

export async function signIn(page: Page, role: Role) {
  await page.goto('/login')
  await page.getByLabel('البريد الإلكتروني').fill(USERS[role])
  await page.getByLabel('كلمة المرور').fill(PASSWORD)
  await page.getByRole('button', { name: 'تسجيل الدخول' }).click()
  await expect(page).not.toHaveURL(/\/login/)
}

/** A signed-in page in its own context: the site manager on a phone, HR and the CEO on a desktop screen (owner, 2026-12-02). */
export async function as(browser: Browser, role: Role): Promise<Page> {
  const context = await browser.newContext(role === 'manager' ? { ...devices['Pixel 7'], locale: 'ar-EG', timezoneId: 'Africa/Cairo' } : {})
  const page = await context.newPage()
  await signIn(page, role)
  return page
}

/** The Cairo date of today, as the app and the API read it. */
export const cairoToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo' }).format(new Date())

/** The start of the day laborers' half-month before the one holding today: the period the seeder locked. */
export function previousLaborerPeriod(): string {
  const [y, m, d] = cairoToday().split('-').map(Number)
  if (d > 15) return `${y}-${String(m).padStart(2, '0')}-01`
  const prev = new Date(Date.UTC(y, m - 2, 1))
  return `${prev.getUTCFullYear()}-${String(prev.getUTCMonth() + 1).padStart(2, '0')}-16`
}
