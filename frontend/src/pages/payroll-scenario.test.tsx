import { screen } from '@testing-library/react'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import i18n from '@/i18n'
import { json, mockFetch, pagination, renderWithAuth } from '@/test-utils'
import { PayrollPage } from './payroll'

/**
 * The payroll page shows the scenario's lines (docs/superpowers/plans/2026-11-29-payroll-full-test-plan.md §2) as the backend computes
 * them in PayrollFullScenarioTest: every amount to two decimals, deductions and net as computed. Names are fake placeholders.
 */
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-11-30T10:00:00Z'))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  return i18n.changeLanguage('ar')
})

const c = (v: string) => ({ computed: v, override: null, final: v })
const blank = { version: 1, deduction: '150.000000', deduction_reason: 'Scenario', insurance_employee: '500.000000', insurance_company: null, income_tax: '80.000000', note: null }
const open = { state: 'open', version: null, number: null, closed_by: null, closed_at: null, decided_by: null, decided_at: null, decision_reason: null, history: [] }
const engineer = {
  employee: { id: 'e1', code: 2, name_ar: 'Engineer-1', name_en: null },
  components: {
    salary: c('7200.000000'), transport: c('200.000000'), overtime: c('67.500000'), outside: c('60.000000'), lateness: c('7.500000'),
    absence: c('240.000000'), unpaid_leave: c('0.000000'), sick_cut: c('0.000000'), not_employed: c('0.000000'), deduction: c('150.000000'),
    insurance_employee: c('500.000000'), income_tax: c('80.000000'), advances: c('400.000000'), insurance_company: c('0.000000'),
    insured_basic: c('0.000000'), incentives: c('7200.000000'), net: c('6150.000000'),
  },
  entry: blank,
  flags: [],
}
const period = { group: 'engineer', start: '2026-10-26', end: '2026-11-25', prev_start: '2026-09-26', next_start: null, is_locked: false, lock: null, missing: 0 }

test('the scenario engineer: each amount to two decimals and the net HR checks', async () => {
  mockFetch({
    'GET /api/v1/attendance/period': () => json(200, { data: period }),
    'GET /api/v1/payroll/engineer/2026-10-26': () => json(200, { data: { lines: [engineer], totals: Object.fromEntries(Object.entries(engineer.components).map(([k, v]) => [k, v.final])), locked: false, payroll: open } }),
    'GET /api/v1/sites': () => json(200, { data: [], meta: { pagination } }),
  })
  renderWithAuth(<PayrollPage />, ['payroll.view.all', 'payroll.manage.all', 'attendance.view.all', 'site.view.all'], { path: '/payroll?group=engineer' })

  const tr = (await screen.findAllByText('Engineer-1'))[0].closest('tr')!
  // each computed cell's text, and the value of HR's entry inputs (deduction, insurance, tax are typed in the row)
  const shown = [...tr.querySelectorAll('td, input')].map((x) => (x instanceof HTMLInputElement ? x.value : x.textContent?.trim()))
  for (const amount of ['7,200.00', '200.00', '67.50', '60.00', '7.50', '240.00', '150.00', '500.00', '80.00', '400.00', '6,150.00']) {
    expect(shown, amount).toContain(amount)
  }
})
