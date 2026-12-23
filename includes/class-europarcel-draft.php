<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The AWB an order needs, before it is made: recipient, parcels, cash on delivery and what is missing
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Draft Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Draft {

    const META = '_europarcelcomwc_draft';

    /**
     * The draft of an order, with what the shop owner changed by hand
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $changes    Changes on top of the saved ones
     * @return   array
     */
    public static function for_order($order, $changes = array()) {
        $draft = array(
            'address' => self::address($order),
            'delivery' => self::delivery($order),
            'handover' => self::default_handover(),
            'kind' => 'parcel',
            'parcels' => array(self::parcel($order)),
            'content' => self::content($order),
            'cod_amount' => self::cod_amount($order),
            'insurance_amount' => EuroParcelComWC_Settings::get('insurance') === 'order' ? EuroParcelComWC_Currency::to_ron(self::order_total($order), $order->get_currency()) : 0.0,
            'open_package' => (bool) EuroParcelComWC_Settings::get('open_package'),
            'sms_recipient' => (bool) EuroParcelComWC_Settings::get('sms_recipient'),
            'return_documents' => false,
            'articles' => self::articles($order),
        );
        $draft = self::apply(self::apply($draft, self::saved_changes($order)), $changes);
        // Not sold by any courier outside Romania, nor for a locker, where nobody opens the parcel in front of the customer
        if ($draft['address']['country_code'] !== 'RO' || $draft['delivery']['type'] === 'locker') {
            $draft['open_package'] = false;
            $draft['return_documents'] = false;
        }
        if ($draft['address']['country_code'] !== 'RO') {
            $draft['articles'] = $draft['articles'] ? $draft['articles'] : self::articles($order);
        }
        $draft['issues'] = self::issues($draft, $order);
        return $draft;
    }

    /**
     * Changes for the next parcel of an order: the customer pays once, so it starts without cash on delivery
     * when another parcel on its way already carries it
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $changes    Changes that are not saved
     * @return   array
     */
    public static function next_parcel($order, $changes) {
        $saved = self::saved_changes($order);
        if (isset($changes['cod_amount']) || isset($saved['cod_amount'])) {
            return $changes;
        }
        $gone = array(EuroParcelComWC_Status::CANCELLED, EuroParcelComWC_Status::CANCEL_ASKED, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::RETURNED, EuroParcelComWC_Status::LOST, EuroParcelComWC_Status::EXPIRED);
        foreach (EuroParcelComWC_Shipments::for_order($order->get_id()) as $shipment) {
            if ($shipment['cod_amount'] > 0 && !in_array($shipment['step'], $gone, true)) {
                $changes['cod_amount'] = 0;
                break;
            }
        }
        return $changes;
    }

    /**
     * Keep the changes of the shop owner until the AWB is made, over those kept before
     *
     * @since    2.0.0
     * @param    WC_Order    $order      Order
     * @param    array       $changes    Changes, cleaned here
     */
    public static function save_changes($order, $changes) {
        $before = self::saved_changes($order);
        $changes = self::clean($changes);
        if (isset($before['address'], $changes['address'])) {
            $address = $changes['address'];
            // The town chosen before does not stand after its county or name changed
            if ((isset($address['locality_name']) || isset($address['county_code'])) && !isset($address['locality_id'])) {
                $address['locality_id'] = 0;
            }
            $changes['address'] = array_merge($before['address'], $address);
        }
        $changes = array_merge($before, $changes);
        if ($changes) {
            $order->update_meta_data(self::META, array('for' => self::fingerprint($order), 'changes' => $changes));
        } else {
            $order->delete_meta_data(self::META);
        }
        $order->save_meta_data();
    }

    /**
     * After an AWB was made, only the corrected address and the way of delivery stay for the next one
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order, saved by the caller
     */
    public static function keep_address($order) {
        $kept = array_intersect_key(self::saved_changes($order), array('address' => 1, 'delivery' => 1));
        if ($kept) {
            $order->update_meta_data(self::META, array('for' => self::fingerprint($order), 'changes' => $kept));
        } else {
            $order->delete_meta_data(self::META);
        }
    }

    /**
     * The changes kept for an order, dropped once its address or products changed in the shop
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    public static function saved_changes($order) {
        $saved = $order->get_meta(self::META);
        return is_array($saved) && isset($saved['for'], $saved['changes']) && $saved['for'] === self::fingerprint($order) ? (array) $saved['changes'] : array();
    }

    /**
     * What the draft was made from
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   string
     */
    public static function fingerprint($order) {
        $items = array();
        foreach ($order->get_items() as $item) {
            $items[] = $item->get_product_id() . ':' . $item->get_variation_id() . ':' . ($item->get_quantity() + $order->get_qty_refunded_for_item($item->get_id()));
        }
        return md5((string) wp_json_encode(array($order->get_address('shipping'), $order->get_address('billing'), $items, $order->get_total(), $order->get_total_refunded(), $order->get_payment_method(), self::delivery($order))));
    }

    /**
     * Lay changes over a draft: address field by field, everything else whole
     *
     * @since    2.0.0
     * @param    array    $draft      Draft
     * @param    array    $changes    Changes
     * @return   array
     */
    private static function apply($draft, $changes) {
        $changes = self::clean($changes);
        if (isset($changes['address'])) {
            $address = $changes['address'];
            // Another town typed or picked by hand: the old id does not name it any more
            if ((isset($address['locality_name']) || isset($address['county_code'])) && !isset($address['locality_id'])) {
                $address['locality_id'] = 0;
            }
            $draft['address'] = array_merge($draft['address'], $address);
            unset($changes['address']);
        }
        return array_merge($draft, $changes);
    }

    /**
     * Clean changes that came from a form; unknown names are dropped
     *
     * @since    2.0.0
     * @param    array    $input    Raw changes
     * @return   array
     */
    public static function clean($input) {
        $input = is_array($input) ? $input : array();
        $clean = array();
        if (isset($input['address']) && is_array($input['address'])) {
            foreach (array('contact', 'company', 'phone', 'email', 'country_code', 'county_code', 'county_name', 'locality_name', 'postal_code', 'street_name', 'street_number', 'street_details', 'address_text') as $field) {
                if (isset($input['address'][$field]) && is_scalar($input['address'][$field])) {
                    $clean['address'][$field] = $field === 'email' ? sanitize_email($input['address'][$field]) : trim(sanitize_text_field($input['address'][$field]));
                }
            }
            if (isset($input['address']['locality_id'])) {
                $clean['address']['locality_id'] = absint($input['address']['locality_id']);
            }
        }
        if (isset($input['delivery']) && is_array($input['delivery'])) {
            $locker = isset($input['delivery']['locker']) && is_array($input['delivery']['locker']) ? $input['delivery']['locker'] : array();
            $clean['delivery'] = array('type' => isset($input['delivery']['type']) && $input['delivery']['type'] === 'locker' ? 'locker' : 'door', 'locker' => null);
            if ($clean['delivery']['type'] === 'locker' && !empty($locker['id'])) {
                $clean['delivery']['locker'] = self::clean_locker($locker);
            }
        }
        if (isset($input['handover']) && in_array($input['handover'], array('door', 'locker'), true)) {
            $clean['handover'] = $input['handover'];
        }
        if (isset($input['kind']) && in_array($input['kind'], array('parcel', 'envelope'), true)) {
            $clean['kind'] = $input['kind'];
        }
        if (isset($input['parcels']) && is_array($input['parcels'])) {
            foreach (array_slice(array_values($input['parcels']), 0, 20) as $parcel) {
                $size = array();
                foreach (array('weight', 'length', 'width', 'height') as $side) {
                    $value = (float) wc_format_decimal(isset($parcel[$side]) ? $parcel[$side] : 0);
                    // Left empty, it is the usual parcel: a parcel of nothing would get a price that is too low
                    $value = $value > 0 ? $value : (float) EuroParcelComWC_Settings::get('default_' . $side);
                    $size[$side] = $side === 'weight' ? max(0.1, round($value, 2)) : max(1, (int) ceil($value));
                }
                $clean['parcels'][] = $size;
            }
        }
        if (isset($input['content']) && is_scalar($input['content'])) {
            $clean['content'] = mb_substr(sanitize_text_field($input['content']), 0, 100);
        }
        foreach (array('cod_amount', 'insurance_amount') as $amount) {
            if (isset($input[$amount]) && is_scalar($input[$amount])) {
                $clean[$amount] = max(0, round((float) wc_format_decimal($input[$amount]), 2));
            }
        }
        foreach (array('open_package', 'sms_recipient', 'return_documents') as $flag) {
            if (isset($input[$flag])) {
                $clean[$flag] = rest_sanitize_boolean($input[$flag]);
            }
        }
        if (isset($input['articles']) && is_array($input['articles'])) {
            $clean['articles'] = array();
            foreach (array_slice(array_values($input['articles']), 0, 50) as $article) {
                $clean['articles'][] = array(
                    'product_id' => absint(isset($article['product_id']) ? $article['product_id'] : 0),
                    'description' => mb_substr(sanitize_text_field(isset($article['description']) ? $article['description'] : ''), 0, 105),
                    'quantity' => max(1, absint(isset($article['quantity']) ? $article['quantity'] : 1)),
                    'unit_value' => max(0, round((float) wc_format_decimal(isset($article['unit_value']) ? $article['unit_value'] : 0), 2)),
                    'currency' => strtoupper(substr(sanitize_key(isset($article['currency']) ? $article['currency'] : 'RON'), 0, 3)),
                    'hs_code' => preg_replace('/\D/', '', (string) (isset($article['hs_code']) ? $article['hs_code'] : '')),
                    'origin' => strtoupper(substr(sanitize_key(isset($article['origin']) ? $article['origin'] : ''), 0, 2)),
                );
            }
        }
        return $clean;
    }

    /**
     * Clean a locker picked on the map
     *
     * @since    2.0.0
     * @param    array    $locker    id, carrier_id, name, address
     * @return   array
     */
    private static function clean_locker($locker) {
        return array(
            'id' => absint($locker['id']),
            'carrier_id' => absint(isset($locker['carrier_id']) ? $locker['carrier_id'] : 0),
            'name' => sanitize_text_field(isset($locker['name']) ? $locker['name'] : ''),
            'address' => sanitize_text_field(isset($locker['address']) ? $locker['address'] : ''),
        );
    }

    /**
     * Recipient of the order: the shipping address, or the billing one when the buyer left it empty
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    private static function address($order) {
        $billing = $order->get_address('billing');
        $shipping = $order->get_address('shipping');
        $source = !empty($shipping['address_1']) || !empty($shipping['city']) ? $shipping : $billing;
        $source = array_map('strval', array_merge(array('first_name' => '', 'last_name' => '', 'company' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'postcode' => '', 'country' => ''), $source));
        $contact = trim($source['first_name'] . ' ' . $source['last_name']);
        if ($contact === '') {
            $contact = trim($billing['first_name'] . ' ' . $billing['last_name']);
        }
        $country = $source['country'] !== '' ? $source['country'] : WC()->countries->get_base_country();
        $phone = !empty($shipping['phone']) ? $shipping['phone'] : $billing['phone'];
        $address = array(
            'contact' => $contact !== '' ? $contact : $source['company'],
            'company' => $source['company'],
            'phone' => self::phone($phone, $country),
            'email' => $billing['email'],
            'country_code' => $country,
            'county_code' => $source['state'],
            'county_name' => self::county_name($country, $source['state']),
            'locality_id' => 0,
            'locality_name' => trim($source['city']),
            'postal_code' => trim($source['postcode']),
            'street_name' => '',
            'street_number' => '',
            'street_details' => '',
            'address_text' => '',
        );
        if ($country !== 'RO') {
            $address['address_text'] = trim($source['address_1'] . ' ' . $source['address_2']);
            return $address;
        }
        if (EuroParcelComWC_Address_Parser::is_bucharest($source['state'], $source['city'])) {
            $sector = EuroParcelComWC_Address_Parser::bucharest_sector($source['city'], $source['postcode']);
            $address['county_code'] = 'B';
            $address['county_name'] = self::county_name('RO', 'B');
            $address['locality_name'] = $sector ? 'Sector ' . $sector : '';
        }
        $street = EuroParcelComWC_Address_Parser::split($source['address_1'], $source['address_2']);
        // Couriers want at least 5 letters: "Olga" becomes "Strada Olga"
        if ($street['street_name'] !== '' && mb_strlen($street['street_name']) < 5) {
            $street['street_name'] = 'Strada ' . $street['street_name'];
        }
        return array_merge($address, $street);
    }

    /**
     * Phone number as couriers read it: 07xx for Romania, with the country code abroad
     *
     * @since    2.0.0
     * @param    string    $phone      Phone from the order
     * @param    string    $country    Country code
     * @return   string
     */
    private static function phone($phone, $country) {
        $phone = preg_replace('/[^\d+]/', '', (string) $phone);
        if ($country === 'RO') {
            $phone = preg_replace('/^(?:\+40|0040|40(?=7\d{8}$))0?/', '0', $phone);
        } elseif ($phone !== '' && $phone[0] === '0' && substr($phone, 0, 2) !== '00') {
            $code = WC()->countries->get_country_calling_code($country);
            $phone = (is_array($code) ? $code[0] : (string) $code) . substr($phone, 1);
        }
        return $phone;
    }

    /**
     * County name for the screens
     *
     * @since    2.0.0
     * @param    string    $country    Country code
     * @param    string    $state      County code
     * @return   string
     */
    private static function county_name($country, $state) {
        $states = WC()->countries->get_states($country);
        return is_array($states) && isset($states[$state]) ? html_entity_decode($states[$state], ENT_QUOTES, 'UTF-8') : (string) $state;
    }

    /**
     * What the buyer chose at checkout: delivery to the address or to a locker
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array    type, locker
     */
    private static function delivery($order) {
        foreach ($order->get_items('shipping') as $item) {
            $locker_id = absint($item->get_meta('fixed_location_id'));
            if (strpos((string) $item->get_method_id(), 'europarcel') !== 0 || ((int) $item->get_meta('service_id') !== 2 && !$locker_id)) {
                continue;
            }
            return array('type' => 'locker', 'locker' => $locker_id ? array(
                'id' => $locker_id,
                'carrier_id' => absint($item->get_meta('carrier_id')),
                'name' => (string) $item->get_meta('_europarcel_locker_name'),
                'address' => implode(', ', array_filter(array((string) $item->get_meta('_europarcel_locker_address'), (string) $item->get_meta('_europarcel_locker_locality'), (string) $item->get_meta('_europarcel_locker_county')), 'strlen')),
            ) : null);
        }
        return array('type' => 'door', 'locker' => null);
    }

    /**
     * How the shop gives parcels to the courier when nothing else is chosen
     *
     * @since    2.0.0
     * @return   string    door or locker
     */
    private static function default_handover() {
        return EuroParcelComWC_Settings::get('handover') === 'locker' && EuroParcelComWC_Settings::get('dropoff_lockers') ? 'locker' : 'door';
    }

    /**
     * One parcel with the weight and size of the products of the order
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array    weight (kg), length, width, height (cm), estimated
     */
    private static function parcel($order) {
        $weight = 0.0;
        $volume = 0.0;
        $sides = array(0.0, 0.0, 0.0);
        $unknown_weight = false;
        $unknown_size = false;
        foreach (self::shippable_items($order) as $line) {
            $product = $line['product'];
            $product_weight = $product ? (float) $product->get_weight() : 0.0;
            if ($product_weight > 0) {
                $weight += (float) wc_get_weight($product_weight, 'kg') * $line['quantity'];
            } else {
                $unknown_weight = true;
            }
            $size = $product ? array((float) $product->get_length(), (float) $product->get_width(), (float) $product->get_height()) : array(0.0);
            if (min($size) <= 0) {
                $unknown_size = true;
                continue;
            }
            foreach ($size as $i => $side) {
                $size[$i] = (float) wc_get_dimension($side, 'cm');
            }
            rsort($size);
            $volume += $size[0] * $size[1] * $size[2] * $line['quantity'];
            foreach ($size as $i => $side) {
                $sides[$i] = max($sides[$i], $side);
            }
        }
        if ($unknown_weight && $weight <= 0) {
            $weight = (float) EuroParcelComWC_Settings::get('default_weight');
        }
        if ($unknown_size || $volume <= 0) {
            $sides = array(EuroParcelComWC_Settings::get('default_length'), EuroParcelComWC_Settings::get('default_width'), EuroParcelComWC_Settings::get('default_height'));
        } else {
            // The box holds the largest product; its height grows with the volume, with 15% left for packing
            $sides[2] = max($sides[2], $volume * 1.15 / ($sides[0] * $sides[1]));
        }
        /**
         * Filters the parcel made from the products of an order.
         *
         * @since 2.0.0
         * @param array    $parcel weight in kg; length, width and height in cm.
         * @param WC_Order $order  Order.
         */
        return (array) apply_filters('europarcelcomwc_parcel', array(
            'weight' => max(0.1, round($weight, 2)),
            'length' => (int) ceil($sides[0]),
            'width' => (int) ceil($sides[1]),
            'height' => (int) ceil($sides[2]),
            'weight_is_guess' => $unknown_weight,
            'size_is_guess' => $unknown_size,
        ), $order);
    }

    /**
     * Products of the order that travel, without the refunded ones
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array    List of item, product, quantity
     */
    private static function shippable_items($order) {
        $lines = array();
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item($item->get_id());
            if ($quantity > 0 && (!$product || $product->needs_shipping())) {
                $lines[] = array('item' => $item, 'product' => $product ? $product : null, 'quantity' => $quantity);
            }
        }
        return $lines;
    }

    /**
     * Whether the order has anything to send
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   bool
     */
    public static function needs_shipping($order) {
        foreach ($order->get_items('shipping') as $item) {
            if (in_array($item->get_method_id(), array('local_pickup', 'pickup_location'), true)) {
                return false;
            }
        }
        return (bool) self::shippable_items($order);
    }

    /**
     * What the courier label says is in the parcel
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   string
     */
    private static function content($order) {
        $mode = EuroParcelComWC_Settings::get('content_mode');
        $text = (string) EuroParcelComWC_Settings::get('content_text');
        if ($mode !== 'text' || $text === '') {
            $names = array();
            foreach (self::shippable_items($order) as $line) {
                if ($mode === 'categories' && $line['product']) {
                    $product_id = $line['product']->get_parent_id() ? $line['product']->get_parent_id() : $line['product']->get_id();
                    $names = array_merge($names, wp_get_post_terms($product_id, 'product_cat', array('fields' => 'names')));
                } else {
                    $names[] = ($line['quantity'] > 1 ? $line['quantity'] . ' x ' : '') . $line['item']->get_name();
                }
            }
            $text = implode(', ', array_unique($names));
        }
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        return mb_strlen($text) > 100 ? mb_substr($text, 0, 97) . '...' : $text;
    }

    /**
     * What is left of the order total after refunds
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   float
     */
    private static function order_total($order) {
        return max(0, (float) $order->get_total() - (float) $order->get_total_refunded());
    }

    /**
     * What is left of the order total, in RON
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   float|null    Null when the order is in a currency without a known rate
     */
    public static function total_ron($order) {
        return EuroParcelComWC_Currency::to_ron(self::order_total($order), $order->get_currency());
    }

    /**
     * What the customer paid for the delivery, in RON
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   float|null    Null when the order is in a currency without a known rate
     */
    public static function shipping_ron($order) {
        $paid = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        foreach ($order->get_refunds() as $refund) {
            // The amounts of a refund are negative
            $paid += (float) $refund->get_shipping_total() + (float) $refund->get_shipping_tax();
        }
        return EuroParcelComWC_Currency::to_ron(max(0, $paid), $order->get_currency());
    }

    /**
     * Whether the buyer pays at delivery
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   bool
     */
    public static function is_cod($order) {
        return in_array($order->get_payment_method(), (array) EuroParcelComWC_Settings::get('cod_gateways'), true);
    }

    /**
     * Cash on delivery in RON
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   float|null    Null when the order is in a currency without a known rate
     */
    private static function cod_amount($order) {
        return self::is_cod($order) ? EuroParcelComWC_Currency::to_ron(self::order_total($order), $order->get_currency()) : 0.0;
    }

    /**
     * Lines of the customs declaration
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    private static function articles($order) {
        $articles = array();
        foreach (self::shippable_items($order) as $line) {
            $customs = EuroParcelComWC_Product_Customs::for_product($line['product']);
            $articles[] = array(
                'product_id' => $line['product'] ? $line['product']->get_id() : 0,
                'description' => mb_substr($customs['description'] !== '' ? $customs['description'] : wp_strip_all_tags($line['item']->get_name()), 0, 105),
                'quantity' => $line['quantity'],
                'unit_value' => round((float) $line['item']->get_total() / max(1, (int) $line['item']->get_quantity()), 2),
                'currency' => $order->get_currency(),
                'hs_code' => $customs['hs_code'],
                'origin' => $customs['origin'],
            );
        }
        return $articles;
    }

    /**
     * What must be fixed before the AWB can be made (error), or is good to know (warning)
     *
     * @since    2.0.0
     * @param    array       $draft    Draft
     * @param    WC_Order    $order    Order
     * @return   array    List of code, field, level, message
     */
    private static function issues($draft, $order) {
        $issues = array();
        $add = function ($code, $field, $level, $message) use (&$issues) {
            $issues[] = array('code' => $code, 'field' => $field, 'level' => $level, 'message' => $message);
        };
        $address = $draft['address'];
        $domestic = $address['country_code'] === 'RO';

        if (mb_strlen($address['contact']) < 5) {
            $add('contact', 'contact', 'error', __('The recipient needs a full name (at least 5 letters).', 'europarcel-com'));
        }
        if (strlen(preg_replace('/\D/', '', $address['phone'])) < 7) {
            $add('phone', 'phone', 'error', $address['phone'] === '' ? __('The recipient phone is missing.', 'europarcel-com') : __('The recipient phone is not complete.', 'europarcel-com'));
        } elseif ($domestic && $draft['delivery']['type'] === 'locker' && !preg_match('/^07\d{8}$/', $address['phone'])) {
            $add('phone_mobile', 'phone', 'error', __('The locker code comes by SMS, so the phone must be a mobile number (07...).', 'europarcel-com'));
        }
        if ($address['email'] === '') {
            $add('email', 'email', 'warning', __('The order has no e-mail. The AWB uses the e-mail of the shop.', 'europarcel-com'));
        }
        if ($domestic) {
            if ($address['locality_name'] === '' && !$address['locality_id']) {
                if ($address['county_code'] === 'B') {
                    $add('sector', 'locality_name', 'error', __('Choose the Bucharest sector.', 'europarcel-com'));
                } else {
                    $add('locality', 'locality_name', 'error', __('The town is missing.', 'europarcel-com'));
                }
            }
            if ($address['county_code'] === '') {
                $add('county', 'county_code', 'error', __('The county is missing.', 'europarcel-com'));
            }
            if (mb_strlen($address['street_name']) < 5) {
                $add('street', 'street_name', 'error', __('The street is missing.', 'europarcel-com'));
            } elseif ($address['street_number'] === '' && $draft['delivery']['type'] === 'door') {
                $add('street_number', 'street_number', 'warning', __('No street number found in the address.', 'europarcel-com'));
            }
        } else {
            if (mb_strlen($address['address_text']) < 5) {
                $add('street', 'address_text', 'error', __('The street is missing.', 'europarcel-com'));
            } elseif (mb_strlen($address['address_text']) > 100) {
                $add('street_long', 'address_text', 'error', __('The address is too long (100 characters at most).', 'europarcel-com'));
            }
            if ($address['locality_name'] === '') {
                $add('locality', 'locality_name', 'error', __('The town is missing.', 'europarcel-com'));
            }
        }
        if ($draft['delivery']['type'] === 'locker' && empty($draft['delivery']['locker']['id'])) {
            $add('locker', 'locker', 'error', __('Choose the locker where the parcel goes.', 'europarcel-com'));
        }
        if ($draft['cod_amount'] === null) {
            /* translators: %s: currency code */
            $add('cod_rate', 'cod_amount', 'error', sprintf(__('Cash on delivery is paid in RON: write the amount, or set the %s rate in settings.', 'europarcel-com'), $order->get_currency()));
        } elseif (!$domestic && $draft['cod_amount'] > 0) {
            $add('cod_abroad', 'cod_amount', 'error', __('Couriers do not collect cash on delivery outside Romania. Agree another payment with the customer, then set the amount to 0.', 'europarcel-com'));
        }
        if ($draft['insurance_amount'] === null) {
            /* translators: %s: currency code */
            $add('insurance_rate', 'insurance_amount', 'error', sprintf(__('The insurance is in RON: write the amount, or set the %s rate in settings.', 'europarcel-com'), $order->get_currency()));
        }
        if (mb_strlen($draft['content']) < 3) {
            $add('content', 'content', 'error', __('Say in a few words what is in the parcel.', 'europarcel-com'));
        }
        if (!empty($draft['parcels'][0]['weight_is_guess'])) {
            $add('weight', 'parcels', 'warning', __('Some products have no weight in WooCommerce. Check the weight of the parcel.', 'europarcel-com'));
        }
        return $issues;
    }

    /**
     * Whether something must be fixed before the AWB can be made
     *
     * @since    2.0.0
     * @param    array    $draft    Draft
     * @return   array    The errors
     */
    public static function errors($draft) {
        return array_values(array_filter($draft['issues'], function ($issue) {
            return $issue['level'] === 'error';
        }));
    }

    /**
     * The draft as the eAWB API wants it
     *
     * @since    2.0.0
     * @param    array       $draft         Draft
     * @param    WC_Order    $order         Order
     * @param    int         $carrier_id    Courier, 0 for all when asking prices
     * @param    int         $service_id    Service, 0 for all when asking prices
     * @return   array
     */
    public static function payload($draft, $order, $carrier_id = 0, $service_id = 0) {
        $address = $draft['address'];
        $domestic = $address['country_code'] === 'RO';
        $to = array(
            'contact' => mb_substr($address['contact'], 0, 100),
            'phone' => $address['phone'],
            'email' => $address['email'] !== '' ? $address['email'] : get_option('woocommerce_email_from_address', get_option('admin_email')),
            'country_code' => $address['country_code'],
        );
        if (mb_strlen($address['company']) >= 5) {
            $to['company'] = mb_substr($address['company'], 0, 64);
        }
        if ($domestic) {
            // The town goes by name, not by postal code: buyers get the code wrong more often
            if ($address['locality_id']) {
                $to['locality_id'] = $address['locality_id'];
            } else {
                $to['locality_name'] = $address['locality_name'];
                $to['county_name'] = $address['county_code'];
            }
            $to['street_name'] = mb_substr($address['street_name'], 0, 100);
            $to['street_number'] = mb_substr($address['street_number'] !== '' ? $address['street_number'] : EuroParcelComWC_Address_Parser::NO_NUMBER, 0, 25);
            $to['street_details'] = mb_substr($address['street_details'], 0, 60);
        } else {
            $to['locality_name'] = $address['locality_name'];
            $to['postal_code'] = $address['postal_code'];
            $to['address_text'] = $address['address_text'];
            if ($address['county_name'] !== '') {
                $to['county_name'] = $address['county_name'];
            }
        }

        $address_ids = array_map(function ($type) {
            $address_id = EuroParcelComWC_Account::address_id($type);
            return is_wp_error($address_id) ? 0 : $address_id;
        }, array('from' => 'shipping', 'billing' => 'billing'));
        $from = array('address_id' => $address_ids['from']);
        if (in_array($service_id, array(3, 4), true)) {
            $dropoffs = EuroParcelComWC_Settings::get('dropoff_lockers');
            $from['fixed_location_id'] = isset($dropoffs[$carrier_id]['id']) ? $dropoffs[$carrier_id]['id'] : 0;
        }
        if (in_array($service_id, array(2, 4), true)) {
            $to['fixed_location_id'] = isset($draft['delivery']['locker']['id']) ? $draft['delivery']['locker']['id'] : 0;
        }

        $parcels = array();
        $total_weight = 0.0;
        foreach ($draft['parcels'] as $i => $parcel) {
            $parcels[] = array('sequence_no' => $i + 1, 'size' => array('weight' => $parcel['weight'], 'width' => $parcel['width'], 'height' => $parcel['height'], 'length' => $parcel['length']));
            $total_weight += $parcel['weight'];
        }
        $envelope = $draft['kind'] === 'envelope';
        $content = array('envelopes_count' => $envelope ? 1 : 0, 'pallets_count' => 0, 'parcels_count' => $envelope ? 0 : count($parcels), 'total_weight' => $envelope ? 0.5 : round($total_weight, 2));
        if (!$envelope) {
            $content['parcels'] = $parcels;
        }

        $extra = array(
            'parcel_content' => $draft['content'] !== '' ? $draft['content'] : __('Products', 'europarcel-com'),
            /* translators: %s: order number */
            'internal_identifier' => mb_substr(sprintf(__('Order %s', 'europarcel-com'), $order->get_order_number()), 0, 100),
        );
        if ($draft['open_package']) {
            $extra['open_package'] = true;
        }
        if ($draft['sms_recipient']) {
            $extra['sms_recipient'] = true;
        }
        if ($draft['return_documents']) {
            $extra['return_of_documents'] = true;
        }
        if ($draft['cod_amount'] > 0) {
            $extra['bank_repayment_amount'] = $draft['cod_amount'];
            $extra['bank_repayment_currency'] = 'RON';
        }
        if ($draft['insurance_amount'] > 0) {
            $extra['insurance_amount'] = $draft['insurance_amount'];
            $extra['insurance_amount_currency'] = 'RON';
        }
        if (!$domestic) {
            $articles = self::payload_articles($draft['articles']);
            if ($articles) {
                $content['articles'] = $articles;
                $content['invoice_number'] = mb_substr($order->get_order_number(), 0, 35);
                $content['invoice_date'] = $order->get_date_created() ? $order->get_date_created()->date('Y-m-d') : current_time('Y-m-d');
                $extra['incoterm'] = 'DAP';
                $extra['customs_declaration'] = array_filter(array(
                    'reason' => 'sale',
                    'exporter_eori' => EuroParcelComWC_Settings::get('eori'),
                    'exporter_tax_id' => EuroParcelComWC_Settings::get('vat_number'),
                    'use_saved_signature' => true,
                ));
            }
        }

        /**
         * Filters what is sent to eAWB for a price or for an AWB.
         *
         * @since 2.0.0
         * @param array    $payload Request body, see https://www.eawb.ro/docs/api.
         * @param WC_Order $order   Order.
         * @param array    $draft   Draft the body was made from.
         */
        return (array) apply_filters('europarcelcomwc_payload', array(
            'carrier_id' => (int) $carrier_id,
            'service_id' => (int) $service_id,
            'billing_to' => array('billing_address_id' => $address_ids['billing']),
            'address_from' => $from,
            'address_to' => $to,
            'content' => $content,
            'extra' => $extra,
        ), $order, $draft);
    }

    /**
     * Customs lines for the API, or none while one of them is incomplete
     *
     * @since    2.0.0
     * @param    array    $articles    Lines of the draft
     * @return   array
     */
    private static function payload_articles($articles) {
        $lines = array();
        foreach ($articles as $article) {
            if (!self::is_article_complete($article)) {
                return array();
            }
            $lines[] = array(
                'quantity' => $article['quantity'],
                'description' => $article['description'],
                'country_of_origin' => $article['origin'],
                'tariff' => $article['hs_code'],
                'price_per_piece_amount' => $article['unit_value'],
                'price_per_piece_amount_currency' => $article['currency'],
            );
        }
        return $lines;
    }

    /**
     * Whether a customs line can be declared
     *
     * @since    2.0.0
     * @param    array    $article    Line of the draft
     * @return   bool
     */
    public static function is_article_complete($article) {
        return mb_strlen($article['description']) >= 5 && in_array(strlen($article['hs_code']), array(6, 8, 10), true) && preg_match('/^[A-Z]{2}$/', $article['origin']) && $article['unit_value'] > 0;
    }
}
