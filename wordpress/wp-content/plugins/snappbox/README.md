# SnappBox for WooCommerce

> Manage WooCommerce deliveries with SnappBox directly from your WordPress dashboard.

![SnappBox](assets/banner-1544x500.jpg)

## Overview

SnappBox connects WooCommerce to the SnappBox delivery platform. It adds delivery pricing, branch management, order creation, status tracking, checkout maps, and wallet-based payment to your store.

### Highlights

- WooCommerce shipping-method integration
- Multiple store branches with independent addresses and contact details
- Map-based service areas using delivery polygons
- Automatic branch suggestions based on the customer’s delivery location
- Cash on delivery, flat-rate, free-shipping, and SnappBox wallet options
- Delivery status visibility in the WordPress dashboard
- RTL map support for Persian-language stores

## Requirements

| Requirement | Version |
| --- | --- |
| WordPress | 5.6 or newer |
| WooCommerce | Installed and activated |
| PHP | 7.4 or newer |

## Installation

1. Download the plugin from [snapp-box.com/wordpress-plugin](https://snapp-box.com/wordpress-plugin).
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Select the downloaded ZIP file, install it, and click **Activate Plugin**.
4. Open **WooCommerce → SnappBox Quick Setup**.
5. Get your token from snapp-box.com/connect.
6. Paste the token into the activation wizard and continue through the setup steps.
7. Save the settings and configure SnappBox in your WooCommerce shipping zones.

> WooCommerce must be installed and active before SnappBox is activated.

## Basic configuration

After activation:

1. Add your store name, phone number, address, and map location.
2. Enable the SnappBox shipping method.
3. Configure supported cities and regions.
4. Choose the payment options you want to offer:
   - **Cash on delivery**
   - **Flat rate** in Rials
   - **Free shipping** above a minimum order value
   - **SnappBox wallet** for eligible organizational accounts
5. Go to **WooCommerce → Settings → Shipping → Shipping Zones**.
6. Add **SnappBox** to the appropriate shipping zone and save.

## Multi-branch delivery

SnappBox supports multiple store branches, allowing each branch to have its own:

- Name and contact person
- Phone number and address
- Latitude and longitude
- Block and unit information
- Delivery coverage area
- Active/default status

### Add or edit a branch

1. Open **SnappBox → Branches** in the WordPress dashboard.
2. Click **Add branch**, or click **Edit Branch** for an existing branch.
3. Enter the branch information and move the map pin to the exact store location.
4. Draw the branch’s delivery area on the map.
5. Mark one branch as **Default** when it should be used as the main store address.
6. Save the branch.

The first branch is automatically set as the default when no other branches exist. A branch can be edited or removed from the same management screen.

## Delivery polygons

A polygon defines the geographic area served by a branch. During checkout and order management, SnappBox checks the customer’s latitude and longitude against each branch polygon and can suggest the closest matching branch.

### Draw a polygon

1. Open the branch form and locate the map.
2. Click **Start Drawing Area**.
3. Add at least three points around the branch’s service area.
4. Close the shape and review the boundary.
5. Save the branch.

Polygon coordinates are stored as longitude/latitude pairs and sent to the SnappBox API as WKT:

```text
POLYGON ((51.3174 35.6656, 51.3300 35.6656, 51.3300 35.6800, 51.3174 35.6656))
```

The first and last points should close the shape. Keep the polygon within the actual serviceable area and avoid self-intersecting boundaries.

## Testing a delivery

1. Create a test order.
2. Select SnappBox at checkout.
3. Confirm that the checkout map and delivery address are correct.
4. In **WooCommerce → Orders**, verify the selected branch and SnappBox shipping method.
5. Check the delivery status from the WordPress dashboard or the SnappBox mobile app.

## Source code

Production assets may be minified for performance. Source files are included in the plugin where available, including:

- `assets/js/map/mapbox-gl-rtl-text.source.js`
- Branch management code in `includes/branches/`
- Branch and map interfaces in `assets/js/` and `assets/css/`

## External services

The plugin loads the following services from their official endpoints:

| Service | Purpose |
| --- | --- |
| Mapbox RTL Text Plugin | Right-to-left text support for the map |
| Snapp Maps style | Map tiles and visual styling |
| SnappBox configuration | Remote plugin configuration and wallet requirements |
| SnappBox API | Branches, pricing, orders, and delivery statuses |

The plugin may use Yandex tracking when enabled by the remote configuration. To disable it, set the top-level `yandex` value in the configuration to `false` or `"off"`.

Service provider: [SnappBox](https://snapp-box.com/)

## License

GPLv2 or later. See [LICENSE](https://www.gnu.org/licenses/gpl-2.0.html).

