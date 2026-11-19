<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
const definition = {
  title: 'ITSU register', subtitle: 'Institute trade and shift unit mappings', readiness: 'Connected to backend',
  sections: [
    { id: 'register', label: 'ITSU mappings', title: 'Register ITSU', description: 'Connect an institute trade unit to a shared shift. The selected trade unit and shift must belong to the active institute scope.', endpoint: id => id ? `/api/institutes/${id}/itsu` : null, toPayload: ({ is_dst_affiliated, status, ...data }) => ({ ...data, is_dst_affiliated: is_dst_affiliated === 'Yes' }), fields: [
      field('trade_unit_id','Trade unit','select',true,[],'Choose an institute trade unit',false,{ endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, label: row => `${row.trade_name} · Unit ${row.unit_number}` }),
      field('shift_id','Shift','select',true,[],'Choose a shared shift',false,{ endpoint: id => id ? `/api/master/shifts?institute_id=${id}` : null, label: row => `Shift ${row.shift_number} · ${row.shift_name}` }),
      select('is_dst_affiliated','DST affiliated',['Yes','No']),
    ]},
    { id: 'shifts', label: 'Shifts', title: 'Shift master', description: 'Shift number and name are shared reference data used in ITSU mapping.', endpoint: id => id ? `/api/master/shifts?institute_id=${id}` : null, toPayload: ({ status, ...data }) => data, fields: [
      field('shift_number','Shift number','number',true), field('shift_name','Shift name','text',true),
      select('status','Status',['ACTIVE','INACTIVE'],false),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
