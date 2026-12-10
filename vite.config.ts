import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';

const __dirname = fileURLToPath(new URL('.', import.meta.url));
const packageJson = JSON.parse(
  fs.readFileSync(path.resolve(__dirname, 'package.json'), 'utf-8').replace(/^\uFEFF/, '')
) as { version: string };

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, '.', '');
    return {
      build: {
        chunkSizeWarningLimit: 900,
        rollupOptions: {
          output: {
            manualChunks(id) {
              if (!id.includes('node_modules')) {
                return;
              }

              if (id.includes('recharts')) {
                return 'charts';
              }

              if (id.includes('@tanstack/react-query')) {
                return 'react-query';
              }

              if (id.includes('react-router')) {
                return 'router';
              }

              if (id.includes('lucide-react')) {
                return 'icons';
              }

              return 'vendor';
            },
          },
        },
      },
      server: {
        port: 3000,
        strictPort: true,
        host: '0.0.0.0',
        allowedHosts: true,
        proxy: {
          '/api': {
            target: env.VITE_API_PROXY_TARGET || 'http://127.0.0.1:8001',
            changeOrigin: false,
            rewrite: (requestPath) => requestPath.replace(/^\/api/, ''),
          },
          '/customer-handling/api': {
            target: env.VITE_CUSTOMER_HANDLING_API_TARGET || 'http://127.0.0.1:8000',
            changeOrigin: false,
            rewrite: (requestPath) => requestPath.replace(/^\/customer-handling\/api/, ''),
          },
        },
      },
      plugins: [react()],
      define: {
        'process.env.API_KEY': JSON.stringify(env.GEMINI_API_KEY),
        'process.env.GEMINI_API_KEY': JSON.stringify(env.GEMINI_API_KEY),
        'import.meta.env.VITE_PLATFORM_ROOT_DOMAIN': JSON.stringify(env.VITE_PLATFORM_ROOT_DOMAIN || 'localhost'),
        'import.meta.env.VITE_APP_VERSION': JSON.stringify(packageJson.version)
      },
      resolve: {
        dedupe: ['react', 'react-dom', 'react-router-dom'],
        alias: {
          '@': path.resolve(__dirname, '.'),
        }
      }
    };
});
