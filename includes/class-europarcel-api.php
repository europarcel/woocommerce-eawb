<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * eAWB public API client for everything the shop does with its AWBs
 *
 * Unlike the older request class used by the checkout rates, this one speaks JSON, knows
 * DELETE and files, and answers a WP_Error that keeps the API's code and field errors.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel API Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Api {

    /** Error code of a request whose answer never came: the action may still have happened */
    const NO_ANSWER = 'europarcelcomwc_no_answer';

    /**
     * GET request
     *
     * @since    2.0.0
     * @param    string    $path       Path after public/
     * @param    array     $query      Query parameters
     * @param    int       $timeout    Seconds
     * @return   array|WP_Error
     */
    public static function get($path, $query = array(), $timeout = 15) {
        return self::request('GET', $query ? add_query_arg(array_map('rawurlencode', $query), $path) : $path, null, $timeout);
    }

    /**
     * POST request with a JSON body
     *
     * @since    2.0.0
     * @param    string    $path       Path after public/
     * @param    array     $body       Request body
     * @param    int       $timeout    Seconds
     * @return   array|WP_Error
     */
    public static function post($path, $body, $timeout = 20) {
        return self::request('POST', $path, $body, $timeout);
    }

    /**
     * DELETE request
     *
     * @since    2.0.0
     * @param    string    $path       Path after public/
     * @param    int       $timeout    Seconds
     * @return   array|WP_Error
     */
    public static function delete($path, $timeout = 40) {
        return self::request('DELETE', $path, null, $timeout);
    }

    /**
     * POST request that answers a PDF
     *
     * @since    2.0.0
     * @param    string    $path       Path after public/
     * @param    array     $body       Request body
     * @param    int       $timeout    Seconds
     * @return   string|WP_Error    PDF bytes
     */
    public static function pdf($path, $body, $timeout = 60) {
        $pdf = self::request('POST', $path, $body, $timeout, 'application/pdf, application/json');
        if (!is_wp_error($pdf) && (!is_string($pdf) || strpos($pdf, '%PDF') !== 0)) {
            return new WP_Error('europarcelcomwc_not_pdf', __('eAWB did not return the labels. Please try again in a few minutes.', 'europarcel-com'), array('status' => 502));
        }
        return $pdf;
    }

    /**
     * Check a key before it is saved
     *
     * @since    2.0.0
     * @param    string    $key    API key
     * @return   array|WP_Error    Account profile
     */
    public static function profile_of($key) {
        $response = self::request('GET', 'account/profile', null, 15, 'application/json', $key);
        return is_wp_error($response) ? $response : (isset($response['data']) ? (array) $response['data'] : array());
    }

    /**
     * Moment when the requests must be over, 0 without a limit
     *
     * @since    2.0.0
     * @var      float
     */
    private static $deadline = 0.0;

    /**
     * Run something that asks eAWB while a customer waits: all its requests together get this many seconds
     *
     * @since    2.0.0
     * @param    int         $seconds    Seconds for all the requests
     * @param    callable    $work       What to run
     * @return   mixed    What it returns
     */
    public static function within($seconds, $work) {
        self::$deadline = microtime(true) + $seconds;
        try {
            return call_user_func($work);
        } finally {
            self::$deadline = 0.0;
        }
    }

    /**
     * Seconds a request may take now
     *
     * @since    2.0.0
     * @param    int    $wanted    Seconds without a limit
     * @return   float    0 when the time is over
     */
    public static function seconds($wanted) {
        return self::$deadline ? max(0.0, min($wanted, round(self::$deadline - microtime(true), 2))) : (float) $wanted;
    }

    /**
     * Send the request and read the answer
     *
     * @since    2.0.0
     * @param    string         $method     HTTP method
     * @param    string         $path       Path after public/, query included
     * @param    array|null     $body       JSON body
     * @param    int            $timeout    Seconds
     * @param    string         $accept     Accept header
     * @param    string|null    $key        API key, the saved one by default
     * @return   array|string|WP_Error    Decoded JSON, or the raw body of a file
     */
    private static function request($method, $path, $body, $timeout, $accept = 'application/json', $key = null) {
        $key = $key === null ? EuroParcelComWC_Settings::api_key() : $key;
        if ($key === '') {
            return new WP_Error('europarcelcomwc_not_connected', __('The shop is not connected to eAWB yet.', 'europarcel-com'), array('status' => 400));
        }
        $timeout = self::seconds($timeout);
        if ($timeout < 0.2) {
            return new WP_Error('europarcelcomwc_unreachable', __('eAWB did not answer in time.', 'europarcel-com'), array('status' => 504));
        }
        $args = array(
            'method' => $method,
            'timeout' => $timeout,
            'user-agent' => 'eAWB-WooCommerce/' . EUROPARCELCOM_WC_VERSION,
            'headers' => array('Accept' => $accept, 'X-API-Key' => $key),
        );
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request(EUROPARCELCOM_WC_API_URL . 'public/' . $path, $args);

        if (is_wp_error($response)) {
            self::log('error', $method . ' ' . $path . ': ' . $response->get_error_message());
            // No name, no connection or no TLS: the request never left the shop, so nothing was made or paid
            if (preg_match('/cURL error (6|7|35|60):/', $response->get_error_message())) {
                return new WP_Error('europarcelcomwc_unreachable', __('Your shop cannot reach eAWB, so nothing was sent. Try again; if it repeats, tell your hosting company that the server cannot open api.europarcel.com.', 'europarcel-com'), array('status' => 503));
            }
            return new WP_Error(self::NO_ANSWER, __('eAWB did not answer. Check the internet connection of the server and try again.', 'europarcel-com'), array('status' => 504));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        if ($status >= 200 && $status < 300 && strpos((string) wp_remote_retrieve_header($response, 'content-type'), 'application/pdf') !== false) {
            return $raw;
        }
        $data = json_decode($raw, true);
        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }

        $data = is_array($data) ? $data : array();
        $code = isset($data['error_code']) ? $data['error_code'] : (isset($data['error']) && is_string($data['error']) ? $data['error'] : '');
        self::log($status >= 500 ? 'error' : 'warning', $method . ' ' . $path . ': HTTP ' . $status . ' ' . $code . ' ' . (isset($data['message']) ? $data['message'] : ''));
        // A page instead of data can hide an answer that did its work
        if ($status >= 500 || $status < 400) {
            return new WP_Error(self::NO_ANSWER, __('eAWB has a temporary problem. Please try again in a few minutes.', 'europarcel-com'), array('status' => 502));
        }
        return EuroParcelComWC_Api_Errors::to_wp_error($status, $code, $data);
    }

    /**
     * Write to the WooCommerce log (WooCommerce > Status > Logs, source europarcel-com)
     *
     * @since    2.0.0
     * @param    string    $level      Log level
     * @param    string    $message    Message without personal data
     */
    public static function log($level, $message) {
        wc_get_logger()->log($level, $message, array('source' => 'europarcel-com'));
    }
}
