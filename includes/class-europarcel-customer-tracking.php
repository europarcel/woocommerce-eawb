<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the customer sees about the parcel: on the order page, in My account and in the shop e-mails
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Customer Tracking Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Customer_Tracking {

    /** Kept in the notified column of an AWB: eAWB itself writes to the customer when the parcel leaves */
    const EAWB_WRITES = 'eawb';

    /** Shop e-mails that carry the tracking box when the order already has an AWB */
    const EMAILS = array('customer_processing_order', 'customer_completed_order', 'customer_invoice', 'customer_note', 'customer_partially_refunded_order');

    /**
     * Register the hooks
     *
     * @since    2.0.0
     */
    public static function register() {
        add_filter('woocommerce_email_classes', array(__CLASS__, 'add_emails'));
        add_action('europarcelcomwc_shipment_updated', array(__CLASS__, 'notify'), 10, 3);
        add_filter('woocommerce_rest_prepare_shop_order_object', array(__CLASS__, 'add_to_rest'), 10, 2);
        if (!EuroParcelComWC_Settings::get('customer_tracking')) {
            return;
        }
        add_action('woocommerce_order_details_before_order_table', array(__CLASS__, 'render'));
        add_action('woocommerce_email_after_order_table', array(__CLASS__, 'render_in_email'), 10, 4);
        add_filter('woocommerce_my_account_my_orders_actions', array(__CLASS__, 'add_order_action'), 10, 2);
    }

    /**
     * Parcels of an order as the customer sees them
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    public static function parcels($order) {
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $parcels = array();
        foreach (EuroParcelComWC_Shipments::for_order($order->get_id()) as $shipment) {
            // An AWB that may still be cancelled or has no number tells the customer nothing
            if ($shipment['awb'] === '' || in_array($shipment['step'], array(EuroParcelComWC_Status::CANCELLED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED), true)) {
                continue;
            }
            $network = isset($carriers[$shipment['carrier_id']]) ? $carriers[$shipment['carrier_id']] : array('logo' => '', 'locker' => '');
            $events = array();
            foreach (array_slice($shipment['history'], 0, 4) as $event) {
                $events[] = array('at' => EuroParcelComWC_Views::moment($event['at']), 'text' => $event['text'], 'place' => $event['place']);
            }
            $parcels[] = array(
                'awb' => $shipment['awb'],
                'carrier' => $shipment['carrier_name'],
                'logo' => $network['logo'],
                'step' => $shipment['step'],
                'progress' => self::progress($shipment['step']),
                'text' => EuroParcelComWC_Status::customer_label($shipment['step'], $shipment['to_locker']),
                'help' => self::help($shipment, $network['locker']),
                'to_locker' => $shipment['to_locker'],
                'locker' => $shipment['to_locker'] ? $shipment['locker'] : '',
                'cod_amount' => $shipment['cod_amount'],
                'events' => $events,
                'url' => $shipment['track_url'] !== '' ? $shipment['track_url'] : EuroParcelComWC_Tracking::url($shipment['awb']),
            );
        }
        /**
         * Filters the parcels shown to the customer.
         *
         * @since 2.0.0
         * @param array    $parcels Parcels, newest first.
         * @param WC_Order $order   Order.
         */
        return (array) apply_filters('europarcelcomwc_customer_parcels', $parcels, $order);
    }

    /**
     * How far the parcel is: 1 prepared, 2 at the courier, 3 close to the customer, 4 received; 0 when the bar would lie
     *
     * @since    2.0.0
     * @param    string    $step    Step
     * @return   int
     */
    private static function progress($step) {
        $places = array(
            EuroParcelComWC_Status::PENDING => 1,
            EuroParcelComWC_Status::CREATED => 1,
            EuroParcelComWC_Status::PICKED => 2,
            EuroParcelComWC_Status::TRANSIT => 2,
            EuroParcelComWC_Status::PROBLEM => 2,
            EuroParcelComWC_Status::DELIVERY => 3,
            EuroParcelComWC_Status::LOCKER => 3,
            EuroParcelComWC_Status::DELIVERED => 4,
        );
        return isset($places[$step]) ? $places[$step] : 0;
    }

    /**
     * What the customer can do now, when there is something to do
     *
     * @since    2.0.0
     * @param    array     $shipment    Shipment
     * @param    string    $network     Locker network name
     * @return   string
     */
    private static function help($shipment, $network) {
        if ($shipment['step'] === EuroParcelComWC_Status::LOCKER && $shipment['to_locker']) {
            /* translators: 1: locker network, 2: courier name */
            return sprintf(__('The code to open the %1$s locker comes from %2$s, not from the shop. If you did not get it, call %2$s.', 'europarcel-com'), $network, $shipment['carrier_name']);
        }
        if ($shipment['step'] === EuroParcelComWC_Status::PROBLEM) {
            return __('Check that your phone is on, or contact the shop.', 'europarcel-com');
        }
        return '';
    }

    /**
     * Tracking box on the order page: My account, order received and order tracking
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    public static function render($order) {
        $parcels = $order instanceof WC_Order ? self::parcels($order) : array();
        if (!$parcels) {
            return;
        }
        wp_enqueue_style('europarcel-tracking', plugins_url('assets/css/europarcel-tracking.css', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(), EUROPARCELCOM_WC_VERSION);
        wc_get_template('order/europarcel-tracking.php', array('order' => $order, 'parcels' => $parcels), '', EUROPARCELCOM_WC_ROOT_PATH . '/templates/');
    }

    /**
     * Tracking box in the e-mails the shop already sends
     *
     * @since    2.0.0
     * @param    WC_Order         $order            Order
     * @param    bool             $sent_to_admin    E-mail for the shop
     * @param    bool             $plain_text       Text e-mail
     * @param    WC_Email|null    $email            E-mail
     */
    public static function render_in_email($order, $sent_to_admin, $plain_text = false, $email = null) {
        if ($sent_to_admin || !$order instanceof WC_Order || !$email || !in_array($email->id, self::EMAILS, true)) {
            return;
        }
        self::render_email_box($order, $plain_text);
    }

    /**
     * The tracking box of an e-mail
     *
     * @since    2.0.0
     * @param    WC_Order    $order         Order
     * @param    bool        $plain_text    Text e-mail
     * @param    string      $awb           AWB the e-mail is about, shown first
     */
    public static function render_email_box($order, $plain_text, $awb = '') {
        $parcels = self::parcels($order);
        if ($awb !== '') {
            $about = wp_list_filter($parcels, array('awb' => $awb));
            $parcels = array_merge($about, array_diff_key($parcels, $about));
        }
        if ($parcels) {
            wc_get_template($plain_text ? 'emails/plain/europarcel-tracking.php' : 'emails/europarcel-tracking.php', array('order' => $order, 'parcels' => $parcels), '', EUROPARCELCOM_WC_ROOT_PATH . '/templates/');
        }
    }

    /**
     * "Track" button in the list of orders of My account
     *
     * @since    2.0.0
     * @param    array       $actions    Buttons
     * @param    WC_Order    $order      Order
     * @return   array
     */
    public static function add_order_action($actions, $order) {
        // The list draws many orders, so only those known to have an AWB are looked up; the page of an order has its own box
        if (is_wc_endpoint_url('view-order') || !$order->get_meta(EuroParcelComWC_Awb::AWB_META)) {
            return $actions;
        }
        $parcels = self::parcels($order);
        if ($parcels) {
            $actions['europarcel-track'] = array(
                'url' => $parcels[0]['url'],
                'name' => __('Track', 'europarcel-com'),
                /* translators: %s: order number */
                'aria-label' => sprintf(__('Track the parcel of order %s', 'europarcel-com'), $order->get_order_number()),
            );
        }
        return $actions;
    }

    /**
     * Shop e-mails about the parcel, each with its own switch and text in WooCommerce > Settings > Emails
     *
     * @since    2.0.0
     * @param    array    $emails    E-mails of WooCommerce
     * @return   array
     */
    public static function add_emails($emails) {
        require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/emails/class-europarcel-email-parcel.php';
        foreach (EuroParcelComWC_Email_Parcel::TYPES as $type) {
            $emails['EuroParcelComWC_Email_' . ucfirst($type)] = new EuroParcelComWC_Email_Parcel($type);
        }
        return $emails;
    }

    /**
     * The e-mail that fits the step of a parcel
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   string   shipped, delivery, locker; empty when the step has no e-mail
     */
    private static function email_type($shipment) {
        switch ($shipment['step']) {
            case EuroParcelComWC_Status::DELIVERY:
                // Nobody waits at home for a parcel that goes to a locker
                return $shipment['to_locker'] ? 'shipped' : 'delivery';
            case EuroParcelComWC_Status::LOCKER:
                return $shipment['to_locker'] ? 'locker' : '';
            case EuroParcelComWC_Status::PICKED:
            case EuroParcelComWC_Status::TRANSIT:
                return 'shipped';
        }
        return '';
    }

    /**
     * An e-mail about parcels
     *
     * @since    2.0.0
     * @param    string    $type    shipped, delivery or locker
     * @return   EuroParcelComWC_Email_Parcel|null
     */
    private static function email($type) {
        $emails = WC()->mailer()->get_emails();
        $class = 'EuroParcelComWC_Email_' . ucfirst($type);
        return isset($emails[$class]) ? $emails[$class] : null;
    }

    /**
     * Send the e-mail of a step, once for each AWB, when the owner turned it on
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment now
     * @param    array       $before      Shipment before
     * @param    WC_Order    $order       Order
     */
    public static function notify($shipment, $before, $order) {
        $type = $shipment['step'] === $before['step'] ? '' : self::email_type($shipment);
        $sent = array_filter(explode(',', $shipment['notified']));
        if ($type === '' || in_array($type, $sent, true) || ($type === 'shipped' && EuroParcelComWC_Tracking::has_left($before['step']))) {
            return;
        }
        $email = self::email($type);
        if (!$email || !$email->is_enabled()) {
            return;
        }
        if ($type === 'shipped' && in_array(self::EAWB_WRITES, $sent, true)) {
            $account = EuroParcelComWC_Account::get();
            if (is_wp_error($account) || $account['eawb_emails_recipient']) {
                return;
            }
        }
        $sent[] = $type;
        // Marked before it is sent: a customer rather misses an e-mail than gets it at every check
        EuroParcelComWC_Shipments::update($shipment['id'], array('notified' => implode(',', $sent)));
        $email->trigger($order, $shipment);
    }

    /**
     * Send the tracking e-mail now, asked by the owner from the order
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment
     * @param    WC_Order    $order       Order
     * @return   bool|WP_Error
     */
    public static function send_now($shipment, $order) {
        $type = self::email_type($shipment);
        $email = self::email($type === '' ? 'shipped' : $type);
        if ($shipment['awb'] === '' || !EuroParcelComWC_Shipments::is_active($shipment)) {
            return new WP_Error('europarcelcomwc_no_awb', __('There is no AWB number to send yet.', 'europarcel-com'), array('status' => 409));
        }
        if (!$email || !$email->trigger($order, $shipment, true)) {
            return new WP_Error('europarcelcomwc_not_sent', __('The e-mail was not sent. Check the e-mail address of the order and the e-mail settings of the shop.', 'europarcel-com'), array('status' => 500));
        }
        /* translators: 1: e-mail address, 2: AWB number */
        $order->add_order_note(sprintf(__('eAWB: tracking e-mail sent to %1$s for the AWB %2$s.', 'europarcel-com'), $order->get_billing_email(), $shipment['awb']), 0, true);
        return true;
    }

    /**
     * Whether the shop writes to customers about parcels
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function shop_writes() {
        $email = self::email('shipped');
        return $email && $email->is_enabled();
    }

    /**
     * Turn the e-mails about parcels on or off together; each can still be changed in WooCommerce > Settings > Emails
     *
     * @since    2.0.0
     * @param    bool    $on    On or off
     */
    public static function set_shop_writes($on) {
        foreach (array('shipped', 'delivery', 'locker') as $type) {
            $email = self::email($type);
            if ($email) {
                // Only the switch is written: the texts keep following the language of the shop until the owner writes others
                $saved = get_option($email->get_option_key(), array());
                $email->enabled = $on ? 'yes' : 'no';
                update_option($email->get_option_key(), array_merge(is_array($saved) ? $saved : array(), array('enabled' => $email->enabled)));
                $email->init_settings();
            }
        }
    }

    /**
     * Parcels in the orders of the WooCommerce REST API, for other systems of the shop
     *
     * @since    2.0.0
     * @param    WP_REST_Response    $response    Answer
     * @param    WC_Order            $order       Order
     * @return   WP_REST_Response
     */
    public static function add_to_rest($response, $order) {
        if ($order instanceof WC_Order) {
            $data = $response->get_data();
            $data['eawb_shipments'] = array_map(function ($shipment) {
                return array_intersect_key($shipment, array_flip(array('awb', 'eawb_order_id', 'carrier_id', 'carrier_name', 'step', 'status_text', 'status_at', 'track_url', 'price', 'cod_amount', 'created_at')));
            }, $order->get_meta(EuroParcelComWC_Awb::AWB_META) ? EuroParcelComWC_Shipments::for_order($order->get_id()) : array());
            $response->set_data($data);
        }
        return $response;
    }
}
