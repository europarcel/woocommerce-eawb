<?php
/**
 * Parcel of the order, shown to the customer
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/order/europarcel-tracking.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var WC_Order $order
 * @var array    $parcels awb, carrier, logo, step, progress (0 to 4), text, help, events (at, text, place), url
 */

defined('ABSPATH') || exit;

$europarcelcomwc_places = array(
    __('Prepared', 'europarcel-com'),
    __('At the courier', 'europarcel-com'),
    __('Close to you', 'europarcel-com'),
    __('Received', 'europarcel-com'),
);
?>
<section class="europarcel-tracking">
    <h2 class="europarcel-tracking__title"><?php esc_html_e('Your delivery', 'europarcel-com'); ?></h2>
    <?php foreach ($parcels as $europarcelcomwc_parcel) : ?>
        <div class="europarcel-parcel">
            <div class="europarcel-parcel__head">
                <?php if ($europarcelcomwc_parcel['logo'] !== '') : ?>
                    <img class="europarcel-parcel__logo" src="<?php echo esc_url($europarcelcomwc_parcel['logo']); ?>" alt="" width="64" height="32" />
                <?php endif; ?>
                <div>
                    <p class="europarcel-parcel__text"><?php echo esc_html($europarcelcomwc_parcel['text']); ?></p>
                    <p class="europarcel-parcel__awb">
                        <?php
                        /* translators: 1: courier name, 2: AWB number */
                        echo esc_html(sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $europarcelcomwc_parcel['carrier'], $europarcelcomwc_parcel['awb']));
                        ?>
                    </p>
                </div>
            </div>
            <?php if ($europarcelcomwc_parcel['progress']) : ?>
                <ol class="europarcel-parcel__steps">
                    <?php foreach ($europarcelcomwc_places as $europarcelcomwc_index => $europarcelcomwc_place) : ?>
                        <li class="<?php echo $europarcelcomwc_index < $europarcelcomwc_parcel['progress'] ? 'is-done' : ''; ?>"<?php echo $europarcelcomwc_index + 1 === $europarcelcomwc_parcel['progress'] ? ' aria-current="step"' : ''; ?>><?php echo esc_html($europarcelcomwc_place); ?></li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['locker'] !== '') : ?>
                <p class="europarcel-parcel__help"><?php echo esc_html__('Locker:', 'europarcel-com') . ' ' . esc_html($europarcelcomwc_parcel['locker']); ?></p>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['help'] !== '') : ?>
                <p class="europarcel-parcel__help"><?php echo esc_html($europarcelcomwc_parcel['help']); ?></p>
            <?php endif; ?>
            <?php if ($europarcelcomwc_parcel['events']) : ?>
                <ul class="europarcel-parcel__events">
                    <?php foreach ($europarcelcomwc_parcel['events'] as $europarcelcomwc_event) : ?>
                        <li>
                            <span class="europarcel-parcel__at"><?php echo esc_html($europarcelcomwc_event['at']); ?></span>
                            <span><?php echo esc_html($europarcelcomwc_event['text'] . ($europarcelcomwc_event['place'] !== '' ? ' (' . $europarcelcomwc_event['place'] . ')' : '')); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="europarcel-parcel__action">
                <a class="button wp-element-button" href="<?php echo esc_url($europarcelcomwc_parcel['url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Track the parcel', 'europarcel-com'); ?></a>
            </p>
        </div>
    <?php endforeach; ?>
</section>
