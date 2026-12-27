import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

const apiProxy = {
  // Local review runs may use an isolated API port without editing this config.
  target: process.env.API_PROXY_TARGET || 'http://127.0.0.1:8080',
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
          // PrimeVue is split into dependency layers, not by single component. DataTable and Column import each
          // other, so they stay in the same chunk: splitting them made a circular chunk pair that crashed at load
          // ("Cannot read properties of undefined (reading 'extend')") and left a blank page. The table layer
          // imports the control and base layers, the control layer imports the base layer, and the base layer
          // imports none of them, so no cycle can form between chunks.
          const primevue = id.match(/\/node_modules\/primevue\/([^/]+)\//)
          if (primevue) {
            const name = primevue[1]
            const table = ['datatable', 'column', 'columngroup', 'row', 'passthrough', 'paginator', 'virtualscroller', 'select']
            const controls = ['datepicker', 'dialog', 'drawer', 'menu', 'password', 'inputnumber']
            if (table.includes(name)) return 'primevue-table'
            if (controls.includes(name)) return 'primevue-controls'
            return 'primevue-base'
          }
          // PrimeVue core, icons and theme are shared by every PrimeVue component. Keep them in one
          // base chunk so Rollup cannot place them in a component chunk (which created chunk cycles).
          if (id.includes('/node_modules/@primevue/') || id.includes('/node_modules/@primeuix/')) return 'primevue-theme'
          if (id.includes('/node_modules/vue/') || id.includes('/node_modules/@vue/') || id.includes('/node_modules/vue-router/')) return 'vue-vendor'
        },
      },
    },
  },
})
