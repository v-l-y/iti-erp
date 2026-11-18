<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date } from '../lib/fields'
const definition = {
  title: 'Admissions', subtitle: 'Capture trainee information, review the application and link approved enrollment', readiness: 'Schema-aligned UI · admission API pending',
  sections: [
    { id: 'student', label: 'Trainee details', title: 'Student record', description: 'Student identity details are stored separately from the admission decision. Mobile and email are unique; UID and APAAR are optional.', fields: [
      text('full_name','Trainee name',true), field('mobile_number','Mobile number','tel',true,[],'10 digits'),
      field('uid_number','UID / Aadhaar number','text',false,[],'Optional · 12 digits'),
      select('gender','Gender',['MALE','FEMALE','OTHERS']), date('date_of_birth','Date of birth',true),
      text('father_guardian_name','Father / guardian name',true), text('mother_name','Mother name',true),
      field('email','Email address','email',true), select('category','Category',['GENERAL','OBC','SC','ST']),
      select('highest_qualification','Highest qualification',['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE']),
      select('has_disability','Person with disability',['No','Yes']),
      select('pwd_category','PWD category',['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'],false),
      select('economically_weaker_section','EWS',['No','Yes']),
      field('apaar_id','APAAR ID','text',false,[],'Optional; consent is required before creation or use'),
    ]},
    { id: 'application', label: 'Admission application', title: 'Application details', description: 'Select an institute batch linked to an ITSU. Institute, trade, unit and shift are resolved through that relationship.', fields: [
      field('batch_id','Batch ID','number',true), text('state_registration_number','State Registration Number (SRN)',true),
      text('dgt_session_code','DGT session code',true), date('admitted_on','Admission date',true),
      select('trainee_type','Trainee type',['PRIVATE','TRAINEE']),
      field('is_dual_mode','Dual Mode','select',true,['No','Yes'],'Must match the selected ITSU DST affiliation.'),
    ]},
    { id: 'verification', label: 'Review & verification', title: 'Admission review', description: 'Submit, request correction, reject or approve with a decision date and note. Verify eligibility separately; PRN is recorded after external verification.', fields: [
      field('admission_id','Admission ID','number',true),
      select('admission_status','Admission decision',['PENDING','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      select('verification_status','Verification status',['PENDING','VERIFIED','INELIGIBLE']),
      text('prn','PRN (after verification)'), date('decision_on','Decision date'),
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', label: 'Enrollment', title: 'Approved enrollment', description: 'Approval creates the enrollment in the same institute scope. Preserve the original admission batch and Academic Year.', fields: [
      field('admission_id','Approved admission ID','number',true),
      select('status','Enrollment status',['ACTIVE','COMPLETED','WITHDRAWN','CANCELLED']),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>
