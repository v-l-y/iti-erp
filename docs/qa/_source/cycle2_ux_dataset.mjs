/** Representative dataset for UX-006 on the disposable clone: complete copies of two valid trainees made with SQL. */
import { scalar, sql } from './cycle2_ux_lib.mjs';

const columns = (table) => sql(`SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='${table}' AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position`).map((r) => r[0]);
/** INSERT ... SELECT of one source row for every n of a sequence, with the named columns replaced by an expression of n. */
function copy(table, source, from, changed) {
  const cols = columns(table), missing = Object.keys(changed).filter((c) => !cols.includes(c));
  if (missing.length) throw new Error(`${table}: ${missing}`);
  sql(`INSERT INTO ${table} (${cols.join(',')}) SELECT ${cols.map((c) => changed[c] ?? `t.${c}`).join(',')} FROM ${table} t JOIN ${from} s WHERE t.id=${source}`);
}

/** 912 ACTIVE trainees with fee accounts, payments and 456 results; 912 pending applications; 20 staff users. */
export function buildDataset() {
  const units = 38, perBatch = 24, active = units * perBatch, S = 1000;
  copy('trade_units', 1, `seq_1_to_${units}`, { id: `${S}+s.seq`, unit_number: 's.seq+1', affiliation_order_number: "CONCAT('PERF-',s.seq)" });
  for (const shift of [1, 2]) copy('itsu_register', 1, `seq_1_to_${units}`, { id: `${S * shift}+s.seq`, trade_unit_id: `${S}+s.seq`, shift_id: String(shift) });
  // Finished batches (results can be recorded) on shift 1; batches open for admission on both shifts.
  copy('batches', 3, `seq_1_to_${units}`, { id: `${S}+s.seq`, itsu_register_id: `${S}+s.seq`, batch_code: "CONCAT('PERF-F-',s.seq)" });
  copy('batch_course_years', 4, `seq_1_to_${units}`, { id: `${S}+s.seq`, batch_id: `${S}+s.seq` });
  for (const shift of [1, 2]) {
    copy('batches', 1, `seq_1_to_${units}`, { id: `${S * (shift + 1)}+s.seq`, itsu_register_id: `${S * shift}+s.seq`, batch_code: `CONCAT('PERF-O${shift}-',s.seq)` });
    copy('batch_course_years', 1, `seq_1_to_${units}`, { id: `${S * (shift + 1)}+s.seq`, batch_id: `${S * (shift + 1)}+s.seq` });
  }
  const eligible = scalar('SELECT eligibility_qualification_id FROM admissions WHERE id=2');
  for (const [base, student, admission, qualification, batch] of [[10000, 16, 16, 16, 1000], [20000, 2, 2, eligible, 2000]]) {
    const seq = `seq_1_to_${active}`, id = `${base}+s.seq`;
    copy('students', student, seq, { id, full_name: `CONCAT('Perf Trainee ',${id})`, mobile_number: `CONCAT('60000',${id})`, email: `CONCAT('perf',${id},'@test.local')` });
    copy('student_qualifications', qualification, seq, { id, student_id: id, roll_number: `CONCAT('PR',${id})` });
    copy('admissions', admission, seq, { id, student_id: id, batch_id: `${batch}+1+((s.seq-1) MOD ${units})`, application_number: `CONCAT('PERF/',${id})`, eligibility_qualification_id: id,
      ...(base === 10000 ? { state_registration_number: `CONCAT('SRNPERF',${id})`, prn: `CONCAT('PRNPERF',${id})`, portal_reference: `CONCAT('SIDHPERF',${id})` } : {}) });
  }
  const seq = `seq_10001_to_${10000 + active}`;
  copy('enrollments', 7, seq, { id: 's.seq', admission_id: 's.seq', student_id: 's.seq', status: "'ACTIVE'", ended_at: 'NULL', ended_by: 'NULL', ended_reason: 'NULL' });
  copy('student_fee_accounts', 1, seq, { id: 's.seq', enrollment_id: 's.seq' });
  for (const k of [1, 2]) {
    copy('student_fee_charges', k, seq, { id: `s.seq+${k * 10000}`, student_fee_account_id: 's.seq' });
    copy('student_fee_ledger_entries', k, seq, { id: `s.seq+${k * 10000}`, student_fee_account_id: 's.seq', source_id: `s.seq+${k * 10000}` });
  }
  copy('fee_payments', 1, seq, { id: 's.seq', student_fee_account_id: 's.seq', payment_number: "CONCAT('PERF/PAY/',s.seq)", idempotency_key: "CONCAT('perf-pay-',s.seq)", request_fingerprint: "SHA2(CONCAT('perf',s.seq),256)", posting_balance: '1500', amount: '500', payment_method: "'UPI'", reference_number: "CONCAT('PERFUPI',s.seq)", status: "'POSTED'", cash_drawer_session_id: 'NULL' });
  copy('fee_payment_allocations', 1, seq, { id: 's.seq', fee_payment_id: 's.seq', student_fee_charge_id: 's.seq+10000', student_fee_account_id: 's.seq', allocated_amount: '500' });
  copy('fee_receipts', 1, seq, { id: 's.seq', payment_id: 's.seq', student_fee_account_id: 's.seq', receipt_number: "CONCAT('PERF/RCT/',s.seq)", receipt_book_number: 'NULL', received_amount: '500', payment_method: "'UPI'", payment_reference: "CONCAT('PERFUPI',s.seq)", status: "'ISSUED'", voided_at: 'NULL', void_reason: 'NULL' });
  copy('student_fee_ledger_entries', 3, seq, { id: 's.seq', student_fee_account_id: 's.seq', source_id: 's.seq', credit_amount: '500' });
  // Every second trainee already has a result; the others are free for the measured result entries.
  copy('student_exam_attempts', 1, `(SELECT seq FROM ${seq} WHERE seq MOD 2=0)`, { id: 's.seq', enrollment_id: 's.seq' });
  const papers = sql('SELECT id FROM student_exam_subject_results WHERE exam_attempt_id=1').map((r) => r[0]);
  papers.forEach((paper, k) => copy('student_exam_subject_results', paper, `(SELECT seq FROM ${seq} WHERE seq MOD 2=0)`, { id: `s.seq+${(k + 1) * 10000}`, exam_attempt_id: 's.seq' }));
  // Staff: 15 more Administrators with the same permissions as the seeded one, so 20 users work with their own session.
  const membership = scalar('SELECT id FROM user_institute_roles WHERE user_id=2');
  copy('users', 2, 'seq_1_to_15', { id: `${S}+s.seq`, username: "CONCAT('perfadmin',s.seq)", email: "CONCAT('perfadmin',s.seq,'@test.local')" });
  copy('user_institute_roles', membership, 'seq_1_to_15', { id: `${S}+s.seq`, user_id: `${S}+s.seq` });
  const perm = columns('user_institute_permissions').filter((c) => c !== 'id' && c !== 'membership_id');
  sql(`INSERT INTO user_institute_permissions (membership_id,${perm.join(',')}) SELECT ${S}+s.seq,${perm.map((c) => `p.${c}`).join(',')} FROM user_institute_permissions p JOIN seq_1_to_15 s WHERE p.membership_id=${membership}`);
  sql('ANALYZE TABLE students, admissions, enrollments, student_fee_accounts, student_fee_charges, fee_payments, fee_receipts, student_fee_ledger_entries, student_exam_attempts, student_exam_subject_results');
  return Object.fromEntries(['students', 'admissions', 'enrollments', 'batches', 'student_fee_accounts', 'student_fee_charges', 'fee_payments', 'fee_receipts', 'student_fee_ledger_entries', 'student_exam_attempts', 'student_exam_subject_results', 'users'].map((t) => [t, Number(scalar(`SELECT COUNT(*) FROM ${t}`))]));
}

