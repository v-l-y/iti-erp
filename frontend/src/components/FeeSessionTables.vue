<script setup>
import { computed } from 'vue'
import { rupee } from '../lib/datetime'
import { statusSeverity } from '../lib/labels'
import { sessionTable } from '../lib/feeSessionTable'

const props = defineProps({ structures: { type: Array, required: true } })
// One table per category and session: the version in use, or the draft while there is none.
const tables = computed(() => {
  const chosen = new Map()
  for (const row of props.structures.filter(item => item.session_year)) {
    const key = `${row.trade_category}-${row.session_year}`, current = chosen.get(key)
    if (!current || (current.status === 'DRAFT' && row.status !== 'DRAFT')) chosen.set(key, row)
  }
  return [...chosen.values()].map(row => ({ ...row, ...sessionTable(row) }))
})
</script>
<template>
  <div v-if="tables.length" class="grid mt-2">
    <section v-for="table in tables" :key="table.id" class="col-12 xl:col-6" :aria-labelledby="`fee-table-${table.id}`">
      <div class="flex align-items-center gap-2 mb-2">
        <h3 :id="`fee-table-${table.id}`" class="m-0 text-base">{{ table.applies_to }}, admission session {{ table.session_year }}-{{ table.session_year + 1 }}</h3>
        <Tag :value="table.status === 'ACTIVE' ? 'Active' : table.status === 'DRAFT' ? 'Draft' : 'Inactive'" :severity="statusSeverity(table.status)" />
      </div>
      <div class="overflow-x-auto border-1 surface-border border-round">
        <table class="w-full" style="border-collapse: collapse">
          <thead>
            <tr class="surface-100">
              <th scope="col" class="text-left p-2">Particulars</th>
              <th scope="col" class="text-right p-2 white-space-nowrap">First Year</th>
              <th scope="col" class="text-right p-2 white-space-nowrap">Second Year</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in table.rows" :key="row.name" class="border-top-1 surface-border vertical-align-top">
              <td class="p-2">
                {{ row.name }}
                <div v-for="step in row.steps" :key="step.label" class="flex flex-column sm:flex-row sm:justify-content-between sm:gap-3 text-sm text-color-secondary mt-1">
                  <span class="white-space-nowrap">{{ step.label }}</span><span class="white-space-nowrap">{{ rupee(step.amount) }}</span>
                </div>
              </td>
              <td class="p-2 text-right white-space-nowrap">{{ rupee(row.first) }}</td>
              <td class="p-2 text-right white-space-nowrap">{{ row.second === null ? '—' : rupee(row.second) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr class="border-top-1 surface-border font-semibold surface-50">
              <th scope="row" class="text-left p-2">Total</th>
              <td class="p-2 text-right white-space-nowrap">{{ rupee(table.first) }}</td>
              <td class="p-2 text-right white-space-nowrap">{{ rupee(table.second) }}</td>
            </tr>
            <tr class="border-top-1 surface-border">
              <td colspan="3" class="p-2 text-sm">Two-year trade, whole course: <strong>{{ rupee(table.course) }}</strong>. One-year trade: <strong>{{ rupee(table.first) }}</strong>. For a course shorter than a year, the training fee is charged in proportion to its months.</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </section>
  </div>
</template>
