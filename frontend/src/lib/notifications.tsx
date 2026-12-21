import type { TFunction } from 'i18next'
import type { ReactNode } from 'react'
import { Trans } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { formatTime, intlLocale, localName } from '@/components/form'
import { useSave } from '@/lib/query'
import { reminderPath } from '@/lib/reminders'


export type Named = { id: string; code: number; name_ar: string; name_en: string | null } | null
type Base = { id: string; date: string; ref: string | null; read_at: string | null }
// open and crew_changes since 2026-11-05: an older alert has missing days only
type MissingDays = Base & { type: 'attendance_missing_days'; data: { date: string; groups: { group: string; period_start: string; period_end: string; missing: number; open?: number; crew_changes?: number }[] } }
type LeaveAnniversary = Base & { type: 'leave_anniversary'; data: { employee_id: string; hire_date: string }; employee: Named }
type RequestData = { employee_id: string; request_id: string; kind: string; from_date: string; to_date: string; days: number }
type LeaveRequested = Base & { type: 'leave_requested'; data: RequestData; employee: Named }
type LeaveEscalated = Base & { type: 'leave_escalated'; data: RequestData; employee: Named }
type LeaveDecided = Base & { type: 'leave_decided'; data: RequestData & { status: 'approved' | 'refused' }; employee: Named }
type LeaveCancelled = Base & { type: 'leave_cancelled'; data: RequestData; employee: Named }
// no amount since 2026-11-19 (an older notification may still carry daily_wage; it is never shown)
type WageProposed = Base & { type: 'wage_proposed'; data: { employee_id: string; site_name_ar: string; site_name_en: string | null }; employee: Named }
type WageDecided = Base & { type: 'wage_approved' | 'wage_refused'; data: { employee_id: string; proposal_id: string }; employee: Named }
// a site manager's transport request (HR) and HR's decision on it (the manager); ids and the site's name only, never an amount
type FareRequested = Base & { type: 'fare_requested'; data: { employee_id: string; request_id: string; site_name_ar: string; site_name_en: string | null }; employee: Named }
type FareDecided = Base & { type: 'fare_approved' | 'fare_refused'; data: { employee_id: string; request_id: string }; employee: Named }
type PastEdit = Base & { type: 'attendance_past_edit'; data: { employee_id: string; date: string; out_time: string; site_name_ar: string; site_name_en: string | null; group: string; period_start: string }; employee: Named }
// a site manager signed people's period (owner, 2026-12-02): HR hears once per signing
type AttendanceSigned = Base & { type: 'attendance_signed'; data: { group: string; period_start: string; count: number; manager_name: string } }
type AttendanceRequestCreated = Base & { type: 'attendance_request_created'; data: { request_id: string; kind: string; status: string; site_id: string } }
type AttendanceRequestDecided = Base & { type: 'attendance_request_decided'; data: AttendanceRequestCreated['data'] }
// date reminders (spec 2026-11-26): the ref is the employee, or the document for a document expiry
type ReminderData = { employee_id: string; event_date: string }
type ReminderContractEnd = Base & { type: 'reminder_contract_end'; data: ReminderData; employee: Named }
type ReminderProbationEnd = Base & { type: 'reminder_probation_end'; data: ReminderData; employee: Named }
type ReminderDocumentExpiry = Base & { type: 'reminder_document_expiry'; data: ReminderData & { document_id: string; kind: string }; employee: Named }
// the payroll period's close and CEO decision (HR and CEO); a period only, never an amount. reason: the refusal's, cut at 500
type PayrollNotice = Base & { type: 'payroll_closed' | 'payroll_approved' | 'payroll_refused'; data: { group: string; period_start: string; number: number; reason?: string } }
// a cash advance installment that is due and unpaid (the ref is the advance); amount is what is still unpaid of it
type AdvanceCashDue = Base & { type: 'advance_cash_installment_due'; data: { employee_id: string; advance_id: string; due_date: string; amount: string }; employee: Named }
// a leave cash-out HR asked for (the CEO) and the CEO's decision on it (HR); ids and the year only, never an amount (owner, 2026-12-13)
// choice: a carry also waits for the CEO since the leave decision of 2026-12-09; older notices have no choice and are cash-outs
type CashoutData = { employee_id: string; decision_id: string; year: number; choice?: 'carry' | 'cashout' }
type LeaveCashoutRequested = Base & { type: 'leave_cashout_requested'; data: CashoutData; employee: Named }
// unpaid: approved for a leaver whose last payroll period was already closed, so no sheet pays it (owner, 2026-12-18)
type LeaveCashoutDecided = Base & { type: 'leave_cashout_decided'; data: CashoutData & { status: 'approved' | 'refused'; unpaid?: true }; employee: Named }
// a site manager submitted a review (HR) and HR returned it (the site manager); ids only, never a score (owner, 2026-12-15)
type PerformanceNotice = Base & { type: 'performance_submitted' | 'performance_returned'; data: { employee_id: string; cycle_id: string; review_id: string }; employee: Named }
export type Notification = PerformanceNotice | LeaveCashoutRequested | LeaveCashoutDecided | AdvanceCashDue | AttendanceSigned | PayrollNotice | AttendanceRequestCreated | AttendanceRequestDecided | MissingDays | LeaveAnniversary | LeaveRequested | LeaveEscalated | LeaveDecided | LeaveCancelled | WageProposed | WageDecided | FareRequested | FareDecided | PastEdit
  | ReminderContractEnd | ReminderProbationEnd | ReminderDocumentExpiry

