<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The money of the parcels: cash on delivery on its way to the shop, and what the deliveries cost
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Money Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Money {

    /** When the cash on delivery was last read from eAWB */
    const READ_OPTION = 'europarcelcomwc_cod_read';
    /** The last eAWB order asked for by itself, so the next time others are */
    const ASKED_OPTION = 'europarcelcomwc_cod_asked';
    /** Not read again sooner, in seconds */
    const FRESH = 600;
    /** Pages of eAWB read at once, 15 parcels each */
    const PAGES = 8;
    /** Parcels that were not on those pages are asked for one by one, this many at a time */
    const REST = 15;
    /** Up to this many parcels, each one is asked for by itself */
    const SINGLE = 5;
    /** Older parcels are not followed any more */
    const DAYS = 120;
    /** State of a cash on delivery that reached the bank account of the shop */
    const PAID = 'paid';

    /**
     * Delivered parcels whose cash on delivery did not reach the bank account yet, newest first
     *
     * @since    2.0.0
     * @return   array
     */
    private static function waiting() {
        return EuroParcelComWC_Shipments::where(array(
            'step = %s' => EuroParcelComWC_Status::DELIVERED,
            'cod_amount > %d' => 0,
            'cod_state <> %s' => self::PAID,
            'created_at > %s' => gmdate('Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS),
        ), 1000);
    }

    /**
     * Parcels with cash on delivery that can still reach the customer
     *
     * @since    2.0.0
     * @return   array
     */
    private static function moving() {
        $steps = array(EuroParcelComWC_Status::PICKED, EuroParcelComWC_Status::TRANSIT, EuroParcelComWC_Status::DELIVERY, EuroParcelComWC_Status::LOCKER, EuroParcelComWC_Status::PROBLEM);
        return array_filter(EuroParcelComWC_Shipments::where(array(
            EuroParcelComWC_Shipments::in('step', $steps) => $steps,
            'cod_amount > %d' => 0,
        ), 1000), function ($shipment) {
            // Refused or sent back: nobody pays for it any more
            return !EuroParcelComWC_Desk::comes_back($shipment);
        });
    }

    /**
     * Read from eAWB where the cash on delivery of the delivered parcels is
     *
     * @since    2.0.0
     * @param    bool    $fresh    Read it also when it was read a short time ago
     * @return   WP_Error|null
     */
    public static function read($fresh = false) {
        $waiting = self::waiting();
        if (!$waiting || (!$fresh && time() - (int) get_option(self::READ_OPTION, 0) < self::FRESH)) {
            return null;
        }
        $by_order = array();
        foreach ($waiting as $shipment) {
            $by_order[$shipment['eawb_order_id']] = $shipment;
        }
        $error = count($by_order) <= self::SINGLE ? self::read_each($by_order) : self::read_pages($by_order);
        if (!$error) {
            update_option(self::READ_OPTION, time(), false);
        }
        return $error;
    }

    /**
     * Ask for a few parcels one by one
     *
     * @since    2.0.0
     * @param    array    $by_order    eAWB order id => shipment
     * @return   WP_Error|null
     */
    private static function read_each($by_order) {
        foreach ($by_order as $eawb_order_id => $shipment) {
            $response = EuroParcelComWC_Api::get('repayments', array('order_id' => (string) $eawb_order_id));
            if (is_wp_error($response)) {
                return $response;
            }
            self::keep(isset($response['list']) ? (array) $response['list'] : array(), $by_order);
        }
        return null;
    }

    /**
     * Read the newest pages until every parcel was found, then ask for some of those that were not there, the oldest first
     *
     * @since    2.0.0
     * @param    array    $by_order    eAWB order id => shipment
     * @return   WP_Error|null
     */
    private static function read_pages($by_order) {
        for ($page = 1; $page <= self::PAGES && $by_order; $page++) {
            $response = EuroParcelComWC_Api::get('repayments', array('page' => (string) $page));
            if (is_wp_error($response)) {
                return $response;
            }
            $by_order = self::keep(isset($response['list']) ? (array) $response['list'] : array(), $by_order);
            if (empty($response['pagination']['last_page']) || $page >= (int) $response['pagination']['last_page']) {
                break;
            }
        }
        $asked = (int) get_option(self::ASKED_OPTION, 0);
        ksort($by_order);
        // Each time the next ones, so all of them are asked for sooner or later
        $rest = array_filter($by_order, function ($eawb_order_id) use ($asked) {
            return $eawb_order_id > $asked;
        }, ARRAY_FILTER_USE_KEY);
        $rest = array_slice($rest ? $rest : $by_order, 0, self::REST, true);
        update_option(self::ASKED_OPTION, $rest ? max(array_keys($rest)) : 0, false);
        return self::read_each($rest);
    }

    /**
     * Write the states that were read
     *
     * @since    2.0.0
     * @param    array    $list        Cash on delivery as eAWB lists it
     * @param    array    $by_order    eAWB order id => shipment
     * @return   array    The parcels that were not in the list
     */
    private static function keep($list, $by_order) {
        foreach ($list as $found) {
            $eawb_order_id = is_array($found) && isset($found['order_id'], $found['status']) ? (int) $found['order_id'] : 0;
            if (!isset($by_order[$eawb_order_id])) {
                continue;
            }
            $shipment = $by_order[$eawb_order_id];
            $state = mb_substr(sanitize_key($found['status']), 0, 24);
            $payout_id = isset($found['payout_id']) ? absint($found['payout_id']) : 0;
            if ($state !== $shipment['cod_state'] || $payout_id !== $shipment['payout_id']) {
                EuroParcelComWC_Shipments::update($shipment['id'], array('cod_state' => $state, 'payout_id' => $payout_id));
            }
            unset($by_order[$eawb_order_id]);
        }
        return $by_order;
    }

    /**
     * Where the cash on delivery of a delivered parcel is, in the words of the shop owner
     *
     * @since    2.0.0
     * @param    string    $state    State from eAWB, empty when it does not know the parcel yet
     * @return   string
     */
    private static function state_label($state) {
        switch ($state) {
            case self::PAID:
                return __('In your bank account', 'europarcel-com');
            case 'payout_created':
            case 'payout_exported_for_bank':
                return __('On its way to your bank account', 'europarcel-com');
            case 'imported_carrier':
                return __('Collected from the courier', 'europarcel-com');
            case 'failed_payment':
                return __('The bank refused the transfer', 'europarcel-com');
        }
        return __('Delivered, the money is still at the courier', 'europarcel-com');
    }

    /**
     * Where a bank transfer is
     *
     * @since    2.0.0
     * @param    string    $state    State of the transfer from eAWB
     * @return   string
     */
    private static function payout_label($state) {
        return self::state_label($state === 'failed' ? 'failed_payment' : ($state === self::PAID ? $state : 'payout_created'));
    }

    /**
     * The two sums of the cash on delivery
     *
     * @since    2.0.0
     * @return   array    due, due_count (delivered, not in the bank account yet), moving, moving_count, read_at, is_old
     */
    public static function summary() {
        $waiting = self::waiting();
        $moving = self::moving();
        $read_at = (int) get_option(self::READ_OPTION, 0);
        return array(
            'due' => round(array_sum(wp_list_pluck($waiting, 'cod_amount')), 2),
            'due_count' => count($waiting),
            'moving' => round(array_sum(wp_list_pluck($moving, 'cod_amount')), 2),
            'moving_count' => count($moving),
            'read_at' => $read_at ? wp_date('j M, H:i', $read_at) : '',
            'is_old' => $waiting && time() - $read_at >= self::FRESH,
        );
    }

    /**
     * The delivered parcels that wait for their money
     *
     * @since    2.0.0
     * @param    int    $limit    Most parcels
     * @return   array
     */
    public static function parcels($limit = 100) {
        return array_map(function ($shipment) {
            $order = wc_get_order($shipment['order_id']);
            return EuroParcelComWC_Views::shipment($shipment, $order instanceof WC_Order ? $order : null) + array(
                'cod_label' => self::state_label($shipment['cod_state']),
                'cod_wrong' => $shipment['cod_state'] === 'failed_payment',
            );
        }, array_slice(self::waiting(), 0, $limit));
    }

    /**
     * The last bank transfers of the eAWB account, which can also hold parcels that are not of this shop
     *
     * @since    2.0.0
     * @return   array|WP_Error    List of id, amount, currency, holder, iban (its end), state, label, date, parcels (of this shop)
     */
    public static function payouts() {
        $response = EuroParcelComWC_Api::get('repayments/reports');
        if (is_wp_error($response)) {
            return $response;
        }
        $payouts = array();
        foreach (array_slice(isset($response['list']) ? (array) $response['list'] : array(), 0, 12) as $found) {
            if (!is_array($found) || empty($found['payout_id'])) {
                continue;
            }
            $found += array('amount' => isset($found['repayment_amount']) ? $found['repayment_amount'] : 0, 'currency' => isset($found['repayment_currency']) ? $found['repayment_currency'] : 'RON', 'status' => '', 'iban' => isset($found['bank_iban']) ? $found['bank_iban'] : '', 'iban_holder' => isset($found['bank_holder']) ? $found['bank_holder'] : '', 'paid_at' => '');
            $paid_at = $found['paid_at'] ? strtotime((string) $found['paid_at']) : false;
            $payouts[absint($found['payout_id'])] = array(
                'id' => absint($found['payout_id']),
                'amount' => round((float) $found['amount'], 2),
                'currency' => sanitize_text_field((string) $found['currency']),
                'holder' => sanitize_text_field((string) $found['iban_holder']),
                'iban' => substr(preg_replace('/\W/', '', (string) $found['iban']), -4),
                'state' => sanitize_key($found['status']),
                'label' => self::payout_label(sanitize_key($found['status'])),
                'date' => $paid_at ? date_i18n('j M Y', $paid_at) : '',
                'parcels' => 0,
            );
        }
        if ($payouts) {
            foreach (EuroParcelComWC_Shipments::where(array(EuroParcelComWC_Shipments::in('payout_id', $payouts) => array_keys($payouts)), 2000) as $shipment) {
                $payouts[$shipment['payout_id']]['parcels']++;
            }
        }
        return array_values($payouts);
    }

    /**
     * What the parcels of a month cost, what the customers paid for them and how each courier did
     *
     * @since    2.0.0
     * @param    string    $month    Y-m, the current month when it is something else
     * @return   array
     */
    public static function month($month) {
        $month = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string) $month) ? (string) $month : current_time('Y-m');
        $start = new DateTimeImmutable($month . '-01 00:00:00', wp_timezone());
        $utc = new DateTimeZone('UTC');
        $rows = array_filter(EuroParcelComWC_Shipments::where(array(
            'created_at >= %s' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'created_at < %s' => $start->modify('+1 month')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ), 5000), array('EuroParcelComWC_Shipments', 'is_active'));
        // An amount is compared only where both sides of it are known
        $known = array_filter($rows, function ($row) {
            return $row['price'] !== null && $row['buyer_paid'] !== null;
        });
        $carriers = array();
        foreach ($rows as $row) {
            $id = $row['carrier_id'];
            if (!isset($carriers[$id])) {
                $carriers[$id] = array('carrier_id' => $id, 'name' => $row['carrier_name'], 'count' => 0, 'prices' => array(), 'days' => array(), 'returned' => 0);
            }
            $carriers[$id]['count']++;
            if ($row['price'] !== null) {
                $carriers[$id]['prices'][] = $row['price'];
            }
            if ($row['step'] === EuroParcelComWC_Status::RETURNED) {
                $carriers[$id]['returned']++;
            }
            $days = self::days_on_road($row);
            if ($days !== null) {
                $carriers[$id]['days'][] = $days;
            }
        }
        usort($carriers, function ($a, $b) {
            return $b['count'] <=> $a['count'];
        });
        $first = EuroParcelComWC_Shipments::where(array('id > %d' => 0), 1, 'id ASC');
        $months = array();
        $since = $first ? substr(get_date_from_gmt($first[0]['created_at']), 0, 7) : $month;
        for ($day = new DateTimeImmutable(current_time('Y-m') . '-01', wp_timezone()), $i = 0; $i < 12 && $day->format('Y-m') >= min($since, $month); $day = $day->modify('-1 month'), $i++) {
            $months[] = array('value' => $day->format('Y-m'), 'label' => wp_date('F Y', $day->getTimestamp()));
        }
        return array(
            'month' => $month,
            'name' => wp_date('F', $start->getTimestamp()),
            'months' => $months,
            'parcels' => count($rows),
            'delivered' => count(array_filter($rows, function ($row) {
                return $row['step'] === EuroParcelComWC_Status::DELIVERED;
            })),
            'returned' => array_sum(wp_list_pluck($carriers, 'returned')),
            'to_locker' => count(array_filter($rows, function ($row) {
                return $row['to_locker'];
            })),
            'compared' => count($known),
            'cost' => round(array_sum(wp_list_pluck($known, 'price')), 2),
            'buyers' => round(array_sum(wp_list_pluck($known, 'buyer_paid')), 2),
            'carriers' => array_map(function ($carrier) {
                $carrier['price'] = $carrier['prices'] ? round(array_sum($carrier['prices']) / count($carrier['prices']), 2) : null;
                // Two or three parcels say nothing about a courier
                $carrier['days'] = count($carrier['days']) >= 5 ? round(array_sum($carrier['days']) / count($carrier['days']), 1) : null;
                unset($carrier['prices']);
                return $carrier;
            }, $carriers),
        );
    }

    /**
     * Days between the courier taking a parcel and its delivery
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   int|null    Null when it is not known
     */
    private static function days_on_road($shipment) {
        if ($shipment['step'] !== EuroParcelComWC_Status::DELIVERED || !$shipment['status_at']) {
            return null;
        }
        $left = null;
        foreach ($shipment['history'] as $event) {
            if (in_array($event['step'], array(EuroParcelComWC_Status::PICKED, EuroParcelComWC_Status::TRANSIT), true) && ($left === null || $event['at'] < $left)) {
                $left = $event['at'];
            }
        }
        if ($left === null) {
            return null;
        }
        $days = (int) round((strtotime(get_date_from_gmt($shipment['status_at'], 'Y-m-d')) - strtotime(get_date_from_gmt($left, 'Y-m-d'))) / DAY_IN_SECONDS);
        return $days >= 0 ? $days : null;
    }
}
