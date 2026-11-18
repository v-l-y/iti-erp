<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'Authentication & Access',
    subtitle: 'Institute-scoped identity, membership and permissions',
    icon: 'shield',
    readiness: 'UI draft · Backend not connected',
    sections: [
      { id: 'users', label: 'User accounts', title: 'User account', description: 'Trusted provisioning only. Public signup cannot create a Principal.', fields: [
        field('email', 'Email address', 'email', true), text('full_name', 'Display name'), select('status', 'Account status', ['INVITED', 'ACTIVE', 'SUSPENDED']), 
      ]},
      { id: 'memberships', label: 'Institute roles', title: 'Role membership', description: 'One active role per user and institute. Grant and revoke history must be retained by the backend.', fields: [
        text('user_id', 'User ID', true), text('institute_id', 'Institute ID', true),
        select('role', 'Role', ['PRINCIPAL', 'ADMINISTRATOR']), select('status', 'Membership status', ['ACTIVE', 'REVOKED']),
        note('reason', 'Change reason'),
      ]},
      { id: 'permissions', label: 'Role permissions', title: 'Role permission', description: 'Global permission grants are not institute memberships. No wildcard grants.', fields: [
        select('role', 'Role', ['PRINCIPAL', 'ADMINISTRATOR']), text('permission_code', 'Permission code', true),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
