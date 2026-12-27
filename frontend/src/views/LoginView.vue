<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiLogin, apiMutate, apiPost } from '../lib/api'
import { refreshSession } from '../lib/session'
import { SUPPORT_EMAIL } from '../lib/support'
import { focusLostToError } from '../lib/focus'

const route = useRoute()
const router = useRouter()
// A signed-in Administrator who still has the temporary password is sent here to replace it first.
const mode = ref(route.query.password === 'change' ? 'temporary' : 'login')
const identifier = ref('')
const password = ref('')
const confirmation = ref('')
const token = ref('')
const busy = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const fieldErrors = ref({})
watch(identifier, () => { if (fieldErrors.value.identifier) delete fieldErrors.value.identifier })
watch(token, () => { if (fieldErrors.value.token) delete fieldErrors.value.token })
watch(password, () => { if (fieldErrors.value.password) delete fieldErrors.value.password })
watch(confirmation, () => { if (fieldErrors.value.confirmation) delete fieldErrors.value.confirmation })
const hasError = computed(() => route.query.backend === 'unavailable')
const title = computed(() => ({ login: 'Welcome back', reset: 'Reset your password', forgot: 'Reset your password', invite: 'Activate your account', temporary: 'Change temporary password' }[mode.value]))
const description = computed(() => ({
  login: 'Sign in to manage your institute workspace or view your student portal.',
  reset: 'Enter the one-time reset token you received by email, then choose a new password.',
  forgot: 'Enter your email, username or mobile number to receive a password reset link.',
  invite: 'Use the invitation sent by your institute to activate your account.',
  temporary: 'Set a personal password to finish activating your account.',
}[mode.value]))
const submitLabel = computed(() => mode.value === 'login' ? 'Sign in'
  : mode.value === 'forgot' ? 'Send reset link'
  : mode.value === 'reset' || mode.value === 'temporary' ? 'Update password'
  : 'Activate account')

// Email links carry the one-time code in the fragment: /login#reset_token=… or /login#invite_token=…
// Keep the fragment until the flow succeeds so a refresh or accidental navigation does not lose the token.
const linkParams = new URLSearchParams(window.location.hash.slice(1))
const resetLink = linkParams.get('reset_token')
const inviteLink = linkParams.get('invite_token')
if (resetLink || inviteLink) {
  mode.value = resetLink ? 'reset' : 'invite'
  token.value = resetLink || inviteLink
}

