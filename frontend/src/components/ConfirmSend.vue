<script setup>
// Asks before a message leaves from the college account: nothing goes out on a single press.
const visible = defineModel('visible', { type: Boolean, required: true })
defineProps({
  title: { type: String, default: '' },
  text: { type: String, default: '' },
  example: { type: String, default: '' },
  sendLabel: { type: String, default: 'Send' },
})
const emit = defineEmits(['confirm'])
</script>

<template>
  <Dialog v-model:visible="visible" :header="title">
    <p class="mt-0" style="white-space: pre-line">{{ text }}</p>
    <div v-if="example">
      <div class="text-color-secondary text-sm mb-1">Example</div>
      <div class="surface-100 border-round p-2" style="white-space: pre-line">{{ example }}</div>
    </div>
    <template #footer>
      <Button label="Cancel" severity="secondary" autofocus @click="visible = false" />
      <Button :label="sendLabel" icon="pi pi-send" @click="visible = false; emit('confirm')" />
    </template>
  </Dialog>
</template>
