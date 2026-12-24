import { expect, test } from 'vitest'
import ar from '@/locales/ar.json'
import en from '@/locales/en.json'
import { TOURS } from './help-tours'

const text = (o: unknown, key: string) => key.split('.').reduce<unknown>((v, k) => (v as Record<string, unknown> | undefined)?.[k], o)
const source = Object.entries(import.meta.glob('../{components,pages}/**/*.tsx', { query: '?raw', import: 'default', eager: true }) as Record<string, string>)
  .filter(([f]) => !f.includes('.test.')).map(([, s]) => s).join('\n')

test('every tour has its own id, a permission and words in both languages', () => {
  expect(new Set(TOURS.map((t) => t.id)).size).toBe(TOURS.length)
  for (const tour of TOURS) {
    expect(tour.abilities, tour.id).not.toEqual([])
    for (const key of [tour.group, tour.title, ...tour.steps.flatMap((s) => [s.title, s.body, ...(s.missing ? [s.missing] : [])])]) {
      for (const o of [ar, en]) expect(text(o, key), key).toEqual(expect.any(String))
    }
  }
})

test('every step points at a data-tour hook that a screen still has', () => {
  const steps = TOURS.flatMap((t) => t.steps)
  const used = steps.flatMap((s) => [s.selector, s.unless, s.waitForClick]).filter((x) => typeof x === 'string')
  for (const selector of used) {
    const hook = selector.match(/^\[data-tour="([\w-]+)"\]$/)?.[1]
    expect(hook, selector).toBeDefined()
    // a form field's hook is built from its name: field-<name>
    expect(source, selector).toMatch(hook!.startsWith('field-') ? new RegExp(`name="${hook!.slice(6)}"`) : new RegExp(`data-tour="${hook}"|'${hook}'`))
  }
})
