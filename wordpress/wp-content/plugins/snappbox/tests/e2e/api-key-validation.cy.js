describe('SnappBox API key validation', () => {
  beforeEach(() => {
    cy.env(['wpUsername', 'wpPassword']).then(({ wpUsername, wpPassword }) => {
      expect(wpUsername, 'WP_USERNAME').to.not.be.empty;
      expect(wpPassword, 'WP_PASSWORD').to.not.be.empty;

      cy.visit('/wp-login.php');
      cy.get('#user_login')
        .should('be.visible')
        .clear()
        .type(wpUsername)
        .should('have.value', wpUsername);
      cy.get('#user_pass')
        .should('be.visible')
        .clear()
        .type(wpPassword, { log: false })
        .should('have.value', wpPassword);
      cy.get('#wp-submit').click();
      cy.url().should('include', '/wp-admin/');
    });
  });

  it('validates a valid API key and advances to the map setup step', () => {
    cy.env(['snappboxApiKey', 'snappboxApiBaseUrl']).then(({ snappboxApiKey, snappboxApiBaseUrl }) => {
      expect(snappboxApiKey, 'SNAPPBOX_API_KEY').to.not.be.empty;
      expect(snappboxApiBaseUrl, 'SNAPPBOX_API_BASE_URL').to.not.be.empty;

      cy.request({
        method: 'GET',
        url: `${snappboxApiBaseUrl}/v1/wallets`,
        headers: {
          Authorization: snappboxApiKey,
          'Content-Type': 'application/json',
        },
        failOnStatusCode: false,
      }).then((response) => {
        expect(response.status, 'SnappBox wallet API status').to.equal(200);
      });

      cy.visit('/wp-admin/admin.php?page=snappbox-quick-setup&step=1');
      cy.get('#sb_api')
        .should('be.visible')
        .clear()
        .type(snappboxApiKey, { log: false });
      cy.get('.sbqs-form button[type="submit"]').click();

      cy.url()
        .should('include', '/wp-admin/admin.php?page=snappbox-quick-setup')
        .and('include', 'step=2');
      cy.get('.sbqs-step.current .sbqs-dot')
        .should('have.attr', 'aria-current', 'step')
        .and('contain', '2');
    });
  });
});
