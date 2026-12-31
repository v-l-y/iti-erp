import { UNDERTAKING_HINDI } from './admissionPrint.js'

// Admission form wording in English / Hindi (owner's instruction, 11 December 2026). Only what the form shows changes:
// field names, values and rules stay as they are. Government terms (OBC, SC, ST, ITICAT, SIDH, UDID, IFSC) are kept.
const LABELS = {
  admission_id: 'आवेदन', principal_note: 'Principal ने क्या सुधारने को कहा', resubmission_note: 'दोबारा जमा करने की टिप्पणी',
  batch_id: 'बैच', info_mis_code: 'ITI का नाम · MIS कोड', info_trade: 'ट्रेड', info_unit: 'यूनिट', info_shift: 'पाली', info_intake: 'शैक्षणिक सत्र',
  info_duration: 'कोर्स की अवधि और सत्र', dgt_session_code: 'सत्र कोड', is_dual_mode: 'ड्यूल मोड', info_window: 'प्रवेश की तारीखें और सीटें',
  admission_source: 'प्रवेश किस माध्यम से', iticat_roll_number: 'ITICAT रोल नंबर', iticat_rank: 'ITICAT रैंक', iticat_registration_number: 'ITICAT रजिस्ट्रेशन नंबर',
  allotment_letter_number: 'आवंटन पत्र संख्या', allotment_round: 'काउंसलिंग राउंड',
  reuse_student_id: 'पुराने छात्र का दोबारा प्रवेश', full_name: 'प्रशिक्षु का नाम (अंग्रेज़ी में)', match_warning: '10वीं के सर्टिफिकेट से मिलाएँ',
  father_guardian_name: 'पिता का नाम', mother_name: 'माता का नाम', guardian_name: 'अभिभावक का नाम (यदि हो)', date_of_birth: 'जन्म तिथि', gender: 'लिंग',
  marital_status: 'वैवाहिक स्थिति', blood_group: 'रक्त समूह', nationality: 'राष्ट्रीयता', religion: 'धर्म (वैकल्पिक)',
  mobile_number: 'मोबाइल नंबर', alternate_mobile: 'दूसरा मोबाइल नंबर', email: 'ईमेल',
  category: 'वर्ग (SIDH के लिए)', economically_weaker_section: 'आर्थिक रूप से कमज़ोर वर्ग (EWS)', state_reservation_category: 'बिहार आरक्षण वर्ग', bihar_domicile: 'बिहार के स्थायी निवासी?',
  bc_ebc_certificate_number: 'जाति प्रमाण-पत्र संख्या', bc_ebc_certificate_issue_date: 'जाति प्रमाण-पत्र जारी होने की तारीख', caste_certificate_authority: 'किस अधिकारी ने जारी किया',
  ews_certificate_number: 'EWS प्रमाण-पत्र संख्या', residential_certificate_number: 'आवासीय प्रमाण-पत्र संख्या',
  ews_certificate_issue_date: 'EWS प्रमाण-पत्र जारी होने की तारीख', ews_certificate_authority: 'EWS प्रमाण-पत्र किसने जारी किया',
  residential_certificate_issue_date: 'आवासीय प्रमाण-पत्र जारी होने की तारीख', residential_certificate_authority: 'आवासीय प्रमाण-पत्र किसने जारी किया',
  has_disability: 'दिव्यांग हैं?', pwd_category: 'दिव्यांगता का प्रकार', pwd_percentage: 'दिव्यांगता प्रतिशत', udid_number: 'UDID / दिव्यांगता प्रमाण-पत्र संख्या',
  other_quota: 'कोई अन्य कोटा', other_quota_detail: 'कोटा प्रमाण-पत्र संख्या / विवरण',
  corr_same_as_permanent: 'पत्राचार का पता यही है?', highest_qualification: 'सबसे ऊँची योग्यता', highest_qualification_text: 'सबसे ऊँची योग्यता', qualifications: 'पढ़ाई का विवरण',
  eligibility_qualification: 'ट्रेड पात्रता की योग्यता', eligibility_check: 'Principal की जाँच', info_entry: 'इस ट्रेड के लिए ज़रूरी योग्यता',
  admitted_on: 'प्रवेश की तारीख', trainee_type: 'प्रशिक्षु का प्रकार', medical_fitness_certified: 'मेडिकल फिटनेस प्रमाण-पत्र मिला?', hostel_required: 'छात्रावास चाहिए?',
  medical_certificate_number: 'मेडिकल प्रमाण-पत्र संख्या', medical_certificate_issue_date: 'मेडिकल प्रमाण-पत्र की तारीख', medical_certificate_issuer: 'मेडिकल प्रमाण-पत्र जारी करने वाला डॉक्टर / संस्था',
  tc_certificate_number: 'TC / चरित्र प्रमाण-पत्र संख्या', tc_certificate_issue_date: 'TC / चरित्र प्रमाण-पत्र की तारीख', tc_certificate_issuing_school: 'TC / चरित्र प्रमाण-पत्र जारी करने वाला स्कूल',
  previous_iti_training: 'क्या पहले ITI / CTS में प्रशिक्षण लिया?', previous_iti_name: 'पुराने ITI का नाम', previous_iti_trade: 'पुराना ट्रेड',
  previous_iti_session: 'पुराना सत्र / वर्ष', previous_iti_enrolment_number: 'पुराना नामांकन / रोल / प्रमाण-पत्र नंबर',
  undertaking_points: 'प्रवेश वचन-पत्र: प्रशिक्षु (या अभिभावक) इन बातों पर हस्ताक्षर करता है', admission_undertaking: 'हस्ताक्षर किया प्रवेश वचन-पत्र जमा है?', admission_numbers: 'नंबर और स्थिति',
  aadhaar_not_available: 'आधार है?', uid_number: 'आधार नंबर', uid_on_record: 'दर्ज आधार', apaar_id: 'अपार आईडी', apaar_consent: 'अपार आईडी दर्ज करने की सहमति',
  apaar_consent_form_attached: 'माता-पिता / अभिभावक ने सहमति फ़ॉर्म पर हस्ताक्षर किया?', apaar_consent_form_reference: 'सहमति फ़ॉर्म की संख्या', apaar_consent_signed_at: 'सहमति फ़ॉर्म पर हस्ताक्षर की तारीख', apaar_consent_signed_by: 'सहमति फ़ॉर्म पर हस्ताक्षर किसने किया',
  bank_account_holder: 'खाताधारक का नाम', bank_name: 'बैंक का नाम', bank_ifsc: 'IFSC कोड', bank_account_number: 'खाता संख्या', bank_on_record: 'दर्ज खाता', bank_account_confirm: 'खाता संख्या दोबारा',
  documents: 'प्रिंट किए फ़ॉर्म के साथ लगाने वाले दस्तावेज़ (ERP में अपलोड नहीं होते)', declaration_accepted: 'घोषणा स्वीकार है?', anti_ragging_undertaking: 'हस्ताक्षर किया रैगिंग विरोधी वचन-पत्र जमा है?',
  declared_by: 'घोषणा किसने की', declared_by_name: 'आवेदक / अभिभावक का नाम', declared_place: 'स्थान',
  // Address parts, after perm_ / corr_.
  address_line: 'मकान नंबर, गली', village_city: 'गाँव / मोहल्ला / शहर', post_office: 'डाकघर', police_station: 'थाना', block_locality: 'प्रखंड / इलाका', district: 'ज़िला', state: 'राज्य', pin_code: 'पिन कोड',
  // Qualification record columns and details.
  qualification_level: 'परीक्षा स्तर', qualification_name: 'योग्यता का नाम', subject_basis: 'विषय', board_choice: 'बोर्ड या विश्वविद्यालय', board_university: 'बोर्ड / विश्वविद्यालय का नाम', institution_name: 'स्कूल या संस्थान का नाम', roll_code: 'रोल कोड', roll_number: 'रोल नंबर', certificate_number: 'प्रमाण-पत्र संख्या',
  passing_year: 'पास होने का वर्ष', result_type: 'परिणाम का प्रकार', total_marks: 'कुल अंक', obtained_marks: 'प्राप्त अंक', grade: 'ग्रेड',
  science_obtained: 'विज्ञान के अंक (प्राप्त)', science_total: 'विज्ञान के अंक (कुल)', mathematics_obtained: 'गणित के अंक (प्राप्त)', mathematics_total: 'गणित के अंक (कुल)', percentage: 'प्रतिशत',
  vocational_subject: 'व्यावसायिक विषय', vocational_sector: 'व्यावसायिक विषय का सेक्टर', equivalence_basis: 'समकक्षता का आधार', mathematics_passed: 'गणित (मार्कशीट के अनुसार)', science_passed: 'विज्ञान (मार्कशीट के अनुसार)',
}
const HINTS = {
  principal_note: 'Principal ने जो कहा है उसे सुधारें, फिर सहेजें।', batch_id: 'खाली सीट वाला चालू बैच चुनें; नीचे का विवरण अपने आप भर जाएगा।', dgt_session_code: 'मूल प्रवेश बैच से', is_dual_mode: 'मूल प्रवेश बैच से',
  admission_source: 'मैनेजमेंट सीट केवल जहाँ राज्य के नियम अनुमति दें', iticat_roll_number: 'ITICAT एडमिट कार्ड के अनुसार; एक रोल नंबर पर एक ही प्रवेश', iticat_rank: 'रैंक कार्ड से देखें',
  reuse_student_id: 'केवल तब चुनें जब छात्र इसी संस्थान में पहले पढ़ चुका हो; उसका पुराना विवरण भर जाएगा। नए छात्र के लिए खाली रखें।',
  full_name: '10वीं / 8वीं के सर्टिफिकेट जैसा ही, केवल अंग्रेज़ी अक्षर', father_guardian_name: 'सर्टिफिकेट के अनुसार', guardian_name: 'केवल जब माता-पिता के अलावा कोई और अभिभावक हो',
  mobile_number: '10 अंक, +91 या 0 न लगाएँ; हर छात्र का अलग नंबर', alternate_mobile: 'वैकल्पिक; अलग नंबर, जैसे माता-पिता का', email: 'छात्र का लॉगिन इसी ईमेल पर जाएगा; हर छात्र का अलग ईमेल',
  economically_weaker_section: 'Yes केवल General वर्ग में', state_reservation_category: 'बिहार के जाति / EWS प्रमाण-पत्र से; कोई न हो तो UR', bihar_domicile: 'बिहार के स्थायी निवासी के लिए Yes', residential_certificate_number: 'अभी न हो तो खाली छोड़कर सहेजें; बाद में Edit से भरें',
  bc_ebc_certificate_number: 'जैसा जाति प्रमाण-पत्र पर छपा है', caste_certificate_authority: 'जैसे अंचल अधिकारी (CO) / SDO, जगह के साथ', ews_certificate_number: 'आय एवं संपत्ति प्रमाण-पत्र',
  pwd_percentage: 'दिव्यांगता प्रमाण-पत्र से देखें', other_quota: 'केवल जो राज्य की अधिसूचना में हो', block_locality: 'वैकल्पिक',
  qualifications: 'पहला कार्ड: ऊपर लिखी ट्रेड की ज़रूरी योग्यता। उसके बाद ऊँची योग्यता तभी जोड़ें जब छात्र के पास हो। रोल नंबर या प्रमाण-पत्र संख्या में से एक ज़रूरी।',
  admitted_on: 'ऊपर दी गई प्रवेश तारीखों के बीच, आज के बाद की नहीं', trainee_type: 'नियमित: रोज़ ITI में कक्षा। DST: कुछ प्रशिक्षण उद्योग में, केवल DST बैच में। प्राइवेट: नियमित कक्षा के बिना परीक्षा।', medical_fitness_certified: 'न मिला हो तो No रखकर सहेजें; Principal की मंज़ूरी के लिए ज़रूरी नहीं',
  ews_certificate_issue_date: 'अभी न हो तो खाली छोड़ें; तारीख प्रवेश की तारीख के बाद की नहीं', ews_certificate_authority: 'जैसे अंचल अधिकारी (CO) / SDO, जगह के साथ',
  residential_certificate_issue_date: 'अभी न हो तो खाली छोड़ें; तारीख प्रवेश की तारीख के बाद की नहीं', residential_certificate_authority: 'जैसे अंचल अधिकारी (CO) / SDO, जगह के साथ',
  medical_certificate_number: 'प्रमाण-पत्र मिला हो तभी भरें; अभी न हो तो खाली छोड़ें', medical_certificate_issue_date: 'प्रमाण-पत्र पर लिखी तारीख', medical_certificate_issuer: 'प्रमाण-पत्र पर लिखा डॉक्टर / संस्था का नाम व पद',
  tc_certificate_number: 'अभी न हो तो खाली छोड़ें', tc_certificate_issue_date: 'प्रमाण-पत्र पर लिखी तारीख', tc_certificate_issuing_school: 'प्रमाण-पत्र जारी करने वाला स्कूल',
  previous_iti_training: 'ITI / CTS में पहले प्रशिक्षण लिया हो तो Yes; चालू प्रवेश की जानकारी ऊपर दिए वचन-पत्र में है',
  previous_iti_name: 'पुराने ITI का नाम', previous_iti_trade: 'पुराने ITI का ट्रेड', previous_iti_session: 'सत्र / वर्ष', previous_iti_enrolment_number: 'नामांकन / रोल / प्रमाण-पत्र नंबर (जो उपलब्ध हो)',
  highest_qualification: 'SIDH “Other” नहीं लेता। प्रमाण-पत्र जिस स्तर के बराबर है वह चुनें, बाकी योग्यताओं से नीचे नहीं।',
  admission_undertaking: 'No रखकर सहेजें, फ़ॉर्म प्रिंट करके हस्ताक्षर कराएँ, फिर Edit से Yes करें; Principal की मंज़ूरी के लिए ज़रूरी है', uid_number: '12 अंक, आधार कार्ड के अनुसार; सुरक्षित रखा जाता है', aadhaar_not_available: '“आधार नहीं है” तब चुनें जब छात्र के पास आधार न हो या वह आधार से सत्यापन न चाहे; तब नोडल ITI मूल प्रमाण-पत्र देखकर सत्यापन करता है।', uid_on_record: 'वही रखना हो तो आधार नंबर खाली छोड़ें; सुधारना हो तभी दोबारा लिखें।',
  apaar_id: 'वैकल्पिक; 12 अंक', apaar_consent: 'अपार आईडी लिखने पर ही Yes ज़रूरी', apaar_consent_form_attached: 'APAAR देने वाले 18 वर्ष से कम के छात्र के लिए ज़रूरी', apaar_consent_form_reference: 'हस्ताक्षर किए फ़ॉर्म पर लिखी संख्या',
  apaar_consent_signed_at: 'जिस दिन हस्ताक्षर हुआ', apaar_consent_signed_by: 'माता-पिता, अभिभावक या स्वयं',
  bank_account_holder: 'वैकल्पिक; छात्रवृत्ति / DBT के लिए। चारों जानकारी भरें या चारों खाली छोड़ें।', bank_ifsc: '11 अक्षर, जैसे SBIN0001234', bank_account_number: '9 से 18 अंक; सुरक्षित रखा जाता है', bank_on_record: 'वही रखना हो तो खाता संख्या खाली छोड़ें। खाता हटाना हो तो खाताधारक, बैंक और IFSC खाली करें।', bank_account_confirm: 'मिलाने के लिए दोबारा लिखें',
  anti_ragging_undertaking: 'No रखकर सहेजें, फ़ॉर्म प्रिंट करके हस्ताक्षर कराएँ, फिर Edit से Yes करें; DET अपलोड तक भर सकते हैं', declared_by_name: 'सहेजने की तारीख अपने आप दर्ज होगी', declared_place: 'जहाँ घोषणा पर हस्ताक्षर हुआ',
}
const GROUPS = {
  '1. Institute & batch': 'संस्थान और बैच', 'Admission source · ITICAT': 'प्रवेश का माध्यम · ITICAT', '2. Personal details': 'व्यक्तिगत विवरण', '3. Category & disability': 'वर्ग और दिव्यांगता',
  '4. Address · Permanent': 'पता · स्थायी', '5. Educational qualification': 'शैक्षणिक योग्यता', '6. Admission details': 'प्रवेश का विवरण', '7. Identity & digital verification': 'पहचान और डिजिटल सत्यापन',
  'Bank details for scholarship / DBT (optional)': 'छात्रवृत्ति / DBT के लिए बैंक विवरण (वैकल्पिक)', '8. Supporting documents': 'संलग्न दस्तावेज़', '9. Declaration': 'घोषणा',
}
const OPTIONS = {
  Yes: 'हाँ', No: 'नहीं', Male: 'पुरुष', Female: 'महिला', Others: 'अन्य', Unmarried: 'अविवाहित', Married: 'विवाहित', Widowed: 'विधवा / विधुर', Divorced: 'तलाकशुदा',
  Hindu: 'हिंदू', Muslim: 'मुस्लिम', Christian: 'ईसाई', Sikh: 'सिख', Buddhist: 'बौद्ध', Jain: 'जैन', Other: 'अन्य', General: 'सामान्य',
  'UR (Unreserved)': 'अनारक्षित', BC: 'पिछड़ा वर्ग', EBC: 'अति पिछड़ा वर्ग', 'RCG (reserved category girls)': 'आरक्षित वर्ग की छात्रा',
  'RCG (Reserved Category Girls)': 'आरक्षित वर्ग की छात्रा',
  Blind: 'दृष्टिबाधित', Deaf: 'श्रवण बाधित', 'Motor Disability': 'चलन दिव्यांगता', 'Mental Disability': 'मानसिक दिव्यांगता',
  None: 'कोई नहीं', 'Ward of ex-serviceman': 'भूतपूर्व सैनिक की संतान', 'Ward of freedom fighter': 'स्वतंत्रता सेनानी के आश्रित', Sports: 'खेल', 'Other (as notified by the State)': 'अन्य (राज्य की अधिसूचना अनुसार)',
  'Other (as notified by State)': 'अन्य (राज्य की अधिसूचना अनुसार)',
  '8th': '8वीं', '10th': '10वीं', '12th': '12वीं', Diploma: 'डिप्लोमा', 'Graduate and Above': 'स्नातक या अधिक', Graduation: 'स्नातक', Other: 'अन्य', Grade: 'ग्रेड', Appearing: 'परिणाम बाकी',
  '10th / Matriculation': '10वीं / मैट्रिक', '12th / Intermediate': '12वीं / इंटरमीडिएट',
  'Science & Maths': 'विज्ञान और गणित', 'Vocational (same sector)': 'व्यावसायिक (उसी सेक्टर का)', 'Equivalent qualification': 'समकक्ष योग्यता', 'Other subjects': 'अन्य विषय', 'Regular (CTS)': 'नियमित', 'DST (Dual System of Training)': 'दोहरी प्रशिक्षण प्रणाली', 'Private Candidate': 'प्राइवेट उम्मीदवार',
  'subjects not chosen': 'विषय नहीं चुना',
  Passed: 'पास', 'Not passed': 'पास नहीं', Marks: 'अंक', Trainee: 'प्रशिक्षु', Private: 'प्राइवेट',
  'Trainee has Aadhaar': 'आधार है', 'No Aadhaar (SIDH non-Aadhaar verification)': 'आधार नहीं है', Applicant: 'आवेदक', Guardian: 'अभिभावक', Father: 'पिता', Mother: 'माता', 'Self (18+)': 'स्वयं (18+)',
  'ITICAT counselling (BCECEB)': 'ITICAT काउंसलिंग', 'Spot / Mop-up round': 'स्पॉट / मॉप-अप राउंड', 'Management seat (where State rules allow)': 'मैनेजमेंट सीट (राज्य के नियम अनुसार)',
  '1st round': 'पहला राउंड', '2nd round': 'दूसरा राउंड', '3rd round': 'तीसरा राउंड', 'Mop-up round': 'मॉप-अप राउंड', 'Spot round': 'स्पॉट राउंड',
  'DET portal': 'DET पोर्टल',
}
// Guidance lines shown in the form only, in the order of the English lines they follow.
const LINES = {
  match_warning: ['नाम, जन्म तिथि और आधार 10वीं के सर्टिफिकेट से बिल्कुल मिलना चाहिए; न मिलने पर SIDH सत्यापन रुक जाता है।'],
  eligibility_check: ['समकक्ष योग्यता या उसी सेक्टर के व्यावसायिक विषय को Principal मंज़ूरी से पहले प्रमाण-पत्र से मिलाते हैं।'],
  undertaking_points: UNDERTAKING_HINDI,
  admission_numbers: ['आवेदन संख्या: सहेजने पर अपने आप बनेगी।', 'स्थिति: सहेजने पर Principal की जाँच बाकी रहेगी।', 'SRN: DET पोर्टल पर अपलोड होने पर मिलता है।', 'PRN: SIDH सत्यापन के बाद दर्ज होता है; मंज़ूरी पर नहीं।'],
}

