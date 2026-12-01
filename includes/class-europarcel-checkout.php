<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * EuroParcel Checkout Handler
 *
 * Handles checkout functionality for both WooCommerce Classic and Blocks
 * checkout types. Manages locker selection, AJAX handlers, and script
 * enqueuing for the checkout process.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-constants.php';
require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-customer.php';
require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-order-locker.php';

/**
 * EuroParcel Checkout Class
 *
 * Manages checkout integration for both Classic and Blocks checkout.
 * Handles smart initialization, script enqueuing, and AJAX functionality
 * for locker selection and shipping updates.
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Checkout {

    /**
     * Whether the current checkout is blocks-based
     *
     * @since    1.0.9
     * @access   private
     * @var      bool    $is_blocks_checkout    True if blocks checkout detected
     */
    private $is_blocks_checkout = false;

    /**
     * Initialize the checkout handler
     *
     * Constructor kept minimal - actual initialization happens
     * via smart_init method to detect checkout type first.
     *
     * @since    1.0.9
     */
    public function __construct() {
        // Constructor kept minimal - initialization happens via smart_init
    }

    /**
     * Smart initialization - detects checkout type
     *
     * Automatically detects whether the current checkout is Classic
     * or Blocks-based and initializes the appropriate functionality.
     *
     * @since    1.0.9
     */
    public function smart_init() {
        // Block cart gets the same script, read-only; the classic cart is served by cart_rate_locker
        $is_block_cart = is_cart() && has_block('woocommerce/cart');
        if (!is_checkout() && !$is_block_cart) {
            return;
        }

        $this->is_blocks_checkout = has_block('woocommerce/checkout');

        if ($this->is_blocks_checkout || $is_block_cart) {
            $this->init_blocks_checkout();
        } else {
            $this->init_classic_checkout();
        }
    }

    /**
     * Initialize blocks checkout
     *
     * Enqueues scripts and localizes data for WooCommerce Blocks checkout.
     *
     * @since    1.0.9
     */
    private function init_blocks_checkout() {
        wp_enqueue_script('europarcelcom-wc-modal', plugins_url('assets/js/europarcel-modal.js', dirname(__DIR__) . '/europarcel-com.php'), array('jquery'), EUROPARCELCOM_WC_VERSION, true);
        wp_enqueue_script('europarcelcom-wc-locker-selector', plugins_url('assets/js/europarcel-locker-selector.js', dirname(__DIR__) . '/europarcel-com.php'), array('jquery', 'europarcelcom-wc-modal'), EUROPARCELCOM_WC_VERSION, true);
        $this->localize_script_data();
    }

    /**
     * Initialize classic checkout
     *
     * Enqueues scripts and localizes data for WooCommerce Classic checkout.
     *
     * @since    1.0.9
     */
    private function init_classic_checkout() {
        wp_enqueue_script('europarcelcom-wc-modal', plugins_url('assets/js/europarcel-modal.js', dirname(__DIR__) . '/europarcel-com.php'), array('jquery'), EUROPARCELCOM_WC_VERSION, true);
        wp_enqueue_script('europarcelcom-wc-locker-selector', plugins_url('assets/js/europarcel-locker-selector.js', dirname(__DIR__) . '/europarcel-com.php'), array('jquery', 'europarcelcom-wc-modal'), EUROPARCELCOM_WC_VERSION, true);
        $this->localize_script_data();
    }

    /**
     * Prepare and localize script data
     *
     * Prepares AJAX data including user lockers, available carriers,
     * and checkout type information for JavaScript usage.
     *
     * @since    1.0.9
     */
    private function localize_script_data() {
        $user_id = get_current_user_id();
        $user_lockers = null;
        $instances_lockers = [];
        $order_lockers = [];

        if ($user_id) {
            $user_lockers = get_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', true);
            if (is_array($user_lockers)) {
                foreach ($user_lockers as $key => $locker) {
                    $order_lockers[] = $locker['carrier_id'];
                }
            }
        }
        // Get all shipping method instances from shipping zones
        $shipping_zones = WC_Shipping_Zones::get_zones();
        $shipping_zones[] = new WC_Shipping_Zone(0); // Add default/worldwide zone

        foreach ($shipping_zones as $zone_data) {
            if (is_array($zone_data)) {
                $zone = new WC_Shipping_Zone($zone_data['id']);
            } else {
                $zone = $zone_data;
            }

            $shipping_methods = $zone->get_shipping_methods();
            foreach ($shipping_methods as $method) {
                if (strpos($method->id, 'europarcelcom_wc_shipping') === 0 && $method->enabled === 'yes') {
                    $settings = get_option('woocommerce_europarcelcom_wc_shipping_' . $method->instance_id . '_settings', []);
                    if (isset($settings['available_services'])) {
                        // Ensure available_services is an array, convert string to array if needed
                        $available_services = $settings['available_services'];
                        if (!is_array($available_services)) {
                            $available_services = !empty($available_services) ? [$available_services] : [];
                        }

                        if (!empty($available_services)) {
                            $method_services = \EuroparcelComWCShipping\EuroParcelComWC_Constants::getSettingsServices($available_services);
                            $locker_services = array_filter($method_services, function ($service) {
                                return $service['service_id'] == 2;
                            });
                            if (!empty($locker_services)) {
                                $instances_lockers[$method->instance_id] = array_column($locker_services, 'carrier_id');
                            }
                        }
                    }
                }
            }
        }

        // Session pick (guest, or chosen before logging in) where the instance has no usable saved locker, as calculate_shipping() does
        $session_locker = WC()->session ? WC()->session->get('locker_info') : null;
        if (!empty($session_locker['instance_id'])) {
            $instance_id = $session_locker['instance_id'];
            $saved_carrier = is_array($user_lockers) ? (int) ($user_lockers[$instance_id]['carrier_id'] ?? 0) : 0;
            if (!in_array($saved_carrier, array_map('intval', $instances_lockers[$instance_id] ?? []), true)) {
                $user_lockers = [$instance_id => $session_locker] + (is_array($user_lockers) ? $user_lockers : []);
            }
        }

        // Localize script with AJAX parameters
        $script_data = [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('europarcel_locker_nonce'),
            'user_lockers' => $user_lockers,
            'order_lockers' => $order_lockers,
            'instances_lockers' => $instances_lockers,
            'plugin_url' => plugins_url('', dirname(__DIR__) . '/europarcel-com.php'),
            'checkout_type' => !is_checkout() ? 'cart' : ($this->is_blocks_checkout ? 'blocks' : 'classic'),
            'locker_logos' => \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_locker_logos(),
            'i18n' => [
                'select_locker' => __('Select Locker', 'europarcel-com'),
                'modify_locker' => __('Modify Locker', 'europarcel-com'),
                'loading' => __('Loading...', 'europarcel-com'),
                'no_carriers_configured' => __('No couriers configured for locker delivery.', 'europarcel-com'),
                'locker_not_saved' => __('The locker could not be saved. Please choose it again.', 'europarcel-com'),
                'locker_selection_title' => __('Delivery locker selection', 'europarcel-com')
            ]
        ];

        wp_localize_script('europarcelcom-wc-locker-selector', 'europarcelcom_wc_ajax', $script_data);
    }

    /**
     * AJAX handler for getting locker carriers
     *
     * Retrieves available locker carriers for a shipping instance.
     * Validates nonce and returns carrier data via JSON response.
     *
     * @since    1.0.9
     */
    public function wp_ajax_europarcelcomwc_get_locker_carriers() {
        try {
            // Verify nonce for security
            if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'europarcel_locker_nonce')) {
                wp_send_json_error(['message' => __('Security check failed. Please refresh the page and try again.', 'europarcel-com')]);
                return;
            }
            // Get instance ID from the request
            $instance_id = isset($_POST['instance_id']) ? intval($_POST['instance_id']) : 1;
            // Create customer instance and get locker carriers
            $customer = new \EuroparcelComWCShipping\EuroParcelComWC_Customer($instance_id);
            $locker_carriers = $customer->get_locker_carriers();

            wp_send_json_success([
                'carriers' => $locker_carriers
            ]);
        } catch (\Exception $e) {
            // Silently handle error - return empty carriers array
            wp_send_json_success(['carriers' => []]);
        }
    }

    /**
     * AJAX handler for updating locker shipping
     *
     * Updates the selected locker information in session and user meta.
     * Validates nonce and sanitizes all input data.
     *
     * @since    1.0.9
     */
    public function wp_ajax_europarcelcomwc_update_locker_shipping() {
        // Verify nonce for security
        if (!isset($_POST['security']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'europarcel_locker_nonce')) {
            wp_send_json_error(['message' => __('Security check failed. Please refresh the page and try again.', 'europarcel-com')]);
            return;
        }

        $instance_id = isset($_POST['instance_id']) && is_numeric($_POST['instance_id']) ? absint($_POST['instance_id']) : 0;
        $carrier_id = isset($_POST['carrier_id']) && is_numeric($_POST['carrier_id']) ? absint($_POST['carrier_id']) : 0;
        $customer = new \EuroparcelComWCShipping\EuroParcelComWC_Customer($instance_id);
        // Only a locker network this instance offers
        if (isset($_POST['locker_id']) && is_scalar($_POST['locker_id']) && $instance_id && in_array($carrier_id, array_map('intval', $customer->get_locker_carriers()), true)) {
            $locker_info = array(
                'locker_id' => sanitize_text_field(wp_unslash($_POST['locker_id'])),
                'carrier_id' => $carrier_id,
                'instance_id' => $instance_id,
                'carrier_name' => isset($_POST['carrier_name']) ? sanitize_text_field(wp_unslash($_POST['carrier_name'])) : '',
                'locker_name' => isset($_POST['locker_name']) ? sanitize_text_field(wp_unslash($_POST['locker_name'])) : '',
                'locker_address' => isset($_POST['locker_address']) ? sanitize_text_field(wp_unslash($_POST['locker_address'])) : '',
                'locker_locality' => isset($_POST['locker_locality']) ? sanitize_text_field(wp_unslash($_POST['locker_locality'])) : '',
                'locker_county' => isset($_POST['locker_county']) ? sanitize_text_field(wp_unslash($_POST['locker_county'])) : ''
            );
            WC()->session->set('locker_info', $locker_info);
            
            $packages = WC()->cart->get_shipping_packages();
            foreach ($packages as $package_key => $package) {
                WC()->session->set('shipping_for_package_' . $package_key, false);
            }
            $user_lockers = [$locker_info['instance_id'] => $locker_info];
            $user_id = get_current_user_id();
            if ($user_id) {
                $user_lockers = get_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', true);
                if (is_array($user_lockers) && $locker_info['instance_id']) {
                    $user_lockers = [$locker_info['instance_id'] => $locker_info] + $user_lockers;
                    update_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', $user_lockers);
                } else {
                    update_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', [$locker_info['instance_id'] => $locker_info]);
                    $user_lockers = get_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', true);
                }
            }
            $order_lockers = [];
            if (is_array($user_lockers)) {
                foreach ($user_lockers as $key => $locker) {
                    $order_lockers[] = $locker['carrier_id'];
                }
            }
            wp_send_json_success(['user_locker' => $user_lockers, 'order_lockers' => $order_lockers]);
        } else {
            wp_send_json_error(['message' => __('This locker is not available for the selected shipping method. Please choose another locker.', 'europarcel-com')]);
        }
        wp_die();
    }

    /**
     * Check if the chosen shipping method requires a locker and if one is selected
     *
     * Shared validation logic used by both Classic and Blocks checkout.
     * Returns null if validation passes, or an error message string if it fails.
     *
     * @since    1.0.9
     * @return   string|null    Error message if locker not selected, null if valid
     */
    public static function check_locker_selection() {
        $chosen_methods = WC()->session->get('chosen_shipping_methods', []);

        if (empty($chosen_methods)) {
            return null;
        }

        $is_locker = false;
        $instance_id = null;

        foreach ($chosen_methods as $method) {
            if (strpos($method, 'europarcelcom_wc_shipping') !== false && strpos($method, '_locker') !== false) {
                $is_locker = true;
                $parts = explode(':', $method);
                if (isset($parts[1]) && preg_match('/^(\d+)/', $parts[1], $matches)) {
                    $instance_id = $matches[1];
                }
                break;
            }
        }

        if (!$is_locker) {
            return null;
        }

        // Only lockers of a network the instance still offers (same check as calculate_shipping)
        $locker_carriers = $instance_id !== null ? array_map('intval', (new \EuroparcelComWCShipping\EuroParcelComWC_Customer($instance_id))->get_locker_carriers()) : [];

        // Check session locker_info
        $locker_info = WC()->session->get('locker_info');
        if (!empty($locker_info) && !empty($locker_info['locker_id'])) {
            if ($instance_id === null || (isset($locker_info['instance_id']) && $locker_info['instance_id'] == $instance_id && in_array((int) ($locker_info['carrier_id'] ?? 0), $locker_carriers, true))) {
                return null;
            }
        }

        // Check saved user lockers
        $user_id = get_current_user_id();
        if ($user_id && $instance_id !== null) {
            $user_lockers = get_user_meta($user_id, 'europarcelcom_wc_carrier_lockers', true);
            if (is_array($user_lockers) && isset($user_lockers[$instance_id]) && !empty($user_lockers[$instance_id]['locker_id']) && in_array((int) ($user_lockers[$instance_id]['carrier_id'] ?? 0), $locker_carriers, true)) {
                return null;
            }
        }

        return __('Please select a delivery locker before placing your order.', 'europarcel-com');
    }

    /**
     * Validate locker selection for classic checkout
     *
     * Hooked to woocommerce_after_checkout_validation.
     *
     * @since    1.0.9
     * @param    array       $data      Checkout posted data
     * @param    WP_Error    $errors    Validation errors object
     */
    public function validate_checkout_locker($data, $errors) {
        $message = self::check_locker_selection();
        if ($message) {
            $errors->add('europarcel_locker_required', $message);
        }
    }

    /**
     * Validate locker selection for blocks checkout
     *
     * Hooked to woocommerce_store_api_checkout_update_order_from_request.
     *
     * @since    1.0.9
     * @param    WC_Order                                          $order     The order being created
     * @param    \Automattic\WooCommerce\StoreApi\Routes\V1\Checkout    $request   The checkout request
     */
    public function validate_blocks_checkout_locker($order, $request) {
        $message = self::check_locker_selection();
        if ($message) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'europarcel_locker_required',
                $message,
                400
            );
        }
    }

    /**
     * Show the chosen locker under the selected locker rate on the classic cart (checkout has its own row)
     *
     * @since    1.5.0
     * @param    WC_Shipping_Rate    $method    Shipping rate
     * @param    int                 $index     Package index
     */
    public function cart_rate_locker($method, $index) {
        if (!is_cart() || is_checkout() || $method->get_method_id() !== 'europarcelcom_wc_shipping') {
            return;
        }
        $chosen_methods = WC()->session->get('chosen_shipping_methods', []);
        $meta = $method->get_meta_data();
        if (($chosen_methods[$index] ?? '') !== $method->get_id() || empty($meta['_europarcel_locker_name'])) {
            return;
        }
        $address = implode(', ', array_filter([$meta['_europarcel_locker_address'], $meta['_europarcel_locker_locality'], $meta['_europarcel_locker_county']], 'strlen'));
        echo wp_kses_post(EuroParcelComWC_Order_Locker::render($meta['carrier_id'], $meta['_europarcel_locker_name'], $address));
    }

    /**
     * Display locker selection button for classic checkout
     *
     * Called by woocommerce_review_order_after_shipping hook to display
     * the locker selection button in classic checkout when applicable.
     *
     * @since    1.0.9
     */
    public function classic_checkout_button() {
        if (!is_checkout()) {
            return;
        }

        $shipping_methods = WC()->session->get('chosen_shipping_methods');

        if (!is_array($shipping_methods) || empty($shipping_methods[0])) {
            return;
        }

        $shipping_method = explode(':', $shipping_methods[0]);

        // Check if it's a europarcel shipping method
        // Handle both 'europarcelcom_wc_shipping' and 'europarcelcom_wc_shipping_X' formats
        if (empty($shipping_method[0]) || strpos($shipping_method[0], 'europarcelcom_wc_shipping') !== 0) {
            return;
        }

        // Check if the selected shipping method is a locker delivery option
        // Locker rates have '_locker' suffix in their ID
        $full_rate_id = $shipping_methods[0];
        if (strpos($full_rate_id, '_locker') === false) {
            return;
        }

        // Get the instance ID - could be from session format or embedded in method ID
        $instance_id = '1'; // default
        if (isset($shipping_method[1])) {
            // From session format: europarcelcom_wc_shipping:1_free_locker or europarcelcom_wc_shipping:1_fixed_locker
            // Extract only the numeric instance ID (remove suffixes like _free_locker, _fixed_locker, etc.)
            $instance_part = $shipping_method[1];
            if (preg_match('/^(\d+)/', $instance_part, $matches)) {
                $instance_id = $matches[1];
            }
        } else {
            // From embedded format: europarcelcom_wc_shipping_1
            $parts = explode('_', $shipping_method[0]);
            if (count($parts) >= 3 && is_numeric(end($parts))) {
                $instance_id = end($parts);
            }
        }

        // Output button
        echo '<tr class="europarcel-locker-selection">';
        echo '<th></th>';
        echo '<td>';
        echo '<button type="button" class="button alt wp-element-button" onclick="openLockerSelector()" style="width: 100%">' . esc_html__('Select Locker', 'europarcel-com') . '</button>';
        echo '<div class="europarcel-location-details" id="europarcel-location-details" style="display: none;"></div>';
        echo '</td>';
        echo '</tr>';
    }
}
