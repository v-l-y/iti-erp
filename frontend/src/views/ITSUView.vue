<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  writePermission: 'units.manage',
  title: 'ITSU', subtitle: 'Institute trade and shift unit mappings', readiness: 'Connected to backend',
  sections: [
    { id: 'register', createLabel: 'New ITSU', formTitle: 'New ITSU', emptyHint: 'Add a shift for each affiliated trade unit to make it available for batches.', columns: ['trade_name','shift_name','unit_number','unit_strength','is_dst_affiliated','affiliation_status','status'], label: 'ITSU mappings', title: 'ITSU register', description: 'Register only unit/shift combinations covered by the official affiliation order. Confirm affiliation in Trade Units first. Shift 3 is allowed only when the ITSU is DST affiliated.', endpoint: id => id ? `/api/institutes/${id}/itsu` : null, columnLabels: { is_dst_affiliated: 'DST affiliated' }, cellValue: (row, column) => column === 'is_dst_affiliated' ? (Number(row.is_dst_affiliated) ? 'Yes' : 'No') : row[column], toPayload: ({ is_dst_affiliated, status, ...data }) => ({ ...data, is_dst_affiliated: is_dst_affiliated === 'Yes' }), rowActions: [
        { label: 'Deactivate', icon: 'pi pi-ban', danger: true, when: row => can('units.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate ${row.trade_name} · Unit ${row.unit_number} · ${row.shift_name}? Existing batches remain, but new batches cannot use it.` },
        { label: 'Activate', icon: 'pi pi-check', when: row => can('units.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/institutes/${id}/itsu/${row.id}/status`, payload: () => ({ status: 'ACTIVE' }) },
      ], fields: [
      field('trade_unit_id','Trade unit','select',true,[],'Choose an institute trade unit',false,{ endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, none: 'Add a trade unit and confirm its affiliation first', filter: row => row.status === 'ACTIVE' && row.affiliation_status === 'AFFILIATED', label: row => `${row.trade_name} · Unit ${row.unit_number}` }),
      field('shift_id','Shift','select',true,[],'Choose a shared shift',false,{ endpoint: id => id ? `/api/master/shifts?institute_id=${id}` : null, label: row => `Shift ${row.shift_number} · ${row.shift_name}` }),
      { ...select('is_dst_affiliated','DST affiliated',['Yes','No']), hint: 'Shift 3 requires DST affiliated = Yes (DGT Affiliation Norms 2025).' },
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
