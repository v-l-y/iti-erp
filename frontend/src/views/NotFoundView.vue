<script setup>
import { useRouter } from 'vue-router'

const router = useRouter()
function goHome() { router.push('/app') }
</script>

<template>
  <main class="flex align-items-center justify-content-center min-h-screen p-4">
    <Card class="w-full text-center" style="max-width: 28rem;">
      <template #content>
        <i class="pi pi-map text-4xl text-color-secondary" aria-hidden="true"></i>
        <h1 class="mt-3 mb-2 text-2xl font-bold">Page not found</h1>
        <p class="mt-0 text-color-secondary">The page you are looking for does not exist.</p>
        <Button as="a" href="/app" label="Return to workspace" icon="pi pi-arrow-left" @click.prevent="goHome" />
      </template>
    </Card>
  </main>
</template>
