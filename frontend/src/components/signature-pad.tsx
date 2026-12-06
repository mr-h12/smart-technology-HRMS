import { useRef } from 'react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui/button'

const WIDTH = 600
const HEIGHT = 200

/**
 * A box the employee signs in with a finger or the mouse (owner, 2026-12-06). It reports the drawing as a PNG data URL when a stroke
 * ends, and null once cleared. The canvas keeps a fixed 600×200 drawing size and scales to the box's width.
 */
export function SignaturePad({ label, disabled, onChange }: { label: string; disabled?: boolean; onChange: (png: string | null) => void }) {
  const { t } = useTranslation()
  const canvas = useRef<HTMLCanvasElement>(null)
  const drawing = useRef(false)
  const point = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const r = e.currentTarget.getBoundingClientRect()
    return [((e.clientX - r.left) * WIDTH) / r.width, ((e.clientY - r.top) * HEIGHT) / r.height] as const
  }
  const pen = () => {
    const c = canvas.current?.getContext('2d')
    if (c) {
      c.lineWidth = 3
      c.lineCap = 'round'
      c.lineJoin = 'round'
      c.strokeStyle = '#111'
    }
    return c
  }
  const down = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (disabled) return
    e.currentTarget.setPointerCapture?.(e.pointerId)
    drawing.current = true
    const c = pen()
    const [x, y] = point(e)
    c?.beginPath()
    c?.moveTo(x, y)
    c?.lineTo(x + 0.1, y + 0.1)
    c?.stroke()
  }
  const move = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (!drawing.current) return
    const c = pen()
    const [x, y] = point(e)
    c?.lineTo(x, y)
    c?.stroke()
  }
  const up = () => {
    if (!drawing.current) return
    drawing.current = false
    onChange(canvas.current?.toDataURL('image/png') ?? null)
  }
  const clear = () => {
    canvas.current?.getContext('2d')?.clearRect(0, 0, WIDTH, HEIGHT)
    onChange(null)
  }
  return (
    <div className="grid gap-1 text-sm">
      <span>{label}</span>
      <canvas ref={canvas} width={WIDTH} height={HEIGHT} role="img" aria-label={label}
        className="h-auto w-full touch-none rounded-md border border-dashed border-input bg-white"
        onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerLeave={up} onPointerCancel={up} />
      <div><Button type="button" variant="ghost" className="min-h-tap" disabled={disabled} onClick={clear}>{t('signaturePad.clear')}</Button></div>
    </div>
  )
}
