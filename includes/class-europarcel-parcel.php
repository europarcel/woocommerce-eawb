<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What a customer reads about a parcel: the state, what it means and what to do now
 *
 * The order page, the tracking page and the e-mails take their words from here, so they always say the same.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Parcel Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Parcel {

    /** Customer care of the couriers, from their own sites; carrier id => number as people read it */
    const COURIER_PHONES = array(
        1 => '021 9330',
        2 => '031 824 9090',
        3 => '021 9336',
        4 => '0269 501 900',
        6 => '021 637 0660',
        14 => '021 9501',
        16 => '031 425 3254',
        78 => '021 303 4567',
    );

    /** Working days on the road after which the page says that the parcel is late */
    const LATE_AFTER = 3;

    /**
     * Phone of a courier
     *
     * @since    2.0.0
     * @param    int    $carrier_id    Carrier id
     * @return   string    Empty when it is not known
     */
    public static function courier_phone($carrier_id) {
        /**
         * Filters the phone numbers of the couriers shown to customers.
         *
         * @since 2.0.0
         * @param array $phones Carrier id => phone number.
         */
        $phones = (array) apply_filters('europarcelcomwc_courier_phones', self::COURIER_PHONES);
        return isset($phones[$carrier_id]) ? (string) $phones[$carrier_id] : '';
    }

    /**
     * Link that calls a number
     *
     * @since    2.0.0
     * @param    string    $phone    Phone number
     * @return   string
     */
    public static function tel($phone) {
        return 'tel:' . preg_replace('/[^\d+]/', '', $phone);
    }

    /**
     * How customers reach the shop
     *
     * @since    2.0.0
     * @return   array    phone and email, empty when the shop has none
     */
    public static function shop() {
        $email = (string) EuroParcelComWC_Settings::get('contact_email');
        if ($email === '') {
            // The address the shop writes from, unless nobody reads it
            $email = (string) get_option('woocommerce_email_from_address');
            $email = preg_match('/^(no-?reply|do-?not-?reply|wordpress)@/i', $email) ? '' : $email;
        }
        return array('name' => wp_specialchars_decode(get_option('blogname'), ENT_QUOTES), 'phone' => trim((string) EuroParcelComWC_Settings::get('contact_phone')), 'email' => is_email($email) ? $email : '');
    }

    /**
     * Link that opens a message to the shop, already written
     *
     * @since    2.0.0
     * @param    WC_Order      $order       Order
     * @param    array|null    $shipment    Shipment
     * @param    string        $text        First sentence
     * @return   string        Empty when the shop has no e-mail address
     */
    public static function write_url($order, $shipment, $text) {
        $shop = self::shop();
        if ($shop['email'] === '') {
            return '';
        }
        /* translators: %s: order number */
        $subject = sprintf(__('Order %s', 'europarcel-com'), $order->get_order_number());
        $lines = array($text, '', '', $subject);
        if ($shipment) {
            /* translators: 1: courier name, 2: AWB number */
            $lines[] = sprintf(__('%1$s, AWB %2$s', 'europarcel-com'), $shipment['carrier_name'], $shipment['awb']);
            if (self::news($shipment) !== '') {
                /* translators: %s: moment, place and text of the last news */
                $lines[] = sprintf(__('Last news: %s', 'europarcel-com'), self::news($shipment));
            }
        }
        return 'mailto:' . $shop['email'] . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode(implode("\r\n", $lines));
    }

    /**
     * Map with the locker of a parcel
     *
     * @since    2.0.0
     * @param    string    $locker    Name and address of the locker
     * @return   string
     */
    public static function map_url($locker) {
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($locker);
    }

    /**
     * Name and address of the locker, apart, as the customer read them at checkout
     *
     * @since    2.0.0
     * @param    string    $locker        Name and address
     * @param    int       $carrier_id    Courier
     * @return   string[]
     */
    public static function locker_parts($locker, $carrier_id) {
        $parts = explode(', ', $locker, 2);
        return array(EuroParcelComWC_Lockers::readable($parts[0], $carrier_id), EuroParcelComWC_Lockers::readable(isset($parts[1]) ? $parts[1] : ''));
    }

    /**
     * A moment as people say it: today, 14:20 or 23 Dec, 14:20
     *
     * @since    2.0.0
     * @param    string    $utc     Y-m-d H:i:s
     * @param    bool      $hour    Whether the hour is said too
     * @return   string
     */
    public static function when($utc, $hour = true) {
        $time = $utc ? strtotime($utc . ' UTC') : 0;
        if (!$time) {
            return '';
        }
        $day = wp_date('Y-m-d', $time);
        $names = array(
            wp_date('Y-m-d') => __('today', 'europarcel-com'),
            wp_date('Y-m-d', time() - DAY_IN_SECONDS) => __('yesterday', 'europarcel-com'),
        );
        $name = isset($names[$day]) ? $names[$day] : wp_date(_x('j M', 'day of a parcel', 'europarcel-com'), $time);
        return $hour ? $name . ', ' . wp_date('H:i', $time) : $name;
    }

    /**
     * The last thing the courier said, with its moment and place
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   string   Empty while the courier said nothing
     */
    public static function news($shipment) {
        if (empty($shipment['history'][0]) || in_array($shipment['step'], array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::CREATED), true)) {
            return '';
        }
        $event = $shipment['history'][0];
        return implode(', ', array_filter(array(self::when($event['at']), $event['place'] !== '' ? $event['place'] : $event['text']), 'strlen'));
    }

    /**
     * When the courier took the parcel
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   string   UTC moment, empty when it is not known
     */
    private static function taken_at($shipment) {
        $at = '';
        // Newest first, so the last one kept is the first that happened
        foreach ($shipment['history'] as $event) {
            if (!in_array($event['step'], array(EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::CREATED), true)) {
                $at = $event['at'];
            }
        }
        return $at;
    }

    /**
     * Whether a parcel is on the road for longer than it should
     *
     * @since    2.0.0
     * @param    array    $shipment     Shipment
     * @param    bool     $in_romania   Whether it goes to an address in Romania
     * @return   bool
     */
    private static function is_late($shipment, $in_romania) {
        if ($shipment['status_id'] === 34) {
            return true;
        }
        $taken = self::taken_at($shipment);
        return $in_romania && $taken !== '' && EuroParcelComWC_Estimate::workdays_since($taken) > max(self::LATE_AFTER, (int) EuroParcelComWC_Settings::get('transit_max') + 1);
    }

    /**
     * Whether a parcel is on its way back to the shop, also while its step still says something else
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    private static function is_going_back($shipment) {
        return in_array($shipment['status_id'], array(40, 46, 48), true);
    }

    /**
     * What the customer still pays when the parcel arrives
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   float    0 after the delivery and for a parcel that does not arrive any more
     */
    public static function to_pay($shipment) {
        return EuroParcelComWC_Status::is_final($shipment['step']) || self::is_going_back($shipment) ? 0.0 : (float) $shipment['cod_amount'];
    }

    /**
     * State of a parcel in the words of the shop
     *
     * @since    2.0.0
     * @param    array       $shipment    Shipment
     * @param    WC_Order    $order       Order
     * @return   array       key, title, line, tone (going, stopped, done), action (locker, code, courier, shop, share), label, text (first sentence of the message to the shop)
     */
    public static function state($shipment, $order) {
        $courier = $shipment['carrier_name'];
        $to_locker = $shipment['to_locker'] && $shipment['locker'] !== '';
        $in_romania = in_array($order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(), array('', 'RO'), true);
        $news = self::news($shipment);
        /* translators: %s: moment, place and text of the last news */
        $last = $news === '' ? '' : sprintf(__('Last news: %s.', 'europarcel-com'), $news);
        /* translators: %s: order number */
        $question = sprintf(__('Hello! I have a question about order %s.', 'europarcel-com'), $order->get_order_number());
        /* translators: %s: order number */
        $again = sprintf(__('Hello! I still want the parcel of order %s.', 'europarcel-com'), $order->get_order_number());
        $write = array('shop', __('Write to the shop', 'europarcel-com'), $question);
        $call = self::courier_phone($shipment['carrier_id']) === '' ? $write : array('courier', self::call_label($courier), $question);
        $make = function ($key, $title, $line, $tone, $action) {
            // "Last try: 23 Dec.." when the short name of the month has its own point
            return array('key' => $key, 'title' => $title, 'line' => str_replace('..', '.', $line), 'tone' => $tone, 'action' => $action[0], 'label' => $action[1], 'text' => $action[2]);
        };

        switch ($shipment['status_id']) {
            case 31:
                return $make('address', __('The courier cannot find the address', 'europarcel-com'), __('Send us the right address, so the parcel does not come back.', 'europarcel-com'), 'stopped', array(
                    'shop',
                    __('Send the right address', 'europarcel-com'),
                    /* translators: %s: order number */
                    sprintf(__('Hello! The right address for order %s is:', 'europarcel-com'), $order->get_order_number()),
                ));
            case 35:
            case 36:
            case 37:
                $day = self::when($shipment['status_at'], false);
                return $make('missed', $shipment['status_id'] === 35 ? __('The courier could not deliver the parcel', 'europarcel-com') : __('The courier did not find you', 'europarcel-com'), implode(' ', array_filter(array(
                    /* translators: %s: day in the middle of a sentence, like "today" or "23 Dec" */
                    $day === '' ? '' : sprintf(__('They tried %s.', 'europarcel-com'), $day),
                    $call[0] === 'courier'
                        /* translators: %s: courier name */
                        ? sprintf(__('Call %s and choose another day, otherwise the parcel may go back.', 'europarcel-com'), $courier)
                        : __('Write to us and choose another day, otherwise the parcel may go back.', 'europarcel-com'),
                ))), 'stopped', $call);
            case 40:
                return $make('back', __('The parcel is going back to the shop', 'europarcel-com'), __('The courier wrote that it was refused. Is that wrong? Write to us.', 'europarcel-com'), 'stopped', array('shop', __('I still want it', 'europarcel-com'), $again));
            case 46:
                return $make('expired', __('The time in the locker has passed', 'europarcel-com'), __('The parcel may go back to the shop.', 'europarcel-com'), 'stopped', array('shop', __('I still want it', 'europarcel-com'), $again));
            case 47:
                /* translators: %s: courier name */
                return $make('locker_problem', __('There is a problem with the locker', 'europarcel-com'), sprintf(__('Ask %s where the parcel is before you go there.', 'europarcel-com'), $courier), 'stopped', $call);
            case 48:
                return $make('back', __('The parcel is going back to the shop', 'europarcel-com'), $last, 'stopped', array('shop', __('I still want it', 'europarcel-com'), $again));
        }

        switch ($shipment['step']) {
            case EuroParcelComWC_Status::PENDING:
            case EuroParcelComWC_Status::CREATED:
            case EuroParcelComWC_Status::STOPPED:
            case EuroParcelComWC_Status::CANCEL_ASKED:
                $promised = $in_romania ? EuroParcelComWC_Estimate::promised($order) : '';
                return $make('prepared', __('We are preparing your parcel', 'europarcel-com'), implode(' ', array_filter(array(
                    $promised !== '' ? EuroParcelComWC_Estimate::sentence($promised) : '',
                    EuroParcelComWC_Customer_Tracking::customer_gets_mail($shipment) ? __('You get an e-mail when it leaves.', 'europarcel-com') : '',
                ))), 'going', array(
                    'shop',
                    __('I want another address', 'europarcel-com'),
                    /* translators: %s: order number */
                    sprintf(__('Hello! I want another address for order %s. The new one is:', 'europarcel-com'), $order->get_order_number()),
                ));
            case EuroParcelComWC_Status::DELIVERY:
                if ($to_locker) {
                    /* translators: %s: courier name */
                    return $make('to_locker', __('Your parcel is going to the locker', 'europarcel-com'), sprintf(__('When it gets there, %s sends you the code that opens the locker.', 'europarcel-com'), $courier), 'going', array('locker', __('Show me the locker', 'europarcel-com'), $question));
                }
                return $make('delivery', __('The courier is on the way to you', 'europarcel-com'), __('We do not have an exact hour. Keep your phone close.', 'europarcel-com'), 'going', $call);
            case EuroParcelComWC_Status::LOCKER:
                if ($to_locker) {
                    /* translators: %s: courier name */
                    return $make('locker', __('Your parcel is waiting in the locker', 'europarcel-com'), sprintf(__('The code comes from %s, by SMS and e-mail. Their message also says until when it waits.', 'europarcel-com'), $courier), 'going', array('code', __('Show me the locker', 'europarcel-com'), $question));
                }
                /* translators: %s: courier name */
                return $make('office', __('Your parcel is waiting at the courier', 'europarcel-com'), sprintf(__('The place and the hours are in the message from %s.', 'europarcel-com'), $courier), 'going', $call);
            case EuroParcelComWC_Status::DELIVERED:
                return $make('delivered', __('Your parcel was delivered', 'europarcel-com'), ucfirst(self::when($shipment['status_at'])) . ($shipment['status_at'] ? '.' : ''), 'done', array(
                    'shop',
                    __('Something is not right', 'europarcel-com'),
                    /* translators: %s: order number */
                    sprintf(__('Hello! Something is not right with order %s:', 'europarcel-com'), $order->get_order_number()),
                ));
            case EuroParcelComWC_Status::RETURNED:
                return $make('back', __('The parcel is going back to the shop', 'europarcel-com'), $last, 'stopped', array('shop', __('I still want it', 'europarcel-com'), $again));
            case EuroParcelComWC_Status::LOST:
                return $make('lost', __('The courier can no longer deliver this parcel', 'europarcel-com'), __('Write to us and we find a solution together.', 'europarcel-com'), 'stopped', $write);
            case EuroParcelComWC_Status::EXPIRED:
                return $make('silent', __('The courier has no more news about this parcel', 'europarcel-com'), __('If it is not with you, write to us.', 'europarcel-com'), 'stopped', $write);
            case EuroParcelComWC_Status::PROBLEM:
                return $make('problem', __('The courier could not deliver your parcel yet', 'europarcel-com'), trim($last . ' ' . __('We can ask the courier for you.', 'europarcel-com')), 'stopped', $write);
        }

        if (self::is_late($shipment, $in_romania)) {
            return $make('late', __('Your parcel is late', 'europarcel-com'), trim($last . ' ' . __('We can ask the courier for you.', 'europarcel-com')), 'stopped', $write);
        }
        if ($shipment['step'] === EuroParcelComWC_Status::PICKED) {
            $phone = preg_replace('/\D/', '', (string) ($order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone()));
            return $make('picked', __('The courier has your parcel', 'europarcel-com'), implode(' ', array_filter(array(
                $in_romania ? self::arrival($order, $shipment) : '',
                /* translators: %s: last three digits */
                strlen($phone) >= 9 ? sprintf(__('They have your phone number that ends in %s.', 'europarcel-com'), substr($phone, -3)) : '',
            ))), 'going', strlen($phone) < 9 ? array('share', __('Send the tracking link', 'europarcel-com'), $question) : array(
                'shop',
                __('That is not my number', 'europarcel-com'),
                /* translators: %s: order number */
                sprintf(__('Hello! The phone number of order %s is wrong. The right one is:', 'europarcel-com'), $order->get_order_number()),
            ));
        }
        $promised = $in_romania ? EuroParcelComWC_Estimate::promised($order, self::taken_at($shipment), true) : '';
        return $make('transit', __('Your parcel is on its way', 'europarcel-com'), trim(($promised !== '' ? EuroParcelComWC_Estimate::sentence($promised) . ' ' : '') . $last), 'going', array('share', __('Send the tracking link', 'europarcel-com'), $question));
    }

    /**
     * Something said in English too, for orders that leave Romania
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @param    callable    $make     Makes the text in the current language
     * @return   mixed       Null when the customer already reads English or the order stays in Romania
     */
    public static function in_english($order, $make) {
        $country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
        if (in_array($country, array('', 'RO', 'MD'), true) || strpos(determine_locale(), 'en') === 0 || !switch_to_locale('en_US')) {
            return null;
        }
        $made = $make();
        restore_previous_locale();
        return $made;
    }

    /**
     * Button that calls a courier
     *
     * @since    2.0.0
     * @param    string    $courier    Courier name
     * @return   string
     */
    public static function call_label($courier) {
        /* translators: %s: courier or shop name */
        return sprintf(__('Call %s', 'europarcel-com'), $courier);
    }

    /**
     * When a parcel that just left arrives: its days, else how long the road takes
     *
     * @since    2.0.0
     * @param    WC_Order      $order       Order that goes to an address in Romania
     * @param    array|null    $shipment    Shipment, null in an example
     * @return   string
     */
    public static function arrival($order, $shipment = null) {
        $promised = EuroParcelComWC_Estimate::promised($order, $shipment ? self::taken_at($shipment) : '');
        return $promised !== '' ? EuroParcelComWC_Estimate::sentence($promised) : self::usually();
    }

    /**
     * How long the road takes, as the shop set it
     *
     * @since    2.0.0
     * @return   string
     */
    public static function usually() {
        $from = (int) EuroParcelComWC_Settings::get('transit_min');
        $to = (int) EuroParcelComWC_Settings::get('transit_max');
        return $from >= $to
            /* translators: %d: number of days */
            ? sprintf(_n('It usually arrives in %d working day.', 'It usually arrives in %d working days.', $to, 'europarcel-com'), $to)
            /* translators: 1: least days, 2: most days */
            : sprintf(__('It usually arrives in %1$d to %2$d working days.', 'europarcel-com'), $from, $to);
    }

    /**
     * The four steps of a parcel, with their day once they are done
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   array    List of label, day, state (done, now, next); empty when the parcel does not go forward
     */
    public static function steps($shipment) {
        $places = array(
            EuroParcelComWC_Status::PENDING => 1,
            EuroParcelComWC_Status::CREATED => 1,
            EuroParcelComWC_Status::PICKED => 2,
            EuroParcelComWC_Status::TRANSIT => 2,
            EuroParcelComWC_Status::PROBLEM => 2,
            EuroParcelComWC_Status::DELIVERY => 3,
            EuroParcelComWC_Status::LOCKER => 3,
            EuroParcelComWC_Status::DELIVERED => 4,
        );
        if (!isset($places[$shipment['step']]) || self::is_going_back($shipment)) {
            return array();
        }
        $place = $places[$shipment['step']];
        if ($shipment['to_locker'] && $shipment['step'] === EuroParcelComWC_Status::DELIVERY) {
            // Still with the courier: the third step is the locker itself
            $place = 2;
        }
        if (!$shipment['to_locker'] && in_array($shipment['status_id'], array(35, 36, 37), true)) {
            // The courier was at the door, so the parcel got as far as that
            $place = 3;
        }
        $close = $shipment['to_locker'] ? EuroParcelComWC_Status::LOCKER : EuroParcelComWC_Status::DELIVERY;
        $days = array($shipment['created_at'], self::taken_at($shipment), '', $shipment['step'] === EuroParcelComWC_Status::DELIVERED ? $shipment['status_at'] : '');
        foreach ($shipment['history'] as $event) {
            if ($event['step'] === $close) {
                $days[2] = $event['at'];
            }
        }
        $labels = array(
            $place === 1 ? __('Being prepared', 'europarcel-com') : __('Prepared', 'europarcel-com'),
            __('At the courier', 'europarcel-com'),
            $shipment['to_locker'] ? __('In the locker', 'europarcel-com') : __('Out for delivery', 'europarcel-com'),
            $shipment['to_locker'] ? __('Picked up', 'europarcel-com') : __('Received', 'europarcel-com'),
        );
        $steps = array();
        foreach ($labels as $index => $label) {
            $state = $index + 1 < $place || $place === 4 ? 'done' : ($index + 1 === $place ? 'now' : 'next');
            $steps[] = array('label' => $label, 'day' => $state === 'next' ? '' : self::when($days[$index], false), 'state' => $state);
        }
        return $steps;
    }
}
