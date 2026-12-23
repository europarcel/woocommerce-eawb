<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Prices of the couriers for an order, and which one to propose
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Quotes Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Quotes {

    const CACHE_SECONDS = 300;

    /**
     * Offers for a draft, the proposed one marked
     *
     * @since    2.0.0
     * @param    array       $draft    Draft
     * @param    WC_Order    $order    Order
     * @param    bool        $fresh    Ask eAWB now instead of using prices read some minutes ago
     * @return   array|WP_Error    offers (cheapest first), recommended (offer key), missing_dropoff (couriers that need a drop-off locker)
     */
    public static function for_draft($draft, $order, $fresh = false) {
        foreach (array('shipping', 'billing') as $type) {
            $address_id = EuroParcelComWC_Account::address_id($type);
            if (is_wp_error($address_id)) {
                return $address_id;
            }
        }
        $body = EuroParcelComWC_Draft::payload($draft, $order);
        if (!$body['address_from']['address_id']) {
            return new WP_Error('europarcelcomwc_no_sender', __('Your eAWB account has no sender address. Add one on eawb.ro, then choose it in the eAWB settings.', 'europarcel-com'), array('status' => 422));
        }
        // The order number changes nothing in the price
        unset($body['extra']['internal_identifier']);
        $cache = 'europarcelcomwc_q_' . md5((string) wp_json_encode($body) . EuroParcelComWC_Settings::api_key());
        $rates = $fresh ? false : get_transient($cache);
        if (!is_array($rates)) {
            $response = EuroParcelComWC_Api::post('orders/prices', $body, 30);
            if (is_wp_error($response)) {
                return $response;
            }
            $rates = isset($response['data']) ? (array) $response['data'] : array();
            set_transient($cache, $rates, self::CACHE_SECONDS);
        }
        return self::arrange($rates, $draft);
    }

    /**
     * Keep the offers that fit the buyer's choice and mark the one to propose
     *
     * @since    2.0.0
     * @param    array    $rates    Rates from the API
     * @param    array    $draft    Draft
     * @return   array
     */
    private static function arrange($rates, $draft) {
        $to_locker = $draft['delivery']['type'] === 'locker';
        $locker_carrier = $to_locker && !empty($draft['delivery']['locker']['carrier_id']) ? $draft['delivery']['locker']['carrier_id'] : 0;
        $allowed = (array) EuroParcelComWC_Settings::get('carriers');
        $dropoffs = (array) EuroParcelComWC_Settings::get('dropoff_lockers');
        $offers = array();
        $missing_dropoff = array();
        foreach ($rates as $rate) {
            $service_id = isset($rate['service_id']) ? (int) $rate['service_id'] : 0;
            $carrier_id = isset($rate['carrier_id']) ? (int) $rate['carrier_id'] : 0;
            if ($service_id < 1 || $service_id > 4 || in_array($service_id, array(2, 4), true) !== $to_locker || ($locker_carrier && $carrier_id !== $locker_carrier) || ($allowed && !in_array($carrier_id, $allowed, true) && !$locker_carrier)) {
                continue;
            }
            $handover = $service_id >= 3 ? 'locker' : 'door';
            if ($handover === 'locker' && empty($dropoffs[$carrier_id]['id'])) {
                $missing_dropoff[$carrier_id] = self::carrier_name($carrier_id, $rate);
                continue;
            }
            $option = isset($rate['option_id']) ? sanitize_text_field((string) $rate['option_id']) : '';
            $offers[] = array(
                'key' => $carrier_id . '-' . $service_id . ($option !== '' ? '-' . $option : ''),
                'carrier_id' => $carrier_id,
                'carrier_name' => self::carrier_name($carrier_id, $rate),
                'service_id' => $service_id,
                'option_id' => $option,
                'option_name' => isset($rate['option_name']) ? sanitize_text_field((string) $rate['option_name']) : '',
                'handover' => $handover,
                'price' => round((float) $rate['price']['total'], 2),
                'pickup_date' => self::date(isset($rate['estimated_pickup_date']) ? $rate['estimated_pickup_date'] : ''),
                // Outside Romania the API fills in a date when the courier gives none, so it is not shown
                'delivery_date' => $draft['address']['country_code'] === 'RO' ? self::date(isset($rate['estimated_delivery_date']) ? $rate['estimated_delivery_date'] : '') : '',
                'needs_print' => !isset($rate['label_print_required']) || !empty($rate['label_print_required']),
                'needs_customs' => !empty($rate['customs']['declarable']),
                'needs_signature' => !empty($rate['customs']['invoice_signature']),
                'paper_invoice' => !empty($rate['customs']['paper_invoice']),
            );
        }
        usort($offers, function ($a, $b) {
            return $a['price'] <=> $b['price'];
        });
        return array(
            'offers' => $offers,
            'recommended' => self::recommended($offers, $draft['handover']),
            'missing_dropoff' => array_map(function ($id, $name) {
                return array('carrier_id' => $id, 'carrier_name' => $name);
            }, array_keys($missing_dropoff), array_values($missing_dropoff)),
        );
    }

    /**
     * The offer proposed: the preferred courier when it has one, else the cheapest, for the usual way of handing over
     *
     * @since    2.0.0
     * @param    array     $offers      Offers, cheapest first
     * @param    string    $handover    door or locker
     * @return   string    Offer key, empty without offers
     */
    public static function recommended($offers, $handover) {
        $usual = array_values(array_filter($offers, function ($offer) use ($handover) {
            return $offer['handover'] === $handover;
        }));
        // When no courier takes the parcel the usual way, the other way is better than nothing
        $usual = $usual ? $usual : $offers;
        $preferred = (int) EuroParcelComWC_Settings::get('preferred_carrier');
        foreach ($usual as $offer) {
            if ($preferred && $offer['carrier_id'] === $preferred) {
                return $offer['key'];
            }
        }
        return $usual ? $usual[0]['key'] : '';
    }

    /**
     * An offer by its key
     *
     * @since    2.0.0
     * @param    array     $quotes    Answer of for_draft()
     * @param    string    $key       Offer key
     * @return   array|null
     */
    public static function find($quotes, $key) {
        foreach ($quotes['offers'] as $offer) {
            if ($offer['key'] === $key) {
                return $offer;
            }
        }
        return null;
    }

    /**
     * Courier name as the shop knows it
     *
     * @since    2.0.0
     * @param    int      $carrier_id    Courier
     * @param    array    $rate          Rate from the API
     * @return   string
     */
    public static function carrier_name($carrier_id, $rate) {
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        return isset($carriers[$carrier_id]) ? $carriers[$carrier_id]['name'] : sanitize_text_field(isset($rate['carrier']) ? $rate['carrier'] : '');
    }

    /**
     * Date as Y-m-d; the API writes d-m-Y in Romania and Y-m-d abroad
     *
     * @since    2.0.0
     * @param    string    $date    Date from the API
     * @return   string    Empty when it is not a date
     */
    public static function date($date) {
        $date = (string) $date;
        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})/', $date, $match)) {
            return $match[3] . '-' . $match[2] . '-' . $match[1];
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date, $match) ? $match[0] : '';
    }
}
