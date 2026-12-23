<?php

/**
 * EuroParcel Constants Handler
 *
 * Defines constants and configuration arrays for EuroParcel shipping services.
 * Manages carrier mappings, service IDs, and available shipping options
 * for both standard delivery and locker services.
 *
 * @link       https://eawb.ro
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

namespace EuroparcelComWCShipping;
if (!defined('ABSPATH')) {
    exit;
}

/**
 * EuroParcel Constants Class
 *
 * Provides static methods for retrieving carrier service configurations
 * and mappings. Handles the translation and organization of available
 * shipping services for both admin configuration and API requests.
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Constants {

	/**
	 * Get available shipping services
	 *
	 * Returns an array of all available shipping services with their
	 * display names. Includes both standard delivery and locker services.
	 * All strings are internationalized for translation support.
	 *
	 * @since    1.0.9
	 * @return   array    Array of service keys and their translated display names
	 */
	public static function getAvailableServices() {
		return [
			'cargus_national' => __('Cargus - Delivery to address', 'europarcel-com'),
			'dpd_standard' => __('DPD - Delivery to address', 'europarcel-com'),
			'fan_courier' => __('Fan Courier - Delivery to address', 'europarcel-com'),
			'gls_national' => __('GLS - Delivery to address', 'europarcel-com'),
			'sameday' => __('Sameday - Delivery to address', 'europarcel-com'),
            'dsc' => __('Dragon Star - Delivery to address', 'europarcel-com'),
            'fedex' => __('FedEx - Delivery to address', 'europarcel-com'),
			'bookurier' => __('Bookurier - Delivery to address', 'europarcel-com'),
			'easybox' => __('Sameday EasyBox - Delivery to locker', 'europarcel-com'),
			'fanbox' => __('Fan Courier FANbox - Delivery to locker', 'europarcel-com'),
			'dpdbox' => __('DPD Box - Delivery to locker', 'europarcel-com'),
		];
	}
	/**
	 * Get service settings configuration
	 *
	 * Converts an array of service keys into complete carrier configuration
	 * arrays with carrier IDs and service IDs for API requests.
	 * 
	 * Service ID meanings:
	 * - 1: Standard delivery (home to home)
	 * - 2: Locker delivery (home to locker)
	 *
	 * @since    1.0.9
	 * @param    array|string    $services    Array of service keys to convert (or string for backward compatibility)
	 * @return   array    Array of carrier configuration arrays
	 */
	public static function getSettingsServices($services) {
		// Handle non-array input for backward compatibility
		if (!is_array($services)) {
			if (empty($services)) {
				return [];
			}
			// Convert string to array
			$services = [$services];
		}

		$carrier_settings = self::carrier_settings_table();

		$service_configurations = [];
		foreach ($services as $service) {
			if (isset($carrier_settings[$service])) {
				$service_configurations[] = $carrier_settings[$service];
			}
		}

		return $service_configurations;
	}

	/**
	 * Get the display name for a carrier ID
	 *
	 * Returns the carrier display name for a given carrier ID. Used by the
	 * admin order view to label shipping lines without relying on stored names.
	 * Brand names are returned verbatim (not translated) and are sourced from
	 * the same table as getSettingsServices() so the two never drift.
	 *
	 * @since    1.1.1
	 * @param    int    $carrier_id    Numeric carrier ID
	 * @return   string    Carrier brand name, or empty string if unknown
	 */
	public static function get_carrier_name($carrier_id) {
		$carrier_id = (int) $carrier_id;
		foreach (self::carrier_settings_table() as $entry) {
			if ((int) $entry['carrier_id'] === $carrier_id) {
				return $entry['name'];
			}
		}
		return '';
	}

	/**
	 * Every courier an AWB can be made with: name, logo and locker network
	 *
	 * @since    2.0.0
	 * @return   array    carrier_id => ['name', 'logo' => image URL, 'locker' => locker network name or '']
	 */
	public static function get_carriers() {
		$carriers = [
			1  => ['name' => 'Cargus', 'logo' => 'cargus', 'locker' => 'Cargus Ship & Go'],
			2  => ['name' => 'DPD', 'logo' => 'dpd', 'locker' => 'DPD Box'],
			3  => ['name' => 'FAN Courier', 'logo' => 'fan-courier', 'locker' => 'FANbox'],
			4  => ['name' => 'GLS', 'logo' => 'gls', 'locker' => 'GLS Locker'],
			6  => ['name' => 'Sameday', 'logo' => 'sameday', 'locker' => 'easybox'],
			10 => ['name' => 'DHL Express', 'logo' => 'dhl', 'locker' => ''],
			14 => ['name' => 'Dragon Star', 'logo' => 'dragon-star', 'locker' => ''],
			16 => ['name' => 'Bookurier', 'logo' => 'bookurier', 'locker' => ''],
			28 => ['name' => 'Geniki Taxydromiki', 'logo' => 'taxydromiki', 'locker' => ''],
			58 => ['name' => 'UPS', 'logo' => 'ups', 'locker' => ''],
			78 => ['name' => 'FedEx', 'logo' => 'fedex', 'locker' => ''],
		];
		foreach ($carriers as $carrier_id => $carrier) {
			$carriers[$carrier_id]['logo'] = plugins_url('assets/images/' . $carrier['logo'] . '-200.webp', EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php');
		}
		return $carriers;
	}

	/**
	 * Locker network logos by carrier ID (DPD Box has no own logo, so DPD)
	 *
	 * @since    1.5.0
	 * @param    string    $ext    Image format: webp, or png for emails
	 * @return   array    carrier_id => ['url' => absolute image URL, 'name' => network name]
	 */
	public static function get_locker_logos($ext = 'webp') {
		$logos = [
			6 => ['file' => 'easybox-200.' . $ext, 'name' => 'easybox'],
			3 => ['file' => 'fanbox-200.' . $ext, 'name' => 'FANbox'],
			2 => ['file' => 'dpd-200.' . $ext, 'name' => 'DPD'],
		];
		foreach ($logos as $carrier_id => $logo) {
			$logos[$carrier_id] = [
				'url' => plugins_url('assets/images/' . $logo['file'], EUROPARCELCOM_WC_ROOT_PATH . '/europarcel-com.php'),
				'name' => $logo['name'],
			];
		}
		return $logos;
	}

	/**
	 * Locker network logo for a carrier ID
	 *
	 * @since    1.5.0
	 * @param    int       $carrier_id    Numeric carrier ID
	 * @param    string    $ext           Image format: webp, or png for emails
	 * @return   array|null    ['url', 'name'] or null for an unknown network
	 */
	public static function get_locker_logo($carrier_id, $ext = 'webp') {
		return self::get_locker_logos($ext)[(int) $carrier_id] ?? null;
	}

	/**
	 * Canonical carrier + service configuration table.
	 *
	 * Single source of truth keyed by service slug. Each entry carries the
	 * carrier_id, service_id (1 = home, 2 = locker), and the carrier brand
	 * name — so adding a new carrier or renaming one is a one-line edit here.
	 *
	 * @since    1.1.1
	 * @return   array
	 */
	private static function carrier_settings_table() {
		return [
			'cargus_national' => ['carrier' => 'cargus_national', 'carrier_id' => 1,  'service_id' => 1, 'name' => 'Cargus'],
			'dpd_standard'    => ['carrier' => 'dpd_standard',    'carrier_id' => 2,  'service_id' => 1, 'name' => 'DPD'],
			'fan_courier'     => ['carrier' => 'fan_courier',     'carrier_id' => 3,  'service_id' => 1, 'name' => 'FAN Courier'],
			'gls_national'    => ['carrier' => 'gls_national',    'carrier_id' => 4,  'service_id' => 1, 'name' => 'GLS'],
			'sameday'         => ['carrier' => 'sameday',         'carrier_id' => 6,  'service_id' => 1, 'name' => 'Sameday'],
			'dsc'             => ['carrier' => 'dsc',             'carrier_id' => 14, 'service_id' => 1, 'name' => 'Dragon Star'],
			'fedex'           => ['carrier' => 'fedex',           'carrier_id' => 78, 'service_id' => 1, 'name' => 'FedEx'],
			'bookurier'       => ['carrier' => 'bookurier',       'carrier_id' => 16, 'service_id' => 1, 'name' => 'Bookurier'],
			'easybox'         => ['carrier' => 'easybox',         'carrier_id' => 6,  'service_id' => 2, 'name' => 'Sameday'],
			'fanbox'          => ['carrier' => 'fanbox',          'carrier_id' => 3,  'service_id' => 2, 'name' => 'FAN Courier'],
			'dpdbox'          => ['carrier' => 'dpdbox',          'carrier_id' => 2,  'service_id' => 2, 'name' => 'DPD'],
		];
	}

}
