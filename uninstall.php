<?php
/**
 * Plugin uninstall handler
 *
 * The API key is always removed. Everything else is removed only when the shop
 * owner asked for it in the eAWB settings, so an update made by delete and
 * install again loses nothing.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 */

// If uninstall not called from WordPress, then exit.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove what the plugin keeps in one site
 *
 * @since    2.0.0
 */
function europarcelcom_wc_uninstall_site() {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- WordPress has no function for these, and it runs once
    $settings = get_option('europarcelcomwc_settings');
    $everything = is_array($settings) && !empty($settings['delete_data']);

    // Before 2.0 the API key was kept in every shipping zone too
    $zones = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('woocommerce_europarcelcom_wc_shipping_') . '%'));
    foreach ($zones as $name) {
        $zone = get_option($name);
        if ($everything) {
            delete_option($name);
        } elseif (is_array($zone) && isset($zone['api_key'])) {
            unset($zone['api_key'], $zone['europarcel_customer']);
            update_option($name, $zone);
        }
    }
    delete_option('europarcelcomwc_api_key');
    delete_option('EUROPARCELCOM_WC_VERSION');
    // Also the counters of tries of the tracking page (europarcelcomwc_try_...)
    foreach (array('_transient_europarcelcomwc_', '_transient_timeout_europarcelcomwc_') as $prefix) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%'));
    }

    if ($everything) {
        // The page "Where is my parcel?" made by the plugin, only while nobody wrote anything else in it
        $page = !empty($settings['tracking_page_id']) ? get_post((int) $settings['tracking_page_id']) : null;
        if ($page && $page->post_type === 'page' && trim(preg_replace('/<!--.*?-->/s', '', $page->post_content)) === '[eawb_tracking]') {
            wp_delete_post($page->ID, true);
        }
        $options = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('europarcelcomwc_') . '%'));
        foreach (array_merge($options, array('woocommerce_europarcel_shipped_settings', 'woocommerce_europarcel_delivery_settings', 'woocommerce_europarcel_locker_settings')) as $name) {
            delete_option($name);
        }
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}europarcelcomwc_shipments");
        $meta = $wpdb->esc_like('_europarcelcomwc_') . '%';
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta));
        $orders_meta = $wpdb->prefix . 'wc_orders_meta';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orders_meta))) === $orders_meta) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $orders_meta, $meta));
        }
        $methods = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($methods))) === $methods) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE method_id = %s', $methods, 'europarcelcom_wc_shipping'));
        }
        delete_metadata('user', 0, 'europarcelcom_wc_carrier_lockers', '', true);
    }
    // phpcs:enable
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $europarcelcom_wc_site) {
        switch_to_blog($europarcelcom_wc_site);
        europarcelcom_wc_uninstall_site();
        restore_current_blog();
    }
} else {
    europarcelcom_wc_uninstall_site();
}
