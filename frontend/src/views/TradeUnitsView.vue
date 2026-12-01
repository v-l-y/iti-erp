<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  writePermission: 'institute.manage',
  title: 'Trade units', subtitle: 'Institute units linked to the shared CTS trade catalog', readiness: 'Connected to backend',
  sections: [{ id: 'units', createLabel: 'New trade unit', formTitle: 'New trade unit', emptyHint: 'Add a unit for each affiliated CTS trade, then confirm its affiliation order.', label: 'Trade units', title: 'Trade unit register', columns: ['unit_number', 'trade_name', 'dgt_trade_code', 'unit_strength', 'affiliation_order_number', 'affiliation_status', 'status'], description: 'One unit belongs to an institute and CTS trade. Confirm affiliation with its official order number before creating ITSU or batches.', endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, toPayload: ({ affiliation_status, status, ...data }) => data, validate: values => ({ unit_number: Number(values.unit_number) < 1 || Number(values.unit_number) > 40 ? 'Unit number must be between 1 and 40.' : '', affiliation_order_number: String(values.affiliation_order_number || '').length > 100 ? 'Use 100 characters or fewer.' : '' }), rowActions: [
    { label: 'Confirm affiliation', icon: 'pi pi-check-circle', when: row => can('institute.manage') && row.affiliation_status !== 'AFFILIATED', endpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/affiliation`, prompt: { field: 'affiliation_order_number', label: 'Affiliation order number', message: 'Enter the official DGT affiliation order number and the reason for recording it.', reason: { field: 'reason', label: 'Reason / remarks' } }, payload: () => ({ affiliation_status: 'AFFILIATED' }) },
    { label: 'Suspend affiliation', icon: 'pi pi-pause', when: row => can('institute.manage') && row.affiliation_status === 'AFFILIATED', endpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/affiliation`, payload: () => ({ affiliation_status: 'SUSPENDED' }), prompt: { field: 'reason', label: 'Reason and order reference', message: 'Suspending blocks new ITSU, batch activation and admissions for this unit.' } },
    { label: 'Mark de-affiliated', icon: 'pi pi-times-circle', when: row => can('institute.manage') && ['AFFILIATED', 'SUSPENDED'].includes(row.affiliation_status), endpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/affiliation`, payload: () => ({ affiliation_status: 'DEAFFILIATED' }), prompt: { field: 'reason', label: 'Reason and de-affiliation order', message: 'De-affiliation blocks new ITSU, batch activation and admissions for this unit.' } },
    { label: 'Affiliation history', icon: 'pi pi-history', when: () => true, detailsEndpoint: (row,id) => `/api/institutes/${id}/trade-units/${row.id}/affiliation-history` },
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
