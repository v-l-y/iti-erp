<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { date, field, note, text } from '../lib/fields'
import { sessionLabel } from '../lib/labels'
import { can } from '../lib/session'
const path = (row, id, action) => `/api/institutes/${id}/itsu/${row.id}/${action}`
const name = row => `${row.trade_name} · Unit ${row.unit_number} · ${row.shift_name}`
const definition = {
  writePermission: 'units.manage',
  title: 'ITSU', subtitle: 'Each affiliated unit of a trade in a shift (ITI-Trade-Shift-Unit)', readiness: 'Connected to backend',
  sections: [{
    id: 'register', noCreate: true, formTitle: 'Update affiliation order', label: 'ITSU register', title: 'ITSU register',
    emptyHint: 'Add an affiliation order in Trade Unit. Its ITSU appear here.',
    description: 'Made from the affiliation orders in Trade Unit. Affiliation is kept for each ITSU, so one shift can be suspended while the others continue.',
    endpoint: id => id ? `/api/institutes/${id}/itsu` : null,
    columns: ['trade_name', 'shift_name', 'unit_number', 'unit_strength', 'affiliation_order_number', 'affiliation_order_date', 'affiliation_session_year', 'affiliation_status', 'is_dst_affiliated', 'status'],
    columnLabels: { unit_strength: 'Seats', affiliation_order_number: 'Order number', affiliation_order_date: 'Order date', affiliation_session_year: 'Session w.e.f.', affiliation_status: 'Affiliation', is_dst_affiliated: 'DST' },
    cellValue: (row, column) => column === 'is_dst_affiliated' ? (Number(row.is_dst_affiliated) ? 'Yes' : 'No')
      : column === 'affiliation_session_year' ? (row.affiliation_session_year ? sessionLabel(row.affiliation_session_year) : null) : row[column],
    submitEndpoint: (values, id) => path({ id: Number(values.itsu_id) }, id, 'affiliation'),
    toPayload: ({ itsu_id, itsu_name, ...values }) => ({ ...values, affiliation_status: 'AFFILIATED' }),
    savedMessage: () => 'Affiliation order saved.',
    rowActions: [
      { label: 'Update order', icon: 'pi pi-pencil', permission: 'units.manage', openForm: row => ({ itsu_id: row.id, itsu_name: name(row), affiliation_order_number: row.affiliation_order_number || '', affiliation_order_date: row.affiliation_order_date || '', affiliation_session_year: row.affiliation_session_year || '' }) },
      { label: 'Suspend affiliation', icon: 'pi pi-pause', when: row => can('units.manage') && row.affiliation_status === 'AFFILIATED', endpoint: (row, id) => path(row, id, 'affiliation'), payload: () => ({ affiliation_status: 'SUSPENDED' }), prompt: { field: 'reason', label: 'Reason and order reference', message: 'Suspending blocks new batches, batch activation and admissions for this ITSU only.' } },
      { label: 'Mark de-affiliated', icon: 'pi pi-times-circle', when: row => can('units.manage') && ['AFFILIATED', 'SUSPENDED'].includes(row.affiliation_status), endpoint: (row, id) => path(row, id, 'affiliation'), payload: () => ({ affiliation_status: 'DEAFFILIATED' }), prompt: { field: 'reason', label: 'Reason and de-affiliation order', message: 'De-affiliation blocks new batches, batch activation and admissions for this ITSU only.' } },
      { label: 'Affiliation history', icon: 'pi pi-history', detailsEndpoint: (row, id) => path(row, id, 'affiliation-history') },
      { label: 'Deactivate', icon: 'pi pi-ban', danger: true, when: row => can('units.manage') && row.status === 'ACTIVE', endpoint: (row, id) => path(row, id, 'status'), payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate ${name(row)}? Existing batches remain, but new batches cannot use it.` },
      { label: 'Activate', icon: 'pi pi-check', when: row => can('units.manage') && row.status === 'INACTIVE', endpoint: (row, id) => path(row, id, 'status'), payload: () => ({ status: 'ACTIVE' }) },
    ],
    fields: [
      { ...field('itsu_id', 'ITSU', 'number'), hidden: true },
      { ...text('itsu_name', 'ITSU'), hidden: true },
      text('affiliation_order_number', 'Affiliation order number', true),
      date('affiliation_order_date', 'Order date'),
      field('affiliation_session_year', 'Session w.e.f. (start year)', 'number', false, [], 'The session the order starts from, for example 2026.'),
      { ...note('reason', 'Reason'), required: true, hint: 'For example: renewed affiliation, or order date added from the official order. Saving marks this ITSU affiliated.' },
    ],
  }],
}
</script>
<template>
  <RecordDraft :definition="definition">
    <template #form-context="{ form }"><p class="mt-0 mb-3 font-semibold">{{ form.itsu_name }}</p></template>
  </RecordDraft>
</template>
