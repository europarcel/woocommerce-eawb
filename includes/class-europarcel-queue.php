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

    /** How many times an order is tried again by itself after eAWB did not answer */
    const TRIES = 5;

    /** Option: what was planned when the plugin was turned off */
    const PAUSED_OPTION = 'europarcelcomwc_paused';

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
        $result = EuroParcelComWC_Awb::create($order, array('offer' => $queued['offer'], 'expected_price' => $queued['price'], 'user_id' => $queued['user_id'], 'queued' => true));
        // Somebody else is making this AWB right now: when they do, the order leaves the line, and when they do not, it is tried here
        $is_busy = is_wp_error($result) && $result->get_error_code() === 'europarcelcomwc_busy';
        // Many orders at once, or eAWB does not answer for a while: this one keeps its place and is tried again
        if ($is_busy || self::try_again($result, $order_id)) {
            as_unschedule_action(self::RUN_HOOK, array($order_id), 'europarcel-com');
            as_schedule_single_action(time() + self::GRACE_SECONDS, self::RUN_HOOK, array($order_id), 'europarcel-com');
            return $result;
        }
        $order = wc_get_order($order_id);
        if ($order && is_wp_error($result) && !in_array($result->get_error_code(), self::NOT_FAILED, true)) {
            // What was asked for is kept, to know when the price is back
            self::fail($order, $result->get_error_message(), $result->get_error_code() === 'europarcelcomwc_price_changed' ? array('offer' => $queued['offer'], 'price' => $queued['price']) : array());
        } elseif ($order) {
            self::clear($order);
        }
        return $result;
    }

    /**
     * Whether the AWB of an order was not made only because eAWB could not answer now, so it is worth another try
     *
     * @since    2.0.0
     * @param    mixed    $result      What the try gave
     * @param    int      $order_id    Order id
     * @return   bool
     */
    private static function try_again($result, $order_id) {
        $tries = 'europarcelcomwc_tries_' . (int) $order_id;
        $is_busy = is_wp_error($result) && EuroParcelComWC_Api_Errors::is_too_many($result);
        $is_silent = is_wp_error($result) && in_array($result->get_error_code(), array(EuroParcelComWC_Api::NO_ANSWER, 'europarcelcomwc_unreachable'), true);
        // The limit of requests passes in a minute; an eAWB that does not answer is not asked forever
        if ($is_busy || ($is_silent && (int) get_transient($tries) < self::TRIES)) {
            if ($is_silent) {
                set_transient($tries, (int) get_transient($tries) + 1, DAY_IN_SECONDS);
            }
            return true;
        }
        delete_transient($tries);
        return false;
    }

    /**
     * Remember what is planned while the plugin is off, when nothing can run it
     *
     * @since    2.0.0
     */
    public static function pause() {
        $paused = array();
        foreach (array(self::RUN_HOOK, self::AUTO_HOOK, EuroParcelComWC_Awb::CHECK_HOOK) as $hook) {
            foreach (as_get_scheduled_actions(array('hook' => $hook, 'group' => 'europarcel-com', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500)) as $action) {
                $args = $action->get_args();
                $paused[] = array($hook, (int) reset($args));
            }
        }
        if ($paused) {
            update_option(self::PAUSED_OPTION, array('at' => time(), 'actions' => $paused), false);
        }
    }

    /**
     * Plan again what waited when the plugin was turned off
     *
     * @since    2.0.0
     */
    public static function resume() {
        $paused = get_option(self::PAUSED_OPTION);
        if (!is_array($paused) || !delete_option(self::PAUSED_OPTION)) {
            return;
        }
        // After a day nobody expects an AWB to be paid by itself; what was already asked for is always checked
        $is_late = !EuroParcelComWC_Settings::is_full() || time() - $paused['at'] > DAY_IN_SECONDS;
        foreach ($paused['actions'] as $place => $action) {
            list($hook, $order_id) = $action;
            if ($is_late && $hook !== EuroParcelComWC_Awb::CHECK_HOOK) {
                $order = $hook === self::RUN_HOOK ? wc_get_order($order_id) : null;
                if ($order && self::state($order)) {
                    self::fail($order, __('The eAWB plugin was turned off meanwhile, so the AWB was not made.', 'europarcel-com'));
                }
                continue;
            }
            if (!as_has_scheduled_action($hook, array($order_id), 'europarcel-com')) {
                as_schedule_single_action(time() + 60 + 5 * $place, $hook, array($order_id), 'europarcel-com');
            }
        }
    }

    /**
     * AWBs are not made here any more: the orders in line are told why, and nothing starts by itself later
     *
     * @since    2.0.0
     */
    public static function stop() {
        foreach (as_get_scheduled_actions(array('hook' => self::RUN_HOOK, 'group' => 'europarcel-com', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500)) as $action) {
            $args = $action->get_args();
            $order = wc_get_order((int) reset($args));
            if ($order && self::state($order)) {
                self::fail($order, __('AWBs in WooCommerce were turned off meanwhile, so the AWB was not made.', 'europarcel-com'));
            }
        }
        // With a group too, only actions without an order would be found
        as_unschedule_all_actions(self::RUN_HOOK);
        as_unschedule_all_actions(self::AUTO_HOOK);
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
     * @param    array       $asked      Offer and price that were asked for, when the price went up
     */
    public static function fail($order, $message, $asked = array()) {
        $order->update_meta_data(self::META, array_merge(array('state' => 'failed', 'offer' => '', 'price' => null, 'message' => $message, 'user_id' => 0), $asked));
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
     * Forget why the AWB was not made, once this is no longer true
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   bool        Whether there was something to forget
     */
    public static function forget_failed($order) {
        $queued = self::state($order);
        if (!$queued || $queued['state'] !== 'failed') {
            return false;
        }
        self::clear($order);
        return true;
    }

    /**
     * The order was saved in its own page of WooCommerce: what was wrong may be corrected now
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     */
    public static function on_save($order_id) {
        $order = wc_get_order($order_id);
        if ($order) {
            self::forget_failed($order);
        }
    }

    /**
     * Whether the price that went up is again the one that was asked for
     *
     * @since    2.0.0
     * @param    array    $queued    Place in line, see state()
     * @param    array    $quotes    Offers read now
     * @return   bool
     */
    public static function is_price_back($queued, $quotes) {
        if ($queued['state'] !== 'failed' || $queued['price'] === null) {
            return false;
        }
        $offer = EuroParcelComWC_Quotes::find($quotes, $queued['offer'] !== '' ? $queued['offer'] : $quotes['recommended']);
        return $offer && $offer['price'] <= (float) $queued['price'] + 0.009;
    }

    /**
     * An order reached a status: forget why its AWB was not made before, and plan the AWB when the owner turned this on
     *
     * @since    2.0.0
     * @param    int       $order_id    Order id
     * @param    string    $from        Old status
     * @param    string    $to          New status
     */
    public static function on_status($order_id, $from, $to) {
        $order = wc_get_order($order_id);
        if ($order) {
            self::forget_failed($order);
        }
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
        // Taken out of the list by the owner: this order does not go with eAWB
        if ($order->get_meta(EuroParcelComWC_Awb::SKIP_META) || (EuroParcelComWC_Settings::get('auto_skip_cod') && EuroParcelComWC_Draft::is_cod($order))) {
            return;
        }
        $result = self::auto_result($order);
        if (self::try_again($result, $order_id)) {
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
            // Without the sums: the notes of the order are read by colleagues who do not see prices
            return new WP_Error('europarcelcomwc_over_limit', __('The price is over the limit from the eAWB settings.', 'europarcel-com'));
        }
        return EuroParcelComWC_Awb::create($order, array('offer' => $offer ? $offer['key'] : '', 'expected_price' => $offer ? $offer['price'] : null, 'queued' => true));
    }
}
