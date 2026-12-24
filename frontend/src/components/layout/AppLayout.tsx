import {
  Activity,
  Banknote,
  Bell,
  BellRing,
  Bus,
  CalendarCheck,
  CalendarClock,
  CalendarDays,
  ChevronDown,
  ClipboardCheck,
  Eye,
  HandCoins,
  Languages,
  LogOut,
  LayoutDashboard,
  MapPin,
  Menu,
  MessageCircle,
  Moon,
  PanelLeft,
  PenLine,
  ScrollText,
  Settings,
  ShieldCheck,
  Sun,
  UserCog,
  UserPlus,
  Star,
  GraduationCap,
  Users,
  type LucideIcon,
  BarChart3,
  Package,
} from 'lucide-react'
import { lazy, Suspense, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom'
import { toast, Toaster } from 'sonner'
import logoMark from '@/assets/logo-mark.png'
import { UserAvatar } from '@/components/common/UserAvatar'
import { useCairoTime, useRoleName } from '@/components/form'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Tooltip, TooltipProvider } from '@/components/ui/misc'
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet'
import { useTheme } from '@/hooks/useTheme'
import { type Me, useAuth } from '@/lib/auth'
import { cn, FOCUS } from '@/lib/utils'
import { NotificationBell } from './NotificationBell'
import { PageErrorBoundary } from './PageErrorBoundary'
import { TableSkeleton } from './PageSkeleton'
import { SegmentedControl } from './SegmentedControl'

type NavItem = { path: string; key: string; icon: LucideIcon; abilities: string[] }
type NavGroup = { group: string; items: NavItem[] }

/**
 * An item shows when the user has any of its `abilities`; App's route guard reads the same list (`navAbilities`). The HR group runs from
 * the most used page to the least (owner, 2026-12-16: a fixed order by HR's daily work, the same for every role).
 */
export const NAV: NavGroup[] = [
  {
    group: 'nav.group.hr',
    items: [
      { path: '/dashboard', key: 'nav.dashboard', icon: LayoutDashboard, abilities: ['dashboard.view'] },
      { path: '/attendance', key: 'nav.attendance', icon: CalendarCheck, abilities: ['attendance.view'] },
      { path: '/site-day', key: 'nav.siteDay', icon: ClipboardCheck, abilities: ['attendance.record'] },
      { path: '/site-sign-off', key: 'nav.siteSignoff', icon: PenLine, abilities: ['attendance.record.own'] },
      { path: '/employees', key: 'nav.employees', icon: Users, abilities: ['employee.view'] },
      { path: '/leave', key: 'nav.leave', icon: CalendarDays, abilities: ['leave.view'] },
      { path: '/attendance-requests', key: 'nav.attendanceRequests', icon: HandCoins, abilities: ['attendance_request.decide'] },
      { path: '/wage-proposals', key: 'nav.wageProposals', icon: HandCoins, abilities: ['employee.approve_wage'] },
      { path: '/my-wage-proposals', key: 'nav.myWageProposals', icon: HandCoins, abilities: ['employee.propose_laborer', 'employee.propose_wage'] },
      { path: '/payroll', key: 'nav.payroll', icon: Banknote, abilities: ['payroll.view'] },
      { path: '/advances', key: 'nav.advances', icon: HandCoins, abilities: ['payroll.view'] },
      { path: '/hr-forms', key: 'hrForms.issued', icon: ScrollText, abilities: ['hr_forms.view.all'] },
      { path: '/reminders', key: 'nav.reminders', icon: BellRing, abilities: ['reminder.view'] },
      { path: '/messages', key: 'nav.messages', icon: MessageCircle, abilities: ['message.send.all'] },
      { path: '/assets', key: 'nav.assets', icon: Package, abilities: ['custody.view'] },
      { path: '/site-cost', key: 'nav.siteCost', icon: MapPin, abilities: ['site_cost.view'] },
      { path: '/reports', key: 'nav.reports', icon: BarChart3, abilities: ['report.view'] },
      { path: '/team-fares', key: 'nav.teamFares', icon: Bus, abilities: ['fare.manage'] },
      { path: '/candidates', key: 'nav.candidates', icon: UserPlus, abilities: ['candidate.view'] },
      { path: '/performance', key: 'nav.performance', icon: Star, abilities: ['performance.view', 'performance.rate'] },
      { path: '/training', key: 'nav.training', icon: GraduationCap, abilities: ['training.view'] },
      { path: '/leave-year-end', key: 'nav.leaveYearEnd', icon: CalendarClock, abilities: ['leave_year_end.manage', 'leave_year_end.approve'] },
      { path: '/my-signature', key: 'hrForms.signature', icon: UserCog, abilities: ['hr_signatures.manage'] },
    ],
  },
  // no abilities: every signed-in user, site managers included
  { group: 'nav.group.notifications', items: [{ path: '/notifications', key: 'nav.notifications', icon: Bell, abilities: [] }] },
  { group: 'nav.group.settings', items: [{ path: '/settings', key: 'nav.settings', icon: Settings, abilities: ['site.view.all', 'setting.view', 'attendance.view', 'custody.view.all', 'warning.view.all'] }] },
  {
    group: 'nav.group.admin',
    items: [
      { path: '/console/accounts', key: 'nav.accounts', icon: UserCog, abilities: ['user.view'] },
      { path: '/console/roles', key: 'nav.roles', icon: ShieldCheck, abilities: ['role.view'] },
      { path: '/console/audit', key: 'nav.audit', icon: ScrollText, abilities: ['audit_log.view'] },
      { path: '/console/logs', key: 'nav.logs', icon: Activity, abilities: ['system_log.view'] },
    ],
  },
]

