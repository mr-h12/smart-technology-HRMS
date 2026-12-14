const pad = (n: number) => String(n).padStart(2, '0')
/** `YYYY-MM-DD` of the given day in the month `offset` months from year/month (1-based month), without any Date or time zone. */
function shift(year: number, month: number, offset: number, day: number) {
  const i = year * 12 + (month - 1) + offset
  return `${Math.floor(i / 12)}-${pad((i % 12) + 1)}-${pad(day)}`
}

/**
 * The attendance month holding `today` (a `YYYY-MM-DD` date, Cairo's): the 26th of one month to the 25th of the next (the plan's
 * default, 2026-12-13). Up to the 25th it is the 26th of the previous month to the 25th of this one; from the 26th, the 26th of this month
 * to the 25th of the next. The default of every from/to filter on the attendance page; HR changes either end freely. It is no
 * payroll period: payroll, payslips and leave keep their own. Built from the date's text, so no time zone moves it.
 */
export function attendanceMonth(today: string): { from: string; to: string } {
  const year = Number(today.slice(0, 4))
  const month = Number(today.slice(5, 7))
  const after = Number(today.slice(8, 10)) >= 26 ? 1 : 0
  return { from: shift(year, month, after - 1, 26), to: shift(year, month, after, 25) }
}
