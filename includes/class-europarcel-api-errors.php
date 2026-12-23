<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns the answers of the eAWB API into words a shop owner can act on
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel API Errors Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Api_Errors {

    /**
     * A WP_Error with a readable message, the API code and the fields it is about
     *
     * @since    2.0.0
     * @param    int       $status    HTTP status
     * @param    string    $code      API error code
     * @param    array     $data      Decoded answer
     * @return   WP_Error
     */
    public static function to_wp_error($status, $code, $data) {
        $fields = array();
        foreach ((array) (isset($data['errors']) ? $data['errors'] : array()) as $field => $messages) {
            $messages = array_values(array_filter((array) $messages, 'is_string'));
            if ($messages) {
                $fields[(string) $field] = self::field_message((string) $field, $messages[0]);
            }
        }
        $message = self::code_message($status, $code);
        if ($message === '') {
            $message = $fields ? implode(' ', array_unique(array_values($fields))) : self::plain(isset($data['message']) ? $data['message'] : '');
        }
        if ($message === '') {
            /* translators: %d: HTTP status code */
            $message = sprintf(__('It did not work. Write to the eAWB team and tell them the code %d.', 'europarcel-com'), $status);
        }
        $name = $status === 429 && $code !== 'RETRY_LATER' ? 'too_many' : strtolower($code !== '' ? $code : 'http_' . $status);
        return new WP_Error('europarcelcomwc_' . $name, $message, array(
            'status' => in_array($status, array(400, 401, 402, 403, 404, 409, 422, 429), true) ? $status : 400,
            'api_code' => $code,
            'fields' => $fields,
            'eawb_order_id' => isset($data['order_id']) ? absint($data['order_id']) : 0,
            'awb' => isset($data['awb_number']) ? EuroParcelComWC_Awb::awb_number($data['awb_number']) : '',
        ));
    }

    /**
     * Whether eAWB refused a request only because too many came in a minute; it has two limits, each with its own answer
     *
     * @since    2.0.0
     * @param    WP_Error    $error    Error
     * @return   bool
     */
    public static function is_too_many($error) {
        $data = (array) $error->get_error_data();
        return isset($data['status'], $data['api_code']) && $data['status'] === 429 && $data['api_code'] !== 'RETRY_LATER';
    }

    /**
     * Message for an API code or HTTP status, empty when the field errors say it better
     *
     * @since    2.0.0
     * @param    int       $status    HTTP status
     * @param    string    $code      API error code
     * @return   string
     */
    private static function code_message($status, $code) {
        if ($status === 401 || $code === 'AUTHENTICATION_FAILED') {
            return __('eAWB does not recognise the API key. Copy it again from eawb.ro, Integrations.', 'europarcel-com');
        }
        if ($status === 402 || $code === 'PAYMENT_FAILED') {
            return __('Not enough money in the eAWB wallet for this AWB. Top it up and try again.', 'europarcel-com');
        }
        if ($code === 'RETRY_LATER') {
            return __('The courier was asked a short time ago. Try again in 30 minutes.', 'europarcel-com');
        }
        if ($status === 429) {
            return __('Too many requests in a short time. Wait one minute and try again.', 'europarcel-com');
        }
        switch ($code) {
            case 'MISSING_BANK_DETAILS':
                return __('Cash on delivery needs the IBAN where eAWB sends your money. Add it in your eawb.ro account.', 'europarcel-com');
            case 'CUSTOMS_ARTICLES_REQUIRED':
                return __('This country needs a customs declaration: fill in the customs code and the origin of each product.', 'europarcel-com');
            case 'CUSTOMS_SIGNATURE_MISSING':
                return __('The courier needs your signature on the customs invoice. Save it once on eawb.ro, at an order outside the EU.', 'europarcel-com');
            case 'PRICING_CALCULATION_FAILED':
                return __('The courier has no price for this parcel and address any more. Choose another courier.', 'europarcel-com');
            case 'ORDER_IN_PROGRESS':
                return __('eAWB is working on this AWB right now. Try again in a few minutes.', 'europarcel-com');
            case 'ORDER_NOT_RETRYABLE':
                return __('The courier cannot be asked again for this order: it was cancelled or it is being cancelled.', 'europarcel-com');
            case 'ORDER_NOT_CANCELLABLE':
                return __('The courier already has the parcel, so the AWB cannot be cancelled any more.', 'europarcel-com');
        }
        return '';
    }

    /**
     * Message for a field refused by the API
     *
     * @since    2.0.0
     * @param    string    $field      Field name, like address_to.phone
     * @param    string    $message    API message
     * @return   string
     */
    private static function field_message($field, $message) {
        $known = array(
            'address_to.contact' => __('The recipient name must have between 5 and 100 characters.', 'europarcel-com'),
            'address_to.company' => __('The company name must have between 5 and 64 characters.', 'europarcel-com'),
            'address_to.phone' => __('The recipient phone is missing or not valid.', 'europarcel-com'),
            'address_to.email' => __('The recipient e-mail is missing or not valid.', 'europarcel-com'),
            'address_to.locality_name' => __('The town was not found in this county. Choose it from the list.', 'europarcel-com'),
            'address_to.locality_id' => __('The town was not found in this county. Choose it from the list.', 'europarcel-com'),
            'address_to.county_name' => __('The county is missing or does not match the town.', 'europarcel-com'),
            'address_to.postal_code' => __('The postal code is not valid for this address.', 'europarcel-com'),
            'address_to.street_name' => __('The street must have between 5 and 100 characters.', 'europarcel-com'),
            'address_to.street_number' => __('The street number is too long (25 characters at most).', 'europarcel-com'),
            'address_to.street_details' => __('The address details are too long (60 characters at most).', 'europarcel-com'),
            'address_to.address_text' => __('The address is too long (100 characters at most).', 'europarcel-com'),
            'address_to.country_code' => __('eAWB does not ship to this country.', 'europarcel-com'),
            'address_to.fixed_location_id' => __('The chosen locker is not available any more. Choose another locker.', 'europarcel-com'),
            'address_from.fixed_location_id' => __('Your drop-off locker is not available any more. Choose another one.', 'europarcel-com'),
            'billing_to.billing_address_id' => __('Choose the billing address in the eAWB settings.', 'europarcel-com'),
            'extra.parcel_content' => __('Say in a few words what is in the parcel.', 'europarcel-com'),
            'extra.insurance_amount' => __('The insured value is higher than the courier accepts.', 'europarcel-com'),
            'extra.bank_iban' => __('Cash on delivery needs a valid IBAN in your eawb.ro account.', 'europarcel-com'),
            'extra.bank_repayment_amount' => __('Cash on delivery is not available for this shipment.', 'europarcel-com'),
        );
        if (isset($known[$field])) {
            return $known[$field];
        }
        // Refused by the customs check: the API names the line, so the owner knows which product to fix
        $goods = array(
            'The description must name a specific product.' => __('say exactly what the product is, for example "cotton t-shirt".', 'europarcel-com'),
            'The description must be in English.' => __('write the description in English.', 'europarcel-com'),
            'The HS code does not fit the product described.' => __('the customs code does not fit the description.', 'europarcel-com'),
            'The destination country does not accept this product by courier.' => __('the destination country does not accept this product by courier.', 'europarcel-com'),
            'The description and the HS code were refused.' => __('the description and the customs code were refused.', 'europarcel-com'),
        );
        if (isset($goods[$message]) && preg_match('/^content\.articles\.(\d+)/', $field, $line)) {
            /* translators: 1: line number, 2: what has to be fixed */
            return sprintf(__('Product %1$d: %2$s', 'europarcel-com'), (int) $line[1] + 1, $goods[$message]);
        }
        if ($message === 'The customs lines could not be checked. Try again.') {
            return __('The customs codes could not be checked right now. Nothing was paid, try again in a minute.', 'europarcel-com');
        }
        if (strpos($field, 'content.articles') === 0) {
            return __('Customs: each product needs a description, a customs code (6, 8 or 10 digits), its origin and value.', 'europarcel-com');
        }
        return self::plain($message);
    }

    /**
     * API text shown as it is, without markup
     *
     * @since    2.0.0
     * @param    string    $text    Text from the API
     * @return   string
     */
    private static function plain($text) {
        return is_string($text) ? mb_substr(wp_strip_all_tags($text), 0, 300) : '';
    }
}
