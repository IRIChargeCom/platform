=== ArvanCloud CDN ===
Contributors: arvancloud, khorshidlab
Tags: CDN, arvancloud
Requires at least: 4.0
Tested up to: 6.8
Requires PHP: 7.2
Stable tag: 1.0.1
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

ArvanCloud CDN is a plugin for clear CDN cache and more...

== Description ==
ArvanCloud CDN service caches your website content. Using this plugin, you will be able to purge and update the cached version, either manually or automatically, so that your users visit the latest version of your website at any time.

== Installation ==
= Using The WordPress Dashboard =

1. Navigate to the Add New in the plugins dashboard
2. Search for ArvanCloud CDN
3. Click Install Now
4. Activate the plugin on the Plugin dashboard

= Uploading in WordPress Dashboard =

1. Navigate to the Add New in the plugins dashboard
2. Navigate to the Upload area
3. Select arvancloud-cdn.zip from your computer
4. Click Install Now
5. Activate the plugin in the Plugin dashboard

= Using FTP =

1. Download arvancloud-cdn.zip
2. Extract the arvancloud-cdn directory to your computer
3. Upload the arvancloud-cdn directory to the /wp-content/plugins/ directory
4. Activate the plugin in the Plugin dashboard

== Screenshots ==
1. CDN Options
2. Web Acceleration
3. DDoS Protection Settings
4. HTTPS Settings
5. Firewall
6. Caching Settings
7. CDN Reports
8. Status Analysis Reports
9. گزینه های CDN
10. شتاب‌دهی وب
11. جلوگیری از حملات DDoS
12. تنظیمات HTTPS
13. تنظیمات فایروال
14. تنظیمات Caching
15. تحلیل ترافیک
16. تحلیل وضعیت

== Changelog ==
= 1.0.1 – 2025-05-30
* Introduce new user interface
* Some minor improvements

= 0.9.18 - 2025-03-16 =
* fix: Reload DDoS settings page after changing mode

= 0.9.17 - 2025-02-19 =
* fix: Resolved isssues in DDoS settings
* Minor improvements to API Calls

= 0.9.12 - 2025-01-18 =
* fix: Resolved an issue with the check_dns_cdn_service_status function that caused incorrect status checks.

= 0.9.11 - 2024-03-04 =
* Minor improvements - Update assets 

= 0.9.10 - 2023-09-25 =
* Fix new API changes in DDoS and Firewall Settings

= 0.9.9 - 2023-09-05 =
* Fix Arvan API changes in domain info response

= 0.9.8 - 2023-08-01 =
* Revert some changes

= 0.9.6 - 2023-01-18 =
* Minor improvements - Update URLs

= 0.9.5 - 2023-01-10 =
* Minor improvements to API Calls

= 0.9.4 - 2022-09-22 =
* Added
 * Automatic add domain if it doesn't exist in ArvanCloud CDN 
 * Sync status of recommended rules for WordPress

* Fixed
 * Fix ArvanCloud panel link in dashboard for subdomains
 * Some fixes on API Token input

= 0.9.3 - 2022-08-30 =
* Added
 * Plugin Support for subdomains

* Fixed
 * DDoS Protection recaptcha for enterprise user

= 0.9.2 - 2022-07-25 =
* Added
 * Disable https options when https is off

* Fixed
 * Fix a bug in Firewall Settings
 * Convert reports size unit

= 0.9.1 - 2022-07-06 =
* Apply recommended CDN rules on activation
* Some UI improvements
* Some performance improvements 

= 0.9.0 - 2022-05-29 =
* Added
 * CDN Reports
 * DDoS Protection Settings
 * HTTPS Settings
 * HSTS Settings
 * Firewall Settings
 * Apply recommended CDN rules for WordPress 
 * Web Acceleration Settings
 * Status Analysis Reports
 * Cache Level Settings

* Fixed
  * Better validation of API Token
  * ArvanCloud Panel links

= 0.0.2 - 2022-02-17 =
* Update Text Domain for translation

= 0.0.1 - 2022-02-16 =
* Official Plugin Release