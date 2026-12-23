<?php
/**
 * E-mail about a parcel, text version
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/europarcel-parcel.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order $order
 * @var string   $type               shipped, delivery or locker
 * @var string   $email_heading
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 * @var array|null $shipment         AWB the e-mail is about: awb, carrier_name, cod_amount; null in the preview
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
/* translators: %s: first name of the customer */
echo esc_html($order->get_billing_first_name() !== '' ? sprintf(__('Hi %s,', 'europarcel-com'), $order->get_billing_first_name()) : __('Hi,', 'europarcel-com')) . "\n\n";
/* translators: 1: order number, 2: shop name */
echo esc_html(sprintf(__('This is about your order %1$s from %2$s.', 'europarcel-com'), $order->get_order_number(), wp_specialchars_decode(get_option('blogname'), ENT_QUOTES))) . "\n";
EuroParcelComWC_Customer_Tracking::render_email_box($order, true, $shipment ? $shipment['awb'] : '');
if ($shipment && $shipment['cod_amount'] > 0) {
    /* translators: %s: amount to pay */
    echo esc_html(sprintf(__('To pay when you receive it: %s.', 'europarcel-com'), EuroParcelComWC_Awb::ron($shipment['cod_amount']))) . "\n\n";
}
if ($additional_content) {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n\n";
}
// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- filter of WooCommerce e-mails, documented there.
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
