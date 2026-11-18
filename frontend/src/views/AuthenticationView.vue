<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, note } from '../lib/fields'

const definition = {
  title: 'Authentication & access',
  subtitle: 'Accounts, institute memberships and role permissions',
  readiness: 'UI preview · backend not connected',
  sections: [
    { id: 'users', label: 'User accounts', title: 'User account', description: 'Accounts are created by an authorized user. Public self-registration is not available.', fields: [
      text('full_name', 'Full name', true), field('email', 'Email address', 'email', true),
      select('status', 'Account status', ['INVITED', 'ACTIVE', 'SUSPENDED']),
    ]},
    { id: 'memberships', label: 'Institute access', title: 'Institute role membership', description: 'Grant a user one role for an institute. Revoked access remains in the audit history.', fields: [
      field('user_email', 'User email', 'email', true), text('institute_name', 'Institute', true),
      select('role', 'Institute role', ['PRINCIPAL', 'ADMINISTRATOR']), select('status', 'Membership status', ['ACTIVE', 'REVOKED']),
      note('reason', 'Reason for revoking access'),
    ]},
    { id: 'permissions', label: 'Role permissions', title: 'Role permissions', description: 'Permission codes are defined by the application. Missing permission means access is denied.', fields: [
      select('role', 'Role', ['PRINCIPAL', 'ADMINISTRATOR']), text('permission_code', 'Permission code', true),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
