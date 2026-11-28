/** The advances ledger API (`/api/v1/advances`, docs/superpowers/specs/2026-11-28-advances-ledger-design.md). Every amount is the server's decimal string. */
export type Installment = { n: number; period_group: string; period_start: string; period_end: string; amount: string; deducted: string; overridden: boolean; status: 'deducted' | 'due' }
/** `id` and `version` are null for a day advance that has no plan yet ("one payment"). */
export type Advance = { id: string | null; source: 'day' | 'manual'; date: string; amount: string; installments: number; version: number | null; schedule: Installment[]; repaid: string; balance: string }
export type Repayment = { id: string; advance_id: string | null; date: string; amount: string; note: string | null; version: number }
export type Ledger = { advances: Advance[]; repayments: Repayment[]; balance: string; as_of: string }
export type OpenBalance = {
  employee: { id: string; code: number; name_ar: string; name_en: string | null }
  balance: string
  next_installment: { period_group: string; period_start: string; period_end: string; amount: string } | null
}

export const ADVANCES = '/advances'
export const ledgerPath = (employeeId: string) => `${ADVANCES}/employees/${employeeId}`
/** The employee's «السلف» tab. */
export const advancesTab = (employeeId: string) => `/employees/${employeeId}?tab=advances`
