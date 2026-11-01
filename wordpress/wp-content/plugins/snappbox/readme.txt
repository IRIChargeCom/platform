=== SnappBox ===
Contributors: @samooel, @snappbox
Tags: woocommerce, shipping, delivery, tracking, orders
Requires at least: 5.6
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage WooCommerce deliveries through SnappBox directly from your WordPress dashboard.

== Description ==

SnappBox connects WooCommerce to the SnappBox delivery platform. It provides delivery pricing, branch management, map-based service areas, order creation, and delivery-status tracking.

= Highlights =

* WooCommerce shipping-method integration
* Multiple store branches with independent addresses and contact details
* Map-based delivery polygons for each branch
* Automatic branch suggestions based on the customer’s delivery location
* Cash on delivery, flat-rate, free-shipping, and SnappBox wallet options
* Delivery status visibility in the WordPress dashboard
* RTL map support for Persian-language stores

= Requirements =

* WordPress 5.6 or newer
* WooCommerce installed and activated
* PHP 7.4 or newer

= Installation =

1. Download the plugin from https://snapp-box.com/wordpress-plugin.
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Select the downloaded ZIP file, install it, and click **Activate Plugin**.
4. Open **WooCommerce → SnappBox Quick Setup**.
5. Get your token from snapp-box.com/connect.
6. Paste the token into the activation wizard and continue through the setup steps.
7. Save the settings and add SnappBox to the appropriate WooCommerce shipping zone.

WooCommerce must be installed and active before SnappBox is activated.

= Basic configuration =

1. Add your store information and set the store location on the map.
2. Enable the SnappBox shipping method.
3. Configure supported cities and regions.
4. Configure cash on delivery, flat-rate, free-shipping, or SnappBox wallet options.
5. Go to **WooCommerce → Settings → Shipping → Shipping Zones**.
6. Add **SnappBox** to the appropriate shipping zone and save.

= Multi-branch delivery =

SnappBox supports multiple store branches. Each branch can have its own name, contact details, address, map location, block and unit information, and delivery coverage area.

To add or edit a branch:

1. Open **SnappBox → Branches** in the WordPress dashboard.
2. Click **Add branch**, or choose **Edit Branch** for an existing branch.
3. Enter the branch information and move the map pin to the exact location.
4. Draw the branch’s delivery area on the map.
5. Mark one branch as **Default** when it should be the main store address.
6. Save the branch.

The first branch is automatically set as the default when no other branches exist. Branches can be edited or removed from the same management screen.

= Delivery polygons =

A polygon defines the geographic area served by a branch. SnappBox checks the customer’s latitude and longitude against branch polygons and can suggest the closest matching branch during checkout and order management.

To draw a polygon:

1. Open the branch form and locate the map.
2. Click **Start Drawing Area**.
3. Add at least three points around the service area.
4. Close the shape, review the boundary, and save the branch.

Coordinates are stored as longitude/latitude pairs and sent to the SnappBox API as WKT. Example:

    POLYGON ((51.3174 35.6656, 51.3300 35.6656, 51.3300 35.6800, 51.3174 35.6656))

The first and last points should close the shape. Avoid self-intersecting boundaries and keep each polygon within the branch’s actual serviceable area.

= Testing =

1. Create a test order and select SnappBox at checkout.
2. Confirm that the checkout map and delivery address are correct.
3. In **WooCommerce → Orders**, verify the selected branch and SnappBox shipping method.
4. Check the delivery status from the WordPress dashboard or the SnappBox mobile app.

== Source Code ==

Production assets may be minified for performance. Source files are included where available, including the branch-management code in `includes/branches/` and the map interfaces in `assets/js/` and `assets/css/`.

== External Services ==

The plugin loads the Mapbox RTL Text Plugin, Snapp Maps style, SnappBox configuration, and SnappBox API from their official endpoints. These services provide map rendering, right-to-left text support, remote configuration, branch data, pricing, orders, and delivery statuses.

The plugin may use Yandex tracking when enabled by the remote configuration. To disable it, set the top-level `yandex` value to `false` or `"off"`.

Service provider: https://snapp-box.com/

== Build Tools ==

The plugin uses standard web development practices and includes source files for human-readable review and WordPress.org compliance.
