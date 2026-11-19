<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  writePermission: 'institute.manage',
  title: 'ITSU register', subtitle: 'Institute trade and shift unit mappings', readiness: 'Connected to backend',
  sections: [
    { id: 'register', label: 'ITSU mappings', title: 'Register ITSU', description: 'Connect an institute trade unit to a shared shift. The selected trade unit and shift must belong to the active institute scope.', endpoint: id => id ? `/api/institutes/${id}/itsu` : null, toPayload: ({ is_dst_affiliated, status, ...data }) => ({ ...data, is_dst_affiliated: is_dst_affiliated === 'Yes' }), rowActions: [
        { label: 'Deactivate', icon: 'pi pi-ban', when: row => can('institute.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate ITSU ${row.id}? Existing batches remain, but new batches cannot use it.` },
        { label: 'Activate', icon: 'pi pi-check', when: row => can('institute.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'ACTIVE' }) },
      ], fields: [
      field('trade_unit_id','Trade unit','select',true,[],'Choose an institute trade unit',false,{ endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, filter: row => row.status === 'ACTIVE', label: row => `${row.trade_name} · Unit ${row.unit_number}` }),
      field('shift_id','Shift','select',true,[],'Choose a shared shift',false,{ endpoint: id => id ? `/api/master/shifts?institute_id=${id}` : null, label: row => `Shift ${row.shift_number} · ${row.shift_name}` }),
      select('is_dst_affiliated','DST affiliated',['Yes','No']),
    ]},
    { id: 'shifts', writePermission: 'masters.manage', label: 'Shifts', title: 'Shift master', description: 'Shift number and name are shared reference data used in ITSU mapping.', endpoint: id => id ? `/api/master/shifts?institute_id=${id}&include_inactive=1` : null, toPayload: ({ status, ...data }) => data, validate: values => ({ shift_number: Number(values.shift_number) < 1 || Number(values.shift_number) > 65535 ? 'Shift number must be from 1 to 65535.' : '', shift_name: String(values.shift_name || '').length > 100 ? 'Use 100 characters or fewer.' : '' }), rowActions: [
      { label: 'Deactivate', icon: 'pi pi-ban', when: row => can('masters.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/master/shifts/${row.id}/status?institute_id=${id}`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate Shift ${row.shift_number}? Existing records will remain; new ITSU mappings cannot use this shift.` },
      { label: 'Activate', icon: 'pi pi-check', when: row => can('masters.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/master/shifts/${row.id}/status?institute_id=${id}`, payload: () => ({ status: 'ACTIVE' }) },
    ], fields: [
      field('shift_number','Shift number','number',true), field('shift_name','Shift name','text',true),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
