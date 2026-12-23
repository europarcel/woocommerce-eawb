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
abstract class EuroParcelComWC_Email_Parcel extends WC_Email {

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
     * What the e-mail says: its own words, or those of the step where the parcel is now
     *
     * The one about a parcel that left can go later, when the first news from the courier is already about the
     * door or the locker, and the owner can send it by hand at any step.
     *
     * @since    2.0.0
     * @return   string    shipped, delivery, locker, early (the courier does not have it yet) or news (any other step)
     */
    private function about() {
        if ($this->type !== 'shipped' || !$this->shipment) {
            return $this->type;
        }
        $to_locker = $this->shipment['to_locker'] && $this->shipment['locker'] !== '';
        $steps = array(
            EuroParcelComWC_Status::CREATED => 'early',
            EuroParcelComWC_Status::PICKED => 'shipped',
            EuroParcelComWC_Status::TRANSIT => 'shipped',
            EuroParcelComWC_Status::DELIVERY => $to_locker ? 'shipped' : 'delivery',
            EuroParcelComWC_Status::LOCKER => $to_locker ? 'locker' : 'news',
        );
        return isset($steps[$this->shipment['step']]) ? $steps[$this->shipment['step']] : 'news';
    }

    /**
     * Subject until the owner writes another one
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_default_subject() {
        $subjects = array(
            'early' => __('The AWB of your order {order_number} from {site_title}', 'europarcel-com'),
            'news' => __('News about your order {order_number} from {site_title}', 'europarcel-com'),
            'shipped' => __('Your order {order_number} from {site_title} is on its way', 'europarcel-com'),
            'delivery' => __('The courier is on the way with your order {order_number} from {site_title}', 'europarcel-com'),
            'locker' => __('Your order {order_number} from {site_title} waits in the locker', 'europarcel-com'),
        );
        return $subjects[$this->about()];
    }

    /**
     * Heading until the owner writes another one
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_default_heading() {
        $about = $this->about();
        if ($about === 'news') {
            return EuroParcelComWC_Parcel::state($this->shipment, $this->object)['title'];
        }
        $headings = array(
            'early' => __('We are preparing your parcel', 'europarcel-com'),
            'shipped' => __('Your parcel is on its way', 'europarcel-com'),
            'delivery' => __('The courier is on the way to you', 'europarcel-com'),
            'locker' => __('Your parcel is waiting in the locker', 'europarcel-com'),
        );
        return $headings[$about];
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
        // WooCommerce keeps the first default subject and heading it was asked for, and ours change with the parcel
        $this->init_settings();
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
     * Answers of the customers go to the address the shop shows them
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_headers() {
        $headers = parent::get_headers();
        $email = (string) EuroParcelComWC_Settings::get('contact_email');
        // An address for answers from WooCommerce > Settings > Emails stays the first
        if (!is_email($email) || (is_callable(array($this, 'get_reply_to_enabled')) && $this->get_reply_to_enabled())) {
            return $headers;
        }
        $name = trim(preg_replace('/[\r\n<>"]+/', ' ', $this->get_from_name()));
        return preg_replace('/^Reply-to:.*\r?\n/mi', '', $headers) . 'Reply-to: ' . $name . ' <' . $email . ">\r\n";
    }

    /**
     * What the inbox shows after the subject, until the owner writes another text
     *
     * @since    2.0.0
     * @param    array    $view    Data of the templates
     * @return   string
     */
    private function preview_line($view) {
        $own = is_callable(array($this, 'get_preheader')) ? (string) $this->get_preheader() : '';
        if ($own !== '') {
            return $own;
        }
        if ($this->about() !== 'shipped') {
            return $view['line'];
        }
        return $view['locker'] === null
            /* translators: %s: courier name */
            ? sprintf(__('With %s, to your address.', 'europarcel-com'), $view['courier'])
            /* translators: 1: courier name, 2: locker name */
            : sprintf(__('With %1$s, to %2$s.', 'europarcel-com'), $view['courier'], $view['locker'][0]);
    }

