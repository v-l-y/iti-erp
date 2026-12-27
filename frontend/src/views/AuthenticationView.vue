<script setup>
import { codeLabel } from '../lib/labels'
import { permissionChoices, permissionLabel, principalPermissionChoices, studentPermissionChoices } from '../lib/permissions'
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { focusLostToError } from '../lib/focus'
import { can, session } from '../lib/session'

const permissions = computed(() => session.permissions.map(permission_code => ({ permission_code })))
const memberships = ref([])
const loading = ref(false)
const saving = ref(false)
const loadError = ref('')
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
// Shown once only when the server could not email the sign-in details.
const credentialDialog = ref(false)
const credentialDetails = ref(null)
const credentialCopied = ref(false)
const credentialError = ref('')
// Loading one row's permissions is a request of its own; keep the button busy and ignore repeat clicks.
const permissionsLoadingId = ref(null)
const permissionsAnnouncement = ref('')
// Operations need the corresponding register to be visible in the workspace.
const permissionViews = {
  'admission.portal': 'admission.view', 'admission.manage': 'admission.view', 'admission.review': 'admission.view',
  'student.accounts.manage': 'admission.view',
  'examination.manage': 'examination.view', 'examination.correct': 'examination.view', 'certificate.issue': 'examination.view',
  'fees.manage': 'fees.view', 'fees.approve': 'fees.view', 'fees.sensitive': 'fees.view',
}
function requiredView(selected, code) {
  return code === 'institute.view' || code === 'student.profile.view' || selected.some(permission => permissionViews[permission] === code)
}
const editingChoices = computed(() => editingMembership.value?.role === 'STUDENT' ? studentPermissionChoices : permissionChoices)
const editingDialogTitle = computed(() => editingMembership.value?.role === 'STUDENT' ? 'Student permissions' : 'Administrator permissions')
watch([administratorPermissions, editingPermissions, principalPermissions], selections => {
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
function resetPrincipalDialog() {
  principalEmail.value = ''
  principalUsername.value = ''
  principalPermissions.value = principalPermissionChoices.map(([code]) => code)
  error.value = ''
}
const route = useRoute()
const canManage = computed(() => !route.path.startsWith('/ui') && can('users.manage'))
const canGrant = computed(() => canManage.value && session.role === 'PRINCIPAL')
const canInvitePrincipal = computed(() => canManage.value && session.role === 'PRINCIPAL')
const membershipPath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/memberships` : null)
const principalInvitePath = computed(() => session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}/principal-invitations` : null)

async function loadMemberships() {
  memberships.value = []
  loadError.value = ''
  if (!membershipPath.value || !canManage.value) return
  loading.value = true
  try { memberships.value = (await apiGet(membershipPath.value)).data || [] }
  catch (cause) { loadError.value = cause.message }
  finally { loading.value = false }
}
watch(() => [session.activeInstitute?.id, canManage.value], loadMemberships, { immediate: true })

async function grantAdministrator() {
  error.value = ''
  saving.value = true
  try {
    const result = await apiMutate(membershipPath.value, {
      email: email.value.trim(),
      username: administratorUsername.value.trim(),
      temporary_password: temporaryPassword.value,
      permissions: administratorPermissions.value,
    })
    const created = { username: administratorUsername.value.trim(), temporary_password: temporaryPassword.value }
    grantDialog.value = false
    email.value = ''
    administratorUsername.value = ''
    temporaryPassword.value = ''
    notice.value = result.email_sent
      ? 'Administrator account created. The sign-in details were emailed; they must change the temporary password at first sign-in.'
      : ''
    if (!result.email_sent) {
      credentialDetails.value = { kind: 'Administrator', ...created, message: 'Email was not sent; give these details to the user in person.' }
      credentialCopied.value = false
      credentialError.value = ''
      credentialDialog.value = true
    }
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false; focusLostToError() }
}
async function invitePrincipal() {
  error.value = ''
  notice.value = ''
  saving.value = true
  try {
    const result = await apiMutate(principalInvitePath.value, {
      email: principalEmail.value.trim(),
      username: principalUsername.value.trim(),
      permissions: principalPermissions.value,
    })
    notice.value = result.message
    principalDialog.value = false
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false; focusLostToError() }
}

async function copyCredentialPassword() {
  if (!credentialDetails.value) return
  credentialError.value = ''
  try {
    await navigator.clipboard.writeText(credentialDetails.value.temporary_password)
    credentialCopied.value = true
    setTimeout(() => { credentialCopied.value = false }, 1500)
  } catch {
    credentialError.value = 'Copy failed; select the password and copy it manually.'
    await nextTick()
    const alert = document.getElementById('credential-copy-error')
    alert?.focus({ preventScroll: true })
  }
}
function openRevoke(membership) {
  selectedMembership.value = membership
  reason.value = ''
  revokeDialog.value = true
}
async function revokeMembership() {
  if (!selectedMembership.value || !reason.value.trim()) return
  const role = selectedMembership.value.role
  error.value = ''
  saving.value = true
  try {
    await apiMutate(`${membershipPath.value}/${selectedMembership.value.id}/revoke`, { reason: reason.value.trim() })
    revokeDialog.value = false
    notice.value = role === 'STUDENT' ? 'Student access revoked.' : 'Administrator access revoked.'
    await loadMemberships()
  } catch (cause) { error.value = cause.message }
  finally { saving.value = false; focusLostToError() }
}
async function openPermissions(membership) {
  if (permissionsLoadingId.value !== null) return
  error.value = ''
  editingMembership.value = membership
  permissionsLoadingId.value = membership.id
  permissionsAnnouncement.value = `Loading permissions for ${membership.username}…`
  try {
    const result = await apiGet(`${membershipPath.value}/${membership.id}/permissions`)
    editingPermissions.value = result.permissions || []
    const required = membership.role === 'STUDENT' ? 'student.profile.view' : 'institute.view'
    if (!editingPermissions.value.includes(required)) editingPermissions.value.push(required)
    permissionsDialog.value = true
    permissionsAnnouncement.value = `Permissions loaded for ${membership.username}.`
  } catch (cause) {
    error.value = cause.message
    permissionsAnnouncement.value = `Permissions for ${membership.username} could not be loaded.`
  }
  finally { permissionsLoadingId.value = null; focusLostToError() }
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
  finally { saving.value = false; focusLostToError() }
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Users &amp; permissions</h1>
        <p class="mt-1 mb-0 text-color-secondary">Your account, the institutes you belong to, and who may do what in this institute.</p>
      </div>
      <div class="flex align-items-center gap-2 flex-wrap">
      </div>
    </div>

    <Message severity="info" :closable="false" role="note">
      Permissions shown here are effective for this institute only.
      <template v-if="canManage"> The Principal controls users and permissions, including Administrator and Student memberships. Each institute can have one active Administrator; revoke the current Administrator before creating a replacement.</template>
    </Message>
    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
    <p class="visually-hidden" role="status" aria-live="polite">{{ permissionsAnnouncement }}</p>

    <div class="grid">
      <div class="col-12 xl:col-6">
        <Card class="h-full">
          <template #title><h2 class="m-0 text-xl font-medium">Current account</h2></template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">The account you are signed in with.</p>
            <div class="grid">
              <div class="col-12 md:col-6 flex flex-column gap-1 p-3 surface-50 border-round">
                <span class="text-color-secondary text-xs font-semibold uppercase">Username</span>
                <span class="font-medium">{{ session.user?.username || '—' }}</span>
              </div>
              <div class="col-12 md:col-6 flex flex-column gap-1 p-3 surface-50 border-round">
                <span class="text-color-secondary text-xs font-semibold uppercase">Email</span>
                <span class="font-medium">{{ session.user?.email || '—' }}</span>
              </div>
              <div class="col-12 md:col-6 flex flex-column gap-1 p-3 surface-50 border-round">
                <span class="text-color-secondary text-xs font-semibold uppercase">Active role</span>
                <span class="font-medium">{{ codeLabel(session.role) || 'No institute selected' }}</span>
              </div>
              <div class="col-12 md:col-6 flex flex-column gap-1 p-3 surface-50 border-round">
                <span class="text-color-secondary text-xs font-semibold uppercase">Active institute</span>
                <span class="font-medium">{{ session.activeInstitute?.official_name || 'Select an institute to load its role' }}</span>
              </div>
            </div>
          </template>
        </Card>
      </div>

      <div class="col-12 xl:col-6">
        <Card class="h-full">
          <template #title><h2 class="m-0 text-xl font-medium">Institute memberships</h2></template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">Active institute access attached to this account.</p>
            <DataTable :value="session.institutes">
              <Column field="official_name" header="Institute" />
              <Column field="mis_code" header="MIS code" />
              <Column field="role" header="Role"><template #body="{ data }">{{ codeLabel(data.role) }}</template></Column>
              <template #empty>
                <div class="flex flex-column align-items-center gap-1 py-4 text-center">
                  <i class="pi pi-inbox text-2xl text-color-secondary" aria-hidden="true"></i>
                  <strong>No active institute memberships</strong>
                </div>
              </template>
            </DataTable>
          </template>
        </Card>
      </div>
    </div>

    <Card v-if="canManage">
      <template #title>
        <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
          <h2 class="m-0 text-xl font-medium">Active institute users</h2>
          <div class="flex flex-wrap gap-2">
            <Button v-if="canGrant" label="Create Administrator" icon="pi pi-user-plus" @click="openAdministrator" />
            <Button v-if="canInvitePrincipal" label="Invite or replace Principal" icon="pi pi-user-plus" severity="secondary" @click="principalDialog = true" />
          </div>
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">Manage users within the selected institute.</p>
        <LoadError v-if="loadError" :message="loadError" @retry="loadMemberships" />
        <DataTable v-else :value="memberships" :loading="loading">
          <Column field="username" header="Username" />
          <Column field="email" header="Email" />
          <Column field="role" header="Role"><template #body="{ data }">{{ codeLabel(data.role) }}</template></Column>
          <Column field="granted_at" header="Granted" />
          <Column header="Actions">
            <template #body="{ data }">
              <div class="flex gap-2" :aria-busy="permissionsLoadingId === data.id ? 'true' : undefined">
                <Button v-if="canGrant && ['ADMINISTRATOR', 'STUDENT'].includes(data.role)" label="Permissions" icon="pi pi-key" size="small" severity="secondary" :loading="permissionsLoadingId === data.id" :disabled="permissionsLoadingId !== null || saving" :aria-busy="permissionsLoadingId === data.id ? 'true' : undefined" @click="openPermissions(data)" />
                <Button v-if="canGrant && ['ADMINISTRATOR', 'STUDENT'].includes(data.role) && Number(data.user_id) !== Number(session.user?.id)" label="Revoke" icon="pi pi-user-minus" size="small" severity="danger" variant="outlined" :disabled="permissionsLoadingId !== null || saving" @click="openRevoke(data)" />
              </div>
            </template>
          </Column>
          <template #empty>
            <div class="flex flex-column align-items-center gap-1 py-4 text-center">
              <i class="pi pi-users text-2xl text-color-secondary" aria-hidden="true"></i>
              <strong>No active users yet</strong>
            </div>
          </template>
        </DataTable>
      </template>
    </Card>

    <div class="grid">
      <div class="col-12 xl:col-6">
        <Card class="h-full">
          <template #title>
            <div class="flex align-items-center justify-content-between gap-2">
              <h2 class="m-0 text-xl font-medium">Effective permissions</h2>
              <Tag :value="`${permissions.length} grants`" severity="secondary" />
            </div>
          </template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">What this account may do in the selected institute.</p>
            <DataTable :value="permissions">
              <Column header="Permission"><template #body="{ data }">{{ permissionLabel(data.permission_code) }}</template></Column>
              <template #empty>
                <div class="flex flex-column align-items-center gap-1 py-4 text-center">
                  <i class="pi pi-lock text-2xl text-color-secondary" aria-hidden="true"></i>
                  <strong>No permissions are granted</strong>
                  <span class="text-color-secondary text-sm">Access is denied until the Principal assigns the required institute permissions.</span>
                </div>
              </template>
            </DataTable>
          </template>
        </Card>
      </div>
      <div class="col-12 xl:col-6">
        <Card class="h-full">
          <template #title><h2 class="m-0 text-xl font-medium">Institute access</h2></template>
          <template #content>
            <p class="mt-0 mb-0 text-color-secondary">All permissions are limited to the selected institute. For first-time setup, a trusted operator invites the initial Principal. After setup, the Principal can invite its replacement, and the Principal can create Administrators from this screen.</p>
          </template>
        </Card>
      </div>
    </div>

    <Dialog v-model:visible="grantDialog" header="Create Administrator account" size="medium">
      <form id="access-form" class="flex flex-column gap-3" @submit.prevent="grantAdministrator">
        <p class="mt-0">Create an account when no Administrator is active. Revoke all current active Administrator accounts first if any exist. The new Administrator must replace the temporary password at first sign-in.</p>
        <div class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="member-username">Username</label>
            <InputText id="member-username" v-model="administratorUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
            <small class="text-color-secondary">3–50 letters, numbers or underscore; no dots or spaces.</small>
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="member-email">Email</label>
            <InputText id="member-email" v-model="email" type="email" autocomplete="email" required />
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="administrator-temp-password">Temporary password</label>
            <InputText id="administrator-temp-password" v-model="temporaryPassword" type="password" autocomplete="new-password" required minlength="12" />
            <small class="text-color-secondary">At least 12 characters. Share it securely.</small>
          </div>
        </div>
        <fieldset class="border-1 surface-border border-round p-3 m-0 flex flex-column gap-2">
          <legend class="font-semibold px-1">Administrator permissions for this institute</legend>
          <div v-for="[code, label] in permissionChoices" :key="code" class="flex align-items-center gap-2">
            <Checkbox v-model="administratorPermissions" :input-id="'admin-perm-' + code" :value="code" :disabled="requiredView(administratorPermissions, code)" />
            <label :for="'admin-perm-' + code">{{ label }}</label>
          </div>
        </fieldset>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button label="Cancel" severity="secondary" type="button" @click="grantDialog = false" />
        <Button label="Create Administrator" icon="pi pi-user-plus" type="submit" form="access-form" :loading="saving" />
      </template>
    </Dialog>

    <Dialog v-model:visible="revokeDialog" :header="selectedMembership?.role === 'STUDENT' ? 'Revoke student access' : 'Revoke Administrator access'">
      <form id="access-form-2" class="flex flex-column gap-3" @submit.prevent="revokeMembership">
        <p class="mt-0">Revoke access for {{ selectedMembership?.username }} ({{ selectedMembership?.email }}).</p>
        <div class="flex flex-column gap-2">
          <label for="revoke-reason">Reason <span class="text-red-700">*</span></label>
          <Textarea id="revoke-reason" v-model="reason" rows="3" auto-resize required maxlength="100" />
        </div>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button label="Cancel" severity="secondary" type="button" @click="revokeDialog = false" />
        <Button label="Revoke access" icon="pi pi-user-minus" severity="danger" type="submit" form="access-form-2" :loading="saving" :disabled="!reason.trim()" />
      </template>
    </Dialog>

    <Dialog v-model:visible="principalDialog" header="Invite or replace Principal" size="medium" @hide="resetPrincipalDialog">
      <form id="access-form-3" class="flex flex-column gap-3" @submit.prevent="invitePrincipal">
        <p class="mt-0">The current Principal stays active until the new Principal accepts the one-time invitation and sets a password. Permissions apply only to this institute.</p>
        <div class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="principal-email">New Principal email</label>
            <InputText id="principal-email" v-model="principalEmail" type="email" autocomplete="email" required />
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="principal-username">New Principal username</label>
            <InputText id="principal-username" v-model="principalUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
            <small class="text-color-secondary">3–50 letters, numbers or underscore; no dots or spaces.</small>
          </div>
        </div>
        <fieldset class="border-1 surface-border border-round p-3 m-0 flex flex-column gap-2">
          <legend class="font-semibold px-1">Institute permissions</legend>
          <div v-for="[code, label] in principalPermissionChoices" :key="code" class="flex align-items-center gap-2">
            <Checkbox v-model="principalPermissions" :input-id="'principal-perm-' + code" :value="code" :disabled="code === 'users.manage' || requiredView(principalPermissions, code)" />
            <label :for="'principal-perm-' + code">{{ label }}<small v-if="code === 'users.manage'"> (required)</small></label>
          </div>
        </fieldset>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button label="Cancel" severity="secondary" type="button" @click="principalDialog = false" />
        <Button label="Create invitation" icon="pi pi-send" type="submit" form="access-form-3" :loading="saving" />
      </template>
    </Dialog>

    <Dialog v-model:visible="permissionsDialog" :header="editingDialogTitle" size="medium">
      <form id="access-form-4" class="flex flex-column gap-3" @submit.prevent="savePermissions">
        <p class="mt-0">Choose the permissions for {{ editingMembership?.username }} in this institute. Unchecked permissions are revoked and recorded.</p>
        <fieldset class="border-1 surface-border border-round p-3 m-0 flex flex-column gap-2">
          <legend class="font-semibold px-1">{{ editingMembership?.role === 'STUDENT' ? 'Student portal permissions' : 'Institute permissions' }}</legend>
          <div v-for="[code, label] in editingChoices" :key="code" class="flex align-items-center gap-2">
            <Checkbox v-model="editingPermissions" :input-id="'edit-perm-' + code" :value="code" :disabled="requiredView(editingPermissions, code)" />
            <label :for="'edit-perm-' + code">{{ label }}</label>
          </div>
        </fieldset>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button label="Cancel" severity="secondary" type="button" @click="permissionsDialog = false" />
        <Button label="Save permissions" icon="pi pi-check" type="submit" form="access-form-4" :loading="saving" />
      </template>
    </Dialog>
    <Dialog v-model:visible="credentialDialog" header="Sign-in details not emailed" @hide="credentialDetails = null; credentialError = ''">
      <div v-if="credentialDetails" class="flex flex-column gap-3">
        <Message severity="warn" :closable="false" role="status">{{ credentialDetails.message }}</Message>
        <Message v-if="credentialError" id="credential-copy-error" tabindex="-1" severity="error" class="error-notice" :closable="false" role="alert">{{ credentialError }}</Message>
        <div class="surface-50 border-round p-3 flex flex-column gap-2">
          <div><span class="text-color-secondary text-sm">Username</span><div class="font-semibold">{{ credentialDetails.username }}</div></div>
          <div>
            <span class="text-color-secondary text-sm">Temporary password</span>
            <div class="flex align-items-center gap-2">
              <code class="font-semibold">{{ credentialDetails.temporary_password }}</code>
              <Button type="button" :label="credentialCopied ? 'Copied' : 'Copy password'" icon="pi pi-copy" size="small" severity="secondary" @click="copyCredentialPassword" />
            </div>
          </div>
          <small class="text-color-secondary">This password is shown only once. It is not stored or logged.</small>
        </div>
      </div>
      <template #footer>
        <Button label="Done" severity="secondary" @click="credentialDialog = false" />
      </template>
    </Dialog>
  </div>
</template>
