<script setup>
// The questions a row action may ask before it runs: a confirmation, a typed value, a next due date.
const dueDateVisible = defineModel('dueDateVisible', { type: Boolean, required: true })
const dueDate = defineModel('dueDate', { type: [Date, String], default: null })
const confirmVisible = defineModel('confirmVisible', { type: Boolean, required: true })
const promptVisible = defineModel('promptVisible', { type: Boolean, required: true })
const promptValue = defineModel('promptValue', { type: String, default: '' })
const promptReason = defineModel('promptReason', { type: String, default: '' })
defineProps({
  // The row and the action waiting for an answer.
  pending: { type: Object, default: null },
  confirmText: { type: String, default: '' },
  promptError: { type: String, default: '' },
  apiError: { type: String, default: '' },
  saving: { type: Boolean, default: false },
})
const emit = defineEmits(['submitDueDate', 'confirm', 'submitPrompt', 'cancel'])
</script>

<template>
  <Dialog v-model:visible="dueDateVisible" modal header="Set next due date" :style="{ width: 'min(520px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
    <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2 mb-3">
      <i class="pi pi-calendar" aria-hidden="true"></i><span>Choose a next due date for any balance created by this action. Leave blank to retain the account’s current date.</span>
    </div>
    <div class="flex flex-column gap-2 mb-3">
      <label for="row-action-due-date">Next due date</label>
      <DatePicker input-id="row-action-due-date" v-model="dueDate" date-format="dd/mm/yy" show-icon />
    </div>
    <Message v-if="apiError" severity="error" class="error-notice" :closable="false" role="alert">{{ apiError }}</Message>
    <div class="flex justify-content-end gap-2">
      <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="dueDateVisible = false"/>
      <Button :label="pending?.action.label || 'Continue'" icon="pi pi-check" type="button" :loading="saving" @click="emit('submitDueDate')"/>
    </div>
  </Dialog>

  <Dialog v-model:visible="confirmVisible" modal header="Confirm action" :style="{ width: 'min(560px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
    <div class="surface-100 border-round p-3 text-sm flex align-items-start gap-2 mb-3">
      <i class="pi pi-exclamation-triangle" aria-hidden="true"></i><span>{{ confirmText }}</span>
    </div>
    <div class="flex justify-content-end gap-2">
      <Button label="Cancel" severity="secondary" type="button" @click="confirmVisible = false; emit('cancel')"/>
      <Button label="Confirm and continue" icon="pi pi-check" type="button" @click="emit('confirm')"/>
    </div>
  </Dialog>

  <Dialog v-if="pending?.action.prompt" v-model:visible="promptVisible" modal :header="pending.action.prompt.title || 'Enter required information'" :style="{ width: 'min(560px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
    <form class="flex flex-column gap-3" novalidate @submit.prevent="emit('submitPrompt')">
      <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2">
        <i class="pi pi-info-circle" aria-hidden="true"></i><span>{{ pending?.action.prompt.message }}</span>
      </div>
      <p v-if="pending?.action.prompt.context" class="surface-100 border-round p-3 m-0">{{ pending.action.prompt.context(pending.row) }}</p>
      <div class="flex flex-column gap-2">
        <label for="row-action-prompt">{{ pending?.action.prompt.label || 'Value' }} <span v-if="pending?.action.prompt.required !== false" class="text-red-500">*</span></label>
        <InputText id="row-action-prompt" v-model="promptValue" :type="pending?.action.prompt.type || 'text'" :invalid="Boolean(promptError)" :maxlength="pending?.action.prompt.maxLength || 255" autofocus />
        <small v-if="promptError" class="text-red-500 text-xs" role="alert">{{ promptError }}</small>
      </div>
      <div v-if="pending?.action.prompt.reason" class="flex flex-column gap-2">
        <label for="row-action-reason">{{ pending.action.prompt.reason.label || 'Reason' }} <span class="text-red-500">*</span></label>
        <InputText id="row-action-reason" v-model="promptReason" maxlength="500" />
      </div>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" @click="promptVisible = false; emit('cancel')"/>
        <Button label="Continue" icon="pi pi-check" type="submit"/>
      </div>
    </form>
  </Dialog>
</template>
