<?php
/**
 * E-mail about a parcel: sent, out for delivery or waiting in the locker
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/europarcel-parcel.php.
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

// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingHookComment -- hooks of WooCommerce e-mails, documented there.
do_action('woocommerce_email_header', $email_heading, $email);
?>
<p>
    <?php
    /* translators: %s: first name of the customer */
    echo esc_html($order->get_billing_first_name() !== '' ? sprintf(__('Hi %s,', 'europarcel-com'), $order->get_billing_first_name()) : __('Hi,', 'europarcel-com'));
    ?>
</p>
<p>
    <?php
    /* translators: 1: order number, 2: shop name */
    echo esc_html(sprintf(__('This is about your order %1$s from %2$s.', 'europarcel-com'), $order->get_order_number(), wp_specialchars_decode(get_option('blogname'), ENT_QUOTES)));
    ?>
</p>
<?php
EuroParcelComWC_Customer_Tracking::render_email_box($order, false, $shipment ? $shipment['awb'] : '');
if ($shipment && $shipment['cod_amount'] > 0) {
    /* translators: %s: amount to pay */
    echo '<p>' . esc_html(sprintf(__('To pay when you receive it: %s.', 'europarcel-com'), EuroParcelComWC_Awb::ron($shipment['cod_amount']))) . '</p>';
}
if ($additional_content) {
    echo wp_kses_post(wpautop(wptexturize($additional_content)));
}
do_action('woocommerce_email_footer', $email);
