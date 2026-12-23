<?php
/**
 * Parcel of the order in the shop e-mails
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/europarcel-tracking.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order $order
 * @var array    $parcels awb, carrier, text, help, url
 */

defined('ABSPATH') || exit;

$europarcelcomwc_color = get_option('woocommerce_email_base_color', '#720eec');
$europarcelcomwc_on_color = wc_light_or_dark($europarcelcomwc_color, '#202020', '#ffffff');
?>
<h2><?php esc_html_e('Your delivery', 'europarcel-com'); ?></h2>
<?php foreach ($parcels as $europarcelcomwc_parcel) : ?>
    <table cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;margin:0 0 24px;border:1px solid #e0e0e0;border-radius:4px;">
        <tr>
            <td style="padding:16px;">
                <p style="margin:0 0 4px;font-weight:bold;"><?php echo esc_html($europarcelcomwc_parcel['text']); ?></p>
                <p style="margin:0 0 12px;">
                    <?php
                    /* translators: 1: courier name, 2: AWB number */
                    echo esc_html(sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $europarcelcomwc_parcel['carrier'], $europarcelcomwc_parcel['awb']));
                    ?>
                </p>
                <?php if ($europarcelcomwc_parcel['locker'] !== '') : ?>
                    <p style="margin:0 0 12px;"><?php echo esc_html__('Locker:', 'europarcel-com') . ' ' . esc_html($europarcelcomwc_parcel['locker']); ?></p>
                <?php endif; ?>
                <?php if ($europarcelcomwc_parcel['help'] !== '') : ?>
                    <p style="margin:0 0 12px;"><?php echo esc_html($europarcelcomwc_parcel['help']); ?></p>
                <?php endif; ?>
                <a href="<?php echo esc_url($europarcelcomwc_parcel['url']); ?>" style="display:inline-block;padding:10px 18px;border-radius:4px;text-decoration:none;font-weight:bold;background-color:<?php echo esc_attr($europarcelcomwc_color); ?>;color:<?php echo esc_attr($europarcelcomwc_on_color); ?>;"><?php esc_html_e('Track the parcel', 'europarcel-com'); ?></a>
            </td>
        </tr>
    </table>
<?php endforeach; ?>
