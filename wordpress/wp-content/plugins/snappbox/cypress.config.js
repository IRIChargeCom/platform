const { defineConfig } = require('cypress');

module.exports = defineConfig({
  e2e: {
    baseUrl: process.env.CYPRESS_BASE_URL || 'http://localhost:8080',
    specPattern: 'tests/e2e/**/*.cy.js',
    supportFile: 'tests/support/e2e.js',
  },
  env: {
    wpUsername: process.env.WP_USERNAME || '',
    wpPassword: process.env.WP_PASSWORD || '',
    snappboxApiKey: process.env.SNAPPBOX_API_KEY || '',
    snappboxApiBaseUrl: process.env.SNAPPBOX_API_BASE_URL || 'https://b2b-stg.snapp-box.com',
    snappboxOrderId: process.env.SNAPPBOX_ORDER_ID || '',
  },
});
