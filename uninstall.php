<?php
/**
 * Uninstall: remove the plugin's own settings option only.
 *
 * Order meta, order-item meta and coupons created by the plugin are
 * deliberately left in place, so past orders and their history are not
 * rewritten by uninstalling.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'tryv_sample_settings' );
