<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lockers at checkout
 *
 * Which networks a shipping zone offers, which locker the customer chose, and
 * whether it still fits the address. The choice stays in the session and, for
 * customers with an account, in their profile, in the same places as before 2.0.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Lockers {

    const METHOD = 'europarcelcom_wc_shipping';
    const SESSION = 'locker_info';
    const USER_META = 'europarcelcom_wc_carrier_lockers';

    /**
     * Couriers of a zone that deliver to an address
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     * @return   int[]
     */
    public static function home_carriers($instance_id) {
        return self::carriers($instance_id, 1);
    }

    /**
     * Couriers of a zone whose lockers the customer can choose
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     * @return   int[]
     */
    public static function networks($instance_id) {
        return self::carriers($instance_id, 2);
    }

    /**
     * Couriers a zone offers for a service
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     * @param    int    $service_id     1 home, 2 locker
     * @return   int[]
     */
    private static function carriers($instance_id, $service_id) {
        $settings = self::zone_settings($instance_id);
        $services = isset($settings['available_services']) ? array_filter((array) $settings['available_services']) : array();
        $chosen = array_filter(\EuroparcelComWCShipping\EuroParcelComWC_Constants::getSettingsServices($services), function ($service) use ($service_id) {
            return $service['service_id'] === $service_id;
        });
        return array_values(array_map('intval', wp_list_pluck($chosen, 'carrier_id')));
    }

    /**
     * Settings of a shipping zone method
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     * @return   array
     */
    private static function zone_settings($instance_id) {
        $settings = get_option('woocommerce_' . self::METHOD . '_' . absint($instance_id) . '_settings');
        return is_array($settings) ? $settings : array();
    }

    /**
     * Whether customers see eAWB at checkout, for the owner who only connected the account
     *
     * @since    2.0.0
     * @return   array    state (ok, no_zone or empty), zones (names of the zones with nothing to choose, when all are like that)
     */
    public static function checkout_state() {
        $empty = array();
        $zones = WC_Shipping_Zones::get_zones();
        $rest = new WC_Shipping_Zone(0);
        $zones[] = array('zone_name' => $rest->get_zone_name(), 'shipping_methods' => $rest->get_shipping_methods());
        foreach ($zones as $zone) {
            foreach ($zone['shipping_methods'] as $method) {
                if ($method->id !== self::METHOD || $method->enabled !== 'yes') {
                    continue;
                }
                if (self::home_carriers($method->instance_id) || self::networks($method->instance_id)) {
                    return array('state' => 'ok', 'zones' => array());
                }
                $empty[] = $zone['zone_name'];
            }
        }
        return array('state' => $empty ? 'empty' : 'no_zone', 'zones' => $empty);
    }

    /**
     * Whether any zone shows the eAWB price at checkout
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function has_live_price() {
        global $wpdb;
        static $found = null;
        if ($found !== null) {
            return $found;
        }
        $found = false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $instances = $wpdb->get_col($wpdb->prepare("SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE method_id = %s AND is_enabled = 1", self::METHOD));
        foreach ((array) $instances as $instance_id) {
            $settings = self::zone_settings($instance_id);
            $found = $found || (isset($settings['price_mode']) && $settings['price_mode'] === 'live');
        }
        return $found;
    }

    /**
     * Zone method of a locker rate
     *
     * @since    2.0.0
     * @param    string    $rate_id    Rate ID, like europarcelcom_wc_shipping:3_fixed_locker
     * @return   int    0 for any other rate
     */
    public static function instance_of($rate_id) {
        return preg_match('/^' . self::METHOD . ':(\d+)_\w*locker$/', (string) $rate_id, $match) ? (int) $match[1] : 0;
    }

    /**
     * Keep the way of delivery the customer chose when its rate changes between paid and free
     *
     * The two have different ids, so WooCommerce would go back to the first rate: a coupon would
     * send home a parcel that the customer wants in a locker.
     *
     * @since    2.0.0
     * @param    string    $default    Rate WooCommerce is about to choose
     * @param    array     $rates      Rate id => rate
     * @param    string    $chosen     Rate chosen before
     * @return   string
     */
    public static function keep_way($default, $rates, $chosen) {
        if (!preg_match('/^(' . self::METHOD . ':\d+)_(?:fixed|free)_(h2h|locker)$/', (string) $chosen, $way)) {
            return $default;
        }
        foreach (array('_free_', '_fixed_') as $price) {
            if (isset($rates[$way[1] . $price . $way[2]])) {
                return $way[1] . $price . $way[2];
            }
        }
        // The address moved to a zone with its own rates: the way of delivery stays
        foreach (array_keys($rates) as $rate_id) {
            if (preg_match('/^' . self::METHOD . ':\d+_(?:fixed|free)_' . $way[2] . '$/', (string) $rate_id)) {
                return $rate_id;
            }
        }
        return $default;
    }

    /**
     * Zone method of the locker rate chosen in the cart
     *
     * @since    2.0.0
     * @return   int    0 when the customer did not choose locker delivery
     */
    public static function chosen_instance() {
        foreach ((array) (WC()->session ? WC()->session->get('chosen_shipping_methods', array()) : array()) as $rate_id) {
            $instance_id = self::instance_of($rate_id);
            if ($instance_id) {
                return $instance_id;
            }
        }
        return 0;
    }

    /**
     * Locker chosen for a zone, only while the zone still offers its network
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     * @return   array|null    locker_id, carrier_id, carrier_name, locker_name, locker_address, locker_locality, locker_county, for_county
     */
    public static function current($instance_id) {
        $user_id = get_current_user_id();
        $saved = $user_id ? get_user_meta($user_id, self::USER_META, true) : array();
        $in_session = WC()->session ? WC()->session->get(self::SESSION) : null;
        // What was chosen now comes before what the account remembers from another order, also after the address moved to another zone
        $found = array(
            is_array($in_session) ? $in_session : null,
            is_array($saved) && isset($saved[$instance_id]) ? $saved[$instance_id] : null,
        );
        $networks = self::networks($instance_id);
        foreach ($found as $locker) {
            if (is_array($locker) && !empty($locker['locker_id']) && isset($locker['carrier_id']) && in_array((int) $locker['carrier_id'], $networks, true)) {
                return array_merge(array('carrier_name' => '', 'locker_name' => '', 'locker_address' => '', 'locker_locality' => '', 'locker_county' => '', 'for_county' => ''), $locker, array('instance_id' => (int) $instance_id));
            }
        }
        return null;
    }

    /**
     * Save the locker chosen by the customer
     *
     * @since    2.0.0
     * @param    int      $instance_id    Shipping zone method
     * @param    array    $locker         locker_id, carrier_id, carrier_name, locker_name, locker_address, locker_locality, locker_county
     * @return   bool    False when the zone does not offer this network
     */
    public static function choose($instance_id, $locker) {
        if (empty($locker['locker_id']) || !in_array((int) $locker['carrier_id'], self::networks($instance_id), true)) {
            return false;
        }
        self::save($instance_id, $locker);
        return true;
    }

    /**
     * The customer keeps the locker for the address typed now
     *
     * @since    2.0.0
     * @param    int    $instance_id    Shipping zone method
     */
    public static function keep($instance_id) {
        $locker = self::current($instance_id);
        if ($locker) {
            self::save($instance_id, $locker);
        }
    }

    /**
     * Write the locker, together with the county it was chosen for
     *
     * @since    2.0.0
     * @param    int      $instance_id    Shipping zone method
     * @param    array    $locker         Locker
     */
    private static function save($instance_id, $locker) {
        $locker = array_merge($locker, array('instance_id' => (int) $instance_id, 'for_county' => self::address()['state']));
        WC()->session->set(self::SESSION, $locker);
        $user_id = get_current_user_id();
        if ($user_id) {
            $saved = get_user_meta($user_id, self::USER_META, true);
            update_user_meta($user_id, self::USER_META, array((int) $instance_id => $locker) + (is_array($saved) ? $saved : array()));
        }
        // The locker is written on the rate, so the rates are made again
        foreach (WC()->cart ? array_keys(WC()->cart->get_shipping_packages()) : array() as $key) {
            WC()->session->set('shipping_for_package_' . $key, false);
        }
    }

    /**
     * Address typed by the customer
     *
     * @since    2.0.0
     * @return   array    country, state, city
     */
    private static function address() {
        $customer = WC()->customer;
        return array(
            'country' => $customer ? (string) $customer->get_shipping_country() : '',
            'state' => $customer ? (string) $customer->get_shipping_state() : '',
            'city' => $customer ? (string) $customer->get_shipping_city() : '',
        );
    }

    /**
     * Question for a customer whose address moved to another county after the locker was chosen
     *
     * Lockers of the same county raise no question: the nearest one is often in the next town.
     *
     * @since    2.0.0
     * @param    array    $locker    Locker
     * @return   string    Empty when the locker fits the address
     */
    private static function question($locker) {
        $address = self::address();
        if ($address['state'] === '' || $address['country'] !== 'RO' || $address['state'] === $locker['for_county']) {
            return '';
        }
        $states = WC()->countries->get_states('RO');
        $county = isset($states[$address['state']]) ? html_entity_decode($states[$address['state']], ENT_QUOTES, 'UTF-8') : $address['state'];
        // The map writes the county as a name, sometimes without diacritics
        if ($locker['locker_county'] === '' || self::plain($locker['locker_county']) === self::plain($county) || $locker['locker_county'] === $address['state']) {
            return '';
        }
        return sprintf(
            /* translators: 1: town of the address, 2: town of the locker */
            __('Your address is in %1$s, but the chosen locker is in %2$s. Do you keep it?', 'europarcel-com'),
            $address['city'] !== '' ? $address['city'] : $county,
            $locker['locker_locality'] !== '' ? $locker['locker_locality'] : $locker['locker_county']
        );
    }

    /**
     * Name without diacritics, for comparing
     *
     * @since    2.0.0
     * @param    string    $name    Name
     * @return   string
     */
    private static function plain($name) {
        return preg_replace('/[^a-z]/', '', strtolower(remove_accents(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8'))));
    }

    /**
     * Everything the checkout shows for the chosen locker rate
     *
     * @since    2.0.0
     * @return   array    instance (0 when locker delivery is not chosen), networks, county, town, locker, question, cod
     */
    public static function view() {
        $instance_id = self::chosen_instance();
        // cod tells the script which payment method the prices were made for
        $view = array('instance' => $instance_id, 'networks' => array(), 'county' => '', 'town' => '', 'locker' => null, 'question' => '', 'cod' => EuroParcelComWC_Live_Price::is_cod());
        if (!$instance_id) {
            return $view;
        }
        $address = self::address();
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $prices = EuroParcelComWC_Live_Price::of_networks($instance_id, self::networks($instance_id));
        foreach (self::networks($instance_id) as $carrier_id) {
            $logo = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_locker_logo($carrier_id);
            $view['networks'][] = array('id' => $carrier_id, 'name' => $carriers[$carrier_id]['locker'], 'logo' => $logo ? $logo['url'] : $carriers[$carrier_id]['logo'], 'price' => isset($prices[$carrier_id]) ? $prices[$carrier_id] : '');
        }
        $view['county'] = $address['country'] === 'RO' ? $address['state'] : '';
        $view['town'] = $address['city'];
        $locker = self::current($instance_id);
        if ($locker) {
            $logo = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_locker_logo($locker['carrier_id']);
            $view['locker'] = array(
                'id' => (string) $locker['locker_id'],
                'name' => $locker['locker_name'],
                'address' => implode(', ', array_filter(array($locker['locker_address'], $locker['locker_locality']), 'strlen')),
                'logo' => $logo ? $logo['url'] : '',
                'network' => $carriers[(int) $locker['carrier_id']]['locker'],
            );
            $view['question'] = self::question($locker);
        }
        return $view;
    }

    /**
     * What stops an order with locker delivery
     *
     * @since    2.0.0
     * @return   string|null    Message for the customer, null when nothing does
     */
    public static function problem() {
        $instance_id = self::chosen_instance();
        if (!$instance_id) {
            return null;
        }
        $locker = self::current($instance_id);
        if (!$locker) {
            return __('Please select a delivery locker before placing your order.', 'europarcel-com');
        }
        $question = self::question($locker);
        return $question !== '' ? $question : null;
    }

    /**
     * Lockers of a network in a county
     *
     * @since    2.0.0
     * @param    int       $carrier_id    Courier
     * @param    string    $county        County code of WooCommerce, like CJ
     * @return   array|WP_Error    List of id, carrier_id, name, address, locality, dropoff
     */
    public static function in_county($carrier_id, $county) {
        $states = WC()->countries->get_states('RO');
        if (!$carrier_id || !isset($states[$county])) {
            return array();
        }
        $cache = 'europarcelcomwc_lck_' . $carrier_id . '_' . $county;
        $list = get_transient($cache);
        if (is_array($list)) {
            return $list;
        }
        // Customers do not wait one after another for an eAWB that does not answer
        $unreachable = 'europarcelcomwc_lck_failed_' . $carrier_id;
        if (get_transient($unreachable)) {
            return new WP_Error(EuroParcelComWC_Api::NO_ANSWER, __('The list of lockers did not load.', 'europarcel-com'), array('status' => 503));
        }
        $response = EuroParcelComWC_Api::get('locations/fixedlocations/RO', array('carrier_id' => $carrier_id, 'county_name' => remove_accents(html_entity_decode($states[$county], ENT_QUOTES, 'UTF-8'))), 15);
        if (is_wp_error($response)) {
            set_transient($unreachable, 1, 30);
            return $response;
        }
        $list = array();
        foreach ($response as $locker) {
            if (!empty($locker['is_active'])) {
                $list[] = array(
                    'id' => absint($locker['id']),
                    'carrier_id' => (int) $carrier_id,
                    'name' => sanitize_text_field((string) $locker['name']),
                    'address' => sanitize_text_field((string) $locker['address']),
                    'locality' => sanitize_text_field((string) $locker['locality_name']),
                    'dropoff' => !empty($locker['allows_drop_off']),
                );
            }
        }
        set_transient($cache, $list, 12 * HOUR_IN_SECONDS);
        return $list;
    }
}
