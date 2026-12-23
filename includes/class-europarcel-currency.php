<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Money between the currencies of the shop and RON, the currency of the eAWB wallet and of cash on delivery
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Currency Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Currency {

    const RATES_URL = 'https://curs.bnr.ro/nbrfxrates.xml';
    const RATES_OPTION = 'europarcelcomwc_bnr_rates';

    /**
     * How many RON one unit of a currency is worth
     *
     * @since    2.0.0
     * @param    string    $currency    Currency code
     * @return   float     0 when the rate is not known
     */
    public static function rate($currency) {
        $currency = strtoupper((string) $currency);
        if ($currency === 'RON') {
            return 1.0;
        }
        $manual = EuroParcelComWC_Settings::get('manual_rates');
        $rate = isset($manual[$currency]) ? (float) $manual[$currency] : 0.0;
        if (EuroParcelComWC_Settings::get('rate_source') === 'bnr') {
            $official = self::official_rates();
            $rate = isset($official['rates'][$currency]) ? (float) $official['rates'][$currency] : $rate;
        }
        /**
         * Filters the RON value of one unit of a currency, for shops that keep their own rates.
         *
         * @since 2.0.0
         * @param float  $rate     RON for one unit, 0 when unknown.
         * @param string $currency Currency code.
         */
        return (float) apply_filters('europarcelcomwc_exchange_rate', $rate, $currency);
    }

    /**
     * Amount in RON
     *
     * @since    2.0.0
     * @param    float     $amount      Amount
     * @param    string    $currency    Its currency
     * @return   float|null    Null when the rate is not known
     */
    public static function to_ron($amount, $currency) {
        $rate = self::rate($currency);
        return $rate > 0 ? round((float) $amount * $rate, 2) : null;
    }

    /**
     * Amount in another currency
     *
     * @since    2.0.0
     * @param    float     $amount    Amount
     * @param    string    $from      Currency of the amount
     * @param    string    $to        Currency wanted
     * @return   float|null    Null without a rate
     */
    public static function convert($amount, $from, $to) {
        if ($from === $to) {
            return (float) $amount;
        }
        $ron = self::to_ron($amount, $from);
        return $ron === null ? null : self::from_ron($ron, $to);
    }

    /**
     * Amount from RON to another currency
     *
     * @since    2.0.0
     * @param    float     $amount      Amount in RON
     * @param    string    $currency    Wanted currency
     * @return   float|null    Null when the rate is not known
     */
    public static function from_ron($amount, $currency) {
        $rate = self::rate($currency);
        return $rate > 0 ? round((float) $amount / $rate, 2) : null;
    }

    /**
     * Official rates of the National Bank of Romania, read once a day and only by shops that need them
     *
     * @since    2.0.0
     * @return   array    date, rates (currency => RON for one unit), checked (timestamp)
     */
    public static function official_rates() {
        $saved = get_option(self::RATES_OPTION, array());
        $saved = is_array($saved) ? $saved : array();
        // A failed read is retried after ten minutes, a good one after half a day
        $wait = empty($saved['failed']) ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS;
        if (!empty($saved['checked']) && $saved['checked'] > time() - $wait) {
            return $saved;
        }
        // A customer does not wait for the bank: the last known rates are good for one more page
        $timeout = EuroParcelComWC_Api::seconds(is_admin() || wp_doing_cron() || current_user_can('edit_shop_orders') ? 8 : 2);
        if ($timeout < 0.2) {
            return $saved;
        }
        $response = wp_remote_get(self::RATES_URL, array('timeout' => $timeout, 'user-agent' => 'eAWB-WooCommerce/' . EUROPARCELCOM_WC_VERSION));
        $body = is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200 ? '' : wp_remote_retrieve_body($response);
        $rates = array();
        if (preg_match_all('/<Rate currency="([A-Z]{3})"(?: multiplier="(\d+)")?>([\d.]+)<\/Rate>/', $body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $rates[$match[1]] = (float) $match[3] / max(1, (int) $match[2]);
            }
        }
        if ($rates) {
            $saved = array('date' => preg_match('/<Cube date="([\d-]{10})"/', $body, $date) ? $date[1] : gmdate('Y-m-d'), 'rates' => $rates);
        } else {
            $saved['failed'] = true;
        }
        $saved['checked'] = time();
        update_option(self::RATES_OPTION, $saved, false);
        return $saved;
    }
}
