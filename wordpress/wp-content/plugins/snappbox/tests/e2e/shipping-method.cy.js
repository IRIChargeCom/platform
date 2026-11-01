describe('SnappBox shipping method', () => {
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

  it('is registered in WooCommerce and exposes its settings page', () => {
    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=shipping&section=snappbox_shipping_method');

    cy.url().should('include', 'section=snappbox_shipping_method');
    cy.get('form').should('be.visible');
    cy.get('#woocommerce_snappbox_shipping_method_enabled')
      .should('exist')
      .and('have.attr', 'type', 'checkbox');
    cy.get('#woocommerce_snappbox_shipping_method_title')
      .should('be.visible')
      .and('have.attr', 'name', 'woocommerce_snappbox_shipping_method_title');
    cy.get('[name="save"]')
      .should('be.visible')
      .and('have.attr', 'type', 'submit');
  });
});
