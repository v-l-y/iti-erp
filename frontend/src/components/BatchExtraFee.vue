<script setup>
// One extra fee (I-card, supplementary exam) for the chosen trainees of a batch, added together or not at all.
import { computed, onMounted, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'
import { rupee } from '../lib/datetime'

defineProps({ disabled: Boolean })
const base = computed(() => `/api/institutes/${session.activeInstitute?.id}`)
const batches = ref([])
const heads = ref([])
const batchId = ref(null)
const headId = ref(null)
const amount = ref(null)
const note = ref('')
const accounts = ref([])
const chosen = ref([])
const loading = ref(false)
const sending = ref(false)
const reviewing = ref(false)
const error = ref('')
const success = ref('')
const head = computed(() => heads.value.find(item => item.id === headId.value))
const ready = computed(() => head.value && Number(amount.value) > 0 && chosen.value.length)
const names = computed(() => chosen.value.length === 1 ? '1 trainee' : `${chosen.value.length} trainees`)

onMounted(async () => {
  if (!session.activeInstitute?.id) return
  try {
    const [batchList, headList] = await Promise.all([apiGet(`${base.value}/batches`), apiGet(`${base.value}/fee-heads?scope=additional`)])
    batches.value = (batchList.data || []).filter(item => item.status !== 'CANCELLED').map(item => ({ ...item, label: `${item.batch_code} · ${item.trade_name}` }))
    heads.value = (headList.data || []).filter(item => item.status === 'ACTIVE')
  } catch (cause) {
    error.value = cause.message
  }
})
watch(batchId, async id => {
  accounts.value = []
  chosen.value = []
  error.value = success.value = ''
  if (!id) return
  loading.value = true
  try {
    const result = await apiGet(`${base.value}/fee-accounts?limit=100&offset=0&account_status=OPEN&batch_id=${id}`)
    if (batchId.value !== id) return
    accounts.value = result.data || []
    chosen.value = [...accounts.value]
  } catch (cause) {
    if (batchId.value === id) error.value = cause.message
  } finally {
    if (batchId.value === id) loading.value = false
  }
})

async function submit() {
  sending.value = true
  error.value = success.value = ''
  try {
    const result = await apiMutate(`${base.value}/fee-accounts/extra-fees`, { account_ids: chosen.value.map(row => Number(row.id)), fee_head_id: headId.value, amount: Number(amount.value).toFixed(2), note: note.value.trim() })
    success.value = `${result.head_name} of ${rupee(result.amount)} added to ${result.added} trainee${result.added === 1 ? '' : 's'}.${result.already_had ? ` ${result.already_had} already had it.` : ''} Use Record payment to take the money.`
    amount.value = null
    note.value = ''
    chosen.value = []
  } catch (cause) {
    // The same list can be sent again safely: a trainee who already has this fee is left out.
    error.value = cause.code === 'NETWORK_ERROR' ? 'The server did not answer. Send the same list again; nobody is charged twice.' : cause.message
  } finally {
    reviewing.value = false
    sending.value = false
  }
}
</script>

<template>
  <Card>
    <template #title>Batch extra fee</template>
    <template #content>
      <p class="mt-0 text-color-secondary">One fee outside the fee structure for several trainees of a batch, for example an I-card or a supplementary exam. Untick those who should not get it.</p>
      <Message v-if="error" severity="error" class="error-notice mb-3" :closable="false" role="alert">{{ error }}</Message>
      <Message v-if="success" severity="success" class="mb-3" :closable="false" role="status">{{ success }}</Message>
      <div class="grid">
        <div class="col-12 md:col-6 flex flex-column gap-2">
          <label id="extra-batch-label">Batch *</label>
          <Select v-model="batchId" aria-labelledby="extra-batch-label" :options="batches" option-label="label" option-value="id" filter empty-message="No batch yet" fluid />
        </div>
        <div class="col-12 md:col-6 flex flex-column gap-2">
          <label id="extra-head-label">Fee head *</label>
          <Select v-model="headId" aria-labelledby="extra-head-label" :options="heads" option-label="head_name" option-value="id" empty-message="The Principal adds it first under Fees, Additional fee heads" fluid />
          <small class="text-color-secondary">Do not use this to charge more than the DGT training fee.</small>
        </div>
        <div class="col-12 md:col-6 flex flex-column gap-2">
          <label for="extra-amount">Amount for each trainee (₹) *</label>
          <InputNumber v-model="amount" input-id="extra-amount" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" fluid />
        </div>
        <div class="col-12 md:col-6 flex flex-column gap-2">
          <label for="extra-note">Note</label>
          <InputText id="extra-note" v-model="note" maxlength="100" />
          <small class="text-color-secondary">Optional, shown with the fee, for example July 2026 exam. The same fee with the same note is added to a trainee only once here.</small>
        </div>
      </div>
      <DataTable v-if="batchId" v-model:selection="chosen" :value="accounts" data-key="id" :loading="loading" :paginator="false" class="mt-3">
        <Column selection-mode="multiple" style="width: 3rem" />
        <Column field="full_name" header="Trainee" />
        <Column field="application_number" header="Application Number" />
        <Column header="Balance Now"><template #body="{ data }">{{ rupee(data.balance) }}</template></Column>
        <template #empty>No trainee of this batch has an open fee account.</template>
      </DataTable>
      <div class="flex flex-wrap align-items-center gap-2 mt-3">
        <Button label="Check and continue" icon="pi pi-arrow-right" icon-pos="right" :disabled="disabled || !ready" @click="reviewing = true" />
        <span class="text-color-secondary">{{ names }} chosen</span>
      </div>
    </template>
  </Card>
  <Dialog v-model:visible="reviewing" :closable="!sending" :close-on-escape="!sending" header="Add this fee?" size="small">
    <p class="mt-0">{{ head?.head_name }}{{ note.trim() ? ` - ${note.trim()}` : '' }}: {{ rupee(amount) }} for each of {{ names }}, {{ rupee(Number(amount) * chosen.length) }} in all.</p>
    <template #footer>
      <Button label="Back" severity="secondary" :disabled="sending" @click="reviewing = false" />
      <Button :label="`Add to ${names}`" icon="pi pi-check" :loading="sending" @click="submit" />
    </template>
  </Dialog>
</template>
