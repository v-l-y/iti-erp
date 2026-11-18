<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date } from '../lib/fields'

const definition = {
  title: 'Admissions',
  subtitle: 'Register CTS trainees against an institute batch',
  readiness: 'UI preview · DGT 2026 upload fields',
  sections: [
    { id: 'applicant', label: 'Admission form', title: 'CTS trainee admission', description: 'Capture the DGT State Upload checklist fields. Institute, trade, shift, unit and session must match the selected affiliated batch.', fields: [
      select('batch_id', 'Institute batch / ITSU', ['Select an active affiliated batch', 'Electrician · Unit 1 · Shift 1 · 2026–27'], true),
      text('state_registration_number', 'State Registration Number (SRN)', true),
      field('mobile_number', 'Mobile number', 'tel', true, [], '10 digits, unique per trainee; keep it active through certification'),
      field('uid_number', 'UID number (Aadhaar)', 'text', false, [], 'Optional; 12 digits'),
      text('full_name', 'Trainee name', true),
      select('gender', 'Gender', ['Select gender', 'Male', 'Female', 'Others'], true),
      field('date_of_birth', 'Date of birth', 'date', true, [], 'Must meet the age rule for the selected DGT session'),
      text('father_guardian_name', 'Father / guardian name', true),
      text('mother_name', 'Mother name', true),
      field('email', 'Email ID', 'email', true, [], 'Unique per trainee; DGT does not permit duplicate email addresses.'),
      select('category', 'Category', ['Select category', 'General', 'Other Backward Class', 'Scheduled Castes', 'Scheduled Tribes'], true),
      select('highest_qualification', 'Highest qualification', ['Select qualification', '8th', '10th', '12th', 'Diploma', 'Graduate and Above'], true),
      field('iti_mis_code', 'ITI MIS Code', 'text', false, [], 'Read-only from the selected institute batch', true),
      field('trade_name', 'Trade', 'text', false, [], 'Read-only from the selected institute batch', true),
      field('shift_number', 'Shift', 'text', false, [], 'Read-only from the selected ITSU', true),
      field('unit_number', 'Unit', 'text', false, [], 'Read-only from the selected trade unit', true),
      field('dgt_session_code', 'Session code', 'text', false, [], 'Read-only from the selected DGT session', true),
      date('admitted_on', 'Admission date', true),
      select('trainee_type', 'Trainee type', ['Select trainee type', 'Private', 'Trainee'], true),
      select('has_disability', 'Person with disability', ['Select Yes or No', 'Yes', 'No'], true),
      select('pwd_category', 'PWD category (if applicable)', ['Select if applicable', 'Blind', 'Deaf', 'Motor Disability', 'Mental Disability'], false),
      field('is_dual_mode', 'Is trainee Dual Mode?', 'select', true, ['Select Yes or No', 'Yes', 'No'], 'Yes only for a DST-affiliated ITSU; No only for a non-DST ITSU.'),
      select('economically_weaker_section', 'Economically Weaker Section (EWS)', ['Select Yes or No', 'Yes', 'No'], true),
      field('apaar_id', 'APAAR ID (optional)', 'text', false, [], 'Optional; obtain required trainee/guardian consent before APAAR creation or use. Must not block verification.'),
    ]},
    { id: 'decision', label: 'Admission decision', title: 'Review admission', description: 'Record the institute decision. DGT PRN is generated only after trainee verification.', fields: [
      text('state_registration_number', 'State Registration Number (SRN)', true),
      select('admission_status', 'Decision', ['PENDING', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'CANCELLED']),
      date('decision_on', 'Decision date'),
      text('decision_note', 'Decision note'),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
