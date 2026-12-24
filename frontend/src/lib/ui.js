// The one look of tables and dialogs. main.js registers these in place of PrimeVue's own DataTable and Dialog,
// so a page writes <DataTable> and <Dialog> as usual and passes only what differs.
import { h } from 'vue'
import Column from 'primevue/column'
import PrimeDataTable from 'primevue/datatable'
import PrimeDialog from 'primevue/dialog'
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

export function DataTable(_, { attrs, slots }) {
  return h(PrimeDataTable, { scrollable: true, rowHover: true, paginator: true, rows: 25, alwaysShowPaginator: false, ...attrs }, {
    empty: () => h('div', { class: 'py-4 text-center text-color-secondary' }, 'No records yet'),
    ...slots,
    // The rows are not here yet, so do not say that there are none.
    ...(attrs.loading && { empty: () => h('div', { class: 'py-4 text-center text-color-secondary' }, 'Loading…') }),
    default: () => withSharedCells(slots.default?.() || []),
  })
}
DataTable.inheritAttrs = false

// Three widths: small for a question or a short form, medium for a form, large for a table.
const WIDTHS = { small: '560px', medium: '860px', large: '1100px' }

export function Dialog(_, { attrs: { size = 'small', ...attrs }, slots }) {
  return h(PrimeDialog, { modal: true, style: { width: `min(${WIDTHS[size]}, 95vw)` }, ...attrs }, slots)
}
Dialog.inheritAttrs = false
