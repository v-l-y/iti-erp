const field = (name, label, type = 'text', required = false, options = [], hint = '') =>
  ({ name, label, type, required, options, hint })

const text = (name, label, required = false) => field(name, label, 'text', required)
const select = (name, label, options, required = true) => field(name, label, 'select', required, options)
const date = (name, label, required = false) => field(name, label, 'date', required)
const money = (name, label, required = true) => field(name, label, 'number', required)
const note = (name, label) => field(name, label, 'textarea')

const status = ['ACTIVE', 'INACTIVE']
const paymentMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER']

export const modules = {
  authentication: {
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
  },
  institute: {
    title: 'Institute Details',
    subtitle: 'Institute identity, contact and address',
    icon: 'building',
    readiness: 'UI draft · Institute API pending',
    sections: [
      { id: 'profile', label: 'Institute profile', title: 'Institute information', description: 'Institute-specific identity and location from the consolidated schema.', fields: [
        text('official_name', 'Official institute name', true), text('mis_code', 'MIS code', true),
        select('institute_type', 'Institute type', ['PRIVATE']), select('status', 'Status', status),
        field('complete_address', 'Complete address', 'textarea', true),
        text('village_city', 'Village / city', true), text('block_locality', 'Block / locality'),
        text('district', 'District', true), field('state', 'State', 'text', true, [], 'Bihar'),
        field('pin_code', 'PIN code', 'text', true),
        field('latitude', 'Latitude', 'number', true), field('longitude', 'Longitude', 'number', true),
        select('is_msti_unserved_block', 'MSTI unserved block', ['No', 'Yes']),
        field('contact_number', 'Contact number', 'tel'), field('email', 'Email', 'email'),
      ]},
    ],
  },
  tradeUnits: {
    title: 'Trade Units',
    subtitle: 'Trade-wise units affiliated with an institute',
    icon: 'layers',
    readiness: 'UI draft · Trade catalog API pending',
    sections: [
      { id: 'units', label: 'Units', title: 'Trade unit', description: 'Each unit belongs to one institute and one CTS trade. Unit number must be unique within that pair.', fields: [
        text('institute_id', 'Institute ID', true), text('cts_trade_id', 'CTS trade ID', true),
        field('unit_number', 'Unit number', 'number', true),
        text('affiliation_order_number', 'Affiliation order number'),
        select('affiliation_status', 'Affiliation status', ['PENDING', 'AFFILIATED', 'SUSPENDED', 'DEAFFILIATED']),
        select('status', 'Unit status', status),
      ]},
    ],
  },
  itsu: {
    title: 'ITSU Register',
    subtitle: 'Institute · Trade Unit · Shift mapping',
    icon: 'network',
    readiness: 'UI draft · ITSU API pending',
    sections: [
      { id: 'register', label: 'ITSU mappings', title: 'ITSU registration', description: 'Link a trade unit and a shift in the same institute. Mapping must be unique.', fields: [
        text('institute_id', 'Institute ID', true), text('trade_unit_id', 'Trade unit ID', true),
        text('shift_id', 'Shift ID', true), select('status', 'Status', status),
      ]},
    ],
  },
  batch: {
    title: 'Batch Management',
    subtitle: 'ITSU-linked admissions and training calendar planning',
    icon: 'calendar',
    readiness: 'Provisional UI · Batch schema pending',
    sections: [
      { id: 'batches', label: 'Batches', title: 'Batch details', description: 'Create a batch directly from an ITSU. No Final Seat Matrix prerequisite.', fields: [
        text('institute_id', 'Institute ID', true), text('itsu_id', 'ITSU ID', true),
        text('admission_academic_year_id', 'Admission academic year ID', true),
        select('batch_type', 'Batch type', ['REGULAR', 'BATCH_I', 'BATCH_II']),
        text('dgt_calendar_period_id', 'DGT calendar period ID'),
        select('state', 'Planning state', ['PLANNED', 'CONFIRMED']),
      ]},
      { id: 'courseYears', label: 'Course years', title: 'Course year planning', description: '1-year and 6-month trades use Year 1 only; 2-year trades also use Year 2. Future Year 2 dates may remain blank while PLANNED.', fields: [
        text('batch_id', 'Batch ID', true), select('course_year', 'Course year', ['1', '2']),
        text('academic_year_id', 'Academic year ID', true),
        select('state', 'State', ['PLANNED', 'CONFIRMED']),
        date('training_start_date', 'Training start date'), date('expected_end_date', 'Expected end date'),
        text('dgt_calendar_period_id', 'Calendar period ID'),
      ]},
    ],
  },
  fees: {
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
  },
}

export const navigation = [
  { path: '/app', label: 'Overview', icon: 'home' },
  { path: '/app/authentication', label: 'Authentication', icon: 'shield' },
  { path: '/app/institute', label: 'Institute details', icon: 'building' },
  { path: '/app/trade-units', label: 'Trade units', icon: 'layers' },
  { path: '/app/itsu', label: 'ITSU register', icon: 'network' },
  { path: '/app/batches', label: 'Batches', icon: 'calendar' },
  { path: '/app/fees', label: 'Fee management', icon: 'wallet' },
]
