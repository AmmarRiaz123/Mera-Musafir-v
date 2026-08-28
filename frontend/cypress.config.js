import { defineConfig } from 'cypress'

export default defineConfig({
  e2e: {
    // Quasar's dev server. The app uses hash routing, so every visit() below
    // goes to '/#/...' rather than a plain path.
    baseUrl: 'http://localhost:9000',
    supportFile: 'cypress/support/e2e.js',
    specPattern: 'cypress/e2e/**/*.cy.js',
    fixturesFolder: false,
    video: false,
    screenshotOnRunFailure: true,
    viewportWidth: 1280,
    viewportHeight: 900,
    // The dev server compiles a route the first time it's hit, so the first
    // navigation of a spec is slower than everything after it.
    defaultCommandTimeout: 12000,
    pageLoadTimeout: 60000,
    retries: { runMode: 1, openMode: 0 },
    env: {
      apiUrl: 'http://localhost:8000',
      // Seeded by DatabaseSeeder + TestUsersSeeder + AgencySeeder.
      travellerEmail: 'test1@test.com',
      travellerPassword: 'password',
      agencyEmail: 'agency1@test.com',
      agencyPassword: 'password',
      // The agency the booking spec approves as; it can only act on its own
      // packages, so the spec picks a package belonging to this slug.
      agencySlug: 'hunza-explorers',
      adminEmail: 'admin@meramusafir.com',
      adminPassword: 'password',
    },
  },
})
