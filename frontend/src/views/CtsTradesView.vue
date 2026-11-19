<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text } from '../lib/fields'
import { can } from '../lib/session'
const definition = {
  title: 'CTS trade catalog', subtitle: 'Shared CTS trade master used by institute trade units', readiness: 'Connected to backend',
  sections: [{ id: 'trades', label: 'CTS trades', title: 'CTS trade catalog', description: 'Trade name and both DGT trade codes live together in the CTS catalog. Duration and unit strength drive unit and course-year planning.', endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}&include_inactive=1` : null, toPayload: ({ status, ...data }) => data, validate: values => ({ trade_name: String(values.trade_name || '').length > 200 ? 'Use 200 characters or fewer.' : '', dgt_trade_code: String(values.dgt_trade_code || '').length > 50 ? 'Use 50 characters or fewer.' : '', trade_code: String(values.trade_code || '').length > 50 ? 'Use 50 characters or fewer.' : '', duration_months: Number(values.duration_months) < 1 || Number(values.duration_months) > 65535 ? 'Duration must be from 1 to 65535 months.' : '', unit_strength: Number(values.unit_strength) < 1 || Number(values.unit_strength) > 65535 ? 'Unit strength must be from 1 to 65535.' : '' }), rowActions: [
      { label: 'Deactivate', icon: 'pi pi-ban', when: row => can('masters.manage') && row.status === 'ACTIVE', endpoint: (row,id) => `/api/master/cts-trades/${row.id}/status?institute_id=${id}`, payload: () => ({ status: 'INACTIVE' }), confirm: row => `Deactivate ${row.trade_name}? Existing records will remain; new units cannot use this trade.` },
      { label: 'Activate', icon: 'pi pi-check', when: row => can('masters.manage') && row.status === 'INACTIVE', endpoint: (row,id) => `/api/master/cts-trades/${row.id}/status?institute_id=${id}`, payload: () => ({ status: 'ACTIVE' }) },
    ], fields: [
    text('trade_name','Trade name',true), text('dgt_trade_code','DGT trade code',true),
    text('trade_code','Trade code'), field('duration_months','Duration (months)','number',true,[],'Used to determine one-year, two-year or six-month course structure'),
    field('unit_strength','Unit strength','number',true), select('status','Status',['ACTIVE','INACTIVE'],false),
  ]}],
}
</script>
<template><RecordDraft :definition="definition" /></template>
