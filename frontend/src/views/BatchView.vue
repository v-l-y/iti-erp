<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Batches', subtitle: 'Create an institute batch from an ITSU and Academic Year', readiness: 'Academic years & batches connected',
  sections: [
    { id: 'academicYears', label: 'Academic years', title: 'Academic year register', description: 'Academic years are shared reference records used to plan institute batches.', endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, toPayload: ({ status, ...data }) => ({ ...data, status: status || 'PLANNED' }), fields: [
      text('year_code','Academic year code',true), field('starts_on','Starts on','date',true), field('ends_on','Ends on','date',true), select('status','Status',['PLANNED','ACTIVE','COMPLETED']),
    ]},
    { id: 'batches', label: 'Batch register', title: 'Create batch', description: 'Every batch belongs to one institute and ITSU. Choose the common Academic Year and batch type supported by the linked trade duration.', endpoint: id => id ? `/api/institutes/${id}/batches` : null, toPayload: ({ status, ...data }) => ({ ...data, status: status || 'PLANNED' }), fields: [
      field('itsu_register_id','ITSU','select',true,[],'Choose an active trade and shift registration',false,{ endpoint: id => id ? `/api/institutes/${id}/itsu` : null, label: row => `${row.trade_name} · Unit ${row.unit_number} · ${row.shift_name}` }),
      field('academic_year_id','Admission Academic Year','select',true,[],'Choose the shared Academic Year',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      text('batch_code','Batch code',true), select('batch_type','Batch type',['REGULAR','BATCH_I','BATCH_II']),
      select('status','Batch status',['PLANNED','ACTIVE']),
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
