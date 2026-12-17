<?php
/**
 * Uninstall: disconnects the shop from Camille and removes everything the plugin stored.
 * The Pinci account, its credits and the catalog on Pinci's side are not touched.
 *
 * @package CamillePersonalShopper
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/*
 * The data and the connection are shared by every copy of the plugin on the site. When another
 * copy is still installed (for example a zip uploaded under another folder name), deleting this
 * one must not disconnect the shop or erase the settings of the other.
 */
if ( class_exists( 'Camille_PS_Options', false ) ) {
	return;
}
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
foreach ( get_plugins() as $camille_ps_basename => $camille_ps_plugin ) {
	if ( WP_UNINSTALL_PLUGIN !== $camille_ps_basename && 'pinci-fashion-shopping-assistant' === ( $camille_ps_plugin['TextDomain'] ?? '' ) ) {
		return;
	}
}

if ( ! defined( 'CAMILLE_PS_SERVICE_URL' ) ) {
	define( 'CAMILLE_PS_SERVICE_URL', 'https://woo.pinci.ai' );
}
if ( ! defined( 'CAMILLE_PS_VERSION' ) ) {
	define( 'CAMILLE_PS_VERSION', '0.6.6' );
}
require_once __DIR__ . '/includes/class-camille-ps-options.php';
require_once __DIR__ . '/includes/class-camille-ps-api.php';
require_once __DIR__ . '/includes/class-camille-ps-persona.php';
require_once __DIR__ . '/includes/class-camille-ps-sales.php';
require_once __DIR__ . '/includes/class-camille-ps-sales-ref.php';
require_once __DIR__ . '/includes/class-camille-ps-sales-report.php';

// Best effort: Camille switches off for the shop and the secret stops working.
if ( Camille_PS_Options::connection() ) {
	Camille_PS_API::signed( 'POST', '/v1/shop/disconnect', null, 10 );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'camille_ps_export_page', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_export_finish', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_live_update', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_nightly_sync', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_copy_photos', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_ready_check', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_delete_customer_data', array(), 'camille-personal-shopper' );
	as_unschedule_all_actions( 'camille_ps_attribute_sale', array(), 'camille-personal-shopper' );
}
delete_option( 'camille_ps_live_queue' );
delete_option( 'camille_ps_photo_job' );
delete_option( 'camille_ps_ready_sent' );
delete_transient( 'camille_ps_nightly_checked' );
foreach ( Camille_PS_Sales_Report::PERIODS as $camille_ps_days ) {
	delete_transient( Camille_PS_Sales_Report::CACHE_PREFIX . $camille_ps_days );
}
wp_clear_scheduled_hook( 'camille_ps_refresh_status' );

// Local copy of the personal shopper's photo, in uploads/camille-personal-shopper.
Camille_PS_Persona::forget();
$camille_ps_uploads = wp_upload_dir( null, false );
if ( empty( $camille_ps_uploads['error'] ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		$wp_filesystem->rmdir( trailingslashit( $camille_ps_uploads['basedir'] ) . Camille_PS_Persona::FOLDER, true );
	}
}

// Products left out by hand, and the addresses of the photo copies kept by Camille.
delete_post_meta_by_key( '_camille_ps_excluded' );
delete_post_meta_by_key( '_camille_ps_photo' );
delete_post_meta_by_key( '_camille_ps_photo_failed' );

// Hidden sales meta of the orders, in the posts table and in the WooCommerce order tables.
foreach ( array( Camille_PS_Sales::META, Camille_PS_Sales::META_TYPE, Camille_PS_Sales_Ref::META ) as $camille_ps_meta_key ) {
	delete_post_meta_by_key( $camille_ps_meta_key );
}
global $wpdb;
$camille_ps_orders_meta = $wpdb->prefix . 'wc_orders_meta';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $camille_ps_orders_meta ) ) === $camille_ps_orders_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$camille_ps_orders_meta} WHERE meta_key IN (%s, %s, %s)", Camille_PS_Sales::META, Camille_PS_Sales::META_TYPE, Camille_PS_Sales_Ref::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
delete_metadata( 'user', 0, 'camille_ps_preview', '', true );
delete_metadata( 'user', 0, 'camille_ps_admin_language', '', true );

foreach ( array( Camille_PS_Options::CONNECTION, Camille_PS_Options::PENDING, Camille_PS_Options::SETTINGS, Camille_PS_Options::SYNC, Camille_PS_Options::BILLING, Camille_PS_Options::WIDGET_KEY, Camille_PS_Options::FILTERS, Camille_PS_API::STATUS_CACHE ) as $camille_ps_option ) {
	delete_option( $camille_ps_option );
}
