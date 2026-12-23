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
 * @var array    $parcels awb, carrier, text, help, locker, url
 */

defined('ABSPATH') || exit;

$europarcelcomwc_color = EuroParcelComWC_Buyer::readable(get_option('woocommerce_email_base_color', '#720eec'));
?>
<h2 style="margin:24px 0 12px;"><?php esc_html_e('Your delivery', 'europarcel-com'); ?></h2>
<?php foreach ($parcels as $europarcelcomwc_parcel) : ?>
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;margin:0 0 24px;border:1px solid #dcdfe3;border-collapse:separate;border-radius:10px;">
        <tr>
            <td align="left" style="padding:20px 22px 22px;text-align:left;">
                <p style="margin:0 0 4px;font-size:18px;font-weight:bold;line-height:25px;"><?php echo esc_html($europarcelcomwc_parcel['text']); ?></p>
                <?php if ($europarcelcomwc_parcel['help'] !== '') : ?>
                    <p style="margin:0 0 10px;font-size:15px;line-height:22px;"><?php echo esc_html($europarcelcomwc_parcel['help']); ?></p>
                <?php endif; ?>
                <?php if ($europarcelcomwc_parcel['locker'] !== '') : ?>
                    <p style="margin:0 0 4px;font-size:15px;line-height:22px;"><a href="<?php echo esc_url(EuroParcelComWC_Parcel::map_url($europarcelcomwc_parcel['locker'])); ?>" target="_blank" style="color:<?php echo esc_attr($europarcelcomwc_color); ?>;text-decoration:underline;"><?php echo esc_html($europarcelcomwc_parcel['locker']); ?></a></p>
                <?php endif; ?>
                <p style="margin:0 0 16px;font-size:15px;line-height:22px;">
                    <?php
                    /* translators: 1: courier name, 2: AWB number */
                    echo esc_html(sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $europarcelcomwc_parcel['carrier'], $europarcelcomwc_parcel['awb']));
                    ?>
                </p>
                <a href="<?php echo esc_url($europarcelcomwc_parcel['url']); ?>" target="_blank" style="display:inline-block;padding:12px 22px;border-radius:8px;background-color:<?php echo esc_attr($europarcelcomwc_color); ?>;color:#ffffff;font-size:15px;font-weight:bold;line-height:20px;text-decoration:none;"><?php esc_html_e('Track the parcel', 'europarcel-com'); ?></a>
            </td>
        </tr>
    </table>
<?php endforeach; ?>
