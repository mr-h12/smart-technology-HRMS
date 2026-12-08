import { isHhmm } from '@/components/form'

type RequestSummary = { id: string; status: 'pending' | 'approved' | 'refused'; minutes: number | null; amount: string | null; in_time?: string | null; out_time?: string | null; version: number; employee_signed?: boolean }

/** One `rows[]` item of `GET /attendance/site-day`: workers first, then the site manager's engineers. No pay figures. */
export type SiteDayRow = {
  employee: { id: string; code: number; name_ar: string; name_en: string | null; type: string }
  section: 'workers' | 'engineers'
  /** the person's scheduled shift on the date: their own override, else the field shift setting */
  shift: { start: string; end: string }
  day: { state: 'stored' | 'derived' | 'missing' | 'future'; version: number | null; site_id: string | null; leave_code: string | null; in_time: string | null; out_time: string | null; note: string | null }
  requests?: { overtime: RequestSummary | null; advance: RequestSummary | null; late?: RequestSummary | null; early?: RequestSummary | null }
  can_edit: boolean
  why_not: 'locked' | 'signed' | 'window' | 'hr_day' | 'open_day' | null
  /** past the yesterday window: an open day of theirs here, where only the departure can still be entered (HR is told at once) */
  departure_only: boolean
  /** with why_not open_day: the earlier field day that has an arrival and no departure */
  open_date: string | null
  /** where this site manager can complete that day; null when only HR can (HR's day, or not theirs) */
  open_site_id: string | null
}

/** One exact path per site and date, so the site tabs, the page and an open day's link share one cache entry. */
export const dayPath = (siteId: string, date: string | null) => `/attendance/site-day?${new URLSearchParams({ site_id: siteId, ...(date && { date }) })}`

/** The leave day-types a site manager may store (P11): code → the leave day-type's id. */
export type LeaveDayTypes = Partial<Record<'absent' | 'sick' | 'rest' | 'other', string>>

export type SiteDay = { site: { id: string; name_ar: string; name_en: string | null }; date: string; today: string; leave_day_types: LeaveDayTypes; rows: SiteDayRow[]
  /** minutes before a shift's start an arrival still belongs to it (the night shift window setting) */
  night_shift_window: number }

export const MARKS = ['present', 'absent', 'sick'] as const
export type Mark = (typeof MARKS)[number]
/** The rarer leave types behind «⋯»; never annual, casual or unpaid, which need a leave request. */
export const MORE = ['rest', 'other'] as const

/** What the screen holds for one person before «حفظ اليوم»: the site (a work site or a leave type), the two times, and a note when typed (undefined: untouched). */
/** `version`: the day's version the draft was made against, sent with it, so a stale draft (restored after a reload) gets a 409, never overwrites. */
/** `version` is the day's version the draft was made against; `name` is the person's, kept so a dropped draft can be named once its row is gone. */
export type Draft = { site_id: string | null; in_time: string | null; out_time: string | null; note?: string | null; advance_request?: string | null; version?: number | null; name?: string }
export type Drafts = Record<string, Draft>

/** The people whose earlier field day still has no departure: the banner above the list names them. */
export const openDays = (rows: SiteDayRow[]) => rows.filter((r) => r.why_not === 'open_day' && r.open_date)

/** The status button a day presses on `siteId`'s list: a work day at that site is present (one at another site is only a hint), the absent and sick leave days their own; anything else none. */
export function markOf({ state, site_id, leave_code }: Pick<SiteDayRow['day'], 'state' | 'site_id' | 'leave_code'>, siteId: string): Mark | null {
  if (state !== 'stored') return null
  if (leave_code === null) return site_id === siteId ? 'present' : null
  return leave_code === 'absent' || leave_code === 'sick' ? leave_code : null
}

const stored = (r: SiteDayRow): Draft | null => (r.day.state === 'stored' ? { site_id: r.day.site_id, in_time: r.day.in_time, out_time: r.day.out_time } : null)

/** The day as the screen shows it: the unsaved draft, else what is stored, else nothing. */
export const current = (r: SiteDayRow, drafts: Drafts): Draft | null => drafts[r.employee.id] ?? stored(r)

/** Present at this site, by the screen's current value. */
export const isPresent = (d: Draft | null, siteId: string) => d !== null && d.site_id === siteId

/**
 * «حضور الكل»: every editable person with nothing recorded (no stored day, no draft) becomes present at `siteId` from their shift
 * start, with the departure left empty. A typed arrival, an absence and a stored leave day are left as they are.
 */
export function markAllPresent(rows: SiteDayRow[], drafts: Drafts, siteId: string): Drafts {
  const next = { ...drafts }
  for (const r of rows) if (r.can_edit && r.day.state === 'missing' && !drafts[r.employee.id]) next[r.employee.id] = { site_id: siteId, in_time: r.shift.start, out_time: null }
  return next
}

/** How many people «حضور الكل» would mark. */
export const markAllCount = (rows: SiteDayRow[], drafts: Drafts, siteId: string) => Object.keys(markAllPresent(rows, drafts, siteId)).length - Object.keys(drafts).length

