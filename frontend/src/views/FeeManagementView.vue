<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note } from '../lib/fields'

const paymentMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER']
const definition = {
  title: 'Fee management',
  subtitle: 'Trade fee structures, student accounts, collections and controls',
  readiness: 'UI preview · financial APIs pending',
  sections: [
    { id: 'heads', label: 'Fee heads', title: 'Fee heads', description: 'Define the institute fee categories used in fee structures.', fields: [
      text('head_code', 'Head code', true), text('head_name', 'Fee head name', true),
      note('description', 'Description'), select('status', 'Status', ['ACTIVE', 'INACTIVE']),
    ]},
    { id: 'structures', label: 'Fee structures', title: 'Trade fee structure', description: 'A fee structure applies to one institute and CTS trade. Academic Year, Course Year and Batch Type do not change its applicability.', fields: [
      select('trade', 'CTS trade', ['Select a trade', 'Electrician', 'Fitter', 'Mechanic Diesel']),
      text('structure_code', 'Structure code', true), text('structure_name', 'Structure name', true),
      field('version_no', 'Version', 'number', true), date('effective_from', 'Effective from', true), date('effective_to', 'Effective to'),
      select('status', 'Status', ['DRAFT', 'ACTIVE', 'INACTIVE']),
    ]},
    { id: 'items', label: 'Structure items', title: 'Fee structure items', description: 'Set an amount for each fee head included in the selected structure.', fields: [
      select('fee_structure', 'Fee structure', ['Select a fee structure']),
      select('fee_head', 'Fee head', ['Select a fee head']), money('amount', 'Amount (₹)'),
    ]},
    { id: 'accounts', label: 'Student accounts', title: 'Student fee account', description: 'An approved enrollment gets one account pinned to the applicable fee structure version.', fields: [
      text('student', 'Student / enrollment', true), select('fee_structure', 'Fee structure', ['Select a fee structure']),
      select('account_status', 'Account status', ['OPEN', 'SETTLED', 'CLOSED']), date('next_due_date', 'Next due date'),
    ]},
    { id: 'payments', label: 'Payments', title: 'Record a payment', description: 'Accept partial or full payments. A cash payment requires an open cash drawer. Set the next due date manually or by policy when a balance remains.', fields: [
      text('student', 'Student fee account', true), money('amount', 'Payment amount (₹)'),
      select('payment_method', 'Payment method', paymentMethods), text('reference_number', 'Transaction reference'),
      field('payment_date', 'Payment date and time', 'datetime-local', true),
      select('cash_drawer', 'Open cash drawer (cash only)', ['Select a cash drawer']), date('next_due_date', 'Next due date'),
    ]},
    { id: 'receipts', label: 'Receipts', title: 'Receipt lookup', description: 'Issued receipts are preserved as snapshots. A reversal voids a receipt; it does not delete it.', fields: [
      text('receipt_number', 'Receipt number', true), text('payment_number', 'Payment number'),
    ]},
    { id: 'waivers', label: 'Waivers', title: 'Fee waiver request', description: 'Waivers require authorized review and allocation to fee charges.', fields: [
      text('student', 'Student fee account', true), money('amount', 'Waiver amount (₹)'), note('reason', 'Reason for waiver'),
    ]},
    { id: 'refunds', label: 'Refunds', title: 'Refund request', description: 'The refundable balance must be verified against the ledger before approval.', fields: [
      text('student', 'Student fee account', true), money('amount', 'Refund amount (₹)'),
      select('refund_method', 'Refund method', paymentMethods), note('reason', 'Reason for refund'),
    ]},
    { id: 'reversals', label: 'Reversals', title: 'Payment reversal', description: 'A reversal requires authorization and a corresponding ledger entry.', fields: [
      text('payment_number', 'Payment number', true), note('reason', 'Reason for reversal'),
    ]},
    { id: 'drawers', label: 'Cash drawers', title: 'Cash drawer', description: 'Open a drawer before collecting cash. Closing requires a cash reconciliation.', fields: [
      money('opening_balance', 'Opening balance (₹)'), money('actual_closing_balance', 'Closing cash (₹)'), note('closing_note', 'Closing note'),
    ]},
  ],
}
</script>

<template><RecordDraft :definition="definition" /></template>
