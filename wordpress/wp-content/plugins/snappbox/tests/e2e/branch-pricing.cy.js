describe('SnappBox branch pricing', () => {
  beforeEach(() => {
    cy.env(['wpUsername', 'wpPassword']).then(({ wpUsername, wpPassword }) => {
      expect(wpUsername, 'WP_USERNAME').to.not.be.empty;
      expect(wpPassword, 'WP_PASSWORD').to.not.be.empty;

      cy.visit('/wp-login.php');
      cy.get('#user_login')
        .should('be.visible')
        .clear()
        .type(wpUsername);
      cy.get('#user_pass')
        .should('be.visible')
        .clear()
        .type(wpPassword, { log: false });
      cy.get('#wp-submit').click();
      cy.url().should('include', '/wp-admin/');
    });
  });

  it('updates the price when another branch is selected', () => {
    cy.env(['snappboxOrderId']).then(({ snappboxOrderId }) => {
      expect(snappboxOrderId, 'SNAPPBOX_ORDER_ID').to.match(/^\d+$/);

      let pricingRequestCount = 0;
      cy.intercept('POST', '**/wp-admin/admin-ajax.php', (request) => {
        const requestBody = String(request.body);
        if (!requestBody.includes('action=snappb_get_pricing')) return;

        request.alias = 'getBranchPricing';
        pricingRequestCount += 1;
        const fare = pricingRequestCount === 1 ? 125000 : 175000;

        request.reply({
          statusCode: 200,
          body: {
            success: true,
            data: {
              finalCustomerFare: fare,
              totalFare: fare,
            },
          },
        });
      });

      cy.visit(`/wp-admin/post.php?post=${snappboxOrderId}&action=edit`);
      cy.get('.snappbox-pricing-order')
        .should('be.visible')
        .click();

      cy.get('.sb-modal').should('be.visible');
      cy.get('.address-selector option')
        .should('have.length.greaterThan', 1);

      cy.wait('@getBranchPricing')
        .its('request.body')
        .then((initialRequestBody) => {
          const initialBranchId = new URLSearchParams(String(initialRequestBody)).get('branchId');
          expect(initialBranchId, 'initial branch id').to.not.be.empty;

          cy.get('#pricing-message')
            .should('be.visible')
            .invoke('text')
            .then((initialPrice) => {
              cy.get('.address-selector option')
                .eq(1)
                .invoke('val')
                .then((secondBranchId) => {
                  expect(String(secondBranchId), 'second branch id')
                    .to.not.equal(initialBranchId);

                  cy.get('.address-selector')
                    .select(String(secondBranchId), { force: true });
                });

              cy.wait('@getBranchPricing')
                .its('request.body')
                .then((changedRequestBody) => {
                  const changedBranchId = new URLSearchParams(String(changedRequestBody)).get('branchId');
                  expect(changedBranchId, 'changed branch id')
                    .to.not.equal(initialBranchId);
                });

              cy.get('#pricing-message')
                .should('be.visible')
                .invoke('text')
                .should('not.equal', initialPrice);
            });
        });
    });
  });
});
