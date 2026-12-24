<script setup>
// Shown in place of data that could not be loaded, so nothing on the screen passes for "there is none".
defineProps({ message: { type: String, required: true } })
defineEmits(['retry'])
</script>

<template>
  <Message severity="error" class="error-notice" :closable="false" role="alert">
    <span class="flex flex-wrap align-items-center gap-2">
      <span class="flex-1">{{ message }}</span>
      <Button label="Retry" icon="pi pi-refresh" size="small" severity="secondary" type="button" @click="$emit('retry')" />
    </span>
  </Message>
</template>
