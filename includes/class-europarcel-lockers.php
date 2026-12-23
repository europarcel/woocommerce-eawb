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
        // The county was changed and the town not yet: "in Cluj-Napoca, but the locker is in Cluj-Napoca" asks nothing
        if ($address['city'] !== '' && self::plain($address['city']) === self::plain($locker['locker_locality'])) {
            return '';
        }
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
     * @return   array    instance (0 when locker delivery is not chosen), networks, county, town, street, home, locker, question, near, phone, free, days, cod
     */
    public static function view() {
        $instance_id = self::chosen_instance();
        // cod tells the script which payment method the prices were made for
        $view = array('instance' => $instance_id, 'networks' => array(), 'county' => '', 'town' => '', 'street' => '', 'home' => null, 'locker' => null, 'question' => '', 'near' => (bool) EuroParcelComWC_Settings::get('buyer_near'), 'phone' => '', 'free' => EuroParcelComWC_Buyer::cart_state(), 'days' => EuroParcelComWC_Buyer::cart_days(), 'cod' => EuroParcelComWC_Live_Price::is_cod());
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
        // The lockers on the customer's own street come first
        $view['street'] = $address['country'] === 'RO' && WC()->customer ? (string) WC()->customer->get_shipping_address_1() : '';
        $view['home'] = self::home_rate();
        $view['phone'] = self::phone();
        $locker = self::current($instance_id);
        if ($locker) {
            $now = WC()->session ? WC()->session->get(self::SESSION) : null;
            $logo = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_locker_logo($locker['carrier_id']);
            $view['locker'] = array(
                'id' => (string) $locker['locker_id'],
                'carrier' => (int) $locker['carrier_id'],
                'name' => self::readable($locker['locker_name'], (int) $locker['carrier_id']),
                'address' => self::readable(implode(', ', array_filter(array($locker['locker_address'], $locker['locker_locality']), 'strlen'))),
                'logo' => $logo ? $logo['url'] : '',
                'network' => $carriers[(int) $locker['carrier_id']]['locker'],
                // Remembered from another order, not chosen now
                'last' => !is_array($now) || empty($now['locker_id']) || (string) $now['locker_id'] !== (string) $locker['locker_id'],
            );
            $view['question'] = self::question($locker);
        }
        return $view;
    }

    /**
     * Home delivery offered next to the locker, the way out for a town without lockers
     *
     * @since    2.0.0
     * @return   array|null    id, package (its key), price (text); null when the shop does not deliver home
     */
    private static function home_rate() {
        $chosen = WC()->session ? (array) WC()->session->get('chosen_shipping_methods', array()) : array();
        foreach (WC()->shipping()->get_packages() as $key => $package) {
            if (!isset($chosen[$key]) || !self::instance_of($chosen[$key])) {
                continue;
            }
            foreach (isset($package['rates']) ? (array) $package['rates'] : array() as $rate_id => $rate) {
                if (!preg_match('/^' . self::METHOD . ':\d+_(?:fixed|free)_h2h$/', (string) $rate_id)) {
                    continue;
                }
                $cost = (float) $rate->get_cost() + (WC()->cart->display_prices_including_tax() ? (float) $rate->get_shipping_tax() : 0.0);
                return array('id' => (string) $rate_id, 'package' => $key, 'price' => $cost > 0 ? html_entity_decode(wp_strip_all_tags(wc_price($cost)), ENT_QUOTES, 'UTF-8') : __('Free', 'europarcel-com'));
            }
        }
        return null;
    }

    /**
     * What stops an order with locker delivery
     *
     * @since    2.0.0
     * @param    string|null    $phone    Phone of the order, null when the checkout has no field for it
     * @return   string|null    Message for the customer, null when nothing does
     */
    public static function problem($phone) {
        $instance_id = self::chosen_instance();
        if (!$instance_id) {
            return null;
        }
        $locker = self::current($instance_id);
        if (!$locker) {
            return __('Please select a delivery locker before placing your order.', 'europarcel-com');
        }
        $question = self::question($locker);
        if ($question !== '') {
            return $question;
        }
        // Asked for together with the lockers in the checkout, so a shop that only updates the plugin loses no order
        if ($phone !== null && EuroParcelComWC_Settings::get('buyer_near') && !self::is_mobile($phone)) {
            return __('Write your mobile phone number: the code that opens the locker comes there.', 'europarcel-com');
        }
        return null;
    }

    /**
     * Whether a phone gets the SMS with the code: a Romanian mobile number, the only one the couriers take for a locker
     *
     * The checkout scripts have the same rule in isMobile() of europarcel-lockers.js.
     *
     * @since    2.0.0
     * @param    string    $phone    Phone as it was typed
     * @return   bool
     */
    private static function is_mobile($phone) {
        return (bool) preg_match('/^(?:(?:\+|00)400?|40|0)7\d{8}$/', preg_replace('/[^\d+]/', '', (string) $phone));
    }

    /**
     * Name or address of a locker as people write it: some couriers write everything in capitals and leave out the name of their network
     *
     * What the order keeps does not change, because eAWB reads it from there. The checkout scripts have the same rule in named() of europarcel-lockers.js.
     *
     * @since    2.0.0
     * @param    string    $text          Name or address
     * @param    int       $carrier_id    Courier, for a name
     * @return   string
     */
    public static function readable($text, $carrier_id = 0) {
        $text = (string) $text;
        if ($carrier_id) {
            $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
            $network = isset($carriers[(int) $carrier_id]) ? $carriers[(int) $carrier_id]['locker'] : '';
            // "FANbox Aleea Borsec 4 CJ": the county is in the address
            if (preg_match('/^(.{6,}) ([A-Z]{2})$/', $text, $match) && array_key_exists($match[2], (array) WC()->countries->get_states('RO'))) {
                $text = $match[1];
            }
            if ($text === '' || $network === '' || stripos($text, strtok($network, ' ')) !== false) {
                return $text;
            }
            $text = $network . ' ' . $text;
        }
        return (string) preg_replace_callback('/\p{Lu}{4,}/u', function ($word) {
            return mb_substr($word[0], 0, 1) . mb_strtolower(mb_substr($word[0], 1));
        }, $text);
    }

    /**
     * Phone where the courier sends the code of the locker
     *
     * @since    2.0.0
     * @return   string
     */
    public static function phone() {
        $customer = WC()->customer;
        $phone = $customer ? trim((string) $customer->get_shipping_phone()) : '';
        return $phone === '' && $customer ? trim((string) $customer->get_billing_phone()) : $phone;
    }

    /**
     * Lockers of a network in a county
     *
     * @since    2.0.0
     * @param    int       $carrier_id    Courier
     * @param    string    $county        County code of WooCommerce, like CJ
     * @return   array|WP_Error    List of id, carrier_id, name, address, locality, dropoff, lat, lng (0 when not known), hours, card (null when not known)
     */
    public static function in_county($carrier_id, $county) {
        $states = WC()->countries->get_states('RO');
        if (!$carrier_id || !isset($states[$county])) {
            return array();
        }
        // The number changes together with what is kept for each locker
        $cache = 'europarcelcomwc_lck3_' . $carrier_id . '_' . $county;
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
                    'lat' => isset($locker['coordinates']['lat']) ? round((float) $locker['coordinates']['lat'], 5) : 0.0,
                    'lng' => isset($locker['coordinates']['long']) ? round((float) $locker['coordinates']['long'], 5) : 0.0,
                    'hours' => self::hours(isset($locker['schedule']) ? $locker['schedule'] : null),
                    'card' => empty($locker['payment_type']) || !is_string($locker['payment_type']) ? null : stripos($locker['payment_type'], 'card') !== false,
                );
            }
        }
        set_transient($cache, $list, 12 * HOUR_IN_SECONDS);
        return $list;
    }

    /**
     * Opening hours, days with the same hours together
     *
     * @since    2.0.0
     * @param    mixed    $schedule    List of day (1 Monday to 7 Sunday), openingHour, closingHour
     * @return   array    List of first day, last day, from, to; empty when they are not known for every day given
     */
    private static function hours($schedule) {
        $schedule = is_string($schedule) ? json_decode($schedule, true) : $schedule;
        $days = array();
        foreach (is_array($schedule) ? $schedule : array() as $line) {
            $day = isset($line['day']) ? (int) $line['day'] : 0;
            $from = isset($line['openingHour']) ? substr((string) $line['openingHour'], 0, 5) : '';
            $to = isset($line['closingHour']) ? substr((string) $line['closingHour'], 0, 5) : '';
            if ($day < 1 || $day > 7 || !preg_match('/^\d\d:\d\d$/', $from) || !preg_match('/^\d\d:\d\d$/', $to)) {
                return array();
            }
            $days[$day] = array($from, $to);
        }
        ksort($days);
        $groups = array();
        foreach ($days as $day => $hours) {
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last][1] === $day - 1 && array_slice($groups[$last], 2) === $hours) {
                $groups[$last][1] = $day;
            } else {
                $groups[] = array($day, $day, $hours[0], $hours[1]);
            }
        }
        return $groups;
    }

    /**
     * Opening hours in the language of the customer
     *
     * @since    2.0.0
     * @param    array    $groups    Hours kept for a locker
     * @return   string   Empty when they are not known and for a locker that is always open, as almost all are
     */
    public static function hours_text($groups) {
        global $wp_locale;
        $texts = array();
        foreach ((array) $groups as $group) {
            list($first, $last, $from, $to) = $group;
            $is_open = $from === '00:00' && in_array($to, array('00:00', '23:59', '24:00'), true);
            $hours = $is_open ? __('open day and night', 'europarcel-com') : $from . ' – ' . $to;
            if ($first === 1 && $last === 7) {
                return $is_open ? '' : $hours;
            }
            $names = array_map(function ($day) use ($wp_locale) {
                return $wp_locale->get_weekday_abbrev($wp_locale->get_weekday($day % 7));
            }, $first === $last ? array($first) : array($first, $last));
            $texts[] = implode(' – ', $names) . ' ' . $hours;
        }
        return implode(', ', $texts);
    }
}
