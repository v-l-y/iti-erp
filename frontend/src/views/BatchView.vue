<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, select } from '../lib/fields'

// The shared DGT calendar is maintained by the trusted operator CLI.
// Institute users select a compatible intake, never create a separate Academic Year.
function eligibleIntakes(values, references) {
  const itsu = references.itsu_register_id?.find(item => Number(item.value) === Number(values.itsu_register_id))
  const months = Number(itsu?.source?.duration_months)
  if (!months) return []
  const expected = months <= 6 ? ['BATCH_I','BATCH_II'] : ['REGULAR']
  return (references.academic_intake_id || []).filter(item =>
    item.source?.status === 'ACTIVE' && expected.includes(item.source?.training_pattern)
  )
}

const definition = {
  writePermission: 'institute.manage',
  title: 'Batches',
  subtitle: 'Choose an ITSU and approved Academic Intake; course years are created automatically',
  readiness: 'Academic Intake-based batch and course-year workflow',
  sections: [
    {
      id: 'intakes', label: 'Academic intakes', title: 'Official Academic Intakes',
      description: 'Shared DGT/State calendar reference. A trusted operator maintains intake dates and amendments; institute users can view them.',
      endpoint: id => id ? `/api/institutes/${id}/academic-intakes` : null,
      readOnly: true,
      columns: ['dgt_session','training_pattern','admission_start_date','admission_end_date','training_start_date','training_period_end_date','status'],
      fields: [],
    },
    {
      id: 'batches', label: 'Batch register', title: 'Create Batch',
      description: 'Select an active ITSU and the matching academic intake. The batch code and Course Year plans are generated when you save.',
      endpoint: id => id ? `/api/institutes/${id}/batches` : null,
      columns: ['batch_code','trade_name','shift_name','dgt_session','training_pattern','status'],
      fields: [
        field('itsu_register_id','Trade unit and shift (ITSU)','select',true,[],
          'Choose an active ITSU',false,{
            endpoint: id => id ? `/api/institutes/${id}/itsu` : null,
            filter: row => row.status === 'ACTIVE',
            label: row => `${row.trade_name} · Unit ${row.unit_number} · ${row.shift_name}`,
          }),
        {
          ...field('academic_intake_id','Academic Intake','select',true,[],
            'Official session, training pattern and admission window',false,{
              endpoint: id => id ? `/api/institutes/${id}/academic-intakes` : null,
              label: row => `Session ${row.dgt_session} · ${row.training_pattern} · ${row.training_start_date}`,
            }),
          dependentOptions: eligibleIntakes,
        },
        { ...select('status','Batch status',['PLANNED','ACTIVE']),defaultValue:'PLANNED' },
      ],
      rowActions: [
        { label:'Activate',icon:'pi pi-play',permission:'institute.manage',when:row=>row.status==='PLANNED',
          endpoint:(row,id)=>`/api/institutes/${id}/batches/${row.id}/status`,payload:()=>({status:'ACTIVE'}) },
        { label:'Complete',icon:'pi pi-check',permission:'institute.manage',when:row=>row.status==='ACTIVE',
          endpoint:(row,id)=>`/api/institutes/${id}/batches/${row.id}/status`,payload:()=>({status:'COMPLETED'}),
          confirm:row=>`Mark batch ${row.batch_code} completed?` },
        { label:'Cancel',icon:'pi pi-times',permission:'institute.manage',when:row=>['PLANNED','ACTIVE'].includes(row.status),
          endpoint:(row,id)=>`/api/institutes/${id}/batches/${row.id}/status`,payload:()=>({status:'CANCELLED'}),
          confirm:row=>`Cancel batch ${row.batch_code}?` },
      ],
    },
    {
      id:'courseYears',label:'Course year plan',title:'Course Year Plan',
      description:'Automatically generated when the batch is created. Second Year may remain PLANNED until the applicable official calendar is available.',
      endpoint:id=>id?`/api/institutes/${id}/course-years`:null,
      columns:['batch_code','course_year','dgt_session','planning_status','training_start_date','expected_end_date'],
      readOnly:true,fields:[],
    },
    {
      id:'updateDates',label:'Update training dates',title:'Change Course Year Training Dates',
      description:'Authorised institute changes require a reason. Old and new values are retained.',
      endpoint:id=>id?`/api/institutes/${id}/course-year-date-history`:null,
      submitEndpoint:(values,id)=>`/api/institutes/${id}/course-years/${Number(values.course_year_id)}/dates`,
      validate:values=>({
        training_start_date:Boolean(values.training_start_date)!==Boolean(values.expected_end_date)?'Enter both dates or leave both blank.':
          !values.training_start_date&&values.planning_status!=='PLANNED'?'Select PLANNED when dates are blank.':'',
      }),
      toPayload:({course_year_id,planning_status,...values})=>({
        ...values,training_start_date:values.training_start_date||null,
        expected_end_date:values.expected_end_date||null,
        ...(planning_status?{planning_status}:{}),
      }),
      fields:[
        field('course_year_id','Batch course year','select',true,[],
          'Choose Course Year 1 or Course Year 2',false,{
            endpoint:id=>id?`/api/institutes/${id}/course-years`:null,
            label:row=>`${row.batch_code} · Year ${row.course_year}`,
          }),
        field('training_start_date','New training start','date'),
        field('expected_end_date','New expected completion','date'),
        select('planning_status','Planning status',['PLANNED','CONFIRMED','COMPLETED'],false),
        field('change_reason','Reason for change','text',true,[],'Required audit explanation'),
      ],
    },
    {
      id:'dateHistory',label:'Date history',title:'Course Year Date History',
      description:'Read-only record of changes to institute training plans.',
      endpoint:id=>id?`/api/institutes/${id}/course-year-date-history`:null,
      readOnly:true,fields:[],
    },
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
