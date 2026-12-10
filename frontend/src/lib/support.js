// The ERP's own support mailbox: any user can write to it about a bug or a problem with the app.
// Admission, fee or exam questions go to the institute office, not here.
export const SUPPORT_EMAIL = import.meta.env.VITE_SUPPORT_EMAIL || 'administrator@iti-erp.in'

// mailto link with the context support needs. Never add trainee details (Aadhaar, bank, marks) here.
export function supportMailto({ institute = '', username = '', role = '', page = '' } = {}) {
  const subject = `${institute ? `${institute}: ` : ''}ITI ERP problem`
  const body = [
    'What happened:',
    '',
    'What you expected:',
    '',
    '---',
    `User: ${username || '-'}${role ? ` (${role})` : ''}`,
    `Institute: ${institute || '-'}`,
    `Page: ${page || '-'}`,
    `Time: ${new Date().toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' })} IST`,
  ].join('\n')
  return `mailto:${SUPPORT_EMAIL}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`
}