/** One clickable line: what it says, the muted line under it, and where it opens (null: it only marks the notification read). */
export type Line = { key: string; text: ReactNode; detail: string; to: string | null }
/** A notification with a `title` is a group of lines under that title; without one it is a single line. */
export type View = { title?: string; lines: Line[] }
export type Ctx = { t: TFunction; lang: string }

/** A payroll close, approval or refusal: the group and period start (a refusal adds its reason); it opens that period's sheet. */
const payrollLine = (key: string, n: PayrollNotice, { t }: Ctx): View => ({
  lines: [{
    key: n.id,
    text: t(key, { number: n.data.number }),
    detail: [t(`attendance.group.${n.data.group}`), n.data.period_start, ...(n.data.reason ? [n.data.reason] : [])].join(' · '),
    to: `/payroll?${new URLSearchParams({ group: n.data.group, period: n.data.period_start })}`,
  }],
})

/** HR's decision on a wage the site manager proposed: it opens that request. */
const wageDecided = (key: string, n: WageDecided, ctx: Ctx): View => ({
  lines: [{ key: n.id, text: named(key, n.employee, ctx), detail: ctx.t('notifications.wageDecidedDetail'), to: `/my-wage-proposals?proposal=${n.data.proposal_id}` }],
})

/** A review to decide (HR) or to fix (the site manager): it opens the cycle's list. */
const performanceLine = (key: string, n: PerformanceNotice, ctx: Ctx): View => ({
  lines: [{ key: n.id, text: named(key, n.employee, ctx), detail: ctx.t('notifications.performanceDetail'), to: `/performance?cycle=${n.data.cycle_id}` }],
})

/** HR's decision on a transport request, from before the requests stopped (owner, 2026-12-15): the site manager has no screen to open. */
const fareDecided = (key: string, n: FareDecided, ctx: Ctx): View => ({
  lines: [{ key: n.id, text: named(key, n.employee, ctx), detail: ctx.t('notifications.fareDecidedDetail'), to: null }],
})

/** A line about one leave request: `key` names the text, the detail is its kind and dates, and it opens the request. */
const requestLine = (key: string, n: LeaveRequested | LeaveEscalated | LeaveDecided | LeaveCancelled, ctx: Ctx): View => ({
  lines: [{
    key: n.id,
    text: named(key, n.employee, ctx),
    detail: ctx.t('notifications.leaveRequested.detail', { kind: ctx.t(`attendance.leaveName.${n.data.kind}`), from: n.data.from_date, to: n.data.to_date }),
    to: `/leave?request=${n.data.request_id}`,
  }],
})

/** A leave cash-out line: it opens the year-end screen of its year. */
const cashoutLine = (key: string, n: LeaveCashoutRequested | LeaveCashoutDecided, ctx: Ctx): View => ({
  lines: [{ key: n.id, text: named(key, n.employee, ctx), detail: ctx.t('notifications.leaveCashoutDetail', { year: n.data.year }), to: `/leave-year-end?year=${n.data.year}` }],
})

/** A date reminder: who, the date (and the document's kind), and it opens where HR acts on it (reminderPath). */
const reminderLine = (key: string, n: ReminderContractEnd | ReminderProbationEnd | ReminderDocumentExpiry, ctx: Ctx): View => ({
  lines: [{
    key: n.id,
    text: named(key, n.employee, ctx),
    detail: n.type === 'reminder_document_expiry'
      ? ctx.t('notifications.reminderDocument', { kind: ctx.t(`enum.document.${n.data.kind}`), date: n.data.event_date })
      : ctx.t('notifications.reminderDate', { date: n.data.event_date }),
    to: reminderPath({ type: n.type.replace('reminder_', ''), employee_id: n.data.employee_id }),
  }],
})

