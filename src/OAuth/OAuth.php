<?php
/**
 * Wires OAuth 2.1 into WordPress. The site is both the authorization server
 * and the protected resource; users sign in with their WordPress account.
 * Application Passwords keep working alongside it, unchanged.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

defined( 'ABSPATH' ) || exit;

final class OAuth {

	public static function boot(): void {
		add_action( 'init', array( Schema::class, 'maybe_upgrade' ), 5 );
		add_action( Schema::CLEANUP_HOOK, array( Tokens::class, 'cleanup' ) );

		// Front end: /.well-known/ documents and the authorization page, before WordPress routes the request.
		add_action( 'parse_request', array( self::class, 'route' ), 0 );

		// REST: token, registration and revocation endpoints.
		add_action( 'rest_api_init', array( Endpoints::class, 'register' ) );
		add_filter( 'rest_pre_serve_request', array( Endpoints::class, 'cors' ), 20 );
		add_filter( 'application_password_is_api_request', array( Endpoints::class, 'application_passwords' ) );

		// Resource server: Bearer tokens on the MCP route only.
		add_filter( 'determine_current_user', array( Bearer::class, 'determine_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( Bearer::class, 'guard' ), 99 );
		add_filter( 'rest_pre_dispatch', array( Bearer::class, 'enforce_route' ), 0, 3 );
		add_action( 'wp', array( Bearer::class, 'enforce_rest' ), 0 );
		add_action( 'admin_init', array( Bearer::class, 'enforce_rest' ), 0 );
		add_filter( 'rest_post_dispatch', array( Bearer::class, 'challenge' ), 99 );
		add_filter( 'rest_allowed_cors_headers', array( Bearer::class, 'allowed_cors_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( Bearer::class, 'exposed_cors_headers' ) );

		// Revoke a user's tokens when their password changes, and delete them with the user.
		add_action( 'profile_update', array( self::class, 'password_changed_on_update' ), 10, 2 );
		add_action( 'after_password_reset', static fn( $user ) => Tokens::revoke_user( (int) $user->ID ) );
		add_action( 'wp_set_password', static fn( $password, $user_id ) => Tokens::revoke_user( (int) $user_id ), 10, 2 );
		add_action( 'deleted_user', static fn( $user_id ) => Tokens::delete_user( (int) $user_id ) );

		if ( is_admin() ) {
			ConnectedApps::boot();
		}
	}

	public static function route(): void {
		WellKnown::maybe_serve();
		if ( Urls::is_authorize_request() ) {
			Authorize::handle();
		}
	}

	/**
	 * @param int      $user_id       User ID.
	 * @param \WP_User $old_user_data User before the update.
	 */
	public static function password_changed_on_update( $user_id, $old_user_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && $old_user_data instanceof \WP_User && $user->user_pass !== $old_user_data->user_pass ) {
			Tokens::revoke_user( (int) $user_id );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Schema::CLEANUP_HOOK );
	}
}
