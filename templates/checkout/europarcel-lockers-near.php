<?php
/**
 * Lockers near the customer, on the classic checkout
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/checkout/europarcel-lockers-near.php.
 * Keep the class and the data attributes: the script draws the lockers in the element with data-europarcel-near.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var array $view instance, networks (id, name, logo, price), county, town, street, home (id, package, price) or null, locker (id, name, address, logo, network) or null, question, near, phone, free, cod
 */

defined('ABSPATH') || exit;
?>
<tr class="europarcel-locker-row" data-europarcel-locker="<?php echo esc_attr(wp_json_encode($view)); ?>">
    <td colspan="2">
        <div data-europarcel-near class="eawb-near"><div class="eawb-near__head"></div><div class="eawb-box eawb-near__list"></div></div>
        <div class="eawb-near">
            <?php if ($view['question'] !== '') : ?>
                <div class="eawb-near__ask" role="alert">
                    <p class="europarcel-question"><?php echo esc_html($view['question']); ?></p>
                    <button type="button" class="eawb-near__link europarcel-keep"><?php esc_html_e('Keep the locker', 'europarcel-com'); ?></button>
                </div>
            <?php endif; ?>
            <p class="eawb-near__code"><?php EuroParcelComWC_Icons::show('smartphone', 18); ?><span><?php esc_html_e('The code that opens the locker comes to your mobile phone.', 'europarcel-com'); ?></span></p>
        </div>
    </td>
</tr>
