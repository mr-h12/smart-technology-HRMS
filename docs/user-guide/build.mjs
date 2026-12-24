// Builds hr-guide.pdf from hr-guide.html: `node docs/user-guide/build.mjs`.
// Refuses a word between « » that no screen and no server message shows, so the guide cannot drift from the system unseen.
import fs from 'node:fs'
import { createRequire } from 'node:module'

const here = (p) => new URL(p, import.meta.url)
const { chromium } = createRequire(here('../../frontend/package.json'))('@playwright/test')

const values = (o) => (typeof o === 'string' ? [o] : Object.values(o).flatMap(values))
const php = (f) => [...fs.readFileSync(here(`../../backend/lang/ar/${f}`), 'utf8').matchAll(/=> '((?:[^'\\]|\\.)*)'/g)].map((m) => m[1])
const words = [...values(JSON.parse(fs.readFileSync(here('../../frontend/src/locales/ar.json'), 'utf8'))), ...['errors.php', 'attendance.php', 'leave.php'].flatMap(php)]
// {{count}}, :days and a typed number are the same thing here: a figure the screen fills in
const plain = (s) => s.replace(/\(?\{\{\w+\}\}\)?|:[a-z]+|\d{4}-\d\d-\d\d|\d+(\.\d+)?/g, '#').replace(/\s+/g, ' ').replace(/(\s*#|:)+$/, '').trim()
const known = new Set(words.map(plain))
const html = fs.readFileSync(here('hr-guide.html'), 'utf8')
const said = [...html.replace(/«[^«»]*»<!--own-->/g, '').replace(/<!--.*?-->/gs, '').matchAll(/«([^«»]*)»/g)].map((m) => m[1])
const wrong = [...new Set(said)].filter((w) => !known.has(plain(w)))
if (wrong.length) throw new Error(`Not on any screen: ${wrong.map((w) => `«${w}»`).join('، ')}`)

const browser = await chromium.launch()
const page = await browser.newPage()
await page.goto(here('hr-guide.html').href)
const chapters = await page.$$eval('.ch', (all) => all.map((c, i) => ((c.id = `c${i}`), { n: c.dataset.n ?? '', title: c.dataset.toc ?? c.querySelector('h1').textContent })))
const print = () => page.pdf({
  preferCSSPageSize: true, printBackground: true, tagged: true, outline: true, displayHeaderFooter: true, headerTemplate: '<i></i>',
  footerTemplate: '<div style="width:100%;text-align:center;font:9px Arial;color:#78716c"><span class="pageNumber"></span></div>',
})
const pages = (pdf) => pdf.toString('latin1').match(/\/Type\s*\/Page\b(?!s)/g).length
const toc = (at) => page.evaluate(([list, first]) => {
  document.getElementById('toc').innerHTML = list.map((c, i) => `<li><b>${c.n}</b><a href="#c${i}">${c.title}</a><span>${first[i] ?? ''}</span></li>`).join('')
}, [chapters, at])
// every chapter starts a page, so its page = 1 + the pages of everything before it
await toc([])
const at = []
for (let i = 0; i < chapters.length; i++) {
  await page.evaluate((from) => document.querySelectorAll('.ch').forEach((c, k) => (c.hidden = k >= from)), i)
  at.push(pages(await print()) + 1)
}
await page.evaluate(() => document.querySelectorAll('.ch').forEach((c) => (c.hidden = false)))
await toc(at)
const pdf = await print()
fs.writeFileSync(here('hr-guide.pdf'), pdf)
await browser.close()
console.log(`hr-guide.pdf: ${pages(pdf)} pages, ${Math.round(pdf.length / 1024)} KB, ${new Set(said).size} screen words checked`)
