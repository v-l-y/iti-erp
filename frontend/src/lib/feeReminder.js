import { rupee } from './datetime'

const slashDate = value => value.split('-').reverse().join('/')

/** Fills {name}, {amount} and {institute} in the college's wording. */
export function fillMessage(message, row, instituteName) {
  const values = { '{name}': row.full_name, '{amount}': rupee(row.balance), '{institute}': instituteName }
  return message.replace(/\{(?:name|amount|institute)\}/g, blank => values[blank])
}

/** The reminder for one trainee, by WhatsApp, SMS or the staff member's own email app, who presses send there. */
export function reminderText(row, message, instituteName) {
  return [
    fillMessage(message, row, instituteName),
    ...(row.next_due_date ? [`Due date / अंतिम तारीख: ${slashDate(row.next_due_date)}`] : []),
    `Application number: ${row.application_number}`,
  ].join('\n')
}

/** The reminder text the college gets approved on DLT and by Meta for bulk sending. */
export const approvedReminder = ([name, amount], instituteName, phone) =>
  `Dear ${name}, your fee of Rs ${amount} is due at ${instituteName}. Please contact the institute office${phone ? `: ${phone}` : ''}.`

// Mobile numbers are stored as 10 Indian digits (server rule).
export const whatsappTo = (mobile, text) => `https://wa.me/91${mobile}?text=${encodeURIComponent(text)}`
export const smsTo = (mobile, text) => `sms:+91${mobile}?body=${encodeURIComponent(text)}`
export const mailTo = (email, subject, text) => `mailto:${encodeURIComponent(email)}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(text.replaceAll('\n', '\r\n'))}`
export const whatsappLink = (row, message, instituteName) => whatsappTo(row.mobile_number, reminderText(row, message, instituteName))
export const smsLink = (row, message, instituteName) => smsTo(row.mobile_number, reminderText(row, message, instituteName))
// Used while the college email is not set up.
export const mailLink = (row, message, instituteName) => mailTo(row.email, `${instituteName}: fee reminder`, reminderText(row, message, instituteName))
