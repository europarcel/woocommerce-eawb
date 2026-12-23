<?php
/**
 * Parcel of the order in the shop e-mails, text version
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/europarcel-tracking.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order $order
 * @var array    $parcels awb, carrier, text, help, url
 */

defined('ABSPATH') || exit;

echo "\n" . esc_html(wc_strtoupper(__('Your delivery', 'europarcel-com'))) . "\n\n";
foreach ($parcels as $europarcelcomwc_parcel) {
    echo esc_html($europarcelcomwc_parcel['text']) . "\n";
    /* translators: 1: courier name, 2: AWB number */
    echo esc_html(sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $europarcelcomwc_parcel['carrier'], $europarcelcomwc_parcel['awb'])) . "\n";
    if ($europarcelcomwc_parcel['locker'] !== '') {
        echo esc_html__('Locker:', 'europarcel-com') . ' ' . esc_html($europarcelcomwc_parcel['locker']) . "\n";
    }
    if ($europarcelcomwc_parcel['help'] !== '') {
        echo esc_html($europarcelcomwc_parcel['help']) . "\n";
    }
    echo esc_html__('Track the parcel', 'europarcel-com') . ': ' . esc_url_raw($europarcelcomwc_parcel['url']) . "\n\n";
}
