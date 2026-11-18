<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
const route = useRoute()
const mode = ref('login')
const email = ref('')
const password = ref('')
const visible = ref(false)
const hasError = computed(() => route.query.backend === 'unavailable')
</script>

<template>
  <main class="auth-page">
    <div class="auth-aside">
      <div class="auth-mark"><span class="brand-icon" aria-hidden="true">I</span><strong>ITI ERP</strong></div>
      <div class="auth-message">
        <p class="eyebrow">Multi-Institute ERP</p>
        <h1>One workspace.<br />Every institute operation.</h1>
        <p>Secure institute management, academic planning and fee operations — built around role-based access.</p>
      </div>
      <small>Frontend UI preview · Bihar private ITI institutes</small>
    </div>
    <div class="auth-main">
      <section class="auth-form-panel" aria-labelledby="auth-title">
        <div class="mobile-auth-logo">ITI ERP</div>
        <span class="auth-badge">Secure access</span>
        <h2 id="auth-title">{{ mode === 'login' ? 'Welcome back' : mode === 'reset' ? 'Reset your password' : 'Activate invitation' }}</h2>
        <p class="page-subtitle">{{ mode === 'login' ? 'Sign in to manage your institute workspace.' : mode === 'reset' ? 'Password recovery will be available after backend integration.' : 'Account activation requires a verified invitation.' }}</p>
        <div v-if="hasError" class="notice" role="status">Authentication service is unavailable or returned an unexpected response.</div>
        <div class="notice" role="status">Interface preview only. Authentication is not connected; no credentials are submitted or stored.</div>
        <form @submit.prevent>
          <div class="form-field">
            <label for="auth-email">Email address</label>
            <input id="auth-email" v-model="email" type="email" autocomplete="email" placeholder="name@institute.edu.in" />
          </div>
          <div v-if="mode === 'login'" class="form-field">
            <div class="label-row"><label for="auth-password">Password</label><button class="text-action" type="button" @click="mode = 'reset'">Forgot password?</button></div>
            <div class="password-wrap">
              <input id="auth-password" v-model="password" :type="visible ? 'text' : 'password'" autocomplete="current-password" placeholder="Enter your password" />
              <button class="password-toggle" type="button" :aria-label="visible ? 'Hide password' : 'Show password'" @click="visible = !visible">{{ visible ? 'Hide' : 'Show' }}</button>
            </div>
          </div>
          <button type="submit" class="button button-primary auth-submit" disabled :title="'Authentication API not yet implemented'">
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
