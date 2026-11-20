<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'
function batchTypes(values, references) {
  const entry = references.itsu_register_id?.find(item => item.value === values.itsu_register_id)
  const months = Number(entry?.source.duration_months)
  if (!months) return []
  if (months <= 6) return [
    { value: 'BATCH_I', label: months + '-month trade - Batch I' },
    { value: 'BATCH_II', label: months + '-month trade - Batch II' },
  ]
  const duration = months === 12 ? '1-year' : months === 24 ? '2-year' : months + '-month'
  return [{ value: 'REGULAR', label: duration + ' trade' }]
}

const definition = {
  writePermission: 'institute.manage',
  title: 'Batches', subtitle: 'Create an institute batch from an ITSU and Academic Year', readiness: 'Academic years & batches connected',
  sections: [
    { id: 'batches', columns: ['batch_code','itsu_register_id','trade_name','shift_name','year_code','batch_type','status'], label: 'Batch register', title: 'Create batch', description: 'Choose the trade unit, shift and starting Academic Year. The batch code is generated when you save.', endpoint: id => id ? `/api/institutes/${id}/batches` : null, toPayload: ({ status, ...data }) => ({ ...data, status: status || 'PLANNED' }), rowActions: [
      { label: 'Activate', icon: 'pi pi-play', permission: 'institute.manage', when: row => row.status === 'PLANNED', endpoint: (row, id) => `/api/institutes/${id}/batches/${row.id}/status`, payload: () => ({ status: 'ACTIVE' }) },
      { label: 'Complete', icon: 'pi pi-check', permission: 'institute.manage', when: row => row.status === 'ACTIVE', endpoint: (row, id) => `/api/institutes/${id}/batches/${row.id}/status`, payload: () => ({ status: 'COMPLETED' }), confirm: row => `Mark batch ${row.batch_code} as completed?` },
      { label: 'Cancel', icon: 'pi pi-times', permission: 'institute.manage', when: row => ['PLANNED', 'ACTIVE'].includes(row.status), endpoint: (row, id) => `/api/institutes/${id}/batches/${row.id}/status`, payload: () => ({ status: 'CANCELLED' }), confirm: row => `Cancel batch ${row.batch_code}?` },
    ], fields: [
      field('itsu_register_id','Trade unit and shift (ITSU)','select',true,[],'Choose an active trade and shift registration',false,{ endpoint: id => id ? `/api/institutes/${id}/itsu` : null, filter: row => row.status === 'ACTIVE', label: row => `${row.trade_name} · Unit ${row.unit_number} · ${row.shift_name}` }),
      field('academic_year_id','Starting Academic Year','select',true,[],'Choose the year trainees enter this batch, including for a two-year trade.',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      { ...select('batch_type','Batch type',[]), dependentOptions: batchTypes },
      { ...select('status','Batch status',['PLANNED','ACTIVE']), defaultValue: 'PLANNED', hint: 'Use Planned during setup and Active when the batch is running.' },
    ]},
    { id: 'courseYears', label: 'Course year plan', title: 'Course year planning', description: 'Record the Academic Year and training dates the institute uses for each batch course year. A future year can remain planned until its dates are known.', endpoint: id => id ? `/api/institutes/${id}/course-years` : null, validate: (values, options) => { const batch = options.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source; const academicYear = options.academic_year_id?.find(item => Number(item.value) === Number(values.academic_year_id))?.source; const year = Number(values.course_year); const batchYear = String(batch?.year_code || ''); const selectedYear = String(academicYear?.year_code || ''); const parts = batchYear.match(/^(\d{4})-(\d{4})$/); const expectedSecondYear = parts ? `${Number(parts[1]) + 1}-${Number(parts[2]) + 1}` : ''; const noDates = !values.training_start_date && !values.expected_end_date; return { course_year: year === 2 && Number(batch?.duration_months) <= 12 ? 'This trade supports Course Year 1 only.' : '', academic_year_id: year === 1 && selectedYear && selectedYear !== batchYear ? 'Course Year 1 must use the batch admission Academic Year.' : year === 2 && selectedYear && selectedYear !== expectedSecondYear ? 'Course Year 2 must use the next consecutive Academic Year.' : '', training_start_date: Boolean(values.training_start_date) !== Boolean(values.expected_end_date) ? 'Enter both training dates or leave both blank.' : values.planning_status && values.planning_status !== 'PLANNED' && noDates ? 'Confirmed or completed plans need training dates.' : '' } }, fields: [
      field('batch_id','Batch','select',true,[],'Choose a batch in this institute',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, label: row => `${row.batch_code} · ${row.trade_name} · ${row.year_code}` }),
      select('course_year','Course Year',['1','2']),
      field('academic_year_id','Academic Year','select',true,[],'Year 1 uses the batch admission year; Year 2 uses the next Academic Year',false,{ endpoint: id => id ? `/api/institutes/${id}/academic-years` : null, label: row => row.year_code }),
      select('planning_status','Planning status',['PLANNED','CONFIRMED','COMPLETED']),
      field('training_start_date','Training start date','date'), field('expected_end_date','Expected completion date','date'),
    ], toPayload: values => ({ ...values, course_year: Number(values.course_year), training_start_date: values.training_start_date || null, expected_end_date: values.expected_end_date || null })},
    { id: 'updateDates', label: 'Update training dates', title: 'Training date change history', description: 'Change dates with a reason. Previous and new dates are retained for institute records.', endpoint: id => id ? `/api/institutes/${id}/course-year-date-history` : null, validate: values => ({ training_start_date: Boolean(values.training_start_date) !== Boolean(values.expected_end_date) ? 'Enter both training dates or clear both.' : !values.training_start_date && values.planning_status !== 'PLANNED' ? 'Select PLANNED when clearing training dates.' : '' }), submitEndpoint: (values,id) => `/api/institutes/${id}/course-years/${Number(values.course_year_id)}/dates`, toPayload: ({ course_year_id, planning_status, ...values }) => ({ ...values, training_start_date: values.training_start_date || null, expected_end_date: values.expected_end_date || null, ...(planning_status ? { planning_status } : {}) }), fields: [
      field('course_year_id','Batch course year','select',true,[],'Choose the course year to update',false,{ endpoint: id => id ? `/api/institutes/${id}/course-years` : null, label: row => `${row.batch_code} · Year ${row.course_year} · ${row.academic_year}` }),
      field('training_start_date','New training start date','date'), field('expected_end_date','New expected completion date','date'),
      select('planning_status','Planning status',['PLANNED','CONFIRMED','COMPLETED'],false),
      field('change_reason','Reason for change','text',true,[],'Required for date history'),
    ]},
    { id: 'dateHistory', label: 'Date history', title: 'Training date history', description: 'Previous and new training dates recorded when the institute changes a course-year plan.', endpoint: id => id ? `/api/institutes/${id}/course-year-date-history` : null, readOnly: true, fields: [] },
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>

