import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import { viteSingleFile } from 'vite-plugin-singlefile'
import path from 'node:path'

export default defineConfig(({ mode }) => ({
  base:'./',
  plugins: [react(), ...(mode === 'single' ? [viteSingleFile()] : [])],
  resolve: { alias: { '@': path.resolve(__dirname, 'src') } },
  server: { fs: { deny: ['.env', '.env.*', '**/.git/**', '**/deploy/**', '**/gml-private/**', '**/*.sqlite*'] } },
  build: { outDir: mode === 'single' ? 'dist-single' : 'dist', chunkSizeWarningLimit: 4000 },
  test: { environment: 'node',include:['src/**/*.test.{ts,tsx}'] },
}))
