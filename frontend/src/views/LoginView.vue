<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiLogin, apiMutate, apiPost } from '../lib/api'
import { refreshSession } from '../lib/session'

const route = useRoute()
const router = useRouter()
// A signed-in Administrator who still has the temporary password is sent here to replace it first.
const mode = ref(route.query.password === 'change' ? 'temporary' : 'login')
const identifier = ref('')
const password = ref('')
const confirmation = ref('')
const token = ref('')
const visible = ref(false)
const busy = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const hasError = computed(() => route.query.backend === 'unavailable')
const title = computed(() => ({ login: 'Welcome back', reset: 'Reset your password', invite: 'Activate your account', temporary: 'Change temporary password' }[mode.value]))
const description = computed(() => ({
  login: 'Sign in to manage your institute workspace.',
  reset: 'Contact the ERP developer and provide your account email or username. Enter the one-time reset token they issue, then choose a new password.',
  invite: 'Use the invitation sent by your institute to activate your account.',
  temporary: 'Set a personal password to finish activating your Administrator access.',
}[mode.value]))

const resetLink = new URLSearchParams(window.location.hash.slice(1)).get('reset_token')
if (resetLink) {
  mode.value = 'reset'
  token.value = resetLink
  window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`)
}

async function submit() {
  busy.value = true
  errorMessage.value = ''
  successMessage.value = ''
  try {
    if (mode.value === 'login') {
      const login = await apiLogin(identifier.value, password.value)
      if (login.user?.must_change_password) {
        password.value = ''
        mode.value = 'temporary'
        return
      }
      if (!await refreshSession()) throw new Error('Signed in, but the session could not be loaded. Check institute access and try again.')
      await router.replace('/app')
    } else if (mode.value === 'temporary') {
      if (password.value !== confirmation.value) throw new Error('The new passwords do not match.')
      await apiMutate('/api/auth/change-temporary-password', { new_password: password.value })
      password.value = ''
      confirmation.value = ''
      identifier.value = ''
      mode.value = 'login'
      if (route.query.password) await router.replace({ path: '/login' })
      successMessage.value = 'Password updated. Sign in with your new password.'
    } else if (mode.value === 'invite') {
      if (password.value !== confirmation.value) throw new Error('The passwords do not match.')
      await apiPost('/api/auth/activate', { token: token.value.trim(), password: password.value })
      mode.value = 'login'
      password.value = ''
      token.value = ''
      successMessage.value = 'Account activated. Sign in with your new password.'
    } else {
      if (password.value !== confirmation.value) throw new Error('The passwords do not match.')
      await apiPost('/api/auth/password-reset', { token: token.value.trim(), password: password.value })
      mode.value = 'login'
      password.value = ''
      token.value = ''
      successMessage.value = 'Password updated. Sign in with your new password.'
    }
  } catch (error) {
    errorMessage.value = error.message || 'The request could not be completed.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="auth-page">
    <div class="auth-aside">
      <div class="auth-mark"><span class="brand-icon" aria-hidden="true">I</span><strong>ITI ERP</strong></div>
      <div class="auth-message">
        <p class="eyebrow">Multi-Institute ERP</p>
        <h1>One workspace.<br />Every institute operation.</h1>
        <p>Secure institute management, academic planning and fee operations, organized by role.</p>
      </div>
      <small>Bihar private ITI institutes</small>
    </div>
    <div class="auth-main">
      <section class="auth-form-panel" aria-labelledby="auth-title">
        <div class="mobile-auth-logo">ITI ERP</div>
        <span class="auth-badge">Secure access</span>
        <h2 id="auth-title">{{ title }}</h2>
        <p class="page-subtitle">{{ description }}</p>
        <div v-if="hasError" class="notice" role="status">Authentication service is unavailable or returned an unexpected response.</div>
        <div v-if="successMessage" class="notice success-notice" role="status">{{ successMessage }}</div>
        <div v-if="errorMessage" class="notice error-notice" role="alert">{{ errorMessage }}</div>
        <form @submit.prevent="submit">
          <div v-if="mode === 'login'" class="form-field">
            <label for="auth-identifier">Username or email</label>
            <input id="auth-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter username or email" required />
          </div>
          <div v-if="mode === 'invite' || mode === 'reset'" class="form-field">
            <label for="invite-token">{{ mode === 'invite' ? 'Invitation code' : 'Password reset code' }}</label>
            <input id="invite-token" v-model="token" type="text" autocomplete="one-time-code" placeholder="Enter one-time code" required />
          </div>
          <div v-if="mode !== 'temporary'" class="form-field">
            <div class="label-row">
              <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
            </div>
            <div class="password-wrap">
              <input id="auth-password" v-model="password" :type="visible ? 'text' : 'password'" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" :placeholder="mode === 'login' ? 'Enter your password' : 'Create a password'" required :minlength="mode === 'login' ? undefined : 12" />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
            <small v-if="mode !== 'login'" class="field-hint">Use at least 12 characters.</small>
            <button v-if="mode === 'login'" class="text-action forgot-link" type="button" @click="mode = 'reset'">Forgot password?</button>
          </div>
          <div v-else-if="mode === 'temporary'" class="form-field">
            <label for="temporary-new-password">New password</label>
            <input id="temporary-new-password" v-model="password" type="password" autocomplete="new-password" placeholder="Create your personal password" minlength="12" required />
            <small class="field-hint">Use at least 12 characters.</small>
            <label for="temporary-confirm-password">Confirm new password</label>
            <input id="temporary-confirm-password" v-model="confirmation" type="password" autocomplete="new-password" placeholder="Enter it again" minlength="12" required />
          </div>
          <div v-if="mode === 'reset' || mode === 'invite'" class="form-field">
            <label for="auth-confirm-password">Confirm password</label>
            <input id="auth-confirm-password" v-model="confirmation" type="password" autocomplete="new-password" placeholder="Enter your password again" minlength="12" required />
          </div>
          <button type="submit" class="button button-primary auth-submit" :disabled="busy">
            {{ mode === 'login' ? 'Sign in' : mode === 'reset' || mode === 'temporary' ? 'Update password' : 'Activate account' }}
          </button>
        </form>
        <div class="auth-switch">
          <button v-if="mode === 'reset'" type="button" class="text-action" @click="mode = 'login'">Back to sign in</button>
          <button v-if="mode !== 'reset' && mode !== 'temporary'" type="button" class="text-action" @click="mode = mode === 'login' ? 'invite' : 'login'">
            {{ mode === 'login' ? 'Have an invitation? Activate account' : 'Back to sign in' }}
          </button>
        </div>
      </section>
    </div>
  </main>
</template>
