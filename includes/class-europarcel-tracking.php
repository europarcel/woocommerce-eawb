<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Brings the courier statuses into WooCommerce and acts on their changes
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Tracking Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Tracking {

    const SYNC_HOOK = 'europarcelcomwc_sync';
    const SYNC_SECONDS = 1800;
    const BATCH = 100;

    /** Transient: it was checked lately that open parcels are followed */
    const RESUMED = 'europarcelcomwc_resumed';

    /** Shipments read one by one in a run: only the full order says that an AWB was cancelled on eawb.ro */
    const SINGLE_READS = 20;

    /** Option: the last shipment read one by one, so the next run goes on after it */
    const SINGLE_OPTION = 'europarcelcomwc_last_single';

    /** eAWB status: the customer takes the parcel from the courier */
    const WAITS_FOR_CUSTOMER = 44;

    /**
     * Tracking page of an AWB
     *
     * @since    2.0.0
     * @param    string    $awb    AWB number
     * @return   string
     */
    public static function url($awb) {
        return 'https://www.eawb.ro/tracking?awb=' . rawurlencode($awb);
    }

    /**
     * Keep the statuses coming while some parcel is moving, and stop when none is
     *
     * @since    2.0.0
     */
    public static function schedule() {
        if (!as_has_scheduled_action(self::SYNC_HOOK, array(), 'europarcel-com')) {
            as_schedule_recurring_action(time() + self::SYNC_SECONDS, self::SYNC_SECONDS, self::SYNC_HOOK, array(), 'europarcel-com');
        }
    }

    /**
     * Start the checks again when parcels are moving and nothing follows them: after the plugin was turned off, the key
     * was changed or the shop got another address
     *
     * @since    2.0.0
     */
    public static function resume() {
        if (EuroParcelComWC_Settings::is_full() && EuroParcelComWC_Settings::is_same_site() && EuroParcelComWC_Shipments::has_open()) {
            self::schedule();
        }
    }

    /**
     * The same, looked at once an hour while somebody works in the admin
     *
     * @since    2.0.0
     */
    public static function resume_hourly() {
        if (!get_transient(self::RESUMED)) {
            set_transient(self::RESUMED, 1, HOUR_IN_SECONDS);
            self::resume();
            EuroParcelComWC_Queue::resume();
        }
    }

    /**
     * The scheduled run
     *
     * @since    2.0.0
     */
    public static function sync() {
        if (EuroParcelComWC_Settings::api_key() === '' || !EuroParcelComWC_Settings::is_same_site() || !EuroParcelComWC_Shipments::has_open()) {
            as_unschedule_all_actions(self::SYNC_HOOK, array(), 'europarcel-com');
            return;
        }
        for ($run = 0; $run < 5; $run++) {
            $shipments = EuroParcelComWC_Shipments::to_sync(self::BATCH, self::SYNC_SECONDS - 300);
            if (!$shipments) {
                return;
            }
            $answers = true;
            self::refresh($shipments, $answers);
            if (!$answers || count($shipments) < self::BATCH) {
                return;
            }
        }
    }

    /**
     * Read the statuses of some shipments now
     *
     * @since    2.0.0
     * @param    array    $shipments    Shipments
     * @param    bool     $answers      Set to false when eAWB did not answer: the rest is left for the next run
     * @return   array    The same shipments, updated
     */
    public static function refresh($shipments, &$answers = true) {
        $single = self::single_reads($shipments);
        $batch = array();
        foreach ($shipments as $shipment) {
            // A cancelled AWB stays cancelled, whatever the courier still says about it
            if (!isset($single[$shipment['id']]) && $shipment['step'] !== EuroParcelComWC_Status::CANCELLED) {
                $batch[$shipment['eawb_order_id']] = $shipment;
            }
        }
        $updated = array();
        foreach ($single as $shipment) {
            $found = EuroParcelComWC_Api::get('orders/' . $shipment['eawb_order_id']);
            if (is_wp_error($found) && $found->get_error_code() === EuroParcelComWC_Api::NO_ANSWER) {
                $answers = false;
                return $shipments;
            }
            $updated[$shipment['id']] = is_wp_error($found) ? self::checked($shipment) : self::apply($shipment, $found);
        }
        foreach (self::read_batch($batch) as $eawb_order_id => $found) {
            $shipment = $batch[$eawb_order_id];
            $updated[$shipment['id']] = $found ? self::apply($shipment, $found) : self::checked($shipment);
        }
        return array_map(function ($shipment) use ($updated) {
            return isset($updated[$shipment['id']]) ? $updated[$shipment['id']] : $shipment;
        }, $shipments);
    }

    /**
     * The shipments that may have been cancelled on eawb.ro, a part of them at each run, in turn
     *
     * @since    2.0.0
     * @param    array    $shipments    Shipments
     * @return   array    id => shipment
     */
    private static function single_reads($shipments) {
        $single = array();
        foreach ($shipments as $shipment) {
            if (in_array($shipment['step'], array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::CREATED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED), true)) {
                $single[$shipment['id']] = $shipment;
            }
        }
        if (count($single) <= self::SINGLE_READS) {
            return $single;
        }
        ksort($single);
        $last = (int) get_option(self::SINGLE_OPTION, 0);
        $after = array_filter($single, function ($id) use ($last) {
            return $id > $last;
        }, ARRAY_FILTER_USE_KEY);
        $single = array_slice($after + $single, 0, self::SINGLE_READS, true);
        update_option(self::SINGLE_OPTION, array_keys($single)[count($single) - 1], false);
        return $single;
    }

    /**
     * Statuses of many shipments; one id that the API refuses does not hide the others
     *
     * @since    2.0.0
     * @param    array    $batch    eAWB order id => shipment
     * @return   array    eAWB order id => answer, null when it could not be read
     */
    private static function read_batch($batch) {
        if (!$batch) {
            return array();
        }
        $ids = array_map('intval', array_keys($batch));
        $response = EuroParcelComWC_Api::post('orders/track-by-order', array('order_ids' => $ids, 'language' => self::language()), 40);
        if (is_wp_error($response)) {
            $data = (array) $response->get_error_data();
            if (count($ids) === 1 || $response->get_error_code() === EuroParcelComWC_Api::NO_ANSWER || in_array(isset($data['status']) ? $data['status'] : 0, array(401, 429), true)) {
                return array_fill_keys($ids, null);
            }
            $half = (int) ceil(count($ids) / 2);
            return self::read_batch(array_slice($batch, 0, $half, true)) + self::read_batch(array_slice($batch, $half, null, true));
        }
        $read = array_fill_keys($ids, null);
        foreach ($response as $found) {
            if (is_array($found) && isset($found['order_id']) && array_key_exists((int) $found['order_id'], $read)) {
                $read[(int) $found['order_id']] = $found;
            }
        }
        return $read;
    }

    /**
     * Language of the status texts
     *
     * @since    2.0.0
     * @return   string    ro or en
     */
    private static function language() {
        return strpos(get_locale(), 'ro') === 0 ? 'ro' : 'en';
    }

    /**
     * Remember that a shipment was looked at, so the next run goes on with the others
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array
     */
    private static function checked($shipment) {
        return EuroParcelComWC_Shipments::update($shipment['id'], array('synced_at' => current_time('mysql', true)));
    }

    /**
     * Write what the API said about a shipment and act when its step changed
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @param    array    $found       Answer of the API
     * @return   array    The shipment
     */
    private static function apply($shipment, $found) {
        $order_status = isset($found['order_status']) ? $found['order_status'] : '';
        if (in_array($order_status, array('refunded', 'cancelled', 'canceled'), true)) {
            return EuroParcelComWC_Awb::mark_cancelled($shipment, wc_get_order($shipment['order_id']));
        }
        $status_id = isset($found['current_status_id']) ? (int) $found['current_status_id'] : 0;
        $awb = EuroParcelComWC_Awb::awb_number(isset($found['awb']) ? $found['awb'] : '');
        $step = $awb === '' && $shipment['awb'] === '' ? EuroParcelComWC_Status::PENDING : EuroParcelComWC_Status::from_eawb(max(1, $status_id));
        // The courier does not know about the request, so only its end changes this step
        if ($shipment['step'] === EuroParcelComWC_Status::CANCEL_ASKED && in_array($step, array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::CREATED, EuroParcelComWC_Status::STOPPED), true)) {
            $step = EuroParcelComWC_Status::CANCEL_ASKED;
        }
        $history = self::history(isset($found['history']) ? (array) $found['history'] : array(), $shipment['to_locker']);
        $data = array(
            'step' => $step,
            'status_id' => $status_id,
            // The words of the first two statuses are about the AWB, not about the parcel
            'status_text' => $status_id > 1 && isset($found['current_status_description']) ? self::words($status_id, $found['current_status_description'], $shipment['to_locker']) : '',
            'history' => $history,
            'synced_at' => current_time('mysql', true),
        );
        if ($awb !== '' && $awb !== $shipment['awb']) {
            $data['awb'] = $awb;
            $data['track_url'] = esc_url_raw(!empty($found['track_url']) ? (string) $found['track_url'] : self::url($awb));
        }
        if ($history) {
            $data['status_at'] = $history[0]['at'];
        }
        $before = $shipment;
        // Two requests can read the same news at the same time: only the one that writes it tells the customer
        $is_first = EuroParcelComWC_Shipments::move($before, $data);
        $shipment = EuroParcelComWC_Shipments::find($before['id']);
        if ($is_first && ($shipment['awb'] !== $before['awb'] || $shipment['step'] !== $before['step'])) {
            self::changed($shipment, $before);
        }
        return EuroParcelComWC_Shipments::find($shipment['id']);
    }

    /**
     * What eAWB says about a status
     *
     * Its words for a parcel that waits for the customer name the office of the courier, also when it is a locker.
     *
     * @since    2.0.0
     * @param    int       $status_id    eAWB status id
     * @param    string    $words        Words of eAWB
     * @param    bool      $to_locker    Whether the parcel goes to a locker
     * @return   string
     */
    private static function words($status_id, $words, $to_locker) {
        return (int) $status_id === self::WAITS_FOR_CUSTOMER && $to_locker ? __('The parcel waits in the locker', 'europarcel-com') : sanitize_text_field((string) $words);
    }

    /**
     * History as it is kept and shown, newest first
     *
     * @since    2.0.0
     * @param    array    $events       Events from the API
     * @param    bool     $to_locker    Whether the parcel goes to a locker
     * @return   array    List of at (UTC), step, text, place
     */
    private static function history($events, $to_locker) {
        $history = array();
        foreach ($events as $event) {
            $at = strtotime(isset($event['timestamp']) ? (string) $event['timestamp'] : '');
            if (!$at || empty($event['status_id'])) {
                continue;
            }
            $history[] = array(
                'at' => gmdate('Y-m-d H:i:s', $at),
                'step' => EuroParcelComWC_Status::from_eawb(isset($event['status_id']) ? $event['status_id'] : 0),
                'text' => self::words($event['status_id'], !empty($event['status_description']) ? $event['status_description'] : (isset($event['status']) ? $event['status'] : ''), $to_locker),
                'place' => sanitize_text_field(isset($event['location']) ? (string) $event['location'] : ''),
            );
        }
        usort($history, function ($a, $b) {
            return strcmp($b['at'], $a['at']);
        });
        return array_slice($history, 0, 50);
    }

    /**
     * A shipment moved: note on the order, status of the order, fulfillment and the rest of the shop
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment now
     * @param    array    $before      Shipment before
     */
    private static function changed($shipment, $before) {
        $order = wc_get_order($shipment['order_id']);
        if (!$order) {
            return;
        }
        if ($before['awb'] === '' && $shipment['awb'] !== '') {
            EuroParcelComWC_Awb::write_awb_meta($order);
            /* translators: 1: courier name, 2: AWB number */
            $order->add_order_note(sprintf(__('eAWB: %1$s gave the AWB number %2$s.', 'europarcel-com'), $shipment['carrier_name'], $shipment['awb']));
            $shipment = EuroParcelComWC_Fulfillments::created($order, $shipment);
        }
        if ($shipment['step'] !== $before['step']) {
            /* translators: 1: AWB number, 2: status */
            $order->add_order_note(sprintf(__('eAWB: AWB %1$s: %2$s.', 'europarcel-com'), $shipment['awb'], EuroParcelComWC_Status::label($shipment['step'], $shipment['status_id'])));
        }
        if ($shipment['step'] === EuroParcelComWC_Status::STOPPED) {
            EuroParcelComWC_Awb::write_awb_meta($order);
        }
        if (self::has_left($shipment['step']) && !self::has_left($before['step'])) {
            EuroParcelComWC_Fulfillments::shipped($shipment);
        }

        /**
         * Fires after the courier status of an AWB changed.
         *
         * @since 2.0.0
         * @param array    $shipment Shipment now, its step is one of the EuroParcelComWC_Status constants.
         * @param array    $before   Shipment before the change.
         * @param WC_Order $order    Order.
         */
        do_action('europarcelcomwc_shipment_updated', $shipment, $before, $order);

        self::move_order($order, $shipment, $before);
    }

    /**
     * Whether an order is finished or cancelled: a parcel does not open it again
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   bool
     */
    public static function is_closed($order) {
        return $order->has_status(array('completed', 'cancelled', 'refunded', 'failed', 'trash'));
    }

    /**
     * Change the status of the order, only when the owner asked for it in the settings
     *
     * @since    2.0.0
     * @param    WC_Order    $order       Order
     * @param    array       $shipment    Shipment now
     * @param    array       $before      Shipment before
     */
    private static function move_order($order, $shipment, $before) {
        if (self::is_closed($order)) {
            return;
        }
        $status = '';
        if ($shipment['step'] === EuroParcelComWC_Status::DELIVERED) {
            $open = array_filter(EuroParcelComWC_Shipments::for_order($order->get_id()), function ($other) {
                return EuroParcelComWC_Shipments::is_active($other) && $other['step'] !== EuroParcelComWC_Status::DELIVERED;
            });
            $status = $open ? '' : EuroParcelComWC_Settings::get('status_after_delivery');
        }
        // Also for a parcel first seen after the courier delivered it; one that came back or got lost is for the owner to decide
        if (!$status && self::has_left($shipment['step']) && !self::has_left($before['step']) && !in_array($shipment['step'], array(EuroParcelComWC_Status::RETURNED, EuroParcelComWC_Status::LOST), true)) {
            $status = EuroParcelComWC_Settings::get('status_after_pickup');
        }
        if ($status && !$order->has_status($status)) {
            $order->update_status($status, __('eAWB:', 'europarcel-com') . ' ');
        }
    }

    /**
     * Whether the parcel left the shop
     *
     * @since    2.0.0
     * @param    string    $step    Step
     * @return   bool
     */
    public static function has_left($step) {
        return !in_array($step, array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::CREATED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED, EuroParcelComWC_Status::CANCELLED, EuroParcelComWC_Status::EXPIRED), true);
    }
}
