import type { Tour } from './help-assistant'

/** Every tour of the help assistant, in menu order. Data only: see README.md for how to add one. */
export const TOURS: Tour[] = [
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
    id: 'read-payroll',
    group: 'nav.payroll',
    title: 'help.tour.readPayroll.title',
    abilities: ['payroll.view'],
    steps: [
      { route: '/payroll', selector: '[data-tour="field-group"]', title: 'help.tour.readPayroll.group.title', body: 'help.tour.readPayroll.group.body' },
      { route: '/payroll', selector: '[data-tour="payroll-sheet"]', title: 'help.tour.readPayroll.sheet.title', body: 'help.tour.readPayroll.sheet.body', placement: 'top' },
    ],
  },
]
