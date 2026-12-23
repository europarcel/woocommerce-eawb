<?php
/**
 * "Where is my parcel?": find an order without an account
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/order/europarcel-tracking-form.php.
 *
 * @package Europarcel\Templates
 * @version 2.0.0
 *
 * @var string $message Answer to the last search
 * @var string $number  What was searched
 * @var string $email   What was searched
 * @var string $action  Address of the page
 * @var array  $shop    name, phone, email
 */

defined('ABSPATH') || exit;
?>
<div class="eawb-t eawb-t--find">
    <form method="post" action="<?php echo esc_url($action); ?>" class="eawb-t__card">
        <p class="eawb-t__intro"><?php esc_html_e('Write the e-mail of the order and its number. You see at once where the parcel is.', 'europarcel-com'); ?></p>
        <?php if ($message !== '') : ?>
            <p class="eawb-t__said" role="alert"><?php echo esc_html($message); ?></p>
        <?php endif; ?>
        <p class="eawb-t__field">
            <label for="eawb-email"><?php esc_html_e('E-mail of the order', 'europarcel-com'); ?></label>
            <input type="email" id="eawb-email" name="eawb_email" value="<?php echo esc_attr($email); ?>" autocomplete="email" required />
        </p>
        <p class="eawb-t__field">
            <label for="eawb-number"><?php esc_html_e('Order number or AWB', 'europarcel-com'); ?></label>
            <input type="text" id="eawb-number" name="eawb_number" value="<?php echo esc_attr($number); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="eawb-number-help" required />
            <small id="eawb-number-help"><?php esc_html_e('Both are in the e-mails you got from us.', 'europarcel-com'); ?></small>
        </p>
        <button type="submit" class="eawb-t__btn"><?php EuroParcelComWC_Icons::show('search', 19); ?><span><?php esc_html_e('Show my parcel', 'europarcel-com'); ?></span></button>
        <?php if ($shop['phone'] !== '' || $shop['email'] !== '') : ?>
            <p class="eawb-t__else">
                <?php esc_html_e('You do not find them?', 'europarcel-com'); ?>
                <?php if ($shop['phone'] !== '') : ?>
                    <a class="eawb-t__link" href="<?php echo esc_url(EuroParcelComWC_Parcel::tel($shop['phone']), array('tel')); ?>"><?php echo esc_html(EuroParcelComWC_Parcel::call_label($shop['name'])); ?></a>
                <?php else : ?>
                    <a class="eawb-t__link" href="<?php echo esc_url('mailto:' . $shop['email'], array('mailto')); ?>"><?php esc_html_e('Write to us', 'europarcel-com'); ?></a>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </form>
</div>
