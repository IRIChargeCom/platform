const normalizeWooAmount = (value) => {
  const persianDigits = '۰۱۲۳۴۵۶۷۸۹';
  const arabicDigits = '٠١٢٣٤٥٦٧٨٩';

  return Number(
    String(value)
      .replace(/[۰-۹]/g, (digit) => String(persianDigits.indexOf(digit)))
      .replace(/[٠-٩]/g, (digit) => String(arabicDigits.indexOf(digit)))
      .replace(/[^0-9]/g, '')
  );
};

describe('SnappBox checkout fixed price', () => {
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

  it('adds the configured fixed price to the checkout total', () => {
    const fixedPrice = 123456;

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

    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=shipping&section=snappbox_shipping_method');
    cy.get('#woocommerce_snappbox_shipping_method_enabled')
      .check({ force: true });
    // The plugin rejects saving a fixed price while payment on delivery is
    // enabled, so make the test configuration valid before saving.
    cy.get('#woocommerce_snappbox_shipping_method_ondelivery')
      .uncheck({ force: true });
    cy.get('#woocommerce_snappbox_shipping_method_base_cost')
      .clear({ force: true })
      .type(String(fixedPrice), { force: true });
    cy.get('#woocommerce_snappbox_shipping_method_free_delivery')
      .clear({ force: true })
      // Keep the free-delivery threshold above the cart subtotal so the
      // configured fixed price must be used by the shipping calculation.
      .type('999999999', { force: true });
    cy.get('[name="save"]').click({ force: true });

    // Add an existing product so checkout is not redirected to the cart.
    cy.visit('/wp-admin/edit.php?post_type=product');
    cy.get('#the-list tr.type-product')
      .first()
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
        expect(String(checkoutPageId)).to.match(/^\d+$/).and.not.equal('0');
        cy.visit(`/?page_id=${checkoutPageId}`);
      });

    cy.get('form.checkout').should('be.visible');
    cy.get('#billing_state')
      .should('exist')
      .select('THR', { force: true });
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

    // Ask WooCommerce to rebuild the order-review totals. The assertions
    // below retry until the refreshed checkout markup is present; this store
    // does not reliably emit `updated_checkout` for a manual refresh.
    cy.window().then((win) => {
      win.jQuery(document.body).trigger('update_checkout');
    });

    cy.get('tr.cart-subtotal .amount')
      .invoke('text')
      .then((subtotalText) => {
        const subtotal = normalizeWooAmount(subtotalText);

        cy.get('tr.order-total .amount').should(($total) => {
          const total = normalizeWooAmount($total.text());
          const checkoutDelta = total - subtotal;

          // The checkout may add shipping tax on top of the configured
          // shipping price, so verify that the fixed price is included
          // without assuming shipping tax is disabled. Cypress retries this
          // callback while WooCommerce refreshes the order review.
          expect(checkoutDelta, 'checkout shipping delta')
            .to.be.at.least(fixedPrice);
        });
      });
  });
});
