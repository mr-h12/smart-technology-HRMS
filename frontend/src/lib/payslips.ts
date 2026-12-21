import type { PdfExport } from '@/components/PdfPanel'

/** Payslip PDF contract (docs/superpowers/plans/2026-11-29-payslip-pdf.md, "API contract"). Money is a decimal string. */
export const PAYSLIP_GROUPS = ['office', 'engineer', 'permanent_worker'] as const
export type PayslipGroup = (typeof PAYSLIP_GROUPS)[number]

export type PayslipRowLine = { key: string; kind: 'add' | 'deduct'; amount: string }

export type PayslipNote = { kind: 'bank_transfer' | 'cash' | 'will_bank' | 'will_cash'; date?: string; account?: string }

/** The frozen snapshot of one payslip row (`hr_form_exports.snapshot`). */
export type PayslipRows = {
  name_ar: string
  name_en: string | null
  code: string
  gender: 'male' | 'female'
  national_id: string | null
  insurance_no: string | null
  company_insurance_number: string
  group: PayslipGroup
  period_start: string
  period_end: string
  snapshot_number: number
  rows: PayslipRowLine[]
  additions: string
  deductions: string
  net: string
  notes: PayslipNote[]
  shows_pay: true
  payroll_period_id: string
}

export type PayslipBundleState = { status: 'none' | 'pending' | 'ready' | 'failed'; rows: number }

/** A bulk line left out because HR overrode its net. */
export type PayslipSkipped = { employee_id: string; code: 'net_overridden' }

export type PayslipRun = { rows: PdfExport[]; skipped: PayslipSkipped[] }

export type PayslipList = PayslipRun & { bundle: PayslipBundleState }
