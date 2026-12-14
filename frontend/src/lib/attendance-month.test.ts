import { expect, test } from 'vitest'
import { attendanceMonth } from './attendance-month'

test.each([
  ['2026-12-01', '2026-11-26', '2026-12-25'], // the 1st: still the month that began on the previous 26th
  ['2026-12-25', '2026-11-26', '2026-12-25'], // the 25th closes it
  ['2026-12-26', '2026-12-26', '2027-01-25'], // the 26th opens the next
  ['2026-12-31', '2026-12-26', '2027-01-25'], // across the year end
  ['2027-01-01', '2026-12-26', '2027-01-25'], // back across the year end
  ['2027-01-26', '2027-01-26', '2027-02-25'],
  ['2027-02-28', '2027-02-26', '2027-03-25'], // a short February
  ['2028-02-29', '2028-02-26', '2028-03-25'], // a leap day
  ['2027-03-10', '2027-02-26', '2027-03-25'], // its start in February
])('on %s the attendance month is %s to %s', (today, from, to) => {
  expect(attendanceMonth(today)).toEqual({ from, to })
})