function clearLinkHash() {
  if (window.location.hash) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`)
  }
}

// Switching form mode starts clean: stale messages, confirmation and password never carry across forms.
// The button that switched is gone with the old form, so focus moves to the first field of the new one.
async function setMode(next) {
  mode.value = next
  errorMessage.value = ''
  successMessage.value = ''
  fieldErrors.value = {}
  password.value = ''
  confirmation.value = ''
  // Leaving a link flow (reset/invite) discards its one-time code from the URL; a failed submit keeps both.
  if (next !== 'reset' && next !== 'invite') {
    token.value = ''
    clearLinkHash()
  }
  await nextTick()
  const firstField = { login: 'auth-identifier', forgot: 'forgot-identifier', invite: 'invite-token', reset: 'invite-token', temporary: 'temporary-new-password' }[mode.value]
  const field = document.getElementById(firstField)
  if (field) field.focus()
  else document.getElementById('auth-title')?.focus()
}

function validateForm() {
  const next = {}
  if (mode.value === 'login' || mode.value === 'forgot') {
    if (!identifier.value.trim()) next.identifier = 'Enter your email, username or mobile number.'
  }
  if (mode.value === 'invite' || mode.value === 'reset') {
    if (!token.value.trim()) next.token = mode.value === 'invite' ? 'Enter the invitation code.' : 'Enter the password reset code.'
  }
  if (mode.value === 'login') {
    if (!password.value) next.password = 'Enter your password.'
  } else if (mode.value !== 'forgot') {
    if (!password.value) next.password = 'Enter a new password.'
    else if (password.value.length < 12) next.password = 'Use at least 12 characters.'
    if (!confirmation.value) next.confirmation = 'Confirm your password.'
    else if (password.value && password.value !== confirmation.value) next.confirmation = 'The passwords do not match.'
  }
  fieldErrors.value = next
  return Object.keys(next)
}

async function focusFirstInvalid(keys) {
  await nextTick()
  const map = {
    identifier: mode.value === 'forgot' ? 'forgot-identifier' : 'auth-identifier',
    token: 'invite-token',
    password: mode.value === 'temporary' ? 'temporary-new-password' : 'auth-password',
    confirmation: mode.value === 'temporary' ? 'temporary-confirm-password' : 'auth-confirm-password',
  }
  const target = document.getElementById(map[keys[0]])
  if (target) target.focus()
  else focusLostToError()
}

async function submit() {
  errorMessage.value = ''
  successMessage.value = ''
  const invalid = validateForm()
  if (invalid.length) {
    await focusFirstInvalid(invalid)
    return
  }
  busy.value = true
  try {
    if (mode.value === 'login') {
      const login = await apiLogin(identifier.value, password.value)
      if (login.user?.must_change_password) {
        await setMode('temporary')
        return
      }
      if (!await refreshSession()) throw new Error('Signed in, but the session could not be loaded. Check institute access and try again.')
      await router.replace('/app')
    } else if (mode.value === 'temporary') {
      await apiMutate('/api/auth/change-temporary-password', { new_password: password.value })
      await setMode('login')
      identifier.value = ''
      if (route.query.password) await router.replace({ path: '/login' })
      successMessage.value = 'Password updated. Sign in with your new password.'
    } else if (mode.value === 'invite') {
      await apiPost('/api/auth/activate', { token: token.value.trim(), password: password.value })
      await setMode('login')
      successMessage.value = 'Account activated. Sign in with your new password.'
    } else if (mode.value === 'forgot') {
      await apiPost('/api/auth/forgot-password', { identifier: identifier.value.trim() })
      await setMode('login')
      identifier.value = ''
      successMessage.value = 'If an account exists, a reset link has been sent.'
    } else {
      await apiPost('/api/auth/password-reset', { token: token.value.trim(), password: password.value })
      await setMode('login')
      successMessage.value = 'Password updated. Sign in with your new password.'
    }
  } catch (error) {
    errorMessage.value = error.message || 'The request could not be completed.'
  } finally {
    busy.value = false
    focusLostToError()
  }
}
</script>

<template>
  <main class="grid min-h-screen m-0">
    <section class="hidden lg:flex lg:col-6 flex-column justify-content-between p-8 bg-primary text-primary-contrast">
      <div class="flex align-items-center gap-2">
        <i class="pi pi-building text-3xl" aria-hidden="true"></i>
        <strong class="text-2xl">ITI ERP</strong>
      </div>
      <div class="flex flex-column gap-3" style="max-width: 34rem;">
        <Tag value="Multi-Institute ERP" severity="contrast" class="align-self-start" />
        <p class="m-0 text-5xl font-bold line-height-2">One workspace.<br />Every institute operation.</p>
        <p class="m-0 text-lg line-height-3">Secure institute management, academic planning and fee operations, organized by role.</p>
      </div>
      <small>Bihar private ITI institutes</small>
    </section>

    <section class="col-12 lg:col-6 flex align-items-center justify-content-center p-3 md:p-6">
      <h1 class="visually-hidden">Sign in to ITI ERP</h1>
      <Card class="w-full" style="max-width: 30rem;">
        <template #content>
          <div class="flex flex-column gap-3">
            <div class="flex align-items-center gap-2 lg:hidden">
              <i class="pi pi-building text-2xl text-primary" aria-hidden="true"></i>
              <strong class="text-xl">ITI ERP</strong>
            </div>
            <Tag value="Secure access" severity="info" class="align-self-start" />
            <div aria-live="polite" aria-atomic="true">
              <h2 id="auth-title" class="m-0 text-3xl font-bold" tabindex="-1">{{ title }}</h2>
              <p class="mt-2 mb-0 text-color-secondary">{{ description }}</p>
            </div>

            <Message v-if="hasError" severity="warn" :closable="false">Authentication service is unavailable or returned an unexpected response.</Message>
            <Message v-if="successMessage" severity="success" :closable="false">{{ successMessage }}</Message>
            <Message v-if="errorMessage" severity="error" class="error-notice" :closable="false">{{ errorMessage }}</Message>

            <form class="flex flex-column gap-3" novalidate @submit.prevent="submit">
              <div v-if="mode === 'login'" class="flex flex-column gap-2">
                <label for="auth-identifier">Email, username or mobile number</label>
                <InputText id="auth-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter email, username or mobile number" :invalid="Boolean(fieldErrors.identifier)" :aria-invalid="fieldErrors.identifier ? 'true' : undefined" :aria-describedby="fieldErrors.identifier ? 'auth-identifier-error' : undefined" aria-required="true" />
                <small v-if="fieldErrors.identifier" id="auth-identifier-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.identifier }}</small>
              </div>
              <div v-if="mode === 'invite' || mode === 'reset'" class="flex flex-column gap-2">
                <label for="invite-token">{{ mode === 'invite' ? 'Invitation code' : 'Password reset code' }}</label>
                <InputText id="invite-token" v-model="token" type="text" autocomplete="one-time-code" placeholder="Enter one-time code" :invalid="Boolean(fieldErrors.token)" :aria-invalid="fieldErrors.token ? 'true' : undefined" :aria-describedby="fieldErrors.token ? 'invite-token-error' : undefined" aria-required="true" />
                <small v-if="fieldErrors.token" id="invite-token-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.token }}</small>
              </div>
              <div v-if="mode !== 'temporary' && mode !== 'forgot'" class="flex flex-column gap-2">
                <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
                <Password
                  input-id="auth-password"
                  v-model="password"
                  :feedback="mode === 'login' ? false : undefined"
                  toggle-mask
                  :placeholder="mode === 'login' ? 'Enter your password' : 'Create a password'"
                  :invalid="Boolean(fieldErrors.password)"
                  :input-props="{ autocomplete: mode === 'login' ? 'current-password' : 'new-password', 'aria-invalid': fieldErrors.password ? 'true' : undefined, 'aria-describedby': fieldErrors.password ? 'auth-password-error' : (mode !== 'login' ? 'auth-password-hint' : undefined), 'aria-required': 'true' }"
                  fluid
                />
                <small v-if="fieldErrors.password" id="auth-password-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.password }}</small>
                <small v-else-if="mode !== 'login'" id="auth-password-hint" class="text-color-secondary">Use at least 12 characters.</small>
                <Button v-if="mode === 'login'" label="Forgot password?" variant="link" class="align-self-start p-0" @click="setMode('forgot')" />
              </div>
              <div v-if="mode === 'forgot'" class="flex flex-column gap-2">
                <label for="forgot-identifier">Email, username or mobile number</label>
                <InputText id="forgot-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter your email, username or mobile number" :invalid="Boolean(fieldErrors.identifier)" :aria-invalid="fieldErrors.identifier ? 'true' : undefined" :aria-describedby="fieldErrors.identifier ? 'forgot-identifier-error' : 'forgot-identifier-hint'" aria-required="true" />
                <small v-if="fieldErrors.identifier" id="forgot-identifier-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.identifier }}</small>
                <small v-else id="forgot-identifier-hint" class="text-color-secondary">We'll send a reset link if an account exists.</small>
              </div>
              <div v-else-if="mode === 'temporary'" class="flex flex-column gap-2">
                <label for="temporary-new-password">New password</label>
                <Password input-id="temporary-new-password" v-model="password" toggle-mask placeholder="Create your personal password" :invalid="Boolean(fieldErrors.password)" :input-props="{ autocomplete: 'new-password', 'aria-invalid': fieldErrors.password ? 'true' : undefined, 'aria-describedby': fieldErrors.password ? 'temporary-new-password-error' : 'temporary-new-password-hint', 'aria-required': 'true' }" fluid />
                <small v-if="fieldErrors.password" id="temporary-new-password-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.password }}</small>
                <small v-else id="temporary-new-password-hint" class="text-color-secondary">Use at least 12 characters.</small>
                <label for="temporary-confirm-password">Confirm new password</label>
                <Password input-id="temporary-confirm-password" v-model="confirmation" toggle-mask :feedback="false" placeholder="Enter it again" :invalid="Boolean(fieldErrors.confirmation)" :input-props="{ autocomplete: 'new-password', 'aria-invalid': fieldErrors.confirmation ? 'true' : undefined, 'aria-describedby': fieldErrors.confirmation ? 'temporary-confirm-password-error' : undefined, 'aria-required': 'true' }" fluid />
                <small v-if="fieldErrors.confirmation" id="temporary-confirm-password-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.confirmation }}</small>
              </div>
              <div v-if="mode === 'reset' || mode === 'invite'" class="flex flex-column gap-2">
                <label for="auth-confirm-password">Confirm password</label>
                <Password input-id="auth-confirm-password" v-model="confirmation" toggle-mask :feedback="false" placeholder="Enter your password again" :invalid="Boolean(fieldErrors.confirmation)" :input-props="{ autocomplete: 'new-password', 'aria-invalid': fieldErrors.confirmation ? 'true' : undefined, 'aria-describedby': fieldErrors.confirmation ? 'auth-confirm-password-error' : undefined, 'aria-required': 'true' }" fluid />
                <small v-if="fieldErrors.confirmation" id="auth-confirm-password-error" class="text-red-700 text-xs" role="alert">{{ fieldErrors.confirmation }}</small>
              </div>
              <Button type="submit" :label="submitLabel" :loading="busy" class="w-full" />
            </form>

            <Divider class="my-1" />
            <div class="flex flex-column gap-1">
              <Button v-if="mode === 'reset' || mode === 'forgot'" label="Back to sign in" variant="link" class="align-self-start p-0" @click="setMode('login')" />
              <Button v-if="mode !== 'reset' && mode !== 'forgot' && mode !== 'temporary'" :label="mode === 'login' ? 'Have an invitation? Activate account' : 'Back to sign in'" variant="link" class="align-self-start p-0" @click="setMode(mode === 'login' ? 'invite' : 'login')" />
            </div>
            <small class="text-color-secondary">Problem with the ERP itself? Email <a :href="`mailto:${SUPPORT_EMAIL}`">{{ SUPPORT_EMAIL }}</a>. For admission, fee or exam questions, contact your institute office.</small>
          </div>
        </template>
      </Card>
    </section>
  </main>
</template>