/** An item with no abilities is for everyone. */
const shows = (n: { abilities: string[] }, can: (a: string) => boolean) => n.abilities.length === 0 || n.abilities.some(can)
export const navAbilities = (path: string) => NAV.flatMap((g) => g.items).find((n) => n.path === path)?.abilities ?? []

/**
 * The CEO's own menu (owner, 2026-12-24): what they follow, then what waits for their approval or signature, then the people. The other
 * pages they may read (advances, custody, recruitment, performance, training, settings, audit) are only left out of the menu: the
 * permissions stay, so a link or a notification still opens them. «توقيعي» is in the CEO's account menu.
 */
const CEO_MENU = [
  { group: 'nav.group.follow', paths: ['/dashboard', '/site-cost', '/reports'] },
  { group: 'nav.group.approvals', paths: ['/payroll', '/leave', '/leave-year-end', '/hr-forms'] },
  { group: 'nav.group.people', paths: ['/employees', '/attendance'] },
  { group: 'nav.group.notifications', paths: ['/notifications'] },
]
const ITEMS = NAV.flatMap((g) => g.items)
const CEO_NAV: NavGroup[] = CEO_MENU.map(({ group, paths }) => ({ group, items: paths.flatMap((p) => ITEMS.filter((n) => n.path === p)) }))
const isCeo = (me: Me | null) => me?.role.slug === 'ceo'
const menuOf = (me: Me | null) => (isCeo(me) ? CEO_NAV : NAV)

/** Landing comes before the menu order: the menu was reordered by use (2026-12-16), the landing pages stayed. */
const LANDING = ['/dashboard', '/employees']

/**
 * Where the user lands: a site manager (attendance recorded at own scope only) on Site attendance, their daily job; anyone else on
 * the CEO dashboard or the employees list when they may open it, else the first page they may open. The fallback is the 1a landing page.
 */
export const homePath = (can: (ability: string) => boolean) => {
  if (can('attendance.record.own') && !can('attendance.record.all')) return '/site-day'
  const items = NAV.flatMap((g) => g.items)
  const open = (path: string) => items.find((n) => n.path === path)?.abilities.some(can)
  return LANDING.find(open) ?? items.find((n) => n.abilities.some(can))?.path ?? '/employees'
}

export function LanguageToggle() {
  const { t, i18n } = useTranslation()
  return (
    <SegmentedControl
      label={t('toggle.language')}
      value={i18n.language}
      onChange={(l) => i18n.changeLanguage(l)}
      options={[
        { value: 'en', label: 'English', content: <span lang="en" aria-hidden>EN</span> },
        { value: 'ar', label: 'العربية', content: <span lang="ar" aria-hidden>ع</span> },
      ]}
    />
  )
}

export function ThemeToggle() {
  const { t } = useTranslation()
  const { theme, setTheme } = useTheme()
  return (
    <SegmentedControl
      label={t('toggle.theme')}
      value={theme}
      onChange={setTheme}
      options={[
        { value: 'light', label: t('toggle.light'), content: <Sun className="size-4" aria-hidden /> },
        { value: 'dark', label: t('toggle.dark'), content: <Moon className="size-4" aria-hidden /> },
      ]}
    />
  )
}

