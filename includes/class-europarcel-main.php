<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * EuroParcel Main Plugin Class
 *
 * Main plugin class that handles initialization, dependencies loading,
 * and WordPress/WooCommerce hooks registration. Manages the checkout
 * handler and AJAX functionality for both checkout types.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Main Class
 *
 * Handles plugin initialization and hook registration.
 * Manages checkout detection and AJAX handlers for
 * both classic and blocks checkout types.
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Main {

	/**
	 * The plugin name
	 *
	 * @since    1.0.9
	 * @access   protected
	 * @var      string    $plugin_name    The plugin identifier name
	 */
	protected $plugin_name;

	/**
	 * The plugin version
	 *
	 * @since    1.0.9
	 * @access   protected
	 * @var      string    $version    The current plugin version
	 */
	protected $version;

	/**
	 * The checkout handler instance
	 *
	 * @since    1.0.9
	 * @access   protected
	 * @var      EuroparcelCheckout    $checkout_handler    Handles checkout functionality
	 */
	protected $checkout_handler;

	/**
	 * Initialize the main plugin class
	 *
	 * Sets the plugin name and version, loads dependencies,
	 * and defines WooCommerce hooks for checkout functionality.
	 *
	 * @since    1.0.9
	 */
	public function __construct() {
		$this->version = EUROPARCELCOM_WC_VERSION;
		$this->plugin_name = 'europarcel-com';

		$this->load_dependencies();
		$this->define_woocommerce_hooks();
		$this->define_shipping_hooks();
	}

	/**
	 * Load plugin dependencies
	 *
	 * Loads the checkout handler and the classes that make, follow
	 * and show the AWBs of the shop.
	 *
	 * @since    1.0.9
	 */
	private function load_dependencies() {
		foreach (array('constants', 'settings', 'access', 'api', 'api-errors', 'account', 'currency', 'status', 'shipments', 'address-parser', 'product-customs', 'draft', 'quotes', 'fulfillments', 'awb', 'tracking', 'queue', 'views', 'rest', 'customer-tracking', 'privacy') as $class) {
			require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-' . $class . '.php';
		}
		require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-checkout.php';
		if (is_admin()) {
			require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-admin.php';
			require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-admin-order.php';
		}
	}

	/**
	 * Define WooCommerce hooks
	 *
	 * Initializes the checkout handler and registers all necessary
	 * WordPress hooks for AJAX functionality and checkout integration.
	 *
	 * @since    1.0.9
	 */
	private function define_woocommerce_hooks() {
		$this->checkout_handler = new EuroParcelComWC_Checkout();

		// Register AJAX handlers for locker functionality
		add_action('wp_ajax_europarcelcomwc_get_locker_carriers', array($this->checkout_handler, 'wp_ajax_europarcelcomwc_get_locker_carriers'));
		add_action('wp_ajax_nopriv_europarcelcomwc_get_locker_carriers', array($this->checkout_handler, 'wp_ajax_europarcelcomwc_get_locker_carriers'));
		add_action('wp_ajax_europarcelcomwc_update_locker_shipping', array($this->checkout_handler, 'wp_ajax_europarcelcomwc_update_locker_shipping'));
		add_action('wp_ajax_nopriv_europarcelcomwc_update_locker_shipping', array($this->checkout_handler, 'wp_ajax_europarcelcomwc_update_locker_shipping'));

		// Smart initialization for both checkout types
		add_action('wp_footer', array($this->checkout_handler, 'smart_init'));

		// Classic checkout integration
		add_action('woocommerce_review_order_after_shipping', array($this->checkout_handler, 'classic_checkout_button'));
		add_action('woocommerce_after_shipping_rate', array($this->checkout_handler, 'cart_rate_locker'), 10, 2);

		// Buyer order views and emails: locker row after shipping in the order totals
		add_filter('woocommerce_get_order_item_totals', array(new EuroParcelComWC_Order_Locker(), 'add_order_item_totals_row'), 10, 3);

		// Admin order view — render locker details inline under the shipping line item
		if (is_admin()) {
			$admin_order = new EuroParcelComWC_Admin_Order();
			add_action('woocommerce_after_order_itemmeta', array($admin_order, 'render_shipping_item_details'), 10, 3);
			add_action('admin_enqueue_scripts', array($admin_order, 'enqueue_assets'));
			add_filter('woocommerce_hidden_order_itemmeta', array($admin_order, 'filter_hidden_order_itemmeta'));
		}

		// Locker selection validation hooks are registered in europarcel-com.php for early loading compatibility
	}

	/**
	 * Define the hooks for AWBs made in WooCommerce
	 *
	 * Nothing here changes the checkout, the orders or the menus of a shop
	 * whose owner did not choose to make AWBs in WooCommerce.
	 *
	 * @since    2.0.0
	 */
	private function define_shipping_hooks() {
		add_action('rest_api_init', array('EuroParcelComWC_Rest', 'register'));
		if (is_admin()) {
			add_action('init', array(new EuroParcelComWC_Admin(), 'register'));
		}
		EuroParcelComWC_Privacy::register();

		if (EuroParcelComWC_Settings::get('mode') !== EuroParcelComWC_Settings::MODE_FULL) {
			return;
		}
		add_action('init', array('EuroParcelComWC_Shipments', 'maybe_create_table'));
		add_action('europarcelcomwc_shipment_created', array('EuroParcelComWC_Tracking', 'schedule'), 10, 0);
		add_action(EuroParcelComWC_Tracking::SYNC_HOOK, array('EuroParcelComWC_Tracking', 'sync'));
		add_action(EuroParcelComWC_Awb::CHECK_HOOK, array('EuroParcelComWC_Awb', 'run_check'));
		add_action(EuroParcelComWC_Queue::RUN_HOOK, array('EuroParcelComWC_Queue', 'run'));
		add_action(EuroParcelComWC_Queue::AUTO_HOOK, array('EuroParcelComWC_Queue', 'auto_create'));
		add_action('woocommerce_order_status_changed', array('EuroParcelComWC_Queue', 'on_status'), 10, 3);
		add_action('woocommerce_delete_order', array('EuroParcelComWC_Shipments', 'delete_for_order'));
		add_action('before_delete_post', array('EuroParcelComWC_Shipments', 'delete_for_order'));
		EuroParcelComWC_Product_Customs::register();
		EuroParcelComWC_Fulfillments::register();
		EuroParcelComWC_Customer_Tracking::register();
	}

	/**
	 * Run the plugin
	 *
	 * All hooks are registered in the constructor,
	 * so this method is available for future use if needed.
	 *
	 * @since    1.0.9
	 */
	public function run() {
		// All hooks are already registered in constructor
	}

	/**
	 * Get the plugin name
	 *
	 * @since     1.0.9
	 * @return    string    The plugin name
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * Get the plugin version
	 *
	 * @since     1.0.9
	 * @return    string    The plugin version number
	 */
	public function get_version() {
		return $this->version;
	}
}
