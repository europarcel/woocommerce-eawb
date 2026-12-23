<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * When an order placed now arrives
 *
 * Counts the days the shop needs, then the days on the road, only on days when
 * the shop and the couriers work.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Estimate {

    /**
     * Days between which an order placed now arrives
     *
     * The first day counts for the shop only when the order comes before the hour in the settings. The parcel
     * leaves after the days of preparation, on a day when couriers work, and travels the days in the settings.
     *
     * @since    2.0.0
     * @param    int|null    $now         Moment of the order, null for now
     * @param    array       $settings    Settings that are not saved yet
     * @return   array       from and to (Y-m-d), text
     */
    public static function range($now = null, $settings = array()) {
        $settings = array_merge(EuroParcelComWC_Settings::all(), (array) $settings);
        $saturday = !empty($settings['works_saturday']);
        $day = (new DateTimeImmutable('@' . ($now === null ? time() : (int) $now)))->setTimezone(wp_timezone());
        $is_late = $day->format('H:i') >= (string) $settings['cutoff'];
        $day = $day->setTime(12, 0);
        if ($is_late || !self::is_workday($day, $saturday)) {
            $day = self::after($day, 1, $saturday);
        }
        $day = self::after($day, (int) $settings['prep_days'], $saturday);
        // A parcel ready on Saturday waits for the courier until Monday
        if (!self::is_workday($day)) {
            $day = self::after($day, 1);
        }
        list($from, $to) = self::road($day, $settings);
        return array('from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'text' => self::text($from, $to));
    }

    /**
     * Days between which a parcel arrives
     *
     * @since    2.0.0
     * @param    DateTimeImmutable    $day         Day on which the courier takes it
     * @param    array                $settings    Settings: transit_min, transit_max
     * @return   DateTimeImmutable[]    First and last day
     */
    private static function road($day, $settings) {
        $least = max(1, (int) $settings['transit_min']);
        $days = array(self::after($day, $least), self::after($day, max($least, (int) $settings['transit_max'])));
        /**
         * Filters the days between which a parcel arrives.
         *
         * @since 2.0.0
         * @param array $days     First and last day, as DateTimeImmutable.
         * @param array $settings Settings: prep_days, cutoff, transit_min, transit_max, works_saturday.
         */
        return apply_filters('europarcelcomwc_delivery_range', $days, $settings);
    }

    /**
     * The days on which an order arrives, while they can still come true
     *
     * Until the courier takes the parcel, they are the days the customer saw when they ordered. After that they are
     * counted from the day it left, which can be another one than planned.
     *
     * @since    2.0.0
     * @param    WC_Order    $order       Order that goes to an address in Romania
     * @param    string      $taken_at    UTC moment when the courier took the parcel, empty when it did not
     * @param    bool        $is_moving   The parcel is on its way since at least one day, so it can also arrive today
     * @return   string      Empty when the shop does not say the days or they have passed
     */
    public static function promised($order, $taken_at = '', $is_moving = false) {
        if (!EuroParcelComWC_Settings::get('buyer_estimate') || !$order->get_date_created()) {
            return '';
        }
        $settings = EuroParcelComWC_Settings::all();
        $today = (new DateTimeImmutable('now', wp_timezone()))->setTime(12, 0);
        if ($taken_at !== '') {
            list($from, $to) = self::road((new DateTimeImmutable($taken_at, new DateTimeZone('UTC')))->setTimezone(wp_timezone())->setTime(12, 0), $settings);
            $least = $is_moving ? $today : $today->modify('+1 day');
        } else {
            $days = self::range(self::starts_at($order));
            $from = new DateTimeImmutable($days['from'] . ' 12:00:00', wp_timezone());
            $to = new DateTimeImmutable($days['to'] . ' 12:00:00', wp_timezone());
            // It leaves today at the soonest
            $least = self::road($today, $settings)[0];
        }
        // The days that have passed are not said
        $from = max($from, $least);
        return $from <= $to ? self::text($from, $to) : '';
    }

    /**
     * Moment from which the days of an order are counted: the payment, when the shop waited for it
     *
     * @since    2.0.0
     * @param    WC_Order    $order    Order
     * @return   int         Timestamp
     */
    private static function starts_at($order) {
        $created = $order->get_date_created()->getTimestamp();
        // An order paid at delivery gets this date when it is completed
        $paid = EuroParcelComWC_Draft::is_cod($order) ? null : $order->get_date_paid();
        return $paid ? max($created, $paid->getTimestamp()) : $created;
    }

    /**
     * The days as something to be read under a delivery method
     *
     * @since    2.0.0
     * @param    string    $days    Text of the days
     * @return   string
     */
    public static function arrives($days) {
        /* translators: %s: days, like "Monday 28 - Tuesday 29 Dec" */
        return sprintf(__('Arrives %s', 'europarcel-com'), $days);
    }

    /**
     * The same as a whole sentence. The short name of a month can end with a dot of its own, like "29 dec."
     *
     * @since    2.0.0
     * @param    string    $days    Text of the days
     * @return   string
     */
    public static function sentence($days) {
        return rtrim(self::arrives($days), '.') . '.';
    }

    /**
     * Until when the answer of range() stays the same, for pages kept in a cache
     *
     * @since    2.0.0
     * @return   int    Timestamp
     */
    public static function until() {
        $now = new DateTimeImmutable('now', wp_timezone());
        list($hour, $minute) = array_map('intval', explode(':', (string) EuroParcelComWC_Settings::get('cutoff') . ':0'));
        $cutoff = $now->setTime($hour, $minute);
        return ($now < $cutoff ? $cutoff : $now->setTime(0, 0)->modify('+1 day'))->getTimestamp();
    }

    /**
     * Two days as people say them, like "Monday 28 - Tuesday 29 Dec"
     *
     * @since    2.0.0
     * @param    DateTimeInterface    $from    First day
     * @param    DateTimeInterface    $to      Last day
     * @return   string
     */
    private static function text($from, $to) {
        /* translators: day without the month in an interval, see https://www.php.net/date */
        $short = _x('l j', 'day of delivery', 'europarcel-com');
        /* translators: day with the month, see https://www.php.net/date */
        $long = _x('l j M', 'day of delivery', 'europarcel-com');
        $last = wp_date($long, $to->getTimestamp());
        if ($from->format('Y-m-d') === $to->format('Y-m-d')) {
            return $last;
        }
        // The spaces inside a day do not break, so a day is never split between two lines
        $first = wp_date($from->format('Y-m') === $to->format('Y-m') ? $short : $long, $from->getTimestamp());
        return str_replace(' ', "\u{00A0}", $first) . "\u{00A0}– " . str_replace(' ', "\u{00A0}", $last);
    }

    /**
     * The day that comes after some working days
     *
     * @since    2.0.0
     * @param    DateTimeImmutable    $day         First day, not counted
     * @param    int                  $days        Working days
     * @param    bool                 $saturday    Whether Saturday is one of them
     * @return   DateTimeImmutable
     */
    private static function after($day, $days, $saturday = false) {
        for ($steps = 0; $days > 0 && $steps < 90; $steps++) {
            $day = $day->modify('+1 day');
            $days -= self::is_workday($day, $saturday) ? 1 : 0;
        }
        return $day;
    }

    /**
     * Working days between two moments, for a parcel that travels for too long
     *
     * @since    2.0.0
     * @param    string    $since    UTC moment, Y-m-d H:i:s
     * @return   int
     */
    public static function workdays_since($since) {
        $day = (new DateTimeImmutable($since, new DateTimeZone('UTC')))->setTimezone(wp_timezone())->setTime(12, 0);
        $today = (new DateTimeImmutable('now', wp_timezone()))->setTime(12, 0);
        $days = 0;
        for ($steps = 0; $day < $today && $steps < 90; $steps++) {
            $day = $day->modify('+1 day');
            $days += self::is_workday($day) ? 1 : 0;
        }
        return $days;
    }

    /**
     * Whether people work on a day
     *
     * @since    2.0.0
     * @param    DateTimeInterface    $day         Day
     * @param    bool                 $saturday    Whether Saturday is a working day
     * @return   bool
     */
    private static function is_workday($day, $saturday = false) {
        $weekday = (int) $day->format('N');
        return $weekday < ($saturday ? 7 : 6) && !in_array($day->format('Y-m-d'), self::holidays((int) $day->format('Y')), true);
    }

    /**
     * Legal holidays of Romania in a year
     *
     * @since    2.0.0
     * @param    int    $year    Year
     * @return   string[]    Y-m-d
     */
    public static function holidays($year) {
        static $known = array();
        if (isset($known[$year])) {
            return $known[$year];
        }
        $days = array();
        foreach (array('01-01', '01-02', '01-06', '01-07', '01-24', '05-01', '06-01', '08-15', '11-30', '12-01', '12-25', '12-26') as $day) {
            $days[] = $year . '-' . $day;
        }
        // Good Friday, Easter, Easter Monday, Pentecost and its Monday
        $easter = self::orthodox_easter($year);
        foreach (array(-2, 0, 1, 49, 50) as $offset) {
            $days[] = $easter->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        }
        /**
         * Filters the days without deliveries. Add the days when the shop is closed.
         *
         * @since 2.0.0
         * @param string[] $days Days, Y-m-d.
         * @param int      $year Year.
         */
        $known[$year] = array_values(array_unique((array) apply_filters('europarcelcomwc_holidays', $days, $year)));
        return $known[$year];
    }

    /**
     * Orthodox Easter: found in the Julian calendar (Meeus), then moved 13 days, right between 1900 and 2099
     *
     * @since    2.0.0
     * @param    int    $year    Year
     * @return   DateTimeImmutable
     */
    private static function orthodox_easter($year) {
        $d = (19 * ($year % 19) + 15) % 30;
        $e = (2 * ($year % 4) + 4 * ($year % 7) - $d + 34) % 7;
        $sum = $d + $e + 114;
        return (new DateTimeImmutable(sprintf('%d-%02d-%02d 12:00:00', $year, intdiv($sum, 31), $sum % 31 + 1), wp_timezone()))->modify('+13 days');
    }
}
