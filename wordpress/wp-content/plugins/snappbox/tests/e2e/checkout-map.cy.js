describe('SnappBox checkout map', () => {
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

  it('shows the map for SnappBox shipping and updates coordinates when moved', () => {
    // WooCommerce's checkout data layer can abort an obsolete transition
    // while replacing shipping rates after an address change. That expected
    // cancellation should not mask this map behavior test.
    cy.on('uncaught:exception', (error) => {
      const message = String(error && error.message);
      if (error.name === 'AbortError' || /Transition was skipped/i.test(message)) {
        return false;
      }
    });

    // WooCommerce redirects an empty checkout to the cart. Read an existing
    // product from the admin list and add it to the cart first. This avoids
    // relying on the Store API, which may be disabled in local installs.
    cy.visit('/wp-admin/edit.php?post_type=product');
    cy.get('#the-list tr.type-product')
      .first()
      .should('be.visible')
      .find('a.row-title')
      .then(($productLink) => {
        const productUrl = $productLink.attr('href');
        const productMatch = String(productUrl).match(/[?&]post=(\d+)/);
        expect(productMatch, 'product edit URL').to.not.be.null;
        cy.visit(`/?add-to-cart=${productMatch[1]}`);
      });

    // Resolve the configured WooCommerce checkout page instead of assuming
    // that the pretty /checkout/ permalink exists in this local install.
    cy.visit('/wp-admin/admin.php?page=wc-settings&tab=advanced');
    cy.get('#woocommerce_checkout_page_id')
      .should('exist')
      .invoke('val')
      .then((checkoutPageId) => {
        expect(String(checkoutPageId), 'WooCommerce checkout page ID')
          .to.match(/^\d+$/)
          .and.not.equal('0');

        cy.visit(`/?page_id=${checkoutPageId}`);
      });

    cy.get('form.checkout').should('be.visible');

    // SnappBox shipping rates are available for Tehran in this store. Select
    // the province before choosing the shipping method so WooCommerce
    // recalculates the available methods for that destination.
    cy.get('#billing_state')
      .should('exist')
      // WooCommerce enhances this select with Select2 and hides the native
      // element behind the visible Select2 control.
      .select('THR', { force: true });
    cy.get('#billing_state').should('have.value', 'THR');

    cy.get('input[name^="shipping_method["][value^="snappbox_shipping_method"]')
      .should('exist')
      .and('not.be.disabled')
      .first()
      .then(($shippingMethod) => {
        // WooCommerce renders a radio when multiple methods are available,
        // but uses a hidden input when Snappbox is the only available method.
        if ($shippingMethod.attr('type') === 'radio') {
          cy.wrap($shippingMethod).check({ force: true });
        } else {
          cy.wrap($shippingMethod).trigger('change');
        }
      });

    cy.get('#snappbox-map-section')
      .should('be.visible');
    cy.get('#osm-map')
      .should('be.visible')
      .and('have.attr', 'data-snappbox-map');

    let initialLatitude;
    let initialLongitude;
    let expectedLatitude;
    let expectedLongitude;
    cy.get('#customer_latitude')
      .invoke('val')
      .should('not.be.empty')
      .then((value) => {
        initialLatitude = String(value);
      });
    cy.get('#customer_longitude')
      .invoke('val')
      .should('not.be.empty')
      .then((value) => {
        initialLongitude = String(value);
      });

    cy.window().then((win) => {
      const checkoutMap = win.snappboxMaps && win.snappboxMaps['osm-map'];
      expect(checkoutMap, 'checkout map instance').to.exist;
      const center = checkoutMap.map.getCenter();
      const target = [center.lng + 0.01, center.lat + 0.01];
      expectedLongitude = target[0];
      expectedLatitude = target[1];

      // Move the map, then dispatch the user-move events after the programmatic
      // center change. This preserves the component's existing contract: only
      // a user-originated moveend commits the map center to the form fields.
      checkoutMap.map.setCenter(target);
      checkoutMap.map.fire('movestart', { originalEvent: { type: 'cypress' } });
      checkoutMap.map.fire('moveend', { originalEvent: { type: 'cypress' } });
    });

    cy.get('#customer_latitude')
      .invoke('val')
      .should((value) => expect(String(value)).to.not.equal(initialLatitude));
    cy.get('#customer_longitude')
      .invoke('val')
      .should((value) => expect(String(value)).to.not.equal(initialLongitude));

    cy.get('#customer_latitude')
      .invoke('val')
      .should((value) => expect(Number(value)).to.be.closeTo(expectedLatitude, 0.000001));
    cy.get('#customer_longitude')
      .invoke('val')
      .should((value) => expect(Number(value)).to.be.closeTo(expectedLongitude, 0.000001));

    cy.window().then((win) => {
      const checkoutMap = win.snappboxMaps['osm-map'];
      const center = checkoutMap.map.getCenter();
      const marker = checkoutMap.marker.getLngLat();

      expect(center.lat).to.be.closeTo(expectedLatitude, 0.000001);
      expect(center.lng).to.be.closeTo(expectedLongitude, 0.000001);
      expect(marker.lat).to.be.closeTo(center.lat, 0.000001);
      expect(marker.lng).to.be.closeTo(center.lng, 0.000001);
    });
  });
});
