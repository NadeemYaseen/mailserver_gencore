// SPDX-License-Identifier: GPL-3.0-or-later
import { defineConfig } from 'vite';
import preact from '@preact/preset-vite';

// Served at /app-next/ next to the old app (/app/) until the swap (roadmap W-10). The API stays at /app/api.
export default defineConfig({
  base: '/app-next/',
  plugins: [preact()],
  build: { outDir: 'dist', emptyOutDir: true, sourcemap: false, target: 'es2020' },
  server: { port: 5173, strictPort: true, proxy: { '/app/api': 'http://127.0.0.1:8095' } },
  preview: { port: 5174, strictPort: true, proxy: { '/app/api': 'http://127.0.0.1:8095' } },
});
