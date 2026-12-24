<script setup>
// One way to send from the college: its setting, its fee reminder message, and whether it is on.
defineProps({ label: { type: String, required: true }, icon: { type: String, required: true }, on: Boolean, notice: { type: String, default: '' } })
defineEmits(['open'])
</script>

<template>
  <section class="border-1 surface-border border-round p-3 mb-3" :aria-label="label">
    <div class="flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
      <span class="flex align-items-center gap-2 font-bold"><i :class="icon" aria-hidden="true" />{{ label }}</span>
      <Button :label="on ? 'Change' : 'Set up'" :aria-label="`${on ? 'Change' : 'Set up'} ${label}`" icon="pi pi-cog" size="small" severity="secondary" @click="$emit('open')" />
    </div>
    <Message v-if="notice" class="mb-2" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <div class="grid">
      <div class="col-12 md:col-3">
        <div class="text-color-secondary text-sm mb-1">Setting</div>
        <slot name="setting" />
      </div>
      <div class="col-12 md:col-6">
        <div class="text-color-secondary text-sm mb-1">Fee reminder message</div>
        <slot name="message" />
      </div>
      <div class="col-12 md:col-3">
        <div class="text-color-secondary text-sm mb-1">Status</div>
        <Tag :value="on ? `College ${label}: on` : `College ${label}: off`" :severity="on ? 'success' : 'secondary'" />
        <small v-if="!on" class="block mt-1 text-color-secondary">Turns on when the setting is saved.</small>
      </div>
    </div>
  </section>
</template>
