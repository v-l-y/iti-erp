<script setup>
// Read-only details of one record: an optional summary, then one table for each list it carries.
import { computed } from 'vue'
import { formatIst } from '../lib/datetime'
import { codeLabel, isStatusColumn, statusSeverity } from '../lib/labels'
import { formatDetail, humanize } from '../lib/recordText'

const visible = defineModel('visible', { type: Boolean, required: true })
const props = defineProps({
  title: { type: String, default: '' },
  summaryTitle: { type: String, default: '' },
  record: { type: Object, default: null },
  followUps: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const sections = computed(() => Object.entries(props.record || {}).filter(([, rows]) => Array.isArray(rows)))
// Detail dialogs hide internal record numbers.
const detailKeys = row => Object.keys(row).filter(key => !/(^id$|_id$|^version_no$)/.test(key))
</script>

<template>
  <Dialog v-model:visible="visible" modal :header="title" :style="{ width: 'min(1100px, 96vw)' }" :breakpoints="{ '640px': '98vw' }">
    <div v-if="loading" class="text-color-secondary">Loading records…</div>
    <Message v-else-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
    <div v-else-if="record" class="flex flex-column gap-3">
      <div v-if="followUps.length" class="flex flex-wrap gap-2">
        <Button v-for="item in followUps" :key="item.label" :label="item.label" :icon="item.icon" :severity="item.severity || 'secondary'" size="small" type="button" @click="item.open" />
      </div>
      <section v-if="record.account" class="flex flex-column gap-2">
        <h3 class="m-0 text-lg font-bold">{{ summaryTitle }}</h3>
        <dl class="grid m-0">
          <div v-for="key in detailKeys(record.account)" :key="key" class="col-12 md:col-6 flex flex-column">
            <dt class="text-color-secondary text-sm">{{ humanize(key) }}</dt>
            <dd class="m-0 font-medium">{{ formatDetail(key, record.account[key]) }}</dd>
          </div>
        </dl>
      </section>
      <section v-for="([name,rows]) in sections" :key="name" class="flex flex-column gap-2">
        <h3 class="m-0 text-lg font-bold">{{ humanize(name) }} <span class="text-color-secondary">({{ rows.length }})</span></h3>
        <DataTable v-if="rows.length" :value="rows" responsive-layout="scroll" size="small">
          <Column v-for="column in detailKeys(rows[0])" :key="column" :field="column" :header="humanize(column)">
            <template #body="{ data }">
              <Tag v-if="isStatusColumn(column) && data[column] !== null && data[column] !== undefined && data[column] !== ''" :value="codeLabel(formatIst(data[column]), column)" :severity="statusSeverity(data[column])" />
              <template v-else>{{ formatDetail(column, data[column]) }}</template>
            </template>
          </Column>
        </DataTable>
        <p v-else class="text-color-secondary text-sm m-0">No {{ humanize(name).toLocaleLowerCase() }} recorded yet.</p>
      </section>
    </div>
  </Dialog>
</template>
