<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Orders and shipments in the shape the eAWB screens read
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Views Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Views {

    /**
     * An order with its draft, offers and shipments
     *
     * @since    2.0.0
     * @param    WC_Order    $order          Order
     * @param    array       $changes        Changes of the draft that are not saved
     * @param    bool        $with_quotes    Ask for prices too
     * @return   array
     */
    public static function order($order, $changes = array(), $with_quotes = true) {
        $shipments = EuroParcelComWC_Shipments::for_order($order->get_id());
        $draft = EuroParcelComWC_Draft::for_order($order, EuroParcelComWC_Draft::next_parcel($order, $changes));
        $attempt = EuroParcelComWC_Awb::attempt($order);
        $view = array(
            'order' => self::order_head($order) + array('came_back' => $with_quotes ? self::came_back($order) : ''),
            'draft' => $draft,
            'shipments' => array_map(function ($shipment) use ($order) {
                return self::shipment($shipment, $order);
            }, $shipments),
            'checking' => (bool) $attempt,
            'queue' => EuroParcelComWC_Queue::state($order),
            'quotes' => null,
            'quotes_error' => null,
        );
        if ($with_quotes && !$attempt) {
            // Without a town there is nothing to price; the other missing things do not change the price
            $blocking = array_intersect(wp_list_pluck(EuroParcelComWC_Draft::errors($draft), 'code'), array('sector', 'locality', 'county', 'street', 'street_long', 'contact', 'phone', 'cod_rate', 'cod_abroad', 'insurance_rate'));
            if (!$blocking) {
                $quotes = EuroParcelComWC_Quotes::for_draft($draft, $order);
                if (is_wp_error($quotes)) {
                    $view['quotes_error'] = self::error($quotes);
                } else {
                    $view['quotes'] = $quotes;
                }
            }
        }
        return $view;
    }

    /**
     * What identifies an order on the screen
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   array
     */
    private static function order_head($order) {
        $address = $order->get_address('shipping');
        if (empty($address['address_1']) && empty($address['city'])) {
            $address = $order->get_address('billing');
        }
        $items = array();
        foreach ($order->get_items() as $item) {
            $items[] = array('name' => html_entity_decode(wp_strip_all_tags($item->get_name()), ENT_QUOTES, 'UTF-8'), 'quantity' => $item->get_quantity());
        }
        $created = $order->get_date_created();
        return array(
            'id' => $order->get_id(),
            'number' => $order->get_order_number(),
            'url' => $order->get_edit_order_url(),
            'status' => $order->get_status(),
            'status_label' => wc_get_order_status_name($order->get_status()),
            'date' => $created ? $created->date_i18n('j M, H:i') : '',
            'total' => html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8'),
            'currency' => $order->get_currency(),
            'payment' => $order->get_payment_method_title(),
            'is_cod' => EuroParcelComWC_Draft::is_cod($order),
            'total_ron' => EuroParcelComWC_Draft::total_ron($order),
            // What the customer paid for the delivery, next to what it costs
            'shipping_ron' => EuroParcelComWC_Draft::shipping_ron($order),
            // Nothing is sent for it: cancelled, refunded or not paid at all
            'closed' => $order->has_status(EuroParcelComWC_Awb::CLOSED),
            // From before AWBs were made here, so it may already be on its way
            'is_old' => $created && $created->getTimestamp() < (int) get_option(EuroParcelComWC_Settings::SINCE_OPTION, 0),
            'unpaid' => $order->has_status(array('pending', 'on-hold')) && !$order->get_date_paid() && !EuroParcelComWC_Draft::is_cod($order),
            'items' => $items,
            'needs_shipping' => EuroParcelComWC_Draft::needs_shipping($order),
            // As the customer wrote it, next to the fields that have to be fixed
            'written' => implode(', ', array_filter(array_map('trim', array($address['address_1'], $address['address_2'], $address['city'], $address['state'], $address['postcode'])), 'strlen')),
        );
    }

    /**
     * When a parcel of the same customer came back to the shop, found by phone or e-mail among the last returned ones
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   string    Month and year, empty when none did
     */
    private static function came_back($order) {
        $phone = substr((string) preg_replace('/\D/', '', $order->get_billing_phone()), -9);
        $email = strtolower($order->get_billing_email());
        if (strlen($phone) < 9 && $email === '') {
            return '';
        }
        $returned = array_filter(EuroParcelComWC_Shipments::where(array('step = %s' => EuroParcelComWC_Status::RETURNED), 200), function ($shipment) use ($order) {
            return $shipment['order_id'] !== $order->get_id();
        });
        if (!$returned) {
            return '';
        }
        $orders = array();
        foreach (wc_get_orders(array('limit' => 200, 'type' => 'shop_order', 'post__in' => array_values(array_unique(wp_list_pluck($returned, 'order_id'))), 'status' => array_keys(wc_get_order_statuses()))) as $other) {
            $orders[$other->get_id()] = $other;
        }
        foreach ($returned as $shipment) {
            $other = isset($orders[$shipment['order_id']]) ? $orders[$shipment['order_id']] : null;
            if ($other && ((strlen($phone) === 9 && substr((string) preg_replace('/\D/', '', $other->get_billing_phone()), -9) === $phone) || ($email !== '' && strtolower($other->get_billing_email()) === $email))) {
                return wp_date('F Y', (int) strtotime(($shipment['status_at'] ? $shipment['status_at'] : $shipment['created_at']) . ' UTC'));
            }
        }
        return '';
    }

    /**
     * Name of the person who made an AWB
     *
     * @since    2.0.0
     * @param    int    $user_id    User id, 0 when it was made by itself
     * @return   string
     */
    private static function person($user_id) {
        $user = $user_id ? get_userdata($user_id) : false;
        return $user ? $user->display_name : '';
    }

    /**
     * A shipment with texts and what can be done with it
     *
     * @since    2.0.0
     * @param    array            $shipment    Shipment
     * @param    WC_Order|null    $order       Its order
     * @return   array
     */
    public static function shipment($shipment, $order) {
        $carriers = \EuroparcelComWCShipping\EuroParcelComWC_Constants::get_carriers();
        $history = array();
        foreach ($shipment['history'] as $event) {
            $history[] = array('at' => self::moment($event['at']), 'text' => $event['text'], 'place' => $event['place'], 'step' => $event['step']);
        }
        $can_print = EuroParcelComWC_Awb::is_printable($shipment);
        // The prices are for those who can spend the money of the wallet
        $can_ship = EuroParcelComWC_Access::can_ship();
        $address = $order ? array_filter($order->get_address('shipping'), 'strlen') + $order->get_address('billing') : array();
        return array(
            'id' => $shipment['id'],
            'awb' => $shipment['awb'],
            'eawb_order_id' => $shipment['eawb_order_id'],
            'source' => $shipment['source'],
            'carrier_id' => $shipment['carrier_id'],
            'carrier_name' => $shipment['carrier_name'],
            'carrier_logo' => isset($carriers[$shipment['carrier_id']]) ? $carriers[$shipment['carrier_id']]['logo'] : '',
            'service_id' => $shipment['service_id'],
            'handover' => $shipment['service_id'] >= 3 ? 'locker' : 'door',
            'to_locker' => $shipment['to_locker'],
            'locker' => $shipment['locker'] === '' ? '' : implode(', ', array_filter(EuroParcelComWC_Parcel::locker_parts($shipment['locker'], $shipment['carrier_id']), 'strlen')),
            'price' => $can_ship ? $shipment['price'] : null,
            'buyer_paid' => $can_ship ? $shipment['buyer_paid'] : null,
            'made_by' => $shipment['source'] === 'shop' ? self::person($shipment['created_by']) : '',
            'cod_amount' => $shipment['cod_amount'],
            'cod_state' => $shipment['cod_state'],
            'step' => $shipment['step'],
            'label' => EuroParcelComWC_Status::label($shipment['step'], $shipment['status_id']),
            'status_text' => $shipment['status_text'],
            'status_at' => $shipment['status_at'] ? self::moment($shipment['status_at']) : '',
            'track_url' => $shipment['track_url'] !== '' ? $shipment['track_url'] : ($shipment['awb'] !== '' ? EuroParcelComWC_Tracking::url($shipment['awb']) : ''),
            // The page of the shop when the customer has one, else the one of eAWB
            'customer_url' => $order && $shipment['awb'] !== '' && EuroParcelComWC_Tracking_Page::is_ready() ? EuroParcelComWC_Tracking_Page::url($order, $shipment['awb']) : '',
            'pickup_date' => self::day($shipment['pickup_date']),
            'delivery_date' => self::day($shipment['delivery_date']),
            'created_at' => self::moment($shipment['created_at']),
            'printed_at' => $shipment['printed_at'] ? self::moment($shipment['printed_at']) : '',
            'history' => $history,
            'can_print' => $can_print,
            'can_email' => $shipment['awb'] !== '' && !$shipment['is_final'] && !in_array($shipment['step'], array(EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::CANCEL_ASKED), true),
            // Refused or sent back: there is nothing left to arrange with the customer about this parcel
            'comes_back' => EuroParcelComWC_Desk::comes_back($shipment),
            'can_retry' => $shipment['step'] === EuroParcelComWC_Status::PENDING,
            'can_cancel' => EuroParcelComWC_Awb::is_cancellable($shipment),
            'label_url' => $can_print ? self::label_url(array($shipment['id'])) : '',
            'next' => self::next_steps($shipment),
            // The order was edited after the AWB: address, products, total or payment
            'order_changed' => $order && $shipment['order_hash'] !== '' && !$shipment['is_final'] && $shipment['order_hash'] !== EuroParcelComWC_Draft::fingerprint($order),
            'order' => $order ? array(
                'id' => $order->get_id(),
                'number' => $order->get_order_number(),
                'url' => $order->get_edit_order_url(),
                'email' => $order->get_billing_email(),
                'phone' => isset($address['phone']) ? $address['phone'] : '',
                'first_name' => isset($address['first_name']) ? $address['first_name'] : '',
                'town' => isset($address['city']) ? $address['city'] : '',
                'date' => $order->get_date_created() ? $order->get_date_created()->date_i18n('j M') : '',
                'customer' => trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()) !== '' ? trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()) : trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            ) : null,
        );
    }

    /**
     * Link that opens the labels as one PDF
     *
     * @since    2.0.0
     * @param    array    $shipment_ids    Shipment ids
     * @return   string
     */
    public static function label_url($shipment_ids) {
        return add_query_arg(array(
            'action' => 'europarcelcomwc_labels',
            'ids' => implode(',', array_map('absint', $shipment_ids)),
            '_wpnonce' => wp_create_nonce('europarcelcomwc_labels'),
        ), admin_url('admin-post.php'));
    }

    /**
     * What the owner does now: with a new AWB, by courier and by the way the parcel leaves the shop, or when something went wrong
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array    Sentences, in order
     */
    private static function next_steps($shipment) {
        switch ($shipment['step']) {
            case EuroParcelComWC_Status::STOPPED:
                if (!EuroParcelComWC_Awb::is_cancellable($shipment)) {
                    return array(__('It can no longer be cancelled from here. Write to eAWB with this AWB number to get the money back.', 'europarcel-com'));
                }
                return array(EuroParcelComWC_Access::can_ship()
                    ? __('Cancel it here too, so the money comes back to the eAWB wallet. Then you can make another AWB.', 'europarcel-com')
                    : __('Ask a colleague who can make AWBs to cancel it here too, so the money comes back to the eAWB wallet.', 'europarcel-com'));
            case EuroParcelComWC_Status::PROBLEM:
                return array(__('Talk to the customer: the courier could not deliver.', 'europarcel-com'), __('If the address or the phone must be changed, write to eAWB with this AWB number.', 'europarcel-com'));
            case EuroParcelComWC_Status::RETURNED:
                return array(__('The parcel comes back to you. Check it when it arrives.', 'europarcel-com'), __('Agree with the customer: send it again with a new AWB, or refund the order.', 'europarcel-com'));
            case EuroParcelComWC_Status::LOST:
                return array(__('Write to eAWB with this AWB number to ask for compensation.', 'europarcel-com'), __('Agree with the customer: send another parcel, or refund the order.', 'europarcel-com'));
            case EuroParcelComWC_Status::EXPIRED:
                return array(__('Ask the customer if the parcel arrived. If not, write to eAWB with this AWB number.', 'europarcel-com'));
        }
        if ($shipment['step'] !== EuroParcelComWC_Status::CREATED || $shipment['source'] !== 'shop') {
            return array();
        }
        $steps = array();
        $dropoffs = (array) EuroParcelComWC_Settings::get('dropoff_lockers');
        $dropoff = isset($dropoffs[$shipment['carrier_id']]['name']) ? $dropoffs[$shipment['carrier_id']]['name'] : '';
        if ($shipment['service_id'] < 3) {
            $steps[] = $shipment['needs_print'] ? __('Print the label and stick it on the parcel.', 'europarcel-com') : __('Print the label if you can. This courier also takes the parcel without it.', 'europarcel-com');
            $day = self::day($shipment['pickup_date']);
            $steps[] = $day !== ''
                ? sprintf(
                    /* translators: 1: courier name, 2: day */
                    __('%1$s comes to your address, estimated %2$s. You do not have to call.', 'europarcel-com'),
                    $shipment['carrier_name'], $day
                )
                : sprintf(
                    /* translators: %s: courier name */
                    __('%s comes to your address. You do not have to call.', 'europarcel-com'),
                    $shipment['carrier_name']
                );
            return $steps;
        }
        // Each locker network opens in its own way
        if ($shipment['carrier_id'] !== 3 || $shipment['needs_print']) {
            $steps[] = __('Print the label and stick it on the parcel.', 'europarcel-com');
        }
        switch ($shipment['carrier_id']) {
            case 6:
                $steps[] = __('Go to any easybox and scan the code on the label. You do not get a PIN.', 'europarcel-com');
                break;
            case 3:
                $steps[] = __('FAN Courier sends you a code by SMS and e-mail.', 'europarcel-com');
                $steps[] = __('Go to any FANbox, type the code and put the parcel in.', 'europarcel-com');
                break;
            case 2:
                $steps[] = $dropoff !== ''
                    ? sprintf(
                        /* translators: %s: locker name */
                        __('Go to the DPD locker %s, only there, and scan the code on the label.', 'europarcel-com'),
                        $dropoff
                    )
                    : __('Go to the DPD locker you chose, only there, and scan the code on the label.', 'europarcel-com');
                break;
            case 4:
                $steps[] = __('Go to the GLS locker you chose and type 0 followed by the AWB number.', 'europarcel-com');
                break;
            default:
                /* translators: %s: courier name */
                $steps[] = sprintf(__('Go to the %s locker you chose and follow the steps on its screen.', 'europarcel-com'), $shipment['carrier_name']);
        }
        return $steps;
    }

    /**
     * An error as the screens read it
     *
     * @since    2.0.0
     * @param    WP_Error    $error    Error
     * @return   array
     */
    public static function error($error) {
        $data = (array) $error->get_error_data();
        return array(
            'code' => str_replace('europarcelcomwc_', '', (string) $error->get_error_code()),
            'message' => $error->get_error_message(),
            'fields' => isset($data['fields']) ? (object) $data['fields'] : (object) array(),
        );
    }

    /**
     * UTC moment in the time zone and format of the shop
     *
     * @since    2.0.0
     * @param    string    $utc    Y-m-d H:i:s
     * @return   string
     */
    public static function moment($utc) {
        return $utc ? wp_date('j M, H:i', (int) strtotime($utc . ' UTC')) : '';
    }

    /**
     * How long ago something happened, in whole hours or days
     *
     * @since    2.0.0
     * @param    string    $utc    Y-m-d H:i:s
     * @return   string
     */
    public static function ago($utc) {
        $hours = max(1, (int) floor((time() - (int) strtotime($utc . ' UTC')) / HOUR_IN_SECONDS));
        if ($hours < 48) {
            /* translators: %d: number of hours */
            return sprintf(_n('%d hour', '%d hours', $hours, 'europarcel-com'), $hours);
        }
        $days = (int) floor($hours / 24);
        /* translators: %d: number of days */
        return sprintf(_n('%d day', '%d days', $days, 'europarcel-com'), $days);
    }

    /**
     * A day as people say it
     *
     * @since    2.0.0
     * @param    string|null    $date    Y-m-d
     * @return   string
     */
    public static function day($date) {
        if (!$date) {
            return '';
        }
        if ($date === current_time('Y-m-d')) {
            return __('today', 'europarcel-com');
        }
        if ($date === wp_date('Y-m-d', time() + DAY_IN_SECONDS)) {
            return __('tomorrow', 'europarcel-com');
        }
        return wp_date('l, j F', (int) strtotime($date . ' 12:00:00 ' . wp_timezone_string()));
    }
}
