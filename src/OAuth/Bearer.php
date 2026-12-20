<?php
/**
 * The resource server side: Bearer tokens on the MCP route, and only there.
 *
 * Application Passwords (HTTP Basic) keep working on the same route,
 * unchanged: this class only acts on an Authorization: Bearer header.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class Bearer {

	/**
	 * Whether this request presented a Bearer token that failed validation.
	 *
	 * @var bool
	 */
	private static bool $rejected = false;

	/**
	 * Whether this request's user came from a Bearer token.
	 *
	 * @var bool
	 */
	private static bool $authenticated = false;

	/**
	 * determine_current_user, after cookies and Application Passwords. Sets
	 * the user from a valid access token, only when the request targets the
	 * MCP route. Tokens in the query string are never read.
	 *
	 * @param int|false $user_id User found so far.
	 * @return int|false
	 */
	public static function determine_user( $user_id ) {
		$token = self::presented_token();
		if ( null === $token || ! Urls::is_mcp_request() ) {
			return $user_id;
		}
		$row = Tokens::validate_access( $token );
		if ( ! $row ) {
			self::$rejected = true;
			return false;
		}
		Tokens::touch( $row );
		self::$authenticated = true;
		return (int) $row['user_id'];
	}

	/**
	 * rest_pre_dispatch: the route WordPress really dispatches must be the MCP
	 * route. determine_user() can only predict the route; this checks it, so
	 * a token can never reach another endpoint, a batch request included.
	 *
	 * @param mixed           $result  Response so far.
	 * @param mixed           $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function enforce_route( $result, $server, $request ) {
		if ( self::$authenticated && $request instanceof WP_REST_Request && Urls::MCP_ROUTE !== untrailingslashit( $request->get_route() ) ) {
			wp_set_current_user( 0 );
			return self::not_allowed();
		}
		return $result;
	}

	/**
	 * wp and admin_init: a token-authenticated request that did not become a
	 * REST request (REST requests end before these fire) is stopped.
	 */
	public static function enforce_rest(): void {
		if ( self::$authenticated ) {
			wp_set_current_user( 0 );
			wp_die( esc_html( self::not_allowed()->get_error_message() ), '', array( 'response' => 401 ) );
		}
	}

	/**
	 * rest_authentication_errors: a Publishing Desk access token on any other
	 * REST route is refused outright, rather than silently ignored.
	 *
	 * @param WP_Error|null|true $result Result so far.
	 * @return WP_Error|null|true
	 */
	public static function guard( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$token = self::presented_token();
		if ( null !== $token && 0 === strpos( $token, Tokens::ACCESS_PREFIX ) && ! Urls::is_mcp_request() ) {
			return self::not_allowed();
		}
		return $result;
	}

	private static function not_allowed(): WP_Error {
		return new WP_Error( 'publishing_desk_bearer_not_allowed', 'Publishing Desk access tokens are accepted only by the MCP endpoint.', array( 'status' => 401 ) );
	}

	/**
	 * rest_post_dispatch: every 401 from the MCP route carries the challenge
	 * MCP clients need to discover the authorization server (RFC 9728 5.1).
	 *
	 * @param WP_HTTP_Response $response Response.
	 */
	public static function challenge( $response ) {
		if ( $response instanceof WP_HTTP_Response && 401 === $response->get_status() && Urls::is_mcp_request() ) {
			$response->header( 'WWW-Authenticate', self::challenge_header() );
		}
		return $response;
	}

	public static function challenge_header(): string {
		$header = sprintf( 'Bearer resource_metadata="%s", scope="%s"', Urls::protected_resource_metadata(), Urls::SCOPE );
		if ( self::$rejected ) {
			$header .= ', error="invalid_token", error_description="The access token is invalid, expired or revoked."';
		}
		return $header;
	}

	/** Allow and expose the MCP Streamable HTTP headers to browser-based clients. */
	public static function allowed_cors_headers( array $headers ): array {
		return array_values( array_unique( array_merge( $headers, array( 'Mcp-Session-Id', 'MCP-Protocol-Version', 'Last-Event-ID' ) ) ) );
	}

	public static function exposed_cors_headers( array $headers ): array {
		return array_values( array_unique( array_merge( $headers, array( 'Mcp-Session-Id', 'WWW-Authenticate' ) ) ) );
	}

	private static function presented_token(): ?string {
		if ( preg_match( '/^Bearer\s+(\S+)\s*$/i', Http::authorization_header(), $m ) ) {
			return $m[1];
		}
		return null;
	}
}
