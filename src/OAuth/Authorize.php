<?php
/**
 * The authorization endpoint: a front-end page, not REST. It sends the user
 * through the normal WordPress login, then shows a consent screen every time.
 *
 * The client_id and redirect_uri are validated before anything redirects: if
 * either is wrong the user sees an error page and is never sent anywhere
 * (no open redirect). Every later error goes back to the client with
 * error, state and iss.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

use PublishingDesk\Abilities\Articles;

defined( 'ABSPATH' ) || exit;

final class Authorize {

	private const PARAMS = array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope' );

	/** Handles GET (show the screen) and POST (the user's decision). Always ends the request. */
	public static function handle(): void {
		self::security_headers();

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification -- The nonce is checked below, before the decision is acted on.
		$source = $is_post ? $_POST : $_GET;
		$params = array();
		foreach ( self::PARAMS as $name ) {
			if ( isset( $source[ $name ] ) && is_string( $source[ $name ] ) ) {
				$params[ $name ] = (string) wp_unslash( $source[ $name ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated field by field below; sanitising would alter state and URIs.
			}
		}

		if ( ! Http::transport_allowed() ) {
			self::error_page( __( 'This sign-in page only works over HTTPS.', 'publishing-desk' ) );
		}

		// 1. Client and redirect URI: errors here are shown, never redirected.
		$client = Clients::resolve( $params['client_id'] ?? '' );
		if ( is_wp_error( $client ) ) {
			self::error_page( __( 'The application asking for access could not be identified.', 'publishing-desk' ), $client->get_error_message() );
		}
		$redirect_uri = $params['redirect_uri'] ?? '';
		if ( '' === $redirect_uri || ! Clients::redirect_uri_registered( $client, $redirect_uri ) ) {
			self::error_page( __( 'The application asked to send you to an address it has not registered, so you have not been sent anywhere.', 'publishing-desk' ), 'redirect_uri: ' . $redirect_uri );
		}
		if ( ! Clients::trusted( $client, $redirect_uri ) ) {
			/* translators: %s: host name. */
			self::error_page( sprintf( __( 'This site only accepts applications from approved hosts, and %s is not one of them.', 'publishing-desk' ), Clients::origin_host( $client, $redirect_uri ) ) );
		}

		// 2. Everything else is reported back to the client.
		$state = $params['state'] ?? null;
		if ( 'code' !== ( $params['response_type'] ?? '' ) ) {
			self::redirect_error( $redirect_uri, $state, 'unsupported_response_type', 'response_type must be "code".' );
		}
		if ( 'S256' !== ( $params['code_challenge_method'] ?? '' ) ) {
			self::redirect_error( $redirect_uri, $state, 'invalid_request', 'PKCE is required with code_challenge_method "S256"; "plain" is not accepted.' );
		}
		$challenge = $params['code_challenge'] ?? '';
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}\z/', $challenge ) ) {
			self::redirect_error( $redirect_uri, $state, 'invalid_request', 'code_challenge is missing or malformed.' );
		}
		$resource = Urls::resource();
		if ( isset( $params['resource'] ) && ! Urls::same_resource( $params['resource'], $resource ) ) {
			self::redirect_error( $redirect_uri, $state, 'invalid_target', 'resource must be ' . $resource . '.' );
		}
		$scopes = Scope::parse( $params['scope'] ?? '' );
		if ( null === $scopes ) {
			self::redirect_error( $redirect_uri, $state, 'invalid_scope', 'The only scope is "' . Urls::SCOPE . '".' );
		}
		$scope = implode( ' ', $scopes );

		// 3. The user.
		$here = add_query_arg( array_map( 'rawurlencode', $params ), Urls::authorization_endpoint() );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $here ) );
			exit;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			self::redirect_error( $redirect_uri, $state, 'access_denied', 'This WordPress account cannot create posts, so it cannot connect an assistant.' );
		}

		$nonce_action = self::nonce_action( $params );
		if ( ! $is_post ) {
			self::consent_page( $client, $params, $redirect_uri, $nonce_action, $here );
		}

		// 4. The decision.
		if ( ! wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', $nonce_action ) ) {
			self::error_page( __( 'This approval form has expired. Go back to the application and connect again.', 'publishing-desk' ) );
		}
		if ( 'approve' !== ( isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '' ) ) {
			self::redirect_error( $redirect_uri, $state, 'access_denied', 'The user declined.' );
		}

		$code = Tokens::create_code( $client, get_current_user_id(), $redirect_uri, $challenge, $resource, $scope );
		Clients::mark_authorized( $client['id'] );
		self::redirect( $redirect_uri, array_filter( array( 'code' => $code, 'state' => $state ), static fn( $v ) => null !== $v ) + array( 'iss' => Urls::issuer() ) );
	}

	private static function nonce_action( array $params ): string {
		$bound = array_intersect_key( $params, array_flip( array( 'client_id', 'redirect_uri', 'code_challenge', 'state', 'resource', 'scope' ) ) );
		ksort( $bound );
		return 'publishing_desk_oauth_' . Http::hash( (string) wp_json_encode( $bound ) );
	}

	private static function security_headers(): void {
		nocache_headers();
		header( 'Cache-Control: no-store' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	private static function redirect_error( string $redirect_uri, ?string $state, string $error, string $description ): void {
		$params = array(
			'error'             => $error,
			'error_description' => $description,
		);
		if ( null !== $state ) {
			$params['state'] = $state;
		}
		self::redirect( $redirect_uri, $params + array( 'iss' => Urls::issuer() ) );
	}

	/** Redirects to a validated, registered redirect URI. Never called with anything else. */
	private static function redirect( string $redirect_uri, array $params ): void {
		$separator = false === strpos( $redirect_uri, '?' ) ? '?' : '&';
		$location  = $redirect_uri . $separator . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		status_header( 302 );
		header( 'Location: ' . $location );
		exit;
	}

	private static function error_page( string $message, string $detail = '' ): void {
		$body = '<p>' . esc_html( $message ) . '</p>';
		if ( '' !== $detail ) {
			$body .= '<p class="detail">' . esc_html( $detail ) . '</p>';
		}
		self::page( __( 'Cannot connect', 'publishing-desk' ), $body, 400 );
	}

	private static function consent_page( array $client, array $params, string $redirect_uri, string $nonce_action, string $here ): void {
		$user          = wp_get_current_user();
		$host          = Clients::origin_host( $client, $redirect_uri );
		$redirect_host = strtolower( (string) wp_parse_url( $redirect_uri, PHP_URL_HOST ) );
		$site          = wp_strip_all_tags( get_bloginfo( 'name' ) ) ?: wp_parse_url( home_url(), PHP_URL_HOST );
		$statuses      = Articles::allowed_statuses();

		ob_start();
		?>
		<p class="app"><strong><?php echo esc_html( $client['client_name'] ); ?></strong><br>
			<?php
			/* translators: %s: host name. */
			printf( esc_html__( 'from %s', 'publishing-desk' ), '<span class="host">' . esc_html( $host ) . '</span>' );
			?>
		</p>
		<?php if ( 'dcr' === $client['type'] ) : ?>
			<p class="warning"><?php esc_html_e( 'The application chose this name itself and it has not been checked. Only continue if you started this connection and recognise the address above.', 'publishing-desk' ); ?></p>
		<?php endif; ?>
		<?php if ( Http::is_loopback_host( $redirect_host ) ) : ?>
			<p class="warning"><?php esc_html_e( 'After you approve, you will be sent to a program running on your own computer (localhost). Only continue if you started this connection from that computer.', 'publishing-desk' ); ?></p>
		<?php elseif ( $redirect_host !== $host ) : ?>
			<p>
				<?php
				/* translators: %s: host name. */
				printf( esc_html__( 'You will be sent back to %s.', 'publishing-desk' ), '<span class="host">' . esc_html( $redirect_host ) . '</span>' );
				?>
			</p>
		<?php endif; ?>

		<p>
			<?php
			/* translators: 1: site name, 2: user display name, 3: user login. */
			printf( esc_html__( 'It wants to work on %1$s as %2$s (%3$s).', 'publishing-desk' ), '<strong>' . esc_html( $site ) . '</strong>', esc_html( $user->display_name ), esc_html( $user->user_login ) );
			?>
			<a href="<?php echo esc_url( wp_logout_url( $here ) ); ?>"><?php esc_html_e( 'Not you? Switch account', 'publishing-desk' ); ?></a>
		</p>

		<p><?php esc_html_e( 'It will be able to:', 'publishing-desk' ); ?></p>
		<ul>
			<li><?php esc_html_e( 'read the site\'s categories, tags, editorial guidelines and your recent posts', 'publishing-desk' ); ?></li>
			<li><?php esc_html_e( 'create draft posts with you as the author, and edit drafts your account can edit', 'publishing-desk' ); ?></li>
			<?php if ( current_user_can( 'upload_files' ) ) : ?>
				<li><?php esc_html_e( 'upload and generate images in the media library', 'publishing-desk' ); ?></li>
			<?php endif; ?>
			<?php if ( in_array( 'publish', $statuses, true ) ) : ?>
				<li><strong><?php esc_html_e( 'publish posts immediately (this site allows it)', 'publishing-desk' ); ?></strong></li>
			<?php elseif ( in_array( 'future', $statuses, true ) ) : ?>
				<li><?php esc_html_e( 'schedule posts for later', 'publishing-desk' ); ?></li>
			<?php endif; ?>
		</ul>
		<?php if ( ! in_array( 'publish', $statuses, true ) ) : ?>
			<p><?php esc_html_e( 'It cannot publish: publishing stays with you, in WordPress.', 'publishing-desk' ); ?></p>
		<?php endif; ?>
		<p class="small"><?php esc_html_e( 'Access lasts until you revoke it under Connected apps on your profile, or change your password.', 'publishing-desk' ); ?></p>

		<form method="post" action="<?php echo esc_url( Urls::authorization_endpoint() ); ?>">
			<?php
			foreach ( $params as $name => $value ) {
				printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
			}
			wp_nonce_field( $nonce_action, '_wpnonce', false );
			?>
			<button type="submit" name="decision" value="approve" class="primary"><?php esc_html_e( 'Approve', 'publishing-desk' ); ?></button>
			<button type="submit" name="decision" value="deny"><?php esc_html_e( 'Deny', 'publishing-desk' ); ?></button>
		</form>
		<?php
		/* translators: %s: application name. */
		self::page( sprintf( __( 'Connect %s?', 'publishing-desk' ), $client['client_name'] ), (string) ob_get_clean(), 200 );
	}

	/** A small standalone page. $body is already escaped HTML. */
	private static function page( string $title, string $body, int $status ): void {
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title ); ?></title>
<style>
body{margin:0;background:#f0f0f1;color:#1e1e1e;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
main{max-width:460px;margin:8vh auto;padding:32px;background:#fff;border:1px solid #dcdcde;border-radius:8px}
h1{font-size:22px;margin:0 0 16px}.app{font-size:18px}.host{font-family:ui-monospace,Menlo,monospace;background:#f6f7f7;padding:1px 4px;border-radius:3px}
.warning{background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px}.detail,.small{color:#50575e;font-size:14px;word-break:break-all}
button{font:inherit;padding:8px 18px;margin:16px 8px 0 0;border:1px solid #2271b1;border-radius:4px;background:#fff;color:#2271b1;cursor:pointer}
button.primary{background:#2271b1;color:#fff}
</style>
</head>
<body><main>
<h1><?php echo esc_html( $title ); ?></h1>
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it was built. ?>
</main></body>
</html>
		<?php
		exit;
	}
}
