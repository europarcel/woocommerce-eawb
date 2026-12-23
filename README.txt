=== eAWB for WooCommerce ===
Contributors: europarcelcom
Tags: shipping, courier, awb, locker, tracking
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPL-2.0+
License URI: http://www.gnu.org/licenses/gpl-2.0.txt

Ship with all the Romanian couriers from one eAWB account: prices, lockers, AWBs, labels and tracking inside WooCommerce.

== Description ==

eAWB helps Romanian online stores ship with all the major couriers from one account, at prices negotiated for all of them together.

You can keep working as before: orders reach your eAWB account and you make the AWBs there. Or you turn on AWBs in WooCommerce and do everything from your shop.

[Get started at eawb.ro](https://eawb.ro) | [Manage integration](https://eawb.ro/dashboard/integrations) | [Contact us](https://eawb.ro/contact)

**For your customers**

* Home delivery or locker pickup: easybox, FANbox and DPD Box, chosen from a map or from a list
* Fixed delivery prices, free delivery from an amount, or the eAWB price for each address
* The tracking number and a link in an e-mail of your shop, in the customer's account and on the order page
* Works with the checkout block and with the classic checkout

**For you, in WooCommerce**

* Make an AWB with one button in the order: the courier, the price and the delivery day are proposed, you can change anything
* Many orders at once: correct what is missing, see the total, make the AWBs, print all the labels in one PDF
* Cancel an AWB, add another parcel, link an AWB made in eawb.ro
* The status of the parcel is always on the order, and it can change the status of the order when you want that
* Payment at delivery, insurance, opening of the parcel, several parcels, drop-off at a locker
* Shipping abroad, with the customs details where they are needed, and orders in other currencies than leu
* Uses the emails, permissions, order storage (HPOS) and background actions of WooCommerce

**Couriers**

FAN Courier, SameDay, Cargus, DPD, GLS, Dragon Star, FedEx, Bookurier, and the locker networks easybox, FANbox and DPD Box.

**For developers**

* Actions: `europarcelcomwc_shipment_created`, `europarcelcomwc_shipment_updated`, `europarcelcomwc_shipment_cancelled`
* Filters: `europarcelcomwc_payload`, `europarcelcomwc_parcel`, `europarcelcomwc_live_price`, `europarcelcomwc_exchange_rate`, `europarcelcomwc_customer_parcels`
* Templates that a theme can override: `checkout/europarcel-locker.php` and the tracking templates

== External services ==

The plugin needs an eAWB account and uses these services:

**eAWB (api.europarcel.com)**, by EuroParcel. It gives the prices, the lockers, the AWBs, the labels and the tracking.

* When you save the API key and when you open the eAWB screens: the API key, to read your account, addresses and balance.
* When you see prices or make an AWB for an order: the name, phone, e-mail and address of the recipient, what the parcel contains, its weight and size, the amount paid at delivery.
* At checkout, only if you chose the eAWB price in a shipping zone: the country, county, town and postal code typed by the customer and the weight and value of the cart, without the customer's name, phone or e-mail.
* The list of lockers of a county, without data about the customer.

**eAWB map (maps.europarcel.com)**, by EuroParcel. It is loaded in the browser of the customer only when they open the locker choice at checkout, with the county and the town typed by them. The link "See on map" of an order opens it in a new tab.

[Terms of eAWB](https://www.eawb.ro/termeni-conditii-eawb) | [Privacy policy of eAWB](https://www.eawb.ro/politica-confidentialitate)

**National Bank of Romania (curs.bnr.ro)**. Once a day the public exchange rates are read, only for shops with other currencies than leu. Nothing is sent. [Terms of the BNR site](https://www.bnr.ro/2281-termeni-si-conditii)

== Installation ==

1. Go to Plugins > Add New in your WordPress admin, search for "eAWB", install and activate it.
2. Go to WooCommerce > Settings > Shipping > eAWB and paste the API key from [eawb.ro/dashboard/integrations](https://eawb.ro/dashboard/integrations).
3. Add eAWB to your shipping zones, choose the couriers and the delivery prices.
4. Choose where you make the AWBs: in eawb.ro or in WooCommerce too.

== Frequently Asked Questions ==

= Do I need an eAWB account? =

Yes. [Create a free account at eawb.ro](https://eawb.ro/inregistrare) and get your API key from the [integrations page](https://eawb.ro/dashboard/integrations). The AWBs are paid from your eAWB account, exactly as on eawb.ro.

= I make the AWBs in eawb.ro. What changes after the update? =

Nothing. Your delivery prices, names and lockers stay as they are and AWBs are made in eawb.ro until you turn on AWBs in WooCommerce.

= Who can make AWBs? =

The people who can edit orders in WooCommerce: administrators and shop managers.

= Can I be charged twice for an order? =

The plugin never sends the same request again without checking first with eAWB what happened to it. If the answer was lost on the way, the order says that it is being checked.

= Does it work with the checkout block and HPOS? =

Yes, with the Cart and Checkout blocks, with the classic checkout and with High-Performance Order Storage.

= What stays after I delete the plugin? =

The API key is always deleted. Prices, settings and the list of AWBs are deleted only if you ask for it in the eAWB settings. The AWBs stay in your eAWB account.

= Need help? =

[Contact our support team](https://eawb.ro/contact), we are happy to help.

== Screenshots ==

1. The AWB of an order, made with one button
2. Many orders at once, with the total and what must be corrected
3. The eAWB settings
4. The locker choice at checkout
5. The tracking in the customer's account

== Changelog ==

= 2.0.0 =
* New: make, cancel, print and follow AWBs in WooCommerce, for one order or for many at once. Shops that make them in eawb.ro keep working the same
* New: tracking for customers in the shop's e-mails, in their account and on the order page
* New: the eAWB price at checkout, as an alternative to fixed prices
* New: orders from abroad, with customs details, and orders in other currencies
* New: lockers can also be chosen from a list that can be searched, and the keyboard and screen readers can use it
* New: when the address moves to another county, the customer is asked if the chosen locker stays
* Changed: a coupon with free delivery keeps both home delivery and locker delivery, at 0
* Changed: customers from other countries no longer see locker delivery, lockers are only in Romania
* Changed: a delivery price of 0 is kept as 0
* Fixed: the shipping zone page no longer waits for eAWB
* Privacy: export and erase of the saved locker, text for the privacy policy, the API key is removed when the plugin is deleted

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

= 2.0.0 =
AWBs, labels and tracking in WooCommerce. Your delivery prices and settings are kept, and AWBs are still made in eawb.ro until you choose otherwise.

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
