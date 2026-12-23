<?php
/**
 * The tracking page of an order
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/order/europarcel-tracking-page.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var array $view heading, message, shared, number, shop (name, phone, email), state (key, title, line, tone), english, action (type, label, icon, url),
 *                  steps (label, day, state), history (at, text, place), locker (name, address), map_url, awb, courier, courier_phone, logo, to_pay,
 *                  share_url, write_url, question_url, parcels (awb, courier, text, url, current), products (name, quantity, image), again (nonce, url), related
 */

defined('ABSPATH') || exit;

$europarcelcomwc_heading = $view['heading'] === 'h1' ? 'h1' : 'h2';
$europarcelcomwc_part = $view['heading'] === 'h1' ? 'h2' : 'h3';
$europarcelcomwc_step_names = array(
    'done' => __('Done', 'europarcel-com'),
    'now' => __('Now', 'europarcel-com'),
    'next' => __('Next', 'europarcel-com'),
);
$europarcelcomwc_icons = array('stopped' => 'triangle-alert', 'done' => 'check');
$europarcelcomwc_action = $view['action'];
$europarcelcomwc_has_side = $view['locker'] || $view['to_pay'] !== '' || $europarcelcomwc_action;
$europarcelcomwc_has_shop = !$view['shared'] && ($view['shop']['phone'] !== '' || $view['question_url'] !== '');
?>
<div class="eawb-t alignwide is-<?php echo esc_attr($view['state']['tone']); ?>">
    <?php if ($view['message'] !== '') : ?>
        <p class="eawb-t__said" role="alert"><?php echo esc_html($view['message']); ?></p>
    <?php endif; ?>
    <?php if ($view['parcels']) : ?>
        <nav class="eawb-t__parcels" aria-label="<?php esc_attr_e('Parcels of the order', 'europarcel-com'); ?>">
            <?php foreach ($view['parcels'] as $europarcelcomwc_index => $europarcelcomwc_parcel) : ?>
                <a href="<?php echo esc_url($europarcelcomwc_parcel['url']); ?>"<?php echo $europarcelcomwc_parcel['current'] ? ' aria-current="page"' : ''; ?>>
                    <b>
                        <?php
                        /* translators: 1: number of the parcel, 2: number of parcels */
                        echo esc_html(sprintf(__('Parcel %1$d of %2$d', 'europarcel-com'), $europarcelcomwc_index + 1, count($view['parcels'])));
                        ?>
                    </b>
                    <small><?php echo esc_html($europarcelcomwc_parcel['text']); ?></small>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <section class="eawb-t__top<?php echo $europarcelcomwc_has_side ? '' : ' is-alone'; ?>">
        <div class="eawb-t__say">
            <p class="eawb-t__of">
                <?php
                /* translators: %s: order number */
                echo esc_html(implode(' · ', array_filter(array($view['number'] === '' ? '' : sprintf(__('Order %s', 'europarcel-com'), $view['number']), $view['shop']['name']), 'strlen')));
                ?>
            </p>
            <<?php echo esc_html($europarcelcomwc_heading); ?> class="eawb-t__state"><?php echo isset($europarcelcomwc_icons[$view['state']['tone']]) ? EuroParcelComWC_Icons::svg($europarcelcomwc_icons[$view['state']['tone']], 32) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG of the plugin ?><span><?php echo esc_html($view['state']['title']); ?></span></<?php echo esc_html($europarcelcomwc_heading); ?>>
            <?php if ($view['state']['line'] !== '') : ?>
                <p class="eawb-t__line"><?php echo esc_html($view['state']['line']); ?></p>
            <?php endif; ?>
            <?php if ($view['english']) : ?>
                <p class="eawb-t__en" lang="en"><b><?php echo esc_html($view['english']['title']); ?>.</b> <?php echo esc_html($view['english']['line']); ?></p>
            <?php endif; ?>
            <?php if ($view['steps']) : ?>
                <ol class="eawb-t__steps">
                    <?php foreach ($view['steps'] as $europarcelcomwc_step) : ?>
                        <li class="is-<?php echo esc_attr($europarcelcomwc_step['state']); ?>"<?php echo $europarcelcomwc_step['state'] === 'now' ? ' aria-current="step"' : ''; ?>>
                            <span class="eawb-hide"><?php echo esc_html($europarcelcomwc_step_names[$europarcelcomwc_step['state']]); ?>:</span>
                            <b><?php echo esc_html($europarcelcomwc_step['label']); ?></b>
                            <small><?php echo esc_html($europarcelcomwc_step['day']); ?></small>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
        <?php if ($europarcelcomwc_has_side) : ?>
            <div class="eawb-t__side<?php echo $view['locker'] || $view['to_pay'] !== '' ? '' : ' is-bare'; ?>">
                <?php if ($view['locker']) : ?>
                    <a class="eawb-t__place" href="<?php echo esc_url($view['map_url']); ?>" target="_blank" rel="noopener noreferrer">
                        <?php EuroParcelComWC_Icons::show('map-pin', 20); ?>
                        <span>
                            <b><?php echo esc_html($view['locker'][0]); ?></b>
                            <?php if ($view['locker'][1] !== '') : ?>
                                <small><?php echo esc_html($view['locker'][1]); ?></small>
                            <?php endif; ?>
                        </span>
                    </a>
                <?php endif; ?>
                <?php if ($view['to_pay'] !== '') : ?>
                    <p class="eawb-t__pay"><span><?php esc_html_e('To pay when you receive it', 'europarcel-com'); ?></span> <b><?php echo esc_html($view['to_pay']); ?></b></p>
                <?php endif; ?>
                <?php if ($europarcelcomwc_action) : ?>
                    <a class="eawb-t__btn<?php echo $view['state']['tone'] === 'done' ? ' is-quiet' : ''; ?>" href="<?php echo esc_url($europarcelcomwc_action['url'], array('http', 'https', 'mailto', 'tel')); ?>"<?php echo $europarcelcomwc_action['type'] === 'map' ? ' target="_blank" rel="noopener noreferrer"' : ''; ?><?php echo $europarcelcomwc_action['type'] === 'share' ? ' data-eawb-share="' . esc_attr__('The link is copied', 'europarcel-com') . '"' : ''; ?>>
                        <?php EuroParcelComWC_Icons::show($europarcelcomwc_action['icon'], 19); ?>
                        <span><?php echo esc_html($europarcelcomwc_action['label']); ?></span>
                    </a>
                <?php endif; ?>
                <?php if ($view['state']['key'] === 'locker') : ?>
                    <details class="eawb-t__more">
                        <summary><?php esc_html_e('I did not get the code', 'europarcel-com'); ?><?php EuroParcelComWC_Icons::show('chevron-down', 18); ?></summary>
                        <p>
                            <?php
                            /* translators: %s: courier name */
                            echo esc_html(sprintf(__('Look for a message from %s in your SMS, e-mail and spam.', 'europarcel-com'), $view['courier']));
                            echo ' ';
                            /* translators: 1: courier name, 2: AWB number */
                            echo esc_html(sprintf(__('Not there? Call %1$s and tell them the AWB %2$s.', 'europarcel-com'), $view['courier'], $view['awb']));
                            ?>
                        </p>
                        <?php if ($view['courier_phone'] !== '') : ?>
                            <a class="eawb-t__btn is-quiet" href="<?php echo esc_url(EuroParcelComWC_Parcel::tel($view['courier_phone']), array('tel')); ?>"><?php EuroParcelComWC_Icons::show('phone', 18); ?><span><?php echo esc_html(EuroParcelComWC_Parcel::call_label($view['courier'])); ?><small><?php echo esc_html($view['courier_phone']); ?></small></span></a>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="eawb-t__grid<?php echo $view['awb'] === '' || $view['shared'] ? ' is-alone' : ''; ?>">
        <?php if ($view['awb'] !== '') : ?>
            <section class="eawb-t__card">
                <<?php echo esc_html($europarcelcomwc_part); ?>><?php esc_html_e('The way of the parcel', 'europarcel-com'); ?></<?php echo esc_html($europarcelcomwc_part); ?>>
                <?php if ($view['history']) : ?>
                    <ol class="eawb-t__way">
                        <li><b><?php echo esc_html($view['history'][0]['text']); ?></b><small><?php echo esc_html(implode(' · ', array_filter(array($view['history'][0]['at'], $view['history'][0]['place']), 'strlen'))); ?></small></li>
                    </ol>
                    <?php if (count($view['history']) > 1) : ?>
                        <details class="eawb-t__more eawb-t__more--way">
                            <summary><?php esc_html_e('See the whole way', 'europarcel-com'); ?><?php EuroParcelComWC_Icons::show('chevron-down', 18); ?></summary>
                            <ol class="eawb-t__way">
                                <?php foreach (array_slice($view['history'], 1) as $europarcelcomwc_event) : ?>
                                    <li><b><?php echo esc_html($europarcelcomwc_event['text']); ?></b><small><?php echo esc_html(implode(' · ', array_filter(array($europarcelcomwc_event['at'], $europarcelcomwc_event['place']), 'strlen'))); ?></small></li>
                                <?php endforeach; ?>
                            </ol>
                        </details>
                    <?php endif; ?>
                <?php else : ?>
                    <p class="eawb-t__none"><?php esc_html_e('The courier has no news yet.', 'europarcel-com'); ?></p>
                <?php endif; ?>
                <div class="eawb-t__awb">
                    <?php if ($view['logo'] !== '') : ?>
                        <img src="<?php echo esc_url($view['logo']); ?>" alt="" width="64" height="32" />
                    <?php endif; ?>
                    <span><small><?php echo esc_html($view['courier']); ?></small><b><?php echo esc_html($view['awb']); ?></b></span>
                    <button type="button" class="eawb-t__btn is-quiet" data-eawb-copy="<?php echo esc_attr($view['awb']); ?>" data-eawb-done="<?php esc_attr_e('Copied', 'europarcel-com'); ?>" aria-label="<?php esc_attr_e('Copy the AWB', 'europarcel-com'); ?>" hidden><?php EuroParcelComWC_Icons::show('copy', 17); ?><span><?php esc_html_e('Copy', 'europarcel-com'); ?></span></button>
                </div>
                <?php if ($view['share_url'] !== '' && !$view['shared'] && (!$europarcelcomwc_action || $europarcelcomwc_action['type'] !== 'share')) : ?>
                    <p class="eawb-t__share">
                        <a class="eawb-t__link" href="<?php echo esc_url($view['share_url']); ?>" data-eawb-share="<?php esc_attr_e('The link is copied', 'europarcel-com'); ?>"><?php EuroParcelComWC_Icons::show('share-2', 18); ?><span><?php esc_html_e('Send the link', 'europarcel-com'); ?></span></a>
                        <small><?php esc_html_e('It shows where the parcel is, without products and prices.', 'europarcel-com'); ?></small>
                    </p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if (!$view['shared'] && ($view['products'] || $europarcelcomwc_has_shop)) : ?>
            <section class="eawb-t__card">
                <?php if ($view['products']) : ?>
                    <<?php echo esc_html($europarcelcomwc_part); ?>><?php echo esc_html($view['state']['key'] === 'delivered' || count($view['parcels']) > 1 ? __('Your order', 'europarcel-com') : __('What you receive', 'europarcel-com')); ?></<?php echo esc_html($europarcelcomwc_part); ?>>
                    <ul class="eawb-t__items">
                        <?php foreach ($view['products'] as $europarcelcomwc_product) : ?>
                            <li>
                                <?php echo wp_kses_post($europarcelcomwc_product['image']); ?>
                                <span>
                                    <b><?php echo esc_html($europarcelcomwc_product['name']); ?></b>
                                    <small>
                                        <?php
                                        /* translators: %s: quantity */
                                        echo esc_html(sprintf(_n('%s piece', '%s pieces', (int) ceil($europarcelcomwc_product['quantity']), 'europarcel-com'), number_format_i18n($europarcelcomwc_product['quantity'], floor($europarcelcomwc_product['quantity']) == $europarcelcomwc_product['quantity'] ? 0 : 2))); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- quantities may be int or float
                                        ?>
                                    </small>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($view['again']) : ?>
                    <form method="post" action="<?php echo esc_url($view['again']['url']); ?>">
                        <input type="hidden" name="eawb_nonce" value="<?php echo esc_attr($view['again']['nonce']); ?>" />
                        <button type="submit" name="eawb_again" value="1" class="eawb-t__btn"><?php EuroParcelComWC_Icons::show('rotate-ccw', 18); ?><span><?php esc_html_e('Order again', 'europarcel-com'); ?></span></button>
                    </form>
                <?php endif; ?>
                <?php if ($europarcelcomwc_has_shop) : ?>
                    <div class="eawb-t__help">
                        <p>
                            <?php
                            /* translators: %s: shop name */
                            echo esc_html(sprintf(__('Need help? Talk to %s.', 'europarcel-com'), $view['shop']['name']));
                            ?>
                        </p>
                        <div>
                            <?php if ($view['shop']['phone'] !== '') : ?>
                                <a class="eawb-t__btn is-quiet" href="<?php echo esc_url(EuroParcelComWC_Parcel::tel($view['shop']['phone']), array('tel')); ?>" aria-label="<?php echo esc_attr(EuroParcelComWC_Parcel::call_label($view['shop']['name'])); ?>"><?php EuroParcelComWC_Icons::show('phone', 18); ?><span><?php echo esc_html($view['shop']['phone']); ?></span></a>
                            <?php endif; ?>
                            <?php if ($view['question_url'] !== '') : ?>
                                <a class="eawb-t__btn is-quiet" href="<?php echo esc_url($view['question_url'], array('mailto')); ?>"><?php EuroParcelComWC_Icons::show('message-circle', 18); ?><span><?php esc_html_e('Write to us', 'europarcel-com'); ?></span></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>

    <?php if ($view['related']) : ?>
        <section class="eawb-t__card eawb-t__card--related">
            <<?php echo esc_html($europarcelcomwc_part); ?>><?php esc_html_e('Goes well with your order', 'europarcel-com'); ?></<?php echo esc_html($europarcelcomwc_part); ?>>
            <ul class="eawb-t__related">
                <?php foreach ($view['related'] as $europarcelcomwc_product) : ?>
                    <li>
                        <a href="<?php echo esc_url($europarcelcomwc_product->get_permalink()); ?>">
                            <?php echo wp_kses_post($europarcelcomwc_product->get_image('woocommerce_thumbnail', array('alt' => '', 'loading' => 'lazy'))); ?>
                            <b><?php echo esc_html($europarcelcomwc_product->get_name()); ?></b>
                        </a>
                        <small><?php echo wp_kses_post($europarcelcomwc_product->get_price_html()); ?></small>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <span class="eawb-hide" role="status" data-eawb-status></span>
</div>
