<?php
/**
 * E-mail about a parcel: sent, out for delivery or waiting in the locker
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/europarcel-parcel.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order   $order
 * @var string     $type               shipped, delivery or locker
 * @var array      $view               hello, line, code, steps (label, day, state), locker (name, address), map_url, courier, awb, to_pay, track_url,
 *                                     products (name, quantity, image), shop (name, phone, email), english
 * @var array|null $shipment           AWB the e-mail is about, null in the preview
 * @var string     $email_heading
 * @var string     $additional_content
 * @var bool       $sent_to_admin
 * @var bool       $plain_text
 * @var WC_Email   $email
 */

defined('ABSPATH') || exit;

$europarcelcomwc_color = EuroParcelComWC_Buyer::readable(get_option('woocommerce_email_base_color', '#720eec'));
$europarcelcomwc_rows = array_filter(array(
    __('Courier', 'europarcel-com') => $view['courier'],
    __('AWB', 'europarcel-com') => $view['awb'],
    __('To pay when you receive it', 'europarcel-com') => $view['to_pay'],
), 'strlen');

// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingHookComment -- hooks of WooCommerce e-mails, documented there.
do_action('woocommerce_email_header', $email_heading, $email);
?>
<p style="margin:0 0 12px;font-size:16px;line-height:25px;"><?php echo esc_html($view['hello']); ?></p>
<p style="margin:0 0 24px;font-size:16px;line-height:25px;"><?php echo esc_html($view['line']); ?></p>

<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" bgcolor="<?php echo esc_attr($europarcelcomwc_color); ?>" style="width:100%;margin:0 0 24px;border-collapse:separate;border-radius:10px;background-color:<?php echo esc_attr($europarcelcomwc_color); ?>;">
    <tr>
        <td align="left" style="padding:26px 26px 28px;color:#ffffff;text-align:left;">
            <p style="margin:0 0 4px;color:#ffffff;font-size:14px;line-height:20px;">
                <?php
                /* translators: %s: order number */
                echo esc_html(sprintf(__('Order %s', 'europarcel-com'), $order->get_order_number()));
                ?>
            </p>
            <?php if (!$view['steps']) : // Going back: neither the locker nor the address is where it goes ?>
                <p style="margin:0;color:#ffffff;font-size:20px;font-weight:bold;line-height:27px;"><?php echo esc_html($view['shop']['name']); ?></p>
            <?php elseif ($view['locker']) : ?>
                <p style="margin:0;color:#ffffff;font-size:20px;font-weight:bold;line-height:27px;"><a href="<?php echo esc_url($view['map_url']); ?>" target="_blank" style="color:#ffffff;font-weight:bold;text-decoration:underline;"><?php echo esc_html($view['locker'][0]); ?></a></p>
                <p style="margin:2px 0 0;color:#ffffff;font-size:15px;line-height:22px;"><?php echo esc_html($view['locker'][1]); ?></p>
            <?php else : ?>
                <p style="margin:0;color:#ffffff;font-size:20px;font-weight:bold;line-height:27px;"><?php esc_html_e('To your address', 'europarcel-com'); ?></p>
            <?php endif; ?>
            <?php if ($view['steps']) : ?>
                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;margin:22px 0 0;border-collapse:collapse;table-layout:fixed;">
                    <tr>
                        <?php foreach ($view['steps'] as $europarcelcomwc_step) : ?>
                            <td valign="top" width="25%" style="width:25%;padding:0 6px 0 0;color:#ffffff;text-align:left;vertical-align:top;">
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;border-collapse:collapse;"><tr><td height="6" bgcolor="<?php echo $europarcelcomwc_step['state'] === 'next' ? esc_attr(EuroParcelComWC_Buyer::lighter($europarcelcomwc_color)) : '#ffffff'; ?>" style="height:6px;padding:0;border-radius:6px;background-color:<?php echo $europarcelcomwc_step['state'] === 'next' ? esc_attr(EuroParcelComWC_Buyer::lighter($europarcelcomwc_color)) : '#ffffff'; ?>;font-size:0;line-height:6px;">&nbsp;</td></tr></table>
                                <p style="margin:8px 0 0;color:#ffffff;font-size:13px;line-height:17px;<?php echo $europarcelcomwc_step['state'] === 'next' ? '' : 'font-weight:bold;'; ?>"><?php echo esc_html($europarcelcomwc_step['label']); ?></p>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                </table>
            <?php endif; ?>
            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 0;border-collapse:separate;">
                <tr>
                    <td align="center" bgcolor="#ffffff" style="padding:0;border-radius:8px;background-color:#ffffff;">
                        <a href="<?php echo esc_url($view['track_url']); ?>" target="_blank" style="display:inline-block;padding:14px 26px;border-radius:8px;color:<?php echo esc_attr($europarcelcomwc_color); ?>;font-size:16px;font-weight:bold;line-height:20px;text-decoration:none;"><?php esc_html_e('Track the parcel', 'europarcel-com'); ?></a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;margin:0 0 20px;border-collapse:collapse;">
    <?php foreach ($europarcelcomwc_rows as $europarcelcomwc_name => $europarcelcomwc_value) : ?>
        <tr>
            <td align="left" style="padding:6px 12px 6px 0;font-size:15px;line-height:22px;text-align:left;"><?php echo esc_html($europarcelcomwc_name); ?></td>
            <td align="right" style="padding:6px 0;font-size:15px;font-weight:bold;line-height:22px;text-align:right;"><?php echo esc_html($europarcelcomwc_value); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php if ($view['code'] !== '') : ?>
    <p style="margin:0 0 20px;font-size:16px;line-height:25px;"><?php echo esc_html($view['code']); ?></p>
