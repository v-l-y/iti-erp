<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'Batch Management',
    subtitle: 'ITSU-linked admissions and training calendar planning',
    icon: 'calendar',
    readiness: 'Provisional UI · Batch schema pending',
    sections: [
      { id: 'batches', label: 'Batches', title: 'Batch details', description: 'Create a batch directly from an ITSU. No Final Seat Matrix prerequisite.', fields: [
        text('institute_id', 'Institute ID', true), text('itsu_id', 'ITSU ID', true),
        text('admission_academic_year_id', 'Admission academic year ID', true),
        select('batch_type', 'Batch type', ['REGULAR', 'BATCH_I', 'BATCH_II']),
        text('dgt_calendar_period_id', 'DGT calendar period ID'),
        select('state', 'Planning state', ['PLANNED', 'CONFIRMED']),
      ]},
      { id: 'courseYears', label: 'Course years', title: 'Course year planning', description: '1-year and 6-month trades use Year 1 only; 2-year trades also use Year 2. Future Year 2 dates may remain blank while PLANNED.', fields: [
        text('batch_id', 'Batch ID', true), select('course_year', 'Course year', ['1', '2']),
        text('academic_year_id', 'Academic year ID', true),
        select('state', 'State', ['PLANNED', 'CONFIRMED']),
        date('training_start_date', 'Training start date'), date('expected_end_date', 'Expected end date'),
        text('dgt_calendar_period_id', 'Calendar period ID'),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