/** «انصراف الكل»: everyone editable who is present here with an arrival and no departure leaves at their shift end. A typed departure stays. */
export function checkOutAll(rows: SiteDayRow[], drafts: Drafts, siteId: string): Drafts {
  const next = { ...drafts }
  for (const r of rows) {
    const d = current(r, drafts)
    if (r.can_edit && d && isPresent(d, siteId) && d.in_time && !d.out_time) next[r.employee.id] = { ...d, out_time: r.shift.end }
  }
  return next
}

/** How many people «انصراف الكل» would check out. */
export const checkOutCount = (rows: SiteDayRow[], drafts: Drafts, siteId: string) => {
  const next = checkOutAll(rows, drafts, siteId)
  return rows.filter((r) => next[r.employee.id] !== drafts[r.employee.id]).length
}

const noteChanged = (r: SiteDayRow, d: Draft) => d.note !== undefined && (d.note || null) !== (r.day.state === 'stored' ? r.day.note : null)

/** Whether the draft differs from the stored day (only those rows are sent). */
export function changed(r: SiteDayRow, d: Draft | undefined): boolean {
  if (!d) return false
  const s = stored(r)
  return !s || s.site_id !== d.site_id || s.in_time !== d.in_time || s.out_time !== d.out_time || noteChanged(r, d) || d.advance_request !== undefined
}

/** What is still open on the screen: people with nothing recorded, and present people with no departure. Leave days count as recorded. */
export function counts(rows: SiteDayRow[], drafts: Drafts, siteId: string, nightWindow: number) {
  let present = 0
  let away = 0
  let unrecorded = 0
  let noCheckout = 0
  let late = 0
  for (const r of rows) {
    const d = current(r, drafts)
    if (!d) {
      if (r.day.state === 'missing') unrecorded++
      else away++ // a derived weekly off or holiday
    } else if (isPresent(d, siteId)) {
      present++
      if (d.in_time && !d.out_time) noCheckout++
      if (isHhmm(d.in_time) && (arrivalDiff(d.in_time, r.shift, nightWindow) ?? 0) > 0) late++
    } else away++
  }
  return { present, away, unrecorded, noCheckout, late }
}

/** The save body: changed rows only, each with the version it was read at. A leave day sends no times. */
export function saveBody(siteId: string, date: string, rows: SiteDayRow[], drafts: Drafts) {
  return {
    site_id: siteId,
    date,
    rows: rows.filter((r) => changed(r, drafts[r.employee.id])).map((r) => {
      const d = drafts[r.employee.id]!
      const work = d.site_id === siteId
      return {
        employee_id: r.employee.id, version: d.version !== undefined ? d.version : r.day.version, site_id: d.site_id, in_time: work ? d.in_time : null, out_time: work ? d.out_time : null,
        ...(work && d.advance_request !== undefined && { advance_request: d.advance_request }),
        ...(noteChanged(r, d) && { note: d.note || null }),
      }
    }),
  }
}

const minutes = (hhmm: string) => Number(hhmm.slice(0, 2)) * 60 + Number(hhmm.slice(3, 5))

type Shift = SiteDayRow['shift']

/** The shift on its own timeline (calculations §2c; the same rule as `DayRules`, display only): start, length (0: 24 h or more) and the arrival slack. */
const shape = (shift: Shift, nightWindow: number) => {
  const start = minutes(shift.start)
  const length = (minutes(shift.end) - start + 1440) % 1440
  return { start, length, slack: Math.min(Math.floor((1440 - length) / 2), nightWindow) }
}

/** A shift whose arrival window or end leaves the day [00:00, 24:00). */
export const isNightShift = (shift: Shift, nightWindow: number) => {
  const { start, length, slack } = shape(shift, nightWindow)
  return length > 0 && (start - slack < 0 || start + length > 1440)
}

/** The arrival in minutes on the shift's timeline: negative before the start's midnight, 1440 or more the next day. */
const arrivalAt = (arrival: string, shift: Shift, nightWindow: number) => {
  const { start, length, slack } = shape(shift, nightWindow)
  const at = minutes(arrival)
  return length > 0 ? ([at, at - 1440, at + 1440].find((a) => a >= start - slack && a < start + length) ?? at) : at
}

const departureAt = (out: string, arrival: number) => {
  let at = minutes(out)
  while (at < arrival) at += 1440
  return at
}

/** Late, overtime and early minutes of a day, as `DayRules::shiftMinutes` (shown only; payroll never reads this). */
export const shiftMinutes = (shift: Shift, arrival: string, out: string, nightWindow: number) => {
  const { start, length } = shape(shift, nightWindow)
  const a = arrivalAt(arrival, shift, nightWindow)
  const o = departureAt(out, a)
  return { late: Math.max(0, a - start), ot: Math.max(0, o - (start + length)), early: Math.max(0, start + length - o) }
}

/** The arrival against the shift start: positive = late (raw minutes; payroll takes the daily grace off once, calculations §0a). */
export const arrivalDiff = (arrival: string | null, shift: Shift, nightWindow: number): number | null => (arrival ? arrivalAt(arrival, shift, nightWindow) - minutes(shift.start) : null)

/** The departure against the shift end: negative = left early, positive = stayed later (a time difference only; overtime needs HR's approval). A day with no arrival reads the departure as it. */
export const departureDiff = (out: string | null, arrival: string | null, shift: Shift, nightWindow: number): number | null => {
  if (!out) return null
  const { start, length } = shape(shift, nightWindow)
  return departureAt(out, arrivalAt(arrival ?? out, shift, nightWindow)) - (start + length)
}