    /**
     * HTML version
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_content_html() {
        $args = $this->template_args(false);
        // Hidden without display:none, because WooCommerce takes such elements out of its e-mails.
        $preview = '<div style="max-height:0;overflow:hidden;opacity:0;color:transparent;font-size:1px;line-height:1px;mso-hide:all;">' . esc_html($this->preview_line($args['view'])) . str_repeat('&#8199;&#847; ', 40) . '</div>';
        return preg_replace_callback('/<body\b[^>]*>/', function ($body) use ($preview) {
            return $body[0] . $preview;
        }, wc_get_template_html($this->template_html, $args, '', $this->template_base), 1);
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
            'view' => $this->view(),
            'shipment' => $this->shipment,
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain_text,
            'email' => $this,
        );
    }

    /**
     * Everything the e-mail says about the parcel
     *
     * @since    2.0.0
     * @return   array    hello, line, code, steps, locker (name, address), map_url, courier, awb, to_pay, track_url, products, shop, english
     */
    private function view() {
        $order = $this->object;
        $shipment = $this->shipment ? $this->shipment : $this->sample();
        $locker = $shipment['to_locker'] && $shipment['locker'] !== '' ? $shipment['locker'] : '';
        $parcel = EuroParcelComWC_Customer_Tracking::parcel($shipment, $order);
        $products = array();
        foreach ($order->get_items() as $item) {
            $product = is_callable(array($item, 'get_product')) ? $item->get_product() : null;
            $image = $product && $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') : '';
            $products[] = array('name' => wp_strip_all_tags($item->get_name()), 'quantity' => $item->get_quantity(), 'image' => $image ? $image : '');
        }
        return array(
            /* translators: %s: first name of the customer */
            'hello' => $order->get_billing_first_name() !== '' ? sprintf(__('Hi %s,', 'europarcel-com'), $order->get_billing_first_name()) : __('Hi,', 'europarcel-com'),
            'line' => $this->line($shipment),
            /* translators: %s: courier name */
            'code' => $locker !== '' && in_array($this->about(), array('shipped', 'early'), true) ? sprintf(__('The code that opens the locker comes from %s, not from us.', 'europarcel-com'), $shipment['carrier_name']) : '',
            'steps' => $parcel['steps'],
            'locker' => $locker === '' ? null : EuroParcelComWC_Parcel::locker_parts($locker, $shipment['carrier_id']),
            'map_url' => $locker === '' ? '' : EuroParcelComWC_Parcel::map_url($locker),
            'courier' => $shipment['carrier_name'],
            'awb' => $shipment['awb'],
            'to_pay' => $parcel['cod_amount'] > 0 ? EuroParcelComWC_Awb::ron($parcel['cod_amount']) : '',
            'track_url' => $parcel['url'],
            'products' => $products,
            'shop' => EuroParcelComWC_Parcel::shop(),
            'english' => $this->shipment === null ? null : EuroParcelComWC_Parcel::in_english($order, function () use ($shipment, $order) {
                $state = EuroParcelComWC_Parcel::state($shipment, $order);
                return $state['title'] . '. ' . $this->line($shipment);
            }),
        );
    }

    /**
     * The first sentence, about this e-mail
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   string
     */
    private function line($shipment) {
        $about = $this->about();
        if ($about === 'early') {
            /* translators: %s: courier name */
            return sprintf(__('Your parcel is ready and waits for %s to take it.', 'europarcel-com'), $shipment['carrier_name']);
        }
        if ($about !== 'shipped') {
            return EuroParcelComWC_Parcel::state($shipment, $this->object)['line'];
        }
        $country = $this->object->get_shipping_country() ? $this->object->get_shipping_country() : $this->object->get_billing_country();
        /* translators: %s: courier name */
        $taken = sprintf(__('%s took your parcel from us.', 'europarcel-com'), $shipment['carrier_name']);
        return $this->shipment === null || in_array($country, array('', 'RO'), true) ? $taken . ' ' . EuroParcelComWC_Parcel::arrival($this->object, $this->shipment) : $taken;
    }

    /**
     * A parcel for the preview of WooCommerce
     *
     * @since    2.0.0
     * @return   array
     */
    private function sample() {
        $steps = array('shipped' => array(EuroParcelComWC_Status::PICKED, 2), 'delivery' => array(EuroParcelComWC_Status::DELIVERY, 30), 'locker' => array(EuroParcelComWC_Status::LOCKER, 45));
        $now = gmdate('Y-m-d H:i:s');
        return array(
            'awb' => '1ONB24951485410', 'carrier_id' => 6, 'carrier_name' => 'Sameday', 'to_locker' => $this->type !== 'delivery', 'locker' => $this->type === 'delivery' ? '' : 'easybox Memorandumului, Str. Memorandumului 28, Cluj-Napoca',
            'step' => $steps[$this->type][0], 'status_id' => $steps[$this->type][1], 'status_at' => $now, 'cod_amount' => null, 'track_url' => '', 'notified' => '', 'created_at' => $now,
            'history' => array(array('at' => $now, 'step' => $steps[$this->type][0], 'text' => '', 'place' => '')),
        );
    }
}
