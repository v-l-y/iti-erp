import { createApp } from 'vue'
import PrimeVue from 'primevue/config'
import { definePreset } from '@primeuix/themes'
import Aura from '@primeuix/themes/aura'
import Avatar from 'primevue/avatar'
import Breadcrumb from 'primevue/breadcrumb'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Checkbox from 'primevue/checkbox'
import Column from 'primevue/column'
import DatePicker from 'primevue/datepicker'
import Divider from 'primevue/divider'
import Drawer from 'primevue/drawer'
import Fieldset from 'primevue/fieldset'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Menu from 'primevue/menu'
import Message from 'primevue/message'
import Password from 'primevue/password'
import ProgressBar from 'primevue/progressbar'
import Select from 'primevue/select'
import Tab from 'primevue/tab'
import TabList from 'primevue/tablist'
import TabPanel from 'primevue/tabpanel'
import TabPanels from 'primevue/tabpanels'
import Tabs from 'primevue/tabs'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'
import App from './App.vue'
import router from './router'
import { setUnauthorizedHandler } from './lib/api'
import { clearSession } from './lib/session'
import LoadError from './components/LoadError.vue'
import LoadingState from './components/LoadingState.vue'
import { DataTable, Dialog } from './lib/ui'
import 'primeicons/primeicons.css'
import 'primeflex/primeflex.css'
import './styles.css'

setUnauthorizedHandler(() => {
  clearSession()
  if (router.currentRoute.value.path !== '/login') router.replace('/login')
})

// Tables have one row height everywhere, so a page never sets a size.
const tableCells = { headerCell: { padding: '0.5rem 0.625rem' }, bodyCell: { padding: '0.5rem 0.625rem' } }
// Rows stay readable while a table loads again.
const tableMask = { background: 'color-mix(in srgb, var(--p-content-background) 60%, transparent)', color: 'var(--p-primary-color)' }
// Aura's own green is too light to read as text, or under white text; this one is dark enough (5.5:1 on white).
const green = { color: '{primary.700}', hoverColor: '{primary.800}', activeColor: '{primary.900}' }
// The same for its red, green and orange buttons and for the words of notices: one step darker, at least 4.5:1.
const buttonColors = { root: { danger: { background: '{red.600}', borderColor: '{red.600}', hoverBackground: '{red.700}', hoverBorderColor: '{red.700}', activeBackground: '{red.800}', activeBorderColor: '{red.800}' }, success: { background: '{green.700}', borderColor: '{green.700}', hoverBackground: '{green.800}', hoverBorderColor: '{green.800}', activeBackground: '{green.900}', activeBorderColor: '{green.900}' }, warn: { background: '{orange.700}', borderColor: '{orange.700}', hoverBackground: '{orange.800}', hoverBorderColor: '{orange.800}', activeBackground: '{orange.900}', activeBorderColor: '{orange.900}' } }, outlined: { danger: { color: '{red.600}' }, success: { color: '{green.700}' } }, text: { danger: { color: '{red.600}' }, success: { color: '{green.700}' } } }
const noticeWords = { success: { color: '{green.700}', simple: { color: '{green.700}' } }, warn: { color: '{yellow.800}', simple: { color: '{yellow.800}' } }, error: { color: '{red.700}', simple: { color: '{red.700}' } }, secondary: { simple: { color: '{surface.600}' } } }
const Theme = definePreset(Aura, {
  semantic: { colorScheme: { light: { primary: green } } },
  components: { datatable: tableCells, button: { colorScheme: { light: buttonColors } }, message: { colorScheme: { light: noticeWords } } },
})

const app = createApp(App)
app.use(router)
// Button and tab captions stay on one line (PrimeFlex utility through pass-through, no CSS override):
// a two-line "View application" in a table row reads badly; the table scrolls sideways instead.
app.use(PrimeVue, {
  theme: { preset: Theme, options: { darkModeSelector: '.app-dark' } },
  pt: { datatable: { root: { class: 'text-sm' }, mask: { style: tableMask } }, button: { root: { class: 'white-space-nowrap' } }, tab: { root: { class: 'white-space-nowrap' } } },
})
app.component('Avatar', Avatar)
app.component('Breadcrumb', Breadcrumb)
app.component('Button', Button)
app.component('Card', Card)
app.component('Checkbox', Checkbox)
app.component('Column', Column)
app.component('DataTable', DataTable)
app.component('DatePicker', DatePicker)
app.component('Dialog', Dialog)
app.component('Divider', Divider)
app.component('Drawer', Drawer)
app.component('Fieldset', Fieldset)
app.component('InputNumber', InputNumber)
app.component('InputText', InputText)
app.component('Menu', Menu)
app.component('LoadError', LoadError)
app.component('LoadingState', LoadingState)
app.component('Message', Message)
app.component('Password', Password)
app.component('ProgressBar', ProgressBar)
app.component('Select', Select)
app.component('Tab', Tab)
app.component('TabList', TabList)
app.component('TabPanel', TabPanel)
app.component('TabPanels', TabPanels)
app.component('Tabs', Tabs)
app.component('Tag', Tag)
app.component('Textarea', Textarea)
app.mount('#app')
