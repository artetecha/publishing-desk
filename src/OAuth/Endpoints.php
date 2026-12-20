<?php
/**
 * REST routes publishing-desk/oauth/token, /register and /revoke.
 *
 * Token and revocation take application/x-www-form-urlencoded bodies, as
 * OAuth requires; registration takes JSON (RFC 7591) or a form. Responses
 * use the RFC 6749 error format and Cache-Control: no-store.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Config;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Endpoints {

	public static function register(): void {
		$routes = array(
			'token'  => array( self::class, 'token' ),
			'revoke' => array( self::class, 'revoke' ),
		);
		if ( Config::flag( 'PUBLISHING_DESK_OAUTH_DCR' ) ) {
			$routes['register'] = array( self::class, 'register_client' );
		}
		foreach ( $routes as $route => $callback ) {
			register_rest_route(
				Urls::OAUTH_NAMESPACE,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => $callback,
					// Public endpoints: the client, not a WordPress user, authenticates (or registers) here.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	public static function token( WP_REST_Request $request ): WP_REST_Response {
		if ( ! Http::transport_allowed() ) {
			return Http::error( 'invalid_request', 'HTTPS is required.' );
		}
		$params = $request->get_body_params();
		if ( ! $params ) {
			return Http::error( 'invalid_request', 'Send the parameters as application/x-www-form-urlencoded.' );
		}

		$client = Clients::authenticate( $request );
		if ( is_wp_error( $client ) ) {
			return self::oauth_error( $client );
		}

		$grant = (string) ( $params['grant_type'] ?? '' );
		if ( ! in_array( $grant, array( 'authorization_code', 'refresh_token' ), true ) ) {
			return Http::error( 'unsupported_grant_type', 'grant_type must be "authorization_code" or "refresh_token".' );
		}
		if ( ! in_array( $grant, $client['grant_types'], true ) ) {
			return Http::error( 'unauthorized_client', sprintf( 'This client is not registered for the "%s" grant.', $grant ) );
		}

		$result = 'authorization_code' === $grant ? Tokens::exchange_code( $client, $params ) : Tokens::refresh( $client, $params );
		return is_wp_error( $result ) ? self::oauth_error( $result ) : Http::json( $result );
	}

	public static function register_client( WP_REST_Request $request ): WP_REST_Response {
		if ( ! Http::transport_allowed() ) {
			return Http::error( 'invalid_request', 'HTTPS is required.' );
		}
		$input  = $request->get_json_params() ?: $request->get_body_params();
		$result = Clients::register( is_array( $input ) ? $input : array() );
		return is_wp_error( $result ) ? self::oauth_error( $result ) : Http::json( $result, 201 );
	}

	public static function revoke( WP_REST_Request $request ): WP_REST_Response {
		if ( ! Http::transport_allowed() ) {
			return Http::error( 'invalid_request', 'HTTPS is required.' );
		}
		$client = Clients::authenticate( $request );
		if ( is_wp_error( $client ) ) {
			return self::oauth_error( $client );
		}
		$token = (string) ( $request->get_body_params()['token'] ?? '' );
		if ( '' === $token ) {
			return Http::error( 'invalid_request', 'token is required.' );
		}
		Tokens::revoke( $token, $client );
		return Http::json( array() );
	}

	private static function oauth_error( WP_Error $error ): WP_REST_Response {
		$data    = (array) $error->get_error_data();
		$headers = array();
		if ( ! empty( $data['basic'] ) ) {
			$headers['WWW-Authenticate'] = 'Basic realm="' . Urls::issuer() . '"';
		}
		return Http::error( (string) $error->get_error_code(), $error->get_error_message(), (int) ( $data['status'] ?? 400 ), $headers );
	}

	/** rest_pre_serve_request: open, credential-free CORS on the OAuth routes (WordPress's own CORS sends credentials). */
	public static function cors( $served ) {
		if ( Urls::is_oauth_rest_request() ) {
			Http::send_public_cors_headers();
		}
		return $served;
	}

	/**
	 * application_password_is_api_request: off for the OAuth routes, so a
	 * client_secret_basic Authorization header is not mistaken for an
	 * Application Password login. Every other route is left as it was.
	 */
	public static function application_passwords( bool $is_api_request ): bool {
		return Urls::is_oauth_rest_request() ? false : $is_api_request;
	}
}
