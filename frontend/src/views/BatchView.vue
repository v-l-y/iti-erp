<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Batches', subtitle: 'Create an institute batch from an ITSU and Academic Year', readiness: 'Schema-aligned UI · batch API pending',
  sections: [
    { id: 'batches', label: 'Batch register', title: 'Create batch', description: 'Every batch belongs to one institute and ITSU. Choose the common Academic Year and batch type supported by the linked trade duration.', fields: [
      field('itsu_register_id','ITSU register ID','number',true), field('academic_year_id','Admission Academic Year ID','number',true),
      text('batch_code','Batch code',true), select('batch_type','Batch type',['REGULAR','BATCH_I','BATCH_II']),
      select('status','Batch status',['PLANNED','ACTIVE','COMPLETED','CANCELLED']),
    ]},
    { id: 'courseYears', label: 'Course year plan', title: 'Course year planning', description: 'Workflow preview: one-year and six-month trades use Course Year 1; two-year trades use Course Years 1 and 2. Future dates may remain blank until the DGT calendar is available. Course-year/calendar fields are not yet persisted by the current DDL.', fields: [
      field('batch_id','Batch ID','number',true), select('course_year','Course Year',['1','2']),
      field('academic_year_id','Academic Year ID','number',true), select('planning_status','Planning status',['PLANNED','CONFIRMED']),
      field('training_start_date','Training start date','date'), field('expected_end_date','Expected completion date','date'),
      field('dgt_calendar_period_id','DGT calendar period ID','number',false,[],'Calendar-period records are pending in the schema'),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
