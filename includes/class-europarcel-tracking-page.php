<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The tracking page of the shop: one link for each order, no account, no other site
 *
 * The page is a WordPress page with the shortcode [eawb_tracking]. The link in the e-mails has a
 * secret made from the order; the link the customer gives to others has another one and shows less.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Tracking Page Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Tracking_Page {

    const SHORTCODE = 'eawb_tracking';

    /** Failed searches of one visitor in ten minutes, and for one number in an hour */
    const TRIES_VISITOR = 10;
    const TRIES_NUMBER = 20;

    /**
     * What this request shows: order, shipments, shipment (null before the AWB), shared
     *
     * @var array|null
     */
    private static $view = null;

    /**
     * Answer of the search form
     *
     * @var string
     */
    private static $message = '';

    /**
     * Whether the theme left out the name of the page, so the state is the only title
     *
     * @var bool
     */
    private static $is_title_hidden = false;

    /**
     * Register the hooks
     *
     * @since    2.0.0
     */
    public static function register() {
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'render'));
        if (!EuroParcelComWC_Settings::is_full()) {
            return;
        }
        add_action('template_redirect', array(__CLASS__, 'handle'), 5);
        add_filter('wp_robots', array(__CLASS__, 'robots'), 20);
        add_filter('document_title_parts', array(__CLASS__, 'title'), 20);
        add_filter('render_block_core/post-title', array(__CLASS__, 'hide_title_block'), 10, 3);
        add_filter('the_title', array(__CLASS__, 'hide_title'), 20, 2);
        add_filter('body_class', array(__CLASS__, 'body_class'));
        add_filter('display_post_states', array(__CLASS__, 'post_state'), 10, 2);
    }

    /**
     * Whether customers can be sent to the page
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function is_ready() {
        $page_id = (int) EuroParcelComWC_Settings::get('tracking_page_id');
        return $page_id && EuroParcelComWC_Settings::get('customer_tracking') && EuroParcelComWC_Settings::is_full()
            && get_post_status($page_id) === 'publish' && self::has_shortcode(get_post($page_id));
    }

    /**
     * Make the page, or use the one that is already there
     *
     * @since    2.0.0
     * @return   int    Page id, 0 when WordPress refused it
     */
    public static function ensure_page() {
        $page = self::find_page();
        if ($page) {
            $page_id = $page->ID;
            if ($page->post_status !== 'publish') {
                wp_update_post(array('ID' => $page_id, 'post_status' => 'publish'));
            }
        } else {
            // The page is for customers, so its name is in the language of the shop, not of the person who turns it on
            $switched = switch_to_locale(get_locale());
            $page_id = wp_insert_post(array(
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => __('Where is my parcel?', 'europarcel-com'),
                'post_content' => "<!-- wp:shortcode -->\n[" . self::SHORTCODE . "]\n<!-- /wp:shortcode -->",
                'comment_status' => 'closed',
                'ping_status' => 'closed',
            ));
            if ($switched) {
                restore_previous_locale();
            }
        }
        $page_id = is_wp_error($page_id) ? 0 : (int) $page_id;
        $saved = get_option(EuroParcelComWC_Settings::OPTION, array());
        if ($page_id && is_array($saved) && (!isset($saved['tracking_page_id']) || (int) $saved['tracking_page_id'] !== $page_id)) {
            update_option(EuroParcelComWC_Settings::OPTION, array_merge($saved, array('tracking_page_id' => $page_id)));
        }
        return $page_id;
    }

    /**
     * The page from the settings, else another one with the shortcode
     *
     * @since    2.0.0
     * @return   WP_Post|null
     */
    private static function find_page() {
        $page_id = (int) EuroParcelComWC_Settings::get('tracking_page_id');
        $pages = $page_id ? array_filter(array(get_post($page_id))) : array();
        $pages = array_merge($pages, get_posts(array('post_type' => 'page', 'post_status' => array('publish', 'draft', 'private', 'pending'), 's' => '[' . self::SHORTCODE, 'numberposts' => 10, 'orderby' => 'ID', 'order' => 'ASC')));
        foreach ($pages as $page) {
            if ($page->post_type === 'page' && $page->post_status !== 'trash' && self::has_shortcode($page)) {
                return $page;
            }
        }
        return null;
    }

    /**
     * Whether a page shows the parcel
     *
     * @since    2.0.0
     * @param    WP_Post|null    $page    Page
     * @return   bool
     */
    private static function has_shortcode($page) {
        return $page && strpos($page->post_content, '[' . self::SHORTCODE) !== false;
    }

    /**
     * Page of an order, for its customer
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    string      $awb      One of its parcels
     * @return   string      Empty while the page is not ready
     */
    public static function url($order, $awb = '') {
        return self::link($order, self::token($order), $awb);
    }

    /**
     * Page of an order for other people: the shop and the parcel, without products and prices
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    string      $awb      One of its parcels
     * @return   string      Empty while the page is not ready
     */
    public static function share_url($order, $awb = '') {
        return self::link($order, self::token($order, 'share'), $awb);
    }

    /**
     * Link with a token
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    string      $token    Token
     * @param    string      $awb      One of its parcels, named only when there are more
     * @return   string
     */
    private static function link($order, $token, $awb) {
        if (!self::is_ready()) {
            return '';
        }
        $query = array('parcel' => $order->get_id() . '.' . $token);
        if ($awb !== '' && count(EuroParcelComWC_Customer_Tracking::shipments($order)) > 1) {
            $query['awb'] = rawurlencode($awb);
        }
        return add_query_arg($query, get_permalink((int) EuroParcelComWC_Settings::get('tracking_page_id')));
    }

    /**
     * Secret of a link
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    string      $for      own or share
     * @return   string
     */
    private static function token($order, $for = 'own') {
        return substr(wp_hash('europarcel-parcel|' . $for . '|' . $order->get_id() . '|' . $order->get_order_key(), 'nonce'), 0, 24);
    }

    /**
     * Read the link, the search form and "Order again" before anything is printed
     *
     * @since    2.0.0
     */
    public static function handle() {
        if (!is_page() || !self::has_shortcode(get_post())) {
            return;
        }
        if (self::is_ready()) {
            add_action('wp_enqueue_scripts', array('EuroParcelComWC_Customer_Tracking', 'style'));
        }
        // phpcs:disable WordPress.Security.NonceVerification -- the link has its own secret; the search changes nothing and must work on cached pages; "Order again" checks its nonce.
        $link = isset($_GET['parcel']) ? sanitize_text_field(wp_unslash($_GET['parcel'])) : '';
        $is_search = isset($_POST['eawb_number'], $_POST['eawb_email']);
        if ($link === '' && !$is_search) {
            return;
        }
        nocache_headers();
        header('Referrer-Policy: same-origin');
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if ($is_search) {
            $order = self::search(sanitize_text_field(wp_unslash($_POST['eawb_number'])), sanitize_text_field(wp_unslash($_POST['eawb_email'])));
            if ($order) {
                wp_safe_redirect(self::url($order[0], $order[1]), 303);
                exit;
            }
            return;
        }
        self::$view = self::read($link, isset($_GET['awb']) ? sanitize_text_field(wp_unslash($_GET['awb'])) : '');
        if (!self::$view) {
            self::$message = __('This link does not work any more. Find your parcel with the e-mail of the order.', 'europarcel-com');
        } elseif (isset($_POST['eawb_again']) && !self::$view['shared']) {
            self::order_again(self::$view['order']);
        }
        // phpcs:enable WordPress.Security.NonceVerification
    }

    /**
     * What a link shows
     *
     * @since    2.0.0
     * @param    string    $link    Order id and token
     * @param    string    $awb     One of its parcels
     * @return   array|null
     */
    private static function read($link, $awb) {
        if (!self::is_ready() || !preg_match('/^(\d+)\.([a-f0-9]{24})$/', $link, $parts)) {
            return null;
        }
        $order = wc_get_order((int) $parts[1]);
        if (!$order instanceof WC_Order || $order->get_status() === 'trash') {
            return null;
        }
        $is_own = hash_equals(self::token($order), $parts[2]);
        if (!$is_own && !hash_equals(self::token($order, 'share'), $parts[2])) {
            return null;
        }
        $shipments = EuroParcelComWC_Customer_Tracking::shipments($order);
        $chosen = null;
        foreach ($shipments as $shipment) {
            if (($awb !== '' && $shipment['awb'] === $awb) || ($awb === '' && !EuroParcelComWC_Status::is_final($shipment['step']))) {
                $chosen = $shipment;
                break;
            }
        }
        return array('order' => $order, 'shipments' => $shipments, 'shipment' => $chosen || !$shipments ? $chosen : $shipments[0], 'shared' => !$is_own);
    }

    /**
     * Find an order by its e-mail and its number or an AWB
     *
     * The answer is the same for a wrong number and for a wrong e-mail, and the tries are counted.
     *
     * @since    2.0.0
     * @param    string    $number    Number of the order or AWB
     * @param    string    $email     E-mail of the order
     * @return   array|null    Order and AWB
     */
    private static function search($number, $email) {
        $number = ltrim(trim($number), '#');
        $limits = array(
            'europarcelcomwc_try_' . md5(wp_hash('visitor|' . WC_Geolocation::get_ip_address())) => array(self::TRIES_VISITOR, 10 * MINUTE_IN_SECONDS),
            'europarcelcomwc_try_' . md5(wp_hash('number|' . strtolower($number))) => array(self::TRIES_NUMBER, HOUR_IN_SECONDS),
        );
        foreach ($limits as $key => $limit) {
            if ((int) get_transient($key) >= $limit[0]) {
                self::$message = __('Too many tries. Wait a few minutes and try again.', 'europarcel-com');
                return null;
            }
        }
        if ($number !== '' && is_email($email) && self::is_ready()) {
            // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- filter of the order tracking of WooCommerce, used by plugins that change the numbers.
            $order = wc_get_order(apply_filters('woocommerce_shortcode_order_tracking_order_id', $number));
            if (self::is_from($order, $email)) {
                return array($order, '');
            }
            $shipment = EuroParcelComWC_Shipments::find_by_awb($number);
            $order = $shipment ? wc_get_order($shipment['order_id']) : null;
            if (self::is_from($order, $email)) {
                return array($order, $shipment['awb']);
            }
        }
        foreach ($limits as $key => $limit) {
            set_transient($key, (int) get_transient($key) + 1, $limit[1]);
        }
        self::$message = __('We did not find a parcel for this e-mail and this number. Check them in the message you got after the order.', 'europarcel-com');
        return null;
    }

    /**
     * Whether an order was placed with an e-mail
     *
     * @since    2.0.0
     * @param    mixed     $order    Order, if there is one
     * @param    string    $email    E-mail
     * @return   bool
     */
    private static function is_from($order, $email) {
        return $order instanceof WC_Order && $order->get_status() !== 'trash' && $order->get_billing_email() !== ''
            && hash_equals(strtolower($order->get_billing_email()), strtolower(trim($email)));
    }

    /**
     * Put the products of an order in the cart again
     *
     * WooCommerce does this only for customers with an account and only for completed orders.
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    private static function order_again($order) {
        if (!isset($_POST['eawb_nonce']) || !wp_verify_nonce(sanitize_key($_POST['eawb_nonce']), 'eawb-again-' . $order->get_id()) || !WC()->cart) {
            self::$message = __('The page was open for too long. Try again.', 'europarcel-com');
            return;
        }
        $added = 0;
        $items = self::sold_again($order);
        foreach ($items as $item) {
            $product = $item->get_product();
            $variation = array();
            foreach ($product->is_type('variation') ? $product->get_variation_attributes() : array() as $name => $value) {
                $variation[$name] = $value !== '' ? $value : (string) $item->get_meta(substr($name, 10));
            }
            $added += WC()->cart->add_to_cart($item->get_product_id(), $item->get_quantity(), $item->get_variation_id(), $variation) ? 1 : 0;
        }
        if ($added && $added < count($order->get_items())) {
            wc_add_notice(__('Some products are no longer for sale, so only the others are in the cart.', 'europarcel-com'), 'notice');
        }
        wp_safe_redirect(wc_get_cart_url(), 303);
        exit;
    }

    /**
     * Items of an order that can be bought again
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   WC_Order_Item_Product[]
     */
    private static function sold_again($order) {
        return array_filter($order->get_items(), function ($item) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            return $product && $product->is_purchasable() && $product->is_in_stock();
        });
    }

    /**
     * Search engines do not keep the page of an order
     *
     * @since    2.0.0
     * @param    array    $robots    Rules
     * @return   array
     */
    public static function robots($robots) {
        return self::$view ? array('noindex' => true, 'nofollow' => true, 'noarchive' => true) : $robots;
    }

    /**
     * The state in the title of the browser
     *
     * @since    2.0.0
     * @param    array    $parts    Parts of the title
     * @return   array
     */
    public static function title($parts) {
        if (self::$view) {
            $state = self::state(self::$view['shipment'], self::$view['order']);
            $parts['title'] = $state['title'];
        }
        return $parts;
    }

    /**
     * On the page of a parcel its state is the title, not the name of the page: themes with blocks
     *
     * @since    2.0.0
     * @param    string           $content     Title
     * @param    array            $block       Block
     * @param    WP_Block|null    $instance    Block with its context
     * @return   string
     */
    public static function hide_title_block($content, $block = array(), $instance = null) {
        $post_id = $instance && isset($instance->context['postId']) ? (int) $instance->context['postId'] : 0;
        return self::$view && $post_id === get_queried_object_id() ? '' : $content;
    }

    /**
     * The same on classic themes; the menus and the lists of pages, outside the loop, keep the name
     *
     * @since    2.0.0
     * @param    string     $title      Title
     * @param    int        $post_id    Page
     * @return   string
     */
    public static function hide_title($title, $post_id = 0) {
        if (!self::$view || is_admin() || wp_is_block_theme() || !is_main_query() || !in_the_loop() || (int) $post_id !== get_queried_object_id()) {
            return $title;
        }
        self::$is_title_hidden = true;
        return '';
    }

    /**
     * Name the page of a parcel for the style, which takes out the empty heading of the theme
     *
     * @since    2.0.0
     * @param    string[]    $classes    Classes of the body
     * @return   string[]
     */
    public static function body_class($classes) {
        return self::$view ? array_merge($classes, array('eawb-parcel-page')) : $classes;
    }

    /**
     * Name the page in the list of pages
     *
     * @since    2.0.0
     * @param    array      $states    Labels
     * @param    WP_Post    $post      Page
     * @return   array
     */
    public static function post_state($states, $post) {
        if ($post->ID === (int) EuroParcelComWC_Settings::get('tracking_page_id')) {
            $states['europarcel_tracking'] = __('Parcel tracking', 'europarcel-com');
        }
        return $states;
    }

    /**
     * State of the parcel, or of the order while it has none
     *
     * @since    2.0.0
     * @param    array|null    $shipment    Shipment
     * @param    WC_Order      $order       Order
     * @return   array
     */
    private static function state($shipment, $order) {
        if ($shipment) {
            return EuroParcelComWC_Parcel::state($shipment, $order);
        }
        $state = array(
            'key' => 'order', 'tone' => 'going', 'action' => 'shop', 'label' => __('Write to the shop', 'europarcel-com'),
            'title' => __('We are preparing your order', 'europarcel-com'),
            'line' => __('When the parcel leaves, you see here where it is.', 'europarcel-com'),
            /* translators: %s: order number */
            'text' => sprintf(__('Hello! I have a question about order %s.', 'europarcel-com'), $order->get_order_number()),
        );
        if ($order->has_status(array('cancelled', 'refunded', 'failed'))) {
            return array_merge($state, array('title' => __('This order was cancelled', 'europarcel-com'), 'line' => '', 'tone' => 'stopped'));
        }
        if ($order->has_status('completed')) {
            return array_merge($state, array('title' => __('This order was sent without tracking', 'europarcel-com'), 'line' => __('If it is not with you, write to us.', 'europarcel-com'), 'tone' => 'done'));
        }
        $country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
        // An order that is not paid yet has no days
        $days = $order->is_paid() && in_array($country, array('', 'RO'), true) ? EuroParcelComWC_Estimate::promised($order) : '';
        if ($days !== '') {
            $state['line'] = EuroParcelComWC_Estimate::sentence($days) . ' ' . $state['line'];
        }
        return $state;
    }

    /**
     * The shortcode: the search form or the parcel
     *
     * @since    2.0.0
     * @return   string
     */
    public static function render() {
        if (!self::is_ready()) {
            return '';
        }
        EuroParcelComWC_Customer_Tracking::style();
        if (!self::$view) {
            // phpcs:disable WordPress.Security.NonceVerification -- only shown again in the fields.
            $args = array(
                'message' => self::$message,
                'number' => isset($_POST['eawb_number']) ? sanitize_text_field(wp_unslash($_POST['eawb_number'])) : '',
                'email' => isset($_POST['eawb_email']) ? sanitize_text_field(wp_unslash($_POST['eawb_email'])) : '',
                'action' => get_permalink(),
                'shop' => EuroParcelComWC_Parcel::shop(),
            );
            // phpcs:enable WordPress.Security.NonceVerification
            return self::template('order/europarcel-tracking-form.php', $args);
        }
        wp_enqueue_script('europarcel-buyer-track', plugins_url('assets/js/europarcel-buyer-track.js', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array(), EUROPARCELCOM_WC_VERSION, array('in_footer' => true, 'strategy' => 'defer'));
        return self::template('order/europarcel-tracking-page.php', array('view' => self::view(self::$view)));
    }

    /**
     * A template as text
     *
     * @since    2.0.0
     * @param    string    $name    Template
     * @param    array     $args    What it gets
     * @return   string
     */
    private static function template($name, $args) {
        // Lines without spaces at their ends, so the filters of the content add nothing between them
        return trim(wc_get_template_html($name, $args, '', EUROPARCELCOM_WC_ROOT_PATH . '/templates/'));
    }

    /**
     * Everything the page shows
     *
     * @since    2.0.0
     * @param    array    $read    Order, shipments, shipment, shared
     * @return   array
     */
    private static function view($read) {
        $order = $read['order'];
        $shipment = $read['shipment'];
        $shared = $read['shared'];
        $awb = $shipment ? $shipment['awb'] : '';
        $state = self::state($shipment, $order);
        $is_delivered = $state['key'] === 'delivered';
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $locker = $shipment && $shipment['to_locker'] && $shipment['locker'] !== '' ? $shipment['locker'] : '';
        $history = array();
        foreach ($shipment ? $shipment['history'] : array() as $event) {
            $history[] = array('at' => EuroParcelComWC_Parcel::when($event['at']), 'text' => $event['text'], 'place' => $event['place']);
        }
        $view = array(
            'heading' => wp_is_block_theme() || self::$is_title_hidden ? 'h1' : 'h2',
            'message' => self::$message,
            'shared' => $shared,
            'number' => $shared ? '' : $order->get_order_number(),
            'shop' => EuroParcelComWC_Parcel::shop(),
            'state' => $state,
            'english' => EuroParcelComWC_Parcel::in_english($order, function () use ($shipment, $order) {
                return self::state($shipment, $order);
            }),
            'action' => self::action($state, $shipment, $order, $locker, $shared),
            'steps' => $shipment ? EuroParcelComWC_Parcel::steps($shipment) : array(),
            'history' => $history,
            'locker' => $locker === '' ? null : EuroParcelComWC_Parcel::locker_parts($locker, $shipment['carrier_id']),
            'map_url' => $locker === '' ? '' : EuroParcelComWC_Parcel::map_url($locker),
            'awb' => $awb,
            'courier' => $shipment ? $shipment['carrier_name'] : '',
            'courier_phone' => $shipment ? EuroParcelComWC_Parcel::courier_phone($shipment['carrier_id']) : '',
            'logo' => $shipment && isset($carriers[$shipment['carrier_id']]) ? $carriers[$shipment['carrier_id']]['logo'] : '',
            'to_pay' => !$shared && $shipment && EuroParcelComWC_Parcel::to_pay($shipment) > 0 ? EuroParcelComWC_Awb::ron(EuroParcelComWC_Parcel::to_pay($shipment)) : '',
            'share_url' => $shipment ? self::share_url($order, $awb) : '',
            'write_url' => $shared ? '' : EuroParcelComWC_Parcel::write_url($order, $shipment, $state['text']),
            'question_url' => $shared ? '' : EuroParcelComWC_Parcel::write_url($order, $shipment, /* translators: %s: order number */ sprintf(__('Hello! I have a question about order %s.', 'europarcel-com'), $order->get_order_number())),
            'parcels' => array(),
            'products' => $shared ? array() : self::products($order),
            'again' => !$shared && $is_delivered && self::sold_again($order) ? array('nonce' => wp_create_nonce('eawb-again-' . $order->get_id()), 'url' => self::url($order, $awb)) : null,
            'related' => !$shared && $is_delivered ? self::related($order) : array(),
        );
        if (count($read['shipments']) > 1) {
            foreach (array_reverse($read['shipments']) as $other) {
                $about = EuroParcelComWC_Parcel::state($other, $order);
                $view['parcels'][] = array('awb' => $other['awb'], 'courier' => $other['carrier_name'], 'text' => $about['title'], 'url' => $shared ? self::share_url($order, $other['awb']) : self::url($order, $other['awb']), 'current' => $other['awb'] === $awb);
            }
        }
        /**
         * Filters what the tracking page shows.
         *
         * @since 2.0.0
         * @param array      $view     Data of the template order/europarcel-tracking-page.php.
         * @param WC_Order   $order    Order.
         * @param array|null $shipment Shipment, null before the order has an AWB.
         */
        return (array) apply_filters('europarcelcomwc_tracking_page', $view, $order, $shipment);
    }

    /**
     * The one button of the state
     *
     * @since    2.0.0
     * @param    array         $state       State
     * @param    array|null    $shipment    Shipment
     * @param    WC_Order      $order       Order
     * @param    string        $locker      Name and address of the locker
     * @param    bool          $shared      Whether others look at the page
     * @return   array|null    type, label, icon, url
     */
    private static function action($state, $shipment, $order, $locker, $shared) {
        $shop = EuroParcelComWC_Parcel::shop();
        if (in_array($state['action'], array('locker', 'code'), true)) {
            return array('type' => 'map', 'label' => $state['label'], 'icon' => 'navigation', 'url' => EuroParcelComWC_Parcel::map_url($locker));
        }
        if ($state['action'] === 'courier') {
            return array('type' => 'call', 'label' => $state['label'], 'icon' => 'phone', 'url' => EuroParcelComWC_Parcel::tel(EuroParcelComWC_Parcel::courier_phone($shipment['carrier_id'])));
        }
        if ($shared) {
            return null;
        }
        if ($state['action'] === 'share') {
            return array('type' => 'share', 'label' => $state['label'], 'icon' => 'share-2', 'url' => self::share_url($order, $shipment['awb']));
        }
        $url = EuroParcelComWC_Parcel::write_url($order, $shipment, $state['text']);
        if ($url !== '') {
            return array('type' => 'write', 'label' => $state['label'], 'icon' => 'message-circle', 'url' => $url);
        }
        return $shop['phone'] === '' ? null : array('type' => 'call', 'label' => EuroParcelComWC_Parcel::call_label($shop['name']), 'icon' => 'phone', 'url' => EuroParcelComWC_Parcel::tel($shop['phone']));
    }

    /**
     * Products of the order, without prices
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array       List of name, quantity, image (safe HTML)
     */
    private static function products($order) {
        $products = array();
        foreach ($order->get_items() as $item) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            $products[] = array(
                'name' => wp_strip_all_tags($item->get_name()),
                'quantity' => $item->get_quantity(),
                'image' => $product ? $product->get_image('woocommerce_gallery_thumbnail', array('alt' => '', 'loading' => 'lazy')) : wc_placeholder_img('woocommerce_gallery_thumbnail', array('alt' => '')),
            );
        }
        return $products;
    }

    /**
     * Products that go with the order, shown only after the parcel arrived
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   WC_Product[]
     */
    private static function related($order) {
        /**
         * Filters how many products the tracking page shows after the parcel arrived; 0 shows none.
         *
         * @since 2.0.0
         * @param int      $count Number of products.
         * @param WC_Order $order Order.
         */
        $count = (int) apply_filters('europarcelcomwc_tracking_related', 4, $order);
        if ($count < 1) {
            return array();
        }
        $bought = array();
        foreach ($order->get_items() as $item) {
            $bought[] = $item instanceof WC_Order_Item_Product ? $item->get_product_id() : 0;
        }
        $bought = array_values(array_unique(array_filter($bought)));
        $found = array();
        foreach (array_slice($bought, 0, 4) as $product_id) {
            $found = array_merge($found, wc_get_related_products($product_id, $count, $bought));
        }
        $products = array_filter(array_map('wc_get_product', array_slice(array_unique($found), 0, $count * 3)), function ($product) {
            return $product && $product->is_visible() && $product->is_in_stock();
        });
        return array_slice(array_values($products), 0, $count);
    }
}
