describe('SnappBox order pricing', () => {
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

  it('opens the pricing box and displays a price', () => {
    cy.env(['snappboxOrderId']).then(({ snappboxOrderId }) => {
      expect(snappboxOrderId, 'SNAPPBOX_ORDER_ID').to.match(/^\d+$/);

      cy.intercept('POST', '**/wp-admin/admin-ajax.php', (request) => {
        const requestBody = String(request.body);
        if (requestBody.includes('action=snappb_get_pricing')) {
          request.alias = 'getSnappBoxPricing';
          const hasDiscountCode = requestBody.includes('voucher_code=R101');

          request.reply({
            statusCode: 200,
            body: {
              success: true,
              data: {
                finalCustomerFare: hasDiscountCode ? 100000 : 125000,
                totalFare: hasDiscountCode ? 125000 : 150000,
              },
            },
          });
        }
      });

      cy.visit(`/wp-admin/post.php?post=${snappboxOrderId}&action=edit`);

      // WooCommerce can leave an order locked after a previous test run.
      // Take over the edit lock when the localized dialog is displayed.
      cy.get('body').then(($body) => {
        const takeoverLabel = /take over|به عهده بگیر/i;
        const $takeOver = $body.find('a, button, [role="button"]').filter((_, element) =>
          takeoverLabel.test(Cypress.$(element).text().trim())
        );
        if ($takeOver.length) {
          cy.wrap($takeOver.first()).click({ force: true });
        }
      });

      cy.get('.snappbox-pricing-order')
        .should('be.visible')
        .click();
      cy.wait('@getSnappBoxPricing');

      cy.get('.sb-modal').should('be.visible');
      cy.get('#pricing-message')
        .should('be.visible')
        .invoke('text')
        .should('match', /\d/);

      cy.get('#sb-voucher-code')
        .should('be.visible')
        .type('R101');
      cy.get('#add-voucher-code')
        .should('be.visible')
        .click();

      cy.wait('@getSnappBoxPricing')
        .its('request.body')
        .then((body) => {
          expect(String(body)).to.include('voucher_code=R101');
        });
      cy.get('#pricing-message')
        .should('be.visible')
        .invoke('text')
        .should('match', /\d/);
    });
  });
});
