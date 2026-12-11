// Supporting documents for an admission (final admission form, section 8). The ERP does not store them: it lists
// which ones the applicant must attach to the printed admission form, from the applicant's own answers.
import { codeLabel } from './labels.js'

const LEVEL = { '8TH': '8th', '10TH': '10th', '12TH': '12th', DIPLOMA: 'Diploma', GRADUATE_AND_ABOVE: 'Graduate and above' }
const yes = value => value === true || value === 'Yes' || Number(value) === 1

// The admission undertaking the trainee (or guardian) signs. DGT CTS calendar: the ITI checks that the trainee holds no
// active admission in another CTS course and keeps an undertaking to that effect.
export const UNDERTAKING_POINTS = [
  'I do not hold an active admission in any other CTS course or ITI, and I have not hidden any such admission.',
  'The educational and other documents I have submitted are genuine.',
  'The details given in this admission form are correct.',
  'I accept the rules of the institute and the applicable CTS / DGT rules.',
]

// Declaration (section 9), in English and Hindi (owner's field list, 9 December 2026).
export const DECLARATION_POINTS = [
  'All information provided is correct. · दी गई सभी जानकारी सही है।',
  'Educational documents are genuine. · शैक्षणिक प्रमाण-पत्र असली हैं।',
  'Trade eligibility requirements are fulfilled. · व्यवसाय (ट्रेड) की पात्रता पूरी है।',
  'Institute rules and applicable DGT regulations are accepted. · संस्थान के नियम और DGT के लागू नियम स्वीकार हैं।',
]
// Anti-ragging and institute-rules undertaking signed by the trainee (and the parent / guardian).
export const ANTI_RAGGING_POINTS = [
  'I will not take part in or abet ragging in any form, inside or outside the institute. · मैं किसी भी रूप में रैगिंग नहीं करूँगा/करूँगी और न ही उसमें सहयोग करूँगा/करूँगी।',
  'I understand that ragging can lead to expulsion from the institute and action under the law. · रैगिंग करने पर संस्थान से निष्कासन और कानूनी कार्रवाई हो सकती है।',
  'I will follow the rules and discipline of the institute. · मैं संस्थान के नियमों और अनुशासन का पालन करूँगा/करूँगी।',
]
export const SOURCE_LABELS = { ITICAT_COUNSELLING: 'ITICAT counselling (BCECEB)', SPOT_MOPUP: 'Spot / Mop-up round', MANAGEMENT: 'Management seat (where State rules allow)' }
export const ROUND_LABELS = { ROUND_1: '1st round', ROUND_2: '2nd round', ROUND_3: '3rd round', MOP_UP: 'Mop-up round', SPOT: 'Spot round' }

/**
 * @param {{ category?: string, state_reservation_category?: string, bihar_domicile?: unknown, economically_weaker_section?: unknown, has_disability?: unknown, uid_number?: string, uid_masked?: string,
 *   uid_on_record?: string, qualifications?: Array<{ qualification_level?: string, subject_basis?: string }> }} a
 * @returns {Array<{ name: string, hindi: string, rule: string }>}
 */
