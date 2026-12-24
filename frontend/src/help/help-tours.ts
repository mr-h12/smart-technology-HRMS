import type { Tour } from './help-assistant'

/** Every tour of the help assistant, in menu order. Data only: see README.md for how to add one. */
export const TOURS: Tour[] = [
  {
    id: 'dashboard',
    group: 'nav.dashboard',
    title: 'help.tour.dashboard.title',
    abilities: ['dashboard.view'],
    steps: [
      { route: '/dashboard', selector: '[data-tour="dashboard-filters"]', title: 'help.tour.dashboard.month.title', body: 'help.tour.dashboard.month.body' },
      { route: '/dashboard', selector: '[data-tour="dashboard-sites"]', title: 'help.tour.dashboard.sites.title', body: 'help.tour.dashboard.sites.body', missing: 'help.tour.dashboard.missing' },
      { route: '/dashboard', selector: '[data-tour="dashboard-awaiting"]', title: 'help.tour.dashboard.awaiting.title', body: 'help.tour.dashboard.awaiting.body', missing: 'help.tour.dashboard.missing' },
    ],
  },
  {
    id: 'site-day',
    group: 'nav.siteDay',
    title: 'help.tour.siteDay.title',
    abilities: ['attendance.record.own'],
    steps: [
      { route: '/site-day', selector: '[data-tour="site-picker"]', title: 'help.tour.siteDay.pick.title', body: 'help.tour.siteDay.pick.body', waitForClick: '[data-tour="site-continue"]', unless: '[data-tour="site-day-bulk"]', missing: 'help.tour.siteDay.noSites' },
      { route: '/site-day', selector: '[data-tour="site-day-bulk"]', title: 'help.tour.siteDay.bulk.title', body: 'help.tour.siteDay.bulk.body' },
      { route: '/site-day', selector: '[data-tour="site-day-rows"]', title: 'help.tour.siteDay.rows.title', body: 'help.tour.siteDay.rows.body', missing: 'help.tour.siteDay.missing' },
      { route: '/site-day', selector: '[data-tour="site-day-save"]', title: 'help.tour.siteDay.save.title', body: 'help.tour.siteDay.save.body', placement: 'top', missing: 'help.tour.siteDay.missing' },
    ],
  },
  {
    id: 'add-laborer',
    group: 'nav.siteDay',
    title: 'help.tour.addLaborer.title',
    abilities: ['employee.crew.own', 'employee.propose_laborer.own'],
    steps: [
      { route: '/site-day', selector: '[data-tour="site-picker"]', title: 'help.tour.siteDay.pick.title', body: 'help.tour.siteDay.pick.body', waitForClick: '[data-tour="site-continue"]', unless: '[data-tour="site-day-bulk"]', missing: 'help.tour.siteDay.noSites' },
      { route: '/site-day', selector: '[data-tour="laborer-add"]', title: 'help.tour.addLaborer.open.title', body: 'help.tour.addLaborer.open.body', waitForClick: true, missing: 'help.tour.addLaborer.missing' },
      { route: '/site-day', selector: '[data-tour="laborer-dialog"]', title: 'help.tour.addLaborer.form.title', body: 'help.tour.addLaborer.form.body' },
    ],
  },
  {
    id: 'sign-off',
    group: 'nav.siteSignoff',
    title: 'help.tour.signOff.title',
    abilities: ['attendance.record.own'],
    steps: [
      { route: '/site-sign-off', selector: '[data-tour="signoff-controls"]', title: 'help.tour.signOff.period.title', body: 'help.tour.signOff.period.body' },
      { route: '/site-sign-off', selector: '[data-tour="signoff-list"]', title: 'help.tour.signOff.list.title', body: 'help.tour.signOff.list.body' },
      { route: '/site-sign-off', selector: '[data-tour="signoff-controls"]', title: 'help.tour.signOff.sign.title', body: 'help.tour.signOff.sign.body' },
    ],
  },
  {
    id: 'add-employee',
    group: 'nav.employees',
    title: 'help.tour.addEmployee.title',
    abilities: ['employee.create'],
    steps: [
      { route: '/employees', selector: '[data-tour="employee-add"]', title: 'help.tour.addEmployee.open.title', body: 'help.tour.addEmployee.open.body', waitForClick: true },
      { route: '/employees/new', selector: '[data-tour="field-name_ar"]', title: 'help.tour.addEmployee.name.title', body: 'help.tour.addEmployee.name.body' },
      { route: '/employees/new', selector: '[data-tour="field-type"]', title: 'help.tour.addEmployee.type.title', body: 'help.tour.addEmployee.type.body' },
      { route: '/employees/new', selector: '[data-tour="employee-save"]', title: 'help.tour.addEmployee.save.title', body: 'help.tour.addEmployee.save.body', placement: 'top' },
    ],
  },
  {
    id: 'request-leave',
    group: 'nav.leave',
    title: 'help.tour.requestLeave.title',
    abilities: ['leave.request'],
    steps: [
      { route: '/leave', selector: '[data-tour="leave-request"]', title: 'help.tour.requestLeave.open.title', body: 'help.tour.requestLeave.open.body', waitForClick: true },
      { route: '/leave', selector: '[data-tour="form-dialog"]', title: 'help.tour.requestLeave.form.title', body: 'help.tour.requestLeave.form.body', placement: 'left' },
      { route: '/leave', selector: '[data-tour="form-submit"]', title: 'help.tour.requestLeave.send.title', body: 'help.tour.requestLeave.send.body', placement: 'top' },
    ],
  },
  {
    id: 'approve-leave',
    group: 'nav.leave',
    title: 'help.tour.approveLeave.title',
    abilities: ['leave.decide', 'leave.decide_escalated'],
    steps: [
      { route: '/leave', selector: '[data-tour="leave-pending"]', title: 'help.tour.approveLeave.open.title', body: 'help.tour.approveLeave.open.body', waitForClick: true, missing: 'help.tour.approveLeave.missing' },
      { route: '/leave', selector: '[data-tour="leave-details"]', title: 'help.tour.approveLeave.details.title', body: 'help.tour.approveLeave.details.body' },
      { route: '/leave', selector: '[data-tour="leave-decide"]', title: 'help.tour.approveLeave.decide.title', body: 'help.tour.approveLeave.decide.body', placement: 'top' },
    ],
  },
  {
    id: 'read-payroll',
    group: 'nav.payroll',
    title: 'help.tour.readPayroll.title',
    abilities: ['payroll.view'],
    steps: [
      { route: '/payroll', selector: '[data-tour="field-group"]', title: 'help.tour.readPayroll.group.title', body: 'help.tour.readPayroll.group.body' },
      { route: '/payroll', selector: '[data-tour="payroll-sheet"]', title: 'help.tour.readPayroll.sheet.title', body: 'help.tour.readPayroll.sheet.body', placement: 'top' },
    ],
  },
  {
    id: 'approve-payroll',
    group: 'nav.payroll',
    title: 'help.tour.approvePayroll.title',
    abilities: ['payroll.approve'],
    steps: [
      { route: '/dashboard', selector: '[data-tour="dashboard-payroll"]', title: 'help.tour.approvePayroll.open.title', body: 'help.tour.approvePayroll.open.body', waitForClick: true, missing: 'help.tour.approvePayroll.missing' },
      { route: '/payroll', selector: '[data-tour="payroll-review"]', title: 'help.tour.approvePayroll.totals.title', body: 'help.tour.approvePayroll.totals.body' },
      { route: '/payroll', selector: '[data-tour="payroll-sheet"]', title: 'help.tour.approvePayroll.sheet.title', body: 'help.tour.approvePayroll.sheet.body', placement: 'top' },
      { route: '/payroll', selector: '[data-tour="payroll-decide"]', title: 'help.tour.approvePayroll.decide.title', body: 'help.tour.approvePayroll.decide.body', missing: 'help.tour.approvePayroll.missing' },
    ],
  },
  {
    id: 'run-payroll',
    group: 'nav.payroll',
    title: 'help.tour.runPayroll.title',
    abilities: ['payroll.close'],
    steps: [
      { route: '/payroll', selector: '[data-tour="field-group"]', title: 'help.tour.runPayroll.group.title', body: 'help.tour.runPayroll.group.body' },
      { route: '/payroll', selector: '[data-tour="period-arrows"]', title: 'help.tour.runPayroll.period.title', body: 'help.tour.runPayroll.period.body' },
      { route: '/payroll', selector: '[data-tour="payroll-sheet"]', title: 'help.tour.runPayroll.sheet.title', body: 'help.tour.runPayroll.sheet.body', placement: 'top', missing: 'help.tour.runPayroll.missing' },
      { route: '/payroll', selector: '[data-tour="payroll-close"]', title: 'help.tour.runPayroll.close.title', body: 'help.tour.runPayroll.close.body', missing: 'help.tour.runPayroll.missing' },
    ],
  },
  {
    id: 'propose-wage',
    group: 'nav.myWageProposals',
    title: 'help.tour.proposeWage.title',
    abilities: ['employee.propose_wage'],
    steps: [
      { route: '/my-wage-proposals', selector: '[data-tour="wage-propose"]', title: 'help.tour.proposeWage.open.title', body: 'help.tour.proposeWage.open.body', waitForClick: true },
      { route: '/my-wage-proposals', selector: '[data-tour="wage-dialog"]', title: 'help.tour.proposeWage.form.title', body: 'help.tour.proposeWage.form.body', placement: 'left' },
      { route: '/my-wage-proposals', selector: '[data-tour="wage-send"]', title: 'help.tour.proposeWage.send.title', body: 'help.tour.proposeWage.send.body', placement: 'top' },
    ],
  },
  {
    id: 'rate-performance',
    group: 'nav.performance',
    title: 'help.tour.ratePerformance.title',
    abilities: ['performance.rate'],
    steps: [
      { route: '/performance', selector: '[data-tour="performance-list"]', title: 'help.tour.ratePerformance.list.title', body: 'help.tour.ratePerformance.list.body' },
    ],
  },
  {
    id: 'reports',
    group: 'nav.reports',
    title: 'help.tour.reports.title',
    abilities: ['report.view'],
    steps: [
      { route: '/reports', selector: '[data-tour="report-filters"]', title: 'help.tour.reports.filters.title', body: 'help.tour.reports.filters.body' },
      { route: '/reports', selector: '[data-tour="report-tabs"]', title: 'help.tour.reports.tabs.title', body: 'help.tour.reports.tabs.body' },
      { route: '/reports', selector: '[data-tour="report-export"]', title: 'help.tour.reports.export.title', body: 'help.tour.reports.export.body' },
    ],
  },
  {
    id: 'my-signature',
    group: 'hrForms.signature',
    title: 'help.tour.mySignature.title',
    abilities: ['hr_signatures.manage'],
    steps: [
      { route: '/my-signature', selector: '[data-tour="signature-current"]', title: 'help.tour.mySignature.current.title', body: 'help.tour.mySignature.current.body' },
      { route: '/my-signature', selector: '[data-tour="signature-form"]', title: 'help.tour.mySignature.form.title', body: 'help.tour.mySignature.form.body' },
    ],
  },
]
