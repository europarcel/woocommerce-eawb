<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * E-mail about a parcel: sent
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes/emails
 */

/**
 * EuroParcel Shipped Email Class: WooCommerce tells its e-mails apart by class name, for the preview and the test e-mail
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes/emails
 */
class EuroParcelComWC_Email_Shipped extends EuroParcelComWC_Email_Parcel {

    /**
     * Describe the e-mail
     *
     * @since    2.0.0
     */
    public function __construct() {
        parent::__construct('shipped');
    }
}
