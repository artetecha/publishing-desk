<?php
/**
 * "Connected apps": each user's OAuth connections on their profile screen,
 * and a summary of everyone's for administrators on Settings → Publishing Desk.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

defined( 'ABSPATH' ) || exit;

final class ConnectedApps {

	private const ACTION = 'publishing_desk_revoke_app';

	public static function boot(): void {
		add_action( 'show_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_revoke' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function profile_section( \WP_User $user ): void {
		if ( ! current_user_can( 'edit_user', $user->ID ) || ! user_can( $user, 'edit_posts' ) ) {
			return;
		}
		$connections = Tokens::connections( $user->ID );
		?>
		<h2 id="publishing-desk-connected-apps"><?php esc_html_e( 'Connected apps', 'publishing-desk' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Assistants connected to Publishing Desk by signing in with this account. Changing the password revokes them all.', 'publishing-desk' ); ?></p>
		<?php
		if ( ! $connections ) {
			echo '<p>' . esc_html__( 'None.', 'publishing-desk' ) . '</p>';
			return;
		}
		self::table( $connections, false );
		if ( count( $connections ) > 1 ) {
			printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( self::revoke_url( $user->ID, 0 ) ), esc_html__( 'Revoke all', 'publishing-desk' ) );
		}
	}

	/** Shown on Settings → Publishing Desk to administrators. */
	public static function summary(): void {
		$connections = Tokens::connections();
		?>
		<h2><?php esc_html_e( 'Connected apps', 'publishing-desk' ); ?></h2>
		<?php
		if ( ! $connections ) {
			echo '<p>' . esc_html__( 'No assistant is connected through OAuth.', 'publishing-desk' ) . '</p>';
			return;
		}
		self::table( $connections, true );
	}

	private static function table( array $connections, bool $show_user ): void {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<table class="widefat striped" style="max-width:900px">
			<thead><tr>
				<?php
                if ( $show_user ) :
					?>
                    <th><?php esc_html_e( 'User', 'publishing-desk' ); ?></th><?php endif; ?>
				<th><?php esc_html_e( 'App', 'publishing-desk' ); ?></th>
				<th><?php esc_html_e( 'From', 'publishing-desk' ); ?></th>
				<th><?php esc_html_e( 'First authorised', 'publishing-desk' ); ?></th>
				<th><?php esc_html_e( 'Last used', 'publishing-desk' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $connections as $connection ) :
				$client = $connection['client'];
				$host   = 'cimd' === $client['type']
					? (string) wp_parse_url( $client['client_id'], PHP_URL_HOST )
					: implode( ', ', array_unique( array_map( static fn( $uri ) => (string) wp_parse_url( $uri, PHP_URL_HOST ), $client['redirect_uris'] ) ) );
				$user   = get_userdata( $connection['user_id'] );
				?>
				<tr>
					<?php
                    if ( $show_user ) :
						?>
                        <td><?php echo esc_html( $user ? $user->user_login : '#' . $connection['user_id'] ); ?></td><?php endif; ?>
					<td><?php echo esc_html( $client['client_name'] ); ?><?php echo 'dcr' === $client['type'] ? ' <span class="description">(' . esc_html__( 'self-declared name', 'publishing-desk' ) . ')</span>' : ''; ?></td>
					<td><code><?php echo esc_html( $host ); ?></code></td>
					<td><?php echo esc_html( wp_date( $format, $connection['first_authorized'] ) ); ?></td>
					<td><?php echo $connection['last_used'] ? esc_html( wp_date( $format, $connection['last_used'] ) ) : esc_html__( 'Not yet', 'publishing-desk' ); ?></td>
					<td><a class="button-link-delete" href="<?php echo esc_url( self::revoke_url( $connection['user_id'], $client['id'] ) ); ?>"><?php esc_html_e( 'Revoke', 'publishing-desk' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** $client_pk 0 revokes every app of the user. */
	private static function revoke_url( int $user_id, int $client_pk ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'user'   => $user_id,
					'client' => $client_pk,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $user_id . '_' . $client_pk
		);
	}

	public static function handle_revoke(): void {
		$user_id   = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$client_pk = isset( $_GET['client'] ) ? absint( $_GET['client'] ) : 0;
		check_admin_referer( self::ACTION . '_' . $user_id . '_' . $client_pk );
		if ( ! $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
			wp_die( esc_html__( 'You cannot revoke apps for this user.', 'publishing-desk' ), 403 );
		}
		Tokens::revoke_user( $user_id, $client_pk ?: null );
		wp_safe_redirect( add_query_arg( 'publishing-desk-revoked', 1, wp_get_referer() ?: admin_url( 'profile.php' ) ) );
		exit;
	}

	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $_GET['publishing-desk-revoked'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Access revoked. The app must sign in again to reconnect.', 'publishing-desk' ) . '</p></div>';
		}
	}
}
