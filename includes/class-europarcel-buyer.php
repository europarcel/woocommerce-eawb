<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the customer reads before buying
 *
 * When the order arrives and what the delivery costs on the product page, how much is left until
 * free delivery, and the days under the delivery methods. Each part is off until the owner turns it
 * on, and all of them take the letters and the colour of the shop.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Buyer {

    const STYLE = 'europarcel-buyer';
    const AJAX = 'europarcelcomwc_product_box';

    /** Couriers that open the parcel in front of the customer: Cargus, DPD, FAN Courier, Sameday, Dragon Star */
    const OPENING = array(1, 2, 3, 6, 14);

    /**
     * Settings that are not saved yet, while preview() draws them
     *
     * @var array
     */
    private static $draft = array();

    /**
     * Register the hooks of the parts that are on
     *
     * @since    2.0.0
     */
    public static function register() {
        add_action('wp_enqueue_scripts', array(__CLASS__, 'early_style'));
        if (self::on_product()) {
            add_action('woocommerce_after_add_to_cart_form', array(__CLASS__, 'product_box'), 15);
            add_action('wc_ajax_' . self::AJAX, array(__CLASS__, 'ajax_product_box'));
        }
        if (self::get('buyer_free')) {
            add_action('woocommerce_proceed_to_checkout', array(__CLASS__, 'cart_progress'), 5);
            add_action('woocommerce_review_order_after_shipping', array(__CLASS__, 'checkout_progress'), 20);
        }
        if (self::get('buyer_estimate')) {
            // Read when the rate is shown, so the days are right also for rates kept in the session since yesterday
            add_filter('woocommerce_shipping_rate_delivery_time', array(__CLASS__, 'rate_time'), 10, 2);
            add_action('woocommerce_after_shipping_rate', array(__CLASS__, 'rate_line'), 5);
            add_action('woocommerce_order_details_before_order_table', array(__CLASS__, 'order_days'), 5);
            add_action('woocommerce_email_after_order_table', array(__CLASS__, 'email_days'), 5, 4);
        }
    }

    /**
     * One setting, the one that is being tried before the saved one
     *
     * @since    2.0.0
     * @param    string    $key    Setting name
     * @return   mixed
     */
    public static function get($key) {
        return array_key_exists($key, self::$draft) ? self::$draft[$key] : EuroParcelComWC_Settings::get($key);
    }

    /**
     * Whether the product page has something from eAWB
     *
     * @since    2.0.0
     * @return   bool
     */
    private static function on_product() {
        return self::get('buyer_product') || self::get('buyer_free') || self::get('buyer_open');
    }

    /**
     * Load the style in the head of the product page, of the cart and of the page after the order
     *
     * Asked for only when the text is drawn, classic themes would print it at the end of the page, and the cart
     * draws its texts again without its styles.
     *
     * @since    2.0.0
     */
    public static function early_style() {
        if ((self::on_product() && is_product()) || ((self::get('buyer_free') || self::get('buyer_estimate')) && is_cart()) || (self::get('buyer_estimate') && is_order_received_page())) {
            self::style();
        }
    }

    /**
     * Load the style, with the colour of the shop
     *
     * @since    2.0.0
     */
    public static function style() {
        static $has_colour = false;
        self::register_style();
        wp_enqueue_style(self::STYLE);
        if (!$has_colour) {
            // The colour of the theme takes some milliseconds to find, so it is looked for only on the pages that show it
            $has_colour = true;
            wp_add_inline_style(self::STYLE, ':root{' . self::variables() . '}');
        }
    }

    /**
     * Register the style shared by everything the customer sees
     *
     * @since    2.0.0
     */
    public static function register_style() {
        if (!wp_style_is(self::STYLE, 'registered')) {
            wp_register_style(self::STYLE, plugins_url('assets/css/europarcel-buyer.css', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(), EUROPARCELCOM_WC_VERSION);
        }
    }

    /**
     * Colour and corners of the shop for the style
     *
     * @since    2.0.0
     * @return   string    CSS declarations
     */
    private static function variables() {
        return '--eawb-a:' . self::accent() . ';--eawb-r:' . self::radius() . 'px';
    }

    /**
     * Colour of the shop, dark enough for white letters on it
     *
     * @since    2.0.0
     * @return   string    Hex colour
     */
    public static function accent() {
        $color = (string) self::get('accent');
        if ($color === '' && function_exists('wp_get_global_styles')) {
            $button = wp_get_global_styles(array('elements', 'button', 'color'), array('transforms' => array('resolve-variables')));
            $color = is_array($button) && isset($button['background']) && is_string($button['background']) ? $button['background'] : '';
        }
        if (self::rgb($color) === null) {
            // Themes without global styles keep it in the Customizer; the e-mails of the shop have its colour too
            $color = (string) get_theme_mod('storefront_button_background_color', '');
            $email = (string) get_option('woocommerce_email_base_color', '');
            $color = self::rgb($color) === null && !in_array(strtolower($email), array('#720eec', '#7f54b3', '#8526ff', '#96588a'), true) ? $email : $color;
        }
        return self::readable($color);
    }

    /**
     * A colour, darker when white letters on it would be hard to read
     *
     * @since    2.0.0
     * @param    string    $color    Hex colour
     * @return   string    Hex colour, a neutral one when it is not a colour
     */
    public static function readable($color) {
        $rgb = self::rgb($color);
        if ($rgb === null) {
            return '#26313d';
        }
        for ($steps = 0; $steps < 40 && 1.05 / (self::luminance($rgb) + 0.05) < 4.6; $steps++) {
            $rgb = array_map(function ($part) {
                return $part * 0.95;
            }, $rgb);
        }
        return vsprintf('#%02x%02x%02x', array_map('intval', array_map('round', $rgb)));
    }

    /**
     * A colour mixed with white, for e-mails: many of them know no transparent colours
     *
     * @since    2.0.0
     * @param    string    $color    Hex colour
     * @return   string    Hex colour
     */
    public static function lighter($color) {
        $rgb = self::rgb($color);
        return $rgb === null ? '#d0d4d8' : vsprintf('#%02x%02x%02x', array_map(function ($part) {
            return (int) round($part * 0.66 + 255 * 0.34);
        }, $rgb));
    }

    /**
     * Corners of the boxes, as round as the buttons of the theme
     *
     * @since    2.0.0
     * @return   int    Pixels
     */
    private static function radius() {
        $border = function_exists('wp_get_global_styles') ? wp_get_global_styles(array('elements', 'button', 'border'), array('transforms' => array('resolve-variables'))) : array();
        if (!isset($border['radius']) || !is_string($border['radius']) || !preg_match('/^([\d.]+)(px|rem|em|%)?$/', trim($border['radius']), $size)) {
            return 8;
        }
        $pixels = isset($size[2]) && in_array($size[2], array('rem', 'em'), true) ? $size[1] * 16 : (float) $size[1];
        return (int) round(max(3, min(16, $pixels)));
    }

    /**
     * Red, green and blue of a hex colour; a transparent one is put on white
     *
     * @since    2.0.0
     * @param    string    $color    #rgb, #rrggbb or #rrggbbaa
     * @return   float[]|null
     */
    private static function rgb($color) {
        $hex = ltrim((string) $color, '#');
        if (preg_match('/^[0-9a-f]{3}$/i', $hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-f]{6}([0-9a-f]{2})?$/i', $hex)) {
            return null;
        }
        $parts = array_map('hexdec', str_split($hex, 2));
        $alpha = isset($parts[3]) ? $parts[3] / 255 : 1;
        return array_map(function ($part) use ($alpha) {
            return $part * $alpha + 255 * (1 - $alpha);
        }, array_slice($parts, 0, 3));
    }

    /**
     * How light a colour is, as WCAG counts it
     *
     * @since    2.0.0
     * @param    float[]    $rgb    Red, green and blue
     * @return   float      0 black, 1 white
     */
    private static function luminance($rgb) {
        $linear = array_map(function ($part) {
            $part /= 255;
            return $part <= 0.03928 ? $part / 12.92 : pow(($part + 0.055) / 1.055, 2.4);
        }, $rgb);
        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /**
     * Ways of delivery for the place of the customer, until the address is known the country of the shop
     *
     * @since    2.0.0
     * @param    WC_Product|null    $product    Product, when it is about one
     * @return   array    List of way (home or locker), ids and names of its couriers, price (float or null), limit (free from), in_romania
     */
    private static function ways($product = null) {
        $customer = WC()->customer;
        $country = $customer && $customer->get_shipping_country() ? $customer->get_shipping_country() : WC()->countries->get_base_country();
        $zone = WC_Shipping_Zones::get_zone_matching_package(array('destination' => array(
            'country' => $country,
            'state' => $customer ? $customer->get_shipping_state() : '',
            'postcode' => $customer ? $customer->get_shipping_postcode() : '',
        )));
        $names = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $class = $product ? $product->get_shipping_class() : '';
        $ways = array();
        foreach ($zone->get_shipping_methods(true) as $method) {
            if ($method->id !== EuroParcelComWC_Lockers::METHOD) {
                continue;
            }
            $home = EuroParcelComWC_Lockers::home_carriers($method->instance_id);
            $networks = $country === 'RO' && ($class === '' || !in_array($class, (array) $method->get_option('excluded_locker_classes'), true)) ? EuroParcelComWC_Lockers::networks($method->instance_id) : array();
            foreach (array_filter(array('home' => $home, 'locker' => $networks)) as $way => $carriers) {
                $is_live = $method->get_option('price_mode') === 'live';
                $is_free = $class !== '' && in_array($class, (array) $method->get_option('free_shipping_classes_to_' . $way), true);
                $ways[] = array(
                    'way' => $way,
                    'ids' => $carriers,
                    'names' => array_map(function ($carrier_id) use ($names, $way) {
                        return $names[$carrier_id][$way === 'home' ? 'name' : 'locker'];
                    }, $carriers),
                    // The eAWB price is known only with the address
                    'price' => $is_free ? 0.0 : ($is_live ? null : self::with_tax((float) $method->get_option($way === 'home' ? 'fixed_price_h2h' : 'fixed_price_h2l'), $method)),
                    'limit' => (float) $method->get_option('free_shipping_amount_to_' . $way),
                    'in_romania' => $country === 'RO',
                );
            }
        }
        return $ways;
    }

    /**
     * Price of the zone as the cart shows it, with or without tax
     *
     * @since    2.0.0
     * @param    float                 $price     Price from the zone
     * @param    WC_Shipping_Method    $method    Method of the zone
     * @return   float
     */
    private static function with_tax($price, $method) {
        if ($price > 0 && $method->is_taxable() && WC()->cart && WC()->cart->display_prices_including_tax()) {
            $price += array_sum(WC_Tax::calc_shipping_tax($price, WC_Tax::get_shipping_tax_rates()));
        }
        return $price;
    }

    /**
     * An amount in the currency the customer sees; amounts in the settings are in the currency of the shop
     *
     * @since    2.0.0
     * @param    float    $amount    Amount in the currency of the shop
     * @return   string   Text, empty when the currency has no rate
     */
    private static function money($amount) {
        $converted = EuroParcelComWC_Currency::convert($amount, get_option('woocommerce_currency'), get_woocommerce_currency());
        return $converted === null ? '' : html_entity_decode(wp_strip_all_tags(wc_price($converted)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Products in the cart after discounts, with tax, as the free delivery of a zone counts them
     *
     * @since    2.0.0
     * @return   float    In the currency of the shop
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
     * How far an amount is from free delivery
     *
     * Said only from half of the way up: "Add 235 lei more" to a cart of 65 sends the customer away.
     *
     * @since    2.0.0
     * @param    float     $amount    Amount in the currency of the shop
     * @param    array     $ways      Ways of delivery, from ways()
     * @param    string    $only      home or locker once the customer chose, empty before
     * @return   array|null    text, done; null when nothing is free or it is still far
     */
    private static function progress($amount, $ways, $only = '') {
        $limits = array();
        foreach ($ways as $way) {
            if ($way['limit'] > 0 && ($only === '' || $way['way'] === $only)) {
                $limits[$way['way']] = $way['limit'];
            }
        }
        if (!$limits) {
            return null;
        }
        $limit = min($limits);
        $near = array_keys($limits, $limit);
        // Said about one way of delivery only when the other one is not free at the same amount
        $about = count($near) === count(array_unique(wp_list_pluck($ways, 'way'))) ? '' : $near[0];
        $left = $limit - $amount;
        if ($left <= 0.004) {
            $texts = array(
                '' => __('Delivery is free', 'europarcel-com'),
                'home' => __('Delivery to an address is free', 'europarcel-com'),
                'locker' => __('Delivery to a locker is free', 'europarcel-com'),
            );
            return array('text' => $texts[$about], 'done' => true);
        }
        $money = $amount * 2 < $limit ? '' : self::money($left);
        if ($money === '') {
            return null;
        }
        $texts = array(
            /* translators: %s: amount */
            '' => __('Add %s more and delivery is free', 'europarcel-com'),
            /* translators: %s: amount */
            'home' => __('Add %s more and delivery to an address is free', 'europarcel-com'),
            /* translators: %s: amount */
            'locker' => __('Add %s more and delivery to a locker is free', 'europarcel-com'),
        );
        return array('text' => sprintf($texts[$about], $money), 'done' => false);
    }

    /**
     * How far the cart is from free delivery, for the cart and the checkout
     *
     * @since    2.0.0
     * @return   array|null    text, done
     */
    public static function cart_state() {
        if (!self::get('buyer_free') || !WC()->cart || WC()->cart->is_empty() || !WC()->cart->needs_shipping()) {
            return null;
        }
        $only = '';
        foreach ((array) (WC()->session ? WC()->session->get('chosen_shipping_methods', array()) : array()) as $rate_id) {
            if (preg_match('/^' . EuroParcelComWC_Lockers::METHOD . ':\d+_(free|fixed)_(h2h|locker)$/', (string) $rate_id, $chosen)) {
                // Free also with a coupon or with a shipping class
                if ($chosen[1] === 'free') {
                    return array('text' => __('Delivery is free', 'europarcel-com'), 'done' => true);
                }
                $only = $chosen[2] === 'locker' ? 'locker' : 'home';
            }
        }
        $ways = self::ways();
        $state = self::progress(self::cart_amount(), $ways, $only);
        return $state === null && $only !== '' ? self::progress(self::cart_amount(), $ways) : $state;
    }

    /**
     * The line about free delivery
     *
     * @since    2.0.0
     * @param    array    $state    text, done
     * @return   string   Safe HTML
     */
    private static function progress_html($state) {
        return '<div class="eawb-free' . ($state['done'] ? ' is-done' : '') . '"><p>' . ($state['done'] ? EuroParcelComWC_Icons::svg('check', 18) : '') . esc_html($state['text']) . '</p></div>';
    }

    /**
     * Free delivery on the classic cart
     *
     * @since    2.0.0
     */
    public static function cart_progress() {
        $state = self::cart_state();
        if ($state) {
            self::style();
            echo '<div class="eawb-b eawb-b--cart">' . self::progress_html($state) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
        }
    }

    /**
     * Free delivery on the classic checkout, a row under the delivery methods
     *
     * @since    2.0.0
     */
    public static function checkout_progress() {
        $state = is_checkout() ? self::cart_state() : null;
        if ($state) {
            echo '<tr class="europarcel-free-row"><td colspan="2"><div class="eawb-b">' . self::progress_html($state) . '</div></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
        }
    }

    /**
     * Days of a delivery method: the checkout block shows them under its name
     *
     * @since    2.0.0
     * @param    string              $text    Text another plugin gave
     * @param    WC_Shipping_Rate    $rate    Rate
     * @return   string
     */
    public static function rate_time($text, $rate) {
        return $text === '' ? self::about_rate($rate) : $text;
    }

    /**
     * The same days under a delivery method of the classic cart and checkout
     *
     * @since    2.0.0
     * @param    WC_Shipping_Rate    $rate    Rate
     */
    public static function rate_line($rate) {
        $text = self::about_rate($rate);
        if ($text !== '') {
            self::style();
            echo '<small class="eawb-rate">' . esc_html($text) . '</small>';
        }
    }

    /**
     * When a delivery method brings the parcel and, for lockers, which networks it has
     *
     * @since    2.0.0
     * @param    WC_Shipping_Rate    $rate    Rate
     * @return   string    Empty for the methods of other plugins and for other countries
     */
    private static function about_rate($rate) {
        $country = WC()->customer ? WC()->customer->get_shipping_country() : '';
        if (!preg_match('/^' . EuroParcelComWC_Lockers::METHOD . ':(\d+)_\w+_(h2h|locker)$/', (string) $rate->get_id(), $way) || !in_array($country, array('', 'RO'), true)) {
            return '';
        }
        $days = EuroParcelComWC_Estimate::range();
        if ($way[2] === 'h2h') {
            return EuroParcelComWC_Estimate::arrives($days['text']);
        }
        $networks = EuroParcelComWC_Lockers::networks((int) $way[1]);
        $lockers = wp_list_pluck(\EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers(), 'locker');
        $names = array_map(function ($carrier_id) use ($lockers) {
            return $lockers[$carrier_id];
        }, $networks);
        // Without a name from the owner the method already says the networks
        $said = array_filter($names, function ($name) use ($rate) {
            return stripos($rate->get_label(), $name) === false;
        });
        // The dot stays at the end of the line when the names go to the next one
        return implode("\u{00a0}· ", array_filter(array(EuroParcelComWC_Estimate::arrives($days['text']), $said ? implode(', ', $names) : '')));
    }

    /**
     * When the chosen delivery arrives, and what a locker costs when it is cheaper: the cart block shows only the price
     *
     * @since    2.0.0
     * @return   string    Empty when the shop does not say the days
     */
    public static function cart_days() {
        if (!self::get('buyer_estimate') || !WC()->cart || !WC()->session || !WC()->cart->needs_shipping() || (WC()->customer && !in_array(WC()->customer->get_shipping_country(), array('', 'RO'), true))) {
            return '';
        }
        $chosen = (array) WC()->session->get('chosen_shipping_methods', array());
        $cost = function ($rate) {
            return (float) $rate->get_cost() + (WC()->cart->display_prices_including_tax() ? (float) $rate->get_shipping_tax() : 0.0);
        };
        $ours = '/^' . EuroParcelComWC_Lockers::METHOD . ':\d+_\w+_(h2h|locker)$/';
        foreach (WC()->shipping()->get_packages() as $key => $package) {
            $rates = isset($package['rates']) ? (array) $package['rates'] : array();
            if (!isset($chosen[$key], $rates[$chosen[$key]]) || !preg_match($ours, (string) $chosen[$key], $way)) {
                continue;
            }
            $text = EuroParcelComWC_Estimate::sentence(EuroParcelComWC_Estimate::range()['text']);
            foreach ($way[1] === 'h2h' ? $rates : array() as $rate_id => $rate) {
                if (preg_match($ours, (string) $rate_id, $other) && $other[1] === 'locker' && $cost($rate) < $cost($rates[$chosen[$key]])) {
                    /* translators: %s: price or "Free" */
                    return $text . ' ' . sprintf(__('In a locker: %s.', 'europarcel-com'), $cost($rate) > 0 ? html_entity_decode(wp_strip_all_tags(wc_price($cost($rate))), ENT_QUOTES, 'UTF-8') : __('Free', 'europarcel-com'));
                }
            }
            return $text;
        }
        return '';
    }

    /**
     * When a new order arrives and where: the days the customer saw before it and the chosen locker, until the parcel has its own box
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array|null    title, detail, is_locker
     */
    private static function way($order) {
        if (!$order instanceof WC_Order || $order->has_status(array('pending', 'failed', 'cancelled', 'refunded'))) {
            return null;
        }
        // The days are counted from the payment, so an order that waits for it has none yet
        $is_waiting = $order->has_status('on-hold') && !$order->get_date_paid();
        $country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
        $lines = array_filter($order->get_items('shipping'), function ($item) {
            return $item->get_method_id() === EuroParcelComWC_Lockers::METHOD;
        });
        $line = reset($lines);
        $days = $is_waiting ? '' : EuroParcelComWC_Estimate::promised($order);
        if (!$line || !in_array($country, array('', 'RO'), true) || (!$is_waiting && $days === '')) {
            return null;
        }
        if (EuroParcelComWC_Settings::get('customer_tracking') && EuroParcelComWC_Settings::is_full() && EuroParcelComWC_Customer_Tracking::shipments($order)) {
            return null;
        }
        $is_locker = (int) $line->get_meta('service_id') === 2;
        $place = $is_locker ? implode(', ', array_filter(array(
            EuroParcelComWC_Lockers::readable($line->get_meta('_europarcel_locker_name'), (int) $line->get_meta('carrier_id')),
            EuroParcelComWC_Lockers::readable($line->get_meta('_europarcel_locker_address')),
            EuroParcelComWC_Lockers::readable($line->get_meta('_europarcel_locker_locality')),
        ), 'strlen')) : __('To your address', 'europarcel-com');
        return array(
            'title' => $is_waiting ? __('Your parcel leaves after we receive the payment', 'europarcel-com') : EuroParcelComWC_Estimate::arrives($days),
            'detail' => $is_waiting ? EuroParcelComWC_Parcel::usually() : $place,
            'is_locker' => $is_locker,
        );
    }

    /**
     * The days on the page after the order
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    public static function order_days($order) {
        $way = is_order_received_page() ? self::way($order) : null;
        if ($way) {
            self::style();
            echo '<div class="eawb-b eawb-b--order"><div class="eawb-box eawb-way"><span class="eawb-way__i">' . EuroParcelComWC_Icons::svg($way['is_locker'] ? 'package-check' : 'house', 22) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG of the plugin
                . '<span class="eawb-way__t"><b>' . esc_html($way['title']) . '</b><small>' . esc_html($way['detail']) . '</small></span></div></div>';
        }
    }

    /**
     * The same days in the e-mail with which the shop confirms the order
     *
     * @since    2.0.0
     * @param    WC_Order         $order            Order
     * @param    bool             $sent_to_admin    E-mail of the shop owner
     * @param    bool             $plain_text       Text e-mail
     * @param    WC_Email|null    $email            E-mail
     */
    public static function email_days($order, $sent_to_admin, $plain_text = false, $email = null) {
        $is_confirmation = !$sent_to_admin && $email && in_array($email->id, array('customer_processing_order', 'customer_on_hold_order'), true);
        $way = $is_confirmation ? self::way($order) : null;
        if (!$way) {
            return;
        }
        if ($plain_text) {
            echo "\n" . esc_html($way['title']) . "\n" . esc_html($way['detail']) . "\n";
            return;
        }
        echo '<p style="margin:0 0 24px;"><strong>' . esc_html($way['title']) . '</strong><br>' . esc_html($way['detail']) . '</p>';
    }

    /**
     * Delivery on the product page, under the button
     *
     * @since    2.0.0
     */
    public static function product_box() {
        global $product;
        $ways = $product instanceof WC_Product ? self::product_ways($product) : array();
        $inside = $ways ? self::box_html($ways, self::product_amount($product)) : '';
        // Left empty while free delivery is far: with another quantity or variation it may have something to say
        if ($inside === '' && !(self::get('buyer_free') && array_filter(wp_list_pluck($ways, 'limit')))) {
            return;
        }
        self::style();
        wp_enqueue_script('europarcel-buyer', plugins_url('assets/js/europarcel-buyer.js', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(), EUROPARCELCOM_WC_VERSION, array('strategy' => 'defer', 'in_footer' => true));
        printf(
            '<div class="eawb-b eawb-b--product" data-eawb-product="%1$d" data-url="%2$s" data-until="%3$d" data-free="%4$d">%5$s</div>',
            (int) $product->get_id(),
            esc_url(WC_AJAX::get_endpoint(self::AJAX)),
            self::get('buyer_product') && self::get('buyer_estimate') ? (int) EuroParcelComWC_Estimate::until() : 0,
            self::get('buyer_free') ? 1 : 0,
            $inside // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
        );
    }

    /**
     * AJAX: the same box for what is in the cart, a variation or a quantity, because the page may come from a cache
     *
     * @since    2.0.0
     */
    public static function ajax_product_box() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public prices, nothing is changed
        $product = wc_get_product(isset($_GET['product_id']) ? absint($_GET['product_id']) : 0);
        $quantity = isset($_GET['quantity']) ? min(9999, max(1, absint($_GET['quantity']))) : 1;
        // phpcs:enable
        if (!$product || !$product->is_visible()) {
            wp_send_json_error(null, 404);
        }
        nocache_headers();
        $ways = self::product_ways($product);
        wp_send_json_success(array('html' => $ways ? self::box_html($ways, self::cart_amount() + self::product_amount($product, $quantity)) : ''));
    }

    /**
     * Price of a product as free delivery counts it
     *
     * @since    2.0.0
     * @param    WC_Product    $product     Product
     * @param    int           $quantity    How many
     * @return   float         In the currency of the shop
     */
    private static function product_amount($product, $quantity = 1) {
        $amount = (float) wc_get_price_including_tax($product, array('qty' => $quantity));
        $converted = EuroParcelComWC_Currency::convert($amount, get_woocommerce_currency(), get_option('woocommerce_currency'));
        return $converted === null ? $amount : $converted;
    }

    /**
     * Ways of delivery of a product
     *
     * @since    2.0.0
     * @param    WC_Product    $product    Product
     * @return   array         From ways(), empty for a product that is not sent
     */
    private static function product_ways($product) {
        return $product->needs_shipping() ? self::ways($product) : array();
    }

    /**
     * Whether a courier of the zone opens the parcel in front of the customer
     *
     * @since    2.0.0
     * @param    array    $ways    Ways of delivery
     * @return   bool
     */
    private static function can_open($ways) {
        foreach ($ways as $way) {
            if ($way['way'] === 'home' && $way['in_romania'] && array_intersect($way['ids'], self::OPENING)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The box: ways of delivery, free delivery and what puts the customer at ease
     *
     * @since    2.0.0
     * @param    array    $ways      Ways of delivery
     * @param    float    $amount    Amount that counts for free delivery
     * @return   string   Safe HTML
     */
    private static function box_html($ways, $amount) {
        $rows = '';
        foreach (self::get('buyer_product') ? $ways : array() as $way) {
            $is_home = $way['way'] === 'home';
            $title = $is_home ? __('At home', 'europarcel-com') : __('In a locker', 'europarcel-com');
            if (self::get('buyer_estimate') && $way['in_romania']) {
                $days = EuroParcelComWC_Estimate::range(null, self::$draft);
                /* translators: 1: "At home" or "In a locker", 2: days, like "Monday 28 - Tuesday 29 Dec" */
                $title = sprintf(_x('%1$s, %2$s', 'way of delivery and its days', 'europarcel-com'), $title, $days['text']);
            }
            $is_free = $way['price'] !== null && ($way['price'] <= 0 || ($way['limit'] > 0 && $amount >= $way['limit']));
            $price = $is_free ? __('Free', 'europarcel-com') : ($way['price'] === null ? '' : self::money($way['price']));
            $rows .= '<li class="eawb-way"><span class="eawb-way__i">' . EuroParcelComWC_Icons::svg($is_home ? 'house' : 'package-check', 22) . '</span>'
                . '<span class="eawb-way__t"><b>' . esc_html($title) . '</b><small>' . esc_html(implode(', ', $way['names'])) . '</small></span>'
                . '<span class="eawb-way__p">' . esc_html($price) . '</span></li>';
        }
        $state = self::get('buyer_free') ? self::progress($amount, $ways) : null;
        $notes = '';
        if (self::get('buyer_product') && self::has_cod()) {
            $notes .= '<li>' . EuroParcelComWC_Icons::svg('banknote', 18) . esc_html__('You can pay when you receive it', 'europarcel-com') . '</li>';
        }
        if (self::get('buyer_open') && self::can_open($ways)) {
            $notes .= '<li>' . EuroParcelComWC_Icons::svg('package-open', 18) . esc_html__('At home you can open the parcel in front of the courier', 'europarcel-com') . '</li>';
        }
        $box = ($rows !== '' ? '<ul class="eawb-ways">' . $rows . '</ul>' : '') . ($state ? self::progress_html($state) : '');
        return ($box !== '' ? '<div class="eawb-box">' . $box . '</div>' : '') . ($notes !== '' ? '<ul class="eawb-notes">' . $notes . '</ul>' : '');
    }

    /**
     * Whether the shop takes payment at delivery
     *
     * @since    2.0.0
     * @return   bool
     */
    private static function has_cod() {
        foreach ((array) EuroParcelComWC_Settings::get('cod_gateways') as $gateway) {
            $settings = get_option('woocommerce_' . $gateway . '_settings');
            if (is_array($settings) && isset($settings['enabled']) && $settings['enabled'] === 'yes') {
                return true;
            }
        }
        return false;
    }

    /**
     * What the customer would see with some settings, drawn for the settings page
     *
     * @since    2.0.0
     * @param    array    $settings    Settings that are not saved yet
     * @return   array    product, cart, checkout (safe HTML, empty when that part is off), css (address of the style), accent
     */
    public static function preview($settings = array()) {
        self::$draft = array_intersect_key((array) $settings, EuroParcelComWC_Settings::defaults());
        try {
            $products = wc_get_products(array('limit' => 5, 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock', 'orderby' => 'date', 'order' => 'DESC'));
            $products = array_values(array_filter($products, function ($product) {
                return $product->needs_shipping() && (float) $product->get_price() > 0;
            }));
            $amount = $products ? self::product_amount($products[0]) : 65.0;
            $ways = self::ways($products ? $products[0] : null);
            $limits = array_filter(wp_list_pluck($ways, 'limit'));
            if ($limits && $amount * 2 < min($limits)) {
                // The line about free delivery is shown only from half of the way up, so the owner sees it with a fuller cart
                $amount = round(min($limits) * 0.7);
            }
            $state = self::get('buyer_free') ? self::progress($amount, $ways) : null;
            $wrap = function ($html, $class) {
                return $html === '' ? '' : '<div class="eawb-b ' . $class . '" style="' . esc_attr(self::variables()) . '">' . $html . '</div>';
            };
            return array(
                'product' => $wrap($ways ? self::box_html($ways, $amount) : '', 'eawb-b--product'),
                'cart' => $wrap($state ? self::progress_html($state) : '', 'eawb-b--cart'),
                'checkout' => $wrap(self::preview_checkout($ways) . ($state ? self::progress_html($state) : ''), 'eawb-b--checkout'),
                'css' => plugins_url('assets/css/europarcel-buyer.css', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php') . '?ver=' . EUROPARCELCOM_WC_VERSION,
                'accent' => self::accent(),
            );
        } finally {
            self::$draft = array();
        }
    }

    /**
     * Delivery methods of the checkout, for the settings page
     *
     * @since    2.0.0
     * @param    array    $ways    Ways of delivery
     * @return   string   Safe HTML
     */
    private static function preview_checkout($ways) {
        $rows = '';
        $near = '';
        foreach ($ways as $index => $way) {
            $is_home = $way['way'] === 'home';
            $about = '';
            if (self::get('buyer_estimate')) {
                $days = EuroParcelComWC_Estimate::range(null, self::$draft);
                $about = EuroParcelComWC_Estimate::arrives($days['text']) . ($is_home ? '' : "\u{00a0}· " . implode(', ', $way['names']));
            }
            // With the lockers in the checkout, their method is the one shown as chosen
            $is_on = self::get('buyer_near') && count($ways) > 1 ? !$is_home : $index === 0;
            $rows .= '<li class="eawb-method' . ($is_on ? ' is-on' : '') . '"><i class="eawb-dot"></i><span><b>' . esc_html($is_home ? __('Home delivery', 'europarcel-com') : __('Locker delivery', 'europarcel-com')) . '</b>' . ($about !== '' ? '<small>' . esc_html($about) . '</small>' : '') . '</span><span>' . esc_html($way['price'] === null ? '' : self::money($way['price'])) . '</span></li>';
            if (!$is_home && self::get('buyer_near')) {
                $near = self::preview_near($way);
            }
        }
        return $rows === '' ? '' : '<ul class="eawb-methods">' . $rows . '</ul>' . $near;
    }

    /**
     * Lockers in the checkout, for the settings page
     *
     * @since    2.0.0
     * @param    array    $way    Way of delivery
     * @return   string   Safe HTML
     */
    private static function preview_near($way) {
        $rows = '';
        foreach (array('Str. Memorandumului 28', 'Str. Horea 54', 'Bd. Eroilor 11') as $index => $street) {
            $network = $way['ids'][$index % count($way['ids'])];
            $logo = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_locker_logo($network);
            $rows .= '<li class="eawb-l' . ($index ? '' : ' is-on') . '"><i class="eawb-dot"></i>' . ($logo ? '<img src="' . esc_url($logo['url']) . '" alt="" width="56" height="28" />' : '<span></span>') . '<span class="eawb-l__t"><b>' . esc_html($way['names'][$index % count($way['names'])]) . '</b><small>' . esc_html($street) . '</small></span></li>';
        }
        return '<div class="eawb-near"><div class="eawb-near__head"><h3>' . esc_html__('Where do you pick it up?', 'europarcel-com') . '</h3></div><ul class="eawb-box eawb-near__list">' . $rows . '</ul></div>';
    }
}
