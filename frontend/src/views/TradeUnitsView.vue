<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Trade units', subtitle: 'Institute units linked to the shared CTS trade catalog', readiness: 'Connected to backend',
  sections: [{ id: 'units', label: 'Trade units', title: 'Trade unit register', description: 'One unit belongs to an institute and CTS trade. Unit number is 1–40 and unique within that pair.', endpoint: id => id ? `/api/institutes/${id}/trade-units` : null, toPayload: ({ affiliation_status, status, ...data }) => data, fields: [
    field('cts_trade_id','CTS trade','select',true,[],'Choose an active CTS trade',false,{ endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}` : null, label: row => `${row.trade_name} · ${row.dgt_trade_code}` }),
    field('unit_number','Unit number','number',true,[],'1–40'),
    text('affiliation_order_number','Affiliation order number'),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
