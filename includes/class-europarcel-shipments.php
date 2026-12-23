<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The shipments of the shop: one row for each AWB, linked to its WooCommerce order
 *
 * Holds no personal data: the recipient stays on the order, here are only the AWB,
 * the courier, the price and where the parcel is.
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Shipments Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table: its name is a constant of the plugin, every value goes through prepare().
class EuroParcelComWC_Shipments {

    const DB_VERSION = '2';
    const SALT_OPTION = 'europarcelcomwc_key_salt';
    const DB_OPTION = 'europarcelcomwc_db_version';

    /**
     * Table name
     *
     * @since    2.0.0
     * @return   string
     */
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'europarcelcomwc_shipments';
    }

    /**
     * Create or update the table when the plugin's version of it changed
     *
     * @since    2.0.0
     */
    public static function maybe_create_table() {
        if (get_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            eawb_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            awb varchar(64) NOT NULL DEFAULT '',
            source varchar(10) NOT NULL DEFAULT 'shop',
            carrier_id int(10) unsigned NOT NULL DEFAULT 0,
            carrier_name varchar(60) NOT NULL DEFAULT '',
            service_id int(10) unsigned NOT NULL DEFAULT 0,
            locker varchar(255) NOT NULL DEFAULT '',
            price decimal(12,2) DEFAULT NULL,
            cod_amount decimal(12,2) DEFAULT NULL,
            cod_state varchar(24) NOT NULL DEFAULT '',
            payout_id bigint(20) unsigned NOT NULL DEFAULT 0,
            buyer_paid decimal(12,2) DEFAULT NULL,
            step varchar(20) NOT NULL DEFAULT 'created',
            status_id int(10) unsigned NOT NULL DEFAULT 1,
            status_text varchar(255) NOT NULL DEFAULT '',
            status_at datetime DEFAULT NULL,
            is_final tinyint(1) NOT NULL DEFAULT 0,
            track_url varchar(255) NOT NULL DEFAULT '',
            pickup_date date DEFAULT NULL,
            delivery_date date DEFAULT NULL,
            history longtext DEFAULT NULL,
            fulfillment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            needs_print tinyint(1) NOT NULL DEFAULT 1,
            order_hash char(32) NOT NULL DEFAULT '',
            notified varchar(100) NOT NULL DEFAULT '',
            printed_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            synced_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY awb (awb),
            KEY eawb_order_id (eawb_order_id),
            KEY open_rows (is_final,synced_at),
            KEY step (step),
            KEY created_at (created_at)
        ) {$wpdb->get_charset_collate()};");
        // Tried again at the next request when the database refused it
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            update_option(self::DB_OPTION, self::DB_VERSION);
        }
    }

    /**
     * Random part of the keys of the requests: a table made again counts from 1, and its keys must not repeat the old ones
     *
     * @since    2.0.0
     * @return   string
     */
    public static function salt() {
        $salt = (string) get_option(self::SALT_OPTION, '');
        if ($salt === '') {
            $salt = wp_generate_password(12, false);
            update_option(self::SALT_OPTION, $salt, false);
        }
        return $salt;
    }

    /**
     * Add a shipment
     *
     * @since    2.0.0
     * @param    array    $data    Column => value
     * @return   array|null    The saved shipment
     */
    public static function insert($data) {
        global $wpdb;
        $data = array_merge(array('created_at' => current_time('mysql', true), 'created_by' => get_current_user_id()), self::to_row($data));
        if (!$wpdb->insert(self::table(), $data)) {
            EuroParcelComWC_Api::log('error', 'Shipment not saved for order ' . $data['order_id'] . ': ' . $wpdb->last_error);
            return null;
        }
        return self::find((int) $wpdb->insert_id);
    }

    /**
     * Change a shipment
     *
     * @since    2.0.0
     * @param    int      $id      Shipment id
     * @param    array    $data    Column => value
     * @return   array|null    The shipment after the change
     */
    public static function update($id, $data) {
        global $wpdb;
        $wpdb->update(self::table(), self::to_row($data), array('id' => (int) $id));
        return self::find($id);
    }

    /**
     * Change a shipment only if nobody else moved it meanwhile, so what follows a new step happens once
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment as it was read
     * @param    array    $data        Column => value
     * @return   bool     Whether this request made the change
     */
    public static function move($shipment, $data) {
        global $wpdb;
        return (bool) $wpdb->update(self::table(), self::to_row($data), array('id' => $shipment['id'], 'step' => $shipment['step'], 'awb' => $shipment['awb']));
    }

    /**
     * Forget a shipment (only the link kept in the shop, the AWB itself is not touched)
     *
     * @since    2.0.0
     * @param    int    $id    Shipment id
     */
    public static function delete($id) {
        global $wpdb;
        $wpdb->delete(self::table(), array('id' => (int) $id));
    }

    /**
     * Forget the shipments of an order that was deleted for good
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     */
    public static function delete_for_order($order_id) {
        global $wpdb;
        $wpdb->delete(self::table(), array('order_id' => (int) $order_id));
    }

    /**
     * One shipment
     *
     * @since    2.0.0
     * @param    int    $id    Shipment id
     * @return   array|null
     */
    public static function find($id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $id), ARRAY_A);
        return $row ? self::from_row($row) : null;
    }

    /**
     * Shipments of an order, newest first
     *
     * @since    2.0.0
     * @param    int    $order_id    Order id
     * @return   array
     */
    public static function for_order($order_id) {
        $all = self::for_orders(array($order_id));
        return isset($all[(int) $order_id]) ? $all[(int) $order_id] : array();
    }

    /**
     * Shipments of several orders in one query, newest first
     *
     * @since    2.0.0
     * @param    array    $order_ids    Order ids
     * @return   array    order id => list of shipments
     */
    public static function for_orders($order_ids) {
        global $wpdb;
        $order_ids = array_values(array_unique(array_filter(array_map('absint', (array) $order_ids))));
        if (!$order_ids) {
            return array();
        }
        $marks = implode(',', array_fill(0, count($order_ids), '%d'));
        $found = array();
        foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE order_id IN ($marks) ORDER BY id DESC", array_merge(array(self::table()), $order_ids)), ARRAY_A) as $row) {
            $found[(int) $row['order_id']][] = self::from_row($row);
        }
        return $found;
    }

    /**
     * Which of some orders have an AWB that stands
     *
     * @since    2.0.0
     * @param    array    $order_ids    Order ids
     * @return   array    Order ids
     */
    public static function with_awb($order_ids) {
        global $wpdb;
        $found = array();
        foreach (array_chunk(array_values(array_unique(array_filter(array_map('absint', (array) $order_ids)))), 500) as $part) {
            $marks = implode(',', array_fill(0, count($part), '%d'));
            $found = array_merge($found, $wpdb->get_col($wpdb->prepare("SELECT DISTINCT order_id FROM %i WHERE step <> %s AND order_id IN ($marks)", array_merge(array(self::table(), EuroParcelComWC_Status::CANCELLED), $part))));
        }
        return array_map('intval', $found);
    }

    /**
     * Several shipments by id
     *
     * @since    2.0.0
     * @param    array    $ids    Shipment ids
     * @return   array
     */
    public static function find_many($ids) {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) $ids))));
        if (!$ids) {
            return array();
        }
        $marks = implode(',', array_fill(0, count($ids), '%d'));
        return array_map(array(__CLASS__, 'from_row'), $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE id IN ($marks) ORDER BY id", array_merge(array(self::table()), $ids)), ARRAY_A));
    }

    /**
     * The shipment that has an AWB, if the shop already follows it
     *
     * @since    2.0.0
     * @param    string    $awb    AWB number
     * @return   array|null
     */
    public static function find_by_awb($awb) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE awb = %s ORDER BY id DESC LIMIT 1', self::table(), $awb), ARRAY_A);
        return $row ? self::from_row($row) : null;
    }

    /**
     * Whether one of the eAWB orders is already linked to a shop order
     *
     * @since    2.0.0
     * @param    array    $eawb_order_ids    eAWB order ids
     * @return   array    The linked ones
     */
    public static function linked_eawb_orders($eawb_order_ids) {
        global $wpdb;
        $eawb_order_ids = array_values(array_filter(array_map('absint', (array) $eawb_order_ids)));
        if (!$eawb_order_ids) {
            return array();
        }
        $marks = implode(',', array_fill(0, count($eawb_order_ids), '%d'));
        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT eawb_order_id FROM %i WHERE eawb_order_id IN ($marks)", array_merge(array(self::table()), $eawb_order_ids))));
    }

    /**
     * Shipments that are still moving and were not checked lately; one dropped by the courier is not followed forever
     *
     * @since    2.0.0
     * @param    int    $limit      Most rows
     * @param    int    $seconds    Not checked in the last seconds
     * @return   array
     */
    public static function to_sync($limit, $seconds) {
        global $wpdb;
        $before = gmdate('Y-m-d H:i:s', time() - $seconds);
        return array_map(array(__CLASS__, 'from_row'), $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE is_final = 0 AND (synced_at IS NULL OR synced_at < %s) AND NOT (step = %s AND created_at < %s) ORDER BY synced_at IS NOT NULL, synced_at LIMIT %d', self::table(), $before, EuroParcelComWC_Status::STOPPED, gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS), $limit), ARRAY_A));
    }

    /**
     * Whether any shipment is still moving
     *
     * @since    2.0.0
     * @return   bool
     */
    public static function has_open() {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE is_final = 0 LIMIT 1', self::table()));
    }

    /**
     * A page of shipments for the shipments screen
     *
     * @since    2.0.0
     * @param    array    $args    steps, search (part of an AWB), order_ids (orders that fit the search too), page, per_page
     * @return   array    items, total
     */
    public static function query($args) {
        global $wpdb;
        $where = array('1 = 1');
        $values = array(self::table());
        if (!empty($args['steps'])) {
            $where[] = 'step IN (' . implode(',', array_fill(0, count($args['steps']), '%s')) . ')';
            $values = array_merge($values, array_values($args['steps']));
        }
        $search = isset($args['search']) ? trim((string) $args['search']) : '';
        if ($search !== '') {
            $order_ids = array_map('absint', empty($args['order_ids']) ? array(0) : $args['order_ids']);
            $where[] = '(awb LIKE %s OR order_id IN (' . implode(',', array_fill(0, count($order_ids), '%d')) . '))';
            $values[] = '%' . $wpdb->esc_like($search) . '%';
            $values = array_merge($values, $order_ids);
        }
        $where = implode(' AND ', $where);
        $per_page = min(100, max(1, (int) $args['per_page']));
        $offset = (max(1, (int) $args['page']) - 1) * $per_page;
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE $where", $values));
        $items = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($values, array($per_page, $offset))), ARRAY_A);
        return array('items' => array_map(array(__CLASS__, 'from_row'), $items), 'total' => $total);
    }

    /**
     * Shipments that fit some conditions, for the screens that sum them up
     *
     * @since    2.0.0
     * @param    array     $where    SQL condition with %s or %d => its value (or list of values)
     * @param    int       $limit    Most rows
     * @param    string    $order    id DESC or id ASC
     * @return   array
     */
    public static function where($where, $limit = 500, $order = 'id DESC') {
        global $wpdb;
        $values = array(self::table());
        foreach ($where as $value) {
            $values = array_merge($values, array_values((array) $value));
        }
        $values[] = (int) $limit;
        $conditions = implode(' AND ', array_keys($where));
        $order = $order === 'id ASC' ? 'id ASC' : 'id DESC';
        return array_map(array(__CLASS__, 'from_row'), $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE $conditions ORDER BY $order LIMIT %d", $values), ARRAY_A));
    }

    /**
     * Condition for a list of values, for where()
     *
     * @since    2.0.0
     * @param    string    $column    Column of the table
     * @param    array     $values    Values
     * @param    bool      $in        In the list, or out of it
     * @return   string
     */
    public static function in($column, $values, $in = true) {
        return $column . ($in ? ' IN (' : ' NOT IN (') . implode(',', array_fill(0, count($values), '%s')) . ')';
    }

    /**
     * How many shipments are at each step
     *
     * @since    2.0.0
     * @return   array    step => count
     */
    public static function counts() {
        global $wpdb;
        $counts = array();
        foreach ($wpdb->get_results($wpdb->prepare('SELECT step, COUNT(*) AS n FROM %i GROUP BY step', self::table()), ARRAY_A) as $row) {
            $counts[$row['step']] = (int) $row['n'];
        }
        return $counts;
    }

    /**
     * Whether a shipment still stands (an order with one is not shipped twice by mistake)
     *
     * @since    2.0.0
     * @param    array    $shipment    Shipment
     * @return   bool
     */
    public static function is_active($shipment) {
        return !in_array($shipment['step'], array(EuroParcelComWC_Status::CANCELLED), true);
    }

    /**
     * Values as the table keeps them
     *
     * @since    2.0.0
     * @param    array    $data    Column => value
     * @return   array
     */
    private static function to_row($data) {
        if (isset($data['history'])) {
            $data['history'] = wp_json_encode($data['history']);
        }
        foreach (array('status_text', 'locker') as $text) {
            if (isset($data[$text])) {
                $data[$text] = mb_substr($data[$text], 0, 255);
            }
        }
        unset($data['to_locker']);
        if (isset($data['step'])) {
            $data['is_final'] = EuroParcelComWC_Status::is_final($data['step']) ? 1 : 0;
        }
        return $data;
    }

    /**
     * Values as the code uses them
     *
     * @since    2.0.0
     * @param    array    $row    Table row
     * @return   array
     */
    private static function from_row($row) {
        foreach (array('id', 'order_id', 'eawb_order_id', 'carrier_id', 'service_id', 'status_id', 'fulfillment_id', 'created_by', 'payout_id') as $column) {
            $row[$column] = (int) $row[$column];
        }
        $row['is_final'] = (bool) $row['is_final'];
        $row['needs_print'] = (bool) $row['needs_print'];
        $row['to_locker'] = in_array($row['service_id'], array(2, 4), true);
        $row['price'] = $row['price'] === null ? null : (float) $row['price'];
        $row['cod_amount'] = $row['cod_amount'] === null ? null : (float) $row['cod_amount'];
        $row['buyer_paid'] = $row['buyer_paid'] === null ? null : (float) $row['buyer_paid'];
        $history = json_decode((string) $row['history'], true);
        $row['history'] = is_array($history) ? $history : array();
        return $row;
    }
}
