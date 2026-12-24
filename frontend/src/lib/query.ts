import { keepPreviousData, QueryClient, skipToken, useQuery, useQueryClient } from '@tanstack/react-query'
import { useCallback, useRef, useState } from 'react'
import type { Row } from '@/components/form'
import i18n from '@/i18n'
import { api, ApiError, apiList } from './api'
import { newRequestId } from './utils'

/** A 4xx answer is final; anything else (5xx, network) gets one more try. */
export const shouldRetry = (failures: number, e: unknown) => !(e instanceof ApiError && e.status >= 400 && e.status < 500) && failures < 1

/** The one cache. Auth clears it on login, logout, 401 and a sign-in or sign-out in another tab, so no answer survives into another account. */
export const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: 30_000, gcTime: 5 * 60_000, retry: shouldRetry } } })

// server messages are localized: a language switch makes every cached answer stale
i18n.on('languageChanged', () => void queryClient.invalidateQueries())

/** `/employees/123?x=1` → ['employees', '123', '?x=1'], so the prefix ['employees'] matches every query of that resource. */
export function queryKey(path: string): string[] {
  const i = path.indexOf('?')
  const segments = (i < 0 ? path : path.slice(0, i)).split('/').filter(Boolean)
  return i < 0 || i === path.length - 1 ? segments : [...segments, path.slice(i)]
}

/** Lookups several pages share. One exact string each: query keys depend on query-string order, so every caller must use these to hit one cache entry. */
export const USERS = '/users?per_page=100'
export const RESIDENCES = '/residences?per_page=100'
export const SITES = '/sites?per_page=100'
export const WORK_SITES = '/sites?per_page=100&kind=work&active=true' // active work sites only

// Both hooks cache the whole envelope ({data, meta}) under the same key shape, so they never collide.
// `per_page=100` with no `page` means "the whole list" (100 is the server's page limit), so the pages after the first are fetched and joined.
const fetchEnvelope = (path: string) => async ({ signal }: { signal: AbortSignal }) => {
  const first = await apiList<Row>(path, { signal })
  const query = new URLSearchParams(path.split('?')[1])
  const pages = query.get('per_page') === '100' && !query.has('page') ? (first.meta?.pagination?.total_pages ?? 1) : 1
  if (pages <= 1) return first
  const rest = await Promise.all(Array.from({ length: pages - 1 }, (_, i) => apiList<Row>(`${path}&page=${i + 2}`, { signal })))
  return { ...first, data: [first, ...rest].flatMap((e) => e.data) }
}
const none: Row[] = []

/** Loads a list endpoint; `total` lets pages warn when more rows exist than were fetched; `loading` is true until the first answer; `refetchInterval` (ms) polls. */
export function useList(path: string, { refetchInterval }: { refetchInterval?: number } = {}) {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: queryKey(path), queryFn: fetchEnvelope(path), placeholderData: keepPreviousData, refetchInterval })
  const reload = useCallback(() => void qc.invalidateQueries({ queryKey: queryKey(path) }), [qc, path])
  const ok = !q.isError && q.data
  return { rows: ok ? ok.data : none, total: ok ? ok.meta.pagination.total : 0, err: q.error ?? undefined, loading: q.isPending, reload, meta: ok ? ok.meta : undefined }
}

/** One server page at a time of a list endpoint, for a table with a pager. A new `path` (a filter) starts from the first page, and a page emptied by a delete steps back to the last one. */
export function usePagedList<T>(path: string, pageSize: number) {
  const [at, setAt] = useState({ path, page: 1 })
  if (at.path !== path) setAt({ path, page: 1 })
  const { rows, total, err, loading } = useList(`${path}${path.includes('?') ? '&' : '?'}page=${at.page}&per_page=${pageSize}`)
  const last = Math.max(1, Math.ceil(total / pageSize))
  if (!loading && !err && at.path === path && !rows.length && at.page > last) setAt({ path, page: last })
  return { rows: rows as unknown as T[], err, loading, page: { page: at.page, total, onPageChange: (page: number) => setAt({ path, page }) } }
}

/**
 * The key of a create that must not happen twice. `keyFor(what)` keeps one key while the same thing is sent again, so a retry after a lost
 * answer gets the first result; another content, or `done()` after a success, takes a new one. Hold it outside the form body, which remounts.
 */
export function useIdempotencyKey() {
  const key = useRef<{ of: string; id: string } | undefined>(undefined)
  return {
    keyFor: (of: string) => (key.current?.of === of ? key.current : (key.current = { of, id: newRequestId() })).id,
    done: () => { key.current = undefined },
  }
}

/**
 * Loads one record (the envelope's `data`); a null path loads nothing.
 * Unlike useList, a failed refetch keeps the last good `data` and still sets `err`: a record may be open in a form, and a
 * network blip must not throw away what the user typed. (useList clears its rows on error; lists hold no input.)
 * `fresh` is for a form that starts from this record: it refetches on every mount even when the cache is fresh, and `ready`
 * turns true once an answer has arrived after the mount (it stays true after that, whatever later refetches do). Start the
 * form from `data` only when `ready`; a cached copy is never fresh enough to seed a form.
 * `keep` shows the previous path's `data` while a new path loads (a header that must not blink); check that it is the record you asked for.
 */
export function useApi<T = Row>(path: string | null, { fresh = false, keep = false } = {}) {
  const qc = useQueryClient()
  const mountedAt = useRef(Date.now())
  const q = useQuery({ queryKey: queryKey(path ?? ''), queryFn: path === null ? skipToken : fetchEnvelope(path), ...(fresh && { refetchOnMount: 'always' as const }), ...(keep && { placeholderData: keepPreviousData }) })
  const reload = useCallback(() => void (path !== null && qc.invalidateQueries({ queryKey: queryKey(path) })), [qc, path])
  return { data: q.data?.data as T | undefined, err: q.error ?? undefined, loading: q.isLoading, reload, ready: q.dataUpdatedAt >= mountedAt.current }
}

/**
 * Returns `save(path, {method, body}, invalidate?)`: sends the write (POST by default) and, whether it succeeds or is refused
 * (a refusal such as 409/422 means the screen is out of date), marks stale every query
 * under each `invalidate` path (default: the path's resource, e.g. '/sites/1' → ['sites']), so what is on screen refetches.
 * Every write is audited, so the audit log is always marked stale too.
 */
export function useSave() {
  const qc = useQueryClient()
  return useCallback(
    async <T = Row>(path: string, opts: { method?: string; body?: unknown } = {}, invalidate: string[] = [queryKey(path)[0] ?? '']) => {
      try {
        return await api<T>(path, { method: 'POST', ...opts })
      } finally {
        for (const p of [...invalidate, '/audit-log']) void qc.invalidateQueries({ queryKey: queryKey(p) })
      }
    },
    [qc],
  )
}