const both = (english, hindi) => hindi ? `${english} / ${hindi}` : english
const ENGLISH_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
const HINDI_MONTHS = ['जनवरी', 'फ़रवरी', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुलाई', 'अगस्त', 'सितंबर', 'अक्टूबर', 'नवंबर', 'दिसंबर']
function formatAgeDate(value, months) {
  const [year, month, day] = String(value || '').slice(0, 10).split('-').map(Number)
  return year && month >= 1 && month <= 12 && day
    ? `${day} ${months[month - 1]} ${year}`
    : ''
}
export function dateOfBirthHint(ageCutoffDate, sessionStartDate) {
  const cutoffEnglish = formatAgeDate(ageCutoffDate, ENGLISH_MONTHS)
  const cutoffHindi = formatAgeDate(ageCutoffDate, HINDI_MONTHS)
  if (cutoffEnglish) {
    return both(
      `As on certificate — the date of birth must be on or before ${cutoffEnglish}. No general upper age limit; trade-specific maximum-age rules may apply.`,
      `प्रमाण-पत्र के अनुसार — जन्म तिथि ${cutoffHindi} या उससे पहले की होनी चाहिए। सामान्य अधिकतम आयु सीमा नहीं; ट्रेड-विशिष्ट अधिकतम आयु नियम लागू हो सकते हैं।`,
    )
  }
  const startEnglish = formatAgeDate(sessionStartDate, ENGLISH_MONTHS)
  const startHindi = formatAgeDate(sessionStartDate, HINDI_MONTHS)
  if (startEnglish) {
    return both(
      `As on certificate — no separate session age cutoff is configured; the trade's minimum age is checked on the session start date (${startEnglish}). No general upper age limit; trade-specific maximum-age rules may apply.`,
      `प्रमाण-पत्र के अनुसार — इस सत्र की अलग आयु सीमा निर्धारित नहीं है; ट्रेड की न्यूनतम आयु सत्र शुरू होने की तारीख (${startHindi}) पर जाँची जाएगी। सामान्य अधिकतम आयु सीमा नहीं; ट्रेड-विशिष्ट अधिकतम आयु नियम लागू हो सकते हैं।`,
    )
  }
  return both(
    'As on certificate — select a batch to see the applicable age rule.',
    'प्रमाण-पत्र के अनुसार — लागू आयु नियम देखने के लिए बैच चुनें।',
  )
}
const tradeSubject = s => s === 'This trade' ? 'इस ट्रेड' : s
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
    ...(item.hint ? { hint: typeof item.hint === 'function' ? item.hint : both(item.hint, hint) } : {}),
    ...(item.group ? { group: both(item.group, GROUPS[item.group]) } : {}),
    ...(Array.isArray(item.options) ? { options: item.options.map(option) } : {}),
    ...(item.dependentOptions ? { dependentOptions: (...args) => item.dependentOptions(...args).map(option) } : {}),
    ...(lines ? { lines: item.lines.map((line, index) => both(line, lines[index])) } : {}),
    ...(item.columns ? { columns: item.columns.map(bilingualField) } : {}),
    ...(item.rowDetails ? { rowDetails: item.rowDetails.map(bilingualField) } : {}) }
}
/** The same fields with every label, heading, option and hint as "English / हिंदी". */
export const bilingual = fields => fields.map(bilingualField)

