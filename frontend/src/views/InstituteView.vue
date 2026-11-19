<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text } from '../lib/fields'
import { refreshSession, session } from '../lib/session'
const definition = {
  title: 'Institute profile', subtitle: 'Institute identity, address and contact details', readiness: 'First institute setup connected',
  sections: [{ id: 'profile', label: 'Institute profile', title: 'First institute setup', description: 'A verified, trusted-invited Principal can create their first institute once. This form does not edit existing institute details.', writeOnly: true, endpoint: () => session.activeInstitute ? null : '/api/institutes/initial', afterSave: refreshSession, fields: [
    text('official_name','Official institute name',true), text('mis_code','ITI MIS code',true),
    field('address_line','Address line','text',true), text('village_city','Village / city',true),
    text('block_locality','Block / locality'), text('district','District',true),
    field('pin_code','PIN code','text',true,[],'6 digits'), field('contact_number','Contact number','tel'),
    field('email','Email address','email'),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
