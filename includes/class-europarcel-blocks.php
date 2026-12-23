<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Script of the cart and checkout blocks
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Blocks implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {

    /**
     * Name of the integration
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_name() {
        return 'europarcel-com';
    }

    /**
     * Register the script and its style
     *
     * @since    2.0.0
     */
    public function initialize() {
        EuroParcelComWC_Checkout::register_dialog();
        wp_register_script('europarcel-checkout-blocks', plugins_url('assets/js/europarcel-checkout-blocks.js', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'), array('europarcel-lockers', 'wc-blocks-checkout', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n', 'wp-plugins'), EUROPARCELCOM_WC_VERSION, true);
        wp_set_script_translations('europarcel-checkout-blocks', 'europarcel-com', EUROPARCELCOM_WC_ROOT_PATH . '/languages');
    }

    /**
     * Scripts of the page
     *
     * @since    2.0.0
     * @return   string[]
     */
    public function get_script_handles() {
        EuroParcelComWC_Buyer::style();
        wp_enqueue_style('europarcel-lockers');
        return array('europarcel-checkout-blocks');
    }

    /**
     * Scripts of the editor: the locker is chosen only by customers
     *
     * @since    2.0.0
     * @return   string[]
     */
    public function get_editor_script_handles() {
        return array();
    }

    /**
     * Data for the script
     *
     * @since    2.0.0
     * @return   array
     */
    public function get_script_data() {
        return array(
            'codGateways' => array_values((array) EuroParcelComWC_Settings::get('cod_gateways')),
            'livePrice' => EuroParcelComWC_Lockers::has_live_price(),
        );
    }
}
