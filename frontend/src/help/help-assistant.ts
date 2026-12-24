/**
 * The help assistant's engine: the button, the menu and the walk through a tour's steps. It imports nothing and holds no words and no
 * tour: the host gives both (HelpAssistant.tsx). Everything it draws is in one layer it adds to <body> and removes again.
 */
export type Placement = 'top' | 'bottom' | 'left' | 'right' | 'auto'

export type Step = {
  /** A `[data-tour="…"]` selector. */
  selector: string
  title: string
  body: string
  /** The preferred side on the screen; another is used when the card does not fit there. */
  placement?: Placement
  /** The step ends only when the user uses the element itself; a selector names the one thing inside it that ends the step. */
  waitForClick?: boolean | string
  /** The step is passed over while this selector is on the page: what it leads to is already open. */
  unless?: string
  /** The page the step is on; the tour goes there first. */
  route?: string
  /** Locale key: said, after a shorter wait, when the element depends on the data and is not there (no request to decide). */
  missing?: string
}

export type Tour = {
  id: string
  /** Locale keys. */
  group: string
  title: string
  /** Shown to a user who has any of these. */
  abilities: string[]
  steps: Step[]
}

export type Host = {
  tours: Tour[]
  /** Progress belongs to this user only. */
  user: string
  t(key: string, values?: Record<string, unknown>): string
  navigate(path: string): void
  path(): string
  allowed(abilities: string[]): boolean
}

export type HelpAssistant = { refresh(): void; destroy(): void }

type Rect = { left: number; top: number; width: number; height: number }
type Size = { width: number; height: number }
type Side = Exclude<Placement, 'auto'>

const PROGRESS = 'hrms.help.progress'
const HIDDEN = 'hrms.help.hidden'
const WAIT_MS = 8000
const MISSING_MS = 4000
const NOTICE_MS = 5000
const PAD = 6 // the light around the element
const GAP = 14 // from the light to the card
const EDGE = 12 // from the card to the screen's edge
const FOCUSABLE = 'a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex="0"]'

// Storage can be blocked: the tours then work without memory.
function read(storage: () => Storage, key: string): unknown {
  try {
    return JSON.parse(storage().getItem(key) ?? 'null')
  } catch {
    return null
  }
}
function write(storage: () => Storage, key: string, value: unknown) {
  try {
    if (value === null) storage().removeItem(key)
    else storage().setItem(key, JSON.stringify(value))
  } catch {
    /* blocked or full */
  }
}
const session = () => sessionStorage
const local = () => localStorage

const clamp = (v: number, min: number, max: number) => Math.max(min, Math.min(v, max))

/** Where the card goes: the preferred side if it fits, else the first that does, else over the element, at the foot of the screen. Screen coordinates, so it is the same in RTL and LTR. */
export function place(target: Rect, card: Size, screen: Size, placement: Placement = 'auto') {
  const right = target.left + target.width
  const bottom = target.top + target.height
  const fits: Record<Side, boolean> = {
    bottom: bottom + GAP + card.height + EDGE <= screen.height,
    top: target.top - GAP - card.height - EDGE >= 0,
    left: target.left - GAP - card.width - EDGE >= 0,
    right: right + GAP + card.width + EDGE <= screen.width,
  }
  const order: Side[] = [...(placement === 'auto' ? [] : [placement]), 'bottom', 'top', 'left', 'right']
  const side = order.find((s) => fits[s]) ?? null
  const x = clamp(target.left + target.width / 2 - card.width / 2, EDGE, Math.max(EDGE, screen.width - card.width - EDGE))
  const y = clamp(target.top + target.height / 2 - card.height / 2, EDGE, Math.max(EDGE, screen.height - card.height - EDGE))
  if (side === 'bottom') return { side, left: x, top: bottom + GAP }
  if (side === 'top') return { side, left: x, top: target.top - GAP - card.height }
  if (side === 'left') return { side, left: target.left - GAP - card.width, top: y }
  if (side === 'right') return { side, left: right + GAP, top: y }
  return { side, left: x, top: Math.max(EDGE, screen.height - card.height - EDGE) }
}

function el<K extends keyof HTMLElementTagNameMap>(tag: K, className: string, parent?: Element, text?: string): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag)
  node.className = className
  if (text !== undefined) node.textContent = text
  parent?.append(node)
  return node
}
function button(className: string, parent: Element, text: string, onClick: () => void) {
  const node = el('button', className, parent, text)
  node.type = 'button'
  node.addEventListener('click', onClick)
  return node
}
const px = (node: HTMLElement, values: Record<string, number>) => {
  for (const [k, v] of Object.entries(values)) node.style.setProperty(k, `${Math.round(v)}px`)
}
const find = (selector: string): HTMLElement | null => {
  try {
    return [...document.querySelectorAll<HTMLElement>(selector)].find((n) => n.getClientRects().length > 0) ?? null
  } catch {
    return null // a selector that is not valid CSS counts as missing
  }
}

