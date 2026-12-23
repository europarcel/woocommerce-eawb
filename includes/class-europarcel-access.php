<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who can spend from the eAWB wallet and who can change the settings
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Access Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Access {

    /**
     * Whether the current user can see the parcels and print labels, which costs nothing
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function can_view() {
        return current_user_can('edit_shop_orders') && EuroParcelComWC_Settings::is_full();
    }

    /**
     * Whether the current user can make and cancel AWBs, which moves money in the eAWB wallet
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function can_ship() {
        if (!current_user_can('edit_shop_orders')) {
            return false;
        }
        $user = wp_get_current_user();
        return current_user_can('manage_options') || (bool) array_intersect((array) EuroParcelComWC_Settings::get('ship_roles'), (array) $user->roles);
    }

    /**
     * Whether the current user can make and cancel AWBs here now: they have the right and the shop makes its AWBs in WooCommerce
     *
     * @since    2.0.0
     * @return   bool|WP_Error
     */
    public static function can_spend() {
        if (!self::can_ship()) {
            return false;
        }
        return EuroParcelComWC_Settings::is_full() ? true : new WP_Error('europarcelcomwc_off', __('Making AWBs in WooCommerce is turned off in the eAWB settings.', 'europarcel-com'), array('status' => 403));
    }

    /**
     * Whether the current user can see the eAWB settings
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function can_manage() {
        return current_user_can('manage_woocommerce');
    }

    /**
     * Whether the current user can save them: once AWBs are made here, they decide what is paid
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function can_change() {
        return self::can_manage() && (EuroParcelComWC_Settings::get('mode') !== EuroParcelComWC_Settings::MODE_FULL || self::can_ship());
    }

    /**
     * Roles that work with orders, the only ones that can be allowed to make AWBs
     *
     * @since    2.0.0
     * @return   array    role => name
     */
    public static function roles() {
        $roles = array();
        foreach (wp_roles()->roles as $key => $role) {
            if (!empty($role['capabilities']['edit_shop_orders'])) {
                $roles[$key] = translate_user_role($role['name']);
            }
        }
        return $roles;
    }
}
