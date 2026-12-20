<?php
/**
 * OAuth clients: Client ID Metadata Documents (preferred), Dynamic Client
 * Registration (RFC 7591, for older clients), redirect URI rules, the
 * optional host trust policy, and client authentication.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Config;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class Clients {

	public const AUTH_METHODS = array( 'none', 'client_secret_basic', 'client_secret_post' );

	private const GRANT_TYPES       = array( 'authorization_code', 'refresh_token' );
	private const MAX_DOCUMENT      = 65536;
	private const MIN_CACHE         = 300;
	private const MAX_CACHE         = 86400;
	private const DCR_LIMIT         = 10;
	private const MAX_NAME_LENGTH   = 100;
	private const MAX_REDIRECT_URIS = 10;

	/**
	 * Finds a client by client_id, fetching (or refreshing) its metadata
	 * document when the client_id is a URL.
	 *
	 * @return array|WP_Error Client row with decoded lists.
	 */
	public static function resolve( string $client_id ) {
		if ( '' === $client_id ) {
			return new WP_Error( 'invalid_client', 'client_id is missing.' );
		}
		if ( self::looks_like_url( $client_id ) ) {
			$cached = self::find_row( $client_id );
			if ( $cached && 'cimd' === $cached['type'] && (int) $cached['metadata_expires_at'] > time() ) {
				return $cached;
			}
			return self::fetch_metadata_document( $client_id );
		}
		$row = self::find_row( $client_id );
		if ( ! $row || 'dcr' !== $row['type'] ) {
			return new WP_Error( 'invalid_client', 'This client is not registered here. It may have been removed because it was not used within a day of registering; registering again fixes that.' );
		}
		return $row;
	}

	public static function get( int $client_pk ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::clients() . ' WHERE id = %d', $client_pk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		return $row ? self::decode( $row ) : null;
	}

	private static function find_row( string $client_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::clients() . ' WHERE client_id_hash = %s', Http::hash( $client_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		return $row && hash_equals( (string) $row['client_id'], $client_id ) ? self::decode( $row ) : null;
	}

	private static function decode( array $row ): array {
		$row['id']             = (int) $row['id'];
		$row['redirect_uris']  = (array) json_decode( (string) $row['redirect_uris'], true );
		$row['grant_types']    = (array) json_decode( (string) $row['grant_types'], true );
		return $row;
	}

	public static function mark_authorized( int $client_pk ): void {
		global $wpdb;
		$wpdb->update( Schema::clients(), array( 'last_authorized_at' => time() ), array( 'id' => $client_pk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private static function looks_like_url( string $client_id ): bool {
		return 1 === preg_match( '#^https?://#i', $client_id );
	}

	/**
	 * Loopback metadata documents are only for tests: the filter is honoured
	 * only on a site whose environment type is "local".
	 */
	private static function loopback_documents_allowed(): bool {
		/**
		 * Filters whether client metadata documents may be fetched from loopback
		 * addresses over plain http. Honoured only when WP_ENVIRONMENT_TYPE is "local".
		 *
		 * @param bool $allowed Default false.
		 */
		return 'local' === wp_get_environment_type() && (bool) apply_filters( 'publishing_desk_oauth_allow_loopback_client_metadata', false );
	}

	/** Checks the client_id URL itself before anything is fetched. */
	private static function validate_document_url( string $url ): ?string {
		if ( strlen( $url ) > 2048 ) {
			return 'The client_id URL is too long.';
		}
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return 'The client_id is not a valid URL.';
		}
		$loopback_http = 'http' === strtolower( $parts['scheme'] ) && Http::is_loopback_host( $parts['host'] ) && self::loopback_documents_allowed();
		if ( 'https' !== strtolower( $parts['scheme'] ) && ! $loopback_http ) {
			return 'A client_id URL must use https.';
		}
		if ( isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return 'A client_id URL must not contain a fragment or credentials.';
		}
		$path = $parts['path'] ?? '';
		if ( '' === $path || '/' === $path ) {
			return 'A client_id URL must have a path.';
		}
		if ( preg_match( '#(^|/)\.\.?(/|$)#', $path ) ) {
			return 'A client_id URL must not contain . or .. path segments.';
		}
		return null;
	}

	/** @return array|WP_Error */
	private static function fetch_metadata_document( string $url ) {
		$problem = self::validate_document_url( $url );
		if ( $problem ) {
			return new WP_Error( 'invalid_client', $problem );
		}

		$args = array(
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_DOCUMENT,
			'headers'             => array( 'Accept' => 'application/json' ),
			'user-agent'          => 'Publishing Desk/' . PUBLISHING_DESK_VERSION . '; ' . home_url( '/' ),
		);
		// wp_safe_remote_get() refuses private, loopback and link-local addresses and non-standard ports.
		$response = self::loopback_documents_allowed() && Http::is_loopback_host( (string) wp_parse_url( $url, PHP_URL_HOST ) )
			? wp_remote_get( $url, $args )
			: wp_safe_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'invalid_client', 'The client metadata document could not be fetched: ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new WP_Error( 'invalid_client', sprintf( 'The client metadata document returned HTTP %d. Redirects are not followed.', $status ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_DOCUMENT ) {
			return new WP_Error( 'invalid_client', 'The client metadata document is larger than 64 KB.' );
		}
		$document = json_decode( $body, true );
		if ( ! is_array( $document ) || array_is_list( $document ) ) {
			return new WP_Error( 'invalid_client', 'The client metadata document is not a JSON object.' );
		}
		if ( ! isset( $document['client_id'] ) || $document['client_id'] !== $url ) {
			return new WP_Error( 'invalid_client', 'The client metadata document\'s client_id does not match the URL it was fetched from.' );
		}

		$method = $document['token_endpoint_auth_method'] ?? 'none';
		if ( 'private_key_jwt' === $method ) {
			return new WP_Error( 'invalid_client', 'token_endpoint_auth_method "private_key_jwt" is not supported here. Use "none" (a public client with PKCE).' );
		}
		if ( 'none' !== $method ) {
			return new WP_Error( 'invalid_client', 'A client metadata document must use token_endpoint_auth_method "none".' );
		}

		$metadata = self::validate_metadata( $document, true );
		if ( is_wp_error( $metadata ) ) {
			return new WP_Error( 'invalid_client', 'Invalid client metadata document: ' . $metadata->get_error_message() );
		}

		$ttl = self::cache_lifetime( (string) wp_remote_retrieve_header( $response, 'cache-control' ) );
		return self::store(
			$url,
			'cimd',
			$metadata + array(
				'token_endpoint_auth_method' => 'none',
				'metadata_expires_at'        => time() + $ttl,
			)
		);
	}

	private static function cache_lifetime( string $cache_control ): int {
		$ttl = self::MIN_CACHE;
		if ( preg_match( '/(?:^|,)\s*max-age\s*=\s*"?(\d+)/i', $cache_control, $m ) ) {
			$ttl = (int) $m[1];
		}
		return max( self::MIN_CACHE, min( self::MAX_CACHE, $ttl ) );
	}

	/** @return array|WP_Error The registration response. */
	public static function register( array $input ) {
		if ( ! self::within_rate_limit() ) {
			return new WP_Error( 'temporarily_unavailable', 'Too many client registrations from this address. Try again in an hour.', array( 'status' => 429 ) );
		}

		$method = $input['token_endpoint_auth_method'] ?? 'none';
		if ( ! is_string( $method ) || ! in_array( $method, self::AUTH_METHODS, true ) ) {
			return new WP_Error( 'invalid_client_metadata', 'token_endpoint_auth_method must be one of: ' . implode( ', ', self::AUTH_METHODS ) . '.' );
		}
		if ( isset( $input['scope'] ) && ! Scope::valid( (string) $input['scope'] ) ) {
			return new WP_Error( 'invalid_client_metadata', 'The only scope is "' . Urls::SCOPE . '".' );
		}

		$metadata = self::validate_metadata( $input, false );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}

		$client_id = 'pdc_' . bin2hex( random_bytes( 16 ) );
		$secret    = 'none' === $method ? null : Http::secret( 'pdcs_' );
		$client    = self::store(
			$client_id,
			'dcr',
			$metadata + array(
				'token_endpoint_auth_method' => $method,
				'secret_hash'                => $secret ? Http::hash( $secret ) : null,
			)
		);
		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$response = array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => (int) $client['created_at'],
			'client_name'                => $client['client_name'],
			'redirect_uris'              => $client['redirect_uris'],
			'grant_types'                => $client['grant_types'],
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $method,
			'application_type'           => $client['application_type'],
			'scope'                      => Urls::SCOPE,
		);
		if ( $secret ) {
			$response['client_secret']            = $secret;
			$response['client_secret_expires_at'] = 0;
		}
		return $response;
	}

	private static function within_rate_limit(): bool {
		$key   = 'pd_oauth_dcr_' . substr( Http::hash( Http::client_ip() ), 0, 32 );
		$state = get_transient( $key );
		$now   = time();
		if ( ! is_array( $state ) || $state['start'] < $now - HOUR_IN_SECONDS ) {
			$state = array( 'start' => $now, 'count' => 0 );
		}
		++$state['count'];
		set_transient( $key, $state, HOUR_IN_SECONDS );
		return $state['count'] <= self::DCR_LIMIT;
	}

	/**
	 * Validates the metadata both registration routes share.
	 *
	 * @return array|WP_Error Clean values: client_name, redirect_uris, grant_types, application_type.
	 */
	private static function validate_metadata( array $input, bool $name_required ) {
		$uris = $input['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || ! $uris || ! array_is_list( $uris ) ) {
			return new WP_Error( 'invalid_redirect_uri', 'redirect_uris must be a non-empty list.' );
		}
		if ( count( $uris ) > self::MAX_REDIRECT_URIS ) {
			return new WP_Error( 'invalid_redirect_uri', 'At most ' . self::MAX_REDIRECT_URIS . ' redirect URIs are allowed.' );
		}
		foreach ( $uris as $uri ) {
			$problem = is_string( $uri ) ? self::redirect_uri_problem( $uri ) : 'Every redirect URI must be a string.';
			if ( $problem ) {
				return new WP_Error( 'invalid_redirect_uri', $problem );
			}
		}

		$name = $input['client_name'] ?? '';
		if ( ! is_string( $name ) ) {
			return new WP_Error( 'invalid_client_metadata', 'client_name must be a string.' );
		}
		$name = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $name ) ) );
		if ( '' === $name ) {
			if ( $name_required ) {
				return new WP_Error( 'invalid_client_metadata', 'client_name is required.' );
			}
			$name = __( 'Unnamed application', 'publishing-desk' );
		}
		if ( mb_strlen( $name ) > self::MAX_NAME_LENGTH ) {
			return new WP_Error( 'invalid_client_metadata', 'client_name must be at most ' . self::MAX_NAME_LENGTH . ' characters.' );
		}

		$grants = $input['grant_types'] ?? array( 'authorization_code' );
		if ( ! is_array( $grants ) || ! in_array( 'authorization_code', $grants, true ) || array_diff( $grants, self::GRANT_TYPES ) ) {
			return new WP_Error( 'invalid_client_metadata', 'grant_types must include "authorization_code" and may add "refresh_token".' );
		}
		$responses = $input['response_types'] ?? array( 'code' );
		if ( ! is_array( $responses ) || array( 'code' ) !== array_values( array_unique( $responses ) ) ) {
			return new WP_Error( 'invalid_client_metadata', 'response_types must be ["code"].' );
		}
		$type = $input['application_type'] ?? 'web';
		if ( ! in_array( $type, array( 'web', 'native' ), true ) ) {
			return new WP_Error( 'invalid_client_metadata', 'application_type must be "web" or "native".' );
		}

		return array(
			'client_name'      => $name,
			'redirect_uris'    => array_values( array_unique( $uris ) ),
			'grant_types'      => array_values( array_unique( $grants ) ),
			'application_type' => $type,
		);
	}

	/** @return array|WP_Error */
	private static function store( string $client_id, string $type, array $values ) {
		global $wpdb;
		$hash = Http::hash( $client_id );
		$row  = array(
			'client_id_hash'             => $hash,
			'client_id'                  => $client_id,
			'type'                       => $type,
			'client_name'                => $values['client_name'],
			'redirect_uris'              => wp_json_encode( $values['redirect_uris'] ),
			'grant_types'                => wp_json_encode( $values['grant_types'] ),
			'token_endpoint_auth_method' => $values['token_endpoint_auth_method'],
			'secret_hash'                => $values['secret_hash'] ?? null,
			'application_type'           => $values['application_type'],
			'metadata_expires_at'        => $values['metadata_expires_at'] ?? null,
		);

		$existing = self::find_row( $client_id );
		if ( $existing ) {
			$wpdb->update( Schema::clients(), $row, array( 'id' => $existing['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} elseif ( ! $wpdb->insert( Schema::clients(), $row + array( 'created_at' => time() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Another request may have stored the same document a moment ago.
			if ( ! self::find_row( $client_id ) ) {
				return new WP_Error( 'server_error', 'The client could not be saved.', array( 'status' => 500 ) );
			}
		}
		return self::find_row( $client_id );
	}

	/** Why a redirect URI is not acceptable, or null if it is. */
	public static function redirect_uri_problem( string $uri ): ?string {
		if ( strlen( $uri ) > 2000 ) {
			return 'A redirect URI is too long.';
		}
		if ( false !== strpos( $uri, '#' ) || false !== strpos( $uri, '*' ) ) {
			return 'Redirect URIs must not contain fragments or wildcards.';
		}
		$parts = wp_parse_url( $uri );
		if ( ! $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return sprintf( '"%s" is not an absolute http(s) URL.', $uri );
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme || ( 'http' === $scheme && Http::is_loopback_host( $parts['host'] ) ) ) {
			return null;
		}
		return sprintf( '"%s" must use https, or http on a loopback address (127.0.0.1, [::1] or localhost).', $uri );
	}

	/**
	 * Exact string match, except that the port of a loopback redirect may
	 * differ from the registered one (RFC 8252 section 7.3).
	 */
	public static function redirect_uri_registered( array $client, string $uri ): bool {
		if ( null !== self::redirect_uri_problem( $uri ) ) {
			return false;
		}
		foreach ( $client['redirect_uris'] as $registered ) {
			if ( $registered === $uri ) {
				return true;
			}
			$a = wp_parse_url( $registered );
			$b = wp_parse_url( $uri );
			if ( $a && $b && Http::is_loopback_host( $a['host'] ?? '' )
				&& strtolower( $a['scheme'] ) === strtolower( $b['scheme'] )
				&& strtolower( $a['host'] ) === strtolower( $b['host'] )
				&& ( $a['path'] ?? '' ) === ( $b['path'] ?? '' )
				&& ( $a['query'] ?? '' ) === ( $b['query'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** The host the client verifiably comes from: the client_id host for metadata documents, the redirect host otherwise. */
	public static function origin_host( array $client, string $redirect_uri ): string {
		$source = 'cimd' === $client['type'] ? $client['client_id'] : $redirect_uri;
		return strtolower( (string) wp_parse_url( $source, PHP_URL_HOST ) );
	}

	public static function trusted( array $client, string $redirect_uri ): bool {
		$hosts = Config::get( 'PUBLISHING_DESK_OAUTH_TRUSTED_CLIENT_HOSTS' );
		$hosts = is_array( $hosts ) ? $hosts : preg_split( '/[\s,]+/', (string) $hosts, -1, PREG_SPLIT_NO_EMPTY );
		$hosts = array_map( 'strtolower', array_map( 'trim', (array) $hosts ) );
		return ! $hosts || in_array( self::origin_host( $client, $redirect_uri ), $hosts, true );
	}

	/** @return array|WP_Error The authenticated client. */
	public static function authenticate( WP_REST_Request $request ) {
		$params      = $request->get_body_params();
		$basic_id    = null;
		$basic_pass  = null;
		$header      = Http::authorization_header();
		$used_basic  = (bool) preg_match( '/^Basic\s+(.+)$/i', $header, $m );
		if ( $used_basic ) {
			$decoded = base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded || false === strpos( $decoded, ':' ) ) {
				return self::client_error( 'The Basic credentials are malformed.', true );
			}
			[ $basic_id, $basic_pass ] = array_map( 'urldecode', explode( ':', $decoded, 2 ) );
		}

		$post_id = isset( $params['client_id'] ) ? (string) $params['client_id'] : null;
		if ( null !== $basic_id && null !== $post_id && $basic_id !== $post_id ) {
			return self::client_error( 'client_id differs between the Authorization header and the body.', $used_basic );
		}
		$client_id = $basic_id ?? $post_id ?? '';
		$client    = self::resolve( $client_id );
		if ( is_wp_error( $client ) ) {
			return self::client_error( $client->get_error_message(), $used_basic );
		}

		$post_secret = isset( $params['client_secret'] ) ? (string) $params['client_secret'] : '';
		switch ( $client['token_endpoint_auth_method'] ) {
			case 'client_secret_basic':
				$secret = (string) $basic_pass;
				break;
			case 'client_secret_post':
				$secret = $post_secret;
				break;
			default:
				if ( '' !== (string) $basic_pass || '' !== $post_secret ) {
					return self::client_error( 'This is a public client: send client_id only, with no secret.', $used_basic );
				}
				return $client;
		}
		if ( '' === $secret || empty( $client['secret_hash'] ) || ! hash_equals( (string) $client['secret_hash'], Http::hash( $secret ) ) ) {
			return self::client_error( 'Client authentication failed.', $used_basic );
		}
		return $client;
	}

	private static function client_error( string $message, bool $basic ): WP_Error {
		return new WP_Error( 'invalid_client', $message, array( 'status' => 401, 'basic' => $basic ) );
	}
}