export function createHelpAssistant(host: Host): HelpAssistant {
  const root = el('div', 'hrms-help')
  // an open dialog hides the rest of the page from screen readers, but leaves any [aria-live] element alone; "off" announces nothing by itself
  root.setAttribute('aria-live', 'off')
  const launcher = button('hrms-help__launcher', root, '', () => (menu ? closeMenu() : openMenu()))
  launcher.setAttribute('aria-expanded', 'false')
  launcher.setAttribute('aria-haspopup', 'dialog')
  const live = el('p', 'hrms-help__live', root)
  live.setAttribute('role', 'status')
  live.setAttribute('aria-live', 'polite')

  let menu: HTMLElement | null = null
  let notice: HTMLElement | null = null
  let noticeTimer = 0
  /** The running tour, and how to take down what the step on screen added. */
  let run: { tour: Tour; index: number; opener: Element | null } | null = null
  let clearStep = () => {}

  const tours = () => host.tours.filter((tour) => tour.steps.length > 0 && host.allowed(tour.abilities))
  const hidden = () => {
    const ids = read(local, HIDDEN)
    return Array.isArray(ids) ? ids.filter((id): id is string => typeof id === 'string') : []
  }

  // ---- menu
  function closeMenu(focus = true) {
    menu?.remove()
    menu = null
    launcher.setAttribute('aria-expanded', 'false')
    if (focus) launcher.focus()
  }

  function openMenu() {
    hideNotice()
    menu?.remove()
    const panel = (menu = el('div', 'hrms-help__menu', root))
    panel.setAttribute('role', 'dialog')
    panel.setAttribute('aria-label', host.t('help.menu.title'))
    el('h2', 'hrms-help__title', panel, host.t('help.menu.title'))
    el('p', 'hrms-help__hint', panel, host.t('help.menu.hint'))
    const off = hidden()
    const all = tours()
    const shown = all.filter((tour) => !off.includes(tour.id))
    for (const group of new Set(shown.map((tour) => tour.group))) {
      el('h3', 'hrms-help__group', panel, host.t(group))
      const list = el('ul', 'hrms-help__list', panel)
      for (const tour of shown.filter((x) => x.group === group)) {
        const item = button('hrms-help__tour', el('li', '', list), '', () => start(tour))
        el('span', '', item, host.t(tour.title))
        el('span', 'hrms-help__count', item, host.t('help.menu.steps', { count: tour.steps.length }))
      }
    }
    if (!shown.length) el('p', 'hrms-help__hint', panel, host.t('help.menu.empty'))
    if (shown.length < all.length) {
      button('hrms-help__restore', panel, host.t('help.menu.restore'), () => {
        write(local, HIDDEN, null)
        openMenu()
      })
    }
    launcher.setAttribute('aria-expanded', 'true')
    panel.querySelector<HTMLElement>('button')?.focus()
  }

  // ---- notice
  function hideNotice() {
    window.clearTimeout(noticeTimer)
    notice?.remove()
    notice = null
  }
  function say(text: string) {
    hideNotice()
    live.textContent = text
    notice = el('div', 'hrms-help__notice', root, text)
    notice.setAttribute('aria-hidden', 'true') // `live` says it
    noticeTimer = window.setTimeout(hideNotice, NOTICE_MS)
  }

  // ---- tour
  function start(tour: Tour, index = 0) {
    closeMenu(false)
    hideNotice()
    run = { tour, index, opener: launcher }
    root.classList.add('hrms-help--running')
    document.addEventListener('click', onClick, true)
    show()
  }

  function end(message = '') {
    if (!run) return
    const { opener, tour, index } = run
    // inside an open dialog focus must stay there: to the element the tour ended on
    const target = find(tour.steps[index]?.selector ?? '')
    const inDialog = target?.closest('[role="dialog"]') ? target : null
    run = null
    clearStep()
    document.removeEventListener('click', onClick, true)
    root.classList.remove('hrms-help--running')
    write(session, PROGRESS, null)
    live.textContent = ''
    const back = inDialog ? (inDialog.matches(FOCUSABLE) ? inDialog : inDialog.querySelector<HTMLElement>(FOCUSABLE)) : opener
    if (back instanceof HTMLElement && back.isConnected) back.focus({ preventScroll: true })
    if (message) say(message)
  }

  function move(by: number) {
    if (!run) return
    run.index += by
    if (run.index >= run.tour.steps.length) end()
    else show()
  }

  /** Goes to the step's page, waits for its element, then draws the step. */
  function show() {
    if (!run) return
    clearStep()
    const { tour, index } = run
    const step = tour.steps[index]
    write(session, PROGRESS, { user: host.user, tour: tour.id, step: index })
    if (step.route && step.route !== host.path()) host.navigate(step.route)

    let drawn: { target: HTMLElement; update(): void; remove(): void } | null = null
    let frame = 0
    let timer = 0
    const giveUp = () => end(host.t(step.missing ?? 'help.skipped'))
    const wait = () => {
      window.clearTimeout(timer)
      timer = window.setTimeout(giveUp, step.missing ? MISSING_MS : WAIT_MS)
    }
    const look = () => {
      frame = 0
      if (drawn && !(drawn.target.isConnected && drawn.target.getClientRects().length)) {
        // the page drew the element again, or it went away
        drawn.remove()
        drawn = null
        wait()
      }
      if (drawn) return drawn.update()
      if (step.unless && find(step.unless)) return move(1)
      const target = find(step.selector)
      if (!target) return
      window.clearTimeout(timer)
      drawn = draw(step, target)
    }
    const later = () => {
      frame ||= requestAnimationFrame(look)
    }
    const page = new MutationObserver(later)
    page.observe(document.body, { childList: true, subtree: true })
    const size = new ResizeObserver(later)
    size.observe(document.body)
    window.addEventListener('resize', later)
    window.addEventListener('scroll', later, { capture: true, passive: true })
    clearStep = () => {
      clearStep = () => {}
      window.clearTimeout(timer)
      cancelAnimationFrame(frame)
      page.disconnect()
      size.disconnect()
      window.removeEventListener('resize', later)
      window.removeEventListener('scroll', later, { capture: true })
      drawn?.remove()
    }
    wait()
    later()
  }

  function draw(step: Step, target: HTMLElement) {
    const { tour, index } = run!
    const last = index === tour.steps.length - 1
    const layer = el('div', 'hrms-help__layer', root)
    const shade = el('div', 'hrms-help__shade', layer)
    // an explaining step covers the lit element too; a click step leaves the hole in the shade open
    if (!step.waitForClick) el('div', 'hrms-help__cover', layer)
    const light = el('div', 'hrms-help__light', layer)

    const card = el('div', 'hrms-help__card', layer)
    card.setAttribute('role', 'dialog')
    card.setAttribute('aria-modal', String(!step.waitForClick))
    card.setAttribute('aria-labelledby', 'hrms-help-title')
    card.setAttribute('aria-describedby', 'hrms-help-body')
    card.tabIndex = -1
    const arrow = el('span', 'hrms-help__arrow', card)
    const progress = host.t('help.step', { step: index + 1, total: tour.steps.length })
    el('p', 'hrms-help__count', card, progress)
    el('h2', 'hrms-help__title', card, host.t(step.title)).id = 'hrms-help-title'
    const body = el('div', 'hrms-help__body', card)
    body.id = 'hrms-help-body'
    el('p', '', body, host.t(step.body))
    if (step.waitForClick === true) el('p', 'hrms-help__do', body, host.t('help.click'))

    const actions = el('div', 'hrms-help__actions', card)
    if (!step.waitForClick) button('hrms-help__next', actions, host.t(last ? 'help.done' : 'help.next'), () => move(1))
    // what a click opened on the same page (a dialog) stays open, so the step before it cannot be shown again
    const before = tour.steps[index - 1]
    if (before && !(before.waitForClick && before.route === step.route)) button('hrms-help__back', actions, host.t('help.back'), () => move(-1))
    button('hrms-help__skip', actions, host.t('help.skip'), () => end())

    const again = el('label', 'hrms-help__again', card)
    const box = el('input', '', again)
    box.type = 'checkbox'
    box.checked = hidden().includes(tour.id)
    box.addEventListener('change', () => {
      const rest = hidden().filter((id) => id !== tour.id)
      write(local, HIDDEN, box.checked ? [...rest, tour.id] : rest.length ? rest : null)
    })
    el('span', '', again, host.t('help.dontShow'))

    const update = () => {
      const r = target.getBoundingClientRect()
      const screen = { width: document.documentElement.clientWidth, height: window.innerHeight }
      const left = clamp(r.left - PAD, 2, screen.width - 2)
      const top = clamp(r.top - PAD, 2, screen.height - 2)
      const width = clamp(r.right + PAD, 2, screen.width - 2) - left
      const height = clamp(r.bottom + PAD, 2, screen.height - 2) - top
      const at = place({ left, top, width, height }, { width: card.offsetWidth, height: card.offsetHeight }, screen, step.placement)
      px(light, { left, top, width, height })
      px(card, { left: at.left, top: at.top })
      // the card lies over an element the user must use: the page gets room to scroll it clear (kept, so the two do not alternate)
      if (step.waitForClick && !at.side) root.classList.add('hrms-help--tight')
      const [x, y, x2, y2] = [left, top, left + width, top + height].map((v) => `${Math.round(v)}px`)
      shade.style.setProperty('clip-path', `polygon(evenodd, 0 0, 100% 0, 100% 100%, 0 100%, 0 0, ${x} ${y}, ${x2} ${y}, ${x2} ${y2}, ${x} ${y2}, ${x} ${y})`)
      arrow.dataset.side = at.side ?? 'none'
      if (at.side === 'top' || at.side === 'bottom') px(arrow, { '--at': clamp(left + width / 2 - at.left, 18, card.offsetWidth - 18) })
      else px(arrow, { '--at': clamp(top + height / 2 - at.top, 18, card.offsetHeight - 18) })
    }

    target.scrollIntoView({ block: target.offsetHeight > window.innerHeight * 0.6 ? 'nearest' : 'center', inline: 'nearest' })
    update()
    live.textContent = `${progress}. ${host.t(step.title)}`
    card.focus({ preventScroll: true })
    return { target, update, remove: () => { layer.remove(); root.classList.remove('hrms-help--tight') } }
  }

  // ---- events
  /** A click step ends when its element is clicked; the click itself goes on to the page untouched. */
  function onClick(e: MouseEvent) {
    const step = run?.tour.steps[run.index]
    if (!step?.waitForClick || !(e.target instanceof Element)) return
    const target = find(typeof step.waitForClick === 'string' ? step.waitForClick : step.selector)
    if (target?.contains(e.target)) window.setTimeout(() => run?.tour.steps[run.index] === step && move(1))
  }

  function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && (run || menu)) {
      // only the tour closes, not a dialog of the page under it
      e.stopPropagation()
      e.preventDefault()
      if (run) end()
      else closeMenu()
    }
    if (e.key !== 'Tab' || !run) return
    const card = root.querySelector('.hrms-help__card')
    if (!card) return
    const step = run.tour.steps[run.index]
    const target = step.waitForClick ? find(step.selector) : null
    const stops = [
      ...(target ? [...(target.matches(FOCUSABLE) ? [target] : []), ...target.querySelectorAll<HTMLElement>(FOCUSABLE)] : []),
      ...card.querySelectorAll<HTMLElement>(FOCUSABLE),
    ]
    e.preventDefault()
    e.stopPropagation()
    const at = stops.indexOf(document.activeElement as HTMLElement)
    const next = e.shiftKey ? (at <= 0 ? stops.length - 1 : at - 1) : (at + 1) % stops.length
    stops[next]?.focus()
  }

  function onDown(e: PointerEvent) {
    if (menu && e.target instanceof Node && !root.contains(e.target)) closeMenu(false)
  }

  /**
   * A dialog of the page closes on a press outside it and pulls focus back into itself, through listeners on `document`. What happens in
   * this layer is neither, so it stops one element short of there. The page's own React handlers are below and still run.
   */
  function shield(e: Event) {
    const to = e.type === 'focusout' ? (e as FocusEvent).relatedTarget : e.target
    if (to instanceof Node && root.contains(to)) e.stopPropagation()
  }
  const SHIELDED = ['pointerdown', 'focusin', 'focusout']

  function label() {
    launcher.replaceChildren()
    const mark = el('span', 'hrms-help__mark', launcher, host.t('help.mark'))
    mark.setAttribute('aria-hidden', 'true')
    el('span', 'hrms-help__word', launcher, host.t('help.open'))
    launcher.hidden = tours().length === 0
  }

  window.addEventListener('keydown', onKey, true)
  window.addEventListener('pointerdown', onDown, true)
  for (const type of SHIELDED) document.documentElement.addEventListener(type, shield)
  label()
  document.body.append(root)

  // a full reload in the middle of a tour goes on from the same step
  const saved = read(session, PROGRESS) as { user?: unknown; tour?: unknown; step?: unknown } | null
  const tour = saved?.user === host.user ? tours().find((x) => x.id === saved.tour) : undefined
  if (tour && typeof saved?.step === 'number' && tour.steps[saved.step]) start(tour, saved.step)
  else if (saved) write(session, PROGRESS, null)

  return {
    /** The language changed: everything on screen is written again. */
    refresh() {
      label()
      if (menu) openMenu()
      if (run) show()
    },
    destroy() {
      run = null
      clearStep()
      window.clearTimeout(noticeTimer)
      document.removeEventListener('click', onClick, true)
      window.removeEventListener('keydown', onKey, true)
      window.removeEventListener('pointerdown', onDown, true)
      for (const type of SHIELDED) document.documentElement.removeEventListener(type, shield)
      root.remove()
    },
  }
}
