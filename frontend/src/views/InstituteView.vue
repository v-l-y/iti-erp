<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Institute profile', subtitle: 'Institute identity, address and contact details', readiness: 'Schema-aligned UI · institute API pending',
  sections: [{ id: 'profile', label: 'Institute profile', title: 'Institute information', description: 'Create or review the institute profile. Institute type and state follow the Bihar private ITI scope.', fields: [
    text('official_name','Official institute name',true), text('mis_code','ITI MIS code',true),
    field('address_line','Address line','text',true), text('village_city','Village / city',true),
    text('block_locality','Block / locality'), text('district','District',true),
    field('pin_code','PIN code','text',true,[],'6 digits'), field('contact_number','Contact number','tel'),
    field('email','Email address','email'),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
