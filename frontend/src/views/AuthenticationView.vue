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
// Shown once only when the server could not email the sign-in details.
const credentialDialog = ref(false)
const credentialDetails = ref(null)
const credentialCopied = ref(false)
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
const canCreateStudent = computed(() => canManage.value && session.permissions.includes('student.accounts.manage'))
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
      credentialDialog.value = true
    }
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
    const result = await apiMutate(studentCreatePath.value, {
      email: studentEmail.value.trim(),
      username: studentUsername.value.trim(),
      temporary_password: studentTemporaryPassword.value,
      // Links the login to the trainee record; without it the server matches the trainee by email.
      application_number: studentAdmissionNumber.value.trim(),
      permissions: studentPermissions.value,
    })
    const created = { username: studentUsername.value.trim(), temporary_password: studentTemporaryPassword.value }
    studentDialog.value = false
    studentEmail.value = ''
    studentUsername.value = ''
    studentTemporaryPassword.value = ''
    studentAdmissionNumber.value = ''
    studentPermissions.value = studentPermissionChoices.map(([code]) => code)
    notice.value = result.email_sent ? 'Student account created. The sign-in details were emailed; they must change the temporary password at first sign-in.' : ''
    if (!result.email_sent) {
      credentialDetails.value = { kind: 'Student', ...created, message: 'Email was not sent; give these details to the trainee in person.' }
      credentialCopied.value = false
      credentialDialog.value = true
    }
    await loadMemberships()
  } catch (cause) { studentError.value = cause.message }
  finally { studentSaving.value = false }
}
async function copyCredentialPassword() {
  if (!credentialDetails.value) return
  try {
    await navigator.clipboard.writeText(credentialDetails.value.temporary_password)
    credentialCopied.value = true
    setTimeout(() => { credentialCopied.value = false }, 1500)
  } catch { error.value = 'Copy failed; select the password and copy it manually.' }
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
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Users &amp; permissions</h1>
        <p class="mt-1 mb-0 text-color-secondary">Review the signed-in account, institute memberships and server-granted access.</p>
      </div>
      <Tag value="Live access context" severity="success" />
    </div>

    <Message severity="info" :closable="false" role="note">
      Permissions shown here are effective for this institute only.
      <template v-if="canManage"> The Principal controls users and permissions. Each institute can have one active Administrator; revoke the current Administrator before creating a replacement.</template>
    </Message>
    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>

    <div class="grid">
      <div class="col-12 xl:col-6">
        <Card class="h-full">
          <template #title>Current account</template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">Identity and login context for this session.</p>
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
                <span class="font-medium">{{ session.role || 'No institute selected' }}</span>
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
          <template #title>Institute memberships</template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">Active institute access attached to this account.</p>
            <DataTable :value="session.institutes" responsive-layout="scroll">
              <Column field="official_name" header="Institute" />
              <Column field="mis_code" header="MIS code" />
              <Column field="role" header="Role" />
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
          <span>Active institute users</span>
          <div class="flex flex-wrap gap-2">
            <Button v-if="canGrant" label="Create Administrator" icon="pi pi-user-plus" @click="openAdministrator" />
            <Button v-if="canInvitePrincipal" label="Invite or replace Principal" icon="pi pi-user-plus" severity="secondary" @click="principalDialog = true" />
            <Button v-if="canCreateStudent" label="Create Student" icon="pi pi-user-plus" severity="secondary" @click="openStudent" />
          </div>
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">Manage users within the selected institute.</p>
        <DataTable :value="memberships" :loading="loading" responsive-layout="scroll">
          <Column field="username" header="Username" />
          <Column field="email" header="Email" />
          <Column field="role" header="Role" />
          <Column field="granted_at" header="Granted">
            <template #body="{ data }">{{ formatIst(data.granted_at) }}</template>
          </Column>
          <Column header="Actions">
            <template #body="{ data }">
              <div class="flex flex-wrap gap-2">
                <Button v-if="canGrant && data.role === 'ADMINISTRATOR'" label="Permissions" icon="pi pi-key" size="small" severity="secondary" @click="openPermissions(data)" />
                <Button v-if="canGrant && data.role === 'ADMINISTRATOR' && Number(data.user_id) !== Number(session.user?.id)" label="Revoke" icon="pi pi-user-minus" size="small" severity="danger" @click="openRevoke(data)" />
              </div>
            </template>
          </Column>
          <template #empty>
            <div class="flex flex-column align-items-center gap-1 py-4 text-center">
              <i class="pi pi-users text-2xl text-color-secondary" aria-hidden="true"></i>
              <strong>No active memberships found</strong>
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
              <span>Effective permissions</span>
              <Tag :value="`${permissions.length} grants`" severity="secondary" />
            </div>
          </template>
          <template #content>
            <p class="mt-0 text-color-secondary text-sm">Server grants for the selected institute membership.</p>
            <DataTable :value="permissions" responsive-layout="scroll">
              <Column field="permission_code" header="Permission" />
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
          <template #title>Institute access</template>
          <template #content>
            <p class="mt-0 mb-0 text-color-secondary">All permissions are limited to the selected institute. For first-time setup, a trusted operator invites the initial Principal. After setup, the Principal can invite its replacement, and the Principal can create Administrators from this screen.</p>
          </template>
        </Card>
      </div>
    </div>

    <Dialog v-model:visible="grantDialog" modal header="Create Administrator account" :style="{ width: 'min(720px, 96vw)' }">
      <form class="flex flex-column gap-3" @submit.prevent="grantAdministrator">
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
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="grantDialog = false" />
          <Button label="Create Administrator" icon="pi pi-user-plus" type="submit" :loading="saving" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="revokeDialog" modal header="Revoke Administrator access" :style="{ width: 'min(520px, 95vw)' }">
      <form class="flex flex-column gap-3" @submit.prevent="revokeAdministrator">
        <p class="mt-0">Revoke access for {{ selectedMembership?.username }} ({{ selectedMembership?.email }}).</p>
        <div class="flex flex-column gap-2">
          <label for="revoke-reason">Reason <span class="text-red-500">*</span></label>
          <Textarea id="revoke-reason" v-model="reason" rows="3" auto-resize required maxlength="100" />
        </div>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="revokeDialog = false" />
          <Button label="Revoke access" icon="pi pi-user-minus" severity="danger" type="submit" :loading="saving" :disabled="!reason.trim()" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="principalDialog" modal header="Invite or replace Principal" :style="{ width: 'min(720px, 96vw)' }">
      <form v-if="!invitationToken" class="flex flex-column gap-3" @submit.prevent="invitePrincipal">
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
            <Checkbox v-model="principalPermissions" :input-id="'principal-perm-' + code" :value="code" :disabled="code === 'institute.view' || code === 'users.manage'" />
            <label :for="'principal-perm-' + code">{{ label }}<small v-if="code === 'users.manage'"> (required)</small></label>
          </div>
        </fieldset>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="principalDialog = false" />
          <Button label="Create invitation" icon="pi pi-send" type="submit" :loading="saving" />
        </div>
      </form>
      <div v-else class="flex flex-column gap-3">
        <Message severity="success" :closable="false" role="status">Invitation created. Deliver this token securely; it is displayed only once and expires in 24 hours.</Message>
        <div class="flex flex-column gap-2">
          <label for="principal-token">Invitation token</label>
          <Textarea id="principal-token" :model-value="invitationToken" rows="3" readonly />
        </div>
        <div class="flex justify-content-end">
          <Button label="Close" severity="secondary" @click="principalDialog = false; invitationToken = ''" />
        </div>
      </div>
    </Dialog>

    <Dialog v-model:visible="studentDialog" modal header="Create Student User" :style="{ width: 'min(720px, 96vw)' }">
      <form class="flex flex-column gap-3" @submit.prevent="createStudent">
        <p class="mt-0">Create a student account linked to an admission record. The student can then sign in to the Student Portal to view their admission, fees, exams, and certificates.</p>
        <div class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="student-email">Email</label>
            <InputText id="student-email" v-model="studentEmail" type="email" autocomplete="email" required />
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="student-username">Username</label>
            <InputText id="student-username" v-model="studentUsername" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
            <small class="text-color-secondary">3–50 letters, numbers or underscore; no dots or spaces.</small>
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="student-temp-password">Temporary password</label>
            <InputText id="student-temp-password" v-model="studentTemporaryPassword" type="password" autocomplete="new-password" required minlength="12" />
            <small class="text-color-secondary">At least 12 characters. Share it securely.</small>
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="student-admission-number">Admission Number (optional)</label>
            <InputText id="student-admission-number" v-model="studentAdmissionNumber" placeholder="APP/2026/00001" />
            <small class="text-color-secondary">Link this user to an existing admission by application number.</small>
          </div>
        </div>
        <fieldset class="border-1 surface-border border-round p-3 m-0 flex flex-column gap-2">
          <legend class="font-semibold px-1">Student permissions for this institute</legend>
          <div v-for="[code, label] in studentPermissionChoices" :key="code" class="flex align-items-center gap-2">
            <Checkbox v-model="studentPermissions" :input-id="'student-perm-' + code" :value="code" :disabled="code === 'student.profile.view'" />
            <label :for="'student-perm-' + code">{{ label }}</label>
          </div>
        </fieldset>
        <Message v-if="studentError" severity="error" class="error-notice" :closable="false" role="alert">{{ studentError }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="studentDialog = false" />
          <Button label="Create Student" icon="pi pi-user-plus" type="submit" :loading="studentSaving" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="permissionsDialog" modal header="Administrator permissions" :style="{ width: 'min(720px, 96vw)' }">
      <form class="flex flex-column gap-3" @submit.prevent="savePermissions">
        <p class="mt-0">Choose the permissions for {{ editingMembership?.username }} in this institute. Unchecked permissions are revoked and recorded.</p>
        <fieldset class="border-1 surface-border border-round p-3 m-0 flex flex-column gap-2">
          <legend class="font-semibold px-1">Institute permissions</legend>
          <div v-for="[code, label] in permissionChoices" :key="code" class="flex align-items-center gap-2">
            <Checkbox v-model="editingPermissions" :input-id="'edit-perm-' + code" :value="code" :disabled="requiredView(editingPermissions, code)" />
            <label :for="'edit-perm-' + code">{{ label }}</label>
          </div>
        </fieldset>
        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="permissionsDialog = false" />
          <Button label="Save permissions" icon="pi pi-check" type="submit" :loading="saving" />
        </div>
      </form>
    </Dialog>
    <Dialog v-model:visible="credentialDialog" modal header="Sign-in details not emailed" :style="{ width: 'min(560px, 96vw)' }" @hide="credentialDetails = null">
      <div v-if="credentialDetails" class="flex flex-column gap-3">
        <Message severity="warn" :closable="false" role="status">{{ credentialDetails.message }}</Message>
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
        <div class="flex justify-content-end">
          <Button label="Done" severity="secondary" @click="credentialDialog = false" />
        </div>
      </div>
    </Dialog>
  </div>
</template>
