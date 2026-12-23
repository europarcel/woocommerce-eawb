<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin-wide settings: how the shop works with eAWB, the account and the shipping defaults
 *
 * The checkout prices stay in the shipping method of each zone; everything that is about
 * making and following AWBs lives here, once for the whole shop.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Settings Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Settings {

    const OPTION = 'europarcelcomwc_settings';
    const KEY_OPTION = 'europarcelcomwc_api_key';
    /** When AWBs were turned on here: the orders from before may have been sent in another way */
    const SINCE_OPTION = 'europarcelcomwc_since';
    /** Address of the shop for which AWBs were turned on */
    const SITE_OPTION = 'europarcelcomwc_site';

    /** Checkout rates only, AWBs are made on eawb.ro (how the plugin worked before 2.0) */
    const MODE_SIMPLE = 'simple';
    /** AWBs are made, printed, cancelled and followed in WooCommerce */
    const MODE_FULL = 'full';

    /** Settings that say nothing about how AWBs are made and paid */
    const FREE = array('mode', 'delete_data', 'customer_tracking', 'buyer_product', 'buyer_free', 'buyer_estimate', 'buyer_near', 'buyer_open', 'phone_required', 'accent', 'prep_days', 'cutoff', 'transit_min', 'transit_max', 'works_saturday', 'contact_phone', 'contact_email');

    /**
     * Default settings
     *
     * @since    2.0.0
     * @return   array
     */
    public static function defaults() {
        return array(
            'mode' => '',
            'sender_address_id' => 0,
            'billing_address_id' => 0,
            'handover' => 'door',
            'dropoff_lockers' => array(),
            'carriers' => array(),
            'preferred_carrier' => 0,
            'ready_statuses' => array('processing'),
            'default_weight' => 2,
            'default_length' => 30,
            'default_width' => 20,
            'default_height' => 10,
            'content_mode' => 'products',
            'content_text' => '',
            'label_format' => 'A6',
            'open_package' => false,
            'sms_recipient' => false,
            'insurance' => 'none',
            'cod_gateways' => array('cod'),
            'rate_source' => 'bnr',
            'manual_rates' => array(),
            'status_after_awb' => '',
            'status_after_pickup' => '',
            'status_after_delivery' => '',
            'auto_create' => false,
            'auto_max_price' => 40,
            'auto_skip_cod' => true,
            'ship_roles' => array('administrator'),
            'delete_data' => false,
            'customer_tracking' => true,
            'eori' => '',
            'vat_number' => '',
            'default_hs_code' => '',
            'default_origin' => 'RO',
            // What the customer sees before buying; nothing of it is on until the owner turns it on
            'buyer_product' => false,
            'buyer_free' => false,
            'buyer_estimate' => false,
            'buyer_near' => false,
            'buyer_open' => false,
            // The couriers need the phone, so it is asked for at checkout once the AWBs are made here
            'phone_required' => true,
            'accent' => '',
            // When an order arrives: days to prepare it, the hour until it leaves the same day, days on the road
            'prep_days' => 1,
            'cutoff' => '14:00',
            'transit_min' => 1,
            'transit_max' => 2,
            'works_saturday' => false,
            // The tracking page of the shop and how the customer reaches the shop from it
            'tracking_page_id' => 0,
            'contact_phone' => '',
            'contact_email' => '',
        );
    }

    /**
     * All settings, defaults included
     *
     * @since    2.0.0
     * @return   array
     */
    public static function all() {
        $saved = get_option(self::OPTION, array());
        return array_merge(self::defaults(), is_array($saved) ? array_intersect_key($saved, self::defaults()) : array());
    }

    /**
     * One setting
     *
     * @since    2.0.0
     * @param    string    $key    Setting name
     * @return   mixed
     */
    public static function get($key) {
        $all = self::all();
        return isset($all[$key]) ? $all[$key] : null;
    }

    /**
     * Save some settings, each one cleaned by its type
     *
     * @since    2.0.0
     * @param    array    $changes    Setting name => new value
     * @return   array    All settings after the change
     */
    public static function update($changes) {
        $changes = self::sanitize((array) $changes);
        // Who may spend the money of the wallet is not decided by those who get the right
        if (!current_user_can('manage_options')) {
            unset($changes['ship_roles']);
        }
        // What is paid, also by itself, is decided only by those who can make AWBs
        if (!EuroParcelComWC_Access::can_ship()) {
            $changes = array_intersect_key($changes, array_flip(self::FREE));
            if (isset($changes['mode']) && $changes['mode'] === self::MODE_FULL) {
                unset($changes['mode']);
            }
        }
        $was_full = self::get('mode') === self::MODE_FULL;
        $settings = array_merge(self::all(), $changes);
        $settings['transit_max'] = max($settings['transit_min'], $settings['transit_max']);
        update_option(self::OPTION, $settings);
        if (isset($changes['mode']) && $changes['mode'] === self::MODE_FULL) {
            self::confirm_site();
            EuroParcelComWC_Shipments::maybe_create_table();
            if (!$was_full) {
                update_option(self::SINCE_OPTION, time(), false);
            }
        } elseif ($was_full && $settings['mode'] !== self::MODE_FULL) {
            EuroParcelComWC_Queue::stop();
        }
        return $settings;
    }

    /**
     * Whether AWBs are managed in WooCommerce
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function is_full() {
        return self::get('mode') === self::MODE_FULL && self::api_key() !== '';
    }

    /**
     * Whether the shop still has the address where AWBs were turned on, so a copy of it spends no money
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function is_same_site() {
        $saved = (string) get_option(self::SITE_OPTION, '');
        return $saved === '' || $saved === self::site();
    }

    /**
     * Turn AWBs on for the address the shop has now
     *
     * @since    2.0.0
     */
    public static function confirm_site() {
        update_option(self::SITE_OPTION, self::site());
    }

    /**
     * Address of the shop without protocol and www, which owners change without copying the shop
     *
     * @since    2.0.0
     * @return   string
     */
    private static function site() {
        return untrailingslashit((string) preg_replace('/^https?:\/\/(www\.)?/i', '', strtolower(home_url())));
    }

    /**
     * The API key of the shop: the one saved here, else, until one is saved here, the first one found in a shipping zone
     *
     * @since    2.0.0
     * @return   string
     */
    public static function api_key() {
        // A key in wp-config.php stays out of the database and of its backups
        if (defined('EUROPARCELCOM_WC_API_KEY') && EUROPARCELCOM_WC_API_KEY) {
            return (string) EUROPARCELCOM_WC_API_KEY;
        }
        $key = get_option(self::KEY_OPTION);
        return $key === false ? self::key_from_zones() : (string) $key;
    }

    /**
     * Save the API key of the shop
     *
     * @since    2.0.0
     * @param    string    $key    API key, empty to disconnect
     */
    public static function set_api_key($key) {
        global $wpdb;
        $key = trim((string) $key);
        update_option(self::KEY_OPTION, $key);
        EuroParcelComWC_Account::forget();
        if ($key !== '') {
            return;
        }
        // Before 2.0 the key was kept in every shipping zone; a disconnected shop keeps none of them
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $zones = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('woocommerce_europarcelcom_wc_shipping_') . '%'));
        foreach ($zones as $name) {
            $zone = get_option($name);
            if (is_array($zone) && isset($zone['api_key'])) {
                unset($zone['api_key'], $zone['europarcel_customer']);
                update_option($name, $zone);
            }
        }
    }

    /**
     * The first shipping zone method that has an API key, for shops connected before 2.0
     *
     * @since    2.0.0
     * @return   array    Method settings, or an empty array
     */
    public static function first_zone_settings() {
        global $wpdb;
        static $found = null;
        if ($found !== null) {
            return $found;
        }
        $found = array();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $instances = $wpdb->get_col("SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE method_id = 'europarcelcom_wc_shipping' ORDER BY is_enabled DESC, instance_id ASC");
        foreach ((array) $instances as $instance_id) {
            $settings = get_option('woocommerce_europarcelcom_wc_shipping_' . absint($instance_id) . '_settings');
            if (is_array($settings) && !empty($settings['api_key'])) {
                $found = $settings;
                break;
            }
        }
        return $found;
    }

    /**
     * API key of a shipping zone, read once per request
     *
     * @since    2.0.0
     * @return   string
     */
    private static function key_from_zones() {
        $settings = self::first_zone_settings();
        return isset($settings['api_key']) ? (string) $settings['api_key'] : '';
    }

    /**
     * Clean the given settings; unknown names are dropped
     *
     * @since    2.0.0
     * @param    array    $input    Setting name => raw value
     * @return   array
     */
    private static function sanitize($input) {
        $clean = array();
        $choices = array(
            'mode' => array('', self::MODE_SIMPLE, self::MODE_FULL),
            'handover' => array('door', 'locker'),
            'content_mode' => array('products', 'categories', 'text'),
            'label_format' => array('A4', 'A6'),
            'insurance' => array('none', 'order'),
            'rate_source' => array('bnr', 'manual'),
        );
        $order_statuses = array_map(array('EuroParcelComWC_Settings', 'bare_status'), array_keys(wc_get_order_statuses()));

        foreach (array_intersect_key($input, self::defaults()) as $key => $value) {
            switch ($key) {
                case 'mode':
                case 'handover':
                case 'content_mode':
                case 'label_format':
                case 'insurance':
                case 'rate_source':
                    if (in_array($value, $choices[$key], true)) {
                        $clean[$key] = $value;
                    }
                    break;
                case 'open_package':
                case 'sms_recipient':
                case 'auto_create':
                case 'auto_skip_cod':
                case 'delete_data':
                case 'customer_tracking':
                case 'buyer_product':
                case 'buyer_free':
                case 'buyer_estimate':
                case 'buyer_near':
                case 'buyer_open':
                case 'phone_required':
                case 'works_saturday':
                    $clean[$key] = rest_sanitize_boolean($value);
                    break;
                case 'sender_address_id':
                case 'billing_address_id':
                case 'preferred_carrier':
                case 'tracking_page_id':
                    $clean[$key] = absint($value);
                    break;
                case 'prep_days':
                case 'transit_min':
                case 'transit_max':
                    $clean[$key] = min($key === 'prep_days' ? 30 : 15, max($key === 'prep_days' ? 0 : 1, absint($value)));
                    break;
                case 'cutoff':
                    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value)) {
                        $clean[$key] = (string) $value;
                    }
                    break;
                case 'accent':
                    $clean[$key] = (string) sanitize_hex_color((string) $value);
                    break;
                case 'contact_email':
                    $clean[$key] = sanitize_email((string) $value);
                    break;
                case 'default_weight':
                case 'default_length':
                case 'default_width':
                case 'default_height':
                    // Left empty, it goes back to the usual parcel: a parcel of nothing would get a price that is too low
                    $value = round((float) wc_format_decimal($value), 2);
                    $clean[$key] = $value > 0 ? $value : self::defaults()[$key];
                    break;
                case 'auto_max_price':
                    // Only an empty field means no limit; something that is not a price changes nothing
                    $price = is_scalar($value) ? round((float) wc_format_decimal($value), 2) : 0;
                    if ($price > 0 || $value === '') {
                        $clean[$key] = $price;
                    }
                    break;
                case 'carriers':
                    $clean[$key] = array_values(array_unique(array_filter(array_map('absint', (array) $value))));
                    break;
                case 'ready_statuses':
                    $clean[$key] = array_values(array_intersect(array_map('sanitize_key', (array) $value), $order_statuses));
                    break;
                case 'ship_roles':
                    // An administrator can never be left out
                    $clean[$key] = array_values(array_unique(array_merge(array('administrator'), array_intersect(array_map('sanitize_key', (array) $value), array_keys(EuroParcelComWC_Access::roles())))));
                    break;
                case 'cod_gateways':
                    $clean[$key] = array_values(array_filter(array_map('sanitize_text_field', (array) $value)));
                    break;
                case 'status_after_awb':
                case 'status_after_pickup':
                case 'status_after_delivery':
                    $value = sanitize_key($value);
                    $clean[$key] = in_array($value, $order_statuses, true) ? $value : '';
                    break;
                case 'dropoff_lockers':
                    $clean[$key] = array();
                    foreach ((array) $value as $carrier_id => $locker) {
                        if (absint($carrier_id) && is_array($locker) && !empty($locker['id'])) {
                            $clean[$key][absint($carrier_id)] = array(
                                'id' => absint($locker['id']),
                                'name' => sanitize_text_field(isset($locker['name']) ? $locker['name'] : ''),
                                'address' => sanitize_text_field(isset($locker['address']) ? $locker['address'] : ''),
                            );
                        }
                    }
                    break;
                case 'manual_rates':
                    $clean[$key] = array();
                    foreach ((array) $value as $currency => $rate) {
                        $currency = strtoupper(sanitize_key($currency));
                        $rate = (float) wc_format_decimal($rate);
                        if (preg_match('/^[A-Z]{3}$/', $currency) && $rate > 0) {
                            $clean[$key][$currency] = $rate;
                        }
                    }
                    break;
                case 'default_hs_code':
                    $digits = preg_replace('/\D/', '', (string) $value);
                    $clean[$key] = in_array(strlen($digits), array(6, 8, 10), true) ? $digits : '';
                    break;
                case 'default_origin':
                    $value = strtoupper(sanitize_key($value));
                    $clean[$key] = preg_match('/^[A-Z]{2}$/', $value) ? $value : 'RO';
                    break;
                case 'content_text':
                    $clean[$key] = mb_substr(sanitize_text_field($value), 0, 100);
                    break;
                default:
                    $clean[$key] = mb_substr(sanitize_text_field($value), 0, 40);
            }
        }
        return $clean;
    }

    /**
     * Order status name without the wc- prefix
     *
     * @since    2.0.0
     * @param    string    $status    Status key
     * @return   string
     */
    public static function bare_status($status) {
        return strpos($status, 'wc-') === 0 ? substr($status, 3) : $status;
    }
}
