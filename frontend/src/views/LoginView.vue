<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()
const mode = ref('login')
const email = ref('')
const password = ref('')
const token = ref('')
const visible = ref(false)
const hasError = computed(() => route.query.backend === 'unavailable')
const title = computed(() => ({ login: 'Welcome back', reset: 'Reset your password', invite: 'Activate your account' }[mode.value]))
const description = computed(() => ({
  login: 'Sign in to manage your institute workspace.',
  reset: 'Enter your account email. Password recovery will be enabled with the authentication service.',
  invite: 'Use the invitation sent by your institute to activate your account.',
}[mode.value]))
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
        <div class="notice" role="status">Preview only. Credentials and account actions are not submitted.</div>
        <form @submit.prevent>
          <div class="form-field">
            <label for="auth-email">Email address</label>
            <input id="auth-email" v-model="email" type="email" autocomplete="email" placeholder="name@institute.edu.in" required />
          </div>
          <div v-if="mode === 'invite'" class="form-field">
            <label for="invite-token">Invitation code</label>
            <input id="invite-token" v-model="token" type="text" autocomplete="one-time-code" placeholder="Enter invitation code" required />
          </div>
          <div v-if="mode !== 'reset'" class="form-field">
            <div class="label-row">
              <label for="auth-password">{{ mode === 'invite' ? 'Create password' : 'Password' }}</label>
              <button v-if="mode === 'login'" class="text-action" type="button" @click="mode = 'reset'">Forgot password?</button>
            </div>
            <div class="password-wrap">
              <input id="auth-password" v-model="password" :type="visible ? 'text' : 'password'" :autocomplete="mode === 'invite' ? 'new-password' : 'current-password'" placeholder="Enter your password" required />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
          </div>
          <button type="submit" class="button button-primary auth-submit" disabled title="Authentication API is not implemented">
            {{ mode === 'login' ? 'Sign in' : mode === 'reset' ? 'Send reset link' : 'Activate account' }}
          </button>
        </form>
        <div class="auth-switch">
          <button type="button" class="text-action" @click="mode = mode === 'login' ? 'invite' : 'login'">
            {{ mode === 'login' ? 'Have an invitation? Activate account' : 'Back to sign in' }}
          </button>
        </div>
      </section>
    </div>
  </main>
</template>
