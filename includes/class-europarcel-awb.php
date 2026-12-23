<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Makes, cancels, prints and links the AWBs of WooCommerce orders
 *
 * An AWB is paid from the eAWB wallet when it is made, so everything here is built around one
 * rule: a request that may have worked is never sent again before eAWB was asked what happened to it.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel AWB Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Awb {

    /** Order meta: a request sent to eAWB whose answer is not known yet */
    const ATTEMPT_META = '_europarcelcomwc_attempt';
    /** Order meta: AWB numbers that stand, for other plugins and for exports */
    const AWB_META = '_europarcelcomwc_awb';
    /** Order meta: the owner took the order out of the "to ship" list */
    const SKIP_META = '_europarcelcomwc_skip';
    /** Order meta: the request the owner said was not made; if eAWB made it after all, the next request finds it */
    const DROPPED_META = '_europarcelcomwc_dropped';
    /** Order meta: how many keys of requests belong to AWBs cancelled before the shop heard of them */
    const SPENT_META = '_europarcelcomwc_spent';

    /** Transient: the API cannot tell yet which AWBs were made on eawb.ro for the shop */
    const NO_DISCOVER = 'europarcelcomwc_no_by_store';

    const CHECK_HOOK = 'europarcelcomwc_check_attempt';

    /** eAWB refuses to cancel an AWB older than this */
    const CANCEL_SECONDS = 345600;

    /** Statuses of an order that nothing is sent for */
    const CLOSED = array('cancelled', 'refunded', 'failed', 'trash');

    /** eAWB can work on a request for one minute; after this long it has either made the AWB or never will */
    const ATTEMPT_SECONDS = 600;

    /** The check planned before a request is sent: later than the longest wait for its answer */
    const CHECK_SECONDS = 180;
    /** After this time a lock belongs to a request that died */
    const LOCK_SECONDS = 300;

    /**
     * Make the AWB of an order
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    array       $args     changes (to the draft), offer (key), expected_price (what the user saw), another (one more parcel on purpose),
     *                                 known (ids of the shipments the user saw before asking for another one), user_id, queued (nobody waits for the answer)
     * @return   array|WP_Error    The shipment
     */
    public static function create($order, $args = array()) {
        $args = array_merge(array('changes' => array(), 'offer' => '', 'expected_price' => null, 'another' => false, 'known' => array(), 'user_id' => get_current_user_id(), 'queued' => false), $args);
        if (!EuroParcelComWC_Settings::is_full()) {
            return new WP_Error('europarcelcomwc_off', __('Making AWBs in WooCommerce is turned off in the eAWB settings.', 'europarcel-com'), array('status' => 403));
        }
        if (!EuroParcelComWC_Settings::is_same_site()) {
            return new WP_Error('europarcelcomwc_other_site', __('This looks like a copy of your shop, so AWBs are turned off here. Confirm the new address in the eAWB settings.', 'europarcel-com'), array('status' => 403));
        }
        $lock = 'europarcelcomwc_lock_' . $order->get_id();
        if (!self::lock($lock)) {
            return new WP_Error('europarcelcomwc_busy', __('The AWB of this order is being made right now.', 'europarcel-com'), array('status' => 409));
        }
        // The request must end even if the browser goes away: the money may already be taken
        ignore_user_abort(true);
        wc_set_time_limit(180);
        try {
            // Read again under the lock, another tab may have finished meanwhile
            $order = self::read_again($order->get_id());
            return $order ? self::create_locked($order, $args) : new WP_Error('europarcelcomwc_no_order', __('The order does not exist any more.', 'europarcel-com'), array('status' => 404));
        } finally {
            delete_option($lock);
        }
    }

    /**
     * Make the AWB, with the order locked
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    array       $args     See create()
     * @param    bool        $reused   The AWB that eAWB has under this order number belongs to an older order of the shop
     * @return   array|WP_Error
     */
    private static function create_locked($order, $args, $reused = false) {
        if (self::attempt($order)) {
            return self::checking_error();
        }
        $known = $args['another'] ? array_map('intval', (array) $args['known']) : array();
        foreach (EuroParcelComWC_Shipments::for_order($order->get_id()) as $shipment) {
            // Another parcel is made only next to those the user saw: pressed twice, the second press finds a new one
            if (EuroParcelComWC_Shipments::is_active($shipment) && !in_array($shipment['id'], $known, true)) {
                $message = $shipment['awb'] === ''
                    ? __('The order is paid, but the courier did not give the AWB number yet. Do not make another one.', 'europarcel-com')
                    : sprintf(
                        /* translators: %s: AWB number */
                        __('The order already has the AWB %s.', 'europarcel-com'),
                        $shipment['awb']
                    );
                return new WP_Error('europarcelcomwc_has_awb', $message, array('status' => 409, 'shipment_id' => $shipment['id']));
            }
        }

        if ($order->has_status(self::CLOSED)) {
            /* translators: %s: status of the order */
            return new WP_Error('europarcelcomwc_order_closed', sprintf(__('The order has the status "%s", so its AWB was not made. Change the status first if it still has to leave.', 'europarcel-com'), wc_get_order_status_name($order->get_status())), array('status' => 409));
        }

        $draft = EuroParcelComWC_Draft::for_order($order, EuroParcelComWC_Draft::next_parcel($order, $args['changes']));
        $errors = EuroParcelComWC_Draft::errors($draft);
        if ($errors) {
            return new WP_Error('europarcelcomwc_needs_fix', implode(' ', wp_list_pluck($errors, 'message')), array('status' => 422, 'issues' => $errors));
        }
        // Asked again now: a price kept from some minutes ago can be lower than what eAWB takes
        $quotes = EuroParcelComWC_Quotes::for_draft($draft, $order, true);
        if (is_wp_error($quotes)) {
            return $quotes;
        }
        $offer = EuroParcelComWC_Quotes::find($quotes, $args['offer'] !== '' ? $args['offer'] : $quotes['recommended']);
        if (!$offer) {
            return new WP_Error('europarcelcomwc_no_offer', __('No courier takes this parcel with these options any more. Choose another offer.', 'europarcel-com'), array('status' => 422));
        }
        if ($args['expected_price'] !== null && $offer['price'] > (float) $args['expected_price'] + 0.009) {
            /* translators: %s: courier name */
            return new WP_Error('europarcelcomwc_price_changed', sprintf(__('The price at %s went up meanwhile, so nothing was paid. Check the new price and press again.', 'europarcel-com'), $offer['carrier_name']), array('status' => 409, 'price' => $offer['price']));
        }
        if ($offer['needs_customs'] && array_filter($draft['articles'], function ($article) {
            return !EuroParcelComWC_Draft::is_article_complete($article);
        })) {
            return new WP_Error('europarcelcomwc_needs_customs', __('This country needs a customs declaration: fill in the customs code and the origin of each product.', 'europarcel-com'), array('status' => 422));
        }

        $body = EuroParcelComWC_Draft::payload($draft, $order, $offer['carrier_id'], $offer['service_id']);
        if ($offer['option_id'] !== '') {
            $body['option_id'] = $offer['option_id'];
        }
        if (!$offer['needs_customs']) {
            unset($body['content']['articles'], $body['content']['invoice_number'], $body['content']['invoice_date'], $body['extra']['customs_declaration'], $body['extra']['incoterm']);
        }

        if (!$offer['needs_signature']) {
            unset($body['extra']['customs_declaration']['use_saved_signature']);
        }

        $key = self::next_key($order);
        $dropped = $order->get_meta(self::DROPPED_META);
        if (is_array($dropped) && isset($dropped['key']) && $dropped['key'] === $key) {
            // The request given up before had the same key, so eAWB would answer with its AWB and not with this one
            $found = self::made_by($dropped);
            if (is_wp_error($found)) {
                return $found;
            }
            if (count($found) === 1) {
                return self::found_after_all($order, $found[0], $dropped);
            }
        }
        if ($args['changes']) {
            // The next parcel of the order goes to the corrected address too
            EuroParcelComWC_Draft::save_changes($order, $args['changes']);
        }
        $body['idempotency_key'] = $key;
        $body['store_order'] = array(
            'platform' => 'woocommerce',
            'url' => home_url(),
            'order_id' => (string) $order->get_id(),
            // Without it eAWB refuses a second AWB for the same order, also while the first one waits to be cancelled
            'additional_parcel' => $args['another'] || $reused || self::waits_cancellation($order),
        );
        // The customer gets one e-mail when the parcel leaves: from the shop when its own is on, else from eAWB
        $body['skip_recipient_email'] = EuroParcelComWC_Customer_Tracking::shop_writes();

        // Written before the request, so a server that stops halfway still knows there may be an AWB
        $attempt = array(
            'at' => time(),
            'key' => $key,
            'carrier_id' => $offer['carrier_id'],
            'carrier_name' => $offer['carrier_name'],
            'service_id' => $offer['service_id'],
            'price' => $offer['price'],
            'cod_amount' => (float) $draft['cod_amount'],
            'locker' => self::locker_text($draft['delivery']),
            'needs_print' => $offer['needs_print'] ? 1 : 0,
            'order_hash' => EuroParcelComWC_Draft::fingerprint($order),
            'user_id' => (int) $args['user_id'],
            'queued' => (bool) $args['queued'],
            'notified' => $body['skip_recipient_email'] ? '' : EuroParcelComWC_Customer_Tracking::EAWB_WRITES,
        );
        $order->update_meta_data(self::ATTEMPT_META, $attempt);
        $order->save_meta_data();
        as_schedule_single_action(time() + self::CHECK_SECONDS, self::CHECK_HOOK, array($order->get_id()), 'europarcel-com');

        $response = EuroParcelComWC_Api::post('orders', $body, 100);
        EuroParcelComWC_Account::forget_balance();

        if (is_wp_error($response)) {
            $data = (array) $response->get_error_data();
            $eawb_order_id = isset($data['eawb_order_id']) ? (int) $data['eawb_order_id'] : 0;
            if (isset($data['api_code']) && $data['api_code'] === 'STORE_ORDER_ALREADY_SHIPPED') {
                self::end_attempt($order);
                $found = EuroParcelComWC_Api::get('orders/' . $eawb_order_id);
                $found = is_array($found) && isset($found['data']) ? $found['data'] : $found;
                if (!$reused && is_array($found) && self::is_older($found, $order)) {
                    return self::create_locked($order, $args, true);
                }
                return self::adopt($order, $eawb_order_id, $data['awb'], $found);
            }
            // An order was made on eawb.ro, or no answer came: ask before anybody pays again
            if ($eawb_order_id || $response->get_error_code() === EuroParcelComWC_Api::NO_ANSWER || (isset($data['api_code']) && $data['api_code'] === 'ORDER_IN_PROGRESS')) {
                $order->update_meta_data(self::ATTEMPT_META, array_merge($attempt, array('eawb_order_id' => $eawb_order_id)));
                $order->save_meta_data();
                $order->add_order_note(__('eAWB: the AWB was asked for, but the answer did not come. We check if it was made, do not make another one.', 'europarcel-com'));
                as_unschedule_action(self::CHECK_HOOK, array($order->get_id()), 'europarcel-com');
                as_schedule_single_action(time() + 60, self::CHECK_HOOK, array($order->get_id()), 'europarcel-com');
                return self::checking_error();
            }
            self::end_attempt($order);
            return $response;
        }

        $made = isset($response['data']) ? (array) $response['data'] : array();
        if (isset($made['order_status']) && $made['order_status'] === 'refunded') {
            // The key belongs to an AWB cancelled on eawb.ro before the shop heard of it: nothing was paid now, so ask with another key
            $order->update_meta_data(self::SPENT_META, (int) $order->get_meta(self::SPENT_META) + 1);
            self::end_attempt($order);
            return self::create_locked($order, $args, $reused);
        }
        $shipment = self::add($order, array(
            'eawb_order_id' => absint(isset($made['order_id']) ? $made['order_id'] : 0),
            'awb' => self::awb_number(isset($made['awb_number']) ? $made['awb_number'] : ''),
            // What eAWB made is written, also when it is not what was asked for now
            'carrier_id' => !empty($made['carrier_id']) ? absint($made['carrier_id']) : $offer['carrier_id'],
            'carrier_name' => !empty($made['carrier_id']) && !empty($made['carrier']) ? EuroParcelComWC_Quotes::carrier_name((int) $made['carrier_id'], $made) : $offer['carrier_name'],
            'service_id' => !empty($made['service_id']) ? absint($made['service_id']) : $offer['service_id'],
            'cod_amount' => isset($made['extra']) ? (float) (isset($made['extra']['bank_repayment_amount']) ? $made['extra']['bank_repayment_amount'] : 0) : $attempt['cod_amount'],
            'price' => isset($made['price']['total']) ? (float) $made['price']['total'] : $offer['price'],
            'track_url' => esc_url_raw(isset($made['track_url']) ? (string) $made['track_url'] : ''),
            'pickup_date' => $offer['pickup_date'] !== '' ? $offer['pickup_date'] : null,
            'delivery_date' => $offer['delivery_date'] !== '' ? $offer['delivery_date'] : null,
        ) + $attempt);
        if ($offer['needs_customs']) {
            EuroParcelComWC_Product_Customs::remember($draft['articles']);
        }
        return $shipment;
    }

    /**
     * An order as it is in the database now: a request to eAWB takes long enough for somebody else to change it
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   WC_Order|null    Null when it was deleted
     */
    private static function read_again($order_id) {
        clean_post_cache($order_id);
        $order = wc_get_order($order_id);
        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * An AWB of the order whose cancellation was asked for and not answered yet
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   bool
     */
    private static function waits_cancellation($order) {
        return in_array(EuroParcelComWC_Status::CANCEL_ASKED, wp_list_pluck(EuroParcelComWC_Shipments::for_order($order->get_id()), 'step'), true);
    }

    /**
     * Name and address of the locker where the parcel goes, as the customer reads them
     *
     * @since    2.0.0
     * @param    array    $delivery    type and locker of a draft
     * @return   string
     */
    private static function locker_text($delivery) {
        return $delivery['type'] === 'locker' && $delivery['locker'] ? implode(', ', array_filter(array($delivery['locker']['name'], $delivery['locker']['address']), 'strlen')) : '';
    }

    /**
     * Whether an eAWB order was made before the shop order it names: a shop restored from a backup gives the same numbers again
     *
     * @since    2.0.0
     * @param    array       $found    Order from the API
     * @param    WC_Order    $order    Order
     * @return   bool
     */
    private static function is_older($found, $order) {
        $made_at = strtotime(isset($found['created_at']) ? (string) $found['created_at'] : '');
        $created = $order->get_date_created();
        // An hour for clocks that differ and for orders imported while they were placed
        return $made_at && $created && $made_at < $created->getTimestamp() - HOUR_IN_SECONDS;
    }

    /**
     * eAWB refused a second AWB because the order already has one that the shop did not know about: bring it here
     *
     * @since    2.0.0
     * @param    WC_Order    $order            Order
     * @param    int         $eawb_order_id    eAWB order of the AWB
     * @param    string      $awb              AWB number, empty when the courier did not give it yet
     * @param    array|WP_Error    $found      The eAWB order
     * @return   WP_Error    What happened, for the person who asked for the AWB
     */
    private static function adopt($order, $eawb_order_id, $awb, $found) {
        if (is_array($found) && isset($found['id']) && !is_wp_error(self::add($order, self::from_listed($found), 'eawb'))) {
            $message = $awb === ''
                ? __('The order was already sent from eawb.ro, but the courier did not give the AWB number yet. Nothing was paid now. You see it here from now on.', 'europarcel-com')
                : sprintf(
                    /* translators: %s: AWB number */
                    __('The order already had the AWB %s, made on eawb.ro. Nothing was paid now. You see it here from now on.', 'europarcel-com'),
                    $awb
                );
            return new WP_Error('europarcelcomwc_adopted', $message, array('status' => 409));
        }
        /* translators: %s: AWB number or eAWB order number */
        return new WP_Error('europarcelcomwc_has_awb', sprintf(__('On eawb.ro this order already has the AWB %s. Nothing was paid now. Cancel it there or link it here.', 'europarcel-com'), $awb !== '' ? $awb : $eawb_order_id), array('status' => 409));
    }

    /**
     * Ask the courier again for the number of an AWB that is paid and did not get one; never pays
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array|WP_Error    The shipment
     */
    public static function retry($shipment) {
        if (!EuroParcelComWC_Settings::is_same_site()) {
            return new WP_Error('europarcelcomwc_other_site', __('This looks like a copy of your shop, so AWBs are turned off here. Confirm the new address in the eAWB settings.', 'europarcel-com'), array('status' => 403));
        }
        $response = EuroParcelComWC_Api::post('orders/' . $shipment['eawb_order_id'] . '/retry', array(), 100);
        if (is_wp_error($response)) {
            $data = (array) $response->get_error_data();
            if (isset($data['status']) && in_array((int) $data['status'], array(404, 405), true)) {
                return new WP_Error('europarcelcomwc_no_retry', __('The eAWB team already follows this order. The number appears here by itself.', 'europarcel-com'), array('status' => 409));
            }
            if ($response->get_error_code() !== EuroParcelComWC_Api::NO_ANSWER) {
                return $response;
            }
        }
        // The state is read again in the same way as for any other AWB
        $shipment = EuroParcelComWC_Tracking::refresh(array($shipment))[0];
        if ($shipment['awb'] === '' && EuroParcelComWC_Shipments::is_active($shipment)) {
            return new WP_Error('europarcelcomwc_no_number', __('The courier still gives no number. Try again a little later, or cancel it and get the money back.', 'europarcel-com'), array('status' => 409));
        }
        return $shipment;
    }

    /**
     * Key that names this AWB in the requests: the same for a repeated request, another one for another parcel
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   string
     */
    private static function next_key($order) {
        $last = 0;
        $spent = (int) $order->get_meta(self::SPENT_META);
        foreach (EuroParcelComWC_Shipments::for_order($order->get_id()) as $shipment) {
            $last = max($last, $shipment['id']);
        }
        // The key of the order tells it from an older one that had the same number
        return 'woo-' . substr(md5(home_url() . EuroParcelComWC_Shipments::salt() . $order->get_order_key()), 0, 10) . '-' . $order->get_id() . '-' . $last . ($spent ? '-' . $spent : '');
    }

    /**
     * Save an AWB on its order and tell the rest of the shop about it
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    array       $data     Columns of the shipment; at and user_id come from the attempt
     * @param    string      $source   shop (made here) or eawb (made on eawb.ro and linked)
     * @return   array|WP_Error
     */
    private static function add($order, $data, $source = 'shop') {
        $order_id = $order->get_id();
        $order = self::read_again($order_id);
        $row = array_intersect_key($data, array_flip(array('eawb_order_id', 'awb', 'carrier_id', 'carrier_name', 'service_id', 'locker', 'price', 'cod_amount', 'track_url', 'pickup_date', 'delivery_date', 'needs_print', 'order_hash', 'notified')));
        $row['order_id'] = $order_id;
        $row['source'] = $source;
        if ($source !== 'shop') {
            $row['notified'] = EuroParcelComWC_Customer_Tracking::EAWB_WRITES;
            $row['locker'] = $order ? self::locker_text(EuroParcelComWC_Draft::for_order($order)['delivery']) : '';
        }
        if ($order) {
            // The delivery is paid once by the customer, however many parcels the order has
            $others = array_filter(EuroParcelComWC_Shipments::for_order($order_id), array('EuroParcelComWC_Shipments', 'is_active'));
            $row['buyer_paid'] = $others ? 0 : EuroParcelComWC_Draft::shipping_ron($order);
        }
        $row['step'] = $data['awb'] === '' ? EuroParcelComWC_Status::PENDING : EuroParcelComWC_Status::CREATED;
        $row['status_id'] = $data['awb'] === '' ? 0 : 1;
        $row['status_at'] = current_time('mysql', true);
        if (isset($data['user_id'])) {
            $row['created_by'] = (int) $data['user_id'];
        }
        // An AWB found on eawb.ro can be found by two requests at the same time
        $lock = 'europarcelcomwc_lock_eawb_' . $row['eawb_order_id'];
        $is_locked = $source !== 'shop' && self::lock($lock);
        $is_new = $source === 'shop' || ($is_locked && !EuroParcelComWC_Shipments::linked_eawb_orders(array($row['eawb_order_id'])));
        $shipment = $is_new ? EuroParcelComWC_Shipments::insert($row) : null;
        if ($source !== 'shop') {
            if ($is_locked) {
                delete_option($lock);
            }
            if (!$shipment) {
                return new WP_Error('europarcelcomwc_linked', __('This AWB is already on an order.', 'europarcel-com'), array('status' => 409));
            }
        }
        if (!$order) {
            // Deleted while the AWB was made: the AWB stays in the list of shipments, where it can be cancelled
            as_unschedule_action(self::CHECK_HOOK, array($order_id), 'europarcel-com');
            return $shipment ? $shipment : new WP_Error('europarcelcomwc_no_order', __('The order does not exist any more.', 'europarcel-com'), array('status' => 404));
        }
        if (!$shipment) {
            // The AWB is paid: it is written on the order even when the table refuses it
            /* translators: 1: AWB number, 2: eAWB order number */
            $order->add_order_note(sprintf(__('eAWB: the AWB %1$s was made (eAWB order %2$d), but it could not be saved in the shop. Do not make another one.', 'europarcel-com'), $row['awb'], $row['eawb_order_id']));
            return new WP_Error('europarcelcomwc_not_saved', __('The AWB was made, but the shop could not save it. Its number is in the order notes.', 'europarcel-com'), array('status' => 500));
        }
        self::end_attempt($order, false);
        EuroParcelComWC_Draft::keep_address($order);
        $order->delete_meta_data(self::SKIP_META);
        $order->delete_meta_data(self::DROPPED_META);
        EuroParcelComWC_Queue::clear($order);
        self::write_awb_meta($order);

        if ($shipment['awb'] === '') {
            // The notes hold no prices: they are read by colleagues who do not see them on the screens either
            /* translators: %s: courier name */
            $note = sprintf(__('eAWB: %s was paid, but the courier did not give the AWB number yet. The eAWB team follows it, do not make another one.', 'europarcel-com'), $shipment['carrier_name']);
        } elseif ($source === 'shop') {
            /* translators: 1: AWB number, 2: courier name */
            $note = sprintf(__('eAWB: AWB %1$s made with %2$s.', 'europarcel-com'), $shipment['awb'], $shipment['carrier_name']);
        } else {
            /* translators: 1: AWB number, 2: courier name */
            $note = sprintf(__('eAWB: AWB %1$s (%2$s), made on eawb.ro, was linked to this order.', 'europarcel-com'), $shipment['awb'], $shipment['carrier_name']);
        }
        $order->add_order_note($note, 0, true);
        $shipment = EuroParcelComWC_Fulfillments::created($order, $shipment);

        /**
         * Fires after an AWB was made for an order, or one from eawb.ro was linked to it.
         *
         * @since 2.0.0
         * @param array    $shipment Shipment: awb, carrier_id, carrier_name, price, track_url and the rest.
         * @param WC_Order $order    Order.
         */
        do_action('europarcelcomwc_shipment_created', $shipment, $order);

        $status = $source === 'shop' ? EuroParcelComWC_Settings::get('status_after_awb') : '';
        if ($status && !EuroParcelComWC_Tracking::is_closed($order)) {
            $order->update_status($status, __('eAWB: AWB made.', 'europarcel-com') . ' ');
        }
        return EuroParcelComWC_Shipments::find($shipment['id']);
    }

    /**
     * Ask eAWB what happened to a request that got no answer
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array|WP_Error|null    The shipment when the AWB was made, null when it was not, WP_Error while it is not clear
     */
    public static function check_attempt($order) {
        $lock = 'europarcelcomwc_lock_' . $order->get_id();
        if (!self::lock($lock)) {
            return self::checking_error();
        }
        try {
            $order = wc_get_order($order->get_id());
            $attempt = self::attempt($order);
            if (!$attempt) {
                $shipments = EuroParcelComWC_Shipments::for_order($order->get_id());
                return $shipments ? $shipments[0] : null;
            }
            return self::check_attempt_locked($order, $attempt);
        } finally {
            delete_option($lock);
        }
    }

    /**
     * Look for the AWB of an attempt among the orders of the eAWB account
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $attempt    Attempt
     * @return   array|WP_Error|null
     */
    private static function check_attempt_locked($order, $attempt) {
        if (!empty($attempt['eawb_order_id'])) {
            $found = EuroParcelComWC_Api::get('orders/' . (int) $attempt['eawb_order_id']);
            if (is_wp_error($found)) {
                return self::checking_error();
            }
            if (isset($found['order_status']) && $found['order_status'] === 'failed') {
                /* translators: %d: eAWB order number */
                return self::give_up($order, $attempt, sprintf(__('The AWB was not made (eAWB order %d). If the wallet was charged for it, write to the eAWB team with this number.', 'europarcel-com'), $attempt['eawb_order_id']));
            }
            $paid = self::only_paid(array($found));
        } else {
            $paid = self::made_by($attempt);
            if (is_wp_error($paid)) {
                return self::checking_error();
            }
        }
        if (count($paid) === 1) {
            return self::add($order, self::from_listed($paid[0]) + $attempt);
        }
        // Two orders sent in the same minute with the same courier, price and amount: only a person can tell which is which
        if (count($paid) > 1 || time() - $attempt['at'] < self::ATTEMPT_SECONDS) {
            return self::checking_error(count($paid) > 1);
        }
        return self::give_up($order, $attempt, __('We asked eAWB: no AWB was made and nothing was paid. You can try again.', 'europarcel-com'));
    }

    /**
     * eAWB says that a request made no AWB: the order can be tried again
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $attempt    Attempt
     * @param    string      $message    What happened
     * @return   null
     */
    private static function give_up($order, $attempt, $message) {
        self::end_attempt($order);
        $order->add_order_note('eAWB: ' . $message);
        // The page where it was asked for may be closed by now, so the order and the list of orders say it
        EuroParcelComWC_Queue::fail($order, $message);
        return null;
    }

    /**
     * The paid eAWB orders that a request made
     *
     * @since    2.0.0
     * @param    array    $attempt    Attempt
     * @return   array|WP_Error    Orders from the API: one, none, or several when only a person can tell which it is
     */
    private static function made_by($attempt) {
        $response = EuroParcelComWC_Api::get('orders', array_filter(array('per_page' => 200, 'idempotency_key' => isset($attempt['key']) ? $attempt['key'] : '')));
        return is_wp_error($response) ? $response : self::only_paid(self::matching_orders(isset($response['list']) ? (array) $response['list'] : array(), $attempt));
    }

    /**
     * The eAWB orders that took money and still stand
     *
     * @since    2.0.0
     * @param    array    $listed    Orders from the API
     * @return   array
     */
    private static function only_paid($listed) {
        return array_values(array_filter($listed, function ($found) {
            return !isset($found['order_status']) || !in_array($found['order_status'], array('failed', 'pending_payment', 'refunded'), true);
        }));
    }

    /**
     * A request given up as not made had made its AWB: bring it here instead of paying again
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $found      Order from the API
     * @param    array       $attempt    Attempt
     * @return   WP_Error    What happened, for the person who works on the order
     */
    private static function found_after_all($order, $found, $attempt) {
        $shipment = self::add($order, self::from_listed($found) + $attempt);
        return is_wp_error($shipment) ? $shipment : new WP_Error('europarcelcomwc_adopted', sprintf(
            /* translators: 1: AWB number, 2: courier name */
            __('eAWB did make the AWB %1$s with %2$s at the first try. Nothing else was paid. Cancel it if you want another one.', 'europarcel-com'),
            $shipment['awb'] !== '' ? $shipment['awb'] : '#' . $shipment['eawb_order_id'],
            $shipment['carrier_name']
        ), array('status' => 409));
    }

    /**
     * Orders of the account that can be the answer of an attempt
     *
     * @since    2.0.0
     * @param    array    $listed     Orders from the API
     * @param    array    $attempt    Attempt
     * @return   array
     */
    private static function matching_orders($listed, $attempt) {
        // An API that keeps the key of the request says exactly which order it is
        foreach ($listed as $found) {
            if (!empty($attempt['key']) && isset($found['idempotency_key']) && $found['idempotency_key'] === $attempt['key']) {
                return array($found);
            }
        }
        $matches = array_filter($listed, function ($found) use ($attempt) {
            $made_at = strtotime(isset($found['created_at']) ? $found['created_at'] : '');
            return (int) $found['carrier_id'] === $attempt['carrier_id']
                && (int) $found['service_id'] === $attempt['service_id']
                && abs((float) $found['total_amount'] - $attempt['price']) < 0.01
                && abs((float) $found['repayment_amount'] - $attempt['cod_amount']) < 0.01
                // The clocks of the two servers can differ a little
                && $made_at >= $attempt['at'] - 60 && $made_at <= $attempt['at'] + 240;
        });
        $linked = EuroParcelComWC_Shipments::linked_eawb_orders(wp_list_pluck($matches, 'id'));
        return array_values(array_filter($matches, function ($found) use ($linked) {
            return !in_array((int) $found['id'], $linked, true);
        }));
    }

    /**
     * The scheduled check of an attempt, repeated until it is clear
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     */
    public static function run_check($order_id) {
        $order = wc_get_order($order_id);
        $attempt = $order ? self::attempt($order) : null;
        if (!$attempt) {
            return;
        }
        if (is_wp_error(self::check_attempt($order)) && time() - $attempt['at'] < DAY_IN_SECONDS) {
            as_schedule_single_action(time() + (time() - $attempt['at'] < self::ATTEMPT_SECONDS ? 120 : HOUR_IN_SECONDS), self::CHECK_HOOK, array((int) $order_id), 'europarcel-com');
        }
    }

    /**
     * The owner looked on eawb.ro and says the AWB was not made; eAWB is asked once more
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   WP_Error|null    What happened when the AWB was made after all
     */
    public static function drop_attempt($order) {
        $lock = 'europarcelcomwc_lock_' . $order->get_id();
        if (!self::lock($lock)) {
            return self::checking_error();
        }
        try {
            $order = self::read_again($order->get_id());
            $attempt = $order ? self::attempt($order) : null;
            if (!$attempt) {
                return null;
            }
            $found = self::made_by($attempt);
            if (is_array($found) && count($found) === 1) {
                return self::found_after_all($order, $found[0], $attempt);
            }
            $order->update_meta_data(self::DROPPED_META, $attempt);
            self::end_attempt($order);
            $order->add_order_note(__('eAWB: marked by hand as not made. A new AWB can be made.', 'europarcel-com'), 0, true);
            return null;
        } finally {
            delete_option($lock);
        }
    }

    /**
     * Ask for the cancellation of an AWB
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array|WP_Error    shipment, result (cancelled or asked)
     */
    public static function cancel($shipment) {
        if (!EuroParcelComWC_Settings::is_same_site()) {
            return new WP_Error('europarcelcomwc_other_site', __('This looks like a copy of your shop, so AWBs are turned off here. Confirm the new address in the eAWB settings.', 'europarcel-com'), array('status' => 403));
        }
        // Pressed twice, the answers would come in any order and contradict each other
        $lock = 'europarcelcomwc_lock_cancel_' . $shipment['id'];
        if (!self::lock($lock)) {
            return new WP_Error('europarcelcomwc_busy', __('The cancellation of this AWB is being asked for right now.', 'europarcel-com'), array('status' => 409));
        }
        try {
            $shipment = EuroParcelComWC_Shipments::find($shipment['id']);
            return $shipment['step'] === EuroParcelComWC_Status::CANCELLED ? array('shipment' => $shipment, 'result' => 'cancelled') : self::cancel_locked($shipment);
        } finally {
            delete_option($lock);
        }
    }

    /**
     * Ask for the cancellation, with the shipment locked
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array|WP_Error    See cancel()
     */
    private static function cancel_locked($shipment) {
        $response = EuroParcelComWC_Api::delete('orders/' . $shipment['eawb_order_id']);
        EuroParcelComWC_Account::forget_balance();
        if (is_wp_error($response)) {
            if ($response->get_error_code() === EuroParcelComWC_Api::NO_ANSWER) {
                // Asking twice is safe here, so the shipment just gets its real state
                $shipment = EuroParcelComWC_Tracking::refresh(array($shipment))[0];
                if ($shipment['step'] === EuroParcelComWC_Status::CANCELLED) {
                    return array('shipment' => $shipment, 'result' => 'cancelled');
                }
            }
            $data = (array) $response->get_error_data();
            if (isset($data['api_code']) && $data['api_code'] === 'INVALID_PARAMETER') {
                return new WP_Error('europarcelcomwc_too_late', __('It cannot be cancelled any more: 96 hours have passed or the courier already works on it. Nothing was asked for.', 'europarcel-com'), array('status' => 400));
            }
            return $response;
        }
        $status = strtolower((string) (isset($response['status']) ? $response['status'] : (isset($response['data']['status']) ? $response['data']['status'] : '')));
        $order = wc_get_order($shipment['order_id']);
        if ($status === 'approved') {
            return array('shipment' => self::mark_cancelled($shipment, $order), 'result' => 'cancelled');
        }
        $shipment = EuroParcelComWC_Shipments::find($shipment['id']);
        $is_first = $shipment['step'] !== EuroParcelComWC_Status::CANCEL_ASKED && EuroParcelComWC_Shipments::move($shipment, array('step' => EuroParcelComWC_Status::CANCEL_ASKED));
        $shipment = EuroParcelComWC_Shipments::find($shipment['id']);
        if ($order && $is_first) {
            /* translators: %s: AWB number, or the courier name when there is no number */
            $order->add_order_note(sprintf(__('eAWB: the cancellation of the AWB %s was asked for. The courier has not confirmed it and the money is not back yet.', 'europarcel-com'), $shipment['awb'] !== '' ? $shipment['awb'] : $shipment['carrier_name']), 0, true);
        }
        return array('shipment' => $shipment, 'result' => 'asked');
    }

    /**
     * An AWB was cancelled: the order can get another one
     *
     * @since    2.0.0
     * @param    array            $shipment    Shipment
     * @param    WC_Order|null    $order       Its order, if it still exists
     * @return   array    The shipment
     */
    public static function mark_cancelled($shipment, $order) {
        // Asked by two people at the same time, it is told once
        $shipment = EuroParcelComWC_Shipments::find($shipment['id']);
        if ($shipment['step'] === EuroParcelComWC_Status::CANCELLED || !EuroParcelComWC_Shipments::move($shipment, array('step' => EuroParcelComWC_Status::CANCELLED, 'fulfillment_id' => 0, 'status_at' => current_time('mysql', true)))) {
            return EuroParcelComWC_Shipments::find($shipment['id']);
        }
        $user = wp_get_current_user();
        EuroParcelComWC_Shipments::update($shipment['id'], array('history' => array_merge(array(array(
            'at' => current_time('mysql', true),
            /* translators: %s: name of a colleague */
            'text' => $user->exists() ? sprintf(__('Cancelled by %s', 'europarcel-com'), $user->display_name) : __('Cancelled', 'europarcel-com'),
            'place' => '',
            'step' => EuroParcelComWC_Status::CANCELLED,
        )), $shipment['history'])));
        EuroParcelComWC_Fulfillments::cancelled($shipment);
        $shipment = EuroParcelComWC_Shipments::find($shipment['id']);
        if ($order) {
            self::write_awb_meta($order);
            $note = $shipment['awb'] === ''
                /* translators: %s: courier name */
                ? __('eAWB: the parcel paid to %s without an AWB number was cancelled. The money is back in the eAWB wallet.', 'europarcel-com')
                /* translators: %s: AWB number */
                : __('eAWB: the AWB %s was cancelled. The money is back in the eAWB wallet.', 'europarcel-com');
            $order->add_order_note(sprintf($note, $shipment['awb'] !== '' ? $shipment['awb'] : $shipment['carrier_name']), 0, is_user_logged_in());
        }
        /**
         * Fires after an AWB was cancelled.
         *
         * @since 2.0.0
         * @param array         $shipment Shipment.
         * @param WC_Order|null $order    Order.
         */
        do_action('europarcelcomwc_shipment_cancelled', $shipment, $order);
        return $shipment;
    }

    /**
     * Find the AWBs that were made on eawb.ro for some orders of the shop, and link them
     *
     * @since    2.0.0
     * @param    array    $orders    WC_Order objects
     * @return   bool     Whether any was found
     */
    public static function discover($orders) {
        $by_id = array();
        foreach ($orders as $order) {
            $by_id[$order->get_id()] = $order;
        }
        if (!$by_id || get_transient(self::NO_DISCOVER)) {
            return false;
        }
        $response = EuroParcelComWC_Api::get('orders/by-store', array('platform' => 'woocommerce', 'url' => home_url(), 'order_ids' => implode(',', array_slice(array_keys($by_id), 0, 100))));
        if (is_wp_error($response)) {
            $data = (array) $response->get_error_data();
            // An API without this answer is not asked again for a while
            if (isset($data['status']) && in_array($data['status'], array(400, 404), true)) {
                set_transient(self::NO_DISCOVER, 1, 12 * HOUR_IN_SECONDS);
            }
            return false;
        }
        $listed = isset($response['list']) ? (array) $response['list'] : array();
        $linked = EuroParcelComWC_Shipments::linked_eawb_orders(wp_list_pluck($listed, 'id'));
        $found_any = false;
        foreach ($listed as $found) {
            $order_id = isset($found['store_order_id']) ? (int) $found['store_order_id'] : 0;
            $status = isset($found['order_status']) ? $found['order_status'] : '';
            if (isset($by_id[$order_id]) && !in_array((int) $found['id'], $linked, true) && in_array($status, array('active', 'completed'), true) && !self::attempt($by_id[$order_id]) && !self::is_older($found, $by_id[$order_id])) {
                $found_any = !is_wp_error(self::add_found($by_id[$order_id], $found)) || $found_any;
            }
        }
        return $found_any;
    }

    /**
     * Save an AWB found on eawb.ro: one that was made there, or one asked for here and given up as not made
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    array       $found    Order from the API
     * @return   array|WP_Error    The shipment
     */
    private static function add_found($order, $found) {
        $dropped = $order->get_meta(self::DROPPED_META);
        if (!is_array($dropped)) {
            return self::add($order, self::from_listed($found), 'eawb');
        }
        $lock = 'europarcelcomwc_lock_' . $order->get_id();
        if (!self::lock($lock)) {
            return self::checking_error();
        }
        try {
            $made = self::made_by($dropped);
            if (is_wp_error($made) || EuroParcelComWC_Shipments::linked_eawb_orders(array((int) $found['id']))) {
                return self::checking_error();
            }
            // Asked for from here, it is the shop that writes to the customer about it
            return in_array((int) $found['id'], array_map('intval', wp_list_pluck($made, 'id')), true)
                ? self::add($order, self::from_listed($found) + $dropped)
                : self::add($order, self::from_listed($found), 'eawb');
        } finally {
            delete_option($lock);
        }
    }

    /**
     * Link an AWB made on eawb.ro to its order
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    string      $awb      AWB number
     * @return   array|WP_Error    The shipment
     */
    public static function link($order, $awb) {
        $awb = preg_replace('/\s+/', '', (string) $awb);
        $linked = $awb !== '' ? EuroParcelComWC_Shipments::find_by_awb($awb) : null;
        if ($linked) {
            $other = wc_get_order($linked['order_id']);
            /* translators: %s: order number */
            return new WP_Error('europarcelcomwc_linked', sprintf(__('This AWB is already on the order %s.', 'europarcel-com'), $other ? $other->get_order_number() : $linked['order_id']), array('status' => 409));
        }
        for ($page = 1; $awb !== '' && $page <= 5; $page++) {
            $response = EuroParcelComWC_Api::get('orders', array('per_page' => 200, 'page' => $page));
            if (is_wp_error($response)) {
                return $response;
            }
            $listed = isset($response['list']) ? (array) $response['list'] : array();
            foreach ($listed as $found) {
                if (strcasecmp((string) $found['awb'], $awb) === 0) {
                    $other = !empty($found['store_order_id']) ? wc_get_order(absint($found['store_order_id'])) : null;
                    if ($other instanceof WC_Order && $other->get_id() !== $order->get_id() && !self::is_older($found, $other)) {
                        /* translators: %s: order number */
                        return new WP_Error('europarcelcomwc_other_order', sprintf(__('This AWB was made for the order %s.', 'europarcel-com'), $other->get_order_number()), array('status' => 409));
                    }
                    $shipment = self::add($order, self::from_listed($found), 'eawb');
                    return is_wp_error($shipment) ? $shipment : EuroParcelComWC_Tracking::refresh(array($shipment))[0];
                }
            }
            if (count($listed) < 200) {
                break;
            }
        }
        return new WP_Error('europarcelcomwc_unknown_awb', __('This AWB is not in your eAWB account. Check the number.', 'europarcel-com'), array('status' => 404));
    }

    /**
     * Shipment columns from an order listed by the API
     *
     * @since    2.0.0
     * @param    array    $found    Order from the API
     * @return   array
     */
    private static function from_listed($found) {
        return array(
            'eawb_order_id' => absint($found['id']),
            'awb' => self::awb_number(isset($found['awb']) ? $found['awb'] : ''),
            'carrier_id' => absint($found['carrier_id']),
            'carrier_name' => EuroParcelComWC_Quotes::carrier_name(absint($found['carrier_id']), array('carrier' => isset($found['carrier_name']) ? $found['carrier_name'] : '')),
            'service_id' => absint($found['service_id']),
            'price' => (float) $found['total_amount'],
            'cod_amount' => (float) $found['repayment_amount'],
            'track_url' => esc_url_raw(isset($found['track_url']) ? (string) $found['track_url'] : ''),
        );
    }

    /**
     * Labels of several shipments in one PDF
     *
     * @since    2.0.0
     * @param    array     $shipments    Shipments
     * @param    string    $format       A4 or A6
     * @return   string|WP_Error    PDF bytes
     */
    public static function labels($shipments, $format) {
        // One AWB without number makes the API refuse the whole file
        $printable = array_filter($shipments, array(__CLASS__, 'is_printable'));
        if (!$printable) {
            return new WP_Error('europarcelcomwc_no_label', __('None of the chosen orders has a label to print.', 'europarcel-com'), array('status' => 404));
        }
        $pdf = EuroParcelComWC_Api::pdf('orders/labels', array('order_ids' => array_values(wp_list_pluck($printable, 'eawb_order_id')), 'format' => $format === 'A4' ? 'A4' : 'A6'), 90);
        if (!is_wp_error($pdf)) {
            foreach ($printable as $shipment) {
                EuroParcelComWC_Shipments::update($shipment['id'], array('printed_at' => current_time('mysql', true)));
            }
        }
        return $pdf;
    }

    /**
     * Whether a shipment has a label
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    public static function is_printable($shipment) {
        return $shipment['awb'] !== '' && !in_array($shipment['step'], array(EuroParcelComWC_Status::CANCELLED, EuroParcelComWC_Status::STOPPED), true);
    }

    /**
     * Whether the cancellation of a shipment can still be asked for
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    public static function is_cancellable($shipment) {
        return EuroParcelComWC_Status::is_cancellable($shipment['step']) && time() - strtotime($shipment['created_at'] . ' UTC') < self::CANCEL_SECONDS;
    }

    /**
     * The request of an order whose answer is not known yet
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array|null
     */
    public static function attempt($order) {
        $attempt = $order->get_meta(self::ATTEMPT_META);
        return is_array($attempt) && !empty($attempt['at']) ? $attempt : null;
    }

    /**
     * Whether the AWB of an order is being made right now, by another tab, by a colleague or by the shop itself
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   bool
     */
    public static function is_making($order_id) {
        global $wpdb;
        // Written past the options API, so it is read in the same way
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s AND option_value >= %d", 'europarcelcomwc_lock_' . (int) $order_id, time() - self::LOCK_SECONDS));
    }

    /**
     * Forget the request of an order
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    bool        $save     Save now, or let the caller save
     */
    private static function end_attempt($order, $save = true) {
        $order->delete_meta_data(self::ATTEMPT_META);
        as_unschedule_action(self::CHECK_HOOK, array($order->get_id()), 'europarcel-com');
        if ($save) {
            $order->save_meta_data();
        }
    }

    /**
     * Keep on the order the AWB numbers that stand, where exports and other plugins can read them
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    public static function write_awb_meta($order) {
        $numbers = array();
        foreach (EuroParcelComWC_Shipments::for_order($order->get_id()) as $shipment) {
            if ($shipment['awb'] !== '' && EuroParcelComWC_Shipments::is_active($shipment) && $shipment['step'] !== EuroParcelComWC_Status::STOPPED) {
                $numbers[] = $shipment['awb'];
            }
        }
        if ($numbers) {
            $order->update_meta_data(self::AWB_META, implode(', ', array_reverse($numbers)));
        } else {
            $order->delete_meta_data(self::AWB_META);
        }
        $order->save_meta_data();
    }

    /**
     * AWB number, empty for the word the API uses when there is none
     *
     * @since    2.0.0
     * @param    string|null    $awb    AWB from the API
     * @return   string
     */
    public static function awb_number($awb) {
        $awb = sanitize_text_field((string) $awb);
        return $awb === 'NEGENERAT' ? '' : $awb;
    }

    /**
     * Amount in RON as text
     *
     * @since    2.0.0
     * @param    float    $amount    Amount
     * @return   string
     */
    public static function ron($amount) {
        /* translators: %s: amount in Romanian lei */
        return sprintf(__('%s lei', 'europarcel-com'), number_format_i18n((float) $amount, 2));
    }

    /**
     * What the user reads while it is not known if the AWB was made
     *
     * @since    2.0.0
     * @param    bool    $ambiguous    More than one AWB fits, so the user has to choose
     * @return   WP_Error
     */
    private static function checking_error($ambiguous = false) {
        $message = $ambiguous
            ? __('Several AWBs made on eawb.ro in the same minute fit this order. Look there and link the right one by its number.', 'europarcel-com')
            : __('We do not know yet if the AWB was made. We are checking, do not make another one.', 'europarcel-com');
        return new WP_Error('europarcelcomwc_checking', $message, array('status' => 409));
    }

    /**
     * Take a lock that only one request can hold; it is given up after five minutes if the server died
     *
     * @since    2.0.0
     * @param    string    $name    Option name
     * @return   bool
     */
    private static function lock($name) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- the options API cannot insert only when missing, which is what makes this a lock.
        $taken = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, time()));
        if (!$taken) {
            $taken = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value < %d", time(), $name, time() - self::LOCK_SECONDS));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        wp_cache_delete($name, 'options');
        return (bool) $taken;
    }
}
