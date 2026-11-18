<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date } from '../lib/fields'
const definition = {
  title: 'Exams & certificates', subtitle: 'Keep main and supplementary attempts and CTS certificate issue status separately', readiness: 'Schema-aligned UI · exam API pending',
  sections: [
    { id: 'attempts', label: 'Exam attempts', title: 'Record exam attempt', description: 'Create one attempt per approved enrollment and Course Year. Attempt 1 is MAIN; later attempts are SUPPLEMENTARY. Preserve every prior result.', fields: [
      field('enrollment_id','Approved enrollment ID','number',true), select('course_year','Course Year',['1','2']),
      field('attempt_number','Attempt number','number',true), select('attempt_type','Attempt type',['MAIN','SUPPLEMENTARY']),
      select('result_status','Overall result',['PENDING','PASS','FAIL','ABSENT']),
      date('exam_date','Exam date'), date('result_declared_on','Result declared on'),
      field('remarks','Remarks','textarea'),
    ]},
    { id: 'subjects', label: 'Subject results', title: 'Paper / subject outcome', description: 'Record each subject as it appeared in the attempt. Failed and absent papers remain visible for supplementary follow-up; marks cannot exceed maximum marks.', fields: [
      field('exam_attempt_id','Exam attempt ID','number',true), text('subject_name','Subject / paper name',true),
      field('maximum_marks','Maximum marks','number'), field('marks_obtained','Marks obtained','number'),
      select('result_status','Subject result',['PENDING','PASS','FAIL','ABSENT']),
    ]},
    { id: 'certificates', label: 'CTS certificates', title: 'Certificate status', description: 'Certificate status is independent of exam outcomes. Set ISSUED only after authorized eligibility review and when certificate number, date and issuer are available.', fields: [
      field('enrollment_id','Approved enrollment ID','number',true),
      select('issue_status','Issue status',['NOT_ISSUED','ISSUED']),
      text('certificate_number','Certificate number'), date('issued_on','Issue date'),
      field('issued_by','Issuing user ID','number'), field('remarks','Remarks','textarea'),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
