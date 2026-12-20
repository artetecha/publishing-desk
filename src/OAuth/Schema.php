<?php
/**
 * OAuth storage: three custom tables, created and upgraded with dbDelta.
 *
 * Times are Unix timestamps. Secrets (client secrets, codes, tokens) are
 * stored only as SHA-256 hashes.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'publishing_desk_oauth_schema';
	public const CLEANUP_HOOK   = 'publishing_desk_oauth_cleanup';

	public static function clients(): string {
		global $wpdb;
		return $wpdb->prefix . 'publishing_desk_oauth_clients';
	}

	public static function codes(): string {
		global $wpdb;
		return $wpdb->prefix . 'publishing_desk_oauth_codes';
	}

	public static function tokens(): string {
		global $wpdb;
		return $wpdb->prefix . 'publishing_desk_oauth_tokens';
	}

	/** Runs on every load; cheap unless the stored schema version is behind. */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$clients = self::clients();
		$codes   = self::codes();
		$tokens  = self::tokens();

		// dbDelta is strict about formatting: two spaces after PRIMARY KEY, one field per line.
		dbDelta(
			"CREATE TABLE $clients (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id_hash char(64) NOT NULL,
  client_id text NOT NULL,
  type varchar(10) NOT NULL,
  client_name varchar(255) NOT NULL DEFAULT '',
  redirect_uris longtext NOT NULL,
  grant_types text NOT NULL,
  token_endpoint_auth_method varchar(40) NOT NULL DEFAULT 'none',
  secret_hash char(64) DEFAULT NULL,
  application_type varchar(10) NOT NULL DEFAULT 'web',
  metadata_expires_at bigint(20) unsigned DEFAULT NULL,
  created_at bigint(20) unsigned NOT NULL,
  last_authorized_at bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_id_hash (client_id_hash),
  KEY type_created (type,created_at)
) $charset;
CREATE TABLE $codes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code_hash char(64) NOT NULL,
  client_pk bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  redirect_uri text NOT NULL,
  code_challenge varchar(128) NOT NULL,
  resource text NOT NULL,
  scope varchar(100) NOT NULL,
  created_at bigint(20) unsigned NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  used_at bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code_hash (code_hash),
  KEY user_id (user_id)
) $charset;
CREATE TABLE $tokens (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  token_hash char(64) NOT NULL,
  type varchar(10) NOT NULL,
  family_id char(32) NOT NULL,
  client_pk bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  code_id bigint(20) unsigned DEFAULT NULL,
  scope varchar(100) NOT NULL,
  resource text NOT NULL,
  created_at bigint(20) unsigned NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  last_used_at bigint(20) unsigned DEFAULT NULL,
  rotated_at bigint(20) unsigned DEFAULT NULL,
  revoked_at bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY family_id (family_id),
  KEY user_client (user_id,client_pk),
  KEY code_id (code_id)
) $charset;"
		);

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/** Used by uninstall.php. */
	public static function drop(): void {
		global $wpdb;
		foreach ( array( self::tokens(), self::codes(), self::clients() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		delete_option( self::VERSION_OPTION );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}
}
