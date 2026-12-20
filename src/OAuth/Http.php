<?php
/**
 * Small HTTP helpers shared by the OAuth endpoints.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Config;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Http {

	/**
	 * Whether the request arrived over HTTPS. Behind a TLS-terminating proxy,
	 * WordPress only knows this if wp-config.php sets $_SERVER['HTTPS'], or if
	 * PUBLISHING_DESK_TRUST_FORWARDED_PROTO is on and the proxy sets X-Forwarded-Proto.
	 */
	public static function is_secure(): bool {
		if ( is_ssl() ) {
			return true;
		}
		if ( Config::flag( 'PUBLISHING_DESK_TRUST_FORWARDED_PROTO' ) && isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
			$proto = strtolower( trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) )[0] ) );
			return 'https' === $proto;
		}
		return false;
	}

	/** OAuth endpoints refuse plain HTTP, except on a site whose environment type is "local". */
	public static function transport_allowed(): bool {
		return self::is_secure() || 'local' === wp_get_environment_type();
	}

	/** An RFC 6749 error body. */
	public static function error( string $code, string $description, int $status = 400, array $headers = array() ): WP_REST_Response {
		return self::json(
			array(
				'error'             => $code,
				'error_description' => $description,
			),
			$status,
			$headers
		);
	}

	public static function json( array $body, int $status = 200, array $headers = array() ): WP_REST_Response {
		$response = new WP_REST_Response( $body, $status );
		$response->set_headers(
			$headers + array(
				'Cache-Control' => 'no-store',
				'Pragma'        => 'no-cache',
			)
		);
		return $response;
	}

	/** Open CORS for public, credential-free endpoints (metadata, token, registration, revocation). */
	public static function send_public_cors_headers(): void {
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		header( 'Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version' );
		header( 'Access-Control-Max-Age: 600' );
		header_remove( 'Access-Control-Allow-Credentials' );
	}

	/** Sends a JSON document outside the REST API (the well-known metadata) and ends the request. */
	public static function send_json_and_exit( array $body, int $status = 200, string $cache = 'public, max-age=300' ): void {
		status_header( $status );
		self::send_public_cors_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: ' . $cache );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** The client address used for rate limits. Behind a proxy, filter it to the real client address. */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the client IP address the OAuth rate limits count against.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		return (string) apply_filters( 'publishing_desk_oauth_client_ip', $ip );
	}

	/** The raw Authorization request header, wherever the server put it. */
	public static function authorization_header(): string {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return trim( (string) wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					return trim( (string) $value );
				}
			}
		}
		return '';
	}

	/** base64url without padding. */
	public static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** A random secret with a recognisable prefix: 32 random bytes, base64url. */
	public static function secret( string $prefix ): string {
		return $prefix . self::base64url( random_bytes( 32 ) );
	}

	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/** Whether $host is a loopback host name or address. */
	public static function is_loopback_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		return 'localhost' === $host || '::1' === $host || 1 === preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host );
	}
}
