import './commands'

// Quasar and Vue Router both throw benign navigation errors when a redirect
// interrupts an in-flight navigation (a route guard bouncing a logged-in user,
// for instance). Those aren't failures of the thing under test.
Cypress.on('uncaught:exception', (err) => {
  if (/Navigation (cancelled|aborted)|redundant navigation/i.test(err.message)) {
    return false
  }

  return true
})
