describe('SnappBox quick setup', () => {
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

  it('loads the first quick setup step', () => {
    cy.visit('/wp-admin/admin.php?page=snappbox-quick-setup&step=1');

    cy.get('#sbqs-root').should('be.visible');
    cy.get('.sbqs-stepper').should('be.visible');
    cy.get('.sbqs-step').should('have.length', 4);
    cy.get('.sbqs-step.current .sbqs-dot')
      .should('have.attr', 'aria-current', 'step')
      .and('contain', '1');

    cy.get('#sb_api')
      .should('be.visible')
      .and('have.attr', 'name', 'api');
    cy.get('.sbqs-form button[type="submit"]')
      .should('be.visible')
      .and('not.be.disabled');
  });

});
