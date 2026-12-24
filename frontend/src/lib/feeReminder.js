import { rupee } from './datetime'

const slashDate = value => value.split('-').reverse().join('/')

/** The reminder text for WhatsApp, SMS and the staff member's own email app. The staff member sees it in that app and presses send there. */
export function reminderText(row, instituteName) {
  const amount = rupee(row.balance)
  const due = row.next_due_date ? slashDate(row.next_due_date) : ''
  return [
    `${instituteName}: Fee reminder`,
    `${row.full_name} (${row.application_number})`,
    `आपकी ${amount} फीस बाकी है।${due ? ` अंतिम तारीख: ${due}।` : ''} कृपया संस्थान के कार्यालय में जमा करें।`,
    `Your fee of ${amount} is still to be paid.${due ? ` Due date: ${due}.` : ''} Please pay it at the institute office.`,
  ].join('\n')
}

// Mobile numbers are stored as 10 Indian digits (server rule).
export const whatsappLink = (row, instituteName) => `https://wa.me/91${row.mobile_number}?text=${encodeURIComponent(reminderText(row, instituteName))}`
export const smsLink = (row, instituteName) => `sms:+91${row.mobile_number}?body=${encodeURIComponent(reminderText(row, instituteName))}`
// Used while the college email is not set up.
export const mailLink = (row, instituteName) => `mailto:${encodeURIComponent(row.email)}?subject=${encodeURIComponent(`${instituteName}: fee reminder`)}&body=${encodeURIComponent(reminderText(row, instituteName).replaceAll('\n', '\r\n'))}`
