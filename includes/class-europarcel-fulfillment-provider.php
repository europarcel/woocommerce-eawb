<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A courier of eAWB in the Order Fulfillments of WooCommerce
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Fulfillment Provider Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Fulfillment_Provider extends \Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider {

    /**
     * Key kept on the fulfillment
     *
     * @var string
     */
    private $key;

    /**
     * Courier name
     *
     * @var string
     */
    private $name;

    /**
     * Logo URL
     *
     * @var string
     */
    private $icon;

    /**
     * Describe the courier
     *
     * @since    2.0.0
     * @param    string    $key     Key kept on the fulfillment
     * @param    string    $name    Courier name
     * @param    string    $icon    Logo URL
     */
    public function __construct($key, $name, $icon) {
        $this->key = $key;
        $this->name = $name;
        $this->icon = $icon;
    }

    /**
     * Key kept on the fulfillment
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_key(): string {
        return $this->key;
    }

    /**
     * Courier name
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_name(): string {
        return $this->name;
    }

    /**
     * Logo URL
     *
     * @since    2.0.0
     * @return   string
     */
    public function get_icon(): string {
        return $this->icon;
    }

    /**
     * Tracking page of an AWB
     *
     * @since    2.0.0
     * @param    string    $tracking_number    AWB number
     * @return   string
     */
    public function get_tracking_url(string $tracking_number): string {
        return EuroParcelComWC_Tracking::url($tracking_number);
    }

    /**
     * Couriers here are local to Romania
     *
     * @since    2.0.0
     * @return   array
     */
    public function get_shipping_from_countries(): array {
        return array('RO');
    }

    /**
     * Couriers here are local to Romania
     *
     * @since    2.0.0
     * @return   array
     */
    public function get_shipping_to_countries(): array {
        return array('RO');
    }
}
