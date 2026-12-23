<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-parcel.php';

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
        add_action('wp_enqueue_scripts', array(__CLASS__, 'early_style'));
        add_action('woocommerce_order_details_before_order_table', array(__CLASS__, 'render'));
        add_action('woocommerce_email_after_order_table', array(__CLASS__, 'render_in_email'), 10, 4);
        add_filter('woocommerce_my_account_my_orders_actions', array(__CLASS__, 'add_order_action'), 10, 2);
        add_filter('woocommerce_order_details_status', array(__CLASS__, 'order_sentence'), 10, 2);
    }

    /**
     * Shipments of an order that tell the customer something, newest first
     *
     * An AWB that may still be cancelled or has no number is left out.
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    public static function shipments($order) {
        return array_values(array_filter(EuroParcelComWC_Shipments::for_order($order->get_id()), function ($shipment) {
            return $shipment['awb'] !== '' && !in_array($shipment['step'], array(EuroParcelComWC_Status::CANCELLED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED), true);
        }));
    }

    /**
     * Parcels of an order as the customer sees them
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    public static function parcels($order) {
        $parcels = array_map(function ($shipment) use ($order) {
            return self::parcel($shipment, $order);
        }, self::shipments($order));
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
     * One parcel as the customer sees it
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment
     * @param    WC_Order    $order       Order
     * @return   array
     */
    public static function parcel($shipment, $order) {
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $state = EuroParcelComWC_Parcel::state($shipment, $order);
        $own_page = EuroParcelComWC_Tracking_Page::url($order, $shipment['awb']);
        $courier_page = $shipment['track_url'] !== '' ? $shipment['track_url'] : EuroParcelComWC_Tracking::url($shipment['awb']);
        return array(
            'awb' => $shipment['awb'],
            'carrier' => $shipment['carrier_name'],
            'logo' => isset($carriers[$shipment['carrier_id']]) ? $carriers[$shipment['carrier_id']]['logo'] : '',
            'step' => $shipment['step'],
            'tone' => $state['tone'],
            'text' => $state['title'],
            'help' => $state['line'],
            'steps' => EuroParcelComWC_Parcel::steps($shipment),
            'to_locker' => $shipment['to_locker'],
            'locker' => $shipment['to_locker'] && $shipment['locker'] !== '' ? implode(', ', array_filter(EuroParcelComWC_Parcel::locker_parts($shipment['locker'], $shipment['carrier_id']), 'strlen')) : '',
            'cod_amount' => EuroParcelComWC_Parcel::to_pay($shipment),
            'url' => $own_page !== '' ? $own_page : $courier_page,
            'in_shop' => $own_page !== '',
        );
    }

    /**
     * Whether an e-mail tells the customer that the parcel left: from the shop or from eAWB
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    public static function customer_gets_mail($shipment) {
        return self::shop_writes() || in_array(self::EAWB_WRITES, explode(',', $shipment['notified']), true);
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
        self::style();
        wc_get_template('order/europarcel-tracking.php', array('order' => $order, 'parcels' => $parcels), '', EUROPARCELCOM_WC_ROOT_PATH . '/templates/');
    }

    /**
     * Load the style in the head of the pages of an order: asked for only by the box, classic themes would print it at the end of the page
     *
     * @since    2.0.0
     */
    public static function early_style() {
        if (is_wc_endpoint_url('view-order') || is_order_received_page()) {
            self::style();
        }
    }

    /**
     * Load the style of the tracking box and of the tracking page
     *
     * @since    2.0.0
     */
    public static function style() {
        EuroParcelComWC_Buyer::style();
        wp_enqueue_style('europarcel-tracking', plugins_url('assets/css/europarcel-tracking.css', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(EuroParcelComWC_Buyer::STYLE), EUROPARCELCOM_WC_VERSION);
    }

    /**
     * The first sentence of an order in My account, without "Processing" above a parcel that is already on its way
     *
     * @since    2.0.0
     * @param    string           $text     Sentence of WooCommerce
     * @param    WC_Order|null    $order    Order
     * @return   string
     */
    public static function order_sentence($text, $order = null) {
        if (!$order instanceof WC_Order || !$order->get_date_created() || !$order->has_status(wc_get_is_paid_statuses()) || !self::shipments($order)) {
            return $text;
        }
        /* translators: 1: order number, 2: date */
        return sprintf(esc_html__('Order %1$s was placed on %2$s.', 'europarcel-com'), '<mark class="order-number">' . esc_html($order->get_order_number()) . '</mark>', '<mark class="order-date">' . esc_html(wc_format_datetime($order->get_date_created())) . '</mark>');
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
            require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/emails/class-europarcel-email-' . $type . '.php';
            $class = 'EuroParcelComWC_Email_' . ucfirst($type);
            $emails[$class] = new $class();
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
     * The news from the courier come in jumps: a parcel seen for the first time at the door or in the locker still
     * gets the e-mail that says it left, unless the one of its step is on.
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment now
     * @param    array       $before      Shipment before
     * @param    WC_Order    $order       Order
     */
    public static function notify($shipment, $before, $order) {
        $type = $shipment['step'] === $before['step'] ? '' : self::email_type($shipment);
        $has_just_left = EuroParcelComWC_Tracking::has_left($shipment['step']) && !EuroParcelComWC_Tracking::has_left($before['step']);
        if ($has_just_left && !EuroParcelComWC_Status::is_final($shipment['step']) && !self::is_on($type)) {
            $type = 'shipped';
        }
        $sent = array_filter(explode(',', $shipment['notified']));
        if ($type === '' || in_array($type, $sent, true) || ($type === 'shipped' && EuroParcelComWC_Tracking::has_left($before['step']))) {
            return;
        }
        if (!self::is_on($type)) {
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
        self::email($type)->trigger($order, $shipment);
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
        return self::is_on('shipped');
    }

    /**
     * Whether the owner turned on an e-mail
     *
     * @since    2.0.0
     * @param    string    $type    shipped, delivery, locker or empty
     * @return   bool
     */
    private static function is_on($type) {
        $email = $type === '' ? null : self::email($type);
        return $email && $email->is_enabled();
    }

    /**
     * The shop writes one e-mail about a parcel, when it leaves; the other two are turned on only in WooCommerce > Settings > Emails
     *
     * @since    2.0.0
     * @param    bool    $on    On or off
     */
    public static function set_shop_writes($on) {
        foreach ($on ? array('shipped') : array('shipped', 'delivery', 'locker') as $type) {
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
