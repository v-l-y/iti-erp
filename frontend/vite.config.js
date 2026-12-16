import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

const apiProxy = {
  target: 'http://127.0.0.1:8080',
  changeOrigin: true,
  cookieDomainRewrite: { '127.0.0.1': '127.0.0.1' },
  configure: (proxy, _options) => {
    proxy.on('proxyReq', (proxyReq, req, _res) => {
      // Forward cookies from the client request to the backend
      if (req.headers.cookie) {
        proxyReq.setHeader('Cookie', req.headers.cookie);
      }
    });
  }
};

export default defineConfig({
  server: {
    proxy: { '/api': apiProxy },
    // Windows can briefly lock a temp file while another process (for example a live-smoke script in
    // this folder) is being terminated. Watching that path makes Node's watcher emit EBUSY and exit;
    // these scratch paths are never application source.
    watch: { ignored: ['**/.tmp-*', '**/.*.tmpdir/**', '**/.*.tmpdir'] },
  },
  plugins: [vue()],
  build: {
    rollupOptions: {
      output: {
        manualChunks(id) {
          // One chunk for all of PrimeVue: splitting DataTable/Column out made a circular chunk pair that
          // crashed at load ("Cannot read properties of undefined (reading 'extend')") and left a blank page.
          if (id.includes('/node_modules/primevue/')) return 'primevue-controls'
          if (id.includes('/node_modules/@primeuix/')) return 'primevue-theme'
          if (id.includes('/node_modules/vue/') || id.includes('/node_modules/@vue/') || id.includes('/node_modules/vue-router/')) return 'vue-vendor'
        },
      },
    },
  },
})
