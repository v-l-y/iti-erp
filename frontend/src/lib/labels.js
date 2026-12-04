// Stored codes (MALE, NOT_TRACKED, SIDH_VERIFIED, 10TH...) shown as readable words on screen.
// Identifiers (codes, numbers, references, usernames) are never changed.
const ACRONYMS = new Set(['OBC', 'SC', 'ST', 'EWS', 'PWD', 'CTS', 'NTC', 'SIDH', 'DET', 'AITT', 'DGT', 'ITI', 'ITSU', 'UID', 'SRN', 'PRN', 'NCVT', 'DST'])
const CODE = /^(?:[A-Z]+(?:_[A-Z]+)*|\d{1,2}TH)$/
const IDENTIFIER_KEY = /(code|number|reference|prn|username|name|_by|^id|_id)$/i

export function codeLabel(value, key = '') {
  if (typeof value !== 'string' || !CODE.test(value) || IDENTIFIER_KEY.test(key)) return value
  if (/^\d{1,2}TH$/.test(value)) return value.slice(0, -2) + 'th'
  if (ACRONYMS.has(value)) return value
  return value.split('_').map((word, i) => ACRONYMS.has(word) ? word : i === 0 ? word[0] + word.slice(1).toLowerCase() : word.toLowerCase()).join(' ')
}
