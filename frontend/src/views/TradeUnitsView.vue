<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'Trade Units',
    subtitle: 'Trade-wise units affiliated with an institute',
    icon: 'layers',
    readiness: 'UI draft · Trade catalog API pending',
    sections: [
      { id: 'units', label: 'Units', title: 'Trade unit', description: 'Each unit belongs to one institute and one CTS trade. Unit number must be unique within that pair.', fields: [
        text('institute_id', 'Institute ID', true), text('cts_trade_id', 'CTS trade ID', true),
        field('unit_number', 'Unit number', 'number', true),
        text('affiliation_order_number', 'Affiliation order number'),
        select('affiliation_status', 'Affiliation status', ['PENDING', 'AFFILIATED', 'SUSPENDED', 'DEAFFILIATED']),
        select('status', 'Unit status', status),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
