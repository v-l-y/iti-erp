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

// Mobile numbers are stored as 10 Indian digits (server rule).
export const whatsappLink = (row, message, instituteName) => `https://wa.me/91${row.mobile_number}?text=${encodeURIComponent(reminderText(row, message, instituteName))}`
export const smsLink = (row, message, instituteName) => `sms:+91${row.mobile_number}?body=${encodeURIComponent(reminderText(row, message, instituteName))}`
// Used while the college email is not set up.
export const mailLink = (row, message, instituteName) => `mailto:${encodeURIComponent(row.email)}?subject=${encodeURIComponent(`${instituteName}: fee reminder`)}&body=${encodeURIComponent(reminderText(row, message, instituteName).replaceAll('\n', '\r\n'))}`
