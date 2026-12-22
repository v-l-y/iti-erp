import { nextTick } from 'vue'

// A submit button is disabled while its request runs, and a disabled button loses the keyboard focus. When the request
// was refused, the focus goes to the message that says why; the form's fields follow it.
export async function focusLostToError() {
  await nextTick()
  const focused = document.activeElement
  if (focused && focused !== document.body && !focused.disabled) return
  const form = [...document.querySelectorAll('[role=dialog]')].at(-1) || document
  const message = form.querySelector('.error-notice')
  if (!message) return
  message.tabIndex = -1
  message.focus({ preventScroll: true })
  // Centred, because the message is still unfolding to its full height.
  message.scrollIntoView({ block: 'center' })
}