/** The Smart Technology mark. On dark surfaces it sits on a light tile so its charcoal blocks stay visible. */
export function BrandMark({ className }: { className?: string }) {
  return (
    <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-md dark:bg-white dark:p-0.5', className)}>
      <img src={logoMark} alt="" className="size-full object-contain" draggable={false} />
    </span>
  )
}

/** "SMART technology" wordmark in the logo's colours, with the product name underneath. */
export function BrandName({ product }: { product: string }) {
  return (
    <span className="flex flex-col leading-none">
      <span className="text-[15px] font-extrabold tracking-tight whitespace-nowrap" dir="ltr">
        <span className="text-[#1b2a4a] dark:text-white">SMART</span> <span className="text-[#5b8bd0]">technology</span>
      </span>
      <span className="mt-0.5 text-xs font-medium tracking-[0.18em] text-muted-foreground uppercase">{product}</span>
    </span>
  )
}

function SidebarNav({ collapsed = false, onNavigate }: { collapsed?: boolean; onNavigate?: () => void }) {
  const { t, i18n } = useTranslation()
  const { me, can } = useAuth()
  return (
    <nav aria-label={t('nav.main')} className="flex flex-col">
      {menuOf(me).map(({ group, items }) => {
        const visible = items.filter((n) => shows(n, can))
        if (visible.length === 0) return null
        return (
          <div key={group}>
            {collapsed ? (
              <div aria-hidden className="mx-3 mt-2 mb-1 border-t" />
            ) : (
              <h2 className="px-3 pt-3 pb-1 text-start text-[11px] font-medium tracking-[0.08em] text-muted-foreground/80 uppercase">{t(group)}</h2>
            )}
            <ul className="flex flex-col gap-1">
              {visible.map(({ path, key, icon: Icon }) => {
                const label = t(key)
                const link = (
                  <NavLink
                    to={path}
                    onClick={onNavigate}
                    className={({ isActive }) =>
                      cn(
                        'group relative flex min-h-tap py-2 items-center gap-3 rounded-lg px-3 text-foreground transition-colors hover:bg-muted',
                        FOCUS,
                        isActive && 'bg-muted font-medium',
                        collapsed && 'justify-center px-0',
                      )
                    }
                  >
                    {({ isActive }) => (
                      <>
                        <span
                          aria-hidden
                          className={cn(
                            'absolute inset-y-2 start-0 w-[3px] origin-center rounded-e-full bg-primary transition-[transform,opacity] duration-200',
                            isActive ? 'scale-y-100 opacity-100' : 'scale-y-0 opacity-0',
                          )}
                        />
                        <Icon aria-hidden className={cn('size-5 shrink-0 transition-colors group-hover:text-primary', isActive ? 'text-primary' : 'text-muted-foreground')} />
                        <span className={collapsed ? 'sr-only' : 'min-w-0 flex-1 truncate'}>{label}</span>
                      </>
                    )}
                  </NavLink>
                )
                return (
                  <li key={path}>
                    {collapsed ? (
                      <Tooltip content={label} side={i18n.dir() === 'rtl' ? 'left' : 'right'}>
                        {link}
                      </Tooltip>
                    ) : (
                      link
                    )}
                  </li>
                )
              })}
            </ul>
          </div>
        )
      })}
    </nav>
  )
}

/** Sidebar header: the CRM puts the collapse control here, beside the product name. */
function SidebarHeader({ collapsed = false, onToggleCollapse, className }: { collapsed?: boolean; onToggleCollapse?: () => void; className?: string }) {
  const { t } = useTranslation()
  const { can } = useAuth()
  return (
    <div className={cn('flex min-h-16 items-center gap-3 border-b py-3', collapsed ? 'justify-center px-0' : 'px-4', className)}>
      {onToggleCollapse ? (
        <button
          type="button"
          onClick={onToggleCollapse}
          aria-expanded={!collapsed}
          aria-label={t(collapsed ? 'nav.expand' : 'nav.collapse')}
          className={cn('grid size-9 min-h-tap min-w-tap shrink-0 place-items-center rounded-lg border bg-card text-muted-foreground transition-colors hover:bg-muted hover:text-foreground', FOCUS)}
        >
          <PanelLeft className="size-5 rtl:-scale-x-100" aria-hidden />
        </button>
      ) : (
        <BrandMark />
      )}
      {!collapsed && (
        <Link to={homePath(can)} className={cn('flex min-w-0 items-center gap-2 rounded-md', FOCUS)} aria-label={t('app.name')}>
          {onToggleCollapse && <BrandMark className="size-7" />}
          <BrandName product={t('app.product')} />
        </Link>
      )}
    </div>
  )
}

