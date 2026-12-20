<?php
/**
 * Runs when the plugin is deleted from WordPress: removes the OAuth tables
 * (clients, codes and tokens) and their schema version.
 * The editorial guidelines option is kept.
 *
 * Posts, images and their metadata stay: they belong to the site.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'tokens', 'codes', 'clients' ) as $table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'publishing_desk_oauth_' . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange
}

delete_option( 'publishing_desk_oauth_schema' );
wp_clear_scheduled_hook( 'publishing_desk_oauth_cleanup' );
