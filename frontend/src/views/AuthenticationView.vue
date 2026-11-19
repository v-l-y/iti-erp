<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'

const permissions = computed(() => session.permissions.map(permission_code => ({ permission_code })))
const memberships = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const grantDialog = ref(false)
const revokeDialog = ref(false)
const email = ref('')
const reason = ref('')
const selectedMembership = ref(null)
const route = useRoute()
const canManage = computed(() => !route.path.startsWith('/ui') && session.permissions.includes('users.manage'))
const canGrant = computed(() => canManage.value && session.role === 'PRINCIPAL')
const membershipPath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/memberships` : null)

async function loadMemberships() {
  memberships.value = []
  error.value = ''
  if (!membershipPath.value || !canManage.value) return
  loading.value = true
  try { memberships.value = (await apiGet(membershipPath.value)).data || [] }
  catch (cause) { error.value = cause.message }
  finally { loading.value = false }
}
watch(() => [session.activeInstitute?.id, canManage.value], loadMemberships, { immediate: true })

async function grantAdministrator() {
  error.value = ''
  saving.value = true
  try {
    await apiMutate(membershipPath.value, { email: email.value.trim() })
    grantDialog.value = false
    email.value = ''
    notice.value = 'Administrator access granted.'
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}
function openRevoke(membership) {
  selectedMembership.value = membership
  reason.value = ''
  revokeDialog.value = true
}
async function revokeAdministrator() {
  if (!selectedMembership.value || !reason.value.trim()) return
  error.value = ''
  saving.value = true
  try {
    await apiMutate(`${membershipPath.value}/${selectedMembership.value.id}/revoke`, { reason: reason.value.trim() })
    revokeDialog.value = false
    notice.value = 'Administrator access revoked.'
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}
</script>

<template>
  <section class="module-page">
    <div class="page-heading"><div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> Access</p><h1>Users & permissions</h1><p class="page-subtitle">Review the signed-in account, institute memberships and server-granted access.</p></div><Tag value="Live access context" severity="success" /></div>
    <div class="notice" role="note">This screen shows permissions returned by the server. The backend checks them again on every protected request; only an authorized Principal can grant or revoke Administrator membership here.</div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>
    <div class="erp-record-layout access-layout">
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Current account</h2><p>Identity and login context for this session.</p></div></div><dl class="access-summary"><div><dt>Name</dt><dd>{{ session.user?.display_name || '—' }}</dd></div><div><dt>Email</dt><dd>{{ session.user?.email || '—' }}</dd></div><div><dt>Active role</dt><dd>{{ session.role || 'No institute selected' }}</dd></div><div><dt>Active institute</dt><dd>{{ session.activeInstitute?.official_name || 'Select an institute to load its role' }}</dd></div></dl></section>
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Institute memberships</h2><p>Active institute access attached to this account.</p></div></div><DataTable :value="session.institutes" responsive-layout="scroll" class="erp-table"><Column field="official_name" header="Institute"/><Column field="mis_code" header="MIS code"/><Column field="role" header="Role"/><template #empty><div class="erp-empty-state"><strong>No active institute memberships</strong></div></template></DataTable></section>
      <section v-if="canManage" class="erp-list-panel access-operations"><div class="erp-list-toolbar"><div><h2>Active institute users</h2><p>Grant an Administrator membership to an existing activated account or revoke Administrator access.</p></div><Button v-if="canGrant" label="Grant Administrator access" icon="pi pi-user-plus" @click="grantDialog=true"/></div><DataTable :value="memberships" :loading="loading" responsive-layout="scroll" class="erp-table"><Column field="display_name" header="Name"/><Column field="email" header="Email"/><Column field="role" header="Role"/><Column field="granted_at" header="Granted"/><Column header="Actions"><template #body="{data}"><Button v-if="canGrant && data.role==='ADMINISTRATOR' && Number(data.user_id)!==Number(session.user?.id)" label="Revoke" icon="pi pi-user-minus" severity="danger" size="small" @click="openRevoke(data)"/></template></Column><template #empty><div class="erp-empty-state"><strong>No active memberships found</strong><span>To grant access, the account must already be invited and activated.</span></div></template></DataTable></section>
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Effective permissions</h2><p>Server grants for the currently selected role.</p></div><span class="command-count">{{ permissions.length }} grants</span></div><DataTable :value="permissions" responsive-layout="scroll" class="erp-table"><Column field="permission_code" header="Permission"/><template #empty><div class="erp-empty-state"><strong>No permissions are granted</strong><span>Access is denied until a trusted operator grants the required role permissions.</span></div></template></DataTable></section>
      <section class="erp-list-panel access-operations"><div class="erp-list-toolbar"><div><h2>Trusted operator tasks</h2><p>Principal invitations and global role permissions remain server-shell only.</p></div></div><div class="operator-command"><strong>Invite the initial Principal</strong><code>php backend/bin/invite-principal.php &lt;email&gt; &lt;display-name&gt;</code><span>Deliver the printed one-time invitation token through a trusted channel.</span></div><div class="operator-command"><strong>Grant or revoke a role permission</strong><code>php backend/bin/role-permission.php &lt;grant|revoke&gt; &lt;PRINCIPAL|ADMINISTRATOR&gt; &lt;permission-code&gt;</code><span>Include users.manage to enable institute Administrator membership management. Grants apply globally to that role.</span></div></section>
    </div>
    <Dialog v-model:visible="grantDialog" modal header="Grant Administrator access" :style="{width:'min(520px,95vw)'}"><form class="details-form" @submit.prevent="grantAdministrator"><p>Enter the email for an already activated user. New accounts are invited by the trusted operator.</p><div class="form-field"><label for="member-email">Account email</label><InputText id="member-email" v-model="email" type="email" autocomplete="email" required/></div><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="grantDialog=false"/><Button label="Grant access" icon="pi pi-user-plus" type="submit" :loading="saving"/></div></form></Dialog>
    <Dialog v-model:visible="revokeDialog" modal header="Revoke Administrator access" :style="{width:'min(520px,95vw)'}"><form class="details-form" @submit.prevent="revokeAdministrator"><p>Revoke access for {{ selectedMembership?.display_name }} ({{ selectedMembership?.email }}).</p><div class="form-field"><label for="revoke-reason">Reason <span class="required">*</span></label><Textarea id="revoke-reason" v-model="reason" rows="3" auto-resize required maxlength="100"/></div><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="revokeDialog=false"/><Button label="Revoke access" icon="pi pi-user-minus" severity="danger" type="submit" :loading="saving" :disabled="!reason.trim()"/></div></form></Dialog>
  </section>
</template>
