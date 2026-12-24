/** v-reveal: scrolls a message that has just appeared into view, so it is not missed below the edge of a window. */
export const vReveal = {
  // After the message has opened: before that it has no height to scroll to.
  mounted: element => setTimeout(() => element.scrollIntoView({ block: 'nearest' }), 350),
}
