<?php
/**
 * Parcel of the order, on the order page of the customer
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/order/europarcel-tracking.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order $order
 * @var array    $parcels awb, carrier, logo, step, tone (going, stopped, done), text, help, steps (label, day, state), locker, cod_amount, url, in_shop
 */

defined('ABSPATH') || exit;

$europarcelcomwc_step_names = array(
    'done' => __('Done', 'europarcel-com'),
    'now' => __('Now', 'europarcel-com'),
    'next' => __('Next', 'europarcel-com'),
);
?>
<section class="eawb-t eawb-t--order">
    <h2 class="eawb-t__name"><?php esc_html_e('Your delivery', 'europarcel-com'); ?></h2>
    <?php foreach ($parcels as $europarcelcomwc_parcel) : ?>
        <div class="eawb-t__card is-<?php echo esc_attr($europarcelcomwc_parcel['tone']); ?>">
            <h3 class="eawb-t__state"><?php echo esc_html($europarcelcomwc_parcel['text']); ?></h3>
            <?php if ($europarcelcomwc_parcel['help'] !== '') : ?>
                <p class="eawb-t__line"><?php echo esc_html($europarcelcomwc_parcel['help']); ?></p>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['steps']) : ?>
                <ol class="eawb-t__steps">
                    <?php foreach ($europarcelcomwc_parcel['steps'] as $europarcelcomwc_step) : ?>
                        <li class="is-<?php echo esc_attr($europarcelcomwc_step['state']); ?>"<?php echo $europarcelcomwc_step['state'] === 'now' ? ' aria-current="step"' : ''; ?>>
                            <span class="eawb-hide"><?php echo esc_html($europarcelcomwc_step_names[$europarcelcomwc_step['state']]); ?>:</span>
                            <b><?php echo esc_html($europarcelcomwc_step['label']); ?></b>
                            <small><?php echo esc_html($europarcelcomwc_step['day']); ?></small>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['locker'] !== '') : ?>
                <p class="eawb-t__row"><?php EuroParcelComWC_Icons::show('map-pin', 19); ?><a class="eawb-t__link" href="<?php echo esc_url(EuroParcelComWC_Parcel::map_url($europarcelcomwc_parcel['locker'])); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($europarcelcomwc_parcel['locker']); ?></a></p>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['cod_amount'] > 0) : ?>
                <p class="eawb-t__row">
                    <?php EuroParcelComWC_Icons::show('banknote', 19); ?>
                    <span>
                        <?php
                        /* translators: %s: amount to pay */
                        echo esc_html(sprintf(__('To pay when you receive it: %s', 'europarcel-com'), EuroParcelComWC_Awb::ron($europarcelcomwc_parcel['cod_amount'])));
                        ?>
                    </span>
                </p>
            <?php endif; ?>
            <div class="eawb-t__end">
                <a class="eawb-t__btn" href="<?php echo esc_url($europarcelcomwc_parcel['url']); ?>"<?php echo $europarcelcomwc_parcel['in_shop'] ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>><?php esc_html_e('Track the parcel', 'europarcel-com'); ?></a>
                <span class="eawb-t__awb">
                    <?php if ($europarcelcomwc_parcel['logo'] !== '') : ?>
                        <img src="<?php echo esc_url($europarcelcomwc_parcel['logo']); ?>" alt="" width="64" height="32" />
                    <?php endif; ?>
                    <span><small><?php echo esc_html($europarcelcomwc_parcel['carrier']); ?></small><b><?php echo esc_html($europarcelcomwc_parcel['awb']); ?></b></span>
                </span>
            </div>
        </div>
    <?php endforeach; ?>
</section>
