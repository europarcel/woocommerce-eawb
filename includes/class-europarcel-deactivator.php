<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fired during plugin deactivation
 *
 * @link       https://europarcel.com
 * @since      1.0.9
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @since      1.0.9
 * @package    Europarcel
 * @subpackage Europarcel/includes
 * @author     EuroParcel <cs@europarcel.com>
 */
class EuroParcelComWC_Deactivator {

	/**
	 * Plugin deactivation handler
	 *
	 * Stops the background checks. The settings and the list of AWBs stay.
	 *
	 * @since    1.0.9
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			if ( class_exists( 'EuroParcelComWC_Queue' ) && class_exists( 'EuroParcelComWC_Awb' ) ) {
				EuroParcelComWC_Queue::pause();
			}
			as_unschedule_all_actions( '', array(), 'europarcel-com' );
		}
		// Turned on again, the plugin looks at once for parcels to follow and for AWBs that waited
		delete_transient( 'europarcelcomwc_resumed' );
	}

}
