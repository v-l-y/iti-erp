<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  writePermission: 'institute.manage',
  title: 'Trade units', subtitle: 'Institute units linked to the shared CTS trade catalog', readiness: 'Connected to backend',
  sections: [{ id: 'units', label: 'Trade units', title: 'Trade unit register', columns: ['unit_number', 'trade_name', 'dgt_trade_code', 'unit_strength', 'affiliation_status', 'status'], description: 'One unit belongs to an institute and CTS trade. Unit number is 1–40 and unique within that pair.', endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, toPayload: ({ affiliation_status, status, ...data }) => data, validate: values => ({ unit_number: Number(values.unit_number) < 1 || Number(values.unit_number) > 40 ? 'Unit number must be between 1 and 40.' : '', affiliation_order_number: String(values.affiliation_order_number || '').length > 100 ? 'Use 100 characters or fewer.' : '' }), rowActions: [
    { label: 'Deactivate', icon: 'pi pi-ban', when: row => can('institute.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/status`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate Unit ${row.unit_number} for ${row.trade_name}? Existing records will remain and new ITSU mappings cannot use it.` },
    { label: 'Activate', icon: 'pi pi-check', when: row => can('institute.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/status`, payload: () => ({ status: 'ACTIVE' }) },
  ], fields: [
    field('cts_trade_id','CTS trade','select',true,[],'Choose an active CTS trade',false,{ endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}` : null, label: row => `${row.trade_name} · ${row.dgt_trade_code}` }),
    field('unit_number','Unit number','number',true,[],'1–40'),
    text('affiliation_order_number','Affiliation order number'),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
