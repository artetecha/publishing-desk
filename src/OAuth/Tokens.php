<?php
/**
 * Authorization codes and tokens.
 *
 * Tokens are opaque: 32 random bytes, base64url, with a recognisable prefix
 * (pdat_ access, pdrt_ refresh) so secret scanners catch leaks. Only their
 * SHA-256 hashes are stored. Every token belongs to a family: the tokens
 * issued from one authorization code and all their refreshes.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Config;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public const ACCESS_PREFIX  = 'pdat_';
	public const REFRESH_PREFIX = 'pdrt_';
	private const CODE_PREFIX   = 'pdac_';
	private const CODE_TTL      = 600;
	private const TOUCH_EVERY   = 60;

	public static function create_code( array $client, int $user_id, string $redirect_uri, string $challenge, string $resource, string $scope ): string {
		global $wpdb;
		$code = Http::secret( self::CODE_PREFIX );
		$now  = time();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::codes(),
			array(
				'code_hash'      => Http::hash( $code ),
				'client_pk'      => $client['id'],
				'user_id'        => $user_id,
				'redirect_uri'   => $redirect_uri,
				'code_challenge' => $challenge,
				'resource'       => $resource,
				'scope'          => $scope,
				'created_at'     => $now,
				'expires_at'     => $now + self::CODE_TTL,
			)
		);
		return $code;
	}

	/**
	 * Exchanges an authorization code. Every check runs before the code is
	 * spent, so a request without the right PKCE verifier cannot burn the
	 * legitimate client's code. A code presented after it was spent revokes
	 * every token issued from it.
	 *
	 * @return array|WP_Error Token response.
	 */
	public static function exchange_code( array $client, array $params ) {
		global $wpdb;
		$code = (string) ( $params['code'] ?? '' );
		$row  = '' === $code ? null : $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::codes() . ' WHERE code_hash = %s', Http::hash( $code ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! $row ) {
			return new WP_Error( 'invalid_grant', 'The authorization code is invalid.' );
		}
		if ( null !== $row['used_at'] ) {
			self::revoke_code_tokens( (int) $row['id'] );
			return new WP_Error( 'invalid_grant', 'The authorization code was already used. Tokens issued from it have been revoked.' );
		}
		if ( (int) $row['expires_at'] <= time() ) {
			return new WP_Error( 'invalid_grant', 'The authorization code has expired.' );
		}
		if ( (int) $row['client_pk'] !== $client['id'] ) {
			return new WP_Error( 'invalid_grant', 'The authorization code was issued to another client.' );
		}
		if ( ! isset( $params['redirect_uri'] ) || (string) $params['redirect_uri'] !== $row['redirect_uri'] ) {
			return new WP_Error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
		}
		$verifier = (string) ( $params['code_verifier'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}\z/', $verifier ) ) {
			return new WP_Error( 'invalid_grant', 'code_verifier is missing or malformed.' );
		}
		if ( ! hash_equals( (string) $row['code_challenge'], Http::base64url( hash( 'sha256', $verifier, true ) ) ) ) {
			return new WP_Error( 'invalid_grant', 'The PKCE code_verifier does not match the code_challenge.' );
		}
		if ( isset( $params['resource'] ) && ! Urls::same_resource( (string) $params['resource'], (string) $row['resource'] ) ) {
			return new WP_Error( 'invalid_target', 'resource does not match the authorization request.' );
		}
		$user = get_userdata( (int) $row['user_id'] );
		if ( ! $user || ! user_can( $user, 'edit_posts' ) ) {
			return new WP_Error( 'invalid_grant', 'The user who approved this request can no longer create posts.' );
		}

		// Spend the code. Zero rows means a concurrent request spent it first: treat that as reuse.
		$spent = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::codes() . ' SET used_at = %d WHERE id = %d AND used_at IS NULL', time(), (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $spent ) {
			self::revoke_code_tokens( (int) $row['id'] );
			return new WP_Error( 'invalid_grant', 'The authorization code was already used. Tokens issued from it have been revoked.' );
		}

		return self::issue( $client, (int) $row['user_id'], (string) $row['scope'], (string) $row['resource'], bin2hex( random_bytes( 16 ) ), (int) $row['id'] );
	}

	private static function issue( array $client, int $user_id, string $scope, string $resource, string $family, ?int $code_id ): array {
		$access_ttl = max( 60, (int) Config::get( 'PUBLISHING_DESK_OAUTH_ACCESS_TTL' ) );
		$access     = self::insert( self::ACCESS_PREFIX, 'access', $client, $user_id, $scope, $resource, $family, $code_id, $access_ttl );

		$response = array(
			'access_token' => $access,
			'token_type'   => 'Bearer',
			'expires_in'   => $access_ttl,
			'scope'        => $scope,
		);
		if ( in_array( 'refresh_token', $client['grant_types'], true ) ) {
			$refresh_ttl              = max( $access_ttl, (int) Config::get( 'PUBLISHING_DESK_OAUTH_REFRESH_TTL' ) );
			$response['refresh_token'] = self::insert( self::REFRESH_PREFIX, 'refresh', $client, $user_id, $scope, $resource, $family, $code_id, $refresh_ttl );
		}
		return $response;
	}

	private static function insert( string $prefix, string $type, array $client, int $user_id, string $scope, string $resource, string $family, ?int $code_id, int $ttl ): string {
		global $wpdb;
		$token = Http::secret( $prefix );
		$now   = time();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::tokens(),
			array(
				'token_hash' => Http::hash( $token ),
				'type'       => $type,
				'family_id'  => $family,
				'client_pk'  => $client['id'],
				'user_id'    => $user_id,
				'code_id'    => $code_id,
				'scope'      => $scope,
				'resource'   => $resource,
				'created_at' => $now,
				'expires_at' => $now + $ttl,
			)
		);
		return $token;
	}

	/**
	 * Refresh token grant. Rotates on every use; presenting a refresh token
	 * that was already rotated revokes the whole family.
	 *
	 * @return array|WP_Error Token response.
	 */
	public static function refresh( array $client, array $params ) {
		global $wpdb;
		$token = (string) ( $params['refresh_token'] ?? '' );
		$row   = self::find( $token, 'refresh' );
		if ( ! $row || (int) $row['client_pk'] !== $client['id'] ) {
			return new WP_Error( 'invalid_grant', 'The refresh token is invalid.' );
		}
		if ( null !== $row['rotated_at'] ) {
			self::revoke_family( (string) $row['family_id'] );
			return new WP_Error( 'invalid_grant', 'The refresh token was already used. Every token in this grant has been revoked; sign in again.' );
		}
		if ( null !== $row['revoked_at'] || (int) $row['expires_at'] <= time() ) {
			return new WP_Error( 'invalid_grant', 'The refresh token has expired or was revoked.' );
		}
		if ( isset( $params['resource'] ) && ! Urls::same_resource( (string) $params['resource'], (string) $row['resource'] ) ) {
			return new WP_Error( 'invalid_target', 'resource does not match the original grant.' );
		}

		$scope = (string) $row['scope'];
		if ( isset( $params['scope'] ) ) {
			$requested = Scope::parse( (string) $params['scope'] );
			if ( null === $requested || ! Scope::within( $requested, $scope ) ) {
				return new WP_Error( 'invalid_scope', 'A refresh may narrow the scope but not widen it.' );
			}
			$scope = implode( ' ', $requested );
		}

		$user = get_userdata( (int) $row['user_id'] );
		if ( ! $user || ! user_can( $user, 'edit_posts' ) ) {
			self::revoke_family( (string) $row['family_id'] );
			return new WP_Error( 'invalid_grant', 'The user can no longer create posts.' );
		}

		$rotated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET rotated_at = %d WHERE id = %d AND rotated_at IS NULL AND revoked_at IS NULL', time(), (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $rotated ) {
			self::revoke_family( (string) $row['family_id'] );
			return new WP_Error( 'invalid_grant', 'The refresh token was already used. Every token in this grant has been revoked; sign in again.' );
		}

		return self::issue( $client, (int) $row['user_id'], $scope, (string) $row['resource'], (string) $row['family_id'], null );
	}

	/** An access token row, if the token is valid for this MCP endpoint. */
	public static function validate_access( string $token ): ?array {
		$row = self::find( $token, 'access' );
		if ( ! $row || null !== $row['revoked_at'] || (int) $row['expires_at'] <= time() ) {
			return null;
		}
		if ( ! Urls::same_resource( (string) $row['resource'], Urls::resource() ) ) {
			return null;
		}
		if ( ! Scope::within( array( Urls::SCOPE ), (string) $row['scope'] ) ) {
			return null;
		}
		$user = get_userdata( (int) $row['user_id'] );
		if ( ! $user || ! user_can( $user, 'edit_posts' ) || ! Clients::get( (int) $row['client_pk'] ) ) {
			return null;
		}
		return $row;
	}

	/** Records use at most once a minute, for "last used" on the Connected apps screen. */
	public static function touch( array $row ): void {
		global $wpdb;
		$now = time();
		if ( (int) $row['last_used_at'] < $now - self::TOUCH_EVERY ) {
			$wpdb->update( Schema::tokens(), array( 'last_used_at' => $now ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	private static function find( string $token, string $type ): ?array {
		global $wpdb;
		$prefix = 'access' === $type ? self::ACCESS_PREFIX : self::REFRESH_PREFIX;
		if ( 0 !== strpos( $token, $prefix ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::tokens() . ' WHERE token_hash = %s AND type = %s', Http::hash( $token ), $type ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		return $row ?: null;
	}

	/**
	 * RFC 7009. Revoking a refresh token revokes its whole family; revoking an
	 * access token revokes that token. Unknown tokens and tokens of other
	 * clients are ignored, as the RFC requires.
	 */
	public static function revoke( string $token, array $client ): void {
		foreach ( array( 'refresh', 'access' ) as $type ) {
			$row = self::find( $token, $type );
			if ( ! $row || (int) $row['client_pk'] !== $client['id'] ) {
				continue;
			}
			if ( 'refresh' === $type ) {
				self::revoke_family( (string) $row['family_id'] );
			} else {
				self::revoke_id( (int) $row['id'] );
			}
		}
	}

	public static function revoke_family( string $family ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET revoked_at = %d WHERE revoked_at IS NULL AND family_id = %s', time(), $family ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	public static function revoke_code_tokens( int $code_id ): void {
		global $wpdb;
		$families = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT family_id FROM ' . Schema::tokens() . ' WHERE code_id = %d', $code_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		foreach ( $families as $family ) {
			self::revoke_family( (string) $family );
		}
	}

	/** Revokes a user's tokens: for one client, or for every client when $client_pk is null. */
	public static function revoke_user( int $user_id, ?int $client_pk = null ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( null === $client_pk ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET revoked_at = %d WHERE revoked_at IS NULL AND user_id = %d', time(), $user_id ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET revoked_at = %d WHERE revoked_at IS NULL AND user_id = %d AND client_pk = %d', time(), $user_id, $client_pk ) );
		}
		// phpcs:enable
	}

	private static function revoke_id( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens() . ' SET revoked_at = %d WHERE revoked_at IS NULL AND id = %d', time(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	public static function delete_user( int $user_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::tokens(), array( 'user_id' => $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Schema::codes(), array( 'user_id' => $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Live connections, one per user and client.
	 *
	 * @return array<int, array{user_id: int, client: array, first_authorized: int, last_used: ?int}>
	 */
	public static function connections( ?int $user_id = null ): array {
		global $wpdb;
		$sql = 'SELECT user_id, client_pk, MIN(created_at) AS first_authorized, MAX(last_used_at) AS last_used FROM ' . Schema::tokens() . ' WHERE revoked_at IS NULL AND expires_at > %d';
		$args = array( time() );
		if ( null !== $user_id ) {
			$sql   .= ' AND user_id = %d';
			$args[] = $user_id;
		}
		$sql .= ' GROUP BY user_id, client_pk ORDER BY first_authorized DESC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

		$connections = array();
		foreach ( (array) $rows as $row ) {
			$client = Clients::get( (int) $row['client_pk'] );
			if ( $client ) {
				$connections[] = array(
					'user_id'          => (int) $row['user_id'],
					'client'           => $client,
					'first_authorized' => (int) $row['first_authorized'],
					'last_used'        => $row['last_used'] ? (int) $row['last_used'] : null,
				);
			}
		}
		return $connections;
	}

	/** Hourly: drops expired codes and tokens, and registrations never used for an authorization within a day. */
	public static function cleanup(): void {
		global $wpdb;
		$day_ago = time() - DAY_IN_SECONDS;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::codes() . ' WHERE expires_at < %d', $day_ago ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::tokens() . ' WHERE expires_at < %d', $day_ago ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::clients() . " WHERE type = 'dcr' AND last_authorized_at IS NULL AND created_at < %d", $day_ago ) );
		// A metadata-document client is only a cache of its document: drop it a day after the
		// document expires unless a live code or token still points at it. It is fetched again on next use.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . Schema::clients() . " WHERE type = 'cimd' AND metadata_expires_at < %d"
				. ' AND id NOT IN (SELECT client_pk FROM ' . Schema::tokens() . ' WHERE expires_at >= %d)'
				. ' AND id NOT IN (SELECT client_pk FROM ' . Schema::codes() . ' WHERE expires_at >= %d)',
				$day_ago,
				time(),
				time()
			)
		);
		// phpcs:enable
	}
}
