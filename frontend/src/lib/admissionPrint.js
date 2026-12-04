// Supporting documents for an admission (final admission form, section 8). The ERP does not store them: it lists
// which ones the applicant must attach to the printed admission form, from the applicant's own answers.
const LEVEL = { '8TH': '8th', '10TH': '10th', '12TH': '12th', DIPLOMA: 'Diploma', GRADUATE_AND_ABOVE: 'Graduate and above' }
const yes = value => value === true || value === 'Yes' || Number(value) === 1

/**
 * @param {{ category?: string, economically_weaker_section?: unknown, has_disability?: unknown, uid_number?: string, uid_masked?: string,
 *   uid_on_record?: string, apaar_id?: string, highest_qualification?: string, qualifications?: Array<{ qualification_level?: string, subject_basis?: string }> }} a
 * @returns {Array<{ name: string, rule: string }>}
 */
export function requiredDocuments(a) {
  const levels = [...new Set((a.qualifications || []).map(row => row.qualification_level).filter(Boolean))]
  const docs = [
    { name: 'Passport-size photograph (paste on the form)', rule: 'Required' },
    { name: 'Signature of the applicant on the form', rule: 'Required' },
    { name: `Qualification certificate / marksheet${levels.length ? ` (${levels.map(level => LEVEL[level] || level).join(', ')})` : ''}`, rule: 'Required for each qualification recorded' },
    { name: 'Date of birth proof', rule: 'As applicable (if the qualification certificate does not show it)' },
  ]
  // Highest Qualification (SIDH field 11) can be above the qualifying examination: its marksheet proves it.
  const RANK = { '8TH': 1, '10TH': 2, '12TH': 3, DIPLOMA: 3, GRADUATE_AND_ABOVE: 4 }
  if (RANK[a.highest_qualification] && !levels.some(level => RANK[level] >= RANK[a.highest_qualification])) {
    docs.push({ name: `Marksheet / certificate of the Highest Qualification (${LEVEL[a.highest_qualification]})`, rule: 'Required: it is above the qualifying examination' })
  }
  if ((a.qualifications || []).some(row => row.subject_basis === 'EQUIVALENT')) {
    docs.push({ name: 'Proof of equivalence (the order or notification relied on)', rule: 'Required: equivalent qualification recorded' })
  }
  if (a.category && a.category !== 'GENERAL') docs.push({ name: `Category certificate (${a.category})`, rule: 'Required: category is not General' })
  if (yes(a.economically_weaker_section)) docs.push({ name: 'EWS certificate', rule: 'Required: EWS is Yes' })
  if (yes(a.has_disability)) docs.push({ name: 'PwD certificate', rule: 'Required: Person With Disability is Yes' })
  docs.push({ name: 'Aadhaar copy', rule: a.uid_number || a.uid_masked || a.uid_on_record ? 'Optional (Aadhaar number given)' : 'Optional' })
  if (String(a.apaar_id || '').trim()) docs.push({ name: 'APAAR ID consent form signed by the trainee / parent', rule: 'Required: APAAR ID recorded (DGT CTS calendar 2026, para 6.2(f))' })
  docs.push({ name: 'Signed undertaking: no active admission in another CTS course (printed on this form)', rule: 'Required (DGT CTS calendar 2026, para 6.2(b))' })
  docs.push({ name: 'Any other document asked for by the institute', rule: 'If required' })
  return docs
}

const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch])
const date = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
const address = (d, p) => [d[`${p}_address_line`], d[`${p}_village_city`], d[`${p}_block_locality`], d[`${p}_district`], d[`${p}_state`], d[`${p}_pin_code`]].filter(Boolean).join(', ')
const BASIS = { SCIENCE_MATHEMATICS: 'Science & Maths', VOCATIONAL_SAME_SECTOR: 'Vocational (same sector)', EQUIVALENT: 'Equivalent qualification', OTHER: 'Other subjects' }
const basis = q => [BASIS[q.subject_basis] || q.subject_basis,
  q.subject_basis === 'VOCATIONAL_SAME_SECTOR' && q.vocational_subject ? `${q.vocational_subject} (${q.vocational_sector})` : '',
  q.subject_basis === 'EQUIVALENT' ? q.equivalence_basis : ''].filter(Boolean).join(': ')

