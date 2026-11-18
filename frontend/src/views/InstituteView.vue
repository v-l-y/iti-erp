<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'

const definition = {
  title: 'Institute details',
  subtitle: 'Institute identity, contact and location',
  readiness: 'UI preview · institute API pending',
  sections: [
    { id: 'profile', label: 'Institute profile', title: 'Institute information', description: 'Set the private ITI institute profile and Bihar address details.', fields: [
      text('official_name', 'Official institute name', true), text('mis_code', 'MIS code', true),
      select('institute_type', 'Institute type', ['PRIVATE']), select('status', 'Status', ['ACTIVE', 'INACTIVE']),
      field('complete_address', 'Complete address', 'textarea', true),
      text('village_city', 'Village / city', true), text('block_locality', 'Block / locality'),
      text('district', 'District', true), field('state', 'State', 'text', true, [], 'Bihar'),
      field('pin_code', 'PIN code', 'text', true, [], '6 digits'),
      field('latitude', 'Latitude', 'number', true), field('longitude', 'Longitude', 'number', true),
      select('is_msti_unserved_block', 'MSTI unserved block', ['No', 'Yes']),
      field('contact_number', 'Contact number', 'tel'), field('email', 'Email', 'email'),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
