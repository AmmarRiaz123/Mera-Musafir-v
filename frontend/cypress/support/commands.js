/**
 * Shared helpers for the E2E specs.
 *
 * Signing in goes through the API rather than the login form, except in the
 * auth spec itself. Driving the form for every test would mean each spec
 * re-tests login, and one broken selector would fail all of them.
 */

Cypress.Commands.add('loginViaApi', (email, password) => {
  cy.request('POST', `${Cypress.env('apiUrl')}/api/v1/login`, { email, password }).then(
    ({ body }) => {
      const { user, token } = body.data

      // Exactly what authStore.setAuthData writes, so the app boots signed in.
      window.localStorage.setItem('token', token)
      window.localStorage.setItem('user', JSON.stringify(user))

      cy.wrap({ user, token }, { log: false }).as('session')
    },
  )
})

Cypress.Commands.add('loginAsTraveller', () => {
  cy.loginViaApi(Cypress.env('travellerEmail'), Cypress.env('travellerPassword'))
})

Cypress.Commands.add('loginAsAgency', () => {
  cy.loginViaApi(Cypress.env('agencyEmail'), Cypress.env('agencyPassword'))
})

/** Navigate within the hash-routed SPA. */
Cypress.Commands.add('visitApp', (path = '/') => {
  cy.visit(`/#${path.startsWith('/') ? path : `/${path}`}`)
})

/**
 * Quasar renders its own input elements inside a q-field wrapper, so a plain
 * label selector won't reach the control. This finds the field whose label
 * matches, then types into the input it contains.
 */
Cypress.Commands.add('fillField', (labelText, value) => {
  cy.contains('.q-field', labelText)
    .find('input, textarea')
    .first()
    .clear()
    .type(value, { delay: 0 })
})

/** An authenticated API call using the token the session helpers stored. */
Cypress.Commands.add('apiRequest', (method, path, body = undefined) => {
  const token = window.localStorage.getItem('token')

  return cy.request({
    method,
    url: `${Cypress.env('apiUrl')}${path}`,
    body,
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    failOnStatusCode: false,
  })
})
