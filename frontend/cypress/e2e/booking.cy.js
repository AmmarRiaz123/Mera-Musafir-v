/**
 * Booking — the vet-then-pay lifecycle the business runs on:
 * request → agency approves → traveller pays → seat confirmed.
 *
 * The agency's approval step is done over the API rather than by driving a
 * second browser session; the agency dashboard has its own coverage, and what
 * this spec is about is the traveller's path through it.
 */
describe('Booking and payment', () => {
  let pkg

  const asAgency = (method, path) =>
    cy
      .request('POST', `${Cypress.env('apiUrl')}/api/v1/login`, {
        email: Cypress.env('agencyEmail'),
        password: Cypress.env('agencyPassword'),
      })
      .then(({ body }) =>
        cy.request({
          method,
          url: `${Cypress.env('apiUrl')}${path}`,
          headers: { Authorization: `Bearer ${body.data.token}`, Accept: 'application/json' },
          failOnStatusCode: false,
        }),
      )

  beforeEach(() => {
    cy.clearLocalStorage()
    cy.loginAsTraveller()

    // Must be a package owned by the agency this spec logs in as — only the
    // owning agency may approve or cancel its bookings.
    cy.request(`${Cypress.env('apiUrl')}/api/v1/packages`).then(({ body }) => {
      pkg = body.data.find(
        (p) => !p.is_full && p.status === 'published' && p.agency.slug === Cypress.env('agencySlug'),
      )
      expect(pkg, `a bookable package owned by ${Cypress.env('agencySlug')}`).to.exist
    })

    // Clear anything this traveller already holds, so each test starts from a
    // clean slate and the spec can be re-run against the same seed.
    cy.apiRequest('GET', '/api/v1/bookings/my').then(({ body }) => {
      ;(body.data || [])
        .filter((b) => b.status !== 'cancelled')
        .forEach((b) => {
          asAgency('POST', `/api/v1/packages/${b.package.slug}/bookings/${b.id}/cancel`)
        })
    })
  })

  it('books a package, which lands pending and cannot be paid yet', () => {
    cy.visitApp(`/packages/${pkg.slug}`)

    cy.contains('button, .q-btn', 'Book Now', { timeout: 20000 }).click()

    cy.contains('.bk-title', 'Book this trip').should('be.visible')
    cy.contains('.q-btn', 'Send request').click()

    // The package page now reports it as pending, not payable.
    cy.contains(/Booking pending|Waiting for/i, { timeout: 20000 }).should('be.visible')

    // And the API refuses payment while the agency hasn't approved.
    cy.apiRequest('GET', '/api/v1/bookings/my').then(({ body }) => {
      const booking = body.data.find((b) => b.package.slug === pkg.slug)
      expect(booking.status).to.eq('pending')

      cy.apiRequest('POST', '/api/v1/payments/initiate', {
        type: 'booking',
        id: booking.id,
      }).then((res) => {
        expect(res.status).to.eq(422)
        expect(res.body.message).to.match(/hasn't approved/i)
      })
    })
  })

  it('pays an approved booking and gets a receipt', () => {
    // Request through the UI...
    cy.visitApp(`/packages/${pkg.slug}`)
    cy.contains('button, .q-btn', 'Book Now', { timeout: 20000 }).click()
    cy.contains('.q-btn', 'Send request').click()
    cy.contains(/Booking pending|Waiting for/i, { timeout: 20000 }).should('be.visible')

    // ...the agency approves it...
    cy.apiRequest('GET', '/api/v1/bookings/my').then(({ body }) => {
      const booking = body.data.find((b) => b.package.slug === pkg.slug)

      asAgency('POST', `/api/v1/packages/${pkg.slug}/bookings/${booking.id}/confirm`).then((res) => {
        expect(res.status).to.be.within(200, 299)
      })

      // ...and the traveller pays from My Trips. Bookings live behind the
      // "My Packages" tab, not the default "Created by Me" one.
      cy.visitApp('/my-trips')
      cy.contains('.q-tab', 'My Packages', { timeout: 20000 }).click()

      cy.contains('Payment due', { timeout: 20000 }).should('be.visible')
      cy.contains('.q-btn', 'Pay now').click()

      cy.location('hash', { timeout: 20000 }).should('contain', '/checkout')

      // Only the sandbox gateway is offered while merchant credentials are absent.
      cy.contains('Test payment').should('be.visible')
      cy.contains('JazzCash').should('not.exist')

      cy.contains('.q-btn', /^Pay PKR/).click()

      // Receipt.
      cy.contains('Reference', { timeout: 25000 }).should('be.visible')
      cy.contains(/MM\d{6}[0-9A-F]{6}/).should('be.visible')

      // And the booking really is settled.
      cy.apiRequest('GET', '/api/v1/bookings/my').then((r) => {
        const settled = r.body.data.find((b) => b.id === booking.id)
        expect(settled.status).to.eq('confirmed')
        expect(settled.payment_status).to.eq('paid')
      })
    })
  })

  it('shows a decline without taking the money', () => {
    cy.visitApp(`/packages/${pkg.slug}`)
    cy.contains('button, .q-btn', 'Book Now', { timeout: 20000 }).click()
    cy.contains('.q-btn', 'Send request').click()
    cy.contains(/Booking pending|Waiting for/i, { timeout: 20000 }).should('be.visible')

    cy.apiRequest('GET', '/api/v1/bookings/my').then(({ body }) => {
      const booking = body.data.find((b) => b.package.slug === pkg.slug)

      asAgency('POST', `/api/v1/packages/${pkg.slug}/bookings/${booking.id}/confirm`)

      cy.visitApp(`/checkout?type=booking&id=${booking.id}`)

      cy.contains('Simulate a declined payment', { timeout: 20000 }).click()

      cy.contains(/declined/i, { timeout: 20000 }).should('be.visible')
      cy.contains('Reference').should('not.exist')

      // Still approved and unpaid — no seat sold, no receipt.
      cy.apiRequest('GET', '/api/v1/bookings/my').then((r) => {
        const after = r.body.data.find((b) => b.id === booking.id)
        expect(after.status).to.eq('approved')
        expect(after.payment_status).to.eq('unpaid')
      })
    })
  })

  it('refuses a checkout link for a booking the agency has not approved', () => {
    cy.visitApp(`/packages/${pkg.slug}`)
    cy.contains('button, .q-btn', 'Book Now', { timeout: 20000 }).click()
    cy.contains('.q-btn', 'Send request').click()
    cy.contains(/Booking pending|Waiting for/i, { timeout: 20000 }).should('be.visible')

    cy.apiRequest('GET', '/api/v1/bookings/my').then(({ body }) => {
      const booking = body.data.find((b) => b.package.slug === pkg.slug)

      // The checkout page will happily render for a booking that hasn't been
      // approved — it only knows the booking is yours. The guarantee that
      // matters is that pressing Pay takes no money, which the API enforces.
      cy.visitApp(`/checkout?type=booking&id=${booking.id}`)

      cy.contains('.q-btn', /^Pay PKR/, { timeout: 20000 }).click()

      cy.contains(/hasn't approved/i, { timeout: 20000 }).should('be.visible')
      cy.contains('Reference').should('not.exist')

      // Nothing was charged and the booking is untouched.
      cy.apiRequest('GET', '/api/v1/payments').then((r) => {
        const forThis = (r.body.data || []).filter(
          (p) => p.status === 'succeeded' && p.payable?.id === booking.id,
        )
        expect(forThis, 'no settled payment for an unapproved booking').to.have.length(0)
      })

      cy.apiRequest('GET', '/api/v1/bookings/my').then((r) => {
        const after = r.body.data.find((b) => b.id === booking.id)
        expect(after.status).to.eq('pending')
        expect(after.payment_status).to.eq('unpaid')
      })
    })
  })
})
