# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What This Is

eAWB for WooCommerce — a WordPress/WooCommerce plugin for the couriers of an eAWB account (EuroParcel API, `https://api.europarcel.com/api/public/`). Live on WordPress.org as `europarcel-com`.

It works in two ways, chosen by the shop in WooCommerce > Settings > Shipping > eAWB:

- **`simple`** (every shop that upgrades starts here): delivery prices and lockers at checkout, the AWBs are made on eawb.ro.
- **`full`**: also makes, prints, follows and cancels AWBs in WooCommerce, and shows the tracking to the customer.

## Requirements

- PHP 7.4+, WordPress 6.5+, WooCommerce 5.0+ (Classic and Block checkout, HPOS and legacy orders)
- Text domain: `europarcel-com`; English source strings, Romanian translation in `languages/`
- No composer or npm dependencies, no build step: the admin screens use `wp.element` and `wp.components` directly

There are no test suites, linters, or CI pipelines configured. Run [Plugin Check](https://wordpress.org/plugins/plugin-check/) before a release: it must report no errors.

## Architecture

Classes are `EuroParcelComWC_*` in `includes/class-europarcel-*.php`; `class-europarcel-main.php` loads them and registers the hooks.

| Area | Classes |
| --- | --- |
| API | `Api` (HTTP client, `X-API-Key`), `Api_Errors` (answers in the shop owner's words), `Account` (profile, wallet, addresses, cached) |
| Shop pages | `Buyer` (delivery on the product page, in the cart and at checkout), `Estimate` (the days that the customer reads, the same ones everywhere) |
| Checkout | `Shipping` (`WC_Shipping_Method`, prices for each zone), `Live_Price`, `Lockers`, `Checkout` (classic), `Blocks`, `Order_Locker` |
| AWB of an order | `Draft` (what the AWB needs and what is missing) → `Quotes` (prices) → `Awb` (make, cancel, print, link) → `Shipments` (own table, one row for each AWB, no personal data) |
| Many orders | `Queue` (Action Scheduler; also the automatic AWB) |
| Tracking | `Tracking` (every sync asks eAWB for the live AWBs), `Status` (eAWB statuses → steps), `Parcel` (what the customer reads about a parcel), `Customer_Tracking`, `Tracking_Page`, `emails/`, `Fulfillments` |
| Admin | `Admin` (order box, list column, page, settings tab), `Rest` (`europarcel-com/v1`), `Views` (shape of the answers), `Access` (who can spend), `Desk` (what the page shows first), `Money` (cash on delivery and costs), `Sheets` (handover and pick lists, CSV) |
| Other | `Settings`, `Currency` (BNR rate), `Product_Customs`, `Privacy`, `uninstall.php` |

The page WooCommerce > eAWB shipping has the tabs Today, To ship, Shipments, Money and Settings. Its scripts: `europarcel-app.js` holds the shared parts, `-app-art.js` the drawings, `-app-order.js` the AWB of an order (also in the order page), `-app-shipments.js` the shipments and the money, `-app-page.js` the tabs and `-app-settings.js` the settings (also in WooCommerce > Settings). They look like the eAWB brand book (Outfit, `europarcel-app.css`, everything under `.eawb`); orange is only for the brand, the active tab and the button that spends money. Checkout scripts: `europarcel-lockers.js` is the locker window, used by `europarcel-checkout.js` (classic) and `europarcel-checkout-blocks.js`.

## Rules that must hold

- **An AWB costs money.** It is made only with the price that was shown on the button, read again at that moment, and not for a cancelled, refunded or failed order. A request that may have worked is never sent again before eAWB was asked what happened to it (`Awb`: lock, attempt kept on the order, `orders/by-store`). An unclear answer (timeout, 5xx, lost connection) is not a failure.
- **Frozen for the shops that upgrade, and read by the EuroParcel backend from the orders:** method id `europarcelcom_wc_shipping`; rate ids `…:{instance}_fixed_h2h`, `_free_h2h`, `_fixed_locker`, `_free_locker`; `woocommerce_europarcelcom_wc_shipping_{instance}_settings` and its keys; line meta `service_id`, `carrier_id`, `is_locker`, `fixed_location_id`, `_europarcel_locker_*`; user meta `europarcelcom_wc_carrier_lockers`; session `locker_info`.
- The customer gets one e-mail when the parcel leaves: from eAWB or from the shop, never both (`skip_recipient_email`).
- WordPress.org and WooCommerce rules: no redirects or tours, no ads, no iframes in wp-admin, at most one notice that can be dismissed, nothing of the look of eAWB outside its own screens.
- All PHP files guard with `defined('ABSPATH')`; SQL goes through `$wpdb->prepare()` with `%i` for the table.
- After changing a string: update the `.pot`, the `ro_RO` `.po`/`.mo` and the script `.json` files (`wp i18n make-pot`, `make-mo`, `make-json`).
