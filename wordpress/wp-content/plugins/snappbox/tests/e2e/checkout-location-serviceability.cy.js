const loginToWordPress = () => {
  cy.env(['wpUsername', 'wpPassword']).then(({ wpUsername, wpPassword }) => {
    expect(wpUsername, 'WP_USERNAME').to.not.be.empty;
    expect(wpPassword, 'WP_PASSWORD').to.not.be.empty;

    cy.visit('/wp-login.php');
    cy.get('#user_login').clear().type(wpUsername);
    cy.get('#user_pass').clear().type(wpPassword, { log: false });
    cy.get('#wp-submit').click();
    cy.url().should('include', '/wp-admin/');
  });
};

const ignoreWooCommerceTransitionErrors = () => {
  cy.on('uncaught:exception', (error) => {
    const message = String(error && error.message);

    if (
      error.name === 'AbortError' ||
      /Transition was skipped/i.test(message) ||
      /Transition was aborted because of invalid state/i.test(message) ||
      /ViewTransition opt-in disabled/i.test(message)
    ) {
      return false;
    }
  });
};

const openCheckoutWithSnappBox = () => {
  // Use an existing product so an empty cart does not redirect to the cart.
  cy.visit('/wp-admin/edit.php?post_type=product');
  cy.get('#the-list tr.type-product')
    .first()
    .should('be.visible')
    .find('a.row-title')
    .then(($productLink) => {
      const productMatch = String($productLink.attr('href')).match(/[?&]post=(\d+)/);
      expect(productMatch, 'product edit URL').to.not.be.null;
      cy.visit(`/?add-to-cart=${productMatch[1]}`);
    });

  cy.visit('/wp-admin/admin.php?page=wc-settings&tab=advanced');
  cy.get('#woocommerce_checkout_page_id')
    .invoke('val')
    .then((checkoutPageId) => {
      expect(String(checkoutPageId), 'checkout page ID')
        .to.match(/^\d+$/)
        .and.not.equal('0');
      cy.visit(`/?page_id=${checkoutPageId}`);
    });

  cy.get('form.checkout').should('be.visible');
  cy.get('#billing_state').select('THR', { force: true });
  cy.get('#billing_state').should('have.value', 'THR');

  cy.get('input[name^="shipping_method["][value^="snappbox_shipping_method"]')
    .should('exist')
    .first()
    .then(($shippingMethod) => {
      if ($shippingMethod.attr('type') === 'radio') {
        cy.wrap($shippingMethod).check({ force: true });
      } else {
        cy.wrap($shippingMethod).trigger('change');
      }
    });

  cy.get('#snappbox-map-section').should('be.visible');
  cy.get('#customer_latitude').invoke('val').should('not.be.empty');
  cy.get('#customer_longitude').invoke('val').should('not.be.empty');

  // These values are normally populated by the map/geocoder. Set stable
  // checkout values so the server-side pricing request has a city and address
  // regardless of whether the local map tile provider is available.
  cy.get('#customer_city').invoke('val').then((city) => {
    if (!city) {
      cy.get('#customer_city')
        .invoke('val', 'Tehran')
        .invoke('trigger', 'change');
    }
  });
  cy.get('#customer_address').invoke('val', 'Cypress test destination');
  cy.get('#customer_postcode')
    .invoke('val', '1111111111')
    .invoke('trigger', 'change');
  cy.get('#customer_state').invoke('val', 'THR');
  cy.get('#customer_country').invoke('val', 'IR');

  cy.get('#billing_first_name').clear().type('Cypress');
  cy.get('#billing_last_name').clear().type('Serviceability');
  cy.get('#billing_address_1').clear().type('Cypress test destination');
  cy.get('#billing_city').clear().type('Tehran');
  cy.get('#billing_postcode').clear().type('1111111111');
  cy.get('#billing_phone').clear().type('09121234567');
  cy.get('#billing_email').clear().type('cypress@example.com');
};

describe('SnappBox checkout location serviceability', () => {
  beforeEach(() => {
    loginToWordPress();
    ignoreWooCommerceTransitionErrors();
  });

  it('requires a customer location before submitting SnappBox checkout', () => {
    openCheckoutWithSnappBox();

    cy.get('#customer_latitude').invoke('val', '');
    cy.get('#customer_longitude').invoke('val', '');
    cy.get('#place_order').click({ force: true });

    cy.get('.woocommerce-error, .woocommerce-NoticeGroup-checkout')
      .should('contain.text', 'Please select your location on the map.');
  });

  it('posts the selected location for polygon matching or pricing fallback', () => {
    openCheckoutWithSnappBox();

    cy.intercept('POST', '**/?wc-ajax=checkout*').as('checkoutRequest');
    cy.get('#place_order').click({ force: true });

    cy.wait('@checkoutRequest')
      .its('request.body')
      .then((body) => {
        const requestBody = String(body);

        expect(requestBody).to.include('shipping_method');
        expect(requestBody).to.match(/customer_latitude=[^&]+/);
        expect(requestBody).to.match(/customer_longitude=[^&]+/);
        expect(requestBody).to.match(/customer_city=[^&]+/);
        expect(requestBody).to.include('snappbox_geo_nonce=');
      });
  });
});
