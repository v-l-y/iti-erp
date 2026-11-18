<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'ITSU Register',
    subtitle: 'Institute · Trade Unit · Shift mapping',
    icon: 'network',
    readiness: 'UI draft · ITSU API pending',
    sections: [
      { id: 'register', label: 'ITSU mappings', title: 'ITSU registration', description: 'Link a trade unit and a shift in the same institute. Mapping must be unique.', fields: [
        text('institute_id', 'Institute ID', true), text('trade_unit_id', 'Trade unit ID', true),
        text('shift_id', 'Shift ID', true), select('status', 'Status', status),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
