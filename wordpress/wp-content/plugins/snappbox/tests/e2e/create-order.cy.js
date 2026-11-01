describe('SnappBox create order', () => {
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

  it('creates a SnappBox order after pricing is returned', () => {
    cy.env(['snappboxOrderId']).then(({ snappboxOrderId }) => {
      expect(snappboxOrderId, 'SNAPPBOX_ORDER_ID').to.match(/^\d+$/);

      cy.intercept('POST', '**/wp-admin/admin-ajax.php', (request) => {
        const requestBody = String(request.body);

        if (requestBody.includes('action=snappb_get_pricing')) {
          request.alias = 'getSnappBoxPricing';
          request.reply({
            statusCode: 200,
            body: {
              success: true,
              data: {
                finalCustomerFare: 100000,
                totalFare: 125000,
              },
            },
          });
        }

        if (requestBody.includes('action=snappb_create_order')) {
          request.alias = 'createSnappBoxOrder';
          request.reply({
            statusCode: 200,
            body: {
              success: true,
              data: {
                response: {
                  success: true,
                  message: 'SnappBox order created',
                  orderId: 'SB-TEST-001',
                },
              },
            },
          });
        }
      });

      cy.visit(`/wp-admin/post.php?post=${snappboxOrderId}&action=edit`);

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

      cy.get('#sb-voucher-code')
        .should('be.visible')
        .type('R101');
      cy.get('#add-voucher-code').click();
      cy.wait('@getSnappBoxPricing');

      cy.get('#snappbox-create-order')
        .should('be.visible')
        .and('not.be.disabled')
        .click();

      cy.wait('@createSnappBoxOrder')
        .its('request.body')
        .then((body) => {
          const requestBody = String(body);
          expect(requestBody).to.include(`order_id=${snappboxOrderId}`);
          expect(requestBody).to.include('voucher_code=R101');
        });
    });
  });
});
