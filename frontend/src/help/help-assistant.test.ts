import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { createHelpAssistant, place, type HelpAssistant, type Host, type Tour } from './help-assistant'

const step = (name: string, more = {}) => ({ selector: `[data-tour="${name}"]`, title: `${name}.title`, body: `${name}.body`, ...more })
const TOURS: Tour[] = [
  { id: 'look', group: 'g.one', title: 'look', abilities: ['a'], steps: [step('first'), step('second')] },
  { id: 'click', group: 'g.two', title: 'click', abilities: ['b'], steps: [step('first', { waitForClick: true }), step('second')] },
  { id: 'pages', group: 'g.two', title: 'pages', abilities: ['b'], steps: [step('first', { route: '/one' }), step('late', { route: '/two' })] },
]

let help: HelpAssistant | undefined
let at = '/one'
const navigate = vi.fn((to: string) => void (at = to))
const open = (more: Partial<Host> = {}) => (help = createHelpAssistant({ tours: TOURS, user: 'u1', t: (k) => k, navigate, path: () => at, allowed: () => true, ...more }))
const $ = <T extends HTMLElement>(s: string) => document.querySelector<T>(s)
const press = (key: string, more = {}) => (document.activeElement ?? document.body).dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...more }))
const settle = () => vi.advanceTimersByTimeAsync(50)
const add = (name: string, tag = 'button') => {
  const node = Object.assign(document.createElement(tag), { textContent: name })
  node.dataset.tour = name
  document.body.append(node)
  return node
}
const launch = () => $('.hrms-help__launcher')!.click()
const pick = async (id: string) => {
  launch()
  ;[...document.querySelectorAll<HTMLElement>('.hrms-help__tour')].find((b) => b.textContent!.startsWith(id))!.click()
  await settle()
}
const title = () => $('.hrms-help__card h2')?.textContent

