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
      field('itsu_register_id','ITSU','select',true,[],'Choose an active trade and shift registration',false,{ endpoint: id => id ? `/api/institutes/${id}/itsu` : null, label: row => `${row.trade_name} � Unit ${row.unit_number} � ${row.shift_name}` }),
      field('academic_year_id','Admission Academic Year','select',true,[],'Choose the shared Academic Year',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      text('batch_code','Batch code',true), select('batch_type','Batch type',['REGULAR','BATCH_I','BATCH_II']),
      select('status','Batch status',['PLANNED','ACTIVE']),
    ]},
    { id: 'courseYears', label: 'Course year plan', title: 'Course year planning', description: 'Record the Academic Year and training dates the institute uses for each batch course year. A future year can remain planned until its dates are known.', endpoint: id => id ? `/api/institutes/${id}/course-years` : null, fields: [
      field('batch_id','Batch','select',true,[],'Choose a batch in this institute',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, label: row => `${row.batch_code} � ${row.trade_name} � ${row.year_code}` }),
      select('course_year','Course Year',['1','2']),
      field('academic_year_id','Academic Year','select',true,[],'Year 1 uses the batch admission year; Year 2 uses the next Academic Year',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      select('planning_status','Planning status',['PLANNED','CONFIRMED','COMPLETED']),
      field('training_start_date','Training start date','date'), field('expected_end_date','Expected completion date','date'),
    ], toPayload: values => ({ ...values, course_year: Number(values.course_year), training_start_date: values.training_start_date || null, expected_end_date: values.expected_end_date || null })},
    { id: 'updateDates', label: 'Update training dates', title: 'Training date change history', description: 'Change dates with a reason. Previous and new dates are retained for institute records.', endpoint: id => id ? `/api/institutes/${id}/course-year-date-history` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/course-years/${Number(values.course_year_id)}/dates`, toPayload: ({ course_year_id, planning_status, ...values }) => ({ ...values, training_start_date: values.training_start_date || null, expected_end_date: values.expected_end_date || null, ...(planning_status ? { planning_status } : {}) }), fields: [
      field('course_year_id','Batch course year','select',true,[],'Choose the course year to update',false,{ endpoint: id => id ? `/api/institutes/${id}/course-years` : null, label: row => `${row.batch_code} � Year ${row.course_year} � ${row.academic_year}` }),
      field('training_start_date','New training start date','date',true), field('expected_end_date','New expected completion date','date',true),
      select('planning_status','Planning status',['PLANNED','CONFIRMED','COMPLETED'],false),
      field('change_reason','Reason for change','text',true,[],'Required for date history'),
    ]},
    { id: 'dateHistory', label: 'Date history', title: 'Training date history', description: 'Previous and new training dates recorded when the institute changes a course-year plan.', endpoint: id => id ? `/api/institutes/${id}/course-year-date-history` : null, readOnly: true, fields: [] },
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>

