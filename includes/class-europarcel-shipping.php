<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * EuroParcel WooCommerce Shipping Method
 *
 * The delivery options the customer sees at checkout: home and locker, each
 * with its own name, price and free delivery rules, set for every shipping zone.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * WooCommerce EuroParcel Shipping Method Class
 *
 * The method ID, the rate IDs, the option names and the keys of the rate meta are
 * read by eAWB and by shops that already use the plugin: they never change.
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Shipping_Method extends WC_Shipping_Method {

    /**
     * Initialize the shipping method
     *
     * @since    1.0.9
     * @param    int    $instance_id    WooCommerce shipping zone instance ID
     */
    public function __construct($instance_id = 0) {
        $this->id = 'europarcelcom_wc_shipping';
        $this->instance_id = absint($instance_id);
        $this->method_title = __('eAWB', 'europarcel-com');
        $this->method_description = __('Delivery to an address or to a locker, with the couriers of your eAWB account.', 'europarcel-com');
        $this->supports = array('shipping-zones', 'instance-settings');
        $this->instance_form_fields = $this->fields();
        $this->title = $this->get_option('title', $this->method_title);
        $this->tax_status = $this->get_option('tax_status', 'taxable');
    }

    /**
     * Settings of the zone, with the script that hides what does not apply
     *
     * @since    2.0.0
     */
    public function admin_options() {
        if (!EuroParcelComWC_Lockers::home_carriers($this->instance_id) && !EuroParcelComWC_Lockers::networks($this->instance_id)) {
            echo '<div class="notice notice-warning inline europarcel-never-saved"><p>' . esc_html__('Customers of this zone do not see eAWB at checkout yet. Check the couriers and the prices below, then save.', 'europarcel-com') . '</p></div>';
        }
        wp_enqueue_script('europarcel-zone', plugins_url('assets/js/europarcel-zone.js', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(), EUROPARCELCOM_WC_VERSION, true);
        parent::admin_options();
    }

    /**
     * Fields of a shipping zone
     *
     * @since    2.0.0
     * @return   array
     */
    private function fields() {
        $classes = array();
        if (is_admin()) {
            foreach (WC()->shipping()->get_shipping_classes() as $class) {
                $classes[$class->slug] = $class->name;
            }
        }
        $price = array('type' => 'price', 'sanitize_callback' => array(__CLASS__, 'clean_price'));
        $free_amount = array(
            'title' => __('Free from', 'europarcel-com'),
            'type' => 'price',
            'default' => 0,
            'placeholder' => '0',
            'description' => __('Order amount from which the delivery is free. 0 means never.', 'europarcel-com'),
            'sanitize_callback' => array(__CLASS__, 'clean_amount'),
        );
        $class_list = array('type' => 'multiselect', 'class' => 'wc-enhanced-select', 'default' => array(), 'options' => $classes);
        return array(
            'section_basic' => array(
                'title' => __('eAWB account', 'europarcel-com'),
                'type' => 'title',
                'description' => is_admin() ? $this->account_line() : '',
            ),
            'title' => array(
                'title' => __('Method title', 'europarcel-com'),
                'type' => 'text',
                'description' => __('Seen only by you, in the list of shipping zones.', 'europarcel-com'),
                'default' => __('eAWB', 'europarcel-com'),
            ),
            'available_services' => array(
                'title' => __('What the customer can choose', 'europarcel-com'),
                'type' => 'multiselect',
                'description' => __('With at least one courier for addresses, the customer sees home delivery. With at least one locker network, the customer sees locker delivery and the map with these lockers.', 'europarcel-com'),
                'class' => 'wc-enhanced-select',
                // Everything is ticked in a new zone; customers see it after the first save
                'default' => array_keys(\EuroparcelComWCShipping\EuroParcelComWC_Constants::getAvailableServices()),
                'options' => \EuroparcelComWCShipping\EuroParcelComWC_Constants::getAvailableServices(),
            ),
            'tax_status' => array(
                'title' => __('Tax status', 'europarcel-com'),
                'type' => 'select',
                'default' => 'taxable',
                'options' => array(
                    'taxable' => __('Taxable', 'europarcel-com'),
                    'none' => __('Not taxable', 'europarcel-com'),
                ),
            ),
            'section_price' => array(
                'title' => __('Price at checkout', 'europarcel-com'),
                'type' => 'title',
            ),
            'price_mode' => array(
                'title' => __('The customer pays', 'europarcel-com'),
                'type' => 'select',
                'default' => 'fixed',
                'options' => array(
                    'fixed' => __('The fixed prices below', 'europarcel-com'),
                    'live' => __('The eAWB price for the address and the weight of each order', 'europarcel-com'),
                ),
                'description' => __('With the eAWB price, the fixed prices are used when eAWB does not answer in 3 seconds or has no price for the address. Free delivery works the same.', 'europarcel-com'),
            ),
            'live_percent' => array(
                'title' => __('Add to the eAWB price (%)', 'europarcel-com'),
                'type' => 'decimal',
                'placeholder' => '0',
                'default' => 0,
                'description' => __('For packaging or to cover returns. A negative number lowers the price.', 'europarcel-com'),
                'sanitize_callback' => array(__CLASS__, 'clean_signed'),
            ),
            'live_amount' => array(
                /* translators: %s: currency of the shop */
                'title' => sprintf(__('Add to the eAWB price (%s)', 'europarcel-com'), get_option('woocommerce_currency')),
                'type' => 'price',
                'placeholder' => '0',
                'default' => 0,
                'sanitize_callback' => array(__CLASS__, 'clean_signed'),
            ),
            'live_round' => array(
                'title' => __('Round the price', 'europarcel-com'),
                'type' => 'select',
                'default' => '',
                'options' => array(
                    '' => __('No', 'europarcel-com'),
                    '1' => __('Up to the next whole number', 'europarcel-com'),
                    '99' => __('Up to the next price ending in ,99', 'europarcel-com'),
                ),
            ),
            'section_home_delivery' => array(
                'title' => __('Delivery to an address', 'europarcel-com'),
                'type' => 'title',
            ),
            'title_for_h2h' => array(
                'title' => __('Name at checkout', 'europarcel-com'),
                'type' => 'text',
                'default' => __('Home delivery', 'europarcel-com'),
            ),
            'fixed_price_h2h' => array(
                'title' => __('Fixed price', 'europarcel-com'),
                'default' => 15,
            ) + $price,
            'free_shipping_amount_to_home' => $free_amount,
            'free_shipping_classes_to_home' => array(
                'title' => __('Shipping classes with free home delivery', 'europarcel-com'),
                'description' => __('Free when all the products of the order are in these classes.', 'europarcel-com'),
            ) + $class_list,
            'section_locker_delivery' => array(
                'title' => __('Locker delivery', 'europarcel-com'),
                'type' => 'title',
                'description' => __('Lockers are only in Romania, so customers from other countries do not see this option.', 'europarcel-com'),
            ),
            'title_for_h2l' => array(
                'title' => __('Name at checkout', 'europarcel-com'),
                'type' => 'text',
                'default' => '',
                'placeholder' => $this->locker_label(array(6, 3)),
                'description' => __('Left empty, it says the names of the locker networks you chose.', 'europarcel-com'),
            ),
            'fixed_price_h2l' => array(
                'title' => __('Fixed price', 'europarcel-com'),
                'default' => 15,
            ) + $price,
            'free_shipping_amount_to_locker' => $free_amount,
            'free_shipping_classes_to_locker' => array(
                'title' => __('Shipping classes with free locker delivery', 'europarcel-com'),
                'description' => __('Free when all the products of the order are in these classes.', 'europarcel-com'),
            ) + $class_list,
            'excluded_locker_classes' => array(
                'title' => __('Shipping classes that do not fit in a locker', 'europarcel-com'),
                'description' => __('With one of these products in the cart, the customer does not see locker delivery.', 'europarcel-com'),
            ) + $class_list,
        );
    }

    /**
     * Where the prices, the lockers and the AWBs come from, with the link that changes it
     *
     * @since    2.0.0
     * @return   string
     */
    private function account_line() {
        $connected = EuroParcelComWC_Settings::api_key() !== '';
        return sprintf(
            '%1$s <a href="%2$s">%3$s</a>',
            $connected ? esc_html__('The shop is connected to eAWB.', 'europarcel-com') : esc_html__('The shop is not connected to eAWB yet, so the orders do not get there.', 'europarcel-com'),
            esc_url(admin_url('admin.php?page=wc-settings&tab=shipping&section=eawb')),
            $connected ? esc_html__('eAWB settings', 'europarcel-com') : esc_html__('Connect it', 'europarcel-com')
        );
    }

    /**
     * Price typed by the shop owner; an empty one is refused, 0 is a price
     *
     * @since    2.0.0
     * @param    string    $value    Typed value
     * @return   string
     * @throws   Exception    Shown above the form
     */
    public static function clean_price($value) {
        $price = wc_format_decimal(trim((string) wp_unslash($value)));
        if ($price === '' || (float) $price < 0) {
            throw new Exception(esc_html__('Write the fixed price of the delivery. 0 means that it is always free.', 'europarcel-com'));
        }
        return $price;
    }

    /**
     * Amount typed by the shop owner, 0 when empty
     *
     * @since    2.0.0
     * @param    string    $value    Typed value
     * @return   string
     */
    public static function clean_amount($value) {
        return (string) max(0, (float) wc_format_decimal(trim((string) wp_unslash($value))));
    }

    /**
     * Number typed by the shop owner that can be below 0
     *
     * @since    2.0.0
     * @param    string    $value    Typed value
     * @return   string
     */
    public static function clean_signed($value) {
        return (string) (float) wc_format_decimal(trim((string) wp_unslash($value)));
    }

    /**
     * Add the delivery options of the zone for a package
     *
     * @since    1.0.9
     * @param    array    $package    WooCommerce package data with contents and destination
     */
    public function calculate_shipping($package = array()) {
        $facts = $this->package_facts($package);
        if (EuroParcelComWC_Lockers::home_carriers($this->instance_id)) {
            $label = trim((string) $this->get_option('title_for_h2h'));
            $this->offer('h2h', $facts['free_home'], $package, $label !== '' ? $label : __('Home delivery', 'europarcel-com'), array('carrier_id' => 0, 'service_id' => 1));
        }

        $networks = EuroParcelComWC_Lockers::networks($this->instance_id);
        $country = isset($package['destination']['country']) ? $package['destination']['country'] : '';
        // Lockers are only in Romania
        if (!$networks || !$facts['fits_locker'] || !in_array($country, array('', 'RO'), true)) {
            return;
        }
        $locker = EuroParcelComWC_Lockers::current($this->instance_id);
        $label = trim((string) $this->get_option('title_for_h2l'));
        $this->offer('locker', $facts['free_locker'], $package, $label !== '' ? $label : $this->locker_label($networks), array(
            'service_id' => 2,
            'is_locker' => true,
            'fixed_location_id' => $locker ? $locker['locker_id'] : 0,
            'carrier_id' => $locker ? $locker['carrier_id'] : 0,
            '_europarcel_locker_name' => $locker ? $locker['locker_name'] : '',
            '_europarcel_locker_address' => $locker ? $locker['locker_address'] : '',
            '_europarcel_locker_locality' => $locker ? $locker['locker_locality'] : '',
            '_europarcel_locker_county' => $locker ? $locker['locker_county'] : '',
        ));
    }

    /**
     * What the rules need to know about a package
     *
     * @since    2.0.0
     * @param    array    $package    Package
     * @return   array    free_home, free_locker, fits_locker
     */
    private function package_facts($package) {
        $free = array('home' => (array) $this->get_option('free_shipping_classes_to_home'), 'locker' => (array) $this->get_option('free_shipping_classes_to_locker'));
        $excluded = array_filter((array) $this->get_option('excluded_locker_classes'));
        $all = array('home' => true, 'locker' => true);
        $fits = true;
        $items = 0;
        foreach (isset($package['contents']) ? (array) $package['contents'] : array() as $line) {
            if (!$line['data']->needs_shipping()) {
                continue;
            }
            $items++;
            $class = $line['data']->get_shipping_class();
            foreach ($all as $way => $still) {
                $all[$way] = $still && $class !== '' && in_array($class, $free[$way], true);
            }
            $fits = $fits && !($class !== '' && in_array($class, $excluded, true));
        }
        $coupon = self::has_free_delivery_coupon($package);
        $amount = self::cart_amount();
        return array(
            'free_home' => $coupon || ($items && $all['home']) || $this->is_over('free_shipping_amount_to_home', $amount),
            'free_locker' => $coupon || ($items && $all['locker']) || $this->is_over('free_shipping_amount_to_locker', $amount),
            'fits_locker' => $fits,
        );
    }

    /**
     * Whether the cart reaches the amount from which the delivery is free
     *
     * @since    2.0.0
     * @param    string    $setting    Setting with the amount
     * @param    float     $amount     Cart amount
     * @return   bool
     */
    private function is_over($setting, $amount) {
        $limit = (float) $this->get_option($setting);
        return $limit > 0 && $amount >= $limit;
    }

    /**
     * Whether a coupon of the cart gives free delivery
     *
     * @since    2.0.0
     * @param    array    $package    Package
     * @return   bool
     */
    private static function has_free_delivery_coupon($package) {
        $codes = isset($package['applied_coupons']) ? (array) $package['applied_coupons'] : (WC()->cart ? WC()->cart->get_applied_coupons() : array());
        foreach ($codes as $code) {
            $coupon = new WC_Coupon($code);
            if ($coupon->get_free_shipping()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Products in the cart after discounts, with tax, in the currency the shop owner types prices in
     *
     * @since    2.0.0
     * @return   float
     */
    private static function cart_amount() {
        if (!WC()->cart) {
            return 0.0;
        }
        $amount = (float) WC()->cart->get_cart_contents_total() + (float) WC()->cart->get_cart_contents_tax();
        $converted = EuroParcelComWC_Currency::convert($amount, get_woocommerce_currency(), get_option('woocommerce_currency'));
        return $converted === null ? $amount : $converted;
    }

    /**
     * Name of locker delivery while the price depends on the locker that is not chosen yet
     *
     * @since    2.0.0
     * @param    string    $label    Name at checkout
     * @return   string
     */
    private static function from($label) {
        /* translators: %s: name of locker delivery at checkout; the lowest price follows */
        return sprintf(__('%s, from', 'europarcel-com'), $label);
    }

    /**
     * The classic checkout writes a colon between the name and the price; after "from" it is not needed
     *
     * @since    2.0.0
     * @param    string              $text    Name and price
     * @param    WC_Shipping_Rate    $rate    Rate
     * @return   string
     */
    public static function full_label($text, $rate) {
        $label = $rate->get_label();
        $ending = self::from('');
        return $rate->get_method_id() === 'europarcelcom_wc_shipping' && substr($label, -strlen($ending)) === $ending ? str_replace($label . ':', $label, $text) : $text;
    }

    /**
     * Add one delivery option
     *
     * Prices are always in the currency of the shop: plugins that sell in several
     * currencies change them afterwards, as they do for every shipping method.
     *
     * @since    2.0.0
     * @param    string    $way        h2h or locker
     * @param    bool      $is_free    Free for this package
     * @param    array     $package    Package
     * @param    string    $label      Name at checkout
     * @param    array     $meta       Rate meta, kept on the order
     */
    private function offer($way, $is_free, $package, $label, $meta) {
        $cost = 0;
        if (!$is_free) {
            $cost = $this->get_option($way === 'h2h' ? 'fixed_price_h2h' : 'fixed_price_h2l');
            if ($this->get_option('price_mode') === 'live') {
                $live = EuroParcelComWC_Live_Price::get($this, $package, $meta);
                $cost = $live === null ? $cost : $live;
                if ($live !== null && $way === 'locker' && empty($meta['carrier_id']) && EuroParcelComWC_Live_Price::is_by_network($this, $package, EuroParcelComWC_Lockers::networks($this->instance_id))) {
                    $label = self::from($label);
                }
            }
        }
        $this->add_rate(array(
            'id' => $this->id . ':' . $this->instance_id . ($is_free ? '_free_' : '_fixed_') . $way,
            'label' => $label,
            'cost' => $cost,
            'package' => $package,
            'meta_data' => $meta,
        ));
    }

    /**
     * Name of locker delivery that says where the parcel can be picked up
     *
     * @since    2.0.0
     * @param    int[]    $networks    Couriers whose lockers are offered
     * @return   string
     */
    private function locker_label($networks) {
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $names = array();
        foreach ($networks as $carrier_id) {
            if (!empty($carriers[$carrier_id]['locker'])) {
                $names[] = $carriers[$carrier_id]['locker'];
            }
        }
        /* translators: %s: names of the locker networks */
        return sprintf(__('Locker pickup: %s', 'europarcel-com'), implode(', ', $names));
    }
}