export function requiredDocuments(a) {
  const levels = [...new Set((a.qualifications || []).map(row => row.qualification_level).filter(Boolean))]
  const docs = [
    { hindi: 'पासपोर्ट साइज़ फोटो', name: 'Passport-size photograph (paste on the form)', rule: 'Required' },
    { hindi: 'फ़ॉर्म पर आवेदक के हस्ताक्षर', name: 'Signature of the applicant on the form', rule: 'Required' },
    { hindi: 'योग्यता प्रमाण-पत्र / मार्कशीट', name: `Qualification certificate / marksheet${levels.length ? ` (${levels.map(level => LEVEL[level] || level).join(', ')})` : ''}`, rule: 'Required for each qualification recorded' },
    { hindi: 'जन्म तिथि का प्रमाण', name: 'Date of birth proof', rule: 'As applicable (if the qualification certificate does not show it)' },
  ]
  if ((a.qualifications || []).some(row => row.subject_basis === 'EQUIVALENT')) {
    docs.push({ hindi: 'समकक्षता का प्रमाण', name: 'Proof of equivalence (the order or notification relied on)', rule: 'Required: equivalent qualification recorded' })
  }
  if (a.category && a.category !== 'GENERAL') docs.push({ hindi: 'वर्ग प्रमाण-पत्र', name: `Category certificate (${a.category})`, rule: 'Required: category is not General' })
  // Bihar reservation category (5 December 2026): the State caste certificate backs BC, EBC, RCG, SC and ST.
  if (['BC', 'EBC', 'RCG'].includes(a.state_reservation_category)) docs.push({ hindi: 'बिहार जाति प्रमाण-पत्र', name: `Bihar caste certificate (${a.state_reservation_category})`, rule: 'Required: Bihar reservation category claimed' })
  if (yes(a.bihar_domicile)) docs.push({ hindi: 'बिहार निवास प्रमाण-पत्र', name: 'Bihar residential (domicile) certificate', rule: 'Required: Bihar permanent resident is Yes' })
  if (yes(a.economically_weaker_section) || a.state_reservation_category === 'EWS') docs.push({ hindi: 'EWS (आय एवं संपत्ति) प्रमाण-पत्र', name: 'EWS (income and asset) certificate', rule: 'Required: EWS claimed' })
  if (yes(a.has_disability)) docs.push({ hindi: 'दिव्यांगता प्रमाण-पत्र / UDID कार्ड', name: 'PwD certificate / UDID card', rule: 'Required: Person With Disability is Yes' })
  if (a.other_quota && a.other_quota !== 'NONE') docs.push({ hindi: 'अन्य कोटे का प्रमाण-पत्र', name: 'Certificate for the other quota claimed', rule: 'Required: other quota claimed' })
  if (a.admission_source && a.admission_source !== 'MANAGEMENT') {
    docs.push({ hindi: 'ITICAT एडमिट कार्ड', name: 'ITICAT admit card', rule: 'Required: ITICAT / spot admission' })
    docs.push({ hindi: 'ITICAT रैंक कार्ड', name: 'ITICAT rank card', rule: 'Required: ITICAT / spot admission' })
    if (a.admission_source === 'ITICAT_COUNSELLING') docs.push({ hindi: 'आवंटन पत्र', name: 'Allotment letter', rule: 'Required: ITICAT counselling admission' })
  }
  docs.push({ hindi: 'आधार की प्रति', name: 'Aadhaar copy', rule: yes(a.aadhaar_not_available) ? 'Not applicable (no Aadhaar: SIDH non-Aadhaar route)' : 'Required' })
  docs.push({ hindi: 'मेडिकल फिटनेस प्रमाण-पत्र', name: 'Medical fitness certificate', rule: 'Required: admission only after being declared medically fit' })
  docs.push({ hindi: 'चरित्र प्रमाण-पत्र / स्थानांतरण (TC)', name: 'Character certificate / Transfer (school leaving) certificate', rule: 'Required' })
  docs.push({ hindi: 'हस्ताक्षर किया प्रवेश वचन-पत्र', name: 'Signed admission undertaking', rule: 'Required' })
  docs.push({ hindi: 'हस्ताक्षर किया रैगिंग विरोधी शपथ-पत्र', name: 'Signed anti-ragging undertaking', rule: 'Required' })
  docs.push({ hindi: 'संस्थान द्वारा माँगा गया अन्य दस्तावेज़', name: 'Any other document asked for by the institute', rule: 'If required' })
  return docs
}

/**
 * A qualification's percentage: from its marks, or for a CBSE CGPA by the board's own CGPA x 9.5 (marked as derived).
 * Other boards convert differently, so their CGPA shows no percentage. Never used for eligibility.
 */
export function resultPercent(q) {
  if (Number(q.total_marks) > 0 && q.obtained_marks !== null && q.obtained_marks !== undefined && q.obtained_marks !== '')
    return `${(Number(q.obtained_marks) * 100 / Number(q.total_marks)).toFixed(2)}%`
  return Number(q.cgpa) > 0 && /\bCBSE\b|central board of secondary education/i.test(q.board_university || '')
    ? `${(Number(q.cgpa) * 9.5).toFixed(2)}% (CGPA × 9.5)` : ''
}

const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch])
const date = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
const address = (d, p) => [d[`${p}_address_line`], d[`${p}_village_city`], d[`${p}_post_office`] && `PO ${d[`${p}_post_office`]}`, d[`${p}_police_station`] && `PS ${d[`${p}_police_station`]}`, d[`${p}_block_locality`], d[`${p}_district`], d[`${p}_state`], d[`${p}_pin_code`]].filter(Boolean).join(', ')
const BASIS = { SCIENCE_MATHEMATICS: 'Science & Maths', VOCATIONAL_SAME_SECTOR: 'Vocational (same sector)', EQUIVALENT: 'Equivalent qualification', OTHER: 'Other subjects' }
const basis = q => [BASIS[q.subject_basis] || q.subject_basis,
  q.subject_basis === 'VOCATIONAL_SAME_SECTOR' && q.vocational_subject ? `${q.vocational_subject} (${q.vocational_sector})` : '',
  q.subject_basis === 'EQUIVALENT' ? q.equivalence_basis : ''].filter(Boolean).join(': ')

