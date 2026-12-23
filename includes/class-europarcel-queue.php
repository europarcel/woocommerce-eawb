<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * AWBs made without somebody waiting for each one: many orders at once, and orders that reach a status
 *
 * The screen makes the AWBs one after another while it is open. Each order also has a scheduled
 * action behind it, which finishes the work if the page is closed.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Queue Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Queue {

    /** Order meta: state (waiting or failed), offer, price, message, user_id */
    const META = '_europarcelcomwc_queue';
    const RUN_HOOK = 'europarcelcomwc_run_queued';
    const AUTO_HOOK = 'europarcelcomwc_auto_create';

    /** How long the open page has before the scheduled action takes over */
    const GRACE_SECONDS = 120;

    /** Answers after which the order has an AWB, or may have one */
    const NOT_FAILED = array('europarcelcomwc_has_awb', 'europarcelcomwc_adopted', 'europarcelcomwc_checking', 'europarcelcomwc_busy');

    /** eAWB takes a limited number of requests in a minute */
    const TOO_MANY = 'europarcelcomwc_http_429';

    /**
     * Put an order in line
     *
     * @since    2.0.0
     * @param    WC_Order      $order    Order
     * @param    string        $offer    Offer key, empty for the proposed one
     * @param    float|null    $price    Price the user saw
     * @param    int           $place    Place in line, later orders wait longer
     */
    public static function add($order, $offer, $price, $place) {
        $order->update_meta_data(self::META, array('state' => 'waiting', 'offer' => $offer, 'price' => $price, 'message' => '', 'user_id' => get_current_user_id()));
        $order->save_meta_data();
        as_unschedule_action(self::RUN_HOOK, array($order->get_id()), 'europarcel-com');
        as_schedule_single_action(time() + self::GRACE_SECONDS + 5 * $place, self::RUN_HOOK, array($order->get_id()), 'europarcel-com');
    }

    /**
     * Make the AWB of an order in line
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   array|WP_Error|null    The shipment; null when the order is not in line any more
     */
    public static function run($order_id) {
        $order_id = (int) $order_id;
        $order = wc_get_order($order_id);
        $queued = $order ? self::state($order) : null;
        if (!$queued || $queued['state'] !== 'waiting') {
            return null;
        }
        if ($order->has_status(array('cancelled', 'refunded', 'failed', 'trash'))) {
            $result = new WP_Error('europarcelcomwc_order_closed', __('The order was cancelled meanwhile, so its AWB was not made.', 'europarcel-com'), array('status' => 409));
            self::fail($order, $result->get_error_message());
            return $result;
        }
        $result = EuroParcelComWC_Awb::create($order, array('offer' => $queued['offer'], 'expected_price' => $queued['price'], 'user_id' => $queued['user_id']));
        // Somebody else is making this AWB right now: they write the result
        if (is_wp_error($result) && $result->get_error_code() === 'europarcelcomwc_busy') {
            return $result;
        }
        // Many orders at once: this one keeps its place and is tried again
        if (is_wp_error($result) && $result->get_error_code() === self::TOO_MANY) {
            as_unschedule_action(self::RUN_HOOK, array($order_id), 'europarcel-com');
            as_schedule_single_action(time() + self::GRACE_SECONDS, self::RUN_HOOK, array($order_id), 'europarcel-com');
            return $result;
        }
        $order = wc_get_order($order_id);
        if (is_wp_error($result) && !in_array($result->get_error_code(), self::NOT_FAILED, true)) {
            self::fail($order, $result->get_error_message());
        } else {
            self::clear($order);
        }
        return $result;
    }

    /**
     * Take an order out of the line
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    public static function clear($order) {
        $order->delete_meta_data(self::META);
        $order->save_meta_data();
        as_unschedule_action(self::RUN_HOOK, array($order->get_id()), 'europarcel-com');
    }

    /**
     * Remember why an AWB was not made
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    string      $message    Reason
     */
    public static function fail($order, $message) {
        $order->update_meta_data(self::META, array('state' => 'failed', 'offer' => '', 'price' => null, 'message' => $message, 'user_id' => 0));
        $order->save_meta_data();
        as_unschedule_action(self::RUN_HOOK, array($order->get_id()), 'europarcel-com');
    }

    /**
     * Where an order is in line
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array|null
     */
    public static function state($order) {
        $queued = $order->get_meta(self::META);
        return is_array($queued) && isset($queued['state']) ? array_merge(array('offer' => '', 'price' => null, 'message' => '', 'user_id' => 0), $queued) : null;
    }

    /**
     * An order reached a status: plan its AWB when the owner turned this on
     *
     * @since    2.0.0
     * @param    int       $order_id    Order id
     * @param    string    $from        Old status
     * @param    string    $to          New status
     */
    public static function on_status($order_id, $from, $to) {
        if (!EuroParcelComWC_Settings::is_full() || !EuroParcelComWC_Settings::get('auto_create') || !in_array($to, (array) EuroParcelComWC_Settings::get('ready_statuses'), true)) {
            return;
        }
        // A little later, after the other plugins that change the order at the same moment
        if (!as_has_scheduled_action(self::AUTO_HOOK, array((int) $order_id), 'europarcel-com')) {
            as_schedule_single_action(time() + 60, self::AUTO_HOOK, array((int) $order_id), 'europarcel-com');
        }
    }

    /**
     * Make the AWB of an order by itself, within the limits set by the owner
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     */
    public static function auto_create($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || !EuroParcelComWC_Settings::get('auto_create') || !$order->has_status((array) EuroParcelComWC_Settings::get('ready_statuses')) || !EuroParcelComWC_Draft::needs_shipping($order) || EuroParcelComWC_Awb::attempt($order) || EuroParcelComWC_Shipments::for_order($order_id)) {
            return;
        }
        if (EuroParcelComWC_Settings::get('auto_skip_cod') && EuroParcelComWC_Draft::is_cod($order)) {
            return;
        }
        $result = self::auto_result($order);
        if (is_wp_error($result) && $result->get_error_code() === self::TOO_MANY) {
            as_schedule_single_action(time() + self::GRACE_SECONDS, self::AUTO_HOOK, array((int) $order_id), 'europarcel-com');
            return;
        }
        if (is_wp_error($result) && !in_array($result->get_error_code(), self::NOT_FAILED, true)) {
            self::fail($order, $result->get_error_message());
            /* translators: %s: reason */
            $order->add_order_note(sprintf(__('eAWB: the AWB was not made by itself. %s', 'europarcel-com'), $result->get_error_message()));
        }
    }

    /**
     * Try the proposed offer when it is under the limit
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array|WP_Error
     */
    private static function auto_result($order) {
        $draft = EuroParcelComWC_Draft::for_order($order);
        $errors = EuroParcelComWC_Draft::errors($draft);
        if ($errors) {
            return new WP_Error('europarcelcomwc_needs_fix', implode(' ', wp_list_pluck($errors, 'message')));
        }
        $quotes = EuroParcelComWC_Quotes::for_draft($draft, $order);
        if (is_wp_error($quotes)) {
            return $quotes;
        }
        $offer = EuroParcelComWC_Quotes::find($quotes, $quotes['recommended']);
        $limit = (float) EuroParcelComWC_Settings::get('auto_max_price');
        if ($offer && $limit > 0 && $offer['price'] > $limit) {
            /* translators: 1: price, 2: limit */
            return new WP_Error('europarcelcomwc_over_limit', sprintf(__('The price is %1$s, over your limit of %2$s.', 'europarcel-com'), EuroParcelComWC_Awb::ron($offer['price']), EuroParcelComWC_Awb::ron($limit)));
        }
        return EuroParcelComWC_Awb::create($order, array('offer' => $offer ? $offer['key'] : '', 'expected_price' => $offer ? $offer['price'] : null));
    }
}