beforeEach(() => {
  vi.useFakeTimers()
  // jsdom lays nothing out: every element in the page counts as visible
  vi.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{}] as unknown as DOMRectList)
  sessionStorage.clear()
  localStorage.clear()
  at = '/one'
  navigate.mockClear()
})
afterEach(() => {
  help?.destroy()
  help = undefined
  document.body.replaceChildren()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

test('the menu lists only the tours the user may use, by group, and Escape gives focus back', () => {
  open({ allowed: (abilities) => abilities.includes('b') })
  launch()
  expect([...document.querySelectorAll('.hrms-help__group')].map((n) => n.textContent)).toEqual(['g.two'])
  expect(document.querySelectorAll('.hrms-help__tour')).toHaveLength(2)
  expect(document.activeElement).toBe($('.hrms-help__tour'))
  press('Escape')
  expect($('.hrms-help__menu')).toBeNull()
  expect(document.activeElement).toBe($('.hrms-help__launcher'))
})

test('no tour for the user: no button', () => {
  open({ allowed: () => false })
  expect($('.hrms-help__launcher')!.hidden).toBe(true)
})

test('an explaining tour goes forward, back and to its end, with focus in the card and then back on the button', async () => {
  add('first')
  add('second')
  open()
  await pick('look')
  expect(title()).toBe('first.title')
  expect($('.hrms-help__card')).toHaveAttribute('aria-modal', 'true')
  expect(document.activeElement).toBe($('.hrms-help__card'))
  $('.hrms-help__next')!.click()
  await settle()
  expect(title()).toBe('second.title')
  $('.hrms-help__back')!.click()
  await settle()
  expect(title()).toBe('first.title')
  $('.hrms-help__next')!.click()
  await settle()
  $('.hrms-help__next')!.click()
  expect($('.hrms-help__layer')).toBeNull()
  expect(document.activeElement).toBe($('.hrms-help__launcher'))
  expect(sessionStorage).toHaveLength(0)
})

test('Tab stays in the card, both ways', async () => {
  add('first')
  open()
  await pick('look')
  const stops = [...document.querySelectorAll<HTMLElement>('.hrms-help__card :is(button, input)')]
  for (const s of [...stops, stops[0]]) {
    press('Tab')
    expect(document.activeElement).toBe(s)
  }
  press('Tab', { shiftKey: true })
  expect(document.activeElement).toBe(stops.at(-1))
})

test('a click step waits for a real click on its element, which the page still receives, and a click elsewhere does nothing', async () => {
  const target = add('first')
  const other = add('second')
  const used = vi.fn()
  target.addEventListener('click', used)
  open()
  await pick('click')
  expect($('.hrms-help__next')).toBeNull()
  expect($('.hrms-help__cover')).toBeNull()
  press('Tab')
  expect(document.activeElement).toBe(target)
  other.click()
  await settle()
  expect(title()).toBe('first.title')
  target.click()
  await settle()
  expect(used).toHaveBeenCalledOnce()
  expect(title()).toBe('second.title')
  expect($('.hrms-help__back'), 'what the click opened cannot be undone').toBeNull()
})

test('a step on another page goes there and waits for an element drawn late', async () => {
  add('first')
  open()
  await pick('pages')
  expect(navigate).not.toHaveBeenCalled()
  $('.hrms-help__next')!.click()
  await settle()
  expect(navigate).toHaveBeenCalledWith('/two')
  expect($('.hrms-help__card')).toBeNull()
  await vi.advanceTimersByTimeAsync(3000)
  add('late')
  await settle()
  expect(title()).toBe('late.title')
})

test('a full reload goes on from the same step, for the same user only', async () => {
  add('first')
  add('second')
  open()
  await pick('look')
  $('.hrms-help__next')!.click()
  await settle()
  help!.destroy()
  open()
  await settle()
  expect(title()).toBe('second.title')
  help!.destroy()
  open({ user: 'u2' })
  await settle()
  expect($('.hrms-help__card')).toBeNull()
  expect(sessionStorage).toHaveLength(0)
})

test.each([['missing', '[data-tour="nowhere"]'], ['not CSS', '[[']])('a %s selector ends the tour with a notice and no error', async (_, selector) => {
  const error = vi.spyOn(console, 'error')
  open({ tours: [{ ...TOURS[0], steps: [{ selector, title: 't', body: 'b' }] }] })
  await pick('look')
  await vi.advanceTimersByTimeAsync(8000)
  expect($('.hrms-help__notice')).toHaveTextContent('help.skipped')
  expect($('.hrms-help--running')).toBeNull()
  await vi.advanceTimersByTimeAsync(5000)
  expect($('.hrms-help__notice')).toBeNull()
  expect(error).not.toHaveBeenCalled()
})

test('an element the page takes away is waited for again', async () => {
  const target = add('first')
  open()
  await pick('look')
  target.remove()
  await settle()
  expect($('.hrms-help__card')).toBeNull()
  add('first')
  await settle()
  expect(title()).toBe('first.title')
})

test('"do not show again" takes the tour off the menu, and the menu can bring it back', async () => {
  add('first')
  open()
  await pick('look')
  $('.hrms-help__again input')!.click()
  $('.hrms-help__skip')!.click()
  launch()
  expect(document.querySelectorAll('.hrms-help__tour')).toHaveLength(2)
  $('.hrms-help__restore')!.click()
  expect(document.querySelectorAll('.hrms-help__tour')).toHaveLength(3)
})

test('blocked storage: the tour still runs', async () => {
  const blocked = () => { throw new DOMException('blocked', 'SecurityError') }
  vi.stubGlobal('sessionStorage', { getItem: blocked, setItem: blocked, removeItem: blocked })
  vi.stubGlobal('localStorage', { getItem: blocked, setItem: blocked, removeItem: blocked })
  add('first')
  open()
  await pick('look')
  expect(title()).toBe('first.title')
  $('.hrms-help__skip')!.click()
  expect($('.hrms-help__card')).toBeNull()
})

test('Escape and presses in the layer do not reach the page, whose dialogs would close on them', async () => {
  add('first')
  open()
  await pick('look')
  const reached = vi.fn()
  document.addEventListener('pointerdown', reached)
  document.addEventListener('keydown', reached, true)
  $('.hrms-help__card')!.dispatchEvent(new Event('pointerdown', { bubbles: true }))
  press('Escape')
  document.removeEventListener('pointerdown', reached)
  document.removeEventListener('keydown', reached, true)
  expect(reached).not.toHaveBeenCalled()
  expect($('.hrms-help__card')).toBeNull()
})

test('destroy leaves nothing behind', async () => {
  add('first')
  open()
  await pick('look')
  help!.destroy()
  expect($('.hrms-help')).toBeNull()
})

test('the card takes the side asked for when it fits, then one that does, and never leaves the screen', () => {
  const card = { width: 300, height: 150 }
  const screen = { width: 1200, height: 800 }
  const mid = { left: 500, top: 300, width: 100, height: 40 }
  for (const side of ['top', 'bottom', 'left', 'right'] as const) expect(place(mid, card, screen, side).side).toBe(side)
  expect(place(mid, card, screen).side).toBe('bottom')
  expect(place({ ...mid, top: 740 }, card, screen, 'bottom').side).toBe('top')
  expect(place({ left: 10, top: 300, width: 100, height: 40 }, card, screen, 'left').side).toBe('bottom')
  for (const target of [mid, { left: 0, top: 0, width: 40, height: 40 }, { left: 1160, top: 760, width: 40, height: 40 }, { left: 0, top: 0, width: 1200, height: 800 }]) {
    const { left, top } = place(target, card, screen)
    expect(left).toBeGreaterThanOrEqual(0)
    expect(left + card.width).toBeLessThanOrEqual(screen.width)
    expect(top).toBeGreaterThanOrEqual(0)
    expect(top + card.height).toBeLessThanOrEqual(screen.height)
  }
})

test('a step names what is missing, after a shorter wait', async () => {
  open({ tours: [{ ...TOURS[0], steps: [{ selector: '[data-tour="nowhere"]', title: 't', body: 'b', missing: 'none.waiting' }] }] })
  await pick('look')
  await vi.advanceTimersByTimeAsync(4000)
  expect($('.hrms-help__notice')).toHaveTextContent('none.waiting')
})

test('a click step can end on one button inside its element, and is passed over when what it opens is there', async () => {
  const picker = add('picker', 'div')
  const [choice, go] = ['choice', 'go'].map((name) => picker.appendChild(add(name)))
  add('open')
  const steps = [
    { selector: '[data-tour="picker"]', title: 'pick', body: 'b', waitForClick: '[data-tour="go"]', unless: '[data-tour="bulk"]' },
    { selector: '[data-tour="open"]', title: 'opened', body: 'b' },
  ]
  open({ tours: [{ ...TOURS[0], steps }] })
  await pick('look')
  choice.click()
  await settle()
  expect(title()).toBe('pick')
  go.click()
  await settle()
  expect(title()).toBe('opened')
  $('.hrms-help__skip')!.click()
  add('bulk')
  await pick('look')
  expect(title()).toBe('opened')
})
