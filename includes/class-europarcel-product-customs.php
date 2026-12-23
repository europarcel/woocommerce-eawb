<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Customs code and origin of products, needed for parcels that leave the European Union
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Product Customs Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Product_Customs {

    const HS_META = '_europarcelcomwc_hs_code';
    const ORIGIN_META = '_europarcelcomwc_origin';
    const DESCRIPTION_META = '_europarcelcomwc_customs_description';

    /**
     * Add the fields to the Shipping tab of the product
     *
     * @since    2.0.0
     */
    public static function register() {
        add_action('woocommerce_product_options_shipping', array(__CLASS__, 'render_fields'));
        add_action('woocommerce_admin_process_product_object', array(__CLASS__, 'save_fields'));
    }

    /**
     * Customs data of a product: its own, else the parent's, else the defaults of the shop
     *
     * @since    2.0.0
     * @param    WC_Product|null    $product    Product
     * @return   array    hs_code, origin, description
     */
    public static function for_product($product) {
        $parent = $product && $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
        $read = function ($meta) use ($product, $parent) {
            $value = $product ? (string) $product->get_meta($meta) : '';
            return $value === '' && $parent ? (string) $parent->get_meta($meta) : $value;
        };
        $hs_code = $read(self::HS_META);
        $origin = $read(self::ORIGIN_META);
        return array(
            'hs_code' => $hs_code !== '' ? $hs_code : (string) EuroParcelComWC_Settings::get('default_hs_code'),
            'origin' => $origin !== '' ? $origin : (string) EuroParcelComWC_Settings::get('default_origin'),
            'description' => $read(self::DESCRIPTION_META),
        );
    }

    /**
     * Keep what the shop owner wrote in the declaration, so the next order has it already
     *
     * @since    2.0.0
     * @param    array    $articles    Lines of the draft
     */
    public static function remember($articles) {
        foreach ($articles as $article) {
            $product = $article['product_id'] ? wc_get_product($article['product_id']) : null;
            if (!$product || !EuroParcelComWC_Draft::is_article_complete($article)) {
                continue;
            }
            $known = self::for_product($product);
            if ($known['hs_code'] !== $article['hs_code'] || $known['origin'] !== $article['origin']) {
                $product->update_meta_data(self::HS_META, $article['hs_code']);
                $product->update_meta_data(self::ORIGIN_META, $article['origin']);
                $product->save_meta_data();
            }
        }
    }

    /**
     * Fields in the Shipping tab
     *
     * @since    2.0.0
     */
    public static function render_fields() {
        if (!EuroParcelComWC_Settings::is_full()) {
            return;
        }
        echo '<div class="options_group">';
        woocommerce_wp_text_input(array(
            'id' => self::HS_META,
            'label' => __('Customs code (HS)', 'europarcel-com'),
            'desc_tip' => true,
            'description' => __('6, 8 or 10 digits. Used by eAWB for parcels outside the European Union.', 'europarcel-com'),
            'custom_attributes' => array('inputmode' => 'numeric', 'maxlength' => 13),
        ));
        woocommerce_wp_select(array(
            'id' => self::ORIGIN_META,
            'label' => __('Country of origin', 'europarcel-com'),
            'options' => array('' => __('As in the eAWB settings', 'europarcel-com')) + WC()->countries->get_countries(),
            'desc_tip' => true,
            'description' => __('Where the product was made. Used by eAWB for parcels outside the European Union.', 'europarcel-com'),
        ));
        woocommerce_wp_text_input(array(
            'id' => self::DESCRIPTION_META,
            'label' => __('Customs description', 'europarcel-com'),
            'desc_tip' => true,
            'description' => __('What the product is, in English, like "women cotton t-shirt". Empty means the product name.', 'europarcel-com'),
            'custom_attributes' => array('maxlength' => 105),
        ));
        echo '</div>';
    }

    /**
     * Save the fields of the Shipping tab
     *
     * @since    2.0.0
     * @param    WC_Product    $product    Product being saved
     */
    public static function save_fields($product) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checked the nonce before this hook.
        if (!isset($_POST[self::HS_META], $_POST[self::ORIGIN_META], $_POST[self::DESCRIPTION_META])) {
            return;
        }
        $digits = preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_POST[self::HS_META])));
        $origin = strtoupper(sanitize_key(wp_unslash($_POST[self::ORIGIN_META])));
        $product->update_meta_data(self::HS_META, in_array(strlen($digits), array(6, 8, 10), true) ? $digits : '');
        $product->update_meta_data(self::ORIGIN_META, preg_match('/^[A-Z]{2}$/', $origin) ? $origin : '');
        $product->update_meta_data(self::DESCRIPTION_META, mb_substr(sanitize_text_field(wp_unslash($_POST[self::DESCRIPTION_META])), 0, 105));
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}
