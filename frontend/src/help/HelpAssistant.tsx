import { useEffect, useEffectEvent, useRef } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '@/lib/auth'
import { createHelpAssistant, type HelpAssistant as Engine } from './help-assistant'
import './help-assistant.css'
import { TOURS } from './help-tours'

/** Hands the engine the app's language, router and permissions. It renders nothing itself: the engine keeps its own layer in <body>. */
export function HelpAssistant() {
  const { t, i18n } = useTranslation()
  const { me, can } = useAuth()
  const navigate = useNavigate()
  const engine = useRef<Engine>(null)
  const user = me?.id
  const words = useEffectEvent((key: string, values?: Record<string, unknown>) => t(key, values))
  const go = useEffectEvent((path: string) => void navigate(path))
  const allowed = useEffectEvent((abilities: string[]) => abilities.some(can))

  useEffect(() => {
    if (!user) return
    engine.current = createHelpAssistant({
      tours: TOURS,
      user,
      t: (key, values) => words(key, values),
      navigate: (to) => go(to),
      path: () => window.location.pathname, // the router's own copy waits for the new page to load
      allowed: (abilities) => allowed(abilities),
    })
    return () => {
      engine.current?.destroy()
      engine.current = null
    }
  }, [user])

  useEffect(() => engine.current?.refresh(), [i18n.language])
  return null
}
