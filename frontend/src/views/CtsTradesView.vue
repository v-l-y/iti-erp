<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'CTS trade catalog', subtitle: 'Shared CTS trade master used by institute trade units', readiness: 'Connected to backend',
  sections: [{ id: 'trades', label: 'CTS trades', title: 'CTS trade catalog', description: 'Trade name and both DGT trade codes live together in the CTS catalog. Duration and unit strength drive unit and course-year planning.', endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}` : null, toPayload: ({ status, ...data }) => data, fields: [
    text('trade_name','Trade name',true), text('dgt_trade_code','DGT trade code',true),
    text('trade_code','Trade code'), field('duration_months','Duration (months)','number',true,[],'Used to determine one-year, two-year or six-month course structure'),
    field('unit_strength','Unit strength','number',true), select('status','Status',['ACTIVE','INACTIVE'],false),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
