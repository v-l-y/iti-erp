export const field = (name, label, type = 'text', required = false, options = [], hint = '', readOnly = false, optionsFrom = null) =>
  ({ name, label, type, required, options, hint, readOnly, optionsFrom })
export const text = (name, label, required = false) => field(name, label, 'text', required)
export const select = (name, label, options, required = true) => field(name, label, 'select', required, options)
export const date = (name, label, required = false) => field(name, label, 'date', required)
export const money = (name, label, required = true) => ({ ...field(name, label, 'number', required), money: true })
export const note = (name, label) => field(name, label, 'textarea')
export const status = ['ACTIVE', 'INACTIVE']
export const paymentMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER']