/** The submitted application as a printable admission form, with the documents to attach. */
export function admissionFormHtml(d) {
  const rows = pairs => pairs.map(([label, value]) => `<tr><th>${esc(label)}</th><td>${esc(value) || '&nbsp;'}</td></tr>`).join('')
  const section = (title, pairs) => `<h2>${esc(title)}</h2><table class="kv">${rows(pairs)}</table>`
  const qualifications = (d.qualifications || []).map(q => `<tr><td>${esc(LEVEL[q.qualification_level] || q.qualification_level)}</td>
    <td>${esc(q.board_university)}</td><td>${esc(q.institution_name || '')}</td><td>${esc(q.roll_number)}</td><td>${esc(q.passing_year)}</td><td>${esc(q.total_marks ?? '-')}</td><td>${esc(q.obtained_marks ?? '-')}</td>
    <td>${q.percentage === null || q.percentage === undefined ? '-' : esc(q.percentage) + '%'}</td><td>${esc(basis(q))}</td></tr>${(q.subject_marks || []).length
      ? `<tr><td></td><td colspan="8">Subject-wise marks: ${esc(q.subject_marks.map(s => `${s.subject} ${Number(s.obtained_marks)}/${Number(s.max_marks)}`).join('; '))}</td></tr>` : ''}`).join('')
  const docs = requiredDocuments(d).map(doc => `<tr><td class="box">&#9744;</td><td>${esc(doc.name)}</td><td>${esc(doc.rule)}</td></tr>`).join('')
  const declarant = d.declared_by === 'GUARDIAN' ? 'Guardian' : 'Applicant'
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admission form ${esc(d.application_number || d.id)}</title><style>
  body{font:12px/1.4 Arial,sans-serif;color:#111;margin:24px}h1{font-size:18px;margin:0}h2{font-size:13px;margin:14px 0 4px;border-bottom:1px solid #999}
  .head{display:flex;justify-content:space-between;gap:16px}.photo{width:110px;height:130px;border:1px solid #333;display:flex;align-items:center;justify-content:center;text-align:center;font-size:11px}
  table{width:100%;border-collapse:collapse}th,td{border:1px solid #bbb;padding:3px 6px;text-align:left;vertical-align:top}.kv th{width:38%;background:#f3f3f3;font-weight:600}
  .box{width:22px;text-align:center;font-size:15px}ol{margin:4px 0 0 18px;padding:0}.sign{display:flex;justify-content:space-between;margin-top:36px}.sign div{border-top:1px solid #333;width:28%;padding-top:4px;text-align:center}
  @media print{body{margin:10mm}h2{break-after:avoid}table{break-inside:auto}tr{break-inside:avoid}}</style></head><body>
  <div class="head"><div><h1>Admission Form</h1><div>${esc(d.institute_name)} · ITI MIS Code ${esc(d.mis_code)}</div>
  <div>Application number: <strong>${esc(d.application_number || 'Not numbered')}</strong> · Status: ${esc(d.admission_status)}</div></div><div class="photo">Paste passport-size photograph</div></div>
  ${section('1. Institute & batch', [['Trade', d.trade_name], ['Unit / Shift', `Unit ${d.unit_number} · ${d.shift_name}`], ['Batch', d.batch_code], ['Academic year', d.academic_year], ['Dual mode', Number(d.is_dual_mode) ? 'Yes' : 'No']])}
  ${section('2. Personal details', [['Trainee name', d.full_name], ['Father / Guardian name', d.father_guardian_name], ['Mother name', d.mother_name], ['Date of birth', date(d.date_of_birth)], ['Gender', d.gender], ['Mobile number', d.mobile_number], ['Email ID', d.email || 'Not given']])}
  ${section('3. Category & disability', [['Category', d.category], ['Economic Weaker Section', Number(d.economically_weaker_section) ? 'Yes' : 'No'], ['Person With Disability', Number(d.has_disability) ? `Yes (${d.pwd_category})` : 'No']])}
  ${section('4. Address', [['Permanent address', address(d, 'perm') || 'Not recorded'], ['Correspondence address', Number(d.corr_same_as_permanent) ? 'Same as permanent' : address(d, 'corr') || 'Not recorded']])}
  <h2>5. Educational qualification</h2><table class="kv">${rows([['Highest qualification', LEVEL[d.highest_qualification] || d.highest_qualification], ['Used for trade eligibility', LEVEL[d.eligibility_qualification] || d.eligibility_qualification || 'Not recorded'], ['Trade entry qualification', [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' ')],
    ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis) ? [['Verified by the Principal against the certificate', d.eligibility_verified_on ? `${d.eligibility_verified_by} on ${date(d.eligibility_verified_on)}` : 'Pending (at approval)']] : [])])}</table>
  <table style="margin-top:4px"><tr><th>Examination</th><th>Board / University</th><th>School / College</th><th>Roll no.</th><th>Year</th><th>Total</th><th>Obtained</th><th>%</th><th>Subjects</th></tr>${qualifications || '<tr><td colspan="9">No records</td></tr>'}</table>
  ${section('6. Admission details', [['Admission date', date(d.admitted_on)], ['Admission type', d.trainee_type], ['Admission undertaking', Number(d.admission_undertaking) ? 'Signed undertaking on file' : 'Not recorded'], ['SRN', d.state_registration_number || 'Issued at the DET portal upload'], ['PRN', d.prn || 'After SIDH verification']])}
  ${section('7. Identity & digital verification', [['Aadhaar number', d.uid_masked || 'Not given'], ['APAAR ID', d.apaar_id ? `${d.apaar_id} (consent recorded)` : 'Not given'], ['SIDH status', d.portal_status]])}
  <h2>8. Documents to attach with this form</h2><table><tr><th></th><th>Document</th><th>Requirement</th></tr>${docs}</table>
  <h2>9. Declaration</h2><p>I confirm that:</p><ol><li>All information provided is correct.</li><li>Educational documents are genuine.</li><li>Trade eligibility requirements are fulfilled.</li><li>Institute rules and applicable DGT regulations are accepted.</li></ol>
  <p>${Number(d.declaration_accepted) ? `Accepted by ${esc(declarant.toLowerCase())} ${esc(d.declared_by_name)} on ${esc(date(d.declared_on))}.` : 'Declaration not recorded.'}</p>
  <h2>Undertaking (DGT CTS calendar 2026, para 6.2(b))</h2><p>I, ${esc(d.full_name) || '____________________'}, undertake that I do not hold an active admission in any other Craftsmen Training Scheme (CTS) course for session ${esc(d.dgt_session_code)}. I understand that if I take admission in another CTS course without disclosing it, my admission is liable to be cancelled. I understand that my mobile number and email ID cannot be changed until the National Trade Certificate is issued, and that my name, father’s / guardian’s name, mother’s name and date of birth cannot be changed once uploaded except through the SIDH grievance process.</p>
  <div class="sign"><div>Signature of the applicant</div><div>Signature of the parent / guardian</div><div>Signature of the Principal with seal</div></div>
  </body></html>`
}

/** Opens the printable form in a new tab and starts printing; returns false when the browser blocked the tab. */
export function printAdmissionForm(d) {
  const tab = window.open('', '_blank')
  if (!tab) return false
  tab.document.open()
  tab.document.write(admissionFormHtml(d))
  tab.document.close()
  tab.focus()
  tab.print()
  return true
}
