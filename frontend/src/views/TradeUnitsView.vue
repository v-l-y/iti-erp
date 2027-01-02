<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { date, field, select, text } from '../lib/fields'
import { unitsText } from '../lib/affiliation'
const units = (shift, hint = '') => field(`shift_${shift}_units`, `Shift ${shift} units`, 'number', false, [], hint)
const ofForm = form => [form.shift_1_units, form.shift_2_units, form.is_dst_affiliated === 'Yes' ? form.shift_3_units : 0]
const definition = {
  writePermission: 'units.manage',
  title: 'Trade Unit', subtitle: 'Units of each CTS trade by shift, as in the DGT affiliation order', readiness: 'Connected to backend',
  sections: [{
    id: 'units', createLabel: 'Add affiliation order', formTitle: 'Add affiliation order', label: 'Trade units', title: 'Trade unit register',
    emptyHint: 'Add the affiliation order of each CTS trade. Its ITSU are made automatically.',
    description: 'DGT counts each unit of each shift: 4 (2+2) is two units in shift 1 and two in shift 2. Only affiliated units are counted here.',
    endpoint: id => id ? `/api/institutes/${id}/trade-units` : null,
    columns: ['trade_name', 'dgt_trade_code', 'shift_1_units', 'shift_2_units', 'shift_3_units', 'total_units', 'not_affiliated_units', 'unit_strength'],
    columnLabels: { shift_1_units: 'Shift 1', shift_2_units: 'Shift 2', shift_3_units: 'Shift 3 (DST)', total_units: 'Total units', not_affiliated_units: 'Not affiliated now', unit_strength: 'Seats per unit' },
    cellValue: (row, column) => column === 'total_units' ? unitsText([row.shift_1_units, row.shift_2_units, row.shift_3_units]) : row[column],
    rowActions: [{ label: 'Open ITSU', icon: 'pi pi-sitemap', to: () => '/app/itsu' }],
    toPayload: ({ is_dst_affiliated, ...values }) => {
      const dst = is_dst_affiliated === 'Yes'
      return { ...values, is_dst_affiliated: dst, shift_1_units: Number(values.shift_1_units || 0), shift_2_units: Number(values.shift_2_units || 0), shift_3_units: dst ? Number(values.shift_3_units || 0) : 0 }
    },
    validate: form => ofForm(form).some(count => Number(count) > 0) ? {} : { shift_1_units: 'Enter the units of at least one shift.' },
    fields: [
      field('cts_trade_id', 'CTS trade', 'select', true, [], 'Choose an active CTS trade', false, { endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}` : null, label: row => `${row.trade_name} · ${row.dgt_trade_code}` }),
      { ...select('is_dst_affiliated', 'Order is under DST (Dual System of Training)', ['No', 'Yes']), defaultValue: 'No' },
      units(1, 'Units of this order only. Units already recorded on the same order are not added again.'), units(2),
      { ...units(3, 'DGT allows shift 3 only under DST.'), hidden: form => form.is_dst_affiliated !== 'Yes' },
      text('affiliation_order_number', 'Affiliation order number', true),
      date('affiliation_order_date', 'Order date'),
      field('affiliation_session_year', 'Session w.e.f. (start year)', 'number', false, [], 'The session the order starts from, for example 2026. Leave the date and session blank when the order is not at hand.'),
    ],
  }],
}
</script>
<template>
  <RecordDraft :definition="definition">
    <template #form-context="{ form, references }">
      <p v-if="form.cts_trade_id && ofForm(form).some(Number)" class="surface-100 border-round p-3 mt-0 mb-3" aria-live="polite">
        This order: <strong>{{ references.cts_trade_id?.find(item => Number(item.value) === Number(form.cts_trade_id))?.source.trade_name }} {{ unitsText(ofForm(form)) }}</strong>
      </p>
    </template>
  </RecordDraft>
</template>
