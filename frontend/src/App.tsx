import { lazy, type ComponentType, type ReactNode } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { AppLayout, homePath, navAbilities } from '@/components/layout/AppLayout'
import { LicenceGate } from '@/components/layout/LicenceGate'
import { AuthProvider, RequireAuth, useAuth } from '@/lib/auth'
import { LoginPage } from '@/pages/login'

// Every page but login loads on demand, so the first download stays small.
const page = <K extends string>(load: () => Promise<Record<K, ComponentType>>, name: K) => lazy(() => load().then((m) => ({ default: m[name] })))
const AttendancePage = page(() => import('@/pages/attendance'), 'AttendancePage')
const AuditPage = page(() => import('@/pages/audit'), 'AuditPage')
const AccountsPage = page(() => import('@/pages/console'), 'AccountsPage')
const RolesPage = page(() => import('@/pages/console'), 'RolesPage')
const EmployeesPage = page(() => import('@/pages/employees'), 'EmployeesPage')
const EmployeeRoute = page(() => import('@/pages/employees'), 'EmployeeRoute')
const LogsPage = page(() => import('@/pages/logs'), 'LogsPage')
const LeavePage = page(() => import('@/pages/leave'), 'LeavePage')
const LeaveYearEndPage = page(() => import('@/pages/leave-year-end'), 'LeaveYearEndPage')
const SettingsPage = page(() => import('@/pages/settings'), 'SettingsPage')
const AttendanceRequestsPage = page(() => import('@/pages/attendance-requests'), 'AttendanceRequestsPage')
const SiteDayPage = page(() => import('@/pages/site-day'), 'SiteDayPage')
const WageProposalsPage = page(() => import('@/pages/wage-proposals'), 'WageProposalsPage')
const TeamFaresPage = page(() => import('@/pages/team-fares'), 'TeamFaresPage')
const SiteSignoffPage = page(() => import('@/pages/site-signoff'), 'SiteSignoffPage')
const MyWageProposalsPage = page(() => import('@/pages/my-wage-proposals'), 'MyWageProposalsPage')
const PayrollPage = page(() => import('@/pages/payroll'), 'PayrollPage')
const SiteCostPage = page(() => import('@/pages/site-cost'), 'SiteCostPage')
const ReportsPage = page(() => import('@/pages/reports'), 'ReportsPage')
const OpenAdvancesPage = page(() => import('@/pages/open-advances'), 'OpenAdvancesPage')
const RemindersPage = page(() => import('@/pages/reminders'), 'RemindersPage')
const CandidatesPage = page(() => import('@/pages/candidates'), 'CandidatesPage')
const PerformancePage = page(() => import('@/pages/performance'), 'PerformancePage')
const TrainingPage = page(() => import('@/pages/training'), 'TrainingPage')
const AssetsPage = page(() => import('@/pages/assets'), 'AssetsPage')
const MessagesPage = page(() => import('@/pages/messages'), 'MessagesPage')
const IssuedFormsPage = page(() => import('@/pages/hr-forms'), 'IssuedFormsPage')
const SignaturePage = page(() => import('@/pages/hr-forms'), 'SignaturePage')
const DashboardPage = page(() => import('@/pages/dashboard'), 'DashboardPage')
const NotificationsPage = page(() => import('@/pages/notifications'), 'NotificationsPage')
const NotFoundPage = page(() => import('@/pages/pages'), 'NotFoundPage')

function Home() {
  const { can } = useAuth()
  return <Navigate to={homePath(can)} replace />
}

/** A page opened by URL that the user may not use is not found, like a missing one. Inside RequireAuth, so `me` is loaded. */
function Gate({ abilities, children }: { abilities: string[]; children: ReactNode }) {
  const { can } = useAuth()
  return abilities.some(can) ? children : <NotFoundPage />
}
const nav = (path: string, page: ReactNode) => <Gate abilities={navAbilities(path)}>{page}</Gate>

export function AppRoutes() {
  return (
    <Routes>
      <Route path="login" element={<LicenceGate><LoginPage /></LicenceGate>} />
      <Route element={<RequireAuth><LicenceGate><AppLayout /></LicenceGate></RequireAuth>}>
        <Route index element={<Home />} />
        <Route path="employees" element={nav('/employees', <EmployeesPage />)} />
        <Route path="employees/new" element={<Gate abilities={['employee.create']}><EmployeeRoute /></Gate>} />
        <Route path="employees/:id" element={nav('/employees', <EmployeeRoute />)} />
        <Route path="attendance" element={<AttendancePage />} />
        <Route path="leave" element={nav('/leave', <LeavePage />)} />
        <Route path="leave-year-end" element={nav('/leave-year-end', <LeaveYearEndPage />)} />
        <Route path="attendance-requests" element={nav('/attendance-requests', <AttendanceRequestsPage />)} />
        <Route path="site-day" element={<SiteDayPage />} />
        <Route path="site-sign-off" element={nav('/site-sign-off', <SiteSignoffPage />)} />
        <Route path="wage-proposals" element={nav('/wage-proposals', <WageProposalsPage />)} />
        <Route path="my-wage-proposals" element={nav('/my-wage-proposals', <MyWageProposalsPage />)} />
        <Route path="hr-forms" element={nav('/hr-forms', <IssuedFormsPage />)} />
        <Route path="my-signature" element={nav('/my-signature', <SignaturePage />)} />
        <Route path="team-fares" element={<TeamFaresPage />} />
        {/* fare requests stopped (owner, 2026-12-15): an old notification's link lands on HR's team fares */}
        <Route path="fare-requests" element={<Navigate to="/team-fares" replace />} />
        <Route path="payroll" element={nav('/payroll', <PayrollPage />)} />
        <Route path="dashboard" element={nav('/dashboard', <DashboardPage />)} />
        <Route path="site-cost" element={nav('/site-cost', <SiteCostPage />)} />
        <Route path="reports" element={nav('/reports', <ReportsPage />)} />
        <Route path="advances" element={nav('/advances', <OpenAdvancesPage />)} />
        <Route path="reminders" element={nav('/reminders', <RemindersPage />)} />
        <Route path="notifications" element={<NotificationsPage />} />
        <Route path="candidates" element={nav('/candidates', <CandidatesPage />)} />
        <Route path="performance" element={nav('/performance', <PerformancePage />)} />
        <Route path="training" element={nav('/training', <TrainingPage />)} />
        <Route path="assets" element={nav('/assets', <AssetsPage />)} />
        <Route path="messages" element={nav('/messages', <MessagesPage />)} />
        <Route path="settings" element={nav('/settings', <SettingsPage />)} />
        {/* old links, kept for one release */}
        <Route path="sites" element={<Navigate to="/settings?tab=sites" replace />} />
        <Route path="residences" element={<Navigate to="/settings?tab=residences" replace />} />
        <Route path="fares" element={<Navigate to="/settings?tab=fares" replace />} />
        <Route path="console/accounts" element={nav('/console/accounts', <AccountsPage />)} />
        <Route path="console/roles" element={nav('/console/roles', <RolesPage />)} />
        <Route path="console/audit" element={nav('/console/audit', <AuditPage />)} />
        <Route path="console/logs" element={nav('/console/logs', <LogsPage />)} />
        <Route path="*" element={<NotFoundPage />} />
      </Route>
    </Routes>
  )
}

export default function App() {
  return (
    <BrowserRouter>
      <AuthProvider>
        <AppRoutes />
      </AuthProvider>
    </BrowserRouter>
  )
}
