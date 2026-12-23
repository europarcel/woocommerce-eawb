<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lists for the hands of the people who pack and hand over the parcels, and the export of the shipments
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Sheets Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Sheets {

    const ACTION = 'europarcelcomwc_sheet';
    const MOST = 1000;

    /**
     * Address of a list; the screen adds what goes in it
     *
     * @since    2.0.0
     * @return   string
     */
    public static function url() {
        return add_query_arg(array('action' => self::ACTION, '_wpnonce' => wp_create_nonce(self::ACTION)), admin_url('admin-post.php'));
    }

    /**
     * Send the list that was asked for
     *
     * @since    2.0.0
     */
    public static function send() {
        if (!check_admin_referer(self::ACTION) || !EuroParcelComWC_Access::can_view()) {
            wp_die(esc_html__('Your account cannot open this list. Ask an administrator for access.', 'europarcel-com'), '', array('response' => 403));
        }
        $type = isset($_GET['type']) ? sanitize_key(wp_unslash($_GET['type'])) : '';
        nocache_headers();
        if ($type === 'csv') {
            self::csv(isset($_GET['group']) ? sanitize_key(wp_unslash($_GET['group'])) : '', isset($_GET['search']) ? sanitize_text_field(wp_unslash($_GET['search'])) : '');
            exit;
        }
        $ids = array_slice(array_filter(array_map('absint', explode(',', isset($_GET['ids']) ? sanitize_text_field(wp_unslash($_GET['ids'])) : ''))), 0, self::MOST);
        $couriers = self::by_courier(EuroParcelComWC_Shipments::find_many($ids));
        if (!$couriers) {
            wp_die(esc_html__('None of these parcels is in the shop any more.', 'europarcel-com'), '', array('response' => 404, 'back_link' => true));
        }
        if ($type === 'pick') {
            self::page(__('List of products', 'europarcel-com'), $couriers, array(__CLASS__, 'pick'));
        } else {
            self::page(__('Handover list', 'europarcel-com'), $couriers, array(__CLASS__, 'handover'));
        }
        exit;
    }

    /**
     * Parcels in the order in which their labels come out of the printer: by courier, then by eAWB order
     *
     * @since    2.0.0
     * @param    array    $shipments    Shipments
     * @return   array    List of name, shipments (each with its order)
     */
    private static function by_courier($shipments) {
        usort($shipments, function ($a, $b) {
            return $a['eawb_order_id'] <=> $b['eawb_order_id'];
        });
        $couriers = array();
        foreach ($shipments as $shipment) {
            if ($shipment['awb'] === '' || !EuroParcelComWC_Shipments::is_active($shipment)) {
                continue;
            }
            $order = wc_get_order($shipment['order_id']);
            $shipment['order'] = $order instanceof WC_Order ? $order : null;
            $couriers[$shipment['carrier_id']]['name'] = $shipment['carrier_name'];
            $couriers[$shipment['carrier_id']]['shipments'][] = $shipment;
        }
        return array_values($couriers);
    }

    /**
     * Draw a page made to be printed
     *
     * @since    2.0.0
     * @param    string      $title       Title
     * @param    array       $couriers    Answer of by_courier()
     * @param    callable    $body        Draws the parcels of a courier
     */
    private static function page($title, $couriers, $body) {
        $root = EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php';
        header('Content-Type: text/html; charset=' . get_option('blog_charset'));
        wp_register_style('europarcel-sheet', plugins_url('assets/css/europarcel-sheet.css', $root), array(), EUROPARCELCOM_WC_VERSION);
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php echo esc_attr(get_option('blog_charset')); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html($title . ' · ' . get_bloginfo('name')); ?></title>
        <?php wp_print_styles('europarcel-sheet'); ?>
</head>
<body>
<p class="bar"><button type="button" id="europarcel-print"><?php esc_html_e('Print', 'europarcel-com'); ?></button></p>
        <?php
        foreach ($couriers as $courier) {
            ?>
<section>
<header>
<div><h1><?php echo esc_html($title); ?></h1><p><?php echo esc_html(get_bloginfo('name') . ' · ' . wp_date('j F Y, H:i')); ?></p></div>
<div class="courier"><strong><?php echo esc_html($courier['name']); ?></strong><span><?php echo esc_html(sprintf(/* translators: %d: number of parcels */ _n('%d AWB', '%d AWBs', count($courier['shipments']), 'europarcel-com'), count($courier['shipments']))); ?></span></div>
</header>
            <?php call_user_func($body, $courier); ?>
</section>
            <?php
        }
        wp_print_inline_script_tag('document.getElementById("europarcel-print").addEventListener("click",function(){window.print();});');
        echo '</body></html>';
    }

    /**
     * What goes in each parcel
     *
     * @since    2.0.0
     * @param    array    $courier    name, shipments
     */
    private static function pick($courier) {
        static $packed = array();
        echo '<table><thead><tr><th class="box"></th><th>' . esc_html__('Order', 'europarcel-com') . '</th><th>' . esc_html__('Products', 'europarcel-com') . '</th><th>AWB</th></tr></thead><tbody>';
        foreach ($courier['shipments'] as $shipment) {
            $order = $shipment['order'];
            echo '<tr><td class="box"><i></i></td><td><strong>' . esc_html($order ? '#' . $order->get_order_number() : '') . '</strong><br>' . esc_html(self::customer($order)) . '</td><td><ul>';
            // An order with two AWBs has its products listed once: what goes in each parcel is known only by the person who packs
            $is_next = in_array($shipment['order_id'], $packed, true);
            $packed[] = $shipment['order_id'];
            echo $is_next ? '<li>' . esc_html__('One more parcel of this order, its products are listed at the other AWB.', 'europarcel-com') . '</li>' : '';
            foreach ($order && !$is_next ? $order->get_items() : array() as $item) {
                $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
                $quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item($item->get_id());
                if ($quantity < 1 || ($product && !$product->needs_shipping())) {
                    continue;
                }
                $details = implode(', ', array_filter(array($product && $product->get_sku() !== '' ? $product->get_sku() : '', self::choices($item))));
                echo '<li><b>' . esc_html((string) $quantity) . ' ×</b> ' . esc_html(wp_strip_all_tags($item->get_name())) . ($details !== '' ? ' <small>' . esc_html($details) . '</small>' : '') . '</li>';
            }
            $note = $order && !$is_next ? trim($order->get_customer_note()) : '';
            echo '</ul>' . ($note !== '' ? '<p class="note">' . esc_html($note) . '</p>' : '') . '</td><td class="awb">' . esc_html($shipment['awb']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * What the courier signs for
     *
     * @since    2.0.0
     * @param    array    $courier    name, shipments
     */
    private static function handover($courier) {
        echo '<table><thead><tr><th class="no">#</th><th>AWB</th><th>' . esc_html__('Order', 'europarcel-com') . '</th><th>' . esc_html__('Recipient', 'europarcel-com') . '</th><th class="sum">' . esc_html__('Cash on delivery', 'europarcel-com') . '</th></tr></thead><tbody>';
        foreach ($courier['shipments'] as $index => $shipment) {
            $order = $shipment['order'];
            $town = $order ? ($order->get_shipping_city() !== '' ? $order->get_shipping_city() : $order->get_billing_city()) : '';
            echo '<tr><td class="no">' . esc_html((string) ($index + 1)) . '</td><td class="awb">' . esc_html($shipment['awb']) . '</td><td>' . esc_html($order ? '#' . $order->get_order_number() : '') . '</td><td>' . esc_html(implode(', ', array_filter(array(self::customer($order), $shipment['to_locker'] && $shipment['locker'] !== '' ? $shipment['locker'] : $town)))) . '</td><td class="sum">' . esc_html($shipment['cod_amount'] > 0 ? EuroParcelComWC_Awb::ron($shipment['cod_amount']) : '–') . '</td></tr>';
        }
        echo '</tbody></table><div class="sign"><p>' . esc_html__('Handed over by', 'europarcel-com') . '<i></i></p><p>' . esc_html__('Received by the courier', 'europarcel-com') . '<i></i></p><p>' . esc_html__('Day and hour', 'europarcel-com') . '<i></i></p></div>';
    }

    /**
     * Name of the recipient
     *
     * @since    2.0.0
     * @param    WC_Order|null    $order    Order
     * @return   string
     */
    private static function customer($order) {
        if (!$order) {
            return '';
        }
        $name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
        return $name !== '' ? $name : trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    }

    /**
     * Size, colour and the rest of what the customer chose for a product
     *
     * @since    2.0.0
     * @param    WC_Order_Item    $item    Line of the order
     * @return   string
     */
    private static function choices($item) {
        $choices = array();
        foreach ($item->get_formatted_meta_data() as $meta) {
            $choices[] = html_entity_decode(wp_strip_all_tags($meta->display_key . ': ' . trim($meta->display_value)), ENT_QUOTES, 'UTF-8');
        }
        return implode(', ', $choices);
    }

    /**
     * Send the shipments as a table for Excel
     *
     * @since    2.0.0
     * @param    string    $group     Group of the shipments screen
     * @param    string    $search    Text of its search
     */
    private static function csv($group, $search) {
        $groups = EuroParcelComWC_Rest::groups();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="eawb-' . gmdate('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the answer itself, not a file.
        // Excel reads the diacritics only with this mark
        echo "\xEF\xBB\xBF";
        $can_ship = EuroParcelComWC_Access::can_ship();
        $head = array(__('Order', 'europarcel-com'), 'AWB', __('Courier', 'europarcel-com'), __('Status', 'europarcel-com'), __('Recipient', 'europarcel-com'), __('Made on', 'europarcel-com'), __('Last news', 'europarcel-com'), __('Cash on delivery (RON)', 'europarcel-com'));
        self::line($out, $can_ship ? array_merge($head, array(__('Delivery cost (RON)', 'europarcel-com'), __('Paid by the customer (RON)', 'europarcel-com'))) : $head);
        for ($page = 1; $page <= 100; $page++) {
            $found = EuroParcelComWC_Shipments::query(array('steps' => isset($groups[$group]) ? $groups[$group] : array(), 'search' => $search, 'order_ids' => $search !== '' ? EuroParcelComWC_Rest::orders_like($search) : array(), 'page' => $page, 'per_page' => 100));
            foreach ($found['items'] as $shipment) {
                $order = wc_get_order($shipment['order_id']);
                $order = $order instanceof WC_Order ? $order : null;
                $row = array($order ? $order->get_order_number() : $shipment['order_id'], self::awb($shipment['awb']), $shipment['carrier_name'], EuroParcelComWC_Status::label($shipment['step'], $shipment['status_id']), self::customer($order), get_date_from_gmt($shipment['created_at'], 'Y-m-d H:i'), $shipment['status_at'] ? get_date_from_gmt($shipment['status_at'], 'Y-m-d H:i') : '', self::number($shipment['cod_amount']));
                self::line($out, $can_ship ? array_merge($row, array(self::number($shipment['price']), self::number($shipment['buyer_paid']))) : $row);
            }
            if ($page * 100 >= $found['total']) {
                break;
            }
        }
    }

    /**
     * Write a line; a text that starts like a formula stays a text in Excel. Nothing escapes the quotes but another quote,
     * as Excel reads them.
     *
     * @since    2.0.0
     * @param    resource    $out     Where to write
     * @param    array       $cells   Values
     */
    private static function line($out, $cells) {
        fputcsv($out, array_map(function ($cell) {
            $cell = (string) $cell;
            return $cell !== '' && strpos('=+-@' . "\t\r", $cell[0]) !== false && !is_numeric($cell) && !preg_match('/^="\d+"$/', $cell) ? "'" . $cell : $cell;
        }, $cells), self::decimal_mark() === ',' ? ';' : ',', '"', '');
    }

    /**
     * Decimal mark of the language: where it is a comma, Excel splits the columns at the semicolon
     *
     * @since    2.0.0
     * @return   string
     */
    private static function decimal_mark() {
        global $wp_locale;
        return $wp_locale && $wp_locale->number_format['decimal_point'] === ',' ? ',' : '.';
    }

    /**
     * Amount as Excel adds it
     *
     * @since    2.0.0
     * @param    float|null    $amount    Amount
     * @return   string
     */
    private static function number($amount) {
        return $amount === null ? '' : number_format($amount, 2, self::decimal_mark(), '');
    }

    /**
     * AWB number that Excel does not round: it keeps only 11 digits of a number in sight
     *
     * @since    2.0.0
     * @param    string    $awb    AWB
     * @return   string
     */
    private static function awb($awb) {
        return ctype_digit($awb) ? '="' . $awb . '"' : $awb;
    }
}
