<?php
/**
 * /.well-known/ documents: Protected Resource Metadata (RFC 9728) and
 * Authorization Server Metadata (RFC 8414).
 *
 * Served by looking at the request path on parse_request, not through
 * rewrite rules, so they work with any permalink setting as long as the web
 * server passes /.well-known/* to WordPress.
 *
 * There is deliberately no openid-configuration: this is not an OpenID
 * Provider and issues no ID tokens.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Config;

defined( 'ABSPATH' ) || exit;

final class WellKnown {

	/** Hooked on parse_request at priority 0. Ends the request when it serves a document. */
	public static function maybe_serve(): void {
		$path = Urls::request_path();

		if ( in_array( $path, Urls::protected_resource_metadata_paths(), true ) ) {
			self::serve( self::protected_resource() );
		}
		if ( in_array( $path, Urls::authorization_server_metadata_paths(), true ) ) {
			self::serve( self::authorization_server() );
		}
	}

	private static function serve( array $document ): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'OPTIONS' === $method ) {
			status_header( 204 );
			Http::send_public_cors_headers();
			exit;
		}
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			header( 'Allow: GET, HEAD, OPTIONS' );
			Http::send_json_and_exit( array( 'error' => 'invalid_request', 'error_description' => 'Use GET.' ), 405, 'no-store' );
		}
		if ( ! Http::transport_allowed() ) {
			Http::send_json_and_exit( array( 'error' => 'invalid_request', 'error_description' => 'HTTPS is required.' ), 403, 'no-store' );
		}
		Http::send_json_and_exit( $document );
	}

	public static function protected_resource(): array {
		return array(
			'resource'                 => Urls::resource(),
			'authorization_servers'    => array( Urls::issuer() ),
			'scopes_supported'         => array( Urls::SCOPE ),
			'bearer_methods_supported' => array( 'header' ),
			/* translators: %s: site name. */
			'resource_name'            => sprintf( __( 'Publishing Desk: %s', 'publishing-desk' ), wp_strip_all_tags( get_bloginfo( 'name' ) ) ),
		);
	}

	public static function authorization_server(): array {
		$metadata = array(
			'issuer'                                     => Urls::issuer(),
			'authorization_endpoint'                     => Urls::authorization_endpoint(),
			'token_endpoint'                             => Urls::rest_endpoint( 'token' ),
			'revocation_endpoint'                        => Urls::rest_endpoint( 'revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => Clients::AUTH_METHODS,
			'revocation_endpoint_auth_methods_supported' => Clients::AUTH_METHODS,
			'scopes_supported'                           => array( Urls::SCOPE ),
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
		);
		if ( Config::flag( 'PUBLISHING_DESK_OAUTH_DCR' ) ) {
			$metadata['registration_endpoint'] = Urls::rest_endpoint( 'register' );
		}
		return $metadata;
	}
}
