import { useQueryClient } from '@tanstack/react-query'
import { Bell } from 'lucide-react'
import { useId } from 'react'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { ltrDates } from '@/components/form'
import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Skeleton } from '@/components/ui/misc'
import { queryKey, useList } from '@/lib/query'
import { type Line, type Notification, useOpenNotification, VIEWS, view } from '@/lib/notifications'
import { cn, FOCUS } from '@/lib/utils'

const PATH = '/notifications?per_page=10'

/** The header bell: the latest 10 notifications, the badge showing the server's count of all unread; a line opens what it is about (a group's grid for its period, an employee's Leave tab, a leave request). */
export function NotificationBell() {
  const { t, i18n } = useTranslation()
  const open = useOpenNotification()
  const id = useId()
  const { rows, err, loading, meta } = useList(PATH, { refetchInterval: 5 * 60_000 }) // and on window focus, the query default
  // useList drops its rows on an error; a failed refetch keeps the last good answer in the cache, so the bell keeps showing it
  const cached = useQueryClient().getQueryData<{ data: Notification[]; meta: { unread_count?: number } }>(queryKey(PATH))
  const list = ((err ? cached?.data : rows) ?? []) as { type: string }[]
  const known = list.filter((n): n is Notification => Object.hasOwn(VIEWS, n.type)) // an unknown type is neither counted nor shown
  const unread = Number((err ? cached?.meta : meta)?.unread_count ?? 0) // all the reader's unread, not only the ten shown
  return (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <button
          type="button"
          aria-label={t('notifications.open', { count: unread })}
          className={cn('relative grid size-10 min-h-tap min-w-tap shrink-0 place-items-center rounded-xl border text-muted-foreground transition-colors hover:bg-muted hover:text-foreground', FOCUS)}
        >
          <Bell className="size-5" aria-hidden />
          {unread > 0 && (
            <span aria-hidden className="absolute -end-1 -top-1 grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1 text-[11px] font-semibold text-primary-foreground">
              {unread > 9 ? '9+' : unread}
            </span>
          )}
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="max-h-[min(32rem,var(--radix-dropdown-menu-content-available-height))] w-80 max-w-[calc(100vw-1.5rem)] overflow-y-auto overscroll-contain">
        <DropdownMenuLabel className="text-sm text-foreground">{t('notifications.title')}</DropdownMenuLabel>
        <DropdownMenuSeparator />
        {err && <p className="px-2.5 py-2 text-sm text-destructive">{t('notifications.loadFailed')}</p>}
        {loading && (
          <div className="space-y-2 px-2.5 py-2">
            <span className="sr-only">{t('auth.loading')}</span>
            <Skeleton aria-hidden className="h-3.5 w-48" />
            <Skeleton aria-hidden className="h-3 w-32" />
          </div>
        )}
        {!loading && !err && known.length === 0 && <p className="px-2.5 py-3 text-sm text-muted-foreground">{t('notifications.empty')}</p>}
        {known.map((n) => {
          const { title, lines } = view(n, { t, lang: i18n.language })
          const items = lines.map((l) => <Item key={l.key} line={l} unread={!n.read_at} dot={!title} onSelect={() => open(n, l.to)} />)
          return title ? (
            <DropdownMenuGroup key={n.id} aria-labelledby={`${id}-${n.id}`} className="py-1">
              <p id={`${id}-${n.id}`} className={cn('flex items-center gap-2 px-2.5 py-1.5 text-xs', n.read_at ? 'text-muted-foreground' : 'text-foreground')}>
                {!n.read_at && <span aria-hidden className="size-2 shrink-0 rounded-full bg-primary" />}
                <span className={cn(!n.read_at && 'font-semibold')}>{ltrDates(title)}</span>
              </p>
              {items}
            </DropdownMenuGroup>
          ) : (
            items
          )
        })}
        <DropdownMenuSeparator />
        <Link to="/notifications" className={cn('flex min-h-tap items-center justify-center rounded-sm text-sm font-medium text-primary hover:bg-muted', FOCUS)}>
          {t('notifications.viewAll')}
        </Link>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/** One line of the menu. Unread: bold, "unread" first for screen readers, and the dot here when no group title carries it. */
function Item({ line, unread, dot, onSelect }: { line: Line; unread: boolean; dot: boolean; onSelect: () => void }) {
  const { t } = useTranslation()
  return (
    <DropdownMenuItem onSelect={onSelect} className={cn('flex-col items-start gap-0.5', unread && 'font-semibold')}>
      <span className="flex items-baseline gap-2">
        {dot && unread && <span aria-hidden className="size-2 shrink-0 self-center rounded-full bg-primary" />}
        <span>
          {unread && <><span className="sr-only">{t('notifications.unread')}</span> </>}
          {line.text}
          {/* without it, screen readers other than Chromium's run the line into the date that follows */}
          <span className="sr-only">{t('notifications.pause')}</span>{' '}
        </span>
      </span>
      <span className="text-xs font-normal text-muted-foreground">{ltrDates(line.detail)}</span>
    </DropdownMenuItem>
  )
}
