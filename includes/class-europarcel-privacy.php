<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Privacy policy text and the personal data the plugin keeps about buyers
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Privacy Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Privacy {

    /** The locker a customer chose last, by courier */
    const LOCKER_META = 'europarcelcom_wc_carrier_lockers';

    /**
     * Register the hooks
     *
     * @since    2.0.0
     */
    public static function register() {
        add_action('admin_init', array(__CLASS__, 'add_policy'));
        add_filter('wp_privacy_personal_data_exporters', array(__CLASS__, 'add_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array(__CLASS__, 'add_eraser'));
        add_action('woocommerce_privacy_before_remove_order_personal_data', array(__CLASS__, 'erase_order'));
        add_filter('woocommerce_privacy_export_order_personal_data', array(__CLASS__, 'export_order'), 10, 2);
    }

    /**
     * Text proposed for the privacy policy of the shop
     *
     * @since    2.0.0
     */
    public static function add_policy() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $text = '<p>' . esc_html__('To deliver your order we send your name, phone, e-mail, delivery address, the contents of the parcel and the amount to be paid at delivery to eAWB (EuroParcel), which sends them to the courier that delivers the parcel.', 'europarcel-com') . '</p>'
            . '<p>' . esc_html__('If you choose delivery to a locker, the locker you chose is kept in your account, to be proposed at your next order.', 'europarcel-com') . '</p>'
            . '<p>' . esc_html__('If you open the map of the lockers, its images are loaded from OpenStreetMap, which sees your IP address, your browser and the part of the map you look at. If you press "Near me", your place is used only in your browser. The link to the locker opens Google Maps, only when you press it.', 'europarcel-com') . '</p>'
            . '<p><a href="https://www.eawb.ro/politica-confidentialitate" target="_blank" rel="noopener noreferrer">' . esc_html__('Privacy policy of eAWB', 'europarcel-com') . '</a></p>';
        wp_add_privacy_policy_content('eAWB for WooCommerce', wp_kses_post($text));
    }

    /**
     * Add the exporter of the saved lockers
     *
     * @since    2.0.0
     * @param    array    $exporters    Exporters
     * @return   array
     */
    public static function add_exporter($exporters) {
        $exporters['europarcel-com'] = array('exporter_friendly_name' => __('eAWB lockers', 'europarcel-com'), 'callback' => array(__CLASS__, 'export'));
        return $exporters;
    }

    /**
     * Add the eraser of the saved lockers
     *
     * @since    2.0.0
     * @param    array    $erasers    Erasers
     * @return   array
     */
    public static function add_eraser($erasers) {
        $erasers['europarcel-com'] = array('eraser_friendly_name' => __('eAWB lockers', 'europarcel-com'), 'callback' => array(__CLASS__, 'erase'));
        return $erasers;
    }

    /**
     * Lockers kept for a customer
     *
     * @since    2.0.0
     * @param    string    $email    E-mail of the customer
     * @return   array
     */
    public static function export($email) {
        $user = get_user_by('email', $email);
        $lockers = $user ? get_user_meta($user->ID, self::LOCKER_META, true) : array();
        $data = array();
        foreach (is_array($lockers) ? $lockers : array() as $locker) {
            if (is_array($locker)) {
                $data[] = array('name' => __('Locker chosen last', 'europarcel-com'), 'value' => implode(', ', array_filter(array_map(function ($key) use ($locker) {
                    return isset($locker[$key]) && is_scalar($locker[$key]) ? (string) $locker[$key] : '';
                }, array('locker_name', 'locker_address')), 'strlen')));
            }
        }
        return array(
            'data' => $data ? array(array('group_id' => 'europarcel-com', 'group_label' => __('eAWB lockers', 'europarcel-com'), 'item_id' => 'europarcel-lockers-' . $user->ID, 'data' => $data)) : array(),
            'done' => true,
        );
    }

    /**
     * Erase the lockers kept for a customer
     *
     * @since    2.0.0
     * @param    string    $email    E-mail of the customer
     * @return   array
     */
    public static function erase($email) {
        $user = get_user_by('email', $email);
        $removed = $user && delete_user_meta($user->ID, self::LOCKER_META);
        return array('items_removed' => (bool) $removed, 'items_retained' => false, 'messages' => array(), 'done' => true);
    }

    /**
     * Erase what was typed by hand for the AWB of an order whose personal data is removed
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     */
    public static function erase_order($order) {
        $order->delete_meta_data(EuroParcelComWC_Draft::META);
        $order->save_meta_data();
    }

    /**
     * Add the AWB numbers to the exported data of an order
     *
     * @since    2.0.0
     * @param    array       $data     Exported data
     * @param    WC_Order    $order    Order
     * @return   array
     */
    public static function export_order($data, $order) {
        $awb = (string) $order->get_meta(EuroParcelComWC_Awb::AWB_META);
        if ($awb !== '') {
            $data[] = array('name' => __('AWB number', 'europarcel-com'), 'value' => $awb);
        }
        return $data;
    }
}
