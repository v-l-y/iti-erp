<script setup>
import { computed } from 'vue'
import { rupee } from '../lib/datetime'
import { sessionLabel, statusSeverity } from '../lib/labels'
import { sessionTable, structureSession } from '../lib/feeSessionTable'

// The fee of a trade for one session, year by year.
const props = defineProps({ structure: { type: Object, required: true } })
const table = computed(() => sessionTable(props.structure))
const startingSession = computed(() => props.structure.session_year ? sessionLabel(Number(props.structure.session_year)) : '')
</script>
<template>
  <section :aria-label="`${table.title}, course session ${structureSession(structure)}`">
    <div class="flex align-items-center gap-2 mb-2">
      <h3 class="m-0 text-lg font-bold">{{ table.title }}, course session {{ structureSession(structure) }}</h3>
      <Tag v-if="structure.status" :value="structure.status === 'ACTIVE' ? 'Active' : structure.status === 'DRAFT' ? 'Draft' : 'Inactive'" :severity="statusSeverity(structure.status)" />
    </div>
    <div class="overflow-x-auto border-1 surface-border border-round">
      <table class="w-full" style="border-collapse: collapse">
        <thead>
          <tr class="surface-100">
            <th scope="col" class="text-left p-2">Particulars</th>
            <th v-for="year in table.years" :key="year" scope="col" class="text-right py-2 px-1 sm:px-2 white-space-nowrap">{{ year }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, index) in table.rows" :key="index" class="border-top-1 surface-border vertical-align-top">
            <td class="p-2">
              {{ row.name }}
              <span v-if="row.additional" class="text-sm text-color-secondary">(additional fee of the institute)</span>
              <div v-for="step in row.steps" :key="step.label" class="flex flex-column sm:flex-row sm:justify-content-between sm:gap-3 text-sm text-color-secondary mt-1">
                <span class="white-space-nowrap">{{ step.label }}</span><span class="white-space-nowrap">{{ rupee(step.amount) }}</span>
              </div>
            </td>
            <td v-for="(amount, year) in row.amounts" :key="year" class="py-2 px-1 sm:px-2 text-right white-space-nowrap">{{ amount === null ? '—' : rupee(amount) }}</td>
          </tr>
        </tbody>
        <tfoot>
          <tr class="border-top-1 surface-border font-semibold surface-50">
            <th scope="row" class="text-left p-2">Total</th>
            <td v-for="(total, year) in table.totals" :key="year" class="py-2 px-1 sm:px-2 text-right white-space-nowrap">{{ rupee(total) }}</td>
          </tr>
          <tr v-if="structure.trade_name" class="border-top-1 surface-border">
            <td :colspan="table.years.length + 1" class="p-2">Whole course: <strong>{{ rupee(table.course) }}</strong></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <p class="text-sm text-color-secondary mt-2 mb-0">
      Training fee: DGT letter DGE&amp;T-19/19/2012-CD (Pt), 6 April 2022 — base rate with 5% annual escalation up to the starting academic session{{ startingSession ? ` (${startingSession})` : '' }}; a State may fix its own.
      <template v-if="startingSession">This fee structure applies that starting-session training rate to every course year.</template>
      Exam fees are as DGT sets them from time to time.
    </p>
  </section>
</template>
