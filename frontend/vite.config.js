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
  server: { proxy: { '/api': apiProxy } },
  plugins: [vue()],
  build: {
    rollupOptions: {
      output: {
        manualChunks(id) {
          if (id.includes('/node_modules/primevue/datatable') || id.includes('/node_modules/primevue/column')) return 'primevue-table'
          if (id.includes('/node_modules/primevue/')) return 'primevue-controls'
          if (id.includes('/node_modules/@primeuix/')) return 'primevue-theme'
          if (id.includes('/node_modules/vue/') || id.includes('/node_modules/@vue/') || id.includes('/node_modules/vue-router/')) return 'vue-vendor'
        },
      },
    },
  },
})
