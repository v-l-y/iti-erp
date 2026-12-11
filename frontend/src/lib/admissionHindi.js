// Admission form wording in English / Hindi (owner's instruction, 11 December 2026). Only what the form shows changes:
// field names, values and rules stay as they are. Government terms (OBC, SC, ST, ITICAT, SIDH, UDID, IFSC) are kept.
const LABELS = {
  admission_id: 'आवेदन', principal_note: 'Principal ने क्या सुधारने को कहा', resubmission_note: 'दोबारा जमा करने की टिप्पणी',
  batch_id: 'बैच', info_mis_code: 'ITI का नाम · MIS कोड', info_trade: 'ट्रेड', info_unit: 'यूनिट', info_shift: 'पाली', info_intake: 'शैक्षणिक सत्र',
  info_duration: 'कोर्स की अवधि', dgt_session_code: 'सत्र कोड', is_dual_mode: 'ड्यूल मोड', info_window: 'प्रवेश की तारीखें और सीटें',
  admission_source: 'प्रवेश किस माध्यम से', iticat_roll_number: 'ITICAT रोल नंबर', iticat_rank: 'ITICAT रैंक', iticat_registration_number: 'ITICAT रजिस्ट्रेशन नंबर',
  allotment_letter_number: 'आवंटन पत्र संख्या', allotment_round: 'काउंसलिंग राउंड',
  reuse_student_id: 'पुराने छात्र का दोबारा प्रवेश', full_name: 'प्रशिक्षु का नाम (अंग्रेज़ी में)', match_warning: '10वीं के सर्टिफिकेट से मिलाएँ',
  father_guardian_name: 'पिता का नाम', mother_name: 'माता का नाम', guardian_name: 'अभिभावक का नाम (यदि हो)', date_of_birth: 'जन्म तिथि', gender: 'लिंग',
  marital_status: 'वैवाहिक स्थिति', blood_group: 'रक्त समूह', nationality: 'राष्ट्रीयता', religion: 'धर्म (वैकल्पिक)',
  mobile_number: 'मोबाइल नंबर', alternate_mobile: 'दूसरा मोबाइल नंबर', email: 'ईमेल',
  category: 'वर्ग (SIDH के लिए)', economically_weaker_section: 'आर्थिक रूप से कमज़ोर वर्ग (EWS)', state_reservation_category: 'बिहार आरक्षण वर्ग', bihar_domicile: 'बिहार के स्थायी निवासी?',
  bc_ebc_certificate_number: 'जाति प्रमाण-पत्र संख्या', bc_ebc_certificate_issue_date: 'जाति प्रमाण-पत्र जारी होने की तारीख', caste_certificate_authority: 'किस अधिकारी ने जारी किया',
  ews_certificate_number: 'EWS प्रमाण-पत्र संख्या', residential_certificate_number: 'निवास प्रमाण-पत्र संख्या',
  has_disability: 'दिव्यांग हैं?', pwd_category: 'दिव्यांगता का प्रकार', pwd_percentage: 'दिव्यांगता प्रतिशत', udid_number: 'UDID / दिव्यांगता प्रमाण-पत्र संख्या',
  other_quota: 'कोई अन्य कोटा', other_quota_detail: 'कोटा प्रमाण-पत्र संख्या / विवरण',
  corr_same_as_permanent: 'पत्राचार का पता यही है?', highest_qualification: 'सबसे ऊँची योग्यता', qualifications: 'पढ़ाई का विवरण',
  eligibility_qualification: 'ट्रेड की पात्रता किस योग्यता से', eligibility_check: 'Principal की जाँच', info_entry: 'इस ट्रेड के लिए ज़रूरी योग्यता',
  admitted_on: 'प्रवेश की तारीख', trainee_type: 'प्रशिक्षु का प्रकार', medical_fitness_certified: 'मेडिकल फिटनेस प्रमाण-पत्र मिला?', hostel_required: 'छात्रावास चाहिए?',
  undertaking_points: 'प्रवेश वचन-पत्र: प्रशिक्षु (या अभिभावक) इन बातों पर हस्ताक्षर करता है', admission_undertaking: 'हस्ताक्षर किया प्रवेश वचन-पत्र जमा है?', admission_numbers: 'नंबर और स्थिति',
  aadhaar_not_available: 'आधार है?', uid_number: 'आधार नंबर', uid_on_record: 'दर्ज आधार', apaar_id: 'अपार आईडी', apaar_consent: 'अपार आईडी दर्ज करने की सहमति',
  apaar_consent_form_attached: 'सहमति फ़ॉर्म लगा है?', apaar_consent_form_reference: 'सहमति फ़ॉर्म की संख्या', apaar_consent_signed_at: 'सहमति फ़ॉर्म पर हस्ताक्षर की तारीख', apaar_consent_signed_by: 'सहमति फ़ॉर्म पर हस्ताक्षर किसने किया',
  bank_account_holder: 'खाताधारक का नाम', bank_name: 'बैंक का नाम', bank_ifsc: 'IFSC कोड', bank_account_number: 'खाता संख्या', bank_account_confirm: 'खाता संख्या दोबारा',
  documents: 'प्रिंट किए फ़ॉर्म के साथ लगाने वाले दस्तावेज़ (ERP में अपलोड नहीं होते)', declaration_accepted: 'घोषणा स्वीकार है?', anti_ragging_undertaking: 'हस्ताक्षर किया रैगिंग विरोधी शपथ-पत्र जमा है?',
  declared_by: 'घोषणा किसने की', declared_by_name: 'आवेदक / अभिभावक का नाम', declared_place: 'स्थान',
  // Address parts, after perm_ / corr_.
  address_line: 'मकान नंबर, गली', village_city: 'गाँव / मोहल्ला / शहर', post_office: 'डाकघर', police_station: 'थाना', block_locality: 'प्रखंड / इलाका', district: 'ज़िला', state: 'राज्य', pin_code: 'पिन कोड',
  // Qualification record columns and details.
  qualification_level: 'कक्षा', subject_basis: 'विषय', board_university: 'बोर्ड / विश्वविद्यालय', institution_name: 'स्कूल / कॉलेज', roll_number: 'रोल नंबर', certificate_number: 'प्रमाण-पत्र संख्या',
  passing_year: 'पास होने का वर्ष', result_type: 'परिणाम', total_marks: 'कुल अंक', obtained_marks: 'प्राप्त अंक', cgpa: '10 में से', percentage: 'प्रतिशत',
  vocational_subject: 'व्यावसायिक विषय', vocational_sector: 'व्यावसायिक विषय का सेक्टर', equivalence_basis: 'समकक्षता का आधार', mathematics_passed: 'गणित (मार्कशीट के अनुसार)', science_passed: 'विज्ञान (मार्कशीट के अनुसार)',
}
const HINTS = {
  principal_note: 'Principal ने जो कहा है उसे सुधारें, फिर सहेजें।', batch_id: 'खाली सीट वाला चालू बैच चुनें; नीचे का विवरण अपने आप भर जाएगा।', dgt_session_code: 'मूल प्रवेश बैच से', is_dual_mode: 'मूल प्रवेश बैच से',
  admission_source: 'मैनेजमेंट सीट केवल जहाँ राज्य के नियम अनुमति दें', iticat_roll_number: 'ITICAT एडमिट कार्ड के अनुसार; एक रोल नंबर पर एक ही प्रवेश', iticat_rank: 'रैंक कार्ड से देखें',
  reuse_student_id: 'केवल तब चुनें जब छात्र इसी संस्थान में पहले पढ़ चुका हो; उसका पुराना विवरण भर जाएगा। नए छात्र के लिए खाली रखें।',
  full_name: '10वीं के सर्टिफिकेट जैसा ही, केवल अंग्रेज़ी अक्षर', father_guardian_name: '10वीं के सर्टिफिकेट के अनुसार', guardian_name: 'केवल जब माता-पिता के अलावा कोई और अभिभावक हो', date_of_birth: '10वीं के सर्टिफिकेट के अनुसार',
  mobile_number: '10 अंक, +91 या 0 न लगाएँ; हर छात्र का अलग नंबर', alternate_mobile: 'वैकल्पिक; अलग नंबर, जैसे माता-पिता का', email: 'छात्र का लॉगिन इसी ईमेल पर जाएगा; हर छात्र का अलग ईमेल',
  economically_weaker_section: 'Yes केवल General वर्ग में', state_reservation_category: 'बिहार के जाति / EWS प्रमाण-पत्र से; कोई न हो तो UR', bihar_domicile: 'Yes केवल जब बिहार का निवास प्रमाण-पत्र हो',
  bc_ebc_certificate_number: 'जैसा जाति प्रमाण-पत्र पर छपा है', caste_certificate_authority: 'जैसे अंचल अधिकारी (CO) / SDO, जगह के साथ', ews_certificate_number: 'आय एवं संपत्ति प्रमाण-पत्र',
  pwd_percentage: 'दिव्यांगता प्रमाण-पत्र से देखें', other_quota: 'केवल जो राज्य की अधिसूचना में हो', block_locality: 'वैकल्पिक',
  qualifications: 'हर परीक्षा के लिए एक कार्ड, सबसे ऊँची योग्यता भी जोड़ें। रोल नंबर या प्रमाण-पत्र संख्या में से एक ज़रूरी। अंक या CGPA वैकल्पिक।',
  eligibility_qualification: 'ऊपर लिखी ट्रेड की ज़रूरी योग्यता से मिलाई जाती है', info_entry: 'पहले देख लें कि छात्र के पास यह योग्यता है',
  admitted_on: 'ऊपर दी गई प्रवेश तारीखों के बीच, आज के बाद की नहीं', trainee_type: 'SIDH में दर्ज होने वाला प्रकार', medical_fitness_certified: 'न मिला हो तो No रखकर सहेजें; Principal की मंज़ूरी Yes होने पर ही',
  admission_undertaking: 'ज़रूरी; कागज़ पर हस्ताक्षर होने के बाद ही Yes चुनें', uid_number: '12 अंक, आधार कार्ड के अनुसार; सुरक्षित रखा जाता है', uid_on_record: 'वही रखना हो तो आधार नंबर खाली छोड़ें; सुधारना हो तभी दोबारा लिखें।',
  apaar_id: 'वैकल्पिक; 12 अंक', apaar_consent: 'अपार आईडी लिखने पर ही Yes ज़रूरी', apaar_consent_form_attached: '18 वर्ष से कम के छात्र के लिए ज़रूरी', apaar_consent_form_reference: 'हस्ताक्षर किए फ़ॉर्म पर लिखी संख्या',
  apaar_consent_signed_at: 'जिस दिन हस्ताक्षर हुआ', apaar_consent_signed_by: 'माता-पिता, अभिभावक या स्वयं',
  bank_account_holder: 'वैकल्पिक; छात्रवृत्ति / DBT के लिए। चारों जानकारी भरें या चारों खाली छोड़ें।', bank_ifsc: '11 अक्षर, जैसे SBIN0001234', bank_account_number: '9 से 18 अंक', bank_account_confirm: 'मिलाने के लिए दोबारा लिखें',
  anti_ragging_undertaking: 'ज़रूरी; कागज़ पर हस्ताक्षर होने के बाद ही Yes चुनें', declared_by_name: 'सहेजने की तारीख अपने आप दर्ज होगी', declared_place: 'जहाँ घोषणा पर हस्ताक्षर हुआ',
}
const GROUPS = {
  '1. Institute & batch': 'संस्थान और बैच', '1. Admission source · ITICAT': 'प्रवेश का माध्यम · ITICAT', '2. Personal details': 'व्यक्तिगत विवरण', '3. Category & disability': 'वर्ग और दिव्यांगता',
  '4. Address · Permanent': 'पता · स्थायी', '5. Educational qualification': 'शैक्षणिक योग्यता', '6. Admission details': 'प्रवेश का विवरण', '7. Identity & digital verification': 'पहचान और डिजिटल सत्यापन',
  'Bank details for scholarship / DBT (optional)': 'छात्रवृत्ति / DBT के लिए बैंक विवरण (वैकल्पिक)', '8. Supporting documents': 'संलग्न दस्तावेज़', '9. Declaration': 'घोषणा',
}
const OPTIONS = {
  Yes: 'हाँ', No: 'नहीं', Male: 'पुरुष', Female: 'महिला', Others: 'अन्य', Unmarried: 'अविवाहित', Married: 'विवाहित', Widowed: 'विधवा / विधुर', Divorced: 'तलाकशुदा',
  Hindu: 'हिंदू', Muslim: 'मुस्लिम', Christian: 'ईसाई', Sikh: 'सिख', Buddhist: 'बौद्ध', Jain: 'जैन', Other: 'अन्य', General: 'सामान्य',
  'UR (Unreserved)': 'सामान्य', BC: 'पिछड़ा वर्ग', EBC: 'अति पिछड़ा वर्ग', 'RCG (reserved category girls)': 'आरक्षित वर्ग की छात्रा',
  Blind: 'दृष्टिबाधित', Deaf: 'श्रवण बाधित', 'Motor Disability': 'चलन दिव्यांगता', 'Mental Disability': 'मानसिक दिव्यांगता',
  None: 'कोई नहीं', 'Ward of ex-serviceman': 'भूतपूर्व सैनिक की संतान', 'Ward of freedom fighter': 'स्वतंत्रता सेनानी के आश्रित', Sports: 'खेल', 'Other (as notified by the State)': 'अन्य (राज्य की अधिसूचना अनुसार)',
  '8th': '8वीं', '10th': '10वीं', '12th': '12वीं', Diploma: 'डिप्लोमा', 'Graduate and Above': 'स्नातक या अधिक',
  'Science & Maths': 'विज्ञान और गणित', 'Vocational (same sector)': 'व्यावसायिक (उसी सेक्टर का)', 'Equivalent qualification': 'समकक्ष योग्यता', 'Other subjects': 'अन्य विषय', 'subjects not chosen': 'विषय नहीं चुना',
  Passed: 'पास', 'Not passed': 'पास नहीं', Marks: 'अंक', Trainee: 'प्रशिक्षु', Private: 'प्राइवेट',
  'Trainee has Aadhaar': 'आधार है', 'No Aadhaar (SIDH non-Aadhaar verification)': 'आधार नहीं है', Applicant: 'आवेदक', Guardian: 'अभिभावक', Father: 'पिता', Mother: 'माता', 'Self (18+)': 'स्वयं (18+)',
  'ITICAT counselling (BCECEB)': 'ITICAT काउंसलिंग', 'Spot / Mop-up round': 'स्पॉट / मॉप-अप राउंड', 'Management seat (where State rules allow)': 'मैनेजमेंट सीट (राज्य के नियम अनुसार)',
  '1st round': 'पहला राउंड', '2nd round': 'दूसरा राउंड', '3rd round': 'तीसरा राउंड', 'Mop-up round': 'मॉप-अप राउंड', 'Spot round': 'स्पॉट राउंड',
}
// Guidance lines shown in the form only, in the order of the English lines they follow.
const LINES = {
  match_warning: ['नाम, जन्म तिथि और आधार 10वीं के सर्टिफिकेट से बिल्कुल मिलना चाहिए; न मिलने पर SIDH सत्यापन रुक जाता है।'],
  eligibility_check: ['समकक्ष योग्यता या उसी सेक्टर के व्यावसायिक विषय को Principal मंज़ूरी से पहले प्रमाण-पत्र से मिलाते हैं।'],
  undertaking_points: ['मेरा किसी और CTS कोर्स या ITI में चालू प्रवेश नहीं है और मैंने ऐसा कोई प्रवेश छिपाया नहीं है।', 'मेरे दिए शैक्षणिक और अन्य दस्तावेज़ असली हैं।', 'इस प्रवेश फ़ॉर्म की जानकारी सही है।', 'मुझे संस्थान के नियम और CTS / DGT के लागू नियम स्वीकार हैं।'],
  admission_numbers: ['आवेदन संख्या: सहेजने पर अपने आप बनेगी।', 'स्थिति: सहेजने पर Principal की जाँच बाकी रहेगी।', 'SRN: DET पोर्टल पर अपलोड होने पर मिलता है।', 'PRN: SIDH सत्यापन के बाद दर्ज होता है; मंज़ूरी पर नहीं।'],
}

