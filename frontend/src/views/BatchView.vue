<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select } from '../lib/fields'
const definition = {
  title: 'Batches', subtitle: 'Create an institute batch from an ITSU and Academic Year', readiness: 'Academic years & batches connected',
  sections: [
    { id: 'academicYears', label: 'Academic years', title: 'Academic year register', description: 'Academic years are shared reference records used to plan institute batches.', endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, toPayload: ({ status, ...data }) => ({ ...data, status: status || 'PLANNED' }), validate: values => ({ year_code: !/^\\d{4}-\\d{4}$/.test(values.year_code || '') ? 'Use YYYY-YYYY format.' : '', ends_on: values.starts_on && values.ends_on && values.ends_on <= values.starts_on ? 'End date must be after start date.' : '' }), fields: [
      text('year_code','Academic year code',true), field('starts_on','Starts on','date',true), field('ends_on','Ends on','date',true), select('status','Status',['PLANNED','ACTIVE','COMPLETED']),
    ]},
    { id: 'batches', label: 'Batch register', title: 'Create batch', description: 'Every batch belongs to one institute and ITSU. Choose the common Academic Year and batch type supported by the linked trade duration.', endpoint: id => id ? `/api/institutes/${id}/batches` : null, toPayload: ({ status, ...data }) => ({ ...data, status: status || 'PLANNED' }), validate: (values, options) => { const selected = options.itsu_register_id?.find(item => Number(item.value) === Number(values.itsu_register_id))?.source; const duration = Number(selected?.duration_months); const expected = duration > 0 && duration <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR']; return { batch_type: duration && !expected.includes(values.batch_type) ? 'Batch type must match the linked trade duration.' : '' } }, fields: [
      field('itsu_register_id','ITSU','select',true,[],'Choose an active trade and shift registration',false,{ endpoint: id => id ? `/api/institutes/${id}/itsu` : null, label: row => `${row.trade_name} � Unit ${row.unit_number} � ${row.shift_name}` }),
      field('academic_year_id','Admission Academic Year','select',true,[],'Choose the shared Academic Year',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      text('batch_code','Batch code',true), select('batch_type','Batch type',['REGULAR','BATCH_I','BATCH_II']),
      select('status','Batch status',['PLANNED','ACTIVE']),
    ]},
    { id: 'courseYears', label: 'Course year plan', title: 'Course year planning', description: 'Record the Academic Year and training dates the institute uses for each batch course year. A future year can remain planned until its dates are known.', endpoint: id => id ? `/api/institutes/${id}/course-years` : null, validate: (values, options) => { const batch = options.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source; const academicYear = options.academic_year_id?.find(item => Number(item.value) === Number(values.academic_year_id))?.source; const year = Number(values.course_year); const batchYear = String(batch?.year_code || ''); const selectedYear = String(academicYear?.year_code || ''); const parts = batchYear.match(/^(\\d{4})-(\\d{4})$/); const expectedSecondYear = parts ? `${Number(parts[1]) + 1}-${Number(parts[2]) + 1}` : ''; const noDates = !values.training_start_date && !values.expected_end_date; return { course_year: year === 2 && Number(batch?.duration_months) <= 12 ? 'This trade supports Course Year 1 only.' : '', academic_year_id: year === 1 && selectedYear && selectedYear !== batchYear ? 'Course Year 1 must use the batch admission Academic Year.' : year === 2 && selectedYear && selectedYear !== expectedSecondYear ? 'Course Year 2 must use the next consecutive Academic Year.' : '', training_start_date: Boolean(values.training_start_date) !== Boolean(values.expected_end_date) ? 'Enter both training dates or leave both blank.' : values.planning_status && values.planning_status !== 'PLANNED' && noDates ? 'Confirmed or completed plans need training dates.' : '' } }, fields: [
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

