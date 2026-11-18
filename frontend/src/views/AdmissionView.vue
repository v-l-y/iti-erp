<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date } from '../lib/fields'

const definition = {
  title: 'Admissions',
  subtitle: 'Register an applicant against an institute batch',
  readiness: 'UI preview · admission schema pending',
  sections: [
    { id: 'applicant', label: 'Applicant details', title: 'Applicant registration', description: 'Capture applicant details and the batch they are applying to. Admission data is not saved in this preview.', fields: [
      select('batch', 'Batch', ['Select a batch', 'Electrician · 2026–27 · REGULAR']),
      text('application_number', 'Application number'), text('full_name', 'Applicant full name', true),
      field('date_of_birth', 'Date of birth', 'date', true),
      select('gender', 'Gender', ['Select gender', 'Female', 'Male', 'Other']),
      field('mobile_number', 'Mobile number', 'tel', true), field('email', 'Email address', 'email'),
      text('guardian_name', 'Parent / guardian name', true),
      field('address', 'Address', 'textarea', true),
    ]},
    { id: 'decision', label: 'Admission decision', title: 'Review admission', description: 'Track the decision for this applicant. Approval should create the enrollment and fee account through the backend workflow.', fields: [
      text('application_number', 'Application number', true),
      select('decision', 'Decision', ['PENDING', 'APPROVED', 'REJECTED', 'WITHDRAWN']),
      date('decision_date', 'Decision date'), text('decision_note', 'Decision note'),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