/** Money, numbers and seats after a run. Every value must be 0. */
export const INTEGRITY = {
  'receipts that differ from their payment (amount, account or missing)': 'SELECT COUNT(*) FROM fee_payments p LEFT JOIN fee_receipts r ON r.payment_id=p.id WHERE r.id IS NULL OR r.received_amount<>p.amount OR r.student_fee_account_id<>p.student_fee_account_id',
  'payments that differ from their allocations': 'SELECT COUNT(*) FROM fee_payments p LEFT JOIN (SELECT fee_payment_id, SUM(allocated_amount) total FROM fee_payment_allocations GROUP BY 1) a ON a.fee_payment_id=p.id WHERE COALESCE(a.total,0)<>p.amount',
  'payments that differ from their ledger entry': "SELECT COUNT(*) FROM fee_payments p LEFT JOIN student_fee_ledger_entries l ON l.source_type='PAYMENT' AND l.entry_type='PAYMENT' AND l.source_id=p.id WHERE l.id IS NULL OR l.credit_amount<>p.amount OR l.student_fee_account_id<>p.student_fee_account_id",
  'charges that differ from their ledger entry': "SELECT COUNT(*) FROM student_fee_charges c LEFT JOIN student_fee_ledger_entries l ON l.source_type='CHARGE' AND l.entry_type='CHARGE' AND l.source_id=c.id WHERE l.id IS NULL OR l.debit_amount<>c.amount",
  'charges paid above their amount': "SELECT COUNT(*) FROM (SELECT c.id FROM student_fee_charges c JOIN fee_payment_allocations a ON a.student_fee_charge_id=c.id JOIN fee_payments p ON p.id=a.fee_payment_id AND p.status='POSTED' GROUP BY c.id, c.amount HAVING SUM(a.allocated_amount)>c.amount) x",
  'cash payments without the same drawer movement': "SELECT COUNT(*) FROM fee_payments p LEFT JOIN cash_drawer_movements m ON m.source_type='PAYMENT' AND m.movement_type='PAYMENT_IN' AND m.source_id=p.id WHERE p.payment_method='CASH' AND (m.id IS NULL OR m.amount<>p.amount OR m.cash_drawer_session_id<>p.cash_drawer_session_id)",
  'duplicate receipt numbers': 'SELECT COUNT(*) FROM (SELECT 1 FROM fee_receipts GROUP BY institute_id, receipt_number HAVING COUNT(*)>1) x',
  'duplicate payment numbers': 'SELECT COUNT(*) FROM (SELECT 1 FROM fee_payments GROUP BY institute_id, payment_number HAVING COUNT(*)>1) x',
  'duplicate application numbers': 'SELECT COUNT(*) FROM (SELECT 1 FROM admissions GROUP BY institute_id, application_number HAVING COUNT(*)>1) x',
  'batches above their seats': "SELECT COUNT(*) FROM (SELECT b.id FROM batches b JOIN itsu_register i ON i.id=b.itsu_register_id JOIN trade_units u ON u.id=i.trade_unit_id JOIN cts_trades t ON t.id=u.cts_trade_id JOIN admissions a ON a.batch_id=b.id JOIN enrollments e ON e.admission_id=a.id AND e.status IN ('PROVISIONAL','ACTIVE','COMPLETED') GROUP BY b.id, t.unit_strength HAVING COUNT(*)>t.unit_strength) x",
  'approved applications without exactly one enrollment': "SELECT COUNT(*) FROM admissions a LEFT JOIN enrollments e ON e.admission_id=a.id WHERE (a.admission_status='APPROVED')<>(e.id IS NOT NULL)",
  'enrollments without a fee account although the trade has a structure': "SELECT COUNT(*) FROM enrollments e JOIN admissions a ON a.id=e.admission_id JOIN batches b ON b.id=a.batch_id LEFT JOIN student_fee_accounts f ON f.enrollment_id=e.id WHERE b.id>=2000 AND f.id IS NULL",
  'exam attempts without their papers': 'SELECT COUNT(*) FROM student_exam_attempts t WHERE NOT EXISTS (SELECT 1 FROM student_exam_subject_results s WHERE s.exam_attempt_id=t.id)',
  'two first attempts of one trainee and year': 'SELECT COUNT(*) FROM (SELECT 1 FROM student_exam_attempts WHERE attempt_number=1 GROUP BY enrollment_id, course_year HAVING COUNT(*)>1) x',
};
