/**
 * «توقيعي» from a typed name (owner, 2026-12-23): the signer types a name and picks one of five styles, each a hand plus its own pen
 * stroke; the picture they see is the picture that is stored. The fonts load only on that page.
 */
export const SIGNATURE_STYLES = ['sweep', 'loop', 'circle', 'double', 'wave'] as const
export type SignatureStyle = (typeof SIGNATURE_STYLES)[number]

const WIDTH = 900
const HEIGHT = 300
const INK = '#111'

const FONTS = {
  'Signature Ruqaa': '/fonts/aref-ruqaa-700-normal.ttf',
  'Signature Nastaliq': '/fonts/noto-nastaliq-urdu-700-normal.ttf',
  'Signature Naskh': '/fonts/amiri-700-italic.ttf',
}

// Nastaliq has no Latin letters, so an English name in it takes the italic ones.
const RUQAA = '"Signature Ruqaa"'
const NASTALIQ = '"Signature Nastaliq", "Signature Naskh"'
/** `slant` leans the letters, `rise` lifts the line, `width` and `height` are the room the letters may take beside the stroke. */
const LOOK: Record<SignatureStyle, { family: string; slant: number; rise: number; width: number; height: number }> = {
  sweep: { family: RUQAA, slant: 0.25, rise: 0.09, width: 700, height: 130 },
  loop: { family: NASTALIQ, slant: 0.1, rise: 0.05, width: 640, height: 150 },
  circle: { family: RUQAA, slant: 0.1, rise: 0.06, width: 580, height: 110 },
  double: { family: '"Signature Naskh"', slant: 0.15, rise: 0.12, width: 680, height: 125 },
  wave: { family: NASTALIQ, slant: 0.3, rise: 0.08, width: 660, height: 135 },
}

let loading: Promise<void> | undefined

/** Loads the fonts once. It rejects when one is missing, so no signature is ever saved in a fallback font. */
export function loadSignatureFonts(): Promise<void> {
  loading ??= Promise.all(Object.entries(FONTS).map(async ([family, url]) => {
    document.fonts.add(await new FontFace(family, `url(${url})`).load())
  })).then(() => undefined).catch((e: unknown) => {
    loading = undefined
    throw e
  })
  return loading
}

type Point = readonly [number, number]

/** The name in one style, in the middle of a new 900×300 canvas; a long name shrinks to fit. */
export function drawSignature(name: string, style: SignatureStyle): HTMLCanvasElement {
  const canvas = document.createElement('canvas')
  canvas.width = WIDTH
  canvas.height = HEIGHT
  const c = canvas.getContext('2d')
  if (!c) return canvas
  const { family, slant, rise, ...room } = LOOK[style]
  const arabic = /\p{Script=Arabic}/u.test(name)
  c.fillStyle = INK
  c.strokeStyle = INK
  c.lineCap = 'round'
  c.textAlign = 'center'
  c.textBaseline = 'alphabetic'
  c.direction = arabic ? 'rtl' : 'ltr'
  c.font = `100px ${family}`
  const full = c.measureText(name)
  const scale = Math.min(room.width / (full.actualBoundingBoxLeft + full.actualBoundingBoxRight), room.height / (full.actualBoundingBoxAscent + full.actualBoundingBoxDescent))
  c.font = `${100 * scale}px ${family}`
  const m = c.measureText(name)
  const half = (m.actualBoundingBoxLeft + m.actualBoundingBoxRight) / 2
  const high = m.actualBoundingBoxAscent + m.actualBoundingBoxDescent
  c.translate(WIDTH / 2, HEIGHT / 2 - (style === 'circle' ? 0 : 25))
  c.transform(1, -rise, 0, 1, 0, 0)
  c.save()
  c.transform(1, 0, -slant, 1, 0, 0)
  // centred on the ink, not on the font's line
  c.fillText(name, (m.actualBoundingBoxLeft - m.actualBoundingBoxRight) / 2, (m.actualBoundingBoxAscent - m.actualBoundingBoxDescent) / 2)
  c.restore()
  // the strokes are written for an Arabic name, which ends on the left; an English one mirrors them
  if (!arabic) c.scale(-1, 1)
  STROKES[style](c, half, high / 2)
  return canvas
}

