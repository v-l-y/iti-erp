<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { select } from '../lib/fields'

const definition = {
  title: 'ITSU register',
  subtitle: 'Connect an institute trade unit to an approved shift',
  readiness: 'UI preview · ITSU API pending',
  sections: [
    { id: 'register', label: 'ITSU mappings', title: 'Register ITSU', description: 'Choose the trade unit and shift to create the institute trade and shift unit mapping.', fields: [
      select('trade_unit', 'Trade unit', ['Select a trade unit', 'Electrician · Unit 1', 'Fitter · Unit 1']),
      select('shift', 'Shift', ['Select a shift', 'Shift 1 · Morning', 'Shift 2 · Evening']),
      select('status', 'Status', ['ACTIVE', 'INACTIVE']),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
