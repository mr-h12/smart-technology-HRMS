import path from 'node:path'
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { configDefaults, defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  resolve: {
    alias: { '@': path.resolve(import.meta.dirname, './src') },
  },
  server: { proxy: { '/api': process.env.API_PROXY_TARGET ?? 'http://localhost:8000' } },
  // e2e/ is Playwright's (npm run e2e), not Vitest's
  test: { environment: 'jsdom', setupFiles: ['./src/test-setup.ts'], exclude: [...configDefaults.exclude, 'e2e/**'] },
})
