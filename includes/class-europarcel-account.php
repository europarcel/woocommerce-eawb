<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The eAWB account of the shop: profile, wallet and saved addresses, kept for a few minutes
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Account Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Account {

    const CACHE = 'europarcelcomwc_account';
    const CACHE_SECONDS = 300;

    /** @var WP_Error[] Lists of addresses refused in this request, so eAWB is not waited for twice */
    private static $refused = array();

    /**
     * The account as the screens need it
     *
     * @since    2.0.0
     * @param    bool    $fresh    Ask eAWB now instead of using the kept copy
     * @return   array|WP_Error
     */
    public static function get($fresh = false) {
        $cached = $fresh ? false : get_transient(self::CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        $profile = EuroParcelComWC_Api::profile_of(EuroParcelComWC_Settings::api_key());
        if (is_wp_error($profile)) {
            delete_transient(self::CACHE);
            return $profile;
        }
        $notifications = isset($profile['notification_settings']) ? (array) $profile['notification_settings'] : array();
        $account = array(
            'name' => sanitize_text_field(isset($profile['name']) ? $profile['name'] : ''),
            'balance' => (float) (isset($profile['wallet_balance']) ? $profile['wallet_balance'] : 0),
            'currency' => sanitize_text_field(isset($profile['wallet_currency']) ? $profile['wallet_currency'] : 'RON'),
            'has_iban' => !empty($profile['bank_iban']),
            'eawb_emails_recipient' => !isset($notifications['recipient_pickup_confirmation_email']) || !empty($notifications['recipient_pickup_confirmation_email']),
        );
        set_transient(self::CACHE, $account, self::CACHE_SECONDS);
        return $account;
    }

    /**
     * Drop the kept balance, after anything that moves money
     *
     * @since    2.0.0
     */
    public static function forget_balance() {
        delete_transient(self::CACHE);
    }

    /**
     * Drop everything kept about the account, when the key changes
     *
     * @since    2.0.0
     */
    public static function forget() {
        delete_transient(self::CACHE);
        delete_transient(self::CACHE . '_shipping');
        delete_transient(self::CACHE . '_billing');
        self::$refused = array();
    }

    /**
     * Saved addresses of the account
     *
     * @since    2.0.0
     * @param    string    $type     shipping (where parcels leave from) or billing
     * @param    bool      $fresh    Ask eAWB now instead of using the kept copy
     * @return   array|WP_Error    List of id, title, text, is_default
     */
    public static function addresses($type, $fresh = false) {
        $type = $type === 'billing' ? 'billing' : 'shipping';
        $cached = $fresh ? false : get_transient(self::CACHE . '_' . $type);
        if (is_array($cached)) {
            return $cached;
        }
        if (!$fresh && isset(self::$refused[$type])) {
            return self::$refused[$type];
        }
        $response = EuroParcelComWC_Api::get('addresses/' . $type, array('all' => 1));
        if (is_wp_error($response)) {
            self::$refused[$type] = $response;
            return $response;
        }
        $addresses = array();
        foreach (isset($response['list']) ? (array) $response['list'] : array() as $address) {
            // The two lists name the company differently
            $company = isset($address['company']) ? $address['company'] : (isset($address['company_name']) ? $address['company_name'] : '');
            $contact = isset($address['contact']) ? $address['contact'] : '';
            $street = trim((isset($address['street_name']) ? $address['street_name'] : '') . ' ' . (isset($address['street_no']) ? $address['street_no'] : ''));
            $addresses[] = array(
                'id' => absint($address['id']),
                'title' => sanitize_text_field($company !== '' && $company !== null ? $company : $contact),
                'text' => sanitize_text_field(implode(', ', array_filter(array($street, isset($address['locality_name']) ? $address['locality_name'] : '', isset($address['county_name']) ? $address['county_name'] : '')))),
                'locality' => sanitize_text_field(isset($address['locality_name']) ? $address['locality_name'] : ''),
                'county' => sanitize_text_field(isset($address['county_name']) ? $address['county_name'] : ''),
                'country' => sanitize_text_field(isset($address['country_code']) ? $address['country_code'] : 'RO'),
                'is_default' => !empty($address['is_default']),
            );
        }
        set_transient(self::CACHE . '_' . $type, $addresses, self::CACHE_SECONDS);
        return $addresses;
    }

    /**
     * The address used for new AWBs: the chosen one, else the account's default, else the first one;
     * a chosen address that was deleted on eawb.ro does not count
     *
     * @since    2.0.0
     * @param    string    $type    shipping or billing
     * @return   int|WP_Error    Address id, 0 when the account has none, WP_Error when it could not be read
     */
    public static function address_id($type) {
        $zone = EuroParcelComWC_Settings::first_zone_settings();
        $in_zone = $type === 'billing' ? 'default_billing' : 'default_shipping';
        $chosen = array_values(array_filter(array(
            (int) EuroParcelComWC_Settings::get($type === 'billing' ? 'billing_address_id' : 'sender_address_id'),
            absint(isset($zone[$in_zone]) ? $zone[$in_zone] : 0),
        )));
        $addresses = self::addresses($type);
        if (is_wp_error($addresses)) {
            return $chosen ? $chosen[0] : $addresses;
        }
        $known = array_intersect($chosen, wp_list_pluck($addresses, 'id'));
        if ($known) {
            return reset($known);
        }
        if (!$addresses) {
            return 0;
        }
        foreach ($addresses as $address) {
            if ($address['is_default']) {
                return $address['id'];
            }
        }
        return $addresses[0]['id'];
    }
}
