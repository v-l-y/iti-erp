// A blank in a DLT-approved SMS: {#var#}, or a tagged one such as {#numeric#}. The server uses the same rule.
const BLANK = /\{#[a-z]+#\}/gi

export const blankCount = message => (message.match(BLANK) || []).length

/** The text around the blanks: one part more than there are blanks. */
export const textParts = message => message.split(BLANK)

/** What a blank most likely holds: after "Dear" it is the name of each trainee. */
export const firstValues = message => textParts(message).slice(0, -1).map(part => /\bDear\s*$/i.test(part) ? '{name}' : '')

/** Puts `values` into the blanks in order; an empty value leaves the blank visible as "____". */
export function fillBlanks(message, values) {
  let index = 0
  return message.replace(BLANK, () => values[index++] || '____')
}

/** Common types with a text to get approved on DLT. At most two blanks: DLT may refuse more. */
export const suggestions = institute => [
  { title: 'Notice', message: `Dear {#var#}, notice: {#var#}. Please contact the ${institute} office.` },
  { title: 'Invitation', message: `Dear trainee, you are invited to {#var#} at ${institute} on {#var#}.` },
  { title: 'Holiday', message: `Dear trainee, ${institute} will be closed on {#var#} for {#var#}.` },
  { title: 'Exam date', message: `Dear {#var#}, your exam at ${institute} is on {#var#}. Please bring your hall ticket.` },
  { title: 'Documents', message: `Dear {#var#}, please submit your documents at the ${institute} office by {#var#}.` },
]
