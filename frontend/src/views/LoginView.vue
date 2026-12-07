<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiLogin, apiMutate, apiPost } from '../lib/api'
import { refreshSession } from '../lib/session'

const route = useRoute()
const router = useRouter()
// A signed-in Administrator who still has the temporary password is sent here to replace it first.
// Student login mode is triggered by ?mode=student query param.
const mode = ref(route.query.password === 'change' ? 'temporary' : (route.query.mode === 'student' ? 'student' : 'login'))
const identifier = ref('')
const password = ref('')
const confirmation = ref('')
const token = ref('')
const visible = ref(false)
const busy = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const hasError = computed(() => route.query.backend === 'unavailable' || route.query.error === 'student_only')
const title = computed(() => ({ login: 'Welcome back', reset: 'Reset your password', forgot: 'Reset your password', invite: 'Activate your account', temporary: 'Change temporary password', student: 'Student Portal' }[mode.value]))
const description = computed(() => ({
  login: 'Sign in to manage your institute workspace.',
  reset: 'Enter the one-time reset token you received by email, then choose a new password.',
  forgot: 'Enter your email or username to receive a password reset link.',
  invite: 'Use the invitation sent by your institute to activate your account.',
  temporary: 'Set a personal password to finish activating your Administrator access.',
  student: 'Sign in to view your admission, fees, exam results and certificates.',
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
    } else if (mode.value === 'student') {
      if (!identifier.value.trim() || !password.value.trim()) throw new Error('Email/mobile and password are required.')
      const login = await apiPost('/api/student/login', { identifier: identifier.value.trim(), password: password.value })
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
    } else if (mode.value === 'forgot') {
      if (!identifier.value.trim()) throw new Error('Enter your email or username.')
      await apiPost('/api/auth/forgot-password', { identifier: identifier.value.trim() })
      mode.value = 'login'
      identifier.value = ''
      successMessage.value = 'If an account exists, a reset link has been sent.'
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
        <div v-if="route.query.error === 'student_only'" class="notice error-notice" role="alert">
          <i class="pi pi-exclamation-triangle"></i>
          This area is for students only. Please sign in with your student credentials.
          <button class="p-button p-button-sm p-button-text ml-2" @click="mode = 'student'">Switch to Student Login</button>
        </div>
        <div v-else-if="hasError" class="notice" role="status">Authentication service is unavailable or returned an unexpected response.</div>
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
          <div v-if="mode !== 'temporary' && mode !== 'forgot' && mode !== 'student'" class="form-field">
            <div class="label-row">
              <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
            </div>
            <div class="password-wrap">
              <input id="auth-password" v-model="password" :type="visible ? 'text' : 'password'" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" :placeholder="mode === 'login' ? 'Enter your password' : 'Create a password'" required :minlength="mode === 'login' ? undefined : 12" />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
            <small v-if="mode !== 'login'" class="field-hint">Use at least 12 characters.</small>
            <button v-if="mode === 'login'" class="text-action forgot-link" type="button" @click="mode = 'forgot'">Forgot password?</button>
          </div>
          <div v-if="mode === 'student'" class="form-field">
            <div class="label-row">
              <label for="student-password">Password</label>
            </div>
            <div class="password-wrap">
              <input id="student-password" v-model="password" :type="visible ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" required />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
          </div>
          <div v-if="mode === 'forgot'" class="form-field">
            <label for="forgot-identifier">Email or username</label>
            <input id="forgot-identifier" v-model="identifier" type="text" autocomplete="username" placeholder="Enter your email or username" required />
            <small class="field-hint">We'll send a reset link if an account exists.</small>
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
          <button v-if="mode === 'reset' || mode === 'forgot' || mode === 'student'" type="button" class="text-action" @click="mode = 'login'">Back to sign in</button>
          <button v-if="mode !== 'reset' && mode !== 'forgot' && mode !== 'student' && mode !== 'temporary'" type="button" class="text-action" @click="mode = mode === 'login' ? 'invite' : 'login'">
            {{ mode === 'login' ? 'Have an invitation? Activate account' : 'Back to sign in' }}
          </button>
          <button v-if="mode === 'login'" type="button" class="text-action" @click="mode = 'student'">
            Student? Sign in to portal
          </button>
        </div>
      </section>
    </div>
  </main>
</template>
