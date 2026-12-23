<?php
/**
 * E-mail about a parcel, text version
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/europarcel-parcel.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order   $order
 * @var string     $type               shipped, delivery or locker
 * @var array      $view               The same as in emails/europarcel-parcel.php
 * @var array|null $shipment           AWB the e-mail is about, null in the preview
 * @var string     $email_heading
 * @var string     $additional_content
 * @var bool       $sent_to_admin
 * @var bool       $plain_text
 * @var WC_Email   $email
 */

defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
echo esc_html($view['hello']) . "\n\n";
echo esc_html($view['line']) . "\n\n";
/* translators: %s: order number */
echo esc_html(sprintf(__('Order %s', 'europarcel-com'), $order->get_order_number())) . "\n";
// A parcel that goes back has no steps, and neither the locker nor the address is where it goes
if ($view['steps']) {
    echo esc_html($view['locker'] ? implode(', ', array_filter($view['locker'], 'strlen')) : __('To your address', 'europarcel-com')) . "\n";
}
/* translators: 1: courier name, 2: AWB number */
echo esc_html(sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $view['courier'], $view['awb'])) . "\n";
if ($view['to_pay'] !== '') {
    /* translators: %s: amount to pay */
    echo esc_html(sprintf(__('To pay when you receive it: %s', 'europarcel-com'), $view['to_pay'])) . "\n";
}
echo "\n" . esc_html__('Track the parcel', 'europarcel-com') . ': ' . esc_url_raw($view['track_url']) . "\n\n";
if ($view['code'] !== '') {
    echo esc_html($view['code']) . "\n\n";
}
if ($view['english']) {
    echo esc_html($view['english']) . "\n\n";
}
if ($view['products']) {
    echo esc_html__('In your order', 'europarcel-com') . ":\n";
    foreach ($view['products'] as $europarcelcomwc_product) {
        echo '- ' . esc_html($europarcelcomwc_product['name'] . ' × ' . wc_format_decimal($europarcelcomwc_product['quantity'], '', true)) . "\n";
    }
    echo "\n";
}
if ($additional_content) {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n\n";
}
if ($view['shop']['phone'] !== '') {
    /* translators: %s: phone number of the shop */
    echo esc_html(sprintf(__('A question? Reply to this e-mail or call us at %s.', 'europarcel-com'), $view['shop']['phone'])) . "\n\n";
} elseif ($view['shop']['email'] !== '') {
    echo esc_html__('A question? Reply to this e-mail.', 'europarcel-com') . "\n\n";
}
// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- filter of WooCommerce e-mails, documented there.
echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
