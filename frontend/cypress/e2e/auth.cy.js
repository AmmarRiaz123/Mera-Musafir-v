/**
 * Auth flow — the one spec that drives the real login form rather than the API
 * helper, because the form is what's under test here.
 */
describe('Auth', () => {
  beforeEach(() => {
    cy.clearLocalStorage()
  })

  it('signs a traveller in and lands them on the traveller home', () => {
    cy.visitApp('/login')

    cy.contains('.q-field', 'Email').find('input').type(Cypress.env('travellerEmail'))
    cy.contains('.q-field', 'Password').find('input').type(Cypress.env('travellerPassword'))
    cy.contains('button', 'Login').click()

    // Off the login page, and holding a token.
    cy.location('hash', { timeout: 20000 }).should('not.contain', '/login')
    cy.window().its('localStorage.token').should('be.a', 'string').and('have.length.greaterThan', 10)
  })

  it('refuses a wrong password and stays put', () => {
    cy.visitApp('/login')

    cy.contains('.q-field', 'Email').find('input').type(Cypress.env('travellerEmail'))
    cy.contains('.q-field', 'Password').find('input').type('definitely-not-the-password')
    cy.contains('button', 'Login').click()

    cy.contains(/do not match|invalid|incorrect|credentials/i, { timeout: 15000 }).should('be.visible')
    cy.location('hash').should('contain', '/login')
    cy.window().its('localStorage').invoke('getItem', 'token').should('be.null')
  })

  it('requires both fields before it will submit', () => {
    cy.visitApp('/login')

    cy.contains('button', 'Login').click()

    cy.contains(/is required/i).should('be.visible')
    cy.location('hash').should('contain', '/login')
  })

  it('keeps a signed-in session across a reload', () => {
    cy.loginAsTraveller()
    cy.visitApp('/')

    cy.location('hash', { timeout: 20000 }).should('not.contain', '/login')

    cy.reload()

    cy.location('hash').should('not.contain', '/login')
    cy.window().its('localStorage.token').should('be.a', 'string')
  })

  it('sends an anonymous visitor to login when they ask for a protected page', () => {
    cy.visitApp('/my-trips')

    cy.location('hash', { timeout: 20000 }).should('contain', '/login')
  })

  it('routes an admin to the admin console, not the traveller home', () => {
    cy.loginViaApi(Cypress.env('adminEmail'), Cypress.env('adminPassword'))
    cy.visitApp('/admin')

    cy.location('hash', { timeout: 20000 }).should('contain', '/admin')
    cy.contains(/dashboard|users|reports/i).should('exist')
  })

  it('bounces a traveller away from the admin console', () => {
    cy.loginAsTraveller()
    cy.visitApp('/admin')

    cy.location('hash', { timeout: 20000 }).should('not.contain', '/admin')
  })
})
