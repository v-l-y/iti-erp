// Supporting documents for an admission (final admission form, section 8). The ERP does not store them: it lists
// which ones the applicant must attach to the printed admission form, from the applicant's own answers.
import { codeLabel, courseSession, sessionLabel } from './labels.js'

const LEVEL = { '8TH': '8th', '10TH': '10th', '12TH': '12th', DIPLOMA: 'Diploma', GRADUATE_AND_ABOVE: 'Graduate and above', OTHER: 'Other' }
const yes = value => value === true || value === 'Yes' || Number(value) === 1

// The admission undertaking the trainee (or guardian) signs. DGT CTS calendar: the ITI checks that the trainee holds no
// active admission in another CTS course and keeps an undertaking to that effect.
export const UNDERTAKING_POINTS = [
  'I do not hold an active admission in any other CTS course or ITI, and I have not hidden any such admission.',
  'The educational and other documents I have submitted are genuine.',
  'The details given in this admission form are correct.',
  'I accept the rules of the institute and the applicable CTS / DGT rules.',
]

export const UNDERTAKING_HINDI = [
  'मेरा किसी और CTS कोर्स या ITI में चालू प्रवेश नहीं है और मैंने ऐसा कोई प्रवेश छिपाया नहीं है।',
  'मेरे जमा किए शैक्षणिक और अन्य दस्तावेज़ असली हैं।',
  'इस प्रवेश फ़ॉर्म में दी गई जानकारी सही है।',
  'मुझे संस्थान के नियम और CTS / DGT के लागू नियम स्वीकार हैं।',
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

// What each document's rule says, in Hindi.
const RULE_HINDI = {
  Required: 'ज़रूरी', 'Required for each qualification recorded': 'दर्ज की गई हर योग्यता के लिए ज़रूरी', 'If required': 'माँगे जाने पर',
  'As applicable (if the qualification certificate does not show it)': 'यदि योग्यता प्रमाण-पत्र में जन्म तिथि न हो',
  'Required: equivalent qualification recorded': 'ज़रूरी: समकक्ष योग्यता दर्ज है', 'Required: category is not General': 'ज़रूरी: वर्ग General नहीं है',
  'Required: Bihar reservation category claimed': 'ज़रूरी: बिहार आरक्षण वर्ग लिया है', 'Required: Bihar permanent resident is Yes': 'ज़रूरी: बिहार का स्थायी निवासी है',
  'Required: EWS claimed': 'ज़रूरी: EWS लिया है', 'Required: Person With Disability is Yes': 'ज़रूरी: दिव्यांग है', 'Required: other quota claimed': 'ज़रूरी: अन्य कोटा लिया है',
  'Required: ITICAT / spot admission': 'ज़रूरी: ITICAT / स्पॉट प्रवेश', 'Required: ITICAT counselling admission': 'ज़रूरी: ITICAT काउंसलिंग से प्रवेश',
  'Not applicable (no Aadhaar: SIDH non-Aadhaar route)': 'लागू नहीं (आधार नहीं है)', 'If received (not required for approval)': 'मिला हो तो लगाएँ (मंज़ूरी के लिए ज़रूरी नहीं)',
}

/**
 * @param {{ category?: string, state_reservation_category?: string, bihar_domicile?: unknown, economically_weaker_section?: unknown, has_disability?: unknown, uid_number?: string, uid_masked?: string,
 *   uid_on_record?: string, qualifications?: Array<{ qualification_level?: string, qualification_name?: string, subject_basis?: string }> }} a
 * @returns {Array<{ name: string, hindi: string, rule: string, ruleHindi: string }>}
 */
export function requiredDocuments(a) {
  const levels = [...new Set((a.qualifications || []).map(row => row.qualification_level === 'OTHER' && row.qualification_name || row.qualification_level).filter(Boolean))]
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
  if (['SC', 'ST', 'BC', 'EBC', 'RCG'].includes(a.state_reservation_category)) docs.push({ hindi: 'बिहार जाति प्रमाण-पत्र', name: `Bihar caste certificate (${a.state_reservation_category})`, rule: 'Required: Bihar reservation category claimed' })
  if (yes(a.bihar_domicile)) docs.push({ hindi: 'बिहार आवासीय प्रमाण-पत्र', name: 'Bihar residential (domicile) certificate', rule: 'Required: Bihar permanent resident is Yes' })
  if (yes(a.economically_weaker_section) || a.state_reservation_category === 'EWS') docs.push({ hindi: 'EWS (आय एवं संपत्ति) प्रमाण-पत्र', name: 'EWS (income and asset) certificate', rule: 'Required: EWS claimed' })
  if (yes(a.has_disability)) docs.push({ hindi: 'दिव्यांगता प्रमाण-पत्र / UDID कार्ड', name: 'PwD certificate / UDID card', rule: 'Required: Person With Disability is Yes' })
  if (a.other_quota && a.other_quota !== 'NONE') docs.push({ hindi: 'अन्य कोटे का प्रमाण-पत्र', name: 'Certificate for the other quota claimed', rule: 'Required: other quota claimed' })
  if (a.admission_source && a.admission_source !== 'MANAGEMENT') {
    docs.push({ hindi: 'ITICAT एडमिट कार्ड', name: 'ITICAT admit card', rule: 'Required: ITICAT / spot admission' })
    docs.push({ hindi: 'ITICAT रैंक कार्ड', name: 'ITICAT rank card', rule: 'Required: ITICAT / spot admission' })
    if (a.admission_source === 'ITICAT_COUNSELLING') docs.push({ hindi: 'आवंटन पत्र', name: 'Allotment letter', rule: 'Required: ITICAT counselling admission' })
  }
  docs.push({ hindi: 'आधार की प्रति', name: 'Aadhaar copy', rule: yes(a.aadhaar_not_available) ? 'Not applicable (no Aadhaar: SIDH non-Aadhaar route)' : 'Required' })
  // D2 (4 December 2026): whenever an APAAR ID is given, the signed consent form is part of the printed checklist.
  if (a.apaar_id) docs.push({ hindi: 'हस्ताक्षरित APAAR सहमति फ़ॉर्म', name: 'Signed APAAR consent form', rule: 'Required' })
  docs.push({ hindi: 'मेडिकल फिटनेस प्रमाण-पत्र', name: 'Medical fitness certificate', rule: 'If received (not required for approval)' })
  docs.push({ hindi: 'चरित्र प्रमाण-पत्र / स्थानांतरण (TC)', name: 'Character certificate / Transfer (school leaving) certificate', rule: 'Required' })
  docs.push({ hindi: 'हस्ताक्षर किया प्रवेश वचन-पत्र', name: 'Signed admission undertaking', rule: 'Required' })
  docs.push({ hindi: 'हस्ताक्षर किया रैगिंग विरोधी वचन-पत्र', name: 'Signed anti-ragging undertaking', rule: 'Required' })
  docs.push({ hindi: 'संस्थान द्वारा माँगा गया अन्य दस्तावेज़', name: 'Any other document asked for by the institute', rule: 'If required' })
  return docs.map(doc => ({ ...doc, ruleHindi: RULE_HINDI[doc.rule] }))
}

/** Trainee type as shown in the form. SIDH (and the database) hold it as Trainee / Private plus Dual Mode. */
export const TRAINEE_TYPES = { REGULAR: 'Regular (CTS)', DST: 'DST (Dual System of Training)', PRIVATE: 'Private Candidate' }
export const traineeType = (type, dual) => type === 'PRIVATE' ? 'PRIVATE' : Number(dual) ? 'DST' : 'REGULAR'
/** @param {{ trainee_type?: string, is_dual_mode?: number | boolean }} d */
export const traineeTypeText = d => d.trainee_type ? `${TRAINEE_TYPES[traineeType(d.trainee_type, d.is_dual_mode)]} · SIDH: ${d.trainee_type === 'PRIVATE' ? 'Private' : 'Trainee'}` : ''

/**
 * A qualification's percentage: from its marks, or for a CBSE class 10 CGPA by the board's own CGPA x 9.5 (marked as derived).
 * Other boards and classes convert differently, so their CGPA shows no percentage. Never used for eligibility.
 */
export function resultPercent(q) {
  if (Number(q.total_marks) > 0 && q.obtained_marks !== null && q.obtained_marks !== undefined && q.obtained_marks !== '')
    return `${(Number(q.obtained_marks) * 100 / Number(q.total_marks)).toFixed(2)}%`
  return Number(q.cgpa) > 0 && q.qualification_level === '10TH' && /\bCBSE\b|central board of secondary education/i.test(q.board_university || '')
    ? `${(Number(q.cgpa) * 9.5).toFixed(2)}% (CGPA × 9.5)` : ''
}

const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch])
const date = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
const address = (d, p) => [d[`${p}_address_line`], d[`${p}_village_city`], d[`${p}_post_office`] && `PO ${d[`${p}_post_office`]}`, d[`${p}_police_station`] && `PS ${d[`${p}_police_station`]}`, d[`${p}_block_locality`], d[`${p}_district`], d[`${p}_state`], d[`${p}_pin_code`]].filter(Boolean).join(', ')
const BASIS = { SCIENCE_MATHEMATICS: 'Science & Maths', VOCATIONAL_SAME_SECTOR: 'Vocational (same sector)', EQUIVALENT: 'Equivalent qualification', OTHER: 'Other subjects' }
const given = value => value !== null && value !== undefined
const basis = q => [BASIS[q.subject_basis] || q.subject_basis,
  q.subject_basis === 'VOCATIONAL_SAME_SECTOR' && q.vocational_subject ? `${q.vocational_subject} (${q.vocational_sector})` : '',
  q.subject_basis === 'EQUIVALENT' ? q.equivalence_basis : '',
  given(q.mathematics_passed) && given(q.science_passed) ? `Maths ${Number(q.mathematics_passed) ? 'passed' : 'not passed'}, Science ${Number(q.science_passed) ? 'passed' : 'not passed'}` : ''].filter(Boolean).join(': ')