/** The pen strokes of each style around a name `2w` wide and `2h` high, centred on 0,0. */
const STROKES: Record<SignatureStyle, (c: CanvasRenderingContext2D, w: number, h: number) => void> = {
  sweep: (c, w, h) => pen(c, 9, [[w * 1.05, h + 12], [w * 0.3, h + 24], [-w * 0.5, h + 18], [-w * 1.12, h + 44]]),
  // out of the last letter, round a loop, and back under the whole name
  loop: (c, w, h) => pen(c, 8,
    [[-w * 0.96, h * 0.35], [-w - 70, h * 0.7], [-w - 105, h + 46], [-w - 45, h + 48]],
    [[-w - 45, h + 48], [-w + 15, h + 50], [-w + 10, h - 2], [-w - 40, h + 14]],
    [[-w - 40, h + 14], [-w * 0.8, h + 62], [w * 0.2, h + 34], [w * 0.95, h + 14]]),
  // one turn that passes its own start, like a hurried ring
  circle: (c, w, h) => {
    const [x, y] = [w + 62, h + 48]
    pen(c, 7,
      [[w * 0.55, -y * 0.98], [-x * 0.2, -y * 1.25], [-x, -y * 0.9], [-x, 0]],
      [[-x, 0], [-x, y * 0.95], [-x * 0.3, y * 1.1], [x * 0.25, y]],
      [[x * 0.25, y], [x * 0.8, y * 0.88], [x * 1.08, y * 0.3], [x, -y * 0.2]],
      [[x, -y * 0.2], [x * 0.9, -y * 0.85], [x * 0.3, -y * 1.15], [-x * 0.3, -y * 1.12]])
  },
  double: (c, w, h) => {
    pen(c, 8, [[w * 0.85, h + 16], [w * 0.2, h + 18], [-w * 0.4, h + 14], [-w * 1.05, h + 24]])
    pen(c, 6, [[w * 0.3, h + 38], [0, h + 38], [-w * 0.3, h + 35], [-w * 0.7, h + 42]])
  },
  wave: (c, w, h) => {
    const step = Math.max(w * 0.3, 45)
    const x = -w * 1.05
    const y = h + 26
    pen(c, 8,
      [[-w * 0.94, h * 0.5], [x - 40, h * 0.9], [x - 40, y + 20], [x, y]],
      ...[0, 1, 2].map((i): Point[] => [[x + i * step, y], [x + (i + 0.35) * step, y - 26 + i * 6], [x + (i + 0.55) * step, y + 34 - i * 8], [x + (i + 1) * step, y]]),
      [[x + 3 * step, y], [x + 4 * step, y - 16], [w * 0.5, y - 4], [w * 1.1, y - 14]])
  },
}

/** One pen movement along joined curves: thin where it starts and ends, `thick` in the middle. */
function pen(c: CanvasRenderingContext2D, thick: number, ...curves: (readonly Point[])[]) {
  const steps = 40
  const at = (p: readonly Point[], t: number, k: 0 | 1) => (1 - t) ** 3 * p[0]![k] + 3 * (1 - t) ** 2 * t * p[1]![k] + 3 * (1 - t) * t ** 2 * p[2]![k] + t ** 3 * p[3]![k]
  curves.forEach((curve, n) => {
    for (let i = 0; i < steps; i++) {
      c.lineWidth = 1.5 + (thick - 1.5) * Math.sin((Math.PI * (n + i / steps)) / curves.length)
      c.beginPath()
      c.moveTo(at(curve, i / steps, 0), at(curve, i / steps, 1))
      c.lineTo(at(curve, (i + 1) / steps, 0), at(curve, (i + 1) / steps, 1))
      c.stroke()
    }
  })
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
