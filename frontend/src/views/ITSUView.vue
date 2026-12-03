<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  writePermission: 'units.manage',
  title: 'ITSU register', subtitle: 'Institute trade and shift unit mappings', readiness: 'Connected to backend',
  sections: [
    { id: 'register', createLabel: 'New ITSU', formTitle: 'New ITSU', emptyHint: 'Add a shift for each affiliated trade unit to make it available for batches.', columns: ['id','trade_name','shift_name','unit_number','unit_strength','instructor_name','is_dst_affiliated','affiliation_status','affiliation_order_number','status'], label: 'ITSU mappings', title: 'Register ITSU', description: 'Register only unit/shift combinations covered by the official affiliation order. Confirm affiliation in Trade Units first.', endpoint: id => id ? `/api/institutes/${id}/itsu` : null, columnLabels: { is_dst_affiliated: 'DST affiliated', instructor_name: 'Instructor' }, cellValue: (row, column) => column === 'is_dst_affiliated' ? (Number(row.is_dst_affiliated) ? 'Yes' : 'No') : column === 'instructor_name' ? (row.instructor_name || 'Not recorded') : row[column], toPayload: ({ is_dst_affiliated, status, ...data }) => ({ ...data, is_dst_affiliated: is_dst_affiliated === 'Yes' }), rowActions: [
        { label: 'Set instructor', icon: 'pi pi-user-edit', when: () => can('units.manage'), endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/instructor`, payload: row => ({ instructor_name: row.instructor_name || '' }), prompt: { field: 'instructor_name', label: 'Instructor name', title: 'Set instructor', required: false, maxLength: 99, message: 'Instructor of this unit and shift as shown on the NCVT MIS seat matrix. Leave blank to clear.' } },
        { label: 'Deactivate', icon: 'pi pi-ban', when: row => can('units.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate ITSU ${row.id}? Existing batches remain, but new batches cannot use it.` },
        { label: 'Activate', icon: 'pi pi-check', when: row => can('units.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'ACTIVE' }) },
      ], fields: [
      field('trade_unit_id','Trade unit','select',true,[],'Choose an institute trade unit',false,{ endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, filter: row => row.status === 'ACTIVE' && row.affiliation_status === 'AFFILIATED', label: row => `${row.trade_name} · Unit ${row.unit_number}` }),
      field('shift_id','Shift','select',true,[],'Choose a shared shift',false,{ endpoint: id => id ? `/api/master/shifts?institute_id=${id}` : null, label: row => `Shift ${row.shift_number} · ${row.shift_name}` }),
      select('is_dst_affiliated','DST affiliated',['Yes','No']),
      field('instructor_name','Instructor name','text',false,[],'Optional. As shown on the NCVT MIS seat matrix.'),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
