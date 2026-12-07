<script setup>
import { permissionChoices, principalPermissionChoices, studentPermissionChoices } from '../lib/permissions'
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'
import { formatIst } from '../lib/datetime'

const permissions = computed(() => session.permissions.map(permission_code => ({ permission_code })))
const memberships = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const grantDialog = ref(false)
const revokeDialog = ref(false)
const permissionsDialog = ref(false)
const editingMembership = ref(null)
const editingPermissions = ref([])
const email = ref('')
const administratorUsername = ref('')
const temporaryPassword = ref('')
const administratorPermissions = ref(['institute.view'])
const reason = ref('')
const selectedMembership = ref(null)
const principalDialog = ref(false)
const principalEmail = ref('')
const principalUsername = ref('')
const principalPermissions = ref(principalPermissionChoices.map(([code]) => code))
const invitationToken = ref('')
const studentDialog = ref(false)
const studentEmail = ref('')
const studentUsername = ref('')
const studentTemporaryPassword = ref('')
const studentAdmissionNumber = ref('')
const studentPermissions = ref(studentPermissionChoices.map(([code]) => code))
const studentError = ref('')
const studentSaving = ref(false)
// Operations need the corresponding register to be visible in the workspace.
const permissionViews = {
  'admission.portal': 'admission.view', 'admission.manage': 'admission.view', 'admission.review': 'admission.view',
  'examination.manage': 'examination.view', 'certificate.issue': 'examination.view',
  'fees.manage': 'fees.view', 'fees.approve': 'fees.view',
}
function requiredView(selected, code) {
  return code === 'institute.view' || selected.some(permission => permissionViews[permission] === code)
}
watch([administratorPermissions, editingPermissions], selections => {
  for (const selected of selections) {
    for (const permission of [...selected]) {
      const view = permissionViews[permission]
      if (view && !selected.includes(view)) selected.push(view)
    }
  }
}, { deep: true })
function openAdministrator() {
  email.value = ''
  administratorUsername.value = ''
  temporaryPassword.value = ''
  administratorPermissions.value = ['institute.view']
  error.value = ''
  grantDialog.value = true
}
const route = useRoute()
const canManage = computed(() => !route.path.startsWith('/ui') && session.permissions.includes('users.manage'))
const canGrant = computed(() => canManage.value && session.role === 'PRINCIPAL')
const canInvitePrincipal = computed(() => canManage.value && session.role === 'PRINCIPAL')
const canCreateStudent = computed(() => canManage.value && session.role === 'PRINCIPAL')
const membershipPath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/memberships` : null)
const principalInvitePath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/principal-invitations` : null)
const studentCreatePath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/student-users` : null)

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
    await apiMutate(membershipPath.value, {
      email: email.value.trim(),
      username: administratorUsername.value.trim(),
      temporary_password: temporaryPassword.value,
      permissions: administratorPermissions.value,
    })
    grantDialog.value = false
    email.value = ''
    administratorUsername.value = ''
    temporaryPassword.value = ''
    notice.value = 'Administrator account created. They must change the temporary password at first sign-in.'
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}
async function invitePrincipal() {
  error.value = ''
  notice.value = ''
  invitationToken.value = ''
  saving.value = true
  try {
    const result = await apiMutate(principalInvitePath.value, {
      email: principalEmail.value.trim(),
      username: principalUsername.value.trim(),
      permissions: principalPermissions.value,
    })
    invitationToken.value = result.token
    notice.value = result.message
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}

function openStudent() {
  studentEmail.value = ''
  studentUsername.value = ''
  studentTemporaryPassword.value = ''
  studentAdmissionNumber.value = ''
  studentPermissions.value = studentPermissionChoices.map(([code]) => code)
  studentError.value = ''
  studentDialog.value = true
}

async function createStudent() {
  studentError.value = ''
  studentSaving.value = true
  try {
    await apiMutate(studentCreatePath.value, {
      email: studentEmail.value.trim(),
      username: studentUsername.value.trim(),
      temporary_password: studentTemporaryPassword.value,
      permissions: studentPermissions.value,
    })
    studentDialog.value = false
    studentEmail.value = ''
    studentUsername.value = ''
    studentTemporaryPassword.value = ''
    studentAdmissionNumber.value = ''
    studentPermissions.value = studentPermissionChoices.map(([code]) => code)
    notice.value = 'Student account created. They must change the temporary password at first sign-in.'
    await loadMemberships()
  } catch (cause) { studentError.value = cause.message }
  finally { studentSaving.value = false }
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
async function openPermissions(membership) {
  error.value = ''
  saving.value = true
  editingMembership.value = membership
  try {
    const result = await apiGet(`${membershipPath.value}/${membership.id}/permissions`)
    editingPermissions.value = result.permissions || []
    if (!editingPermissions.value.includes('institute.view')) editingPermissions.value.push('institute.view')
    permissionsDialog.value = true
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}
async function savePermissions() {
  if (!editingMembership.value) return
  error.value = ''
  saving.value = true
  try {
    await apiMutate(`${membershipPath.value}/${editingMembership.value.id}/permissions`, { permissions: editingPermissions.value })
    permissionsDialog.value = false
    notice.value = `Permissions updated for ${editingMembership.value.username}.`
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false }
}
</script>

<template>
  <section class="module-page">
    <div class="page-heading"><div><h1>Users & permissions</h1><p class="page-subtitle">Review the signed-in account, institute memberships and server-granted access.</p></div><Tag value="Live access context" severity="success" /></div>
    <div class="notice" role="note">Permissions shown here are effective for this institute only.<template v-if="canManage"> The Principal controls users and permissions. Each institute can have one active Administrator; revoke the current Administrator before creating a replacement.</template></div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>
    <div class="erp-record-layout access-layout">
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Current account</h2><p>Identity and login context for this session.</p></div></div><dl class="access-summary"><div><dt>Username</dt><dd>{{ session.user?.username || '—' }}</dd></div><div><dt>Email</dt><dd>{{ session.user?.email || '—' }}</dd></div><div><dt>Active role</dt><dd>{{ session.role || 'No institute selected' }}</dd></div><div><dt>Active institute</dt><dd>{{ session.activeInstitute?.official_name || 'Select an institute to load its role' }}</dd></div></dl></section>
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Institute memberships</h2><p>Active institute access attached to this account.</p></div></div><DataTable :value="session.institutes" responsive-layout="scroll" class="erp-table"><Column field="official_name" header="Institute"/><Column field="mis_code" header="MIS code"/><Column field="role" header="Role"/><template #empty><div class="erp-empty-state"><strong>No active institute memberships</strong></div></template></DataTable></section>
      <section v-if="canManage" class="erp-list-panel access-operations"><div class="erp-list-toolbar"><div><h2>Active institute users</h2><p>Manage users within the selected institute.</p></div><Button v-if="canGrant" label="Create Administrator" icon="pi pi-user-plus" @click="openAdministrator"/><Button v-if="canInvitePrincipal" label="Invite or replace Principal" icon="pi pi-user-plus" @click="principalDialog=true"/><Button v-if="canCreateStudent" label="Create Student" icon="pi pi-user-plus" @click="openStudent"/></div><DataTable :value="memberships" :loading="loading" responsive-layout="scroll" class="erp-table"><Column field="username" header="Username"/><Column field="email" header="Email"/><Column field="role" header="Role"/><Column field="granted_at" header="Granted"><template #body="{ data }">{{ formatIst(data.granted_at) }}</template></Column><Column header="Actions"><template #body="{data}"><Button v-if="canGrant && data.role==='ADMINISTRATOR'" label="Permissions" icon="pi pi-key" size="small" @click="openPermissions(data)"/><Button v-if="canGrant && data.role==='ADMINISTRATOR' && Number(data.user_id)!==Number(session.user?.id)" label="Revoke" icon="pi pi-user-minus" severity="danger" size="small" @click="openRevoke(data)"/></template></Column><template #empty><div class="erp-empty-state"><strong>No active memberships found</strong></div></template></DataTable></section>
      <section class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Effective permissions</h2><p>Server grants for the selected institute membership.</p></div><span class="command-count">{{ permissions.length }} grants</span></div><DataTable :value="permissions" responsive-layout="scroll" class="erp-table"><Column field="permission_code" header="Permission"/><template #empty><div class="erp-empty-state"><strong>No permissions are granted</strong><span>Access is denied until the Principal assigns the required institute permissions.</span></div></template></DataTable></section>
      <section class="erp-list-panel access-operations"><div class="erp-list-toolbar"><div><h2>Institute access</h2><p>All permissions are limited to the selected institute.</p></div></div><p class="field-hint">For first-time setup, a trusted operator invites the initial Principal. After setup, the Principal can invite its replacement, and the Principal can create Administrators from this screen.</p></section>
    </div>
    <Dialog v-model:visible="grantDialog" modal header="Create Administrator account" :style="{width:'min(720px,96vw)'}"><form class="details-form" @submit.prevent="grantAdministrator"><p>Create an account when no Administrator is active. Revoke all current active Administrator accounts first if any exist. The new Administrator must replace the temporary password at first sign-in.</p><div class="form-grid"><div class="form-field"><label for="member-username">Username</label><InputText id="member-username" v-model="administratorUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}"/><small class="field-hint">3–50 letters, numbers or underscore; no dots or spaces.</small></div><div class="form-field"><label for="member-email">Email</label><InputText id="member-email" v-model="email" type="email" autocomplete="email" required/></div><div class="form-field"><label for="administrator-temp-password">Temporary password</label><InputText id="administrator-temp-password" v-model="temporaryPassword" type="password" autocomplete="new-password" required minlength="12"/><small class="field-hint">At least 12 characters. Share it securely.</small></div></div><fieldset class="permission-choice-list"><legend>Administrator permissions for this institute</legend><label v-for="[code,label] in permissionChoices" :key="code" class="permission-choice"><input v-model="administratorPermissions" type="checkbox" :value="code" :disabled="requiredView(administratorPermissions, code)"/><span>{{ label }}</span></label></fieldset><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="grantDialog=false"/><Button label="Create Administrator" icon="pi pi-user-plus" type="submit" :loading="saving"/></div></form></Dialog>
    <Dialog v-model:visible="revokeDialog" modal header="Revoke Administrator access" :style="{width:'min(520px,95vw)'}"><form class="details-form" @submit.prevent="revokeAdministrator"><p>Revoke access for {{ selectedMembership?.username }} ({{ selectedMembership?.email }}).</p><div class="form-field"><label for="revoke-reason">Reason <span class="required">*</span></label><Textarea id="revoke-reason" v-model="reason" rows="3" auto-resize required maxlength="100"/></div><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="revokeDialog=false"/><Button label="Revoke access" icon="pi pi-user-minus" severity="danger" type="submit" :loading="saving" :disabled="!reason.trim()"/></div></form></Dialog>
    <Dialog v-model:visible="principalDialog" modal header="Invite or replace Principal" :style="{width:'min(720px,96vw)'}"><form v-if="!invitationToken" class="details-form" @submit.prevent="invitePrincipal"><p>The current Principal stays active until the new Principal accepts the one-time invitation and sets a password. Permissions apply only to this institute.</p><div class="form-grid"><div class="form-field"><label for="principal-email">New Principal email</label><InputText id="principal-email" v-model="principalEmail" type="email" autocomplete="email" required/></div><div class="form-field"><label for="principal-username">New Principal username</label><InputText id="principal-username" v-model="principalUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}"/><small class="field-hint">3–50 letters, numbers or underscore; no dots or spaces.</small></div></div><fieldset class="permission-choice-list"><legend>Institute permissions</legend><label v-for="[code,label] in principalPermissionChoices" :key="code" class="permission-choice"><input v-model="principalPermissions" type="checkbox" :value="code" :disabled="code==='institute.view' || code==='users.manage'"/><span>{{ label }}<small v-if="code==='users.manage'"> (required)</small></span></label></fieldset><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="principalDialog=false"/><Button label="Create invitation" icon="pi pi-send" type="submit" :loading="saving"/></div></form><div v-else class="details-form"><p class="notice success-notice">Invitation created. Deliver this token securely; it is displayed only once and expires in 24 hours.</p><label for="principal-token">Invitation token</label><Textarea id="principal-token" :model-value="invitationToken" rows="3" readonly/><div class="form-actions"><Button label="Close" severity="secondary" @click="principalDialog=false; invitationToken=''"/></div></div></Dialog>
    <Dialog v-model:visible="studentDialog" modal header="Create Student User" :style="{width:'min(720px,96vw)'}">
      <form class="details-form" @submit.prevent="createStudent">
        <p>Create a student account linked to an admission record. The student can then sign in to the Student Portal to view their admission, fees, exams, and certificates.</p>
        <div class="form-grid">
          <div class="form-field">
            <label for="student-email">Email</label>
            <InputText id="student-email" v-model="studentEmail" type="email" autocomplete="email" required />
          </div>
          <div class="form-field">
            <label for="student-username">Username</label>
            <InputText id="student-username" v-model="studentUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
            <small class="field-hint">3–50 letters, numbers or underscore; no dots or spaces.</small>
          </div>
        </div>
        <div class="form-field">
          <label for="student-temp-password">Temporary password</label>
          <InputText id="student-temp-password" v-model="studentTemporaryPassword" type="password" autocomplete="new-password" required minlength="12" />
          <small class="field-hint">At least 12 characters. Share it securely.</small>
        </div>
        <div class="form-field">
          <label for="student-admission-number">Admission Number (optional)</label>
          <InputText id="student-admission-number" v-model="studentAdmissionNumber" placeholder="APP/2026/00001" />
          <small class="field-hint">Link this user to an existing admission by application number.</small>
        </div>
        <fieldset class="permission-choice-list">
          <legend>Student permissions for this institute</legend>
          <label v-for="[code,label] in permissionChoices" :key="code" class="permission-choice">
            <input v-model="studentPermissions" type="checkbox" :value="code" :disabled="code==='institute.view'" />
            <span>{{ label }}</span>
          </label>
        </fieldset>
        <div v-if="studentError" class="notice error-notice" role="alert">{{ studentError }}</div>
        <div class="form-actions">
          <Button label="Cancel" severity="secondary" type="button" @click="studentDialog=false" />
          <Button label="Create Student" icon="pi pi-user-plus" type="submit" :loading="studentSaving" />
        </div>
      </form>
    </Dialog>
    <Dialog v-model:visible="permissionsDialog" modal header="Administrator permissions" :style="{width:'min(720px,96vw)'}"><form class="details-form" @submit.prevent="savePermissions"><p>Choose the permissions for {{ editingMembership?.username }} in this institute. Unchecked permissions are revoked and recorded.</p><fieldset class="permission-choice-list"><legend>Institute permissions</legend><label v-for="[code,label] in permissionChoices" :key="code" class="permission-choice"><input v-model="editingPermissions" type="checkbox" :value="code" :disabled="requiredView(editingPermissions, code)"/><span>{{ label }}</span></label></fieldset><div v-if="error" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="permissionsDialog=false"/><Button label="Save permissions" icon="pi pi-check" type="submit" :loading="saving"/></div></form></Dialog>
  </section>
</template>