/** The submitted application as a printable admission form, with the documents to attach. */
export function admissionFormHtml(d) {
  const rows = pairs => pairs.map(([label, value]) => `<tr><th>${esc(label)}</th><td>${esc(value) || '&nbsp;'}</td></tr>`).join('')
  const section = (title, pairs) => `<h2>${esc(title)}</h2><table class="kv">${rows(pairs)}</table>`
  const qualifications = (d.qualifications || []).map(q => `<tr><td>${esc(LEVEL[q.qualification_level] || q.qualification_level)}</td>
    <td>${esc(q.board_university)}</td><td>${esc(q.institution_name || '')}</td><td>${esc([q.roll_number, q.certificate_number && `Cert. ${q.certificate_number}`].filter(Boolean).join(' / '))}</td><td>${esc(q.passing_year)}</td><td>${esc(q.total_marks ?? '-')}</td><td>${esc(q.obtained_marks ?? (q.cgpa ? `CGPA ${q.cgpa}` : '-'))}</td>
    <td>${esc(resultPercent(q) || '-')}</td><td>${esc(basis(q))}</td></tr>`).join('')
  const docs = requiredDocuments(d).map(doc => `<tr><td class="box">&#9744;</td><td>${esc(doc.name)}</td><td>${esc(doc.rule)}</td></tr>`).join('')
  const declarant = d.declared_by === 'GUARDIAN' ? 'Guardian' : 'Applicant'
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admission form ${esc(d.application_number || d.id)}</title><style>
  body{font:12px/1.4 Arial,sans-serif;color:#111;margin:24px}h1{font-size:18px;margin:0}h2{font-size:13px;margin:14px 0 4px;border-bottom:1px solid #999}
  .head{display:flex;justify-content:space-between;gap:16px}.photo{width:110px;height:130px;border:1px solid #333;display:flex;align-items:center;justify-content:center;text-align:center;font-size:11px}
  table{width:100%;border-collapse:collapse}th,td{border:1px solid #bbb;padding:3px 6px;text-align:left;vertical-align:top}.kv th{width:38%;background:#f3f3f3;font-weight:600}
  .box{width:22px;text-align:center;font-size:15px}ol{margin:4px 0 0 18px;padding:0}.sign{display:flex;justify-content:space-between;margin-top:36px}.sign div{border-top:1px solid #333;width:28%;padding-top:4px;text-align:center}
  @media print{body{margin:10mm}h2{break-after:avoid}.kv{break-inside:avoid}table{break-inside:auto}tr{break-inside:avoid}}</style></head><body>
  <div class="head"><div><h1>Admission Form</h1><div>${esc(d.institute_name)} · ITI MIS Code ${esc(d.mis_code)}</div>
  <div>Application number: <strong>${esc(d.application_number || 'Not numbered')}</strong> · Status: ${esc(codeLabel(d.admission_status))}</div></div><div class="photo">Paste passport-size photograph</div></div>
  ${section('1. Institute, batch & admission source', [['Trade', `${d.trade_name} (NCVT / DGT CTS)`], ['Unit / Shift', `Unit ${d.unit_number} · ${d.shift_name}`], ['Batch', d.batch_code], ['Academic year', d.academic_year], ['Dual mode', Number(d.is_dual_mode) ? 'Yes' : 'No'],
    ['Admission source', SOURCE_LABELS[d.admission_source] || 'Not recorded'],
    ...(d.admission_source && d.admission_source !== 'MANAGEMENT' ? [['ITICAT roll no. / rank / registration no.', [d.iticat_roll_number, d.iticat_rank, d.iticat_registration_number].map(v => v || '-').join(' / ')],
      ['Allotment letter no. / round', `${d.allotment_letter_number || '-'} / ${ROUND_LABELS[d.allotment_round] || '-'}`]] : [])])}
  ${section('2. Personal details', [['Trainee name', d.full_name], ['Father name', d.father_guardian_name], ['Mother name', d.mother_name], ['Guardian name', d.guardian_name || '-'], ['Date of birth', date(d.date_of_birth)], ['Gender', codeLabel(d.gender)],
    ['Marital status / Blood group', `${codeLabel(d.marital_status) || '-'} / ${d.blood_group || '-'}`], ['Nationality / Religion', `${d.nationality || '-'} / ${codeLabel(d.religion) || '-'}`],
    ['Mobile number', d.mobile_number], ['Alternate mobile', d.alternate_mobile || '-'], ['Email ID', d.email || 'Not given']])}
  ${section('3. Category & disability', [['Category', d.category], ['Economic Weaker Section', Number(d.economically_weaker_section) ? 'Yes' : 'No'],
    ['Bihar reservation category', d.state_reservation_category || 'Not recorded'], ['Bihar permanent resident', d.bihar_domicile === null || d.bihar_domicile === undefined ? 'Not recorded' : Number(d.bihar_domicile) ? 'Yes' : 'No'],
    ...(d.bc_ebc_certificate_number ? [['Caste certificate (no. / date / authority)', `${d.bc_ebc_certificate_number} / ${date(d.bc_ebc_certificate_issue_date)} / ${d.caste_certificate_authority || '-'}`]] : []),
    ...(d.ews_certificate_number ? [['EWS certificate no.', d.ews_certificate_number]] : []), ...(d.residential_certificate_number ? [['Residential certificate no.', d.residential_certificate_number]] : []),
    ['Person With Disability', Number(d.has_disability) ? `Yes (${codeLabel(d.pwd_category)}, ${d.pwd_percentage ?? '-'}%, UDID ${d.udid_number || '-'})` : 'No'],
    ['Other quota', d.other_quota && d.other_quota !== 'NONE' ? `${codeLabel(d.other_quota)}: ${d.other_quota_detail || ''}` : 'None']])}
  ${section('4. Address', [['Permanent address', address(d, 'perm') || 'Not recorded'], ['Correspondence address', Number(d.corr_same_as_permanent) ? 'Same as permanent' : address(d, 'corr') || 'Not recorded']])}
  <h2>5. Educational qualification</h2><table class="kv">${rows([['Highest qualification', LEVEL[d.highest_qualification] || d.highest_qualification], ['Used for trade eligibility', LEVEL[d.eligibility_qualification] || d.eligibility_qualification || 'Not recorded'], ['Trade entry qualification', [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' ')],
    ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis) ? [['Verified by the Principal against the certificate', d.eligibility_verified_on ? `${d.eligibility_verified_by} on ${date(d.eligibility_verified_on)}` : 'Pending (at approval)']] : [])])}</table>
  <table style="margin-top:4px"><tr><th>Examination</th><th>Board / University</th><th>School / College</th><th>Roll / certificate no.</th><th>Year</th><th>Total</th><th>Obtained</th><th>%</th><th>Subjects</th></tr>${qualifications || '<tr><td colspan="9">No records</td></tr>'}</table>
  ${section('6. Admission details', [['Admission date', date(d.admitted_on)], ['Trainee type (SIDH)', codeLabel(d.trainee_type)],
    ['Medical fitness certificate', d.medical_fitness_certified === null || d.medical_fitness_certified === undefined ? 'Not recorded' : yes(d.medical_fitness_certified) ? 'Received' : 'Awaited'],
    ['Hostel required', d.hostel_required === null || d.hostel_required === undefined ? '-' : yes(d.hostel_required) ? 'Yes' : 'No'], ['Admission undertaking', Number(d.admission_undertaking) ? 'Signed undertaking on file (text below)' : 'Not recorded'], ['SRN', d.state_registration_number || 'Issued at the DET portal upload'], ['PRN', d.prn || 'After SIDH verification']])}
  <p><strong>Undertaking.</strong> I undertake that:</p><ol>${UNDERTAKING_POINTS.map(point => `<li>${esc(point)}</li>`).join('')}</ol>
  ${section('7. Identity, bank & digital verification', [['Aadhaar number', yes(d.aadhaar_not_available) ? 'No Aadhaar (SIDH non-Aadhaar route)' : d.uid_masked || 'Not given'],
    ['Bank account (DBT)', d.bank_account_number ? `${d.bank_account_holder} · ${d.bank_name} · IFSC ${d.bank_ifsc} · A/c ${d.bank_account_number}` : 'Not given'], ['APAAR ID', d.apaar_id ? `${d.apaar_id} (consent recorded)` : 'Not given'], ['SIDH status', codeLabel(d.portal_status)]])}
  <h2>8. Documents to attach with this form</h2><table><tr><th></th><th>Document</th><th>Requirement</th></tr>${docs}</table>
  <h2>9. Declaration · घोषणा</h2><p>I confirm that:</p><ol>${DECLARATION_POINTS.map(point => `<li>${esc(point)}</li>`).join('')}</ol>
  <p><strong>Anti-ragging undertaking · रैगिंग विरोधी शपथ.</strong></p><ol>${ANTI_RAGGING_POINTS.map(point => `<li>${esc(point)}</li>`).join('')}</ol>
  <p>${Number(d.declaration_accepted) ? `Accepted by ${esc(declarant.toLowerCase())} ${esc(d.declared_by_name)} on ${esc(date(d.declared_on))}${d.declared_place ? ` at ${esc(d.declared_place)}` : ''}.` : 'Declaration not recorded.'}</p>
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