/** Subject marks of a saved record (JSON text), as "Science 60/100, Mathematics 55/100". */
export function subjectMarksText(q) {
  let subjects
  try { subjects = typeof q.subject_marks === 'string' ? JSON.parse(q.subject_marks) : q.subject_marks } catch { subjects = [] }
  return (subjects || []).map(item => `${item.subject} ${Number(item.obtained_marks)}/${Number(item.max_marks)}`).join(', ')
}

/** Course length in words: 24 -> "2 years (24 months)", 6 -> "6 months". */
export function courseDuration(months) {
  const m = Number(months)
  if (!(m > 0)) return 'Not recorded'
  return m % 12 ? `${m} months` : `${m / 12} ${m === 12 ? 'year' : 'years'} (${m} months)`
}

/** The submitted application as a printable admission form, with the documents to attach. */
export function admissionFormHtml(d) {
  // "English / हिंदी": the Hindi part smaller, on the same line where it fits.
  const bi = text => {
    const value = String(text ?? ''), first = value.search(/[\u0900-\u097F]/)
    const cut = first < 0 ? -1 : Math.max(value.lastIndexOf(' / ', first), value.lastIndexOf(' · ', first))
    return cut < 0 ? esc(value) : `${esc(value.slice(0, cut))} <span class="hi">/ ${esc(value.slice(cut + 3))}</span>`
  }
  // Two fields to a line; a long value takes the whole line.
  const rows = pairs => {
    const out = []
    let left = null
    const cell = ([label, value], wide) => `<th>${bi(label)}</th><td${wide ? ' colspan="3"' : ''}>${bi(value) || '&nbsp;'}</td>`
    for (const pair of pairs) {
      const wide = String(pair[1] ?? '').length > 36
      if (left && !wide) { out.push(cell(left) + cell(pair)); left = null; continue }
      if (left) { out.push(cell(left, true)); left = null }
      if (wide) out.push(cell(pair, true))
      else left = pair
    }
    if (left) out.push(cell(left, true))
    return out.map(row => `<tr>${row}</tr>`).join('')
  }
  const section = (title, pairs) => `<h2>${bi(title)}</h2><table class="kv"><colgroup><col class="l"><col class="v"><col class="l"><col class="v"></colgroup>${rows(pairs)}</table>`
  const qualifications = (d.qualifications || []).map(q => `<tr><td>${esc(q.qualification_level === 'OTHER' && q.qualification_name || LEVEL[q.qualification_level] || q.qualification_level)}</td>
    <td>${esc(q.board_university)}</td><td>${esc(q.institution_name || '')}</td><td>${esc([q.roll_code && `Code ${q.roll_code}`, q.roll_number, q.certificate_number && `Cert. ${q.certificate_number}`].filter(Boolean).join(' / '))}</td><td>${esc(q.passing_year)}</td><td>${esc(q.total_marks ?? '-')}</td><td>${esc(q.obtained_marks ?? (q.cgpa ? `CGPA ${q.cgpa}` : q.grade ? `Grade ${q.grade}` : q.result_type === 'APPEARING' ? 'Appearing' : '-'))}</td>
    <td style="white-space:nowrap">${esc(resultPercent(q) || '-')}</td><td>${esc([basis(q), subjectMarksText(q)].filter(Boolean).join('; '))}</td></tr>`).join('')
  const docCells = requiredDocuments(d).map(doc => `<td><span class="box">&#9744;</span> ${bi(`${doc.name} / ${doc.hindi}`)}<br><small>${bi(`${doc.rule} / ${doc.ruleHindi}`)}</small></td>`)
  const docs = docCells.map((cell, index) => index % 2 ? '' : `<tr>${cell}${docCells[index + 1] || '<td></td>'}</tr>`).join('')
  const declarant = d.declared_by === 'GUARDIAN' ? 'guardian / अभिभावक' : 'applicant / आवेदक'
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Admission form ${esc(d.application_number || d.id)}</title><style>
  @page{size:A4;margin:8mm 10mm 11mm;@bottom-left{content:"${esc(d.application_number || '')}";font:8pt Arial,sans-serif}@bottom-right{content:"Page " counter(page) " of " counter(pages);font:8pt Arial,sans-serif}}
  body{font:9.5pt/1.2 Arial,sans-serif;color:#111;margin:24px}h1{font-size:15pt;line-height:1.5;margin:0}h2{font-size:10pt;margin:6px 0 2px;break-after:avoid}p{margin:3px 0}.hi{font-size:.88em;font-weight:400}small{font-size:8pt;color:#333}
  .head{display:flex;justify-content:space-between;gap:16px}.photo{width:30mm;height:34mm;flex:none;border:1px solid #333;display:flex;align-items:center;justify-content:center;text-align:center;font-size:8pt}
  table{width:100%;border-collapse:collapse}th,td{border:1px solid #bbb;padding:1px 5px;text-align:left;vertical-align:top;overflow-wrap:break-word}.kv{table-layout:fixed}.l{width:29%}.v{width:21%}.kv th{background:#f3f3f3;font-weight:600}.kv td{overflow-wrap:anywhere}
  .exams{margin-top:4px;break-inside:avoid}.docs{table-layout:fixed}.docs td{width:50%}.box{font-size:12pt;line-height:1}ol{margin:2px 0 0 18px;padding:0}.sign{display:flex;justify-content:space-between;margin-top:12mm}.sign div{border-top:1px solid #333;width:30%;padding-top:3px;text-align:center;font-size:8.5pt}
  .keep{break-inside:avoid;padding-top:3px}@media print{body{margin:0;-webkit-print-color-adjust:exact}tr,li{break-inside:avoid}.lead{break-after:avoid}}</style></head><body>
  <div class="head"><div><h1>Admission Form / प्रवेश फ़ॉर्म</h1><div>${esc(d.institute_name)} · ITI MIS Code / MIS कोड ${esc(d.mis_code)}</div>
  <div>Application number / आवेदन संख्या: <strong>${esc(d.application_number || 'Not numbered')}</strong> · Status / स्थिति: ${esc(codeLabel(d.admission_status))}</div></div><div class="photo">Paste passport-size photograph / पासपोर्ट साइज़ फोटो चिपकाएँ</div></div>
  ${section('1. Institute & admission source / संस्थान और प्रवेश का माध्यम', [['Trade / ट्रेड', `${d.trade_name} (NCVT / DGT CTS)`], ['Unit / Shift / यूनिट / पाली', `Unit ${d.unit_number} · ${d.shift_name}`], ['Academic session / शैक्षणिक सत्र', sessionLabel(d.academic_year)], ['Course duration, session / कोर्स की अवधि, सत्र', `${courseDuration(d.duration_months)}, ${courseSession(d.academic_year, d.duration_months)}`], ['Dual mode / ड्यूल मोड', Number(d.is_dual_mode) ? 'Yes' : 'No'],
    ['Admission source / प्रवेश का माध्यम', SOURCE_LABELS[d.admission_source] || 'Not recorded'],
    ...(d.admission_source && d.admission_source !== 'MANAGEMENT' ? [['ITICAT roll no. / rank / registration no. / रोल नं. / रैंक / रजिस्ट्रेशन नं.', [d.iticat_roll_number, d.iticat_rank, d.iticat_registration_number].map(v => v || '-').join(' / ')],
      ['Allotment letter no. / round / आवंटन पत्र संख्या / राउंड', `${d.allotment_letter_number || '-'} / ${ROUND_LABELS[d.allotment_round] || '-'}`]] : [])])}
  ${section('2. Personal details / व्यक्तिगत विवरण', [['Trainee name / प्रशिक्षु का नाम', d.full_name], ['Father name / पिता का नाम', d.father_guardian_name], ['Mother name / माता का नाम', d.mother_name || 'Not recorded'], ['Guardian name / अभिभावक का नाम', d.guardian_name || '-'], ['Date of birth / जन्म तिथि', date(d.date_of_birth) || 'Not recorded'], ['Gender / लिंग', d.gender ? codeLabel(d.gender) : 'Not recorded'],
    ['Marital status / Blood group / वैवाहिक स्थिति / रक्त समूह', `${codeLabel(d.marital_status) || '-'} / ${d.blood_group || '-'}`], ['Nationality / Religion / राष्ट्रीयता / धर्म', `${d.nationality || '-'} / ${codeLabel(d.religion) || '-'}`],
    ['Mobile number / मोबाइल नंबर', d.mobile_number], ['Alternate mobile / दूसरा मोबाइल', d.alternate_mobile || '-'], ['Email ID / ईमेल', d.email || 'Not given']])}
  ${section('3. Category & disability / वर्ग और दिव्यांगता', [['Category / वर्ग', d.category === 'GENERAL' ? 'General' : d.category || 'Not recorded'], ['Economic Weaker Section / आर्थिक रूप से कमज़ोर वर्ग', given(d.economically_weaker_section) ? Number(d.economically_weaker_section) ? 'Yes' : 'No' : 'Not recorded'],
    ['Bihar reservation category / बिहार आरक्षण वर्ग', d.state_reservation_category || 'Not recorded'], ['Bihar permanent resident / बिहार के स्थायी निवासी', d.bihar_domicile === null || d.bihar_domicile === undefined ? 'Not recorded' : Number(d.bihar_domicile) ? 'Yes' : 'No'],
    ...(d.bc_ebc_certificate_number ? [['Caste certificate (no. / date / authority) / जाति प्रमाण-पत्र (संख्या / तारीख / अधिकारी)', `${d.bc_ebc_certificate_number} / ${date(d.bc_ebc_certificate_issue_date)} / ${d.caste_certificate_authority || '-'}`]] : []),
    ...(d.ews_certificate_number || d.ews_certificate_issue_date || d.ews_certificate_authority ? [['EWS certificate (no. / date / authority) / EWS प्रमाण-पत्र (संख्या / तारीख / अधिकारी)', `${d.ews_certificate_number || '-'} / ${date(d.ews_certificate_issue_date) || '-'} / ${d.ews_certificate_authority || '-'}`]] : []),
    ...(d.residential_certificate_number || d.residential_certificate_issue_date || d.residential_certificate_authority ? [['Residential certificate (no. / date / authority) / आवासीय प्रमाण-पत्र (संख्या / तारीख / अधिकारी)', `${d.residential_certificate_number || '-'} / ${date(d.residential_certificate_issue_date) || '-'} / ${d.residential_certificate_authority || '-'}`]] : []),
    ['Person With Disability / दिव्यांग', Number(d.has_disability) ? `Yes (${codeLabel(d.pwd_category)}, ${d.pwd_percentage ?? '-'}%, UDID ${d.udid_number || '-'})` : given(d.has_disability) ? 'No' : 'Not recorded'],
    ['Other quota / अन्य कोटा', d.other_quota && d.other_quota !== 'NONE' ? `${codeLabel(d.other_quota)}: ${d.other_quota_detail || ''}` : 'None']])}
  ${section('4. Address / पता', [['Permanent address / स्थायी पता', address(d, 'perm') || 'Not recorded'], ['Correspondence address / पत्राचार का पता', Number(d.corr_same_as_permanent) ? 'Same as permanent' : address(d, 'corr') || 'Not recorded']])}
  <div><h2>${bi('5. Educational qualification / शैक्षणिक योग्यता')}</h2><table class="kv"><colgroup><col class="l"><col class="v"><col class="l"><col class="v"></colgroup>${rows([['Highest qualification / सबसे ऊँची योग्यता', LEVEL[d.highest_qualification] || 'Not recorded'], ['Used for trade eligibility / ट्रेड की पात्रता किस योग्यता से', d.eligibility_qualification === 'OTHER' ? (d.qualifications || []).find(q => q.qualification_level === 'OTHER')?.qualification_name || 'Other' : LEVEL[d.eligibility_qualification] || d.eligibility_qualification || 'Not recorded'], ['Trade entry qualification / ट्रेड के लिए ज़रूरी योग्यता', [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' ')],
    ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis) ? [['Verified by the Principal against the certificate / Principal ने प्रमाण-पत्र से मिलाया', d.eligibility_verified_on ? `${d.eligibility_verified_by} on ${date(d.eligibility_verified_on)}` : 'Pending (at approval)']] : [])])}</table>
  <table class="exams"><tr><th>${bi('Examination / परीक्षा')}</th><th>${bi('Board / बोर्ड')}</th><th>${bi('School / स्कूल')}</th><th>${bi('Roll / certificate no. / रोल या प्रमाण-पत्र सं.')}</th><th>${bi('Year / वर्ष')}</th><th>${bi('Total / कुल')}</th><th>${bi('Obtained / प्राप्त')}</th><th>${bi('%')}</th><th>${bi('Subjects / विषय')}</th></tr>${qualifications || '<tr><td colspan="9">No records / कोई नहीं</td></tr>'}</table></div>
  ${section('6. Admission details / प्रवेश का विवरण', [['Admission date / प्रवेश की तारीख', date(d.admitted_on)], ['Trainee type / प्रशिक्षु का प्रकार', traineeTypeText(d)],
    ['Medical fitness certificate (no. / date / issuer) / मेडिकल फिटनेस प्रमाण-पत्र (संख्या / तारीख / जारीकर्ता)', d.medical_certificate_number || d.medical_certificate_issue_date || d.medical_certificate_issuer ? [d.medical_certificate_number || '-', date(d.medical_certificate_issue_date) || '-', d.medical_certificate_issuer || '-'].join(' / ') : yes(d.medical_fitness_certified) ? 'Received' : 'Not recorded'],
    ['TC / character certificate (no. / date / issuing school) / टीसी या चरित्र प्रमाण-पत्र (संख्या / तारीख / स्कूल)', [d.tc_certificate_number || 'Not recorded', date(d.tc_certificate_issue_date), d.tc_certificate_issuing_school].filter(Boolean).join(' / ')],
    ['Previous ITI / CTS training / पहले की ITI / CTS प्रशिक्षण', d.previous_iti_training === null || d.previous_iti_training === undefined ? 'Not recorded' : yes(d.previous_iti_training) ? ['Yes', d.previous_iti_name, d.previous_iti_trade, d.previous_iti_session, d.previous_iti_enrolment_number].filter(Boolean).join(' / ') : 'No'],
    ['Hostel required / छात्रावास चाहिए', d.hostel_required === null || d.hostel_required === undefined ? '-' : yes(d.hostel_required) ? 'Yes' : 'No'], ['Admission undertaking / प्रवेश वचन-पत्र', Number(d.admission_undertaking) ? 'Signed undertaking on file (text below) / हस्ताक्षर किया जमा है' : 'To be signed below / नीचे हस्ताक्षर करें'], ['SRN', d.state_registration_number || 'Issued at the DET portal upload'], ['PRN', d.prn || 'After SIDH verification']])}
  <div><p class="lead"><strong>Undertaking / वचन-पत्र.</strong> I undertake that / मैं वचन देता/देती हूँ कि:</p><ol>${UNDERTAKING_POINTS.map((point, i) => `<li>${esc(point)} <span class="hi">· ${esc(UNDERTAKING_HINDI[i])}</span></li>`).join('')}</ol></div>
  ${section('7. Identity, bank & digital verification / पहचान, बैंक और डिजिटल सत्यापन', [['Aadhaar number / आधार नंबर', yes(d.aadhaar_not_available) ? 'No Aadhaar (SIDH non-Aadhaar route)' : d.uid_masked || 'Not given'],
    ['Bank account (DBT) / बैंक खाता', d.bank_account_masked ? `${d.bank_account_holder} · ${d.bank_name} · IFSC ${d.bank_ifsc} · A/c ${d.bank_account_masked}` : 'Not given'], ['APAAR ID / अपार आईडी', d.apaar_id ? `${d.apaar_id} (consent recorded${d.apaar_consent_form_reference ? `; form ${d.apaar_consent_form_reference} signed by ${codeLabel(d.apaar_consent_signed_by) || '-'} on ${date(d.apaar_consent_signed_at)}` : ''})` : 'Not given'], ['SIDH status / SIDH की स्थिति', codeLabel(d.portal_status)]])}
  <h2>${bi('8. Documents to attach with this form / साथ लगाने वाले दस्तावेज़')}</h2><table class="docs">${docs}</table>
  <div><h2>${bi('9. Declaration · घोषणा')}</h2><p class="lead">I confirm that / मैं पुष्टि करता/करती हूँ कि:</p><ol>${DECLARATION_POINTS.map(point => `<li>${bi(point)}</li>`).join('')}</ol>
  <div class="keep"><p class="lead"><strong>Anti-ragging undertaking · रैगिंग विरोधी वचन-पत्र.</strong></p><ol>${ANTI_RAGGING_POINTS.map(point => `<li>${bi(point)}</li>`).join('')}</ol>
  <p>${Number(d.declaration_accepted) ? `Accepted by / स्वीकार किया: ${esc(declarant)} ${esc(d.declared_by_name)}, ${esc(date(d.declared_on))}${d.declared_place ? `, ${esc(d.declared_place)}` : ''}.` : 'Declaration not recorded / घोषणा दर्ज नहीं.'}</p>
  <div class="sign"><div>Signature of the applicant / आवेदक के हस्ताक्षर</div><div>Signature of the parent / guardian / माता-पिता या अभिभावक के हस्ताक्षर</div><div>Signature of the Principal with seal / Principal के हस्ताक्षर और मुहर</div></div></div></div>
  </body></html>`
}

/** Opens the printable form in a new tab and starts printing; returns false when the browser blocked the tab. */
export function printAdmissionForm(d) {
  const tab = window.open('', '_blank')
  if (!tab) return false
  tab.opener = null
  tab.document.open()
  tab.document.write(admissionFormHtml(d))
  tab.document.close()
  tab.focus()
  tab.print()
  return true
}
