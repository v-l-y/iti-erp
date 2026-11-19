import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  server: { proxy: { '/api': 'http://127.0.0.1:8080' } },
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