const named = (key: string, employee: Named, { t, lang }: Ctx) =>
  employee ? <Trans i18nKey={`${key}.line`} components={{ name: <bdi>{localName(employee, lang)}</bdi>, code: <bdi dir="ltr">{employee.code}</bdi> }} /> : t(`${key}.unknown`)

/** Every type the bell shows, keyed by type; a type missing here is neither counted nor shown. */
export const VIEWS: { [K in Notification['type']]: (n: Extract<Notification, { type: K }>, ctx: Ctx) => View } = {
  attendance_missing_days: (n, { t }) => ({
    title: t('notifications.missingDays.title', { date: n.data.date }),
    lines: n.data.groups.map((g) => ({
      key: `${g.group}-${g.period_start}`,
      // the unrecorded days, then the open days and the day's crew changes when there are any (owner, 2026-11-05)
      text: [
        g.missing > 0 ? t('notifications.missingDays.line', { group: t(`attendance.group.${g.group}`), count: g.missing }) : t('notifications.missingDays.group', { group: t(`attendance.group.${g.group}`) }),
        ...(g.open ? [t('notifications.missingDays.open', { count: g.open })] : []),
        ...(g.crew_changes ? [t('notifications.missingDays.crew', { count: g.crew_changes })] : []),
      ].join(' · '),
      detail: t('notifications.missingDays.period', { start: g.period_start, end: g.period_end }),
      to: `/attendance?${new URLSearchParams({ group: g.group, period: g.period_start, tab: 'grid' })}`,
    })),
  }),
  leave_anniversary: (n, ctx) => ({
    lines: [{
      key: n.id,
      text: named('notifications.leaveAnniversary', n.employee, ctx),
      detail: ctx.t('notifications.leaveAnniversary.hired', { date: n.data.hire_date }),
      // a deleted employee (employee null) has no page to open; the year is the anniversary's, not today's
      to: n.employee && `/employees/${n.employee.id}?tab=leave&year=${n.date.slice(0, 4)}`,
    }],
  }),
  leave_requested: (n, ctx) => requestLine('notifications.leaveRequested', n, ctx),
  leave_escalated: (n, ctx) => requestLine('notifications.leaveEscalated', n, ctx),
  leave_decided: (n, ctx) => requestLine(`notifications.leaveDecided.${n.data.status}`, n, ctx),
  leave_cancelled: (n, ctx) => requestLine('notifications.leaveCancelled', n, ctx),
  // a site manager's new day laborer: the ref is the proposal, which HR approves or refuses on /wage-proposals
  performance_submitted: (n, ctx) => performanceLine('notifications.performanceSubmitted', n, ctx),
  performance_returned: (n, ctx) => performanceLine('notifications.performanceReturned', n, ctx),
  wage_proposed: (n, ctx) => ({
    lines: [{
      key: n.id,
      text: named('notifications.wageProposed', n.employee, ctx),
      detail: ctx.lang === 'en' ? n.data.site_name_en || n.data.site_name_ar : n.data.site_name_ar,
      to: n.ref ? `/wage-proposals?proposal=${n.ref}` : '/wage-proposals',
    }],
  }),
  // HR decided the proposing site manager's wage: the outcome (the approved wage or HR's reason) is on their request, never here
  wage_approved: (n, ctx) => wageDecided('notifications.wageApproved', n, ctx),
  wage_refused: (n, ctx) => wageDecided('notifications.wageRefused', n, ctx),
  fare_requested: (n, ctx) => ({
    lines: [{
      key: n.id,
      text: named('notifications.fareRequested', n.employee, ctx),
      detail: ctx.lang === 'en' ? n.data.site_name_en || n.data.site_name_ar : n.data.site_name_ar,
      to: '/team-fares',   // the requests stopped (owner, 2026-12-15); HR sets the fare there
    }],
  }),
  payroll_closed: (n, ctx) => payrollLine('notifications.payrollClosed', n, ctx),
  payroll_approved: (n, ctx) => payrollLine('notifications.payrollApproved', n, ctx),
  payroll_refused: (n, ctx) => payrollLine('notifications.payrollRefused', n, ctx),
  fare_approved: (n, ctx) => fareDecided('notifications.fareApproved', n, ctx),
  fare_refused: (n, ctx) => fareDecided('notifications.fareRefused', n, ctx),
  attendance_request_created: (n, { t }) => ({
    lines: [{
      key: n.id,
      text: t('attendanceRequests.newNotification'),
      detail: t(`attendanceRequests.type.${n.data.kind}`),
      to: `/attendance-requests?${new URLSearchParams({ request: n.data.request_id })}`,
    }],
  }),
  attendance_request_decided: (n, { t }) => ({
    lines: [{
      key: n.id,
      text: t(`attendanceRequests.type.${n.data.kind}`),
      detail: t(n.data.kind === 'advance' && n.data.status === 'approved' ? 'attendanceRequests.paid' : `attendanceRequests.status.${n.data.status}`),
      to: `/site-day?${new URLSearchParams({ site: n.data.site_id, date: n.date })}`,
    }],
  }),
  attendance_signed: (n, { t }) => ({
    lines: [{
      key: n.id,
      text: t('notifications.signed', { name: n.data.manager_name, count: n.data.count }),
      detail: [t(`attendance.group.${n.data.group}`), n.data.period_start].join(' · '),
      to: `/attendance?${new URLSearchParams({ group: n.data.group, period: n.data.period_start, tab: 'grid' })}`,
    }],
  }),
  // a departure the site manager entered after the yesterday window: an edit to a past day, which HR can correct (owner, 2026-11-05)
  attendance_past_edit: (n, ctx) => ({
    lines: [{
      key: n.id,
      text: n.employee
        ? <Trans i18nKey="notifications.pastEdit.line" values={{ date: n.data.date }} components={{ name: <bdi>{localName(n.employee, ctx.lang)}</bdi>, code: <bdi dir="ltr">{n.employee.code}</bdi> }} />
        : ctx.t('notifications.pastEdit.unknown', { date: n.data.date }),
      detail: ctx.t('notifications.pastEdit.detail', { time: formatTime(n.data.out_time, ctx.lang), site: ctx.lang === 'en' ? n.data.site_name_en || n.data.site_name_ar : n.data.site_name_ar }),
      to: `/attendance?${new URLSearchParams({ group: n.data.group, period: n.data.period_start, tab: 'grid' })}`,
    }],
  }),
  // HR collects a cash installment by hand: it opens the employee's advances tab
  advance_cash_installment_due: (n, ctx) => ({
    lines: [{
      key: n.id,
      text: n.employee
        ? <Trans i18nKey="notifications.advanceCashDue.line" components={{ name: <bdi>{localName(n.employee, ctx.lang)}</bdi>, amount: <bdi dir="ltr" className="whitespace-nowrap">{new Intl.NumberFormat(intlLocale(ctx.lang), { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(n.data.amount))}</bdi>, date: <bdi dir="ltr" className="whitespace-nowrap">{n.data.due_date}</bdi> }} />
        : ctx.t('notifications.advanceCashDue.unknown'),
      detail: ctx.t('notifications.advanceCashDue.detail'),
      to: n.employee && `/employees/${n.employee.id}?tab=advances`,
    }],
  }),
  leave_cashout_requested: (n, ctx) => cashoutLine(n.data.choice === 'carry' ? 'notifications.leaveCarryRequested' : 'notifications.leaveCashoutRequested', n, ctx),
  leave_cashout_decided: (n, ctx) => cashoutLine(`notifications.leave${n.data.choice === 'carry' ? 'Carry' : 'Cashout'}${n.data.status === 'approved' ? 'Approved' : 'Refused'}${n.data.unpaid ? 'Unpaid' : ''}`, n, ctx),
  reminder_contract_end: (n, ctx) => reminderLine('notifications.reminderContractEnd', n, ctx),
  reminder_probation_end: (n, ctx) => reminderLine('notifications.reminderProbationEnd', n, ctx),
  reminder_document_expiry: (n, ctx) => reminderLine('notifications.reminderDocumentExpiry', n, ctx),
}
export const view = (n: Notification, ctx: Ctx): View => {
  const v = (VIEWS[n.type] as (n: Notification, ctx: Ctx) => View)(n, ctx)
  // about an employee the reader cannot name (deleted, archived, out of reach): their page or request would be a 404, so the line only marks it read.
  // A wage or transport decision opens the site manager's own request, which stays theirs even once the employee is out of reach.
  const own = n.type === 'wage_approved' || n.type === 'wage_refused' || n.type === 'fare_approved' || n.type === 'fare_refused'
  return !own && 'employee' in n && n.employee === null && 'employee_id' in n.data ? { ...v, lines: v.lines.map((l) => ({ ...l, to: null })) } : v
}

/** The types the server lists, in the order the page's type filter shows them. */
export const KNOWN_TYPES = Object.keys(VIEWS) as Notification['type'][]

/** A line's click: marks the notification read (once) and opens its target; null `to` only marks it read. */
export function useOpenNotification() {
  const navigate = useNavigate()
  const save = useSave()
  return (n: Notification, to: string | null) => {
    if (!n.read_at) save(`/notifications/${n.id}/read`, { method: 'PATCH' }).catch((e: Error) => toast.error(e.message))
    if (to) navigate(to)
  }
}
