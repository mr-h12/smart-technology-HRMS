# Smart Tech HRMS

HR and payroll for Smart Technology's office staff, site engineers, permanent site workers and day laborers in Alexandria. It replaces the company's Excel workbooks.

## People

**Employee** (موظف):
Anyone the company pays, of any employee type. Most employees have no system account; a site manager can be both an employee and an account holder, linked one to one (at most one account per employee and one employee per account), and the link grants nothing on their pay.
_Avoid_: staff member, worker (as the general term), user

**Employee type**:
One of office (موظفين مثبتين شركة), engineer (مهندسين), permanent worker (عمال مثبتين) or day laborer (عمال باليومية). Each type has its own payroll cycle. An employee's type can change over time.
_Avoid_: category, contract type

**Monthly staff**:
Office staff, engineers and permanent workers together: everyone paid a monthly salary.
_Avoid_: permanent employees, مثبتين (alone; it is ambiguous)

**Site manager** (مدير الموقع):
An account holder who covers one or more sites (a site has one site manager; a manager may cover several sites, owner, 2026-11-19) and records attendance and absence for the people they reach on a date: the workers whose home site is one of their sites, and the engineers assigned to them. Office staff are in no site manager's reach. A site manager never sees or sets wages; HR owns them. Exception (owner, 2026-11-19): a site manager proposes a daily wage for a new day laborer they add, or a new daily wage for a day laborer they reach (Youssef, 2026-11-19, #79), and sees that proposal's outcome only when they open it (the wage HR approved, or HR's required reason for refusing); their list of proposals carries no figure (Youssef, 2026-11-19). A site manager never reaches their own employee record: HR records their attendance, leave and requests like anyone else's (owner, 2026-11-12).
_Avoid_: team lead, مسؤول التيم (chosen 2026-11-03, dropped 2026-11-04), supervisor; manager or مدير alone only where the site is obvious

**Fingerprint name**:
The English name an office employee has on the fingerprint device, used to match its export to the employee.
_Avoid_: English name, device ID

**Employee ID** (الرقم الوظيفي):
The number the company gives each employee; stored as the employee's `code`, a whole number from 0. It stays visible. A number is never reissued: a new employee gets the highest ID ever issued + 1, even after renumbering, and a deleted employee's ID stays theirs. HR (permission `employee.edit_code`) may change an ID to any free number from 0 up to the highest issued, or swap it with another employee's. Changing an employee's ID or Arabic name after an attendance template download refuses that employee's rows in the old template; download a fresh one.
_Avoid_: الكود; code (in the UI)
0 is the CEO's ID and no one else's: whoever holds 0 is the CEO. It is given only while no one holds it, and never swapped. Employees are selected by name; the ID tells two people with the same name apart and keys imports and pasted batches.

**Archive** (الأرشيف):
The employees whose termination date has passed. The termination day itself is still worked, so an employee leaves the active list the day after. Reactivating an archived employee clears the termination date and reason, which counts the days since as employed again.
Archived employees are hidden everywhere by default: in no list, search, picker, count or alert (owner, 2026-11-11). Only all-scope viewers reach them, through the Archive view of the employees list, on a read-only page whose only actions are Reactivate and correcting the termination date or reason; a site manager never reaches them. HR shows them on the period grid («إظهار من تركوا العمل») to finish their last days. The lock and payroll still include them.
Archiving deactivates the employee's linked account: at once when the termination date saved has already passed, else at 00:05 Cairo on the day after it (owner, 2026-11-12). Reactivating the employee leaves the account inactive; it is reactivated by hand, after the employee.
_Avoid_: inactive list, deleted (a deleted employee is gone from both lists)

**View as** (عرض كـ):
The developer uses the app as another account, without its password, for at most 30 minutes; the audit log names the developer as the actor, on behalf of that account. In code: the permission `user.impersonate`, `user_sessions.impersonator_id` and `audit_log.on_behalf_of`.
_Avoid_: log in as, switch user; impersonate outside those code names

## Work and attendance

**Site** (موقع):
A place where a day of work is done, usually a client location.
_Avoid_: location, project, place (المكان)

**Home site** (الموقع الأساسي):
The site a worker belongs to from a date until HR moves them. A worker helping at another site, even for one day, is moved there first; a day laborer's one-day move is a crew change instead (see Crew). A one-day visit HR records through the site workbook needs neither: the day alone is at the visited site. A site manager's own writes still need the home site (owner, 2026-11-12). An office employee may hold one too, set by HR, but it only lists them at that site in HR's attendance filter: it gives no site manager reach and changes no pay, fare or site costing (owner, 2026-11-08). Engineers have none: where an engineer is comes from their recorded days.
_Avoid_: current site, assigned site

**Crew** (طاقم):
The day laborers on a site's list for one date: those whose home site it is, changed for that date only by the site manager's crew changes (add someone to today's crew, move them between their own sites, or take them off). A crew change never touches the home site, yesterday's records or tomorrow's list (owner, 2026-11-04).
_Avoid_: team, gang, roster (that is the whole list, workers and engineers)

**Proposed laborer** (عامل مقترح):
A new day laborer a site manager adds to today's crew, with a three-part name, gender, an optional 14-digit national ID, optional mobile and a proposed wage (owner, 2026-11-19); a name or national ID someone already has shows that person first. HR's site workbook can also create one, with a national ID, an optional mobile, residence and proposed wage, and gender male until HR changes it (the owner's default, 2026-11-12); with no proposed wage HR sets the wage on the employee's page. They have no home site and no pay row until HR approves the wage; if HR refuses it, they end on that day and leave every crew, and the days already recorded wait for HR.
_Avoid_: temporary worker, new hire

**Proposed wage** (أجر مقترح):
The daily wage a site manager types for a proposed laborer, or the new daily wage they propose for a day laborer they reach (a wage change, with an optional reason HR reads). A request, never a pay rate: HR sets the wage when approving it. A wage change applies from the date HR picks on approval, which may be past but not inside a locked period, not on a date that already has a pay row and not before a later pay row (Youssef, 2026-11-22); refusing it changes nothing on the laborer. One proposal per laborer waits at a time (accepted by Youssef, 2026-11-22). The site manager never sees a stored wage. Exception (owner, 2026-11-19): a site manager proposes a daily wage for a new day laborer they add, or a new daily wage for a day laborer they reach (Youssef, 2026-11-19, #79), and sees that proposal's outcome only when they open it (the wage HR approved, or HR's required reason for refusing); their list of proposals carries no figure (Youssef, 2026-11-19).
_Avoid_: wage, rate

**Leave day-type**:
A non-work value recorded instead of a site for a day: Friday, Saturday, official holiday, sick, rest, absent (غ). It gets its own row in site costing. Stored as a `sites` row with `kind=leave` and a `leave_code`; the UI calls them أنواع الإجازات / Leave types and never "leave site".
_Avoid_: leave site

**Leave request** (طلب إجازة):
A request for annual, casual, sick or unpaid leave over a date range, filed by a site manager or HR, approved, refused or escalated to the CEO by HR, and cancellable; approval writes its days into attendance and cancelling an approved one clears them.

**Leave balance** (رصيد الإجازات):
A monthly employee's annual entitlement for the year, plus the days carried in from the year before, minus the annual and casual days stored in attendance and the days HR records as used before the system; it may go negative.

**Carry-over** (ترحيل الرصيد):
HR's year-end decision, per employee and from 2027, to move the remaining leave balance of a year into the next, where it is its own line «رصيد مُرحَّل» (carried in); an undecided employee carries nothing.

**Leave cash-out** (صرف نقدي للإجازات):
HR's year-end request, for an employee with 3 or more full years of service on Dec 31, to pay the remaining balance at the day value of their type; the CEO approves it, and the amount is added to the employee's first payroll period of the next year.

**Annual leave** (اعتيادية):
A paid leave day-type that counts against the leave balance.

**Casual leave** (عارضة):
A paid leave day-type that counts against both the leave balance and its own yearly casual cap (a setting, never above the entitlement).

**Unpaid leave** (بدون أجر):
A leave day-type that deducts a day's pay and leaves the balance alone; approval writes it for days beyond the balance.

**Residence** (محل الإقامة):
The town an employee travels from. Together with the site it sets the fare.
_Avoid_: السكن; address, home

**Shift**:
An employee's scheduled start and end time. Lateness and overtime are measured against it.
_Avoid_: schedule, working hours

**Late permission** (إذن تأخير):
An approved request that cancels one day's lateness.

**Early leave** (انصراف مبكر):
Either a one-day permission to leave before shift end, or a permanent change to the employee's shift.

**Attendance day** (يوم حضور):
One employee's record for one date: one site, one leave day-type, or (office) present. A day with none is a missing day, never an absence.
_Avoid_: timesheet row, punch

**Punch** (بصمة):
One time the fingerprint device recorded for one person, read from its Excel export. The fingerprint import reduces one office employee's punches on a date to that attendance day's in and out times; a punch is never an attendance day.
_Avoid_: check-in (for the raw record), swipe

**Open day** (يوم مفتوح):
A field day (engineer, permanent worker, day laborer) with an arrival and no departure, in a period that is not locked. The site manager records no later day for that person until it is completed; past the yesterday window they may still add its departure, and HR hears of it at once. A period with an open day cannot be locked. Office days are never open days.
_Avoid_: incomplete day, missing checkout

**Attendance lock** (قفل الحضور):
HR's freeze of one group's period; nobody edits until HR reopens with a reason.
_Avoid_: close (that is the Release 2 payroll period close)

**Official holiday** (إجازة رسمية):
A named day or period of consecutive days off for everyone (such as Eid), kept in Settings; holidays never overlap.
_Avoid_: public holiday, vacation

**Derived day** (يوم تلقائي):
A weekly off day or official holiday the system fills in until HR records the day; stored at lock.
_Avoid_: default day, auto row

**Day sheet** (كشف اليوم):
One group's attendance for one date, where HR marks many employees at once. The group All lists every type for reading only; each row's Details opens the day editor.
_Avoid_: roll call, check-in screen

**Site workbook** (ملف الموقع):
An Excel file HR downloads empty for one site and up to 31 days, one sheet per day. The site manager fills it by name: each person's status, times, advance and note, and a new day laborer's details. HR uploads it, previews and confirms. Every day it records is HR's and is at that site for that date only. It sits beside the per-type attendance template, which takes one site or leave day-type per cell (owner, 2026-11-12).
_Avoid_: site sheet, site template, Excel file (alone)

**Last site** (آخر موقع):
The work site of an employee's latest recorded work day in the 7 days before a date.
_Avoid_: yesterday's site

## Pay

**Salary** (المرتب):
A monthly employee's basic plus raise.
_Avoid_: basic (on its own), wage

**Insured basic** (الأساسي التأميني):
The part of salary shown as "basic" on the payslip; the rest is incentives.
_Avoid_: basic salary

**Monthly insurance deduction** (خصم التأمينات الشهري):
The fixed amount taken from a monthly employee's pay every period for social insurance (the employee share), the employee's own (dated with the pay; in code `insurance_deduction`) or else their type's (dated by payroll period; `insurance_type_amounts`).
_Avoid_: insured basic (that splits the salary and deducts nothing)

**Incentives** (حوافز):
Salary minus insured basic.
_Avoid_: allowances

**Daily wage** (اليومية):
What a day laborer earns for one worked day.
_Avoid_: wage tier, rate, grade

**Site allowance** (بدل):
An extra amount a site adds to a day laborer's day, as a share of the daily wage or a fixed amount.
_Avoid_: bonus, extra

**Fare** (المواصلات):
The transport amount paid for travelling from a residence to a site, full or half.
HR sets every fare; the site manager reads their own team's and may ask HR to change one (a **Fare change request**, 2026-11-19). The residence × site amount is the **default**; a per-worker **override** wins over it. Engineers get a fare only by override; a day laborer with no fare gets 0.
_Avoid_: الأجرة; transport allowance (for office Borg El Arab trips, see Borg El Arab transport)

**Fare change request** (طلب مواصلات):
A site manager's request that HR set one employee's daily fare at one of their sites: the amount asked and a reason. It waits for HR, one at a time per employee and site; the fare in force holds until HR approves it as asked or at a revised amount from a date HR picks, or rejects it with a reason (owner, 2026-11-19). **Stopped (owner, 2026-12-15):** HR alone sets fares; a site manager has no transport screen and sends no request. The table keeps the history; the requests still pending were refused.
_Avoid_: fare edit (the manager never sets a fare)

**Borg El Arab transport** (بدل انتقالات البرج):
An office employee's allowance for each day spent in Borg El Arab (برج العرب, the city) on site or sales visits to customers: a day's pay ÷ the setting `tower_transport_divisor` (seeded 4). The code keeps the `tower_` names; they mean Borg El Arab. One Borg El Arab allowance for now; a list of destinations, each with its own rate, is built only when a second destination exists, and today's Borg El Arab days become its first entry (owner, 2026-12-07).
_Avoid_: tower

**Day cost**:
What one recorded day costs the company: day rate plus that day's extras. Summed per site for site costing.

**Advance** (سلفة):
Money given ahead of pay and recovered in one payment or in installments.
_Avoid_: loan

**Grace period** (دقائق السماح):
The first 15 late minutes of a day, which cost nothing. Applied once per day: arriving 08:15 for an 08:00 start costs nothing, 08:20 costs 5 minutes.

**Chargeable late minutes**:
A day's late minutes minus the grace period, never below zero. Only these are deducted.
_Avoid_: net late minutes (that is the period's sum after exemptions)

**Lateness multiplier** (معامل التأخير):
How many minutes of pay one chargeable late minute costs. It belongs to the employee type, not to the person or the job title: 1 for office staff, 1.5 for engineers, 2 for permanent workers and day laborers.
_Avoid_: penalty rate, lateness factor

**Lateness deduction** (خصم التأخير):
Chargeable late minutes × the employee's minute rate × their type's lateness multiplier. A different thing from the absence deduction, early leave and overtime, which have their own rules.

**Absence deduction** (خصم الغياب):
The pay lost for a full day absent (غ). Separate from lateness: a lateness multiplier of 1 exempts no one from it.

**Override**:
A value HR types in place of one the system computed, with a reason.
_Avoid_: manual edit, adjustment

**Payroll sheet** (المرتبات):
One group's payroll for one period: a line per employee who holds the group's type on some day of the period (leavers included), with each component's computed value, payroll override and final value, the net, the flags and a totals row; each line opens to its days. It is computed on read from attendance and the payroll entries while the period is open (editable, also after the attendance lock), and served from the payroll snapshot while the period is closed or approved (read-only).
_Avoid_: payroll run, payslip (that is one employee's PDF)

**Payslip** (مفردات مرتب):
The PDF of one employee's pay for one approved payroll period, with its own serial. Frozen at generation from the approved snapshot: it prints no live data and never recomputes. Every type gets one (a day laborer's is a half month, with its days); each carries the stamps of the HR who closed the period and the CEO who approved it (owner, 2026-12-18).
_Avoid_: payroll sheet (that is a whole group's period)

**Payroll close** (إغلاق المرتبات):
HR's freeze of one group's payroll period, after the attendance lock. The CEO then approves it (mandatory for every period) or refuses it with a reason, which reopens it to HR; HR can withdraw a closed period. An approved one is final (owner, 2026-12-23). A frozen period (closed or approved) refuses entries, overrides and advance changes that alter its deduction.
_Avoid_: lock (that is the attendance lock)

**Payout** (الصرف):
HR's recording of how and when each employee's net was paid, line by line, while the group's payroll period is approved. The system sends nothing to a bank. Payments stay on the approved period; only cancelling removes one.
_Avoid_: payslip (item 7), advance (a loan)

**Payment** (دفعة):
One recorded amount paid to one employee for one group-period, with its paid date and method. HR can cancel it with a reason; the row stays.
_Avoid_: advance (a loan, see Advance)

**Payment method** (طريقة الصرف):
How a payment was made: cash or bank transfer.

**Remaining** (المتبقي):
A line's due (the net, rounded to 2 decimals, never below zero) minus its active payments, never below zero. A payment cannot exceed it.

**Payout difference** (فرق الصرف):
A line whose payments no longer match its approved net after a reopen (none since 2026-12-23): remaining to pay, or overpaid (مدفوع زيادة). The system never recovers an overpayment.

**Payroll snapshot** (لقطة المرتبات):
The sheet, settings and rates stored when HR closes a period; the frozen period is served from it. Withdraw and refusal keep it as an old version and the next close stores a new one.

**Payroll entry** (مدخلات المرتبات):
HR's inputs for one employee in one period, the values payroll cannot compute: a bonus (office, day laborers); a deduction with its reason (field types); office's negligence deduction, lateness exemption, travel and Borg El Arab days and overtime minutes (advances are no entry field: they come from the Advances ledger); the insurance shares and income tax (monthly staff); a note. A type takes only its own fields; blank counts as 0. The English UI calls it Payroll inputs or HR's inputs; in code: the table `payroll_entries`.

**Payroll override** (قيمة بديلة):
An override of one component of one employee's line on the payroll sheet, the net included. It keeps the computed value it replaced, so the line shows "inputs changed" when that value moves later; HR reverts it with a reason. A component has one live payroll override; a net override replaces the net, any other moves the net by its change.

**Advance** (سلفة):
Money an employee takes before pay: a day's advance amount on the attendance sheet (the disbursement) or a manual advance HR types (date, amount, installments, note; also an opening balance). HR chooses one payment or installments for every advance.
_Avoid_: loan, request (the paper request is a separate record)

**Advances ledger** (سجل السلف):
The record of every advance, its installments, repayments and balance, read by the three payroll engines for what a period deducts. It is the only source of the Advances component; the day's advance amount stays the disbursement record.

**Installment** (قسط):
The part of an advance a pay period deducts: the balance ÷ the installments left, the last taking the remainder. Periods are those of the employee's type; an override of the Advances component is the amount actually deducted and re-spreads the rest.

**Due date** (تاريخ الاستحقاق):
The date of an advance's first installment (owner, 2026-12-14). With one, the system stores equal dated installments, one per period of the employee's type from the period holding it (`advance_installments`); without one, the advance follows the older rule.

**Deduct from salary** (الخصم من المرتب):
A flag on each installment (owner, 2026-12-14), on by default. An installment without it is repaid in cash (the UI says «نقدي»; an advance with only cash rows «سداد نقدي», with some «سداد نقدي جزئي»): payroll never deducts it, and HR is reminded when it falls due. The checkbox on the add and plan dialogs is a shortcut that sets every open installment at once. Closed periods keep what they deducted.

**Repayment** (سداد):
Cash HR receives against one advance, dated. It lowers the balance and the installment of its own period, and re-spreads the remaining installments.

**Balance** (الرصيد):
What the employee still owes on an advance (or in total) as of a date: the amount less what ended periods deducted and the repayments to that date. A balance left after the last pay period holds back a termination date.

**Period** (فترة):
One payroll cycle for one employee type: 26th → 25th of the next month (office too, in every month, owner 2026-12-20), or half month (day laborers). A period whose payroll is closed or approved is read-only.
_Avoid_: month, payroll run

## Leaving

**Custody** (عهدة):
An item the company has handed to an employee, such as a mobile line or a device.
Its status is held, in repair, returned, lost or damaged, or retired; the first two are open (owner 2026-12-16). «العهد» is the page listing every custody item.
_Avoid_: asset (for a held item)

**Clearance** (إخلاء طرف):
Certification that a leaving employee has returned all custody. It cannot be issued while custody is open.

**End-of-service bonus** (مكافأة نهاية الخدمة):
A one-time amount paid to a leaver, suggested by the system and set by HR.
_Avoid_: gratuity

## HR forms

**Form serial** (الرقم المسلسل للنموذج):
The number assigned within one form type. The unsigned and approved versions of a document share a serial. Regeneration issues a new serial.

**Form snapshot** (نسخة النموذج):
An immutable copy of an HR form and the values used to produce it. Approval creates a separate snapshot and retains the unsigned copy.

**Issued form** (نموذج صادر):
One generated PDF of an HR form, identified by its form serial and stage.

**Signature image** (صورة التوقيع):
An image of an approver's own signature: the name they type, in the style they pick. A form uses the version in force when the document was approved.
