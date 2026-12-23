<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * E-mails of the shop about a parcel: sent, out for delivery, waiting in the locker
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes/emails
 */

/**
 * EuroParcel Parcel Email Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes/emails
 */
class EuroParcelComWC_Email_Parcel extends WC_Email {

    const TYPES = array('shipped', 'delivery', 'locker');

    /**
     * shipped, delivery or locker
     *
     * @var string
     */
    private $type;

    /**
     * AWB the e-mail is about, null in the preview of WooCommerce
     *
     * @var array|null
     */
    private $shipment = null;

    /**
     * Describe the e-mail
     *
     * @since    2.0.0
     * @param    string    $type    shipped, delivery or locker
     */
    public function __construct($type) {
        $this->type = $type;
        $this->id = 'europarcel_' . $type;
        $this->customer_email = true;
        $this->template_html = 'emails/europarcel-parcel.php';
        $this->template_plain = 'emails/plain/europarcel-parcel.php';
        $this->template_base = EUROPARCELCOM_WC_ROOT_PATH . '/templates/';
        $this->placeholders = array('{order_number}' => '', '{order_date}' => '', '{awb}' => '', '{carrier}' => '');
        $titles = array(
            'shipped' => __('eAWB: parcel sent', 'europarcel-com'),
            'delivery' => __('eAWB: parcel out for delivery', 'europarcel-com'),
            'locker' => __('eAWB: parcel in the locker', 'europarcel-com'),
        );
        $descriptions = array(
            'shipped' => __('Sent to the customer when the courier takes the parcel.', 'europarcel-com'),
            'delivery' => __('Sent to the customer when the courier is on the way.', 'europarcel-com'),
            'locker' => __('Sent to the customer when the parcel waits in the locker.', 'europarcel-com'),
        );
        $this->title = $titles[$type];
        $this->description = $descriptions[$type];
        parent::__construct();
    }

    /**
     * Fields of the e-mail, off until the owner wants the shop to write about parcels: eAWB already writes at pickup
     *
     * @since    2.0.0
     */
    public function init_form_fields() {
        parent::init_form_fields();
        $this->form_fields['enabled']['default'] = 'no';
        $this->form_fields['enabled']['description'] = __('eAWB also writes to the customer when the courier takes the parcel, until you turn that off in your eAWB account.', 'europarcel-com');
    }

    /**
     * Whether the owner sends the tracking by hand before the courier has the parcel
     *
     * @since    2.0.0
     * @return   bool
     */
    private function is_early() {
        return $this->shipment && $this->shipment['step'] === EuroParcelComWC_Status::CREATED;
    }

    /**
     * Subject until the owner writes another one
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_default_subject() {
        if ($this->is_early()) {
            return __('The AWB of your order {order_number} from {site_title}', 'europarcel-com');
        }
        $subjects = array(
            'shipped' => __('Your order {order_number} from {site_title} is on its way', 'europarcel-com'),
            'delivery' => __('Your order {order_number} from {site_title} arrives today', 'europarcel-com'),
            'locker' => __('Your order {order_number} from {site_title} waits in the locker', 'europarcel-com'),
        );
        return $subjects[$this->type];
    }

    /**
     * Heading until the owner writes another one
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_default_heading() {
        if ($this->is_early()) {
            return __('We are preparing your parcel', 'europarcel-com');
        }
        $headings = array(
            'shipped' => __('Your parcel is on its way', 'europarcel-com'),
            'delivery' => __('The courier is on the way to you', 'europarcel-com'),
            'locker' => __('Your parcel is waiting in the locker', 'europarcel-com'),
        );
        return $headings[$this->type];
    }

    /**
     * Text under the box until the owner writes another one
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_default_additional_content() {
        return __('Thank you for your order.', 'europarcel-com');
    }

    /**
     * Send the e-mail
     *
     * @since    2.0.0
     * @param    WC_Order    $order       Order
     * @param    array       $shipment    Shipment
     * @param    bool        $by_hand     The owner asked for it now, also with the e-mail turned off
     * @return   bool        Whether it was sent
     */
    public function trigger($order, $shipment, $by_hand = false) {
        $this->setup_locale();
        $this->object = $order;
        $this->shipment = $shipment;
        $this->recipient = $order->get_billing_email();
        $this->placeholders['{order_number}'] = $order->get_order_number();
        $this->placeholders['{order_date}'] = wc_format_datetime($order->get_date_created());
        $this->placeholders['{awb}'] = $shipment['awb'];
        $this->placeholders['{carrier}'] = $shipment['carrier_name'];
        $sent = ($by_hand || $this->is_enabled()) && $this->get_recipient()
            && $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
        $this->restore_locale();
        return (bool) $sent;
    }

    /**
     * HTML version
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_content_html() {
        return wc_get_template_html($this->template_html, $this->template_args(false), '', $this->template_base);
    }

    /**
     * Text version
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_content_plain() {
        return wc_get_template_html($this->template_plain, $this->template_args(true), '', $this->template_base);
    }

    /**
     * What the templates get
     *
     * @since    2.0.0
     * @param    bool    $plain_text    Text version
     * @return   array
     */
    private function template_args($plain_text) {
        return array(
            'order' => $this->object,
            'type' => $this->type,
            'shipment' => $this->shipment,
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain_text,
            'email' => $this,
        );
    }
}
