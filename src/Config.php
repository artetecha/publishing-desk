<?php
/**
 * Runtime configuration.
 *
 * Every setting can come from a PHP constant (wp-config.php) or from an
 * environment variable of the same name, which suits container platforms
 * where secrets are injected as variables. The `publishing_desk_config`
 * filter has the last word.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk;

defined( 'ABSPATH' ) || exit;

final class Config {

	private const DEFAULTS = array(
		// Never let an agent make content live unless the site owner opts in.
		'PUBLISHING_DESK_ALLOW_PUBLISH'              => false,
		// Scheduling still needs the publish_posts capability.
		'PUBLISHING_DESK_ALLOW_SCHEDULE'             => true,
		'PUBLISHING_DESK_IMAGE_PROVIDER'             => 'openrouter',
		'PUBLISHING_DESK_IMAGE_MODEL'                => 'google/gemini-2.5-flash-image',
		'PUBLISHING_DESK_OPENROUTER_API_KEY'         => '',
		// webp, jpeg or original.
		'PUBLISHING_DESK_IMAGE_FORMAT'               => 'webp',
		'PUBLISHING_DESK_IMAGE_MAX_WIDTH'            => 2048,
		'PUBLISHING_DESK_IMAGE_QUALITY'              => 82,
		// Print <meta name="description"> from the excerpt when no SEO plugin does.
		'PUBLISHING_DESK_META_DESCRIPTION'           => true,
		// OAuth: Dynamic Client Registration, for clients that predate Client ID Metadata Documents.
		'PUBLISHING_DESK_OAUTH_DCR'                  => true,
		// OAuth token lifetimes, in seconds.
		'PUBLISHING_DESK_OAUTH_ACCESS_TTL'           => 3600,
		'PUBLISHING_DESK_OAUTH_REFRESH_TTL'          => 2592000,
		// OAuth: when not empty, only clients from these hosts may be authorised (array, or a comma-separated string).
		'PUBLISHING_DESK_OAUTH_TRUSTED_CLIENT_HOSTS' => '',
		// Treat X-Forwarded-Proto: https as HTTPS on the OAuth endpoints. Only behind a proxy that always sets it.
		'PUBLISHING_DESK_TRUST_FORWARDED_PROTO'      => false,
	);

	private static ?array $values = null;

	public static function get( string $key ) {
		if ( null === self::$values ) {
			$values = array();
			foreach ( self::DEFAULTS as $name => $default ) {
				$values[ $name ] = self::read( $name, $default );
			}
			/**
			 * Filters the Publishing Desk configuration.
			 *
			 * @param array $values Setting name => value.
			 */
			self::$values = (array) apply_filters( 'publishing_desk_config', $values );
		}

		return self::$values[ $key ] ?? null;
	}

	public static function flag( string $key ): bool {
		return (bool) filter_var( self::get( $key ), FILTER_VALIDATE_BOOLEAN );
	}

	/** Used by tests. */
	public static function reset(): void {
		self::$values = null;
	}

	private static function read( string $name, $default ) {
		if ( defined( $name ) ) {
			return constant( $name );
		}
		$env = getenv( $name );
		if ( false !== $env && '' !== $env ) {
			if ( is_bool( $default ) ) {
				return filter_var( $env, FILTER_VALIDATE_BOOLEAN );
			}
			if ( is_int( $default ) ) {
				return (int) $env;
			}
			return $env;
		}
		return $default;
	}
}