const both = (english, hindi) => hindi ? `${english} / ${hindi}` : english
// A label made of parts ("10th · Science & Maths") is translated part by part.
const hindiOption = label => OPTIONS[label] || (label.split(' · ').some(piece => OPTIONS[piece]) ? label.split(' · ').map(piece => OPTIONS[piece] || piece).join(' · ') : '')
const option = item => typeof item?.label === 'string' ? { ...item, label: both(item.label, hindiOption(item.label)) } : item

function bilingualField(item) {
  const part = item.name.replace(/^(perm|corr)_/, '')
  const hindi = LABELS[item.name] || LABELS[part]
  const correspondence = item.name.startsWith('corr_') && part in LABELS
  const hint = HINTS[item.name] || HINTS[part]
  const lines = LINES[item.name]
  return { ...item,
    label: both(item.label, correspondence ? `पत्राचार: ${hindi}` : hindi),
    ...(item.hint && hint ? { hint } : {}),
    ...(item.group ? { group: both(item.group, GROUPS[item.group]) } : {}),
    ...(Array.isArray(item.options) ? { options: item.options.map(option) } : {}),
    ...(item.dependentOptions ? { dependentOptions: (...args) => item.dependentOptions(...args).map(option) } : {}),
    ...(lines ? { lines: item.lines.map((line, index) => both(line, lines[index])) } : {}),
    ...(item.columns ? { columns: item.columns.map(bilingualField) } : {}),
    ...(item.rowDetails ? { rowDetails: item.rowDetails.map(bilingualField) } : {}) }
}
/** The same fields with every label, heading, option and hint as "English / हिंदी". */
export const bilingual = fields => fields.map(bilingualField)
