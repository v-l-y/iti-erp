<script setup>
import { computed, nextTick, ref } from 'vue'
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

async function submit() {
  busy.value = true
  errorMessage.value = ''
  successMessage.value = ''
  try {
    if (mode.value === 'login') {
      const login = await apiLogin(identifier.value, password.value)
      if (login.user?.must_change_password) {
        setMode('temporary')
        return
      }
      if (!await refreshSession()) throw new Error('Signed in, but the session could not be loaded. Check institute access and try again.')
      await router.replace('/app')
    } else if (mode.value === 'temporary') {
      if (password.value !== confirmation.value) throw new Error('The new passwords do not match.')
      await apiMutate('/api/auth/change-temporary-password', { new_password: password.value })
      setMode('login')
      identifier.value = ''
      if (route.query.password) await router.replace({ path: '/login' })
      successMessage.value = 'Password updated. Sign in with your new password.'
    } else if (mode.value === 'invite') {
      if (password.value !== confirmation.value) throw new Error('The passwords do not match.')
      await apiPost('/api/auth/activate', { token: token.value.trim(), password: password.value })
      setMode('login')
      successMessage.value = 'Account activated. Sign in with your new password.'
    } else if (mode.value === 'forgot') {
      if (!identifier.value.trim()) throw new Error('Enter your email, username or mobile number.')
      await apiPost('/api/auth/forgot-password', { identifier: identifier.value.trim() })
      setMode('login')
      identifier.value = ''
      successMessage.value = 'If an account exists, a reset link has been sent.'
    } else {
      if (password.value !== confirmation.value) throw new Error('The passwords do not match.')
      await apiPost('/api/auth/password-reset', { token: token.value.trim(), password: password.value })
      setMode('login')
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

            <form class="flex flex-column gap-3" @submit.prevent="submit">
              <div v-if="mode === 'login'" class="flex flex-column gap-2">
                <label for="auth-identifier">Email, username or mobile number</label>
                <InputText id="auth-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter email, username or mobile number" required />
              </div>
              <div v-if="mode === 'invite' || mode === 'reset'" class="flex flex-column gap-2">
                <label for="invite-token">{{ mode === 'invite' ? 'Invitation code' : 'Password reset code' }}</label>
                <InputText id="invite-token" v-model="token" type="text" autocomplete="one-time-code" placeholder="Enter one-time code" required />
              </div>
              <div v-if="mode !== 'temporary' && mode !== 'forgot'" class="flex flex-column gap-2">
                <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
                <Password
                  input-id="auth-password"
                  v-model="password"
                  :feedback="mode === 'login' ? false : undefined"
                  toggle-mask
                  :placeholder="mode === 'login' ? 'Enter your password' : 'Create a password'"
                  :input-props="{ autocomplete: mode === 'login' ? 'current-password' : 'new-password', minlength: mode === 'login' ? undefined : 12 }"
                  required
                  fluid
                />
                <small v-if="mode !== 'login'" class="text-color-secondary">Use at least 12 characters.</small>
                <Button v-if="mode === 'login'" label="Forgot password?" variant="link" class="align-self-start p-0" @click="setMode('forgot')" />
              </div>
              <div v-if="mode === 'forgot'" class="flex flex-column gap-2">
                <label for="forgot-identifier">Email, username or mobile number</label>
                <InputText id="forgot-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter your email, username or mobile number" required />
                <small class="text-color-secondary">We'll send a reset link if an account exists.</small>
              </div>
              <div v-else-if="mode === 'temporary'" class="flex flex-column gap-2">
                <label for="temporary-new-password">New password</label>
                <Password input-id="temporary-new-password" v-model="password" toggle-mask placeholder="Create your personal password" :input-props="{ autocomplete: 'new-password', minlength: 12 }" required fluid />
                <small class="text-color-secondary">Use at least 12 characters.</small>
                <label for="temporary-confirm-password">Confirm new password</label>
                <Password input-id="temporary-confirm-password" v-model="confirmation" toggle-mask :feedback="false" placeholder="Enter it again" :input-props="{ autocomplete: 'new-password', minlength: 12 }" required fluid />
              </div>
              <div v-if="mode === 'reset' || mode === 'invite'" class="flex flex-column gap-2">
                <label for="auth-confirm-password">Confirm password</label>
                <Password input-id="auth-confirm-password" v-model="confirmation" toggle-mask :feedback="false" placeholder="Enter your password again" :input-props="{ autocomplete: 'new-password', minlength: 12 }" required fluid />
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
