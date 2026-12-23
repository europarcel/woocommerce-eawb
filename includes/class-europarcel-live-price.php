<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * eAWB price at checkout
 *
 * Only for shops that chose it in a shipping zone. The price is the one the shop
 * would pay for this address and these products, plus what the owner adds to it.
 * The customer never waits more than a few seconds: without an answer the fixed
 * price of the zone is used.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Live_Price {

    /** Seconds for all the requests of one price */
    const SECONDS = 3;

    /** After an eAWB that did not answer, the next customers do not wait for it */
    const PAUSE = 'europarcelcomwc_live_pause';
    const PAUSE_SECONDS = 60;

    /**
     * Price of a delivery option, without the tax WooCommerce adds
     *
     * @since    2.0.0
     * @param    WC_Shipping_Method    $method     Method of the zone
     * @param    array                 $package    Package
     * @param    array                 $meta       Rate meta: service_id, carrier_id
     * @return   float|null    Null when the fixed price must be used
     */
    public static function get($method, $package, $meta) {
        $ron = get_transient(self::PAUSE) ? null : self::cost($method->instance_id, $package, $meta);
        $price = $ron === null ? null : EuroParcelComWC_Currency::from_ron($ron, get_option('woocommerce_currency'));
        if ($price === null) {
            return null;
        }
        $price = $price * (1 + (float) $method->get_option('live_percent') / 100) + (float) $method->get_option('live_amount');
        $round = $method->get_option('live_round');
        if ($round === '1') {
            $price = ceil(round($price, 2));
        } elseif ($round === '99') {
            $price = ceil(round($price, 2) + 0.01) - 0.01;
        }
        $price = max(0.0, $price);
        // The eAWB price has the tax in it and WooCommerce adds it again
        if ($method->is_taxable()) {
            $price -= array_sum(WC_Tax::calc_inclusive_tax($price, WC_Tax::get_shipping_tax_rates()));
        }
        /**
         * Filters the eAWB price shown at checkout, without tax.
         *
         * @since 2.0.0
         * @param float|null $price   Price in the currency of the shop; null uses the fixed price of the zone.
         * @param array      $package Package.
         * @param array      $meta    Rate meta: service_id (1 home, 2 locker), carrier_id of the chosen locker.
         */
        $price = apply_filters('europarcelcomwc_live_price', $price, $package, $meta);
        return $price === null ? null : (float) $price;
    }

    /**
     * What the shop would pay eAWB, in lei with tax
     *
     * @since    2.0.0
     * @param    int      $instance_id    Shipping zone method
     * @param    array    $package        Package
     * @param    array    $meta           Rate meta
     * @return   float|null
     */
    private static function cost($instance_id, $package, $meta) {
        $to = $package['destination'];
        // Without the town there is no price, and abroad most couriers ask for the postal code too
        if (trim((string) $to['city']) === '' || ($to['country'] === 'RO' ? $to['state'] === '' : trim((string) $to['postcode']) === '')) {
            return null;
        }
        $order = self::order($package);
        $quotes = EuroParcelComWC_Api::within(self::SECONDS, function () use ($order, $package, $meta) {
            return EuroParcelComWC_Quotes::for_draft(self::draft($order, $package, $meta), $order);
        });
        if (is_wp_error($quotes)) {
            if (in_array($quotes->get_error_code(), array(EuroParcelComWC_Api::NO_ANSWER, 'europarcelcomwc_unreachable'), true)) {
                set_transient(self::PAUSE, 1, self::PAUSE_SECONDS);
            }
            return null;
        }
        $wanted = (int) $meta['service_id'] === 2 ? EuroParcelComWC_Lockers::networks($instance_id) : EuroParcelComWC_Lockers::home_carriers($instance_id);
        $offers = array_values(array_filter($quotes['offers'], function ($offer) use ($wanted) {
            return in_array($offer['carrier_id'], $wanted, true);
        }));
        // The couriers of the zone are the ones from Romania, others may carry the parcel abroad
        if (!$offers && $to['country'] !== 'RO') {
            $offers = $quotes['offers'];
        }
        $offer = $offers ? EuroParcelComWC_Quotes::find(array('offers' => $offers), EuroParcelComWC_Quotes::recommended($offers, EuroParcelComWC_Settings::get('handover'))) : null;
        return $offer ? $offer['price'] : null;
    }

    /**
     * The package as an order that is never saved, so its price is asked for like the one of a real order
     *
     * @since    2.0.0
     * @param    array    $package    Package
     * @return   WC_Order
     */
    private static function order($package) {
        $to = $package['destination'];
        $order = new WC_Order();
        $order->set_currency(get_woocommerce_currency());
        $order->set_shipping_country($to['country']);
        $order->set_shipping_state($to['state']);
        $order->set_shipping_city($to['city']);
        $order->set_shipping_postcode($to['postcode']);
        // The price does not depend on these, and the customer may not have typed them yet
        $order->set_shipping_first_name('Client');
        $order->set_shipping_last_name('WooCommerce');
        $order->set_shipping_address_1('Strada Principala 1');
        $order->set_billing_phone($to['country'] === 'RO' ? '0700000000' : '+40700000000');
        foreach ($package['contents'] as $line) {
            $item = new WC_Order_Item_Product();
            $item->set_product($line['data']);
            $item->set_quantity($line['quantity']);
            $item->set_subtotal($line['line_subtotal']);
            $item->set_total($line['line_total']);
            $order->add_item($item);
        }
        return $order;
    }

    /**
     * What is asked for: the parcel of these products, to the address or to the locker
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order made from the package
     * @param    array       $package    Package
     * @param    array       $meta       Rate meta
     * @return   array
     */
    private static function draft($order, $package, $meta) {
        $draft = EuroParcelComWC_Draft::for_order($order);
        $to_locker = (int) $meta['service_id'] === 2;
        $draft['delivery'] = array('type' => $to_locker ? 'locker' : 'door', 'locker' => $to_locker && !empty($meta['fixed_location_id']) ? array('id' => absint($meta['fixed_location_id']), 'carrier_id' => absint($meta['carrier_id'])) : null);
        if ($draft['address']['county_code'] === 'B' && $draft['address']['country_code'] === 'RO' && $draft['address']['locality_name'] === '') {
            // All the sectors cost the same
            $draft['address']['locality_name'] = 'Sector 1';
        }
        $total = 0.0;
        foreach ($package['contents'] as $line) {
            $total += (float) $line['line_total'] + (float) $line['line_tax'];
        }
        $total = (float) EuroParcelComWC_Currency::to_ron($total, $order->get_currency());
        $draft['content'] = 'Produse';
        $draft['cod_amount'] = self::is_cod() && $draft['address']['country_code'] === 'RO' ? $total : 0.0;
        $draft['insurance_amount'] = EuroParcelComWC_Settings::get('insurance') === 'order' ? $total : 0.0;
        return $draft;
    }

    /**
     * Whether the customer chose to pay at delivery, which the couriers charge for
     *
     * @since    2.0.0
     * @return   bool
     */
    private static function is_cod() {
        return WC()->session && in_array(WC()->session->get('chosen_payment_method'), (array) EuroParcelComWC_Settings::get('cod_gateways'), true);
    }

    /**
     * Ask for the rates again when the customer changes between payment at delivery and the others
     *
     * @since    2.0.0
     * @param    array    $packages    Packages of the cart
     * @return   array
     */
    public static function mark_packages($packages) {
        if (self::is_cod() && EuroParcelComWC_Lockers::has_live_price()) {
            foreach ($packages as $key => $package) {
                $packages[$key]['europarcel_cod'] = true;
            }
        }
        return $packages;
    }
}
