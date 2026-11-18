<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select, date } from '../lib/fields'

const definition = {
  title: 'Batches',
  subtitle: 'Create batches from ITSU and plan their course years',
  readiness: 'UI preview · batch schema pending',
  sections: [
    { id: 'batches', label: 'Batch setup', title: 'Create a batch', description: 'Choose an ITSU and admission Academic Year. A Final Seat Matrix is not a prerequisite.', fields: [
      select('itsu', 'ITSU', ['Select an ITSU', 'Electrician · Unit 1 · Shift 1', 'Fitter · Unit 1 · Shift 1']),
      select('admission_academic_year', 'Admission Academic Year', ['Select an Academic Year', '2026–27', '2027–28']),
      select('batch_type', 'Batch type', ['Select a batch type', 'REGULAR', 'BATCH_I', 'BATCH_II']),
      select('calendar_period', 'DGT calendar period', ['Select a calendar period', '2026–27']),
      select('state', 'Planning state', ['PLANNED', 'CONFIRMED']),
    ]},
    { id: 'courseYears', label: 'Course years', title: 'Course year plan', description: 'One-year and six-month trades use Year 1. Two-year trades also have Year 2. Future Year 2 dates can stay blank while planned.', fields: [
      field('batch_reference', 'Batch', 'text', true), select('course_year', 'Course year', ['1', '2']),
      select('academic_year', 'Academic Year', ['Select an Academic Year', '2026–27', '2027–28']),
      select('state', 'Planning state', ['PLANNED', 'CONFIRMED']),
      date('training_start_date', 'Training start date'), date('expected_end_date', 'Expected end date'),
      select('calendar_period', 'DGT calendar period', ['Select a calendar period', '2026–27']),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
