<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the eAWB page shows first: what has to be solved, what leaves today and what was not printed
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Desk Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Desk {

    /** eAWB statuses of a parcel that nobody will take any more: refused, kept too long, sent back */
    const COMES_BACK = array(40, 46, 48);
    /** Days after which an AWB that was not handed over is probably forgotten: soon enough to cancel it, which eAWB allows for four days */
    const UNUSED_DAYS = 2;
    /** Days after which nobody looks for it any more */
    const FORGOTTEN_DAYS = 30;
    const LIMIT = 30;

    /**
     * Everything for the first screen, from the shop itself: nothing here waits for eAWB
     *
     * @since    2.0.0
     * @return   array
     */
    public static function today() {
        $created = EuroParcelComWC_Shipments::where(array(
            'step = %s' => EuroParcelComWC_Status::CREATED,
            'created_at > %s' => gmdate('Y-m-d H:i:s', time() - self::FORGOTTEN_DAYS * DAY_IN_SECONDS),
        ), 1000);
        $unused = array_filter($created, array(__CLASS__, 'is_unused'));
        $fresh = array_diff_key($created, $unused);
        $attention = self::attention($unused);
        return array(
            'attention' => array_map(function ($item) {
                $order = wc_get_order($item['shipment']['order_id']);
                return array(
                    'kind' => $item['kind'],
                    'text' => self::text($item['kind'], $item['shipment']),
                    'shipment' => EuroParcelComWC_Views::shipment($item['shipment'], $order instanceof WC_Order ? $order : null),
                );
            }, array_slice($attention, 0, self::LIMIT)),
            'attention_count' => count($attention),
            'handover' => self::handover($fresh),
            'unprinted' => array_values(wp_list_pluck(array_filter($fresh, function ($shipment) {
                return !$shipment['printed_at'] && $shipment['source'] === 'shop' && EuroParcelComWC_Awb::is_printable($shipment);
            }), 'id')),
            'cod' => EuroParcelComWC_Access::can_ship() ? EuroParcelComWC_Money::summary() : null,
            'road' => self::road(),
            'has_any' => (bool) EuroParcelComWC_Shipments::where(array('id > %d' => 0), 1),
        );
    }

    /**
     * How many parcels are on their way, for the day without orders
     *
     * @since    2.0.0
     * @return   array    moving, locker
     */
    private static function road() {
        $counts = EuroParcelComWC_Shipments::counts();
        $of = function ($steps) use ($counts) {
            return array_sum(array_intersect_key($counts, array_flip($steps)));
        };
        $groups = EuroParcelComWC_Rest::groups();
        return array('moving' => $of($groups['moving']), 'locker' => $of($groups['locker']));
    }

    /**
     * Whether a parcel comes back to the shop: refused, not picked up in time or sent back
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    public static function comes_back($shipment) {
        return $shipment['step'] === EuroParcelComWC_Status::PROBLEM && in_array($shipment['status_id'], self::COMES_BACK, true);
    }

    /**
     * Whether an AWB was probably forgotten: the day on which the parcel had to leave has passed and the courier does not have it
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment with a new AWB
     * @return   bool
     */
    private static function is_unused($shipment) {
        $days = (time() - strtotime($shipment['created_at'] . ' UTC')) / DAY_IN_SECONDS;
        return $days > self::UNUSED_DAYS && ($days > self::UNUSED_DAYS + 2 || !$shipment['pickup_date'] || $shipment['pickup_date'] < current_time('Y-m-d'));
    }

    /**
     * Parcels that need somebody, those that can still be saved first
     *
     * @since    2.0.0
     * @param    array    $unused    AWBs made days ago that did not leave
     * @return   array    List of kind, shipment
     */
    private static function attention($unused) {
        $steps = array(EuroParcelComWC_Status::LOCKER, EuroParcelComWC_Status::PROBLEM, EuroParcelComWC_Status::STOPPED, EuroParcelComWC_Status::PENDING, EuroParcelComWC_Status::LOST, EuroParcelComWC_Status::EXPIRED, EuroParcelComWC_Status::RETURNED);
        $rows = array_merge(EuroParcelComWC_Shipments::where(array(
            EuroParcelComWC_Shipments::in('step', $steps) => $steps,
            'created_at > %s' => gmdate('Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS),
        ), 300), array_values($unused));
        $order_of = array_flip(array('pending', 'locker', 'problem', 'stopped', 'lost', 'unused', 'back'));
        $found = array();
        foreach ($rows as $shipment) {
            $kind = self::kind($shipment);
            if ($kind !== '') {
                $found[] = array('kind' => $kind, 'shipment' => $shipment);
            }
        }
        usort($found, function ($a, $b) use ($order_of) {
            // In a group, the one that waits for longer comes first
            return $order_of[$a['kind']] <=> $order_of[$b['kind']] ?: strcmp((string) $a['shipment']['status_at'], (string) $b['shipment']['status_at']);
        });
        return $found;
    }

    /**
     * Why a parcel is in the list, empty when it does not have to be there
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   string
     */
    private static function kind($shipment) {
        $since = time() - strtotime(($shipment['status_at'] ? $shipment['status_at'] : $shipment['created_at']) . ' UTC');
        switch ($shipment['step']) {
            case EuroParcelComWC_Status::LOCKER:
                return $since > DAY_IN_SECONDS ? 'locker' : '';
            case EuroParcelComWC_Status::PROBLEM:
                return self::comes_back($shipment) ? 'back' : 'problem';
            case EuroParcelComWC_Status::RETURNED:
                return $since < 7 * DAY_IN_SECONDS ? 'back' : '';
            case EuroParcelComWC_Status::LOST:
            case EuroParcelComWC_Status::EXPIRED:
                return $since < 30 * DAY_IN_SECONDS ? 'lost' : '';
            case EuroParcelComWC_Status::STOPPED:
                return EuroParcelComWC_Awb::is_cancellable($shipment) || $since < 30 * DAY_IN_SECONDS ? 'stopped' : '';
            case EuroParcelComWC_Status::PENDING:
                return 'pending';
            case EuroParcelComWC_Status::CREATED:
                return 'unused';
        }
        return '';
    }

    /**
     * One sentence about what happened
     *
     * @since    2.0.0
     * @param    string    $kind        Why the parcel is in the list
     * @param    array     $shipment    Shipment
     * @return   string
     */
    private static function text($kind, $shipment) {
        $since = EuroParcelComWC_Views::ago($shipment['status_at'] ? $shipment['status_at'] : $shipment['created_at']);
        $status = $shipment['status_text'] !== '' ? $shipment['status_text'] : EuroParcelComWC_Status::label($shipment['step']);
        switch ($kind) {
            case 'locker':
                /* translators: %s: how long, e.g. "2 days" */
                return $shipment['to_locker'] ? sprintf(__('Waits in the locker for %s.', 'europarcel-com'), $since) : sprintf(__('Waits at the courier for %s.', 'europarcel-com'), $since);
            case 'unused':
                return sprintf(
                    EuroParcelComWC_Awb::is_cancellable($shipment)
                        /* translators: %s: how long, e.g. "3 days" */
                        ? __('The AWB was made %s ago and the courier does not have the parcel. If it does not leave any more, cancel it now.', 'europarcel-com')
                        /* translators: %s: how long, e.g. "6 days" */
                        : __('The AWB was made %s ago and the courier does not have the parcel. It can no longer be cancelled from here: write to eAWB if it did not leave.', 'europarcel-com'),
                    $since
                );
            case 'stopped':
                return __('The courier dropped this AWB. Cancel it here too, to get the money back.', 'europarcel-com');
            case 'pending':
                return __('Paid, but the courier did not give the number. Ask for it again, or cancel it and get the money back.', 'europarcel-com');
            case 'back':
                return $shipment['step'] === EuroParcelComWC_Status::RETURNED ? __('The parcel came back to you.', 'europarcel-com') : /* translators: %s: status of the courier */ sprintf(__('%s. The parcel comes back to you.', 'europarcel-com'), rtrim($status, '. '));
        }
        return rtrim($status, '. ') . '.';
    }

    /**
     * Parcels that did not leave yet, by courier and by the way they are handed over
     *
     * @since    2.0.0
     * @param    array    $shipments    AWBs that the courier did not take
     * @return   array    List of carrier_id, name, way, day, place, ids, unprinted
     */
    private static function handover($shipments) {
        $groups = array();
        $dropoffs = (array) EuroParcelComWC_Settings::get('dropoff_lockers');
        foreach (array_reverse($shipments) as $shipment) {
            $way = $shipment['service_id'] >= 3 ? 'locker' : 'door';
            $key = $shipment['carrier_id'] . '-' . $way;
            if (!isset($groups[$key])) {
                $groups[$key] = array('carrier_id' => $shipment['carrier_id'], 'name' => $shipment['carrier_name'], 'way' => $way, 'day' => '', 'place' => $way === 'locker' && isset($dropoffs[$shipment['carrier_id']]['name']) ? $dropoffs[$shipment['carrier_id']]['name'] : '', 'ids' => array(), 'unprinted' => 0);
            }
            $groups[$key]['ids'][] = $shipment['id'];
            $groups[$key]['unprinted'] += !$shipment['printed_at'] && $shipment['source'] === 'shop' ? 1 : 0;
            // The first day on which the courier comes; one that passed says nothing
            if ($way === 'door' && $shipment['pickup_date'] && $shipment['pickup_date'] >= current_time('Y-m-d') && ($groups[$key]['day'] === '' || $shipment['pickup_date'] < $groups[$key]['day'])) {
                $groups[$key]['day'] = $shipment['pickup_date'];
            }
        }
        usort($groups, function ($a, $b) {
            return count($b['ids']) <=> count($a['ids']);
        });
        return array_map(function ($group) {
            $group['day'] = EuroParcelComWC_Views::day($group['day']);
            return $group;
        }, $groups);
    }

    /**
     * Orders and AWBs that fit what was typed in the search of the page
     *
     * @since    2.0.0
     * @param    string    $search    Text
     * @return   array     List of number, customer, date, total, url, shipment (null without AWB)
     */
    public static function find($search) {
        $by_awb = EuroParcelComWC_Shipments::query(array('steps' => array(), 'search' => $search, 'order_ids' => array(), 'page' => 1, 'per_page' => 8));
        $order_ids = wp_list_pluck($by_awb['items'], 'order_id');
        $order_ids = array_slice(array_values(array_unique(array_merge(preg_match('/^\S{6,}$/', $search) ? $order_ids : array(), EuroParcelComWC_Rest::orders_like($search), $order_ids))), 0, 8);
        $shipments = EuroParcelComWC_Shipments::for_orders($order_ids);
        $found = array();
        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order instanceof WC_Order || !current_user_can('edit_shop_orders')) {
                continue;
            }
            $of_order = isset($shipments[$order_id]) ? $shipments[$order_id] : array();
            $active = array_values(array_filter($of_order, array('EuroParcelComWC_Shipments', 'is_active')));
            $shown = $active ? $active[0] : ($of_order ? $of_order[0] : null);
            $name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
            $found[] = array(
                'id' => $order_id,
                'number' => $order->get_order_number(),
                'customer' => $name !== '' ? $name : trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'date' => $order->get_date_created() ? $order->get_date_created()->date_i18n('j M') : '',
                'total' => html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8'),
                'url' => $order->get_edit_order_url(),
                'shipment' => $shown ? EuroParcelComWC_Views::shipment($shown, $order) : null,
            );
        }
        return $found;
    }
}
