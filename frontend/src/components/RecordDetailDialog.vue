<script setup>
// Read-only details of one record: an optional summary, then one table for each list it carries.
import { computed } from 'vue'
import { columnTitle, formatDetail, humanize } from '../lib/recordText'

const visible = defineModel('visible', { type: Boolean, required: true })
const props = defineProps({
  title: { type: String, default: '' },
  summaryTitle: { type: String, default: '' },
  record: { type: Object, default: null },
  followUps: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['retry'])
const sections = computed(() => Object.entries(props.record || {}).filter(([, rows]) => Array.isArray(rows)))
// Detail dialogs hide internal record numbers.
const detailKeys = row => Object.keys(row).filter(key => !/(^id$|_id$|^version_no$)/.test(key))
</script>

<template>
  <Dialog v-model:visible="visible" :header="title" size="large">
    <LoadingState v-if="loading" />
    <template v-else-if="error">
      <Message severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      <Button label="Retry" icon="pi pi-refresh" type="button" severity="secondary" size="small" @click="emit('retry')" />
    </template>
    <div v-else-if="record" class="flex flex-column gap-3">
      <div v-if="followUps.length" class="flex flex-wrap gap-2">
        <Button v-for="item in followUps" :key="item.label" :label="item.label" :icon="item.icon" :severity="item.severity || 'secondary'" size="small" type="button" @click="item.open" />
      </div>
      <section v-if="record.account" class="flex flex-column gap-2">
        <h3 class="m-0 text-lg font-bold">{{ summaryTitle }}</h3>
        <dl class="grid m-0">
          <div v-for="key in detailKeys(record.account)" :key="key" class="col-12 md:col-6 flex flex-column">
            <dt class="text-color-secondary text-sm">{{ columnTitle(key) }}</dt>
            <dd class="m-0 font-medium">{{ formatDetail(key, record.account[key]) }}</dd>
          </div>
        </dl>
      </section>
      <slot :record="record" />
      <section v-for="([name,rows]) in sections" :key="name" class="flex flex-column gap-2">
        <h3 class="m-0 text-lg font-bold">{{ humanize(name) }} <span class="text-color-secondary">({{ rows.length }})</span></h3>
        <DataTable v-if="rows.length" :value="rows">
          <Column v-for="column in detailKeys(rows[0])" :key="column" :field="column" :header="columnTitle(column)" />
        </DataTable>
        <p v-else class="text-color-secondary text-sm m-0">No {{ humanize(name).toLocaleLowerCase() }} recorded yet.</p>
      </section>
    </div>
  </Dialog>
</template>
