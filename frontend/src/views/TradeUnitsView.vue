<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'

const definition = {
  title: 'Trade units',
  subtitle: 'Institute-wise units for CTS trades',
  readiness: 'UI preview · trade catalog pending',
  sections: [
    { id: 'units', label: 'Trade units', title: 'Trade unit details', description: 'A unit belongs to one institute and CTS trade. The unit number is unique within that pair.', fields: [
      select('trade_name', 'CTS trade', ['Select a trade', 'Electrician', 'Fitter', 'Mechanic Diesel']),
      field('unit_number', 'Unit number', 'number', true),
      field('affiliation_order_number', 'Affiliation order number'),
      select('affiliation_status', 'Affiliation status', ['PENDING', 'AFFILIATED', 'SUSPENDED', 'DEAFFILIATED']),
      select('status', 'Unit status', ['ACTIVE', 'INACTIVE']),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
