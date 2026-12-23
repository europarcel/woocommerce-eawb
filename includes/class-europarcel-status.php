<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The delivery steps a shop and its customers see, from the detailed eAWB statuses
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Status Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Status {

    /** AWB asked for, number not received yet */
    const PENDING = 'pending';
    /** AWB made, the courier does not have the parcel */
    const CREATED = 'created';
    /** The courier has the parcel */
    const PICKED = 'picked';
    const TRANSIT = 'transit';
    const DELIVERY = 'delivery';
    /** The customer can take it from the locker or the courier office */
    const LOCKER = 'locker';
    /** Needs somebody's attention */
    const PROBLEM = 'problem';
    const DELIVERED = 'delivered';
    const RETURNED = 'returned';
    /** Lost, destroyed or paid back by the courier */
    const LOST = 'lost';
    /** The courier stopped answering about this AWB */
    const EXPIRED = 'expired';
    /** The courier dropped the AWB; in eAWB it still stands and its money is not back */
    const STOPPED = 'stopped';
    const CANCEL_ASKED = 'cancel_asked';
    const CANCELLED = 'cancelled';

    /**
     * The step of an eAWB status
     *
     * @since    2.0.0
     * @param    int    $status_id    eAWB status id
     * @return   string
     */
    public static function from_eawb($status_id) {
        $steps = array(
            0 => self::PENDING, 1 => self::CREATED, 2 => self::PICKED, 3 => self::PICKED, 10 => self::TRANSIT, 20 => self::TRANSIT, 21 => self::TRANSIT, 22 => self::TRANSIT,
            30 => self::DELIVERY, 34 => self::TRANSIT, 38 => self::TRANSIT, 39 => self::TRANSIT, 42 => self::TRANSIT, 43 => self::TRANSIT, 44 => self::LOCKER, 45 => self::LOCKER,
            100 => self::DELIVERED, 103 => self::DELIVERED, 101 => self::LOST, 102 => self::LOST, 105 => self::LOST, 104 => self::RETURNED, 110 => self::RETURNED,
            106 => self::STOPPED, 107 => self::STOPPED, 108 => self::STOPPED, 109 => self::EXPIRED,
        );
        return isset($steps[(int) $status_id]) ? $steps[(int) $status_id] : ((int) $status_id >= 31 && (int) $status_id <= 49 ? self::PROBLEM : self::TRANSIT);
    }

    /**
     * Name of a step for the shop owner; a problem says what the courier met, when eAWB tells it
     *
     * @since    2.0.0
     * @param    string    $step         Step
     * @param    int       $status_id    eAWB status id
     * @return   string
     */
    public static function label($step, $status_id = 0) {
        if ($step === self::PROBLEM) {
            $problems = self::problems();
            if (isset($problems[$status_id])) {
                return $problems[$status_id];
            }
        }
        $labels = self::labels();
        return isset($labels[$step]) ? $labels[$step] : $labels[self::TRANSIT];
    }

    /**
     * Names of all the steps for the shop owner
     *
     * @since    2.0.0
     * @return   array
     */
    public static function labels() {
        return array(
            self::PENDING => __('Paid, without a number', 'europarcel-com'),
            self::CREATED => __('AWB ready', 'europarcel-com'),
            self::PICKED => __('Picked up by the courier', 'europarcel-com'),
            self::TRANSIT => __('On its way', 'europarcel-com'),
            self::DELIVERY => __('Out for delivery', 'europarcel-com'),
            self::LOCKER => __('Waits for the customer', 'europarcel-com'),
            self::PROBLEM => __('With problems', 'europarcel-com'),
            self::DELIVERED => __('Delivered', 'europarcel-com'),
            self::RETURNED => __('Returned', 'europarcel-com'),
            self::LOST => __('Lost or damaged', 'europarcel-com'),
            self::EXPIRED => __('No news from the courier', 'europarcel-com'),
            self::STOPPED => __('Cancelled at the courier', 'europarcel-com'),
            self::CANCEL_ASKED => __('Cancellation requested', 'europarcel-com'),
            self::CANCELLED => __('Cancelled', 'europarcel-com'),
        );
    }

    /**
     * What the courier met, for the shop owner
     *
     * @since    2.0.0
     * @return   array    Name by eAWB status id
     */
    private static function problems() {
        return array(
            31 => __('Wrong address', 'europarcel-com'),
            33 => __('Damaged parcel', 'europarcel-com'),
            35 => __('Not delivered', 'europarcel-com'),
            36 => __('Nobody at home', 'europarcel-com'),
            37 => __('Closed on arrival', 'europarcel-com'),
            40 => __('Refused by the customer', 'europarcel-com'),
            46 => __('Not picked up in time', 'europarcel-com'),
            47 => __('Problem with the locker', 'europarcel-com'),
            48 => __('Comes back to you', 'europarcel-com'),
            49 => __('The customs ask for papers', 'europarcel-com'),
        );
    }

    /**
     * What the customer reads for a step
     *
     * @since    2.0.0
     * @param    string    $step         Step
     * @param    bool      $to_locker    Whether the parcel goes to a locker
     * @return   string
     */
    public static function customer_label($step, $to_locker = false) {
        switch ($step) {
            case self::PENDING:
            case self::CREATED:
            case self::STOPPED:
            case self::CANCEL_ASKED:
                return __('We are preparing your parcel', 'europarcel-com');
            case self::PICKED:
                return __('The courier has your parcel', 'europarcel-com');
            case self::DELIVERY:
                return $to_locker ? __('Your parcel is on its way to the locker', 'europarcel-com') : __('The courier is on the way to you', 'europarcel-com');
            case self::LOCKER:
                return $to_locker ? __('Your parcel is waiting in the locker', 'europarcel-com') : __('Your parcel is waiting for you at the courier', 'europarcel-com');
            case self::PROBLEM:
                return __('The courier could not deliver your parcel yet', 'europarcel-com');
            case self::DELIVERED:
                return __('Your parcel was delivered', 'europarcel-com');
            case self::RETURNED:
                return __('Your parcel is going back to the shop', 'europarcel-com');
            case self::LOST:
            case self::EXPIRED:
                return __('Please contact the shop about this parcel', 'europarcel-com');
        }
        return __('Your parcel is on its way', 'europarcel-com');
    }

    /**
     * Whether nothing more will happen to the parcel
     *
     * @since    2.0.0
     * @param    string    $step    Step
     * @return   bool
     */
    public static function is_final($step) {
        return in_array($step, array(self::DELIVERED, self::RETURNED, self::LOST, self::EXPIRED, self::CANCELLED), true);
    }

    /**
     * Whether the shop can still ask for the cancellation of the AWB
     *
     * @since    2.0.0
     * @param    string    $step    Step
     * @return   bool
     */
    public static function is_cancellable($step) {
        return in_array($step, array(self::PENDING, self::CREATED, self::STOPPED), true);
    }
}