<?php endif; ?>
<?php if ($view['english']) : ?>
    <p lang="en" style="margin:0 0 20px;font-size:16px;line-height:25px;"><?php echo esc_html($view['english']); ?></p>
<?php endif; ?>

<?php if ($view['products']) : ?>
    <h2 style="margin:0 0 6px;padding-top:20px;border-top:1px solid #e2e4e7;font-size:17px;line-height:24px;"><?php esc_html_e('In your order', 'europarcel-com'); ?></h2>
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;margin:0 0 20px;border-collapse:collapse;">
        <?php foreach ($view['products'] as $europarcelcomwc_product) : ?>
            <tr>
                <?php if ($europarcelcomwc_product['image'] !== '') : ?>
                    <td width="48" valign="middle" style="width:48px;padding:7px 14px 7px 0;"><img src="<?php echo esc_url($europarcelcomwc_product['image']); ?>" alt="" width="48" height="48" style="display:block;width:48px;height:48px;margin:0;border-radius:6px;" /></td>
                <?php else : ?>
                    <td width="1" style="width:1px;padding:0;"></td>
                <?php endif; ?>
                <td align="left" valign="middle" style="padding:7px 12px 7px 0;font-size:15px;line-height:21px;text-align:left;"><?php echo esc_html($europarcelcomwc_product['name']); ?></td>
                <td align="right" valign="middle" style="padding:7px 0;font-size:15px;line-height:21px;text-align:right;white-space:nowrap;"><?php echo esc_html('× ' . wc_format_decimal($europarcelcomwc_product['quantity'], '', true)); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
<?php
if ($additional_content) {
    echo '<div style="font-size:16px;line-height:25px;">' . wp_kses_post(wpautop(wptexturize($additional_content))) . '</div>';
}
if ($view['shop']['phone'] !== '') {
    /* translators: %s: phone number of the shop */
    echo '<p style="margin:0;font-size:16px;line-height:25px;">' . esc_html(sprintf(__('A question? Reply to this e-mail or call us at %s.', 'europarcel-com'), $view['shop']['phone'])) . '</p>';
} elseif ($view['shop']['email'] !== '') {
    echo '<p style="margin:0;font-size:16px;line-height:25px;">' . esc_html__('A question? Reply to this e-mail.', 'europarcel-com') . '</p>';
}
do_action('woocommerce_email_footer', $email);
