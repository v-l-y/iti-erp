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
  promptReasonError: { type: String, default: '' },
  // An error from the request itself: shown inside the dialog that is still open, so the answer is not lost.
  dialogError: { type: String, default: '' },
  saving: { type: Boolean, default: false },
})
const emit = defineEmits(['submitDueDate', 'confirm', 'submitPrompt', 'cancel'])
</script>

<template>
  <Dialog v-model:visible="dueDateVisible" header="Set next due date">
    <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2 mb-3">
      <i class="pi pi-calendar" aria-hidden="true"></i><span>Choose a next due date for any balance created by this action. Leave blank to retain the account’s current date.</span>
    </div>
    <div class="flex flex-column gap-2 mb-3">
      <label for="row-action-due-date">Next due date</label>
      <DatePicker input-id="row-action-due-date" v-model="dueDate" date-format="dd/mm/yy" show-icon />
    </div>
    <Message v-if="dialogError" severity="error" class="error-notice" :closable="false" role="alert">{{ dialogError }}</Message>
    <template #footer>
      <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="dueDateVisible = false"/>
      <Button :label="pending?.action.label || 'Continue'" icon="pi pi-check" type="button" :loading="saving" @click="emit('submitDueDate')"/>
    </template>
  </Dialog>

  <Dialog v-model:visible="confirmVisible" :header="pending?.action.label || 'Confirm'">
    <div class="surface-100 border-round p-3 text-sm flex align-items-start gap-2 mb-3">
      <i class="pi pi-exclamation-triangle" aria-hidden="true"></i><span>{{ confirmText }}</span>
    </div>
    <Message v-if="dialogError" severity="error" class="error-notice" :closable="false" role="alert">{{ dialogError }}</Message>
    <template #footer>
      <Button label="Go back" severity="secondary" type="button" :disabled="saving" @click="confirmVisible = false; emit('cancel')"/>
      <Button :label="pending?.action.label || 'Confirm'" icon="pi pi-check" :severity="pending?.action.danger ? 'danger' : undefined" type="button" :loading="saving" :disabled="saving" @click="emit('confirm')"/>
    </template>
  </Dialog>

  <Dialog v-if="pending?.action.prompt" v-model:visible="promptVisible" :header="pending.action.prompt.title || pending.action.label">
    <form id="row-action-form" class="flex flex-column gap-3" novalidate @submit.prevent="emit('submitPrompt')">
      <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2">
        <i class="pi pi-info-circle" aria-hidden="true"></i><span>{{ pending?.action.prompt.message }}</span>
      </div>
      <p v-if="pending?.action.prompt.context" class="surface-100 border-round p-3 m-0">{{ pending.action.prompt.context(pending.row) }}</p>
      <div class="flex flex-column gap-2">
        <label for="row-action-prompt">{{ pending?.action.prompt.label || 'Value' }} <span v-if="pending?.action.prompt.required !== false" class="text-red-700">*</span></label>
        <InputText id="row-action-prompt" v-model="promptValue" :type="pending?.action.prompt.type || 'text'" :invalid="Boolean(promptError)" :aria-invalid="promptError ? 'true' : undefined" :aria-describedby="promptError ? 'row-action-prompt-error' : undefined" :maxlength="pending?.action.prompt.maxLength || 255" :disabled="saving" autofocus />
        <small v-if="promptError" id="row-action-prompt-error" class="text-red-700 text-xs" role="alert">{{ promptError }}</small>
      </div>
      <div v-if="pending?.action.prompt.reason" class="flex flex-column gap-2">
        <label for="row-action-reason">{{ pending.action.prompt.reason.label || 'Reason' }} <span class="text-red-700">*</span></label>
        <InputText id="row-action-reason" v-model="promptReason" maxlength="500" :invalid="Boolean(promptReasonError)" :aria-invalid="promptReasonError ? 'true' : undefined" :aria-required="pending?.action.prompt.reason ? 'true' : undefined" :aria-describedby="promptReasonError ? 'row-action-reason-error' : undefined" :disabled="saving" />
        <small v-if="promptReasonError" id="row-action-reason-error" class="text-red-700 text-xs" role="alert">{{ promptReasonError }}</small>
      </div>
      <Message v-if="dialogError" severity="error" class="error-notice" :closable="false" role="alert">{{ dialogError }}</Message>
    </form>
    <template #footer>
      <Button label="Go back" severity="secondary" type="button" :disabled="saving" @click="promptVisible = false; emit('cancel')"/>
      <Button label="Continue" icon="pi pi-check" type="submit" form="row-action-form" :loading="saving" :disabled="saving"/>
    </template>
  </Dialog>
</template>
