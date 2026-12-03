=== eAWB for WooCommerce ===
Contributors: europarcelcom
Tags: woocommerce, shipping, europarcel, courier, romania
Requires at least: 6.5
Tested up to: 7.1.5
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPL-2.0+
License URI: http://www.gnu.org/licenses/gpl-2.0.txt

Save up to 50% on shipping costs with eAWB. Access negotiated rates from top Romanian couriers directly in your WooCommerce store.

== Description ==

eAWB helps Romanian online stores ship smarter. We negotiate bulk rates with all major couriers so you can offer competitive shipping without the hassle of managing multiple contracts.

[Get started at eawb.ro](https://eawb.ro) | [Manage integration](https://eawb.ro/dashboard/integrations) | [Contact us](https://eawb.ro/contact)

**Why eAWB?**

* **Save up to 50%** on shipping with pre-negotiated courier rates
* **One integration, all couriers** – FAN Courier, DPD, Cargus, GLS, SameDay, FedEx and more
* **Locker delivery** – Let customers pick up from EasyBox, FanBox or DPD lockers
* **Daily reimbursements** – Get your cash-on-delivery payments faster
* **98%+ on-time delivery** – Trusted by 9,000+ Romanian businesses

**Supported Couriers:**

* FAN Courier
* DPD
* Cargus
* GLS
* SameDay
* SameDay EasyBox
* FedEx
* Dragon Star
* FanBox
* DPD Box

== Installation ==

1. Go to Plugins > Add New in your WordPress admin.
2. Search for "eAWB".
3. Click "Install Now" and then "Activate".
4. Go to WooCommerce > Settings > Shipping and add eAWB to your shipping zones.
5. Enter your eAWB API credentials from [eawb.ro/dashboard/integrations](https://eawb.ro/dashboard/integrations).

== Frequently Asked Questions ==

= Do I need an eAWB account? =

Yes, you need an active eAWB account. [Create a free account at eawb.ro](https://eawb.ro/inregistrare) and get your API credentials from the [integrations dashboard](https://eawb.ro/dashboard/integrations).

= Does this plugin work with WooCommerce Blocks checkout? =

Yes, the plugin supports both Classic and Block-based WooCommerce checkout.

= Can customers select locker delivery? =

Yes, customers can select delivery to lockers using our interactive map interface.

= Is this plugin HPOS compatible? =

Yes, the plugin is fully compatible with WooCommerce High-Performance Order Storage.

= Need help? =

[Contact our support team](https://eawb.ro/contact) – we're happy to help!

== Screenshots ==

1. Plugin configuration settings in eAWB
2. Shipping method setup in eAWB
3. Shipping method setup in WooCommerce
4. Interactive locker map interface

== Changelog ==

= 1.5.0 =
* Renamed to eAWB for WooCommerce, with the new eAWB logo
* The chosen locker is shown with its network logo (easybox, FANbox, DPD) at checkout, in the cart, on the order received page, in My Account and in the order emails
* Security: locker map messages are accepted only from maps.europarcel.com, locker details are rendered as text, and the locker AJAX accepts only the couriers the shipping method offers
* Fixed: guest customers' chosen locker is kept after the checkout refreshes
* Fixed: a locker chosen for another shipping zone is no longer applied to the current one
* Declared compatible with the WooCommerce Cart and Checkout blocks
* Order emails show the locker network logo as PNG (Outlook does not display WebP)
* Tested with WordPress 7.1.5 and WooCommerce 11.3.1

= 1.1.1 =
* Added eAWB details inline under the shipping line item on the admin order edit screen for locker orders: carrier name, locker name & ID, full address, and a "See on map" button that opens maps.europarcel.com centered on the locker
* Locker name and address are now persisted on the order's shipping line item at checkout so they remain visible after the session expires

= 1.1.0 =
* Added Tax Status setting for shipping rates (Taxable / Not taxable) with backward-compatible default

= 1.0.9 =
* Added mandatory locker selection validation at checkout for both Classic and Blocks checkout
* Customers must now select a delivery locker before placing an order when locker shipping is chosen

= 1.0.8 =
* Fixed: Price fields now accept decimal values (e.g., 15.99) instead of integers only

= 1.0.7 =
* Performance fix: Eliminated unnecessary API requests on cart and checkout pages

= 1.0.6 =
* Fixed locker selection bug where wrong locker was saved to order meta
* Fixed race condition between session update and checkout refresh

= 1.0.5 =
* Improved checkout integration for both Classic and Blocks checkout
* Enhanced locker selection modal interface
* Code refactoring and documentation improvements

= 1.0.4 =
* Added Dragon star courier support
* Added FedEx courier support
* Updated translation files (.pot, .po, .mo)
* Code cleanup and optimization

= 1.0.3 =
* Initial release
* Multiple courier integration
* Locker delivery support
* WooCommerce Blocks compatibility
* HPOS compatibility

== Upgrade Notice ==

= 1.5.0 =
eAWB rebranding, locker network logo for customers (cart, checkout, order page, emails) and security fixes. Existing settings and orders are kept. Requires WordPress 6.5 or newer.

= 1.1.1 =
Admin order view now shows the chosen carrier, delivery type, and locker details for eAWB shipping.

= 1.1.0 =
New setting to control whether shipping costs are taxable or tax-exempt.

= 1.0.9 =
Locker selection is now mandatory at checkout when a locker shipping method is chosen.

= 1.0.8 =
Bug fix: Price fields now accept decimal values.

= 1.0.7 =
Performance fix: Eliminated unnecessary API requests on cart and checkout pages.

= 1.0.6 =
Fixed locker selection bug where wrong locker was saved to order meta.

= 1.0.5 =
Improved checkout integration and locker selection modal.

= 1.0.4 =
Added support for Dragon star and FedEx couriers. Updated translations.

= 1.0.1 =
Initial release of EuroParcel Integration for WooCommerce plugin.
