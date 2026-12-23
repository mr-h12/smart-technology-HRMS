/**
 * «توقيعي» from a typed name (owner, 2026-12-23): the signer types a name and picks one of five styles; the picture they see is the
 * picture that is stored. The fonts load only on that page.
 */
export const SIGNATURE_STYLES = ['ruqaa', 'nastaliq', 'naskh', 'kufi', 'flourish'] as const
export type SignatureStyle = (typeof SIGNATURE_STYLES)[number]

export const SIGNATURE_WIDTH = 900
export const SIGNATURE_HEIGHT = 300
const INK = '#111'
const MARGIN = 60

const FONTS = {
  'Signature Ruqaa': '/fonts/aref-ruqaa-700-normal.ttf',
  'Signature Nastaliq': '/fonts/noto-nastaliq-urdu-700-normal.ttf',
  'Signature Naskh': '/fonts/amiri-700-italic.ttf',
  'Signature Kufi': '/fonts/reem-kufi-400-normal.ttf',
}

// Nastaliq has no Latin letters: they come from the Kufi font, and an English name leans so it stays unlike the other four.
const LATIN_NASTALIQ_SLANT = 0.3
const LOOK: Record<SignatureStyle, { family: string; size: number; slant: number; rise: number }> = {
  ruqaa: { family: '"Signature Ruqaa"', size: 130, slant: 0, rise: 0.05 },
  nastaliq: { family: '"Signature Nastaliq", "Signature Kufi"', size: 105, slant: 0, rise: 0 },
  naskh: { family: '"Signature Naskh"', size: 130, slant: 0, rise: 0.03 },
  kufi: { family: '"Signature Kufi"', size: 115, slant: 0, rise: 0 },
  flourish: { family: '"Signature Ruqaa"', size: 115, slant: 0.22, rise: 0.05 },
}

let loading: Promise<void> | undefined

/** Loads the four fonts once. It rejects when one is missing, so no signature is ever saved in a fallback font. */
export function loadSignatureFonts(): Promise<void> {
  loading ??= Promise.all(Object.entries(FONTS).map(async ([family, url]) => {
    document.fonts.add(await new FontFace(family, `url(${url})`).load())
  })).then(() => undefined).catch((e: unknown) => {
    loading = undefined
    throw e
  })
  return loading
}

/** Draws the name in one style, in the middle of a 900×300 canvas; a long name shrinks to fit. */
export function drawSignature(canvas: HTMLCanvasElement, name: string, style: SignatureStyle): void {
  const c = canvas.getContext('2d')
  if (!c) return
  const arabic = /\p{Script=Arabic}/u.test(name)
  const { family, size, rise, ...look } = LOOK[style]
  const slant = style === 'nastaliq' && !arabic ? LATIN_NASTALIQ_SLANT : look.slant
  c.setTransform(1, 0, 0, 1, 0, 0)
  c.clearRect(0, 0, SIGNATURE_WIDTH, SIGNATURE_HEIGHT)
  c.fillStyle = INK
  c.textAlign = 'center'
  c.textBaseline = 'alphabetic'
  c.direction = arabic ? 'rtl' : 'ltr'
  c.font = `${size}px ${family}`
  const box = (m: TextMetrics) => ({ width: m.actualBoundingBoxLeft + m.actualBoundingBoxRight, height: m.actualBoundingBoxAscent + m.actualBoundingBoxDescent })
  const full = box(c.measureText(name))
  const scale = Math.min(1, (SIGNATURE_WIDTH - 2 * MARGIN) / full.width, (SIGNATURE_HEIGHT - 1.5 * MARGIN) / full.height)
  c.font = `${size * scale}px ${family}`
  const m = c.measureText(name)
  const { width } = box(m)
  c.translate(SIGNATURE_WIDTH / 2, SIGNATURE_HEIGHT / 2)
  c.transform(1, -rise, -slant, 1, 0, 0)
  // centred on the ink, not on the font's line
  const y = (m.actualBoundingBoxAscent - m.actualBoundingBoxDescent) / 2 - (style === 'flourish' ? 18 : 0)
  c.fillText(name, (m.actualBoundingBoxLeft - m.actualBoundingBoxRight) / 2, y)
  if (style === 'flourish') underline(c, width / 2, y + m.actualBoundingBoxDescent + 14)
}

/** One pen sweep under the name: thin at both ends, thick in the middle. */
function underline(c: CanvasRenderingContext2D, half: number, y: number) {
  c.beginPath()
  c.moveTo(half * 1.05, y - 6)
  c.bezierCurveTo(half * 0.3, y + 6, -half * 0.5, y + 4, -half * 1.1, y + 22)
  c.bezierCurveTo(-half * 0.5, y + 13, half * 0.3, y + 15, half * 1.05, y - 6)
  c.fill()
}

/** The canvas cut to its ink plus a small margin, so the stamp fills the paper's line. Null when nothing is drawn. */
export async function signaturePng(canvas: HTMLCanvasElement): Promise<Blob | null> {
  const { width, height } = canvas
  const data = canvas.getContext('2d')?.getImageData(0, 0, width, height).data
  if (!data) return null
  let [left, top, right, bottom] = [width, height, -1, -1]
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      if (data[(y * width + x) * 4 + 3]! > 0) {
        left = Math.min(left, x); right = Math.max(right, x); top = Math.min(top, y); bottom = Math.max(bottom, y)
      }
    }
  }
  if (right < 0) return null
  const pad = 8
  const [x0, y0] = [Math.max(0, left - pad), Math.max(0, top - pad)]
  const out = document.createElement('canvas')
  out.width = Math.min(width, right + pad + 1) - x0
  out.height = Math.min(height, bottom + pad + 1) - y0
  out.getContext('2d')?.drawImage(canvas, -x0, -y0)
  return new Promise((done) => out.toBlob(done, 'image/png'))
}
