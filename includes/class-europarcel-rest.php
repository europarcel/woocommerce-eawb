<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST routes behind the eAWB screens
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel REST Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Rest {

    const SPACE = 'europarcel-com/v1';

    /** Orders older than this are not proposed for shipping: many shops never close them */
    const READY_DAYS = 30;
    const READY_LIMIT = 100;

    /**
     * Register the routes
     *
     * @since    2.0.0
     */
    public static function register() {
        $order = '/orders/(?P<id>\d+)';
        $shipment = '/shipments/(?P<id>\d+)';
        $view = array('EuroParcelComWC_Access', 'can_view');
        $ship = array('EuroParcelComWC_Access', 'can_spend');
        $manage = array('EuroParcelComWC_Access', 'can_manage');
        $change = array('EuroParcelComWC_Access', 'can_change');
        // The lockers are chosen for orders, and in the settings also before AWBs are made here
        $view_or_manage = function () {
            return EuroParcelComWC_Access::can_view() || EuroParcelComWC_Access::can_manage();
        };
        $routes = array(
            array('POST', $order, 'order', $view),
            array('POST', $order . '/save', 'save_order', $view),
            array('POST', $order . '/extras', 'extras', $ship),
            array('POST', $order . '/shipments', 'create', $ship),
            array('POST', $order . '/link', 'link', $ship),
            array('POST', $order . '/check', 'check', $ship),
            array('POST', $order . '/not-made', 'not_made', $ship),
            array('POST', $order . '/skip', 'skip', $ship),
            array('POST', $order . '/run', 'run_queued', $ship),
            array('POST', $shipment . '/cancel', 'cancel', $ship),
            array('POST', $shipment . '/retry', 'retry', $ship),
            array('POST', $shipment . '/refresh', 'refresh', $view),
            array('POST', $shipment . '/unlink', 'unlink', $ship),
            array('POST', $shipment . '/email', 'email', $view),
            array('GET', '/shipments', 'shipments', $view),
            array('POST', '/shipments/labels', 'labels', $view),
            array('GET', '/ready', 'ready', $view),
            array('GET', '/today', 'today', $view),
            array('GET', '/find', 'find', $view),
            array('GET', '/money', 'money', $ship),
            array('GET', '/results', 'results', $ship),
            array('POST', '/queue', 'queue', $ship),
            array('GET', '/account', 'account', $view),
            array('GET', '/localities', 'localities', $view),
            array('GET', '/lockers', 'lockers', $view_or_manage),
            array('GET', '/settings', 'settings', $manage),
            array('POST', '/settings', 'save_settings', $change),
            array('POST', '/settings/preview', 'preview', $manage),
            array('POST', '/connect', 'connect', $change),
            array('POST', '/disconnect', 'disconnect', $change),
            array('POST', '/confirm-site', 'confirm_site', $change),
        );
        foreach ($routes as $route) {
            register_rest_route(self::SPACE, $route[1], array(
                'methods' => $route[0],
                'callback' => array(__CLASS__, $route[2]),
                'permission_callback' => $route[3],
            ));
        }
    }

    /**
     * The order of a request
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    Request
     * @return   WC_Order|WP_Error
     */
    private static function find_order($request) {
        $order = wc_get_order(absint($request['id']));
        return $order instanceof WC_Order ? $order : new WP_Error('europarcelcomwc_no_order', __('The order does not exist any more.', 'europarcel-com'), array('status' => 404));
    }

    /**
     * The shipment of a request
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    Request
     * @return   array|WP_Error
     */
    private static function find_shipment($request) {
        $shipment = EuroParcelComWC_Shipments::find(absint($request['id']));
        return $shipment ? $shipment : new WP_Error('europarcelcomwc_no_shipment', __('The AWB is not in the shop any more.', 'europarcel-com'), array('status' => 404));
    }

    /**
     * An order with its draft and offers; changes are tried without being saved
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, changes, quotes, listed (it comes from the list, where the AWBs made on eawb.ro were looked for)
     * @return   array|WP_Error
     */
    public static function order($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $changes = (array) $request->get_param('changes');
        // Opened for the first time: the AWB may already be made on eawb.ro
        if (!$changes && !$request->get_param('listed') && !EuroParcelComWC_Shipments::for_order($order->get_id()) && EuroParcelComWC_Awb::discover(array($order))) {
            $order = wc_get_order($order->get_id());
        }
        // Its price is paid at this moment by somebody else, so nobody has to see it now
        $is_making = EuroParcelComWC_Awb::is_making($order->get_id());
        $view = self::order_view($order, $changes, !$is_making && $request->get_param('quotes') !== false);
        $view['making'] = $is_making;
        if (EuroParcelComWC_Access::can_ship()) {
            if ($view['queue'] && $view['quotes'] && EuroParcelComWC_Queue::is_price_back($view['queue'], $view['quotes'])) {
                $view['queue'] = null;
                EuroParcelComWC_Queue::forget_failed($order);
            } elseif ($view['shipments']) {
                // An order that has an AWB waits for nothing: that another one was not made is said once
                EuroParcelComWC_Queue::forget_failed($order);
            }
        }
        $view['account'] = self::account_view();
        return $view;
    }

    /**
     * An order as the one who asks may see it
     *
     * Only the answer with the prices tells that a town or a locker is wrong, so they are read for everybody; a colleague who cannot pay sees only what has to be corrected.
     *
     * @since    2.0.0
     * @param    WC_Order    $order          Order
     * @param    array       $changes        Changes tried without being saved
     * @param    bool        $with_quotes    Whether the prices are read
     * @return   array
     */
    private static function order_view($order, $changes, $with_quotes) {
        $view = EuroParcelComWC_Views::order($order, $changes, $with_quotes);
        if (!EuroParcelComWC_Access::can_ship()) {
            $view['quotes'] = null;
            // Why an AWB was not made can be the price or the wallet
            if ($view['queue'] && $view['queue']['state'] === 'failed') {
                $view['queue'] = null;
            }
            if ($view['quotes_error'] && empty($view['quotes_error']['fields'])) {
                $view['quotes_error'] = null;
            }
        }
        return $view;
    }

    /**
     * Keep the changes of the draft on the order
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, changes
     * @return   array|WP_Error
     */
    public static function save_order($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $changes = (array) $request->get_param('changes');
        if (!EuroParcelComWC_Access::can_ship()) {
            // A colleague without the right to pay can still correct where the parcel goes
            $changes = array_intersect_key($changes, array('address' => 1));
            if (!$changes) {
                return new WP_Error('europarcelcomwc_only_address', __('You can correct the address. For the rest, ask a colleague who can make AWBs.', 'europarcel-com'), array('status' => 403));
            }
        }
        EuroParcelComWC_Draft::save_changes($order, $changes);
        if (EuroParcelComWC_Queue::state($order)) {
            EuroParcelComWC_Queue::clear($order);
        }
        return self::order_view(wc_get_order($order->get_id()), array(), true);
    }

    /**
     * What each extra option would cost: eAWB tells only totals, so each option is priced with it turned the other way
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, changes
     * @return   array|WP_Error     option => offer key => total price
     */
    public static function extras($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $changes = EuroParcelComWC_Draft::next_parcel($order, (array) $request->get_param('changes'));
        $draft = EuroParcelComWC_Draft::for_order($order, $changes);
        if (EuroParcelComWC_Draft::errors($draft) || $draft['address']['country_code'] !== 'RO') {
            return (object) array();
        }
        $insured = EuroParcelComWC_Draft::total_ron($order);
        $turned = array('insurance_amount' => $draft['insurance_amount'] > 0 ? 0 : (float) $insured);
        if ($draft['delivery']['type'] !== 'locker') {
            $turned['open_package'] = !$draft['open_package'];
            $turned['return_documents'] = !$draft['return_documents'];
        }
        $prices = array();
        foreach ($turned as $option => $value) {
            $quotes = EuroParcelComWC_Quotes::for_draft(EuroParcelComWC_Draft::for_order($order, array($option => $value) + $changes), $order);
            if (!is_wp_error($quotes)) {
                $prices[$option] = (object) wp_list_pluck($quotes['offers'], 'price', 'key');
            }
        }
        return (object) $prices;
    }

    /**
     * Make the AWB of an order
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, changes, offer, price, another, known
     * @return   array|WP_Error
     */
    public static function create($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $another = rest_sanitize_boolean($request->get_param('another'));
        $price = $request->get_param('price');
        if (!is_numeric($price)) {
            return self::no_price();
        }
        $result = EuroParcelComWC_Awb::create($order, array(
            'changes' => (array) $request->get_param('changes'),
            'offer' => sanitize_text_field((string) $request->get_param('offer')),
            'expected_price' => (float) $price,
            'another' => $another,
            'known' => array_map('absint', (array) $request->get_param('known')),
        ));
        return is_wp_error($result) ? $result : self::after($order->get_id());
    }

    /**
     * Nothing is paid without the price that was shown on the button
     *
     * @since    2.0.0
     * @return   WP_Error
     */
    private static function no_price() {
        return new WP_Error('europarcelcomwc_no_price', __('The price that was shown is missing, so nothing was paid. Reload the page and try again.', 'europarcel-com'), array('status' => 400));
    }

    /**
     * What the order box shows after something was done
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   array|WP_Error
     */
    private static function after($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('europarcelcomwc_no_order', __('The order was deleted meanwhile. If its AWB was made, you find it in the list of shipments.', 'europarcel-com'), array('status' => 404));
        }
        $view = EuroParcelComWC_Views::order($order, array(), !EuroParcelComWC_Shipments::for_order($order_id));
        $view['account'] = self::account_view();
        return $view;
    }

    /**
     * Link an AWB made on eawb.ro
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, awb
     * @return   array|WP_Error
     */
    public static function link($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $result = EuroParcelComWC_Awb::link($order, sanitize_text_field((string) $request->get_param('awb')));
        return is_wp_error($result) ? $result : self::after($order->get_id());
    }

    /**
     * Ask what happened to a request without an answer
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function check($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $result = EuroParcelComWC_Awb::check_attempt($order);
        return is_wp_error($result) ? $result : self::after($order->get_id());
    }

    /**
     * The owner says that the AWB of an unanswered request was not made
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function not_made($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $found = EuroParcelComWC_Awb::drop_attempt($order);
        return is_wp_error($found) ? $found : self::after($order->get_id());
    }

    /**
     * Take an order out of the "to ship" list, or put it back
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id, skip
     * @return   array|WP_Error
     */
    public static function skip($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        if (rest_sanitize_boolean($request->get_param('skip'))) {
            $order->update_meta_data(EuroParcelComWC_Awb::SKIP_META, 'yes');
            EuroParcelComWC_Queue::clear($order);
        } else {
            $order->delete_meta_data(EuroParcelComWC_Awb::SKIP_META);
        }
        $order->save_meta_data();
        return array('ok' => true);
    }

    /**
     * Cancel an AWB
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function cancel($request) {
        $shipment = self::find_shipment($request);
        if (is_wp_error($shipment)) {
            return $shipment;
        }
        $result = EuroParcelComWC_Awb::cancel($shipment);
        if (is_wp_error($result)) {
            return $result;
        }
        return array('result' => $result['result'], 'price' => $shipment['price'], 'shipment' => EuroParcelComWC_Views::shipment($result['shipment'], self::order_of($shipment)), 'account' => self::account_view());
    }

    /**
     * Read the status of a shipment now
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function refresh($request) {
        $shipment = self::find_shipment($request);
        if (is_wp_error($shipment)) {
            return $shipment;
        }
        $refreshed = EuroParcelComWC_Tracking::refresh(array($shipment));
        return array('shipment' => EuroParcelComWC_Views::shipment($refreshed[0], self::order_of($shipment)));
    }

    /**
     * Ask the courier again for the number of a paid AWB
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function retry($request) {
        $shipment = self::find_shipment($request);
        if (is_wp_error($shipment)) {
            return $shipment;
        }
        if ($shipment['step'] !== EuroParcelComWC_Status::PENDING) {
            return self::refresh($request);
        }
        $result = EuroParcelComWC_Awb::retry($shipment);
        return is_wp_error($result) ? $result : array('shipment' => EuroParcelComWC_Views::shipment($result, self::order_of($shipment)));
    }

    /**
     * Send the tracking e-mail to the customer now
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function email($request) {
        $shipment = self::find_shipment($request);
        if (is_wp_error($shipment)) {
            return $shipment;
        }
        $order = self::order_of($shipment);
        $sent = $order ? EuroParcelComWC_Customer_Tracking::send_now($shipment, $order) : new WP_Error('europarcelcomwc_no_order', __('The order does not exist any more.', 'europarcel-com'), array('status' => 404));
        return is_wp_error($sent) ? $sent : array('email' => $order->get_billing_email());
    }

    /**
     * Forget an AWB linked by hand to the wrong order; the AWB itself is not touched
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function unlink($request) {
        $shipment = self::find_shipment($request);
        if (is_wp_error($shipment)) {
            return $shipment;
        }
        if ($shipment['source'] !== 'eawb') {
            return new WP_Error('europarcelcomwc_not_linked', __('Only an AWB made on eawb.ro can be taken off the order. Cancel this one instead.', 'europarcel-com'), array('status' => 400));
        }
        EuroParcelComWC_Fulfillments::cancelled($shipment);
        EuroParcelComWC_Shipments::delete($shipment['id']);
        $order = self::order_of($shipment);
        if (!$order) {
            return array('ok' => true);
        }
        EuroParcelComWC_Awb::write_awb_meta($order);
        /* translators: %s: AWB number */
        $order->add_order_note(sprintf(__('eAWB: the AWB %s was taken off this order.', 'europarcel-com'), $shipment['awb']), 0, true);
        return self::after($order->get_id());
    }

    /**
     * Order of a shipment, null when it was deleted
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   WC_Order|null
     */
    private static function order_of($shipment) {
        $order = wc_get_order($shipment['order_id']);
        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * A page of shipments
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    group, search, page
     * @return   array
     */
    public static function shipments($request) {
        $groups = self::groups();
        $group = (string) $request->get_param('group');
        $search = sanitize_text_field((string) $request->get_param('search'));
        $found = EuroParcelComWC_Shipments::query(array(
            'steps' => isset($groups[$group]) ? $groups[$group] : array(),
            'search' => $search,
            'order_ids' => $search !== '' ? self::orders_like($search) : array(),
            'page' => max(1, absint($request->get_param('page'))),
            'per_page' => 25,
        ));
        $counts = EuroParcelComWC_Shipments::counts();
        return array(
            'items' => array_map(function ($shipment) {
                return EuroParcelComWC_Views::shipment($shipment, self::order_of($shipment));
            }, $found['items']),
            'total' => $found['total'],
            // Those with a label on all the pages, to be printed together
            'printable' => self::printable(isset($groups[$group]) ? $groups[$group] : array()),
            'pages' => (int) ceil($found['total'] / 25),
            'counts' => array_map(function ($steps) use ($counts) {
                return array_sum(array_intersect_key($counts, array_flip($steps)));
            }, $groups),
        );
    }

    /**
     * Shipments of a group whose label can be printed, newest first
     *
     * @since    2.0.0
     * @param    array    $steps    Steps of the group, empty for all
     * @return   array    Shipment ids
     */
    private static function printable($steps) {
        $found = EuroParcelComWC_Shipments::where($steps ? array(EuroParcelComWC_Shipments::in('step', $steps) => $steps) : array('id > %d' => 0));
        return array_values(wp_list_pluck(array_filter($found, array('EuroParcelComWC_Awb', 'is_printable')), 'id'));
    }

    /**
     * Orders that fit what was typed in the search: a number, or words of the customer's name in any order
     *
     * @since    2.0.0
     * @param    string    $search    Text
     * @return   array     Order ids
     */
    public static function orders_like($search) {
        // Plugins with their own order numbers answer this filter of WooCommerce
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of WooCommerce.
        $ids = array(absint(apply_filters('woocommerce_shortcode_order_tracking_order_id', ltrim($search, '#'))));
        if (preg_match('/^[\p{L}\s\'.-]{3,}$/u', $search)) {
            $named = null;
            foreach (array_slice(preg_split('/\s+/u', trim($search)), 0, 4) as $word) {
                $found = array_map('absint', (array) wc_order_search($word));
                $named = $named === null ? $found : array_intersect($named, $found);
            }
            $ids = array_merge($ids, array_slice($named, 0, 500));
        }
        return array_values(array_unique(array_filter(array_map('absint', $ids))));
    }

    /**
     * How the shipments screen groups the steps
     *
     * @since    2.0.0
     * @return   array    group => steps
     */
    public static function groups() {
        return array(
            'ready' => array(EuroParcelComWC_Status::CREATED),
            'moving' => array(EuroParcelComWC_Status::PICKED, EuroParcelComWC_Status::TRANSIT, EuroParcelComWC_Status::DELIVERY),
            'locker' => array(EuroParcelComWC_Status::LOCKER),
            'attention' => array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::PROBLEM, EuroParcelComWC_Status::RETURNED, EuroParcelComWC_Status::LOST, EuroParcelComWC_Status::EXPIRED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED),
            'delivered' => array(EuroParcelComWC_Status::DELIVERED),
            'cancelled' => array(EuroParcelComWC_Status::CANCELLED),
        );
    }

    /**
     * Link to one PDF with the labels of several orders or shipments
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    ids (shipments)
     * @return   array|WP_Error
     */
    public static function labels($request) {
        $printable = array_filter(EuroParcelComWC_Shipments::find_many(array_slice((array) $request->get_param('ids'), 0, 100)), array('EuroParcelComWC_Awb', 'is_printable'));
        if (!$printable) {
            return new WP_Error('europarcelcomwc_no_label', __('None of the chosen orders has a label to print.', 'europarcel-com'), array('status' => 404));
        }
        return array('url' => EuroParcelComWC_Views::label_url(wp_list_pluck($printable, 'id')), 'count' => count($printable));
    }

    /**
     * Orders that wait for an AWB, without prices, oldest first
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    ids (only these orders, when the user came from the orders list)
     * @return   array    orders, more (whether others wait too), have_awb, account
     */
    public static function ready($request) {
        $chosen = array_values(array_unique(array_filter(array_map('absint', explode(',', (string) $request->get_param('ids'))))));
        $statuses = (array) EuroParcelComWC_Settings::get('ready_statuses');
        $all = $chosen;
        if (!$chosen && $statuses) {
            $find = function ($dates, $direction) use ($statuses) {
                return wc_get_orders(array('type' => 'shop_order', 'limit' => -1, 'return' => 'ids', 'status' => $statuses, 'date_created' => $dates, 'orderby' => 'date', 'order' => $direction));
            };
            $first = time() - self::READY_DAYS * DAY_IN_SECONDS;
            $since = max($first, (int) get_option(EuroParcelComWC_Settings::SINCE_OPTION, 0));
            // Those that wait for the longest come first. Orders from before AWBs were made here may have left already, so they do not take the place of the others.
            $all = array_merge($find('>=' . $since, 'ASC'), $since > $first ? $find($first . '...' . ($since - 1), 'DESC') : array());
        }
        // Those that have an AWB are left out first, so a shop that never closes its orders still sees the ones that wait
        $waiting = array_values(array_diff($all, EuroParcelComWC_Shipments::with_awb($all)));
        $have_awb = count($all) - count($waiting);
        $picked = array();
        $more = false;
        foreach (array_chunk($waiting, self::READY_LIMIT) as $part) {
            $orders = array_filter(self::orders_of($part), function ($order) use ($chosen) {
                return ($chosen || !$order->get_meta(EuroParcelComWC_Awb::SKIP_META)) && EuroParcelComWC_Draft::needs_shipping($order);
            });
            if (EuroParcelComWC_Awb::discover(array_diff_key($orders, EuroParcelComWC_Shipments::for_orders($part)))) {
                $found = array_flip(EuroParcelComWC_Shipments::with_awb($part));
                $have_awb += count($found);
                $orders = array_diff_key($orders, $found);
            }
            $more = count($picked) + count($orders) > self::READY_LIMIT;
            $picked = array_merge($picked, array_slice($orders, 0, self::READY_LIMIT - count($picked)));
            if ($more) {
                break;
            }
        }
        usort($picked, function ($a, $b) {
            return array($a->get_date_created(), $a->get_id()) <=> array($b->get_date_created(), $b->get_id());
        });
        $rows = array_map(function ($order) {
            return self::order_view($order, array(), false);
        }, $picked);
        if ($rows && EuroParcelComWC_Access::can_ship()) {
            // The page asks for several prices at once, and each of them needs the addresses of the account
            EuroParcelComWC_Account::addresses('shipping');
            EuroParcelComWC_Account::addresses('billing');
        }
        return array('orders' => $rows, 'more' => $more, 'have_awb' => $have_awb, 'account' => self::account_view());
    }

    /**
     * Several orders read at once
     *
     * @since    2.0.0
     * @param    array    $order_ids    Order ids
     * @return   array    order id => WC_Order, in the same order
     */
    private static function orders_of($order_ids) {
        $orders = array_fill_keys($order_ids, null);
        foreach (wc_get_orders(array('type' => 'shop_order', 'limit' => -1, 'post__in' => $order_ids, 'status' => array_keys(wc_get_order_statuses()))) as $order) {
            $orders[$order->get_id()] = $order;
        }
        return array_filter($orders);
    }

    /**
     * What the page shows first
     *
     * @since    2.0.0
     * @return   array
     */
    public static function today() {
        return EuroParcelComWC_Desk::today() + array('account' => self::account_view());
    }

    /**
     * Orders and AWBs that fit a text
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    search
     * @return   array
     */
    public static function find($request) {
        $search = trim(sanitize_text_field((string) $request->get_param('search')));
        return array('found' => mb_strlen(ltrim($search, '#')) < 2 ? array() : EuroParcelComWC_Desk::find($search));
    }

    /**
     * The cash on delivery: read from eAWB, then as the shop has it
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    fresh, only_sums
     * @return   array
     */
    public static function money($request) {
        $error = EuroParcelComWC_Money::read(rest_sanitize_boolean($request->get_param('fresh')));
        $answer = array('sums' => EuroParcelComWC_Money::summary(), 'error' => $error ? EuroParcelComWC_Views::error($error) : null);
        if (rest_sanitize_boolean($request->get_param('only_sums'))) {
            return $answer;
        }
        $payouts = EuroParcelComWC_Money::payouts();
        return $answer + array('parcels' => EuroParcelComWC_Money::parcels(), 'payouts' => is_wp_error($payouts) ? array() : $payouts, 'account' => self::account_view());
    }

    /**
     * The parcels of a month in figures
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    month (Y-m)
     * @return   array
     */
    public static function results($request) {
        return EuroParcelComWC_Money::month((string) $request->get_param('month'));
    }

    /**
     * Put several orders in line; the page then runs them one by one
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    orders: list of id, offer, price
     * @return   array|WP_Error
     */
    public static function queue($request) {
        if (!EuroParcelComWC_Settings::is_full()) {
            return new WP_Error('europarcelcomwc_off', __('Making AWBs in WooCommerce is turned off in the eAWB settings.', 'europarcel-com'), array('status' => 403));
        }
        $added = array();
        $items = array_slice((array) $request->get_param('orders'), 0, self::READY_LIMIT);
        foreach ($items as $item) {
            if (!isset($item['price']) || !is_numeric($item['price'])) {
                return self::no_price();
            }
        }
        foreach ($items as $place => $item) {
            $order = isset($item['id']) ? wc_get_order(absint($item['id'])) : null;
            if ($order instanceof WC_Order) {
                EuroParcelComWC_Queue::add($order, sanitize_text_field(isset($item['offer']) ? (string) $item['offer'] : ''), (float) $item['price'], (int) $place);
                $added[] = $order->get_id();
            }
        }
        return array('queued' => $added);
    }

    /**
     * Make the AWB of an order that waits in line
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    id
     * @return   array|WP_Error
     */
    public static function run_queued($request) {
        $order = self::find_order($request);
        if (is_wp_error($order)) {
            return $order;
        }
        $result = EuroParcelComWC_Queue::run($order->get_id());
        return is_wp_error($result) ? $result : self::after($order->get_id());
    }

    /**
     * The eAWB account
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    fresh
     * @return   array
     */
    public static function account($request) {
        return self::account_view(rest_sanitize_boolean($request->get_param('fresh')));
    }

    /**
     * The eAWB account as the screens read it
     *
     * @since    2.0.0
     * @param    bool    $fresh    Ask eAWB now
     * @return   array
     */
    public static function account_view($fresh = false) {
        if (EuroParcelComWC_Settings::api_key() === '') {
            return array('connected' => false, 'error' => null);
        }
        $account = EuroParcelComWC_Account::get($fresh);
        if (is_wp_error($account)) {
            return array('connected' => false, 'error' => EuroParcelComWC_Views::error($account));
        }
        if (!EuroParcelComWC_Access::can_ship()) {
            // How much money is in the wallet is for those who can spend it
            $account['balance'] = null;
        }
        return array('connected' => true, 'error' => null) + $account;
    }

    /**
     * Towns of a county
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    county (code)
     * @return   array|WP_Error    List of id, name
     */
    public static function localities($request) {
        $county = strtoupper(sanitize_key((string) $request->get_param('county')));
        if (!preg_match('/^[A-Z]{1,2}$/', $county)) {
            return array();
        }
        $cache = 'europarcelcomwc_loc_' . $county;
        $list = get_transient($cache);
        if (!is_array($list)) {
            $response = EuroParcelComWC_Api::get('locations/localities', array('country_code' => 'RO', 'county_code' => $county));
            if (is_wp_error($response)) {
                return $response;
            }
            $list = array();
            foreach ($response as $locality) {
                $list[] = array('id' => absint($locality['id']), 'name' => sanitize_text_field($locality['name']));
            }
            set_transient($cache, $list, WEEK_IN_SECONDS);
        }
        return $list;
    }

    /**
     * Lockers of a courier in a county
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    carrier_id, county (code), dropoff (only those where the shop can leave parcels)
     * @return   array|WP_Error    List of id, name, address, locality
     */
    public static function lockers($request) {
        $list = EuroParcelComWC_Lockers::in_county(absint($request->get_param('carrier_id')), strtoupper(sanitize_key((string) $request->get_param('county'))));
        if (is_wp_error($list) || !rest_sanitize_boolean($request->get_param('dropoff'))) {
            return $list;
        }
        return array_values(array_filter($list, function ($locker) {
            return $locker['dropoff'];
        }));
    }

    /**
     * Settings with everything the screen offers as a choice
     *
     * @since    2.0.0
     * @param    WP_REST_Request|null    $request    Set when the screen opens: the account is then read now
     * @return   array
     */
    public static function settings($request = null) {
        $account = self::account_view($request !== null);
        $addresses = array('shipping' => array(), 'billing' => array());
        if ($account['connected']) {
            foreach (array_keys($addresses) as $type) {
                $list = EuroParcelComWC_Account::addresses($type);
                $addresses[$type] = is_wp_error($list) ? array() : $list;
            }
        }
        $statuses = array();
        foreach (wc_get_order_statuses() as $status => $label) {
            $statuses[] = array('value' => EuroParcelComWC_Settings::bare_status($status), 'label' => html_entity_decode($label, ENT_QUOTES, 'UTF-8'));
        }
        $gateways = array();
        foreach (WC()->payment_gateways()->payment_gateways() as $gateway) {
            if ($gateway->enabled === 'yes' || $gateway->id === 'cod') {
                $gateways[] = array('value' => $gateway->id, 'label' => html_entity_decode(wp_strip_all_tags($gateway->get_title() !== '' ? $gateway->get_title() : $gateway->get_method_title()), ENT_QUOTES, 'UTF-8'));
            }
        }
        $roles = array();
        foreach (EuroParcelComWC_Access::roles() as $role => $name) {
            $roles[] = array('value' => $role, 'label' => $name);
        }
        $key = EuroParcelComWC_Settings::api_key();
        return array(
            'settings' => EuroParcelComWC_Settings::all() + array('shop_writes' => EuroParcelComWC_Settings::is_full() && EuroParcelComWC_Customer_Tracking::shop_writes()),
            'account' => $account,
            'addresses' => $addresses,
            'used_addresses' => array_map(function ($type) use ($account) {
                $address_id = $account['connected'] ? EuroParcelComWC_Account::address_id($type) : 0;
                return is_wp_error($address_id) ? 0 : $address_id;
            }, array('shipping' => 'shipping', 'billing' => 'billing')),
            'statuses' => $statuses,
            'gateways' => $gateways,
            'roles' => $roles,
            'can_set_roles' => current_user_can('manage_options'),
            'can_ship' => EuroParcelComWC_Access::can_ship(),
            'can_change' => EuroParcelComWC_Access::can_change(),
            'key_hint' => $key !== '' ? substr($key, -4) : '',
            'key_locked' => defined('EUROPARCELCOM_WC_API_KEY') && EUROPARCELCOM_WC_API_KEY,
            'same_site' => EuroParcelComWC_Settings::is_same_site(),
            'checkout' => EuroParcelComWC_Lockers::checkout_state(),
            'phone_hidden' => get_option('woocommerce_checkout_phone_field') === 'hidden',
            'zones_url' => admin_url('admin.php?page=wc-settings&tab=shipping'),
            'emails_url' => admin_url('admin.php?page=wc-settings&tab=email'),
        );
    }

    /**
     * How the shop looks to its customers with settings that are not saved yet
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    settings
     * @return   array
     */
    public static function preview($request) {
        return EuroParcelComWC_Buyer::preview((array) $request->get_param('settings'));
    }

    /**
     * Save settings
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    settings
     * @return   array
     */
    public static function save_settings($request) {
        $settings = (array) $request->get_param('settings');
        EuroParcelComWC_Settings::update($settings);
        if (!empty($settings['customer_tracking']) || (EuroParcelComWC_Settings::is_full() && EuroParcelComWC_Settings::get('customer_tracking') && isset($settings['mode']))) {
            EuroParcelComWC_Tracking_Page::ensure_page();
        }
        if (isset($settings['shop_writes'])) {
            EuroParcelComWC_Customer_Tracking::set_shop_writes(rest_sanitize_boolean($settings['shop_writes']));
        }
        return self::settings();
    }

    /**
     * Check a key and connect the shop with it
     *
     * @since    2.0.0
     * @param    WP_REST_Request    $request    key
     * @return   array|WP_Error
     */
    public static function connect($request) {
        $key = trim(sanitize_text_field((string) $request->get_param('key')));
        $profile = $key === '' ? new WP_Error('europarcelcomwc_no_key', __('Paste the API key first.', 'europarcel-com'), array('status' => 400)) : EuroParcelComWC_Api::profile_of($key);
        if (is_wp_error($profile)) {
            return $profile;
        }
        EuroParcelComWC_Settings::set_api_key($key);
        EuroParcelComWC_Tracking::resume();
        return self::settings();
    }

    /**
     * Forget the key saved here
     *
     * @since    2.0.0
     * @return   array
     */
    public static function disconnect() {
        EuroParcelComWC_Settings::set_api_key('');
        return self::settings();
    }

    /**
     * The shop really moved to a new address
     *
     * @since    2.0.0
     * @return   array
     */
    public static function confirm_site() {
        EuroParcelComWC_Settings::confirm_site();
        EuroParcelComWC_Tracking::resume();
        return self::settings();
    }
}
