import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';
import zaloMiniApp from 'zmp-vite-plugin';

export default defineConfig({
  base: '',
  plugins: [react(), zaloMiniApp()],
  build: {
    assetsInlineLimit: 0,
  },
});