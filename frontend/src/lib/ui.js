// The one look of tables and dialogs. main.js registers these in place of PrimeVue's own DataTable and Dialog,
// so a page writes <DataTable> and <Dialog> as usual and passes only what differs.
import { defineComponent, h, Text } from 'vue'
import Column from 'primevue/column'
import PrimeDataTable from 'primevue/datatable'
import PrimeDialog from 'primevue/dialog'
import LoadingState from '../components/LoadingState.vue'
import { cell, cellClass } from './recordCells'
import { titleCase } from './recordText'

// Headings share one letter case, and a column without its own #body shows dates, codes, statuses and blanks in the shared format.
function withSharedCells(nodes) {
  return nodes.map(node => {
    if (Array.isArray(node.children)) {
      node.children = withSharedCells(node.children)
      return node
    }
    if (node.type !== Column) return node
    const { field, header } = node.props || {}
    const shown = { ...node.props, header: header && titleCase(header) }
    if (!field) return h(Column, shown, node.children)
    const props = { ...shown, bodyClass: node.props.bodyClass ?? cellClass(field.split('.').pop()) }
    return h(Column, props, node.children?.body ? node.children : { ...node.children, body: ({ data }) => cell(data, field) })
  })
}

const note = text => h('div', { class: 'py-4 text-center text-color-secondary' }, text)
// A page may give plain words for its empty table, or its own block.
function emptyText(nodes) {
  if (!nodes) return note('No records yet')
  return nodes.every(node => node.type === Text) ? note(nodes) : nodes
}

// PrimeVue draws the empty row again only when something it read there changes, so `loading` is a real prop and is read inside it.
// Its own spinner covers the rows, so it is used only when there are rows.
export const DataTable = defineComponent({
  inheritAttrs: false,
  props: { loading: Boolean },
  setup: (props, { attrs, slots }) => () => h(PrimeDataTable, { scrollable: true, rowHover: true, paginator: true, rows: 25, alwaysShowPaginator: false, ...attrs, loading: props.loading && attrs.value?.length > 0 }, {
    ...slots,
    empty: () => props.loading ? h(LoadingState) : emptyText(slots.empty?.()),
    default: () => withSharedCells(slots.default?.() || []),
  }),
})

// Three widths: small for a question or a short form, medium for a form, large for a table.
const WIDTHS = { small: '560px', medium: '860px', large: '1100px' }

export function Dialog(_, { attrs: { size = 'small', ...attrs }, slots }) {
  return h(PrimeDialog, { modal: true, style: { width: `min(${WIDTHS[size]}, 95vw)` }, ...attrs }, slots)
}
Dialog.inheritAttrs = false
