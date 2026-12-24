import { expect, test } from 'vitest'
import { type Advance, previewSchedule, round2 } from './advances'

const adv = (over: Partial<Advance> = {}): Advance => ({ id: 'a1', source: 'manual', date: '2026-11-01', amount: '100.000000', installments: 1, version: 1, schedule: [], repaid: '0.000000', balance: '100.000000', ...over })
const ended = (n: number, deducted: string) => ({ n, period_group: 'engineer', period_start: '2026-09-26', period_end: '2026-10-25', amount: deducted, deducted, overridden: false, status: 'deducted' as const })

test('100 over 3 truncates to 6 decimals and the last takes the remainder (docs/calculations.md §6)', () => {
  expect(previewSchedule(adv(), '0', 3)).toEqual(['33.333333', '33.333333', '33.333334'])
})

test('a repayment lowers what is spread', () => {
  expect(previewSchedule(adv(), '40', 1)).toEqual(['60.000000'])
})

test('installments already deducted stay and the rest is spread over the remaining count', () => {
  expect(previewSchedule(adv({ schedule: [ended(1, '33.333333')] }), '0', 3)).toEqual(['33.333333', '33.333334'])
})

test('a count at or below the installments already deducted, or a repayment above the balance, has no preview', () => {
  expect(previewSchedule(adv({ schedule: [ended(1, '50.000000')] }), '0', 1)).toBeNull()
  expect(previewSchedule(adv(), '100.000001', 1)).toBeNull()
})

test('round2 rounds the decimal string half up, without the zeros nobody types', () => {
  expect(['4625.505000', '4625.504999', '1500.000000', '0.995000', '12.300000', '90071992547409931.125000'].map(round2)).toEqual(['4625.51', '4625.5', '1500', '1', '12.3', '90071992547409931.13'])
})
