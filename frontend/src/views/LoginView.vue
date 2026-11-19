<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiLogin, apiPost } from '../lib/api'
import { refreshSession } from '../lib/session'

const route = useRoute()
const router = useRouter()
const mode = ref('login')
const email = ref('')
const password = ref('')
const token = ref('')
const visible = ref(false)
const busy = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const hasError = computed(() => route.query.backend === 'unavailable')
const title = computed(() => ({ login: 'Welcome back', reset: 'Reset your password', invite: 'Activate your account' }[mode.value]))
const description = computed(() => ({
  login: 'Sign in to manage your institute workspace.',
  reset: 'Use the one-time reset code delivered by your trusted administrator and choose a new password.',
  invite: 'Use the invitation sent by your institute to activate your account.',
}[mode.value]))
async function submit() {
  busy.value = true
  errorMessage.value = ''
  successMessage.value = ''
  try {
    if (mode.value === 'login') {
      await apiLogin(email.value, password.value)
      if (!await refreshSession()) throw new Error('Signed in, but the session could not be loaded. Check institute access and try again.')
      await router.replace('/app')
    } else if (mode.value === 'invite') {
      await apiPost('/api/auth/activate', { token: token.value.trim(), password: password.value })
      mode.value = 'login'
      password.value = ''
      token.value = ''
      successMessage.value = 'Account activated. Sign in with your new password.'
    } else {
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
            <label for="auth-email">Email address</label>
            <input id="auth-email" v-model="email" type="email" autocomplete="email" placeholder="name@institute.edu.in" required />
          </div>
          <div v-if="mode !== 'login'" class="form-field">
            <label for="invite-token">{{ mode === 'invite' ? 'Invitation code' : 'Password reset code' }}</label>
            <input id="invite-token" v-model="token" type="text" autocomplete="one-time-code" placeholder="Enter one-time code" required />
          </div>
          <div class="form-field">
            <div class="label-row">
              <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
              <button v-if="mode === 'login'" class="text-action" type="button" @click="mode = 'reset'">Forgot password?</button>
            </div>
            <div class="password-wrap">
              <input id="auth-password" v-model="password" :type="visible ? 'text' : 'password'" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" :placeholder="mode === 'login' ? 'Enter your password' : 'Create a password'" required :minlength="mode === 'login' ? undefined : 12" />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
            <small v-if="mode !== 'login'" class="field-hint">Use at least 12 characters.</small>
          </div>
          <button type="submit" class="button button-primary auth-submit" :disabled="busy">
            {{ mode === 'login' ? 'Sign in' : mode === 'reset' ? 'Update password' : 'Activate account' }}
          </button>
        </form>
        <div class="auth-switch">
          <button v-if="mode === 'reset'" type="button" class="text-action" @click="mode = 'login'">Back to sign in</button>
          <button v-if="mode !== 'reset'" type="button" class="text-action" @click="mode = mode === 'login' ? 'invite' : 'login'">
            {{ mode === 'login' ? 'Have an invitation? Activate account' : 'Back to sign in' }}
          </button>
        </div>
      </section>
    </div>
  </main>
</template>
