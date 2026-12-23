<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * EuroParcel Checkout Handler
 *
 * The locker choice at checkout: the button and the chosen locker under the
 * delivery methods, on the classic checkout and on the checkout block.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-order-locker.php';

/**
 * EuroParcel Checkout Class
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Checkout {

    const SPACE = 'europarcel-com';
    const NONCE = 'europarcel_locker_nonce';
    /** Map images, unless the shop chooses others with the filter europarcelcomwc_map_tiles */
    const TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    /**
     * Register the hooks
     *
     * @since    2.0.0
     */
    public function register() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue_classic'));
        add_action('woocommerce_review_order_after_shipping', array($this, 'classic_row'));
        add_action('woocommerce_after_shipping_rate', array($this, 'cart_rate_locker'), 10, 2);
        add_filter('woocommerce_cart_shipping_method_full_label', array('EuroParcelComWC_Shipping_Method', 'full_label'), 10, 2);
        add_filter('woocommerce_shipping_chosen_method', array('EuroParcelComWC_Lockers', 'keep_way'), 10, 3);
        add_filter('woocommerce_cart_shipping_packages', array('EuroParcelComWC_Live_Price', 'mark_packages'));
        add_filter('option_woocommerce_checkout_phone_field', array(__CLASS__, 'phone_field'));
        add_filter('default_option_woocommerce_checkout_phone_field', array(__CLASS__, 'phone_field'));

        foreach (array('europarcelcomwc_update_locker_shipping' => 'ajax_choose', 'europarcelcomwc_keep_locker' => 'ajax_keep', 'europarcelcomwc_lockers' => 'ajax_lockers') as $action => $method) {
            add_action('wp_ajax_' . $action, array($this, $method));
            add_action('wp_ajax_nopriv_' . $action, array($this, $method));
        }

        add_action('woocommerce_blocks_loaded', array($this, 'extend_store_api'));
        foreach (array('checkout', 'cart') as $block) {
            add_action('woocommerce_blocks_' . $block . '_block_registration', array($this, 'register_block_script'));
        }
    }

    /**
     * Scripts and styles of the locker dialog, used by both checkouts
     *
     * @since    2.0.0
     */
    public static function register_dialog() {
        if (wp_script_is('europarcel-lockers', 'registered')) {
            return;
        }
        $plugin = EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php';
        EuroParcelComWC_Buyer::register_style();
        wp_register_style('europarcel-lockers', plugins_url('assets/css/europarcel-lockers.css', $plugin), array(EuroParcelComWC_Buyer::STYLE), EUROPARCELCOM_WC_VERSION);
        wp_register_script('europarcel-lockers', plugins_url('assets/js/europarcel-lockers.js', $plugin), array('wp-i18n'), EUROPARCELCOM_WC_VERSION, true);
        wp_set_script_translations('europarcel-lockers', 'europarcel-com', EUROPARCELCOM_WC_ROOT_PATH . '/languages');
        $counties = array();
        foreach ((array) WC()->countries->get_states('RO') as $code => $name) {
            $counties[] = array($code, html_entity_decode($name, ENT_QUOTES, 'UTF-8'));
        }
        /**
         * Filters where the map of the lockers takes its images from.
         *
         * @since 2.0.0
         * @param array $tiles url (with {z}, {x} and {y}), attribution (HTML), max (last zoom). An empty url leaves only the list.
         */
        $tiles = (array) apply_filters('europarcelcomwc_map_tiles', array(
            'url' => self::TILES,
            'attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>',
            'max' => 19,
        ));
        wp_localize_script('europarcel-lockers', 'europarcelLockersData', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'counties' => $counties,
            'tiles' => array(
                'url' => isset($tiles['url']) ? (string) $tiles['url'] : '',
                'attribution' => isset($tiles['attribution']) ? wp_kses($tiles['attribution'], array('a' => array('href' => array(), 'target' => array(), 'rel' => array()))) : '',
                'max' => isset($tiles['max']) ? (int) $tiles['max'] : 19,
            ),
            // Loaded only when the customer opens the map
            'map' => array(
                'scripts' => array(plugins_url('assets/vendor/leaflet/leaflet.js?ver=1.9.4', $plugin), plugins_url('assets/js/europarcel-map.js?ver=' . EUROPARCELCOM_WC_VERSION, $plugin)),
                'style' => plugins_url('assets/vendor/leaflet/leaflet.css?ver=1.9.4', $plugin),
            ),
            'icons' => EuroParcelComWC_Icons::paths(array('search', 'locate-fixed', 'x', 'map', 'list', 'smartphone', 'house', 'check')),
            // Changes with what the list of lockers says, so the browser does not keep an old one
            'version' => EUROPARCELCOM_WC_VERSION . '-' . get_locale(),
        ));
    }

    /**
     * Classic checkout: the button is drawn by classic_row(), the script opens the dialog
     *
     * @since    2.0.0
     */
    public function enqueue_classic() {
        if (!is_checkout() || is_order_received_page() || is_checkout_pay_page()) {
            return;
        }
        self::register_dialog();
        $plugin = EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php';
        EuroParcelComWC_Buyer::style();
        wp_enqueue_style('europarcel-lockers');
        if (has_block('woocommerce/checkout')) {
            return;
        }
        wp_enqueue_script('europarcel-checkout', plugins_url('assets/js/europarcel-checkout.js', $plugin), array('jquery', 'europarcel-lockers', 'wp-i18n'), EUROPARCELCOM_WC_VERSION, true);
        // The courier charges for payment at delivery, so the price changes with the payment method
        wp_localize_script('europarcel-checkout', 'europarcelCheckoutData', array(
            'codGateways' => array_values((array) EuroParcelComWC_Settings::get('cod_gateways')),
            'livePrice' => EuroParcelComWC_Lockers::has_live_price(),
        ));
        wp_set_script_translations('europarcel-checkout', 'europarcel-com', EUROPARCELCOM_WC_ROOT_PATH . '/languages');
    }

    /**
     * No courier takes a parcel without the phone of the customer, so an optional phone becomes a required one
     *
     * Only in shops that make their AWBs here and only while something in the cart has to be sent. The settings of WooCommerce show what the owner saved.
     *
     * @since    2.0.0
     * @param    mixed    $visibility    required, optional or hidden
     * @return   mixed
     */
    public static function phone_field($visibility) {
        $is_shop = !is_admin() || wp_doing_ajax();
        if ($visibility !== 'optional' || !$is_shop || !EuroParcelComWC_Settings::is_full() || !EuroParcelComWC_Settings::get('phone_required')) {
            return $visibility;
        }
        // Asked before the cart is read, the cart would be read too early
        return did_action('woocommerce_cart_loaded_from_session') && WC()->cart && WC()->cart->needs_shipping() ? 'required' : $visibility;
    }

    /**
     * Checkout and cart blocks: load the script that draws the locker under the delivery methods
     *
     * @since    2.0.0
     * @param    \Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry    $registry    Scripts of the block
     */
    public function register_block_script($registry) {
        require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-blocks.php';
        $registry->register(new EuroParcelComWC_Blocks());
    }

    /**
     * Locker data in the answers of the Store API, and the update the block asks for
     *
     * @since    2.0.0
     */
    public function extend_store_api() {
        if (!function_exists('woocommerce_store_api_register_endpoint_data')) {
            return;
        }
        woocommerce_store_api_register_endpoint_data(array(
            'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
            'namespace' => self::SPACE,
            'data_callback' => array('EuroParcelComWC_Lockers', 'view'),
            'schema_callback' => array($this, 'store_api_schema'),
            'schema_type' => ARRAY_A,
        ));
        woocommerce_store_api_register_update_callback(array(
            'namespace' => self::SPACE,
            'callback' => array($this, 'store_api_update'),
        ));
    }

    /**
     * What the locker data of the Store API looks like
     *
     * @since    2.0.0
     * @return   array
     */
    public function store_api_schema() {
        $field = function ($description, $type) {
            return array('description' => $description, 'type' => $type, 'context' => array('view', 'edit'), 'readonly' => true);
        };
        return array(
            'instance' => $field('Shipping zone method of the chosen locker rate, 0 without one.', 'integer'),
            'networks' => $field('Locker networks the customer can choose from.', 'array'),
            'county' => $field('County of the address.', 'string'),
            'town' => $field('Town of the address.', 'string'),
            'street' => $field('Street of the address.', 'string'),
            'home' => $field('Home delivery of the same package, for a town without lockers.', array('object', 'null')),
            'locker' => $field('Chosen locker.', array('object', 'null')),
            'question' => $field('Question about a locker that is far from the address.', 'string'),
            'near' => $field('Whether some lockers are shown in the checkout.', 'boolean'),
            'phone' => $field('Phone where the code of the locker comes.', 'string'),
            'free' => $field('How much is left until free delivery.', array('object', 'null')),
            'days' => $field('When the order arrives and what a locker costs, for the cart.', 'string'),
            'cod' => $field('Whether the prices are for payment at delivery.', 'boolean'),
        );
    }

    /**
     * The checkout block changed the locker or the payment method
     *
     * @since    2.0.0
     * @param    array    $data    action (choose, keep, payment) and its values
     * @throws   \Automattic\WooCommerce\StoreApi\Exceptions\RouteException    Message for the customer
     */
    public function store_api_update($data) {
        $action = isset($data['action']) ? sanitize_key($data['action']) : '';
        if ($action === 'choose' && !$this->choose($data)) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('europarcel_locker_refused', esc_html(self::refused_message()), 400);
        }
        if ($action === 'keep') {
            EuroParcelComWC_Lockers::keep(EuroParcelComWC_Lockers::chosen_instance());
        }
        if ($action === 'payment') {
            WC()->session->set('chosen_payment_method', isset($data['method']) ? sanitize_text_field($data['method']) : '');
        }
    }

    /**
     * Save a locker sent by the browser
     *
     * @since    2.0.0
     * @param    array    $data    Unslashed values: instance_id, locker_id, carrier_id and the texts of the locker
     * @return   bool
     */
    private function choose($data) {
        $locker = array();
        foreach (array('locker_id', 'carrier_id', 'carrier_name', 'locker_name', 'locker_address', 'locker_locality', 'locker_county') as $key) {
            $locker[$key] = isset($data[$key]) && is_scalar($data[$key]) ? mb_substr(sanitize_text_field($data[$key]), 0, 200) : '';
        }
        $locker['carrier_id'] = absint($locker['carrier_id']);
        return EuroParcelComWC_Lockers::choose(isset($data['instance_id']) ? absint($data['instance_id']) : 0, $locker);
    }

    /**
     * Message for a locker the shipping method does not offer
     *
     * @since    2.0.0
     * @return   string
     */
    private static function refused_message() {
        return __('This locker is not available. Choose another one.', 'europarcel-com');
    }

    /**
     * Stop a request without a valid nonce
     *
     * @since    2.0.0
     */
    private function check_nonce() {
        if (!check_ajax_referer(self::NONCE, 'security', false)) {
            wp_send_json_error(array('message' => __('This page was open for too long. Reload it and try again.', 'europarcel-com')), 403);
        }
    }

    /**
     * AJAX: the customer chose a locker on the classic checkout
     *
     * @since    2.0.0
     */
    public function ajax_choose() {
        $this->check_nonce();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above, values are cleaned in choose()
        if (!$this->choose(wp_unslash($_POST))) {
            wp_send_json_error(array('message' => self::refused_message()), 400);
        }
        // A page opened before the update to 2.0 still runs the old script, which reads the choice from here
        $locker = WC()->session->get(EuroParcelComWC_Lockers::SESSION);
        wp_send_json_success(array('user_locker' => array((int) $locker['instance_id'] => $locker), 'order_lockers' => array((int) $locker['carrier_id'])));
    }

    /**
     * AJAX: the customer keeps the locker for another address
     *
     * @since    2.0.0
     */
    public function ajax_keep() {
        $this->check_nonce();
        EuroParcelComWC_Lockers::keep(EuroParcelComWC_Lockers::chosen_instance());
        wp_send_json_success();
    }

    /**
     * AJAX: lockers of a county, the same for everybody
     *
     * Each one is a list without names, because a big town has over a thousand: id, courier, name,
     * address, town, latitude, longitude, opening hours unless it is always open, 1 when it takes no cards.
     *
     * @since    2.0.0
     */
    public function ajax_lockers() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public list, nothing is changed
        $instance_id = isset($_GET['instance_id']) ? absint($_GET['instance_id']) : 0;
        $county = isset($_GET['county']) ? strtoupper(sanitize_key(wp_unslash($_GET['county']))) : '';
        // phpcs:enable
        $refused = null;
        $list = EuroParcelComWC_Api::within(12, function () use ($instance_id, $county, &$refused) {
            $list = array();
            foreach (EuroParcelComWC_Lockers::networks($instance_id) as $carrier_id) {
                $lockers = EuroParcelComWC_Lockers::in_county($carrier_id, $county);
                if (!is_wp_error($lockers)) {
                    $list = array_merge($list, $lockers);
                    continue;
                }
                $refused = $lockers;
                // The customer does not wait for the same silence once for each network
                if (in_array($lockers->get_error_code(), array(EuroParcelComWC_Api::NO_ANSWER, 'europarcelcomwc_unreachable'), true)) {
                    break;
                }
            }
            return $list;
        });
        if (!$list && $refused) {
            wp_send_json_error(array('message' => __('The list of lockers did not load.', 'europarcel-com')), 503);
        }
        // The customer opens the list many times; it changes a few times in a week
        header('Cache-Control: private, max-age=' . ($refused ? 0 : 1800));
        header_remove('Expires');
        $texts = array();
        wp_send_json_success(array_map(function ($locker) use (&$texts) {
            $key = wp_json_encode($locker['hours']);
            $texts[$key] = isset($texts[$key]) ? $texts[$key] : EuroParcelComWC_Lockers::hours_text($locker['hours']);
            return array($locker['id'], $locker['carrier_id'], $locker['name'], $locker['address'], $locker['locality'], $locker['lat'], $locker['lng'], $texts[$key], $locker['card'] === false ? 1 : 0);
        }, $list));
    }

    /**
     * Stop an order with locker delivery and no locker, or with one that is far from the address
     *
     * @since    1.0.9
     * @param    array|null    $posted    Fields of the classic checkout, null for the checkout block
     * @return   string|null    Message for the customer, null when the order can be placed
     */
    public static function check_locker_selection($posted = null) {
        if ($posted === null) {
            return EuroParcelComWC_Lockers::problem(EuroParcelComWC_Lockers::phone());
        }
        // The phone typed now: the account may keep another one, from an order placed in the checkout block
        $phone = isset($posted['billing_phone']) ? (string) $posted['billing_phone'] : null;
        return EuroParcelComWC_Lockers::problem(!empty($posted['shipping_phone']) ? (string) $posted['shipping_phone'] : $phone);
    }

    /**
     * Show the chosen locker under the selected locker rate on the classic cart (checkout has its own row)
     *
     * @since    1.5.0
     * @param    WC_Shipping_Rate    $method    Shipping rate
     * @param    int                 $index     Package index
     */
    public function cart_rate_locker($method, $index) {
        if (!is_cart() || is_checkout() || $method->get_method_id() !== EuroParcelComWC_Lockers::METHOD) {
            return;
        }
        $chosen_methods = WC()->session->get('chosen_shipping_methods', array());
        $meta = $method->get_meta_data();
        if (!isset($chosen_methods[$index]) || $chosen_methods[$index] !== $method->get_id() || empty($meta['_europarcel_locker_name'])) {
            return;
        }
        $address = implode(', ', array_filter(array($meta['_europarcel_locker_address'], $meta['_europarcel_locker_locality'], $meta['_europarcel_locker_county']), 'strlen'));
        echo wp_kses_post(EuroParcelComWC_Order_Locker::render($meta['carrier_id'], $meta['_europarcel_locker_name'], $address));
    }

    /**
     * Row under the delivery methods of the classic checkout: the chosen locker and the button
     *
     * WooCommerce draws the row again at every change of the address or of the method.
     *
     * @since    2.0.0
     */
    public function classic_row() {
        $view = is_checkout() ? EuroParcelComWC_Lockers::view() : array('instance' => 0);
        if (!$view['instance']) {
            return;
        }
        wc_get_template($view['near'] ? 'checkout/europarcel-lockers-near.php' : 'checkout/europarcel-locker.php', array('view' => $view), '', EUROPARCELCOM_WC_ROOT_PATH . '/templates/');
    }
}
