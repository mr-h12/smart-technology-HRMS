import { expect, test } from 'vitest'
import ar from './ar.json'
import en from './en.json'

const flat = (o: object, p = ''): [string, string][] =>
  Object.entries(o).flatMap(([k, v]) => (typeof v === 'object' ? flat(v, `${p}${k}.`) : [[`${p}${k}`, v as string]]))
const keys = (o: object) => flat(o).map(([k]) => k)
// i18next's plural suffixes (Intl.PluralRules categories); `_zero` is also i18next's own count-of-0 form in any language
const PLURAL = /_(zero|one|two|few|many|other)$/
const bases = (o: object) => [...new Set(keys(o).map((k) => k.replace(PLURAL, '')))].sort()

test('ar and en have the same keys, a counted key once whatever its plural forms', () => {
  expect(bases(ar)).toEqual(bases(en))
})

test('every counted key has each plural form its language needs', () => {
  for (const [lng, o] of [['ar', ar], ['en', en]] as const) {
    const all = keys(o)
    const needed = new Intl.PluralRules(lng).resolvedOptions().pluralCategories
    for (const base of new Set(all.filter((k) => PLURAL.test(k)).map((k) => k.replace(PLURAL, '')))) {
      expect(needed.filter((form) => !all.includes(`${base}_${form}`)), `${lng} ${base}`).toEqual([])
    }
  }
})

test('Arabic copy has no Latin letters outside placeholders and <Trans> tags', () => {
  const allowed = ['console.ip', 'attendance.source.imported', 'attendance.sheet.paste.hint', 'attendance.tab.import', 'attendance.import.file', 'attendance.import.badFile', 'document.badType', 'document.heic', 'hrForms.download', 'siteCost.export', 'common.pdf', 'common.pdfRetry', 'common.pdfBuilding', 'common.pdfFailed'] // product names and file types: IP, Excel, WhatsApp, .xlsx, PDF, HEIC
  const latin = flat(ar).filter(([k, v]) => !allowed.includes(k) && /[A-Za-z]/.test(v.replace(/\{\{\w+\}\}|<\/?\w+\/?>/g, '')))
  expect(latin).toEqual([])
})

test('the owner wording rulings are in place', () => {
  const a = Object.fromEntries(flat(ar))
  expect(a['employee.pay_method']).toBe('طريقة صرف المرتب')
  expect(a['nav.group.admin']).toBe('إدارة النظام')
  expect(a['app.name']).toBe('سمارت تكنولوجي لإدارة الموارد البشرية')
  expect(a['enum.pay_method.bank']).toBe('تحويل بنكي')
  expect(a['settings.tab.leaveTypes']).toBe('أنواع الإجازات')
  expect(a['employee.code']).toBe('الرقم الوظيفي')
  expect(a['attendance.sheet.paste.hint']).toMatch(/Excel.*WhatsApp/) // P25: product names stay Latin
})

test('the review wording rulings are in place', () => {
  const e = Object.fromEntries(flat(en))
  expect(e['enum.allowance_mode.share_of_wage']).toBe('Share of daily wage')
  expect(e['console.inactive']).toBe('Deactivated')
})

test('every permission a migration seeds has a label for its resource and its action, or the roles page shows the raw key', () => {
  const migrations = import.meta.glob('../../../backend/database/migrations/*.php', { query: '?raw', import: 'default', eager: true }) as Record<string, string>
  const seeded = Object.values(migrations).flatMap((php) => [...php.matchAll(/'([a-z_]+)\.([a-z_]+)\.(?:all|own)'/g)])
  expect(seeded.length).toBeGreaterThan(50)
  for (const [lng, o] of [['ar', ar], ['en', en]] as const) {
    const missing = seeded.flatMap(([, resource, action]) => [
      ...(resource in o.perm.resource ? [] : [`resource.${resource}`]), ...(action in o.perm.action ? [] : [`action.${action}`])])
    expect([...new Set(missing)], lng).toEqual([])
  }
})

test('every audited table and audit event has a label, or the audit log shows the raw name', () => {
  const php = Object.values(import.meta.glob('../../../backend/app/**/*.php', { query: '?raw', import: 'default', eager: true }) as Record<string, string>)
  const events = php.flatMap((s) => (/class \w+AuditEvents/.test(s) ? [...s.matchAll(/const \w+ = '([A-Z_]+)'/g)].map((m) => m[1]) : []))
  // the table a model names, or its class in snake case without the last letter, so any plural ending matches
  const tables = php.filter((s) => /^ +use [^;\n]*\bAudited\b/m.test(s)).map((s) =>
    s.match(/\$table = '([a-z_]+)'/)?.[1] ?? s.match(/class (\w+)/)![1].replace(/(?!^)[A-Z]/g, (c) => `_${c}`).toLowerCase().slice(0, -1))
  expect(events.length).toBeGreaterThan(20)
  expect(tables.length).toBeGreaterThan(40)
  for (const [lng, o] of [['ar', ar], ['en', en]] as const) {
    expect(events.filter((e) => !(e in o.audit.event)), lng).toEqual([])
    expect(tables.filter((t) => !Object.keys(o.audit.entity).some((k) => k.startsWith(t))), lng).toEqual([])
  }
})
