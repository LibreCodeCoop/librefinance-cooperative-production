// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// One script with the screens of this app, loaded by the LibreFinance page
// (LoadModuleScreensEvent): js/librefinance_coop_production-screens.js and its
// style in css/.

import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { resolve } from 'node:path'

export default defineConfig({
  plugins: [vue()],
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env.NODE_DEBUG': JSON.stringify(''),
  },
  build: {
    outDir: 'js',
    emptyOutDir: true,
    cssCodeSplit: false,
    lib: {
      entry: resolve('src/main.js'),
      name: 'LibreFinanceCoopProduction',
      formats: ['iife'],
      fileName: () => 'librefinance_coop_production-screens.js',
      cssFileName: 'style',
    },
    rollupOptions: {
      output: {
        assetFileNames: (asset) => asset.name === 'style.css' ? 'style.css' : 'assets/[name]-[hash][extname]',
      },
    },
  },
})
