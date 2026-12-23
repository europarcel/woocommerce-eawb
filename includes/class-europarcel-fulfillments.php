<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Writes the AWBs into the Order Fulfillments of WooCommerce, when the shop uses them
 *
 * WooCommerce keeps the feature off by default, so nothing here is needed for the AWB itself.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Fulfillments Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Fulfillments {

    const CLASS_NAME = '\Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment';

    /** Couriers WooCommerce already knows, by eAWB courier id */
    const KNOWN = array(1 => 'urgent-cargus', 2 => 'dpd', 3 => 'fan-courier', 4 => 'gls', 10 => 'dhl', 28 => 'geniki-taxydromiki', 58 => 'ups', 78 => 'fedex');

    /**
     * Tell WooCommerce about the couriers it does not know
     *
     * @since    2.0.0
     */
    public static function register() {
        add_filter('woocommerce_fulfillment_shipping_providers', array(__CLASS__, 'add_providers'), 30);
    }

    /**
     * Couriers of eAWB that WooCommerce has no name for
     *
     * @since    2.0.0
     * @param    array    $providers    Providers of WooCommerce
     * @return   array
     */
    public static function add_providers($providers) {
        if (!class_exists('\Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider')) {
            return $providers;
        }
        require_once EUROPARCELCOM_WC_ROOT_PATH . '/includes/class-europarcel-fulfillment-provider.php';
        foreach (\EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers() as $carrier_id => $carrier) {
            if (!isset(self::KNOWN[$carrier_id])) {
                $providers[] = new EuroParcelComWC_Fulfillment_Provider(self::provider($carrier_id), $carrier['name'], $carrier['logo']);
            }
        }
        return $providers;
    }

    /**
     * Whether the shop uses the fulfillments of WooCommerce
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function is_on() {
        return get_option('woocommerce_feature_fulfillments_enabled', 'no') === 'yes' && class_exists(self::CLASS_NAME);
    }

    /**
     * Add a fulfillment with everything the order still has to send
     *
     * @since    2.0.0
     * @param    WC_Order    $order       Order
     * @param    array       $shipment    Shipment
     * @return   array    The shipment
     */
    public static function created($order, $shipment) {
        if (!self::is_on() || $shipment['awb'] === '' || $shipment['fulfillment_id']) {
            return $shipment;
        }
        try {
            $store = WC_Data_Store::load('order-fulfillment');
            $pending = \Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentUtils::get_pending_items($order, $store->read_fulfillments(WC_Order::class, (string) $order->get_id()));
            $items = array();
            foreach ($pending as $item) {
                if ((int) $item['qty'] > 0) {
                    $items[] = array('item_id' => (int) $item['item_id'], 'qty' => (int) $item['qty']);
                }
            }
            if (!$items) {
                return $shipment;
            }
            $class = self::CLASS_NAME;
            $fulfillment = new $class();
            $fulfillment->set_entity_type(WC_Order::class);
            $fulfillment->set_entity_id((string) $order->get_id());
            $fulfillment->set_status('unfulfilled');
            $fulfillment->set_items($items);
            $fulfillment->set_tracking_number($shipment['awb']);
            $fulfillment->set_shipment_provider(self::provider($shipment['carrier_id']));
            $fulfillment->set_tracking_url($shipment['track_url']);
            $fulfillment->save();
            return EuroParcelComWC_Shipments::update($shipment['id'], array('fulfillment_id' => $fulfillment->get_id()));
        } catch (\Throwable $e) {
            // The AWB is made whatever WooCommerce says about its fulfillment
            EuroParcelComWC_Api::log('warning', 'Fulfillment not saved for order ' . $order->get_id() . ': ' . $e->getMessage());
            return $shipment;
        }
    }

    /**
     * The courier has the parcel: the fulfillment is done
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     */
    public static function shipped($shipment) {
        self::change($shipment, function ($fulfillment) {
            if ($fulfillment->get_is_fulfilled()) {
                return;
            }
            $fulfillment->set_status('fulfilled');
            $fulfillment->save();
        });
    }

    /**
     * The AWB was cancelled: its products can be sent with another one
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     */
    public static function cancelled($shipment) {
        self::change($shipment, function ($fulfillment) {
            $fulfillment->delete();
        });
    }

    /**
     * Read the fulfillment of a shipment and do something with it
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment
     * @param    callable    $callback    Gets the fulfillment
     */
    private static function change($shipment, $callback) {
        if (!$shipment['fulfillment_id'] || !self::is_on()) {
            return;
        }
        try {
            $class = self::CLASS_NAME;
            $fulfillment = new $class($shipment['fulfillment_id']);
            if ($fulfillment->get_id()) {
                $callback($fulfillment);
            }
        } catch (\Throwable $e) {
            EuroParcelComWC_Api::log('warning', 'Fulfillment ' . $shipment['fulfillment_id'] . ' not changed: ' . $e->getMessage());
        }
    }

    /**
     * Name WooCommerce uses for a courier
     *
     * @since    2.0.0
     * @param    int    $carrier_id    eAWB courier id
     * @return   string
     */
    private static function provider($carrier_id) {
        return isset(self::KNOWN[$carrier_id]) ? self::KNOWN[$carrier_id] : 'eawb-' . (int) $carrier_id;
    }
}
