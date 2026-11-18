<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
const definition = {
  title: 'ITSU register', subtitle: 'Institute trade and shift unit mappings', readiness: 'Schema-aligned UI · ITSU API pending',
  sections: [
    { id: 'register', label: 'ITSU mappings', title: 'Register ITSU', description: 'Connect an institute trade unit to a shared shift. The selected trade unit and shift must belong to the active institute scope.', fields: [
      field('trade_unit_id','Trade unit ID','number',true), field('shift_id','Shift ID','number',true),
      select('is_dst_affiliated','DST affiliated',['Yes','No']), select('status','Status',['ACTIVE','INACTIVE']),
    ]},
    { id: 'shifts', label: 'Shifts', title: 'Shift master', description: 'Shift number and name are shared reference data used in ITSU mapping.', fields: [
      field('shift_number','Shift number','number',true), field('shift_name','Shift name','text',true),
      select('status','Status',['ACTIVE','INACTIVE']),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
