<script setup>
import { useRoute } from 'vue-router'
import RecordDraft from '../components/RecordDraft.vue'
import { field, text } from '../lib/fields'
import { refreshSession, session } from '../lib/session'
const route = useRoute()
const definition = {
  title: 'Institute profile', subtitle: 'Institute identity, address and contact details', readiness: 'First institute setup connected',
  sections: [{ id: 'profile', label: 'Institute profile', title: 'First institute setup', description: 'A verified, trusted-invited Principal can create their first institute once. This form does not edit existing institute details.', writeOnly: true, endpoint: () => session.institutes.length ? null : '/api/institutes/initial', toPayload: values => ({ ...values, email: values.email.trim() || null, contact_number: values.contact_number.trim() || null }), afterSave: refreshSession, validate: values => ({ official_name: String(values.official_name || '').length > 200 ? 'Use 200 characters or fewer.' : '', mis_code: String(values.mis_code || '').length > 30 ? 'Use 30 characters or fewer.' : '', address_line: String(values.address_line || '').length > 255 ? 'Use 255 characters or fewer.' : '', village_city: String(values.village_city || '').length > 150 ? 'Use 150 characters or fewer.' : '', block_locality: String(values.block_locality || '').length > 150 ? 'Use 150 characters or fewer.' : '', district: String(values.district || '').length > 100 ? 'Use 100 characters or fewer.' : '', contact_number: String(values.contact_number || '').length > 15 ? 'Use 15 characters or fewer.' : '', email: String(values.email || '').length > 191 ? 'Use 191 characters or fewer.' : '' }), fields: [
    text('official_name','Official institute name',true), text('mis_code','ITI MIS code',true),
    field('address_line','Address line','text',true), text('village_city','Village / city',true),
    text('block_locality','Block / locality'), text('district','District',true),
    field('pin_code','PIN code','text',true,[],'6 digits'), field('contact_number','Contact number','tel'),
    field('email','Email address','email'),
  ]}],
}
</script>
<template>
  <section v-if="route.path.startsWith('/app') && session.activeInstitute" class="module-page">
    <div class="page-heading"><h1>Institute profile</h1></div>
    <div class="erp-list-panel">
      <div class="erp-list-toolbar"><h2>{{ session.activeInstitute.official_name }}</h2></div>
      <dl class="access-summary">
        <template v-for="item in definition.sections[0].fields" :key="item.name">
          <div v-if="item.name in session.activeInstitute"><dt>{{ item.label }}</dt><dd>{{ session.activeInstitute[item.name] || '—' }}</dd></div>
        </template>
      </dl>
    </div>
  </section>
  <RecordDraft v-else :definition="definition" />
</template>
