<script setup>
import { computed } from 'vue'
import { rupee } from '../lib/datetime'
import { statusSeverity } from '../lib/labels'
import { sessionTable } from '../lib/feeSessionTable'

// One category's fee for one academic session, as a First Year / Second Year table.
const props = defineProps({ structure: { type: Object, required: true } })
const table = computed(() => ({ ...props.structure, ...sessionTable(props.structure) }))
</script>
<template>
  <section :aria-labelledby="`fee-table-${table.id}`">
    <div class="flex align-items-center gap-2 mb-2">
      <h3 :id="`fee-table-${table.id}`" class="m-0 text-lg font-bold">{{ table.applies_to }}, academic session {{ table.session_year }}-{{ table.session_year + 1 }}</h3>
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
    <p v-if="table.norm" class="text-sm mt-2 mb-0">
      <i :class="table.training > table.norm ? 'pi pi-exclamation-triangle' : 'pi pi-check-circle'" aria-hidden="true"></i>
      <template v-if="table.training > table.norm"> Training fee is above DGT's limit of {{ rupee(table.norm) }} a year. State order: {{ table.state_order_reference }}.</template>
      <template v-else> Training fee is within DGT's limit of {{ rupee(table.norm) }} a year.</template>
      <span class="text-color-secondary"> DGT letter DGE&amp;T-19/19/2012-CD (Pt), 6 April 2022. Exam fees are as DGT sets them from time to time.</span>
    </p>
  </section>
</template>
