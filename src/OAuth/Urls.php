<?php
/**
 * The URLs that identify this site as an OAuth authorization server and
 * protected resource, and the request-path tests that route to them.
 *
 * Everything here must work with any permalink setting and early in the
 * request (determine_current_user), before WordPress creates $wp_rewrite.
 * Request routing never uses rewrite rules. resource() uses rest_url() only
 * once $wp_rewrite exists, and builds the same URL itself before that.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Plugin;

defined( 'ABSPATH' ) || exit;

final class Urls {

	public const SCOPE           = 'publishing-desk';
	public const MCP_ROUTE       = '/' . Plugin::MCP_NAMESPACE . '/' . Plugin::MCP_ROUTE;
	public const OAUTH_NAMESPACE = Plugin::MCP_NAMESPACE . '/oauth';
	public const AUTHORIZE_PATH  = '/publishing-desk/oauth/authorize';
	public const AUTHORIZE_QUERY = 'publishing-desk-oauth';

	/** home_url() without a trailing slash. May have a path on subdirectory installs. */
	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	/**
	 * The MCP endpoint exactly as rest_url() gives it, without a trailing slash.
	 *
	 * Bearer tokens are checked in determine_current_user, which a plugin can
	 * trigger before WordPress creates $wp_rewrite. With pretty permalinks
	 * rest_url() needs that object and would end in a fatal error, so until it
	 * exists the URL is built the way get_rest_url() builds it.
	 */
	public static function resource(): string {
		if ( isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite ) {
			return untrailingslashit( rest_url( ltrim( self::MCP_ROUTE, '/' ) ) );
		}
		$structure = (string) get_option( 'permalink_structure' );
		if ( '' === $structure ) {
			$url = add_query_arg( 'rest_route', self::MCP_ROUTE, trailingslashit( home_url( '', 'rest' ) ) . 'index.php' );
		} else {
			$index = preg_match( '#^/*index\.php#', $structure ) ? 'index.php/' : '';
			$url   = home_url( $index . rest_get_url_prefix(), 'rest' ) . self::MCP_ROUTE;
		}
		/** This filter is documented in wp-includes/rest-api.php */
		$url = apply_filters( 'rest_url', $url, self::MCP_ROUTE, null, 'rest' );
		return untrailingslashit( $url );
	}

	/**
	 * Compares two resource URIs: scheme and host case-insensitively, and a
	 * trailing slash on the path ignored. Query strings must match exactly.
	 * With plain permalinks the endpoint is a query on the home URL, which
	 * WordPress serves at both "/index.php?rest_route=…" and "/?rest_route=…",
	 * so those two forms compare equal.
	 */
	public static function same_resource( string $a, string $b ): bool {
		$normalise = static function ( string $uri ): ?string {
			$parts = wp_parse_url( trim( $uri ) );
			if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) ) {
				return null;
			}
			$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			$path = rtrim( $parts['path'] ?? '', '/' );
			$qry  = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
			if ( '' !== $qry && '/index.php' === substr( $path, -10 ) ) {
				$path = substr( $path, 0, -10 );
			}
			return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . $port . $path . $qry;
		};
		$left = $normalise( $a );
		return null !== $left && $left === $normalise( $b );
	}

	/** Scheme, host and port of the site, without a path. */
	public static function origin(): string {
		$parts = wp_parse_url( home_url() );
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/** Path of the WordPress home URL, without a trailing slash ("" at the root, "/blog" in a subdirectory). */
	public static function home_path(): string {
		return untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}

	/** Path of the MCP endpoint ("/wp-json/publishing-desk/mcp"; "" with plain permalinks, where the route is a query parameter). */
	public static function resource_path(): string {
		return untrailingslashit( (string) wp_parse_url( self::resource(), PHP_URL_PATH ) );
	}

	/**
	 * Protected Resource Metadata URL (RFC 9728), with the resource path inserted
	 * after the well-known prefix. On a subdirectory install the copy below the
	 * home URL is advertised, because only that one is sure to reach WordPress.
	 */
	public static function protected_resource_metadata(): string {
		$base = '' === self::home_path() ? self::origin() : self::issuer();
		$path = '' === self::home_path() ? self::resource_path() : substr( self::resource_path(), strlen( self::home_path() ) );
		return $base . '/.well-known/oauth-protected-resource' . $path;
	}

	/**
	 * The authorization endpoint. A clean path when pretty permalinks are on
	 * (the web server then routes every path to WordPress); otherwise a query
	 * parameter on the home URL, which always reaches WordPress.
	 */
	public static function authorization_endpoint(): string {
		if ( get_option( 'permalink_structure' ) ) {
			return self::issuer() . self::AUTHORIZE_PATH;
		}
		return add_query_arg( self::AUTHORIZE_QUERY, 'authorize', trailingslashit( home_url() ) );
	}

	public static function rest_endpoint( string $name ): string {
		return rest_url( self::OAUTH_NAMESPACE . '/' . $name );
	}

	/** The request path, decoded, without a trailing slash ("/" stays "/"). */
	public static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = rawurldecode( (string) wp_parse_url( (string) $uri, PHP_URL_PATH ) );
		$path = '/' === $path ? $path : rtrim( $path, '/' );
		return '' === $path ? '/' : $path;
	}

	/**
	 * The REST route this request targets, or "" if it is not a REST request.
	 * Works before $wp_rewrite exists. Follows WP::parse_request(), which takes
	 * rest_route from the request body first, then the query string, then the
	 * permalink path: reading them in another order would let a request whose
	 * path names the MCP route be dispatched to a different one.
	 */
	public static function request_rest_route(): string {
		// phpcs:disable WordPress.Security.NonceVerification -- Routing only; nothing is changed.
		foreach ( array( $_POST, $_GET ) as $source ) {
			if ( isset( $source['rest_route'] ) ) {
				if ( ! is_string( $source['rest_route'] ) ) {
					return '';
				}
				return untrailingslashit( '/' . ltrim( sanitize_text_field( wp_unslash( $source['rest_route'] ) ), '/' ) );
			}
		}
		// phpcs:enable
		$path = self::request_path();
		foreach ( array( '/' . rest_get_url_prefix(), '/index.php/' . rest_get_url_prefix() ) as $prefix ) {
			$prefix = self::home_path() . $prefix;
			if ( $path === $prefix ) {
				return '/';
			}
			if ( 0 === strpos( $path, $prefix . '/' ) ) {
				return untrailingslashit( substr( $path, strlen( $prefix ) ) );
			}
		}
		return '';
	}

	/**
	 * Whether this request goes to the MCP route through the site's front
	 * controller (index.php). Admin screens, admin-ajax, cron, XML-RPC and
	 * wp-login.php never count, whatever their query string says.
	 */
	public static function is_mcp_request(): bool {
		return self::is_front_controller() && self::MCP_ROUTE === self::request_rest_route();
	}

	/** Whether WordPress is serving this request through index.php, where REST requests are dispatched. */
	public static function is_front_controller(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return 'index.php' === basename( $script );
	}

	public static function is_oauth_rest_request(): bool {
		return 0 === strpos( self::request_rest_route(), '/' . self::OAUTH_NAMESPACE . '/' );
	}

	/** Paths (from the host root) that serve Protected Resource Metadata. */
	public static function protected_resource_metadata_paths(): array {
		$suffix = substr( self::resource_path(), strlen( self::home_path() ) );
		return array_unique(
			array(
				'/.well-known/oauth-protected-resource' . self::resource_path(),
				'/.well-known/oauth-protected-resource',
				self::home_path() . '/.well-known/oauth-protected-resource' . $suffix,
				self::home_path() . '/.well-known/oauth-protected-resource',
			)
		);
	}

	/** Paths (from the host root) that serve Authorization Server Metadata. */
	public static function authorization_server_metadata_paths(): array {
		$paths = array( '/.well-known/oauth-authorization-server' . self::home_path() );
		if ( '' !== self::home_path() ) {
			// Path appending, for clients that do not do RFC 8414 path insertion.
			$paths[] = self::home_path() . '/.well-known/oauth-authorization-server';
		}
		return $paths;
	}

	public static function is_authorize_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ self::AUTHORIZE_QUERY ] ) && 'authorize' === $_GET[ self::AUTHORIZE_QUERY ] ) {
			return true;
		}
		return self::request_path() === self::home_path() . self::AUTHORIZE_PATH;
	}
}
