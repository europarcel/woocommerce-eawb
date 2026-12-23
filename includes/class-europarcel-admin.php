<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The eAWB screens in the WooCommerce admin: order box, orders list, shipping page and settings
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Admin Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Admin {

    const PAGE = 'eawb-shipping';
    const SECTION = 'eawb';
    const NOTICE_OPTION = 'europarcelcomwc_notice_answered';

    /**
     * Shipments of the orders on the current page of the list, read in one query
     *
     * @var array|null
     */
    private $listed = null;

    /**
     * Register the hooks
     *
     * @since    2.0.0
     */
    public function register() {
        add_filter('woocommerce_get_sections_shipping', array($this, 'add_section'));
        add_action('woocommerce_settings_shipping', array($this, 'render_section'));
        add_filter('plugin_action_links_' . plugin_basename(EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array($this, 'add_action_link'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        add_action('admin_notices', array($this, 'render_notice'));
        add_action('admin_post_europarcelcomwc_notice', array($this, 'answer_notice'));
        add_action('admin_menu', array($this, 'add_menu'), 60);

        // Everything below exists only after the owner chose to make AWBs here
        if (!EuroParcelComWC_Settings::is_full()) {
            return;
        }
        add_action('admin_post_' . EuroParcelComWC_Sheets::ACTION, array('EuroParcelComWC_Sheets', 'send'));
        // After the box with the actions of WooCommerce, which is the first one on the right
        add_action('add_meta_boxes', array($this, 'add_order_box'), 40, 2);
        add_action('admin_post_europarcelcomwc_labels', array($this, 'print_labels'));
        // Orders list, with the new order storage and with the old one
        add_filter('manage_' . self::orders_screen() . '_columns', array($this, 'add_column'), 20);
        add_action('manage_' . self::orders_screen() . '_custom_column', array($this, 'render_column'), 10, 2);
        add_filter('manage_edit-shop_order_columns', array($this, 'add_column'), 20);
        add_action('manage_shop_order_posts_custom_column', array($this, 'render_column'), 10, 2);
        foreach (array(self::orders_screen(), 'edit-shop_order') as $screen) {
            add_filter('bulk_actions-' . $screen, array($this, 'add_bulk_actions'), 20);
            add_filter('handle_bulk_actions-' . $screen, array($this, 'handle_bulk_action'), 10, 3);
        }
    }

    /**
     * Screen id of the orders list and of the order, with the new order storage
     *
     * @since    2.0.0
     * @return   string
     */
    private static function orders_screen() {
        return 'woocommerce_page_wc-orders';
    }

    /**
     * URL of the eAWB settings; the same screen is also a section of WooCommerce > Settings > Shipping
     *
     * @since    2.0.0
     * @return   string
     */
    public static function settings_url() {
        return self::page_url(array('tab' => 'settings'));
    }

    /**
     * URL of the eAWB page
     *
     * @since    2.0.0
     * @param    array    $args    Query parameters
     * @return   string
     */
    public static function page_url($args = array()) {
        return add_query_arg($args, admin_url('admin.php?page=' . self::PAGE));
    }

    /**
     * Add the eAWB section to the shipping settings
     *
     * @since    2.0.0
     * @param    array    $sections    Sections
     * @return   array
     */
    public function add_section($sections) {
        $sections[self::SECTION] = 'eAWB';
        return $sections;
    }

    /**
     * Draw the place of the settings screen
     *
     * @since    2.0.0
     */
    public function render_section() {
        if (!$this->is_section()) {
            return;
        }
        self::notice_worked();
        // The screen saves by itself, the button of WooCommerce would do nothing
        $GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- variable of WooCommerce.
        echo '<div id="europarcel-settings" class="eawb wc-settings-prevent-change-event"><p>' . esc_html__('Loading...', 'europarcel-com') . '</p></div>';
    }

    /**
     * The message on the Plugins page invites to the page and to the settings: once there, its work is done
     *
     * @since    2.0.0
     */
    private static function notice_worked() {
        if (EuroParcelComWC_Settings::get('mode') === '' && !get_option(self::NOTICE_OPTION)) {
            update_option(self::NOTICE_OPTION, EUROPARCELCOM_WC_VERSION, false);
        }
    }

    /**
     * Whether this is the eAWB section of the shipping settings
     *
     * @since    2.0.0
     * @return   bool
     */
    private function is_section() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which screen is open.
        return isset($_GET['page'], $_GET['tab'], $_GET['section']) && $_GET['page'] === 'wc-settings' && $_GET['tab'] === 'shipping' && $_GET['section'] === self::SECTION;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Settings link on the Plugins page
     *
     * @since    2.0.0
     * @param    array    $links    Links
     * @return   array
     */
    public function add_action_link($links) {
        array_unshift($links, '<a href="' . esc_url(self::settings_url()) . '">' . esc_html__('Settings', 'europarcel-com') . '</a>');
        return $links;
    }

    /**
     * The only message of the plugin: on the Plugins page, for administrators, until it is answered
     *
     * @since    2.0.0
     */
    public function render_notice() {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'plugins' || !current_user_can('manage_options') || EuroParcelComWC_Settings::get('mode') !== '' || get_option(self::NOTICE_OPTION)) {
            return;
        }
        $used = EuroParcelComWC_Settings::api_key() !== '';
        $answer = wp_nonce_url(admin_url('admin-post.php?action=europarcelcomwc_notice'), 'europarcelcomwc_notice');
        echo '<div class="notice notice-info"><p>';
        if ($used) {
            echo esc_html__('The eAWB plugin is up to date. You make your AWBs on eawb.ro, as until now, and the delivery methods and prices at checkout stay the same. If you want, you can also make the AWBs in WooCommerce.', 'europarcel-com');
        } else {
            echo esc_html__('The eAWB plugin is ready to be connected to your eAWB account.', 'europarcel-com');
        }
        echo '</p><p>';
        if ($used) {
            echo '<a class="button" href="' . esc_url($answer) . '">' . esc_html__('Stay as until now', 'europarcel-com') . '</a> ';
            echo '<a class="button" href="' . esc_url(self::settings_url()) . '">' . esc_html__('See what is new', 'europarcel-com') . '</a>';
        } else {
            echo '<a class="button button-primary" href="' . esc_url(self::settings_url()) . '">' . esc_html__('Connect eAWB', 'europarcel-com') . '</a> ';
            echo '<a class="button" href="' . esc_url($answer) . '">' . esc_html__('Not now', 'europarcel-com') . '</a>';
        }
        echo '</p></div>';
    }

    /**
     * Remember that the message was answered
     *
     * @since    2.0.0
     */
    public function answer_notice() {
        check_admin_referer('europarcelcomwc_notice');
        if (current_user_can('manage_options')) {
            update_option(self::NOTICE_OPTION, EUROPARCELCOM_WC_VERSION, false);
        }
        wp_safe_redirect(admin_url('plugins.php'));
        exit;
    }

    /**
     * eAWB page in the WooCommerce menu; before AWBs are made here it is only for those who can turn them on
     *
     * @since    2.0.0
     */
    public function add_menu() {
        add_submenu_page('woocommerce', __('eAWB shipping', 'europarcel-com'), __('eAWB shipping', 'europarcel-com'), EuroParcelComWC_Settings::is_full() ? 'edit_shop_orders' : 'manage_woocommerce', self::PAGE, array($this, 'render_page'));
    }

    /**
     * Draw the place of the shipping page
     *
     * @since    2.0.0
     */
    public function render_page() {
        self::notice_worked();
        // The messages of other plugins are moved by WordPress after the line, above the page
        echo '<div class="wrap eawb-wrap"><h1 class="screen-reader-text">' . esc_html__('eAWB shipping', 'europarcel-com') . '</h1><hr class="wp-header-end"><div id="europarcel-page" class="eawb"><p>' . esc_html__('Loading...', 'europarcel-com') . '</p></div></div>';
    }

    /**
     * Box on the order page
     *
     * @since    2.0.0
     * @param    string              $screen    Screen id or post type
     * @param    WC_Order|WP_Post    $object    Order or its post
     */
    public function add_order_box($screen, $object) {
        if (!in_array($screen, array(self::orders_screen(), 'shop_order'), true) || !EuroParcelComWC_Access::can_view()) {
            return;
        }
        $order = $object instanceof WC_Order ? $object : wc_get_order($object);
        if (!$order instanceof WC_Order || $order->get_status() === 'auto-draft') {
            return;
        }
        add_meta_box('europarcel-shipping', __('eAWB shipping', 'europarcel-com'), function () use ($order) {
            echo '<div id="europarcel-order" class="eawb" data-order="' . esc_attr((string) $order->get_id()) . '"><p>' . esc_html__('Loading...', 'europarcel-com') . '</p></div>';
        }, $screen, 'side', 'high');
        // Right under the actions of the order, before what WooCommerce tells about the customer
        global $wp_meta_boxes;
        $id = $screen instanceof WP_Screen ? $screen->id : $screen;
        $boxes = isset($wp_meta_boxes[$id]['side']['high']) ? $wp_meta_boxes[$id]['side']['high'] : array();
        if (isset($boxes['woocommerce-order-actions'], $boxes['europarcel-shipping'])) {
            $own = array('europarcel-shipping' => $boxes['europarcel-shipping']);
            unset($boxes['europarcel-shipping']);
            $place = array_search('woocommerce-order-actions', array_keys($boxes), true) + 1;
            $wp_meta_boxes[$id]['side']['high'] = array_slice($boxes, 0, $place, true) + $own + array_slice($boxes, $place, null, true); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the box of the plugin moves.
        }
    }

    /**
     * Load the screens where they are used
     *
     * @since    2.0.0
     */
    public function enqueue() {
        $screen = get_current_screen();
        $id = $screen ? $screen->id : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which screen is open.
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';
        $full = EuroParcelComWC_Settings::is_full();
        $script = '';
        if ($this->is_section() && EuroParcelComWC_Access::can_manage()) {
            $script = 'settings';
        } elseif (substr($id, -strlen('_page_' . self::PAGE)) === '_page_' . self::PAGE) {
            $script = 'page';
        } elseif ($full && (($id === self::orders_screen() && $action === 'edit') || $id === 'shop_order')) {
            $script = 'order';
        }
        $root = EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php';
        if ($script !== '' || ($full && in_array($id, array(self::orders_screen(), 'edit-shop_order'), true))) {
            wp_enqueue_style('europarcel-app', plugins_url('assets/css/europarcel-app.css', $root), $script === '' ? array() : array('wp-components'), EUROPARCELCOM_WC_VERSION);
        }
        if ($full && $id === self::orders_screen() && $script === '') {
            add_filter('woocommerce_order_query', array($this, 'remember_listed'));
        }
        if ($script === '') {
            return;
        }
        $needs = array('wp-a11y', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-dom-ready', 'wp-i18n', 'wp-url');
        $scripts = array(
            'europarcel-app-art' => array(),
            'europarcel-app' => array('europarcel-app-art'),
            'europarcel-app-order' => array('europarcel-app'),
            'europarcel-app-shipments' => array('europarcel-app-order'),
            'europarcel-app-settings' => array('europarcel-app'),
            'europarcel-app-page' => array('europarcel-app-shipments', 'europarcel-app-settings'),
        );
        foreach ($scripts as $handle => $after) {
            wp_register_script($handle, plugins_url('assets/js/' . $handle . '.js', $root), $after ? array_merge($needs, $after) : array(), EUROPARCELCOM_WC_VERSION, true);
            if ($after) {
                wp_set_script_translations($handle, 'europarcel-com', EUROPARCELCOM_WC_ROOT_PATH . '/languages');
            }
        }
        wp_add_inline_script('europarcel-app', 'window.europarcelApp = ' . wp_json_encode($this->app_data()) . ';', 'before');
        wp_enqueue_script('europarcel-app-' . $script);
    }

    /**
     * What the screens need to know before their first request
     *
     * @since    2.0.0
     * @return   array
     */
    private function app_data() {
        $counties = array();
        foreach ((array) WC()->countries->get_states('RO') as $code => $name) {
            $counties[] = array('value' => $code, 'label' => html_entity_decode($name, ENT_QUOTES, 'UTF-8'));
        }
        $countries = array();
        foreach (WC()->countries->get_countries() as $code => $name) {
            $countries[] = array('value' => $code, 'label' => html_entity_decode($name, ENT_QUOTES, 'UTF-8'));
        }
        $carriers = array();
        foreach (\EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers() as $id => $carrier) {
            $carriers[] = array('id' => $id) + $carrier;
        }
        $settings = EuroParcelComWC_Settings::all();
        return array(
            'isFull' => EuroParcelComWC_Settings::is_full(),
            'isConnected' => EuroParcelComWC_Settings::api_key() !== '',
            'canShip' => EuroParcelComWC_Access::can_ship(),
            'canManage' => EuroParcelComWC_Access::can_manage(),
            'sameSite' => EuroParcelComWC_Settings::is_same_site(),
            'carriers' => $carriers,
            'counties' => $counties,
            'countries' => $countries,
            'currencies' => array_values(array_diff(array_unique(array(get_woocommerce_currency(), 'EUR', 'USD', 'GBP', 'HUF', 'BGN')), array('RON'))),
            'shopCurrency' => get_woocommerce_currency(),
            'shopName' => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
            // Said to the customers before they buy
            'promisesOpen' => (bool) $settings['buyer_open'],
            'preferred' => (int) $settings['preferred_carrier'],
            'dropoff' => (object) $settings['dropoff_lockers'],
            'box' => array('weight' => $settings['default_weight'], 'length' => $settings['default_length'], 'width' => $settings['default_width'], 'height' => $settings['default_height']),
            'settingsUrl' => self::settings_url(),
            'pageUrl' => self::page_url(),
            'logoUrl' => plugins_url('assets/images/eawb-brand.svg', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'),
            'labelsUrl' => EuroParcelComWC_Views::label_url(array()),
            'sheetUrl' => EuroParcelComWC_Sheets::url(),
            'walletUrl' => 'https://www.eawb.ro/dashboard/wallet',
            'keyUrl' => 'https://www.eawb.ro/dashboard/integrations',
            'accountUrl' => 'https://www.eawb.ro/dashboard',
            'codUrl' => 'https://www.eawb.ro/dashboard/payouts',
        );
    }

    /**
     * Column of the orders list, after the status
     *
     * @since    2.0.0
     * @param    array    $columns    Columns
     * @return   array
     */
    public function add_column($columns) {
        if (!EuroParcelComWC_Access::can_view()) {
            return $columns;
        }
        $label = __('eAWB shipping', 'europarcel-com');
        $position = array_search('order_status', array_keys($columns), true);
        if ($position === false) {
            return $columns + array('europarcel' => $label);
        }
        return array_slice($columns, 0, $position + 1, true) + array('europarcel' => $label) + array_slice($columns, $position + 1, null, true);
    }

    /**
     * AWB and status of an order in the list
     *
     * @since    2.0.0
     * @param    string          $column    Column
     * @param    WC_Order|int    $order     Order, or its id with the old storage
     */
    public function render_column($column, $order) {
        if ($column !== 'europarcel') {
            return;
        }
        $order = $order instanceof WC_Order ? $order : wc_get_order($order);
        if (!$order) {
            return;
        }
        $shipments = $this->shipments_of($order->get_id());
        $active = array_values(array_filter($shipments, array('EuroParcelComWC_Shipments', 'is_active')));
        if ($active) {
            $shipment = $active[0];
            echo '<span class="europarcel-state europarcel-state--' . esc_attr($shipment['step']) . '">' . esc_html(EuroParcelComWC_Status::label($shipment['step'], $shipment['status_id'])) . '</span>';
            if ($shipment['awb'] !== '') {
                $url = $shipment['track_url'] !== '' ? $shipment['track_url'] : EuroParcelComWC_Tracking::url($shipment['awb']);
                echo '<br><a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer" class="europarcel-awb">' . esc_html($shipment['awb']) . '</a>';
            }
            if (count($active) > 1) {
                /* translators: %d: number of other AWBs */
                echo ' <span class="description">' . esc_html(sprintf(__('+%d', 'europarcel-com'), count($active) - 1)) . '</span>';
            }
        } elseif (EuroParcelComWC_Awb::attempt($order)) {
            echo '<span class="europarcel-state europarcel-state--pending">' . esc_html__('Checking', 'europarcel-com') . '</span>';
        } elseif ($order->has_status((array) EuroParcelComWC_Settings::get('ready_statuses')) && EuroParcelComWC_Draft::needs_shipping($order)) {
            // Opens the page with this order, where its price is shown before anything is paid
            echo EuroParcelComWC_Access::can_ship()
                ? '<a class="button" href="' . esc_url(self::page_url(array('tab' => 'ready', 'orders' => $order->get_id()))) . '">' . esc_html__('Make the AWB', 'europarcel-com') . '</a>'
                : '<span class="description">' . esc_html__('No AWB', 'europarcel-com') . '</span>';
        } else {
            echo '<span class="description" aria-hidden="true">&ndash;</span>';
        }
    }

    /**
     * Read the shipments of a whole page of the orders list, when WooCommerce reads its orders
     *
     * @since    2.0.0
     * @param    array|object    $found    Orders, or a page of them
     * @return   array|object
     */
    public function remember_listed($found) {
        $orders = is_object($found) && isset($found->orders) ? $found->orders : $found;
        $ids = array();
        foreach (is_array($orders) ? $orders : array() as $order) {
            $ids[] = $order instanceof WC_Order ? $order->get_id() : absint($order);
        }
        $this->listed = EuroParcelComWC_Shipments::for_orders($ids) + array_fill_keys($ids, array()) + (array) $this->listed;
        return $found;
    }

    /**
     * Shipments of an order in the list, all orders of the page being read at once
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   array
     */
    private function shipments_of($order_id) {
        if ($this->listed === null) {
            global $wp_query;
            $ids = isset($wp_query->posts) ? wp_list_pluck((array) $wp_query->posts, 'ID') : array();
            $this->listed = EuroParcelComWC_Shipments::for_orders($ids) + array_fill_keys(array_map('intval', $ids), array());
        }
        if (!isset($this->listed[$order_id])) {
            $this->listed[$order_id] = EuroParcelComWC_Shipments::for_order($order_id);
        }
        return $this->listed[$order_id];
    }

    /**
     * Bulk actions of the orders list; printing never makes an AWB
     *
     * @since    2.0.0
     * @param    array    $actions    Actions
     * @return   array
     */
    public function add_bulk_actions($actions) {
        if (!EuroParcelComWC_Access::can_view()) {
            return $actions;
        }
        if (EuroParcelComWC_Access::can_ship()) {
            $actions['europarcel_create'] = __('eAWB: make AWBs', 'europarcel-com');
        }
        $actions['europarcel_print'] = __('eAWB: print labels', 'europarcel-com');
        return $actions;
    }

    /**
     * Run a bulk action: the AWBs are first shown with their prices on the eAWB page
     *
     * @since    2.0.0
     * @param    string    $redirect    Where to go
     * @param    string    $action      Action
     * @param    array     $ids         Order ids
     * @return   string
     */
    public function handle_bulk_action($redirect, $action, $ids) {
        if ($action === 'europarcel_create' && EuroParcelComWC_Access::can_ship()) {
            return self::page_url(array('tab' => 'ready', 'orders' => implode(',', array_map('absint', $ids))));
        }
        if ($action === 'europarcel_print' && EuroParcelComWC_Access::can_view()) {
            $printable = array();
            foreach (EuroParcelComWC_Shipments::for_orders($ids) as $order_id => $shipments) {
                foreach ($shipments as $shipment) {
                    if (EuroParcelComWC_Awb::is_printable($shipment)) {
                        $printable[$shipment['id']] = $order_id;
                    }
                }
            }
            // The PDF does not come back to a page, so the choice is shown where it can be printed again
            return self::page_url(array(
                'tab' => 'shipments',
                'print' => $printable ? implode(',', array_keys($printable)) : 'none',
                'without' => count($ids) - count(array_unique($printable)),
            ));
        }
        return $redirect;
    }

    /**
     * Send the labels as one PDF
     *
     * @since    2.0.0
     */
    public function print_labels() {
        if (!check_admin_referer('europarcelcomwc_labels') || !EuroParcelComWC_Access::can_view()) {
            wp_die(esc_html__('You are not allowed to print labels.', 'europarcel-com'), '', array('response' => 403));
        }
        $ids = array_slice(array_filter(array_map('absint', explode(',', isset($_GET['ids']) ? sanitize_text_field(wp_unslash($_GET['ids'])) : ''))), 0, 100);
        $format = isset($_GET['format']) ? sanitize_text_field(wp_unslash($_GET['format'])) : (string) EuroParcelComWC_Settings::get('label_format');
        $pdf = EuroParcelComWC_Awb::labels(EuroParcelComWC_Shipments::find_many($ids), $format);
        if (is_wp_error($pdf)) {
            wp_die(esc_html($pdf->get_error_message()), esc_html__('eAWB labels', 'europarcel-com'), array('response' => 502, 'back_link' => true));
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="eawb-' . (count($ids) === 1 ? (int) $ids[0] : gmdate('Ymd-His')) . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes, checked to start with %PDF.
        exit;
    }
}
