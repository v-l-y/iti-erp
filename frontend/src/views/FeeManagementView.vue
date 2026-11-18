<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date, money, note, status, paymentMethods } from '../lib/fields'

const definition = {
    title: 'Fee Management',
    subtitle: 'Fee structures, student accounts and controlled collections',
    icon: 'wallet',
    readiness: 'UI draft · Financial posting API pending',
    sections: [
      { id: 'heads', label: 'Fee heads', title: 'Fee head', description: 'Define a fee category for the active institute.', fields: [
        text('head_code', 'Head code', true), text('head_name', 'Fee head name', true),
        note('description', 'Description'), select('status', 'Status', status),
      ]},
      { id: 'structures', label: 'Structures', title: 'Trade fee structure', description: 'Applies only to Institute + CTS Trade. Academic Year, Course Year and Batch Type do not determine structure applicability.', fields: [
        text('cts_trade_id', 'CTS trade ID', true), text('structure_code', 'Structure code', true),
        text('structure_name', 'Structure name', true), field('version_no', 'Version', 'number', true),
        date('effective_from', 'Effective from', true), date('effective_to', 'Effective to'),
        select('status', 'Status', ['DRAFT', 'ACTIVE', 'INACTIVE']),
      ]},
      { id: 'items', label: 'Structure items', title: 'Fee structure item', description: 'Add amounts against an institute-owned fee head.', fields: [
        text('fee_structure_id', 'Fee structure ID', true), text('fee_head_id', 'Fee head ID', true), money('amount', 'Amount (₹)'),
      ]},
      { id: 'accounts', label: 'Student accounts', title: 'Student fee account', description: 'An approved enrollment receives one account pinned to the fee-structure version.', fields: [
        text('enrollment_id', 'Enrollment ID', true), text('fee_structure_id', 'Fee structure ID', true),
        select('account_status', 'Account status', ['OPEN', 'SETTLED', 'CLOSED']),
        date('next_due_date', 'Next due date'),
      ]},
      { id: 'payments', label: 'Payments', title: 'Record partial or full payment', description: 'No fixed installment schedule. After a partial payment, set the next due date manually or by approved policy. CASH requires an OPEN drawer.', fields: [
        text('student_fee_account_id', 'Student fee account ID', true),
        money('amount', 'Payment amount (₹)'), select('payment_method', 'Payment method', paymentMethods),
        text('reference_number', 'Transaction reference'), field('payment_date', 'Payment date & time', 'datetime-local', true),
        text('cash_drawer_session_id', 'Open cash drawer ID (cash only)'),
        date('next_due_date', 'Next due date (when outstanding remains)'),
      ]},
      { id: 'receipts', label: 'Receipts', title: 'Receipt lookup', description: 'Issued receipts are immutable snapshots; reversals void rather than delete them.', fields: [
        text('receipt_number', 'Receipt number', true), text('payment_id', 'Payment ID'),
      ]},
      { id: 'waivers', label: 'Waivers', title: 'Fee waiver request', description: 'Waivers require authorized review and charge-level allocation.', fields: [
        text('student_fee_account_id', 'Student fee account ID', true), money('amount', 'Waiver amount (₹)'),
        note('reason', 'Reason'),
      ]},
      { id: 'refunds', label: 'Refunds', title: 'Refund request', description: 'Payment history alone does not establish refundable credit. Backend must verify net refundable balance.', fields: [
        text('student_fee_account_id', 'Student fee account ID', true), money('amount', 'Refund amount (₹)'),
        select('payment_method', 'Refund method', paymentMethods), note('reason', 'Reason'),
      ]},
      { id: 'reversals', label: 'Reversals', title: 'Payment reversal', description: 'Approval and atomic ledger counter-entry are required before execution.', fields: [
        text('payment_id', 'Payment ID', true), note('reason', 'Reversal reason'),
      ]},
      { id: 'drawers', label: 'Cash drawers', title: 'Cash drawer opening', description: 'Collectors open a drawer before cash transactions. Closing requires reconciliation.', fields: [
        money('opening_balance', 'Opening balance (₹)'), note('closing_note', 'Optional note'),
      ]},
    ],
  }
</script>

<template>
  <RecordDraft :definition="definition" />
</template>