function ProfileMenu() {
  const { t, i18n } = useTranslation()
  const { me, logout, can } = useAuth()
  const navigate = useNavigate()
  const { theme, setTheme } = useTheme()
  if (!me) return null
  const ar = i18n.language === 'ar'
  return (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <button
          type="button"
          className={cn('flex min-h-tap items-center gap-2 rounded-xl border p-1 transition-colors hover:bg-muted lg:ps-1.5 lg:pe-3', FOCUS)}
          aria-label={t('nav.profile')}
        >
          <UserAvatar name={me.name} size="sm" />
          <div className="hidden text-start leading-tight lg:block">
            <div className="text-[13px] font-semibold">{me.name}</div>
            <div className="text-[11px] text-muted-foreground">{ar ? me.role.name_ar : me.role.name}</div>
          </div>
          <ChevronDown className="hidden size-3.5 text-muted-foreground lg:block" aria-hidden />
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-60">
        <div className="flex items-center gap-3 px-2.5 py-2">
          <UserAvatar name={me.name} size="md" />
          <div className="min-w-0">
            <div className="truncate text-sm font-semibold">{me.name}</div>
            <div className="truncate text-xs text-muted-foreground">{me.email}</div>
            <div className="truncate text-xs text-muted-foreground">{ar ? me.role.name_ar : me.role.name}</div>
          </div>
        </div>
        <DropdownMenuSeparator />
        <DropdownMenuItem className="sm:hidden" onSelect={() => i18n.changeLanguage(ar ? 'en' : 'ar')}>
          <Languages /> <span lang={ar ? 'en' : 'ar'}>{ar ? 'English' : 'العربية'}</span>
        </DropdownMenuItem>
        <DropdownMenuItem className="sm:hidden" onSelect={() => setTheme(theme === 'dark' ? 'light' : 'dark')}>
          {theme === 'dark' ? <Sun /> : <Moon />} {t(theme === 'dark' ? 'toggle.light' : 'toggle.dark')}
        </DropdownMenuItem>
        {isCeo(me) && can('hr_signatures.manage') && (
          <DropdownMenuItem onSelect={() => navigate('/my-signature')}>
            <PenLine /> {t('hrForms.signature')}
          </DropdownMenuItem>
        )}
        <DropdownMenuSeparator />
        <DropdownMenuItem variant="destructive" onSelect={() => logout()}>
          <LogOut className="rtl:-scale-x-100" /> {t('auth.logout')}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** Above the header while a developer views the app as `me`: whose view it is, until when (Cairo time), and the way back. */
function ViewAsBanner() {
  const { t } = useTranslation()
  const { me, endViewAs } = useAuth()
  const navigate = useNavigate()
  const time = useCairoTime({ hour: 'numeric', minute: '2-digit' })
  const roleName = useRoleName()
  const [busy, setBusy] = useState(false)
  if (!me?.view_as) return null
  const back = () => {
    setBusy(true)
    endViewAs()
      .then(() => navigate('/'), (e: Error) => toast.error(e.message))
      .finally(() => setBusy(false))
  }
  return (
    <div role="status" className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-warning-border bg-warning-bg px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top))] text-sm text-foreground sm:px-4">
      <Eye aria-hidden className="size-4 shrink-0 text-warning" />
      <p className="min-w-0 flex-1 font-medium">{t('auth.viewingAs', { name: me.name, role: roleName(me.role), time: time(me.view_as.expires_at) })}</p>
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={back}>
        {t('auth.endViewAs')}
      </Button>
    </div>
  )
}

