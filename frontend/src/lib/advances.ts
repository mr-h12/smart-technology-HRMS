/** The advances ledger API (`/api/v1/advances`, docs/superpowers/specs/2026-11-28-advances-ledger-design.md). Every amount is the server's decimal string. */
export type Installment = { n: number; period_group: string; period_start: string; period_end: string; amount: string; deducted: string; overridden: boolean; status: 'deducted' | 'due' }
/** `id` and `version` are null for a day advance that has no plan yet ("one payment"). */
export type Advance = { id: string | null; source: 'day' | 'manual'; date: string; amount: string; installments: number; version: number | null; schedule: Installment[]; repaid: string; balance: string; due_date?: string | null; installments_schedule?: { date: string; amount: string; deduct_from_salary: boolean }[]; next_due?: string | null }
export type Repayment = { id: string; advance_id: string | null; date: string; amount: string; note: string | null; version: number }
export type Ledger = { advances: Advance[]; repayments: Repayment[]; balance: string; as_of: string }
export type OpenBalance = {
  employee: { id: string; code: number; name_ar: string; name_en: string | null }
  balance: string
  next_installment: { period_group: string; period_start: string; period_end: string; amount: string } | null
  /** Set while an advance still has an uncovered cash installment: the date of the earliest. */
  cash_repayment?: { next_due: string | null } | null
}

/** How an advance is repaid, from its stored installments: all from salary (or none stored), all in cash, or a mix. */
export function repayKind(a: Advance): 'salary' | 'cash' | 'mixed' {
  const rows = a.installments_schedule ?? []
  const cash = rows.filter((r) => !r.deduct_from_salary).length
  return cash === 0 ? 'salary' : cash === rows.length ? 'cash' : 'mixed'
}

export const ADVANCES = '/advances'
export const ledgerPath = (employeeId: string) => `${ADVANCES}/employees/${employeeId}`
/** The employee's «السلف» tab. */
export const advancesTab = (employeeId: string) => `/employees/${employeeId}?tab=advances`

const SCALE = 1_000_000n
const units = (s: string) => {
  const [whole, frac = ''] = s.split('.')
  return BigInt(whole) * SCALE + BigInt(frac.padEnd(6, '0').slice(0, 6))
}
const text = (n: bigint) => `${n / SCALE}.${String(n % SCALE).padStart(6, '0')}`

/** The server's decimal string at 2 decimals, half up, as HR would type it: '4625.505000' → '4625.51', '1500.000000' → '1500'. Never through a float. */
export function round2(amount: string): string {
  const cents = (units(amount) + 5_000n) / 10_000n
  return cents % 100n ? `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`.replace(/0$/, '') : String(cents / 100n)
}

/**
 * The installments the dialogs preview before a save: what the advance still owes (amount less the installments of ended periods and the
 * repayments, `repayment` being one not yet saved) spread over the `count` less those ended, each the remaining balance divided by the
 * installments left truncated to 6 decimals, the last taking the remainder (docs/calculations.md §6). Null when nothing sensible is left.
 * ponytail: ignores HR's overrides of the not-yet-ended periods and assumes the repayment falls in the current period; the server's
 * schedule is what the screen shows after the save.
 */
export function previewSchedule(a: Advance, repayment: string, count: number): string[] | null {
  const ended = a.schedule.filter((s) => s.status === 'deducted')
  let left = units(a.amount) - units(a.repaid) - units(repayment) - ended.reduce((sum, s) => sum + units(s.deducted), 0n)
  const rest = count - ended.length
  if (!Number.isInteger(rest) || rest < 1 || left < 0n) return null
  const out: string[] = []
  for (let k = rest; k >= 1; k--) {
    const x = k === 1 ? left : left / BigInt(k)
    out.push(text(x))
    left -= x
  }
  return out
}

/** The equal installments stored for an advance given a due date: cents truncated, the last taking the remainder (docs/calculations.md §6). */
export function splitEqual(amount: string, count: number): string[] | null {
  if (!Number.isInteger(count) || count < 1 || count > 120 || !/^\d+(\.\d{1,6})?$/.test(amount)) return null
  const total = units(amount)
  const each = (total / BigInt(count) / 10_000n) * 10_000n
  return Array.from({ length: count }, (_, i) => text(i === count - 1 ? total - each * BigInt(count - 1) : each))
}

const PLAIN = /^\d+(\.\d{1,6})?$/
/** The sum of typed money amounts in integer micro-units (never floats): null while any of them is not a plain positive decimal. */
export function sumMoney(amounts: string[]): string | null {
  if (!amounts.every((x) => PLAIN.test(x) && units(x) > 0n)) return null
  return text(amounts.reduce((sum, x) => sum + units(x), 0n))
}
/** Whether the typed installments add up to the advance's amount exactly. */
export const addsUp = (amounts: string[], amount: string) => {
  const sum = sumMoney(amounts)
  return sum !== null && units(sum) === units(amount)
}
