import { createApp } from 'vue'
import PrimeVue from 'primevue/config'
import Aura from '@primeuix/themes/aura'
import { definePreset } from '@primeuix/themes'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import InputNumber from 'primevue/inputnumber'
import Select from 'primevue/select'
import DatePicker from 'primevue/datepicker'
import Textarea from 'primevue/textarea'
import Dialog from 'primevue/dialog'
import Tag from 'primevue/tag'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import App from './App.vue'
import router from './router'
import 'primeicons/primeicons.css'
import 'primeflex/primeflex.css'
import './styles.css'

const Windows11Preset = definePreset(Aura, {
  semantic: {
    primary: {
      50: '#eff6fc', 100: '#deecf9', 200: '#c7e0f4', 300: '#83b9e8',
      400: '#4f9de0', 500: '#0078d4', 600: '#106ebe', 700: '#005a9e',
      800: '#004578', 900: '#003258', 950: '#001e36',
    },
  },
})

const app = createApp(App)
app.use(router)
app.use(PrimeVue, { theme: { preset: Windows11Preset, options: { darkModeSelector: '.app-dark' } } })
app.component('Button', Button)
app.component('InputText', InputText)
app.component('InputNumber', InputNumber)
app.component('Select', Select)
app.component('DatePicker', DatePicker)
app.component('Textarea', Textarea)
app.component('Dialog', Dialog)
app.component('Tag', Tag)
app.component('DataTable', DataTable)
app.component('Column', Column)
app.mount('#app')