// Messages and shared words of the form (errors from the form and from the server), English → Hindi.
const TEXTS = {
  'This batch is not affiliated under DST. Choose Regular (CTS).': 'यह बैच DST में संबद्ध नहीं है। Regular (CTS) चुनें।',
  'This batch is affiliated under DST. Choose DST.': 'यह बैच DST में संबद्ध है। DST चुनें।',
  'Select an option': 'चुनें', Select: 'चुनें', 'Type a name, SRN or mobile': 'नाम, SRN या मोबाइल लिखें', Cancel: 'रद्द करें', Remove: 'हटाएँ',
  'Close without saving?': 'बिना सहेजे बंद करें?', 'Close without saving': 'बिना सहेजे बंद करें', 'Keep filling': 'भरना जारी रखें', 'What you filled in this form will be lost.': 'इस फ़ॉर्म में भरी जानकारी मिट जाएगी।',
  '1 field to fix': '1 खाना ठीक करें', 'This field is required': 'यह खाना ज़रूरी है', 'Enter a valid number': 'सही संख्या लिखें', 'Must not be negative': 'ऋणात्मक न हो',
  'Enter a 10-digit mobile number': '10 अंकों का मोबाइल नंबर लिखें', 'Enter a 12-digit Aadhaar number starting with 2-9': '12 अंकों का आधार नंबर लिखें, पहला अंक 2 से 9', 'Enter a valid email address': 'सही ईमेल लिखें',
  'Use letters and numbers only': 'केवल अक्षर और अंक लिखें', 'Use 99 characters or fewer': '99 अक्षर से ज़्यादा न हों', 'Select a PWD category': 'दिव्यांगता का प्रकार चुनें',
  'Use 254 characters or fewer.': '254 अक्षर से ज़्यादा न हों।', 'Enter a date in the year of the batch’s session, within its admission window and no later than today.': 'बैच के सत्र के साल की, प्रवेश की तारीखों के बीच की तारीख लिखें, आज के बाद की नहीं।', 'EWS applies only to the General (unreserved) category.': 'EWS केवल General वर्ग के लिए है।',
  'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit).': 'आधार नंबर सही नहीं है; कार्ड देखकर 12 अंक दोबारा लिखें।', 'Aadhaar must be a valid 12-digit UIDAI number (first digit 2-9, Verhoeff check digit).': 'आधार नंबर सही नहीं है; कार्ड देखकर 12 अंक दोबारा लिखें।',
  'Aadhaar is already on record and cannot be cleared or changed to the no-Aadhaar route. Enter a new Aadhaar number to replace it.': 'आधार पहले से दर्ज है; उसे हटाकर “आधार नहीं है” नहीं किया जा सकता। बदलना हो तो नया 12 अंकों का आधार नंबर लिखें।',
  'APAAR ID is 12 digits.': 'अपार आईडी 12 अंकों की होती है।', 'APAAR ID is saved only with the trainee’s separate consent.': 'अपार आईडी प्रशिक्षु की सहमति Yes होने पर ही दर्ज होती है।', 'Enter the 12-digit APAAR ID and record the consent.': '12 अंकों की अपार आईडी लिखें और सहमति Yes करें।', "APAAR ID is 12 digits and needs the trainee's separate consent.": '12 अंकों की अपार आईडी लिखें और सहमति Yes करें।',
  'A trainee under 18 needs the signed consent form to give an APAAR ID; leave the APAAR ID blank until then.': '18 वर्ष से कम के छात्र की अपार आईडी के लिए हस्ताक्षर किया सहमति फ़ॉर्म ज़रूरी है; तब तक अपार आईडी खाली छोड़ें।',
  'A trainee under 18 with an APAAR ID needs the consent form signed by the parent or guardian.': '18 वर्ष से कम के छात्र की अपार आईडी के लिए माता-पिता या अभिभावक का हस्ताक्षर किया सहमति फ़ॉर्म ज़रूरी है।',
  'Consent form reference number is required.': 'सहमति फ़ॉर्म की संख्या लिखें।', 'Enter the date the consent form was signed (not in the future).': 'सहमति फ़ॉर्म पर हस्ताक्षर की तारीख लिखें, आज के बाद की नहीं।', 'Choose who signed the consent form.': 'सहमति फ़ॉर्म पर किसने हस्ताक्षर किया, चुनें।',
  'Enter a 6-digit PIN code.': '6 अंकों का पिन कोड लिखें।', 'Enter a six-digit PIN code': '6 अंकों का पिन कोड लिखें।', 'This address field is required.': 'पते का यह खाना ज़रूरी है।', 'Say whether the correspondence address is the same as the permanent address.': 'बताएँ कि पत्राचार का पता वही है या नहीं।',
  'The applicant or guardian must accept the declaration.': 'आवेदक या अभिभावक की घोषणा स्वीकार (Yes) होनी चाहिए।', 'The applicant or guardian must accept the declaration and give their name.': 'आवेदक या अभिभावक घोषणा स्वीकार करे और अपना नाम दे।', "Accept the declaration and give the declarant's name.": 'घोषणा स्वीकार करें और नाम लिखें।',
  'Use letters, digits, / and - only, as on the admit card.': 'एडमिट कार्ड जैसा ही लिखें: केवल अक्षर, अंक, / और -।', 'Use letters, digits, / and - only, as printed on the ITICAT admit card.': 'एडमिट कार्ड जैसा ही लिखें: केवल अक्षर, अंक, / और -।',
  '10 digits (6-9 first), different from the main mobile.': '10 अंक (पहला 6-9), पहले मोबाइल से अलग।', 'Alternate mobile is 10 digits (6-9 first) and different from the main mobile.': '10 अंक (पहला 6-9), पहले मोबाइल से अलग।', 'Use English letters, e.g. Indian.': 'अंग्रेज़ी अक्षरों में लिखें, जैसे Indian।', 'Enter the nationality (for example Indian).': 'राष्ट्रीयता लिखें, जैसे Indian।',
  'The certificate cannot be issued after the admission date.': 'प्रमाण-पत्र की तारीख प्रवेश की तारीख के बाद की नहीं हो सकती।', 'Enter 1 to 100.': '1 से 100 के बीच लिखें।', 'Enter the disability percentage (1-100) from the disability certificate.': 'दिव्यांगता प्रमाण-पत्र देखकर 1 से 100 प्रतिशत लिखें।', 'Enter the UDID or disability certificate number.': 'UDID या दिव्यांगता प्रमाण-पत्र की संख्या लिखें।',
  'IFSC: 4 letters, 0, then 6 letters or digits.': 'IFSC: 4 अक्षर, फिर 0, फिर 6 अक्षर या अंक।', 'IFSC is 11 characters: 4 letters, 0, then 6 letters or digits.': 'IFSC: 4 अक्षर, फिर 0, फिर 6 अक्षर या अंक।', 'Account number is 9 to 18 digits.': 'खाता संख्या 9 से 18 अंकों की होती है।', 'Bank account number is 9 to 18 digits.': 'खाता संख्या 9 से 18 अंकों की होती है।',
  'Give all four bank details, or leave them all blank.': 'बैंक की चारों जानकारी भरें या चारों खाली छोड़ें।', 'Give all four bank details (holder, bank, IFSC, account number) or leave them all blank.': 'बैंक की चारों जानकारी भरें या चारों खाली छोड़ें।', 'The two account numbers do not match.': 'दोनों खाता संख्या एक जैसी नहीं हैं।',
  'RCG (reserved category girls) applies only to female trainees.': 'RCG केवल छात्राओं के लिए है।', 'SC must be chosen in both the SIDH category and the Bihar category.': 'SC हो तो दोनों जगह SC चुनें।', 'ST must be chosen in both the SIDH category and the Bihar category.': 'ST हो तो दोनों जगह ST चुनें।', 'Bihar EWS needs SIDH category General with EWS Yes.': 'बिहार EWS के लिए वर्ग General और EWS Yes चुनें।', 'Choose the Bihar reservation category.': 'बिहार आरक्षण वर्ग चुनें।',
  'For a reserved category, record the caste certificate number, issue date and issuing authority.': 'आरक्षित वर्ग के लिए जाति प्रमाण-पत्र की संख्या, तारीख और अधिकारी लिखें।', 'Enter the caste certificate number.': 'जाति प्रमाण-पत्र की संख्या लिखें।', 'Enter the certificate issue date (not after the admission date).': 'प्रमाण-पत्र की तारीख लिखें, प्रवेश की तारीख के बाद की नहीं।', 'Enter the authority that issued the certificate.': 'प्रमाण-पत्र जारी करने वाले अधिकारी लिखें।', 'Enter the EWS (income and asset) certificate number.': 'EWS प्रमाण-पत्र की संख्या लिखें।', 'Enter the certificate number / details of the quota claimed.': 'कोटे के प्रमाण-पत्र की संख्या / विवरण लिखें।',
  'Names must use English letters and DGT-allowed punctuation, within 99 characters.': 'नाम अंग्रेज़ी अक्षरों में लिखें, 99 अक्षर तक।', 'Guardian name uses English letters and DGT-allowed punctuation.': 'अभिभावक का नाम अंग्रेज़ी अक्षरों में लिखें।',
  'Add the qualification used for trade eligibility.': 'जिस योग्यता से ट्रेड की पात्रता है उसे जोड़ें।', 'Each qualification needs its level, subjects, board / university and passing year.': 'हर योग्यता में परीक्षा, विषय, बोर्ड और पास होने का वर्ष भरें।',
  'Enter qualification level, subjects, board / university and passing year.': 'परीक्षा स्तर, विषय, बोर्ड और पास होने का वर्ष भरें।',
  'Level, subjects, board / university and passing year are required.': 'स्तर, विषय, बोर्ड / विश्वविद्यालय और पास होने का वर्ष भरें।',
  'Enter the name of the Other qualification.': '"अन्य" योग्यता का नाम लिखें।', 'Enter the name of the board / university.': 'बोर्ड / विश्वविद्यालय का नाम लिखें।', 'Enter the Science and Mathematics marks of the 10th.': '10वीं के विज्ञान और गणित के अंक लिखें।',
  'Enter the Science marks of the 10th, obtained and total.': '10वीं में विज्ञान के प्राप्त और कुल अंक लिखें।', 'Enter the Mathematics marks of the 10th, obtained and total.': '10वीं में गणित के प्राप्त और कुल अंक लिखें।',
  'Science marks: obtained marks cannot exceed total marks.': 'विज्ञान में प्राप्त अंक कुल अंक से ज़्यादा नहीं हो सकते।', 'Mathematics marks: obtained marks cannot exceed total marks.': 'गणित में प्राप्त अंक कुल अंक से ज़्यादा नहीं हो सकते।',
  'An Other qualification counts for trade eligibility only as an equivalent qualification, with the basis of its equivalence.': '"अन्य" योग्यता ट्रेड की पात्रता में केवल समकक्ष योग्यता के रूप में, आधार के साथ मान्य है।',
  'The result of the qualification used for trade eligibility is awaited. Record the result (edit the application) before approving it.': 'ट्रेड पात्रता वाली योग्यता का परिणाम बाकी है; मंज़ूरी से पहले आवेदन में परिणाम दर्ज करें।',
  'School / institute: use 150 characters or fewer.': 'स्कूल / संस्थान: 150 अक्षर तक।', 'Roll number: use 50 characters or fewer.': 'रोल नंबर: 50 अक्षर तक।', 'Certificate number: use 50 characters or fewer.': 'प्रमाण-पत्र संख्या: 50 अक्षर तक।', 'CGPA is more than 0 and at most 10.': 'CGPA 0 से ज़्यादा और 10 तक होता है।',
  'CGPA must be greater than 0 and at most 10.': 'CGPA 0 से ज़्यादा और 10 तक होना चाहिए।',
  'enter the roll number or the certificate number.': 'रोल नंबर या प्रमाण-पत्र संख्या लिखें।', 'Enter the roll number or the certificate number.': 'रोल नंबर या प्रमाण-पत्र संख्या लिखें।',
  'choose whether Mathematics was passed.': 'गणित में पास है या नहीं, चुनें।', 'choose whether Science was passed.': 'विज्ञान में पास है या नहीं, चुनें।', 'enter the vocational subject.': 'व्यावसायिक विषय लिखें।', 'enter the sector of the vocational subject.': 'व्यावसायिक विषय का सेक्टर लिखें।', 'enter the basis of equivalence.': 'समकक्षता का आधार लिखें।',
  'Say whether Mathematics and Science were passed.': 'गणित और विज्ञान में पास है या नहीं, चुनें।', 'Enter both total and obtained marks, or neither.': 'कुल और प्राप्त अंक दोनों लिखें या दोनों खाली छोड़ें।', 'Obtained marks cannot exceed total marks.': 'प्राप्त अंक कुल अंक से ज़्यादा नहीं हो सकते।', 'Record each qualification level once.': 'हर परीक्षा एक ही बार जोड़ें।', 'This level is already recorded in another card.': 'यह योग्यता दूसरे कार्ड में पहले से दर्ज है।',
  'A Diploma is accepted for a 12th-entry trade only as an equivalent qualification, with the basis of its equivalence.': '12वीं वाले ट्रेड में डिप्लोमा केवल समकक्ष योग्यता के रूप में, आधार के साथ मान्य है।', 'Choose the qualification used for trade eligibility.': 'ट्रेड की पात्रता वाली योग्यता चुनें।', 'This trade needs Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.': 'इस ट्रेड के लिए विज्ञान और गणित, उसी सेक्टर का व्यावसायिक विषय या समकक्ष योग्यता चाहिए।',
  'Choose how the seat was obtained: ITICAT counselling, spot / mop-up, or management seat.': 'प्रवेश किस माध्यम से हुआ, चुनें।', 'Enter the place where the declaration is signed.': 'घोषणा पर हस्ताक्षर की जगह लिखें।', 'Enter the 12-digit Aadhaar number, or mark that the trainee has no Aadhaar.': '12 अंकों का आधार नंबर लिखें, या "आधार नहीं है" चुनें।', 'Enter the Aadhaar number, or choose "No Aadhaar".': 'आधार नंबर लिखें, या "आधार नहीं है" चुनें।',
  'This mobile number is already registered for another trainee. SIDH needs a unique mobile number per trainee.': 'यह मोबाइल नंबर दूसरे छात्र के नाम दर्ज है; हर छात्र का अलग नंबर चाहिए।', 'This email address is already registered for another trainee. SIDH needs a unique email per trainee.': 'यह ईमेल दूसरे छात्र के नाम दर्ज है; हर छात्र का अलग ईमेल चाहिए।', 'This Aadhaar number is already recorded for a trainee in this institute.': 'यह आधार नंबर इस संस्थान के दूसरे छात्र के नाम दर्ज है।', 'This APAAR ID is already recorded for another trainee in this institute.': 'यह अपार आईडी इस संस्थान के दूसरे छात्र के नाम दर्ज है।',
  'This UID already belongs to an institute trainee. Select the existing trainee record.': 'यह आधार पहले से दर्ज छात्र का है; "पुराने छात्र का दोबारा प्रवेश" से उसे चुनें।', 'This ITICAT roll number is already on another admission of this institute.': 'यह ITICAT रोल नंबर दूसरे प्रवेश में दर्ज है।', 'Already used on another admission.': 'दूसरे प्रवेश में दर्ज है।',
  'All seats for this batch have been filled.': 'इस बैच की सभी सीटें भर चुकी हैं।', 'Trainee already has an active or pending admission.': 'इस छात्र का एक प्रवेश पहले से चालू या लंबित है।', 'Existing trainee details must match the submitted record.': 'पुराने छात्र का विवरण पहले से दर्ज विवरण से मिलना चाहिए।', 'Only a pending or returned admission can be edited.': 'केवल लंबित या सुधार के लिए लौटाया गया आवेदन बदला जा सकता है।',
  'This trainee profile is linked to another admission. Keep its saved details and resolve profile discrepancies through the official process.': 'इस छात्र का दूसरा प्रवेश भी दर्ज है; दर्ज विवरण न बदलें।', 'Resolve corrections through Bihar DET or SIDH. Migrated and verified details are protected.': 'DET / SIDH पर अपलोड हो चुका है; सुधार वहीं से कराएँ।', 'Resolve corrections through Bihar DET or SIDH. DET-uploaded and verified details are protected.': 'DET / SIDH पर अपलोड हो चुका है; सुधार वहीं से कराएँ।', 'Select an active batch, intake and affiliated ITSU in this institute.': 'चालू बैच चुनें जिसकी यूनिट संबद्ध हो।', 'Student details are invalid.': 'छात्र का विवरण सही नहीं है; मोबाइल, ईमेल और जन्म तिथि जाँचें।', 'Admission details are invalid.': 'प्रवेश का विवरण सही नहीं है।',
  'Answer Yes or No when the signed admission undertaking status is provided.': 'हस्ताक्षर किया प्रवेश वचन-पत्र जमा है या नहीं, Yes या No चुनें।',
  'Answer Yes or No when the signed anti-ragging undertaking status is provided.': 'हस्ताक्षर किया रैगिंग विरोधी वचन-पत्र जमा है या नहीं, Yes या No चुनें।',
  'Answer Yes or No when the medical fitness status is provided.': 'मेडिकल फिटनेस प्रमाण-पत्र मिला है या नहीं, Yes या No चुनें।',
  'Answer Yes or No for previous ITI / CTS training.': 'पहले ITI / CTS में प्रशिक्षण लिया है या नहीं, Yes या No चुनें।',
  'Answer Yes or No when provided.': 'Yes या No चुनें।',
  // Validation messages currently emitted by AdmissionView.vue and RecordDraft.vue.
  'Use letters, digits, / and - only.': 'केवल अक्षर, अंक, / और - लिखें।',
  'ITICAT rank is a whole number.': 'ITICAT रैंक एक पूर्ण संख्या होनी चाहिए।',
  '10 digits (6-9 first), different from primary mobile.': '10 अंक (पहले अंक 6-9), मुख्य मोबाइल नंबर से अलग।',
  'Use English letters only (e.g. Indian).': 'केवल अंग्रेज़ी अक्षर लिखें (जैसे Indian)।',
  'Certificate issue date cannot be after admission date.': 'प्रमाण-पत्र जारी होने की तारीख प्रवेश की तारीख के बाद की नहीं हो सकती।',
  'IFSC must be 11 characters (e.g. SBIN0001234).': 'IFSC 11 अक्षरों का होना चाहिए (जैसे SBIN0001234)।',
  'Account number must be 9 to 18 digits.': 'खाता संख्या 9 से 18 अंकों की होनी चाहिए।',
  'Provide all four bank details or leave all blank.': 'बैंक की चारों जानकारी भरें या चारों खाली छोड़ें।',
  'Account numbers do not match.': 'खाता संख्याएँ मेल नहीं खा रहीं।',
  'RCG applies only to female trainees.': 'RCG केवल छात्राओं पर लागू है।',
  'SC must match in both SIDH and Bihar reservation categories.': 'SC दोनों जगह (SIDH और बिहार आरक्षण वर्ग) समान होना चाहिए।',
  'ST must match in both SIDH and Bihar reservation categories.': 'ST दोनों जगह (SIDH और बिहार आरक्षण वर्ग) समान होना चाहिए।',
  'Bihar EWS requires SIDH category General with EWS = Yes.': 'बिहार EWS के लिए SIDH वर्ग General और EWS = Yes होना चाहिए।',
  'Email is required: SIDH needs a separate email for every trainee.': 'ईमेल ज़रूरी है: SIDH हर छात्र का अलग ईमेल माँगता है।',
  'Enter the Aadhaar number, or choose No Aadhaar if the trainee has none.': 'आधार नंबर लिखें; छात्र के पास आधार न हो तो “आधार नहीं है” चुनें।',
  'Choose the PwD category: SIDH needs it when Person With Disability is Yes.': 'दिव्यांगता का प्रकार चुनें: दिव्यांग Yes होने पर SIDH इसे माँगता है।',
  'Choose the highest qualification: SIDH does not accept Other.': 'सबसे ऊँची योग्यता चुनें: SIDH “Other” नहीं लेता।',
  'Enter a valid email address.': 'सही ईमेल पता लिखें।',
  'APAAR ID must be 12 digits.': 'अपार आईडी 12 अंकों की होनी चाहिए।',
  'APAAR ID can be saved only with the trainee’s separate consent.': 'अपार आईडी केवल प्रशिक्षु की अलग सहमति से ही सहेजी जा सकती है।',
  'An Other qualification counts for trade eligibility only as an equivalent qualification.': '"अन्य" योग्यता ट्रेड की पात्रता में केवल समकक्ष योग्यता के रूप में मान्य है।',
  'A Diploma is accepted for a 12th-entry trade only as an equivalent qualification.': '12वीं वाले ट्रेड में डिप्लोमा केवल समकक्ष योग्यता के रूप में मान्य है।',
  'Enter the vocational subject.': 'व्यावसायिक विषय लिखें।',
  'Enter the sector of the vocational subject.': 'व्यावसायिक विषय का सेक्टर लिखें।',
  'Enter the basis of equivalence.': 'समकक्षता का आधार लिखें।',
  'Choose whether Mathematics was passed.': 'गणित में पास है या नहीं, चुनें।',
  'Choose whether Science was passed.': 'विज्ञान में पास है या नहीं, चुनें।',
  'Qualification name: 100 characters or fewer.': 'योग्यता का नाम: 100 अक्षर या कम।',
  'Board / University: 150 characters or fewer.': 'बोर्ड / विश्वविद्यालय: 150 अक्षर या कम।',
  'School / institute: 150 characters or fewer.': 'स्कूल / संस्थान: 150 अक्षर या कम।',
  'Roll code: 20 characters or fewer.': 'रोल कोड: 20 अक्षर या कम।',
  'Roll number: 50 characters or fewer.': 'रोल नंबर: 50 अक्षर या कम।',
  'Certificate number: 50 characters or fewer.': 'प्रमाण-पत्र संख्या: 50 अक्षर या कम।',
  'Grade: 20 characters or fewer.': 'ग्रेड: 20 अक्षर या कम।',
  'Vocational subject: 150 characters or fewer.': 'व्यावसायिक विषय: 150 अक्षर या कम।',
  'Sector of the vocational subject: 100 characters or fewer.': 'व्यावसायिक विषय का सेक्टर: 100 अक्षर या कम।',
  'Basis of equivalence: 200 characters or fewer.': 'समकक्षता का आधार: 200 अक्षर या कम।',
  'Science marks: total marks must be at most 999.99.': 'विज्ञान के अंक: कुल अंक 999.99 से ज़्यादा नहीं हो सकते।',
  'Mathematics marks: total marks must be at most 999.99.': 'गणित के अंक: कुल अंक 999.99 से ज़्यादा नहीं हो सकते।',
  'Science: marks below 30% cannot be marked Passed.': 'विज्ञान: 30% से कम अंकों को पास नहीं चुना जा सकता।',
  'Mathematics: marks below 30% cannot be marked Passed.': 'गणित: 30% से कम अंकों को पास नहीं चुना जा सकता।',
  'Total marks must be between 0.01 and 99999.99.': 'कुल अंक 0.01 से 99999.99 के बीच होने चाहिए।',
  'Choose whether DET or SIDH sent the record back.': 'चुनें कि DET ने या SIDH ने रिकॉर्ड वापस भेजा।',
  'Record the trainee’s email first: DET upload and SIDH registration need it.': 'पहले प्रशिक्षु का ईमेल दर्ज करें: DET अपलोड और SIDH रजिस्ट्रेशन के लिए ज़रूरी है।',
  'Enter the official PRN.': 'आधिकारिक PRN लिखें।',
  'Use letters and numbers only, up to 30 characters.': 'केवल अक्षर और अंक, 30 अक्षरों तक।',
  'Enter the SRN issued by the DET portal.': 'DET पोर्टल से मिला SRN लिखें।',
  'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.': 'दर्ज PRN ही मान्य रहेगा। अंतर SIDH की आधिकारिक प्रक्रिया से सुधारें।',
  'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.': 'दर्ज SRN ही मान्य रहेगा। अंतर राज्य पोर्टल से सुधारें।',
  'SIDH verification is final: its PRN is retained and the stage cannot leave SIDH_VERIFIED.': 'SIDH सत्यापन अंतिम है: उसका PRN बना रहता है और स्थिति SIDH_VERIFIED से नहीं बदलती।',
  'A return can be recorded only after the DET upload.': 'वापसी केवल DET अपलोड के बाद दर्ज हो सकती है।',
  'Record the DET upload and SRN before SIDH verification.': 'SIDH सत्यापन से पहले DET अपलोड और SRN दर्ज करें।',
  'DET upload can follow local approval or a returned record, not SIDH verification.': 'DET अपलोड संस्थान की मंज़ूरी या लौटाए गए रिकॉर्ड के बाद हो सकता है, SIDH सत्यापन के बाद नहीं।',
  'Resubmit the returned application before making this decision.': 'यह निर्णय लेने से पहले लौटाया गया आवेदन दोबारा जमा करें।',
  'Resolve this correction through Bihar DET or SIDH.': 'यह सुधार बिहार DET या SIDH से कराएँ।',
  'Check the vocational or equivalent qualification against the certificate, then choose Yes.': 'प्रमाण-पत्र से व्यावसायिक या समकक्ष योग्यता मिलाकर Yes चुनें।',
  'Describe the correction required.': 'क्या सुधार चाहिए, लिखें।',
  'Give the reason for this decision.': 'इस निर्णय का कारण लिखें।',
  'SIDH verification and the official PRN are required before this provisional enrollment can be completed.': 'इस अस्थायी नामांकन को पूरा करने से पहले SIDH सत्यापन और आधिकारिक PRN ज़रूरी हैं।',
  'Clear the PWD category when disability is No': 'दिव्यांगता No होने पर PWD श्रेणी खाली करें।',
  'Show fewer': 'कम दिखाएँ',
  'This admission is approved: the qualification used for trade eligibility, its subjects and its result were checked by the Principal and cannot be changed by an edit.': 'यह प्रवेश स्वीकृत है: ट्रेड पात्रता वाली योग्यता, उसके विषय और परिणाम Principal जाँच चुके हैं; सुधार से नहीं बदले जा सकते।',
  'The enrollment of this admission is withdrawn or cancelled; its admission can no longer be edited.': 'इस प्रवेश का नामांकन वापस लिया या रद्द किया जा चुका है; अब इसे बदला नहीं जा सकता।',
  'Approved admission': 'स्वीकृत प्रवेश',
  "The qualification used for trade eligibility can still be corrected; a correction is checked again against the trade's entry rules, and its result must be passed.": 'ट्रेड पात्रता वाली योग्यता अब भी ठीक की जा सकती है; सुधार को ट्रेड की प्रवेश शर्तों पर फिर से जाँचा जाता है, और उसका परिणाम उत्तीर्ण होना चाहिए।',
  'The admission date can be changed only while the same fee structure applies.': 'प्रवेश की तारीख तभी बदलेगी जब उस तारीख पर भी वही फीस लागू हो।',
  'Date of birth cannot be after the admission date.': 'जन्म तिथि प्रवेश की तारीख के बाद की नहीं हो सकती।',
  'Enter the total and obtained marks, or choose another result type.': 'कुल और प्राप्त अंक दोनों लिखें, या दूसरा परिणाम प्रकार चुनें।',
  'Add a qualification card below': 'नीचे योग्यता का कार्ड जोड़ें',
  '8th': '8वीं', '10th': '10वीं', '12th': '12वीं', Diploma: 'डिप्लोमा', 'Graduate and Above': 'स्नातक या अधिक',
}
const PATTERNS = [
  [/^(\d+) fields to fix$/, m => `${m[1]} खाने ठीक करें`],
  [/^Qualification #(\d+)(?: \(([^)]+)\))?: (.+)$/, m => {
    const label = m[2] ? `${OPTIONS[m[2]] || m[2]} (कार्ड #${m[1]})` : `योग्यता कार्ड #${m[1]}`
    const translated = TEXTS[m[3]] || patternHindi(m[3])
    return translated ? `${label}: ${translated}` : null
  }],
  [/^(8th|10th|12th|Diploma|Graduate and Above|Other): (.+)$/, m => (TEXTS[m[2]] || patternHindi(m[2])) && `${OPTIONS[m[1]] || m[1]}: ${TEXTS[m[2]] || patternHindi(m[2])}`],
  [/^Trainee must be at least 14 on (.+)\.$/, m => `${m[1]} को उम्र कम से कम 14 वर्ष होनी चाहिए।`],
  [/^Check the date of birth\. The applicant is too young for this examination\.$/, () => 'जन्म तिथि जाँचें। इस परीक्षा के लिए आवेदक की उम्र कम है।'],
  [/^Passing year must be between (\d+) and (\d+)\.$/, m => `पास होने का वर्ष ${m[1]} से ${m[2]} के बीच होना चाहिए।`],
  [/^(.+) is above the highest qualification; correct either\.$/, m => `${OPTIONS[m[1]] || m[1]} सबसे ऊँची योग्यता से ऊपर है; किसी एक को सुधारें।`],
  [/^(.+) needs Science and Mathematics passed; (.+) not passed in this qualification\.$/, m => `${tradeSubject(m[1])} के लिए गणित और विज्ञान दोनों में पास होना ज़रूरी है।`],
  [/^(.+) needs Science and Mathematics, a vocational/, m => `${tradeSubject(m[1])} के लिए विज्ञान और गणित, उसी सेक्टर का व्यावसायिक विषय या समकक्ष योग्यता चाहिए।`],
  [/^(.+) needs (.+)\.$/, m => `${tradeSubject(m[1])} के लिए ज़रूरी योग्यता: ${m[2]}`],
  [/^"(.*)" is invalid\. Enter a date/, m => `"${m[1]}" सही तारीख नहीं है; DD/MM/YYYY में लिखें।`],
  [/^Academic session (.+) uses session code (.+)\.$/, m => `शैक्षणिक सत्र ${m[1]} का कोड ${m[2]} है।`],
  [/^Admission date cannot be changed to (\S+): the fee account uses structure (.+), but on that date no fee structure was in force\.$/, m => `प्रवेश की तारीख ${m[1]} नहीं हो सकती: फीस खाता ${m[2]} पर है, पर उस तारीख पर कोई फीस लागू नहीं थी।`],
  [/^Admission date cannot be changed to (\S+): the fee account uses structure (.+), but on that date structure (.+) applies\.$/, m => `प्रवेश की तारीख ${m[1]} नहीं हो सकती: फीस खाता ${m[2]} पर है, पर उस तारीख पर ${m[3]} लागू है।`],
  [/^All seats for this batch have been filled\. Seats kept by trainees .+ closed on (\S+): (\d+)\.$/, m => `इस बैच की सभी सीटें भर चुकी हैं। ${m[1]} को प्रवेश बंद होने के बाद निकले छात्रों की ${m[2]} सीट भरी ही मानी जाती हैं।`],
  [/^Admissions for this batch closed on (.+)\.$/, m => `इस बैच में प्रवेश ${m[1]} को बंद हो गया।`],
  [/^(.+) requires a minimum age of (\d+) years/, m => `${tradeSubject(m[1])} के लिए सत्र शुरू होने पर कम से कम ${m[2]} वर्ष उम्र चाहिए।`],
  [/use (\d+) characters or fewer\.$/i, m => `${m[1]} अक्षर तक लिखें।`],
  [/^Show the other (\d+) fields$/, m => `बाकी ${m[1]} खाने दिखाएँ`],
  [/^(.+) allows a maximum age of (\d+) years on the session start date (.+)\.$/, m => `${tradeSubject(m[1])} के लिए सत्र शुरू होने की तारीख ${m[3]} को अधिकतम आयु ${m[2]} वर्ष है।`],
  [/^(.+) requires Science and Mathematics passed; (.+) not passed\.$/, m => `${tradeSubject(m[1])} के लिए गणित और विज्ञान दोनों में पास होना ज़रूरी है (${m[2].replace('Mathematics', 'गणित').replace('Science', 'विज्ञान').replace(' and ', ' और ')} पास नहीं)।`],
  [/^(.+) requires Science and Mathematics, a vocational/, m => `${tradeSubject(m[1])} के लिए विज्ञान और गणित, उसी सेक्टर का व्यावसायिक विषय या समकक्ष योग्यता चाहिए।`],
  [/^(.+) requires (.+)\.$/, m => `${tradeSubject(m[1])} के लिए ज़रूरी योग्यता: ${m[2]}`],
]
/** Return only the Hindi half for a message, or null when no translation applies. */
function patternHindi(text) {
  for (const [pattern, hindi] of PATTERNS) {
    const match = String(text).match(pattern)
    if (match) {
      const translated = hindi(match)
      if (translated) return translated
    }
  }
  return null
}
/** A message of the form as "English / हिंदी"; one that is not listed stays in English. */
export function bilingualText(text) {
  if (TEXTS[text]) return both(text, TEXTS[text])
  const translated = patternHindi(text)
  if (translated) return both(text, translated)
  return text
}