/** The CRM's top context bar: menu (below lg), breadcrumb, then preferences and the account menu. */
function Navbar({ onOpenMobile }: { onOpenMobile: () => void }) {
  const { t } = useTranslation()
  const { pathname } = useLocation()
  const { me, can } = useAuth()
  // the user's own menu names the group first; NAV after it still names a page left out of that menu
  const page = [...menuOf(me), ...NAV].flatMap(({ group, items }) => items.filter((item) => shows(item, can)).map((item) => ({ ...item, group })))
    .filter((item) => pathname === item.path || pathname.startsWith(`${item.path}/`))
    .sort((a, b) => b.path.length - a.path.length)[0]
  return (
    <header className="sticky top-0 z-30 flex min-h-16 items-center gap-2 border-b bg-card px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top))] sm:gap-3 sm:px-4">
      <Button variant="ghost" size="icon" className="lg:hidden" onClick={onOpenMobile} aria-label={t('nav.open')}>
        <Menu className="size-5" aria-hidden />
      </Button>
      {page && (
        <nav aria-label={t('nav.breadcrumb')} className="me-auto hidden min-w-0 items-center gap-2 text-table text-muted-foreground md:flex">
          {t(page.group) !== t(page.key) && (
            <>
              <span className="truncate">{t(page.group)}</span>
              <span aria-hidden>/</span>
            </>
          )}
          <span className="truncate text-section-title text-foreground">{t(page.key)}</span>
        </nav>
      )}
      <div className="ms-auto flex min-w-0 flex-1 items-center justify-end gap-1.5 sm:gap-2 md:flex-none">
        <div className="hidden sm:block">
          <LanguageToggle />
        </div>
        <div className="hidden sm:block">
          <ThemeToggle />
        </div>
        <Suspense fallback={<span className="size-10 min-h-tap min-w-tap shrink-0" />}>
          <HelpAssistant />
        </Suspense>
        <NotificationBell />
        <ProfileMenu />
      </div>
    </header>
  )
}

// Loaded after the page; if it cannot load, the page goes on without help.
const HelpAssistant = lazy(() => import('@/help/HelpAssistant').then((m) => ({ default: m.HelpAssistant }), () => ({ default: (): React.ReactNode => null })))

/**
 * The CRM application shell:
 *   LTR: [Sidebar] [Top context bar / Page content]
 *   RTL: mirrored by `dir`; the sidebar is the inline-start child of one flex row.
 */
export function AppLayout() {
  const { t, i18n } = useTranslation()
  const { theme } = useTheme()
  const [collapsed, setCollapsed] = useState(false)
  const [mobileOpen, setMobileOpen] = useState(false)
  const { pathname } = useLocation()

  useEffect(() => {
    window.scrollTo({ top: 0 })
  }, [pathname])

  const rtl = i18n.language === 'ar'

  return (
    <TooltipProvider>
      <div className="flex min-h-dvh bg-background text-foreground pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)]">
        <Toaster theme={theme} dir={rtl ? 'rtl' : 'ltr'} position={rtl ? 'top-left' : 'top-right'} richColors closeButton toastOptions={{ className: 'font-sans' }} />
        <a
          href="#page-content"
          className="sr-only rounded-lg border border-input bg-card px-3 py-2 shadow-float focus:not-sr-only focus:absolute focus:z-50 focus:m-2 focus:outline-2 focus:outline-offset-2 focus:outline-ring"
        >
          {t('skip')}
        </a>

        <aside
          className={cn(
            'sticky top-0 hidden h-dvh shrink-0 flex-col border-e bg-sidebar transition-[width] duration-200 ease-out lg:flex',
            collapsed ? 'w-[72px]' : 'w-64',
          )}
        >
          <SidebarHeader collapsed={collapsed} onToggleCollapse={() => setCollapsed((c) => !c)} />
          <div className="flex-1 overflow-y-auto overscroll-contain px-2 py-3 scrollbar-thin">
            <SidebarNav collapsed={collapsed} />
          </div>
        </aside>

        <div className="flex min-w-0 flex-1 flex-col">
          <ViewAsBanner />
          <Navbar onOpenMobile={() => setMobileOpen(true)} />
          <main id="page-content" className="mx-auto w-full max-w-[1600px] flex-1 scroll-mt-20 p-4 sm:p-6">
            <PageErrorBoundary key={pathname}>
              <Suspense fallback={<TableSkeleton />}>
                <Outlet />
              </Suspense>
            </PageErrorBoundary>
          </main>
        </div>

        <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
          <SheetContent side="left" className="w-72 p-0">
            <SheetTitle className="sr-only">{t('nav.main')}</SheetTitle>
            <SheetDescription className="sr-only">{t('app.name')}</SheetDescription>
            {/* pe-14 keeps the brand out of the 44 px close button's lane */}
            <SidebarHeader className="pe-14" />
            <div className="flex-1 overflow-y-auto overscroll-contain px-2 py-3">
              <SidebarNav onNavigate={() => setMobileOpen(false)} />
            </div>
          </SheetContent>
        </Sheet>
      </div>
    </TooltipProvider>
  )
}
