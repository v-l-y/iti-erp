<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'Institute Details',
    subtitle: 'Institute identity, contact and address',
    icon: 'building',
    readiness: 'UI draft · Institute API pending',
    sections: [
      { id: 'profile', label: 'Institute profile', title: 'Institute information', description: 'Institute-specific identity and location from the consolidated schema.', fields: [
        text('official_name', 'Official institute name', true), text('mis_code', 'MIS code', true),
        select('institute_type', 'Institute type', ['PRIVATE']), select('status', 'Status', status),
        field('complete_address', 'Complete address', 'textarea', true),
        text('village_city', 'Village / city', true), text('block_locality', 'Block / locality'),
        text('district', 'District', true), field('state', 'State', 'text', true, [], 'Bihar'),
        field('pin_code', 'PIN code', 'text', true),
        field('latitude', 'Latitude', 'number', true), field('longitude', 'Longitude', 'number', true),
        select('is_msti_unserved_block', 'MSTI unserved block', ['No', 'Yes']),
        field('contact_number', 'Contact number', 'tel'), field('email', 'Email', 'email'),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
