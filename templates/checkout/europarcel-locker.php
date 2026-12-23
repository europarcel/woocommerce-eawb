<?php
/**
 * Locker of the order, on the classic checkout
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/checkout/europarcel-locker.php.
 * Keep the class and the data attribute of the row and of the buttons: the script uses them.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var array $view instance, networks (id, name, logo), county, town, locker (id, name, address, logo, network) or null, question
 */

defined('ABSPATH') || exit;

$europarcelcomwc_button = 'button' . (wc_wp_theme_get_element_class_name('button') ? ' ' . wc_wp_theme_get_element_class_name('button') : '');
?>
<tr class="europarcel-locker-row" data-europarcel-locker="<?php echo esc_attr(wp_json_encode($view)); ?>">
    <td colspan="2">
        <?php if ($view['locker']) : ?>
            <div class="europarcel-chosen">
                <?php if ($view['locker']['logo'] !== '') : ?>
                    <img src="<?php echo esc_url($view['locker']['logo']); ?>" alt="<?php echo esc_attr($view['locker']['network']); ?>" width="48" height="24" />
                <?php endif; ?>
                <div>
                    <strong><?php echo esc_html($view['locker']['name']); ?></strong>
                    <span><?php echo esc_html($view['locker']['address']); ?></span>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($view['question'] !== '') : ?>
            <p class="europarcel-question" role="alert"><?php echo esc_html($view['question']); ?></p>
            <button type="button" class="<?php echo esc_attr($europarcelcomwc_button); ?> europarcel-keep"><?php esc_html_e('Keep the locker', 'europarcel-com'); ?></button>
            <button type="button" class="<?php echo esc_attr($europarcelcomwc_button); ?> alt europarcel-choose"><?php esc_html_e('Choose another', 'europarcel-com'); ?></button>
        <?php elseif ($view['locker']) : ?>
            <button type="button" class="<?php echo esc_attr($europarcelcomwc_button); ?> europarcel-choose"><?php esc_html_e('Change the locker', 'europarcel-com'); ?></button>
        <?php else : ?>
            <button type="button" class="<?php echo esc_attr($europarcelcomwc_button); ?> alt europarcel-choose europarcel-choose--first"><?php esc_html_e('Choose the locker', 'europarcel-com'); ?></button>
        <?php endif; ?>
    </td>
</tr>
