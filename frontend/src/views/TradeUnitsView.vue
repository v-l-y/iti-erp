<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Trade units', subtitle: 'Institute units linked to the shared CTS trade catalog', readiness: 'Schema-aligned UI · trade-unit API pending',
  sections: [{ id: 'units', label: 'Trade units', title: 'Trade unit register', description: 'One unit belongs to an institute and CTS trade. Unit number is 1–40 and unique within that pair.', fields: [
    field('cts_trade_id','CTS trade ID','number',true,[],'Select from the global CTS trade catalog after API integration'),
    field('unit_number','Unit number','number',true,[],'1–40'),
    text('affiliation_order_number','Affiliation order number'),
    select('affiliation_status','Affiliation status',['PENDING','AFFILIATED','SUSPENDED','DEAFFILIATED']),
    select('status','Unit status',['ACTIVE','INACTIVE']),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
