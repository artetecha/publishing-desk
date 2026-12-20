<?php
/**
 * Settings → Publishing Desk: editorial guidelines for agents, and how to connect.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk;

use PublishingDesk\Abilities\SiteProfile;
use PublishingDesk\Images\Providers;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const PAGE = 'publishing-desk';

	public static function boot(): void {
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PUBLISHING_DESK_FILE ), array( self::class, 'action_links' ) );
	}

	public static function register_settings(): void {
		register_setting(
			self::PAGE,
			SiteProfile::GUIDELINES_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
				'show_in_rest'      => false,
			)
		);
	}

	public static function menu(): void {
		add_options_page( __( 'Publishing Desk', 'publishing-desk' ), __( 'Publishing Desk', 'publishing-desk' ), 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'publishing-desk' ) ) );
		return $links;
	}

	public static function render(): void {
		$endpoint = Plugin::endpoint();
		$provider = Providers::current();
		$user     = wp_get_current_user();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Publishing Desk', 'publishing-desk' ); ?></h1>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<h2><?php esc_html_e( 'Editorial guidelines', 'publishing-desk' ); ?></h2>
				<p><?php esc_html_e( 'Every assistant reads these before preparing a post: language and spelling, how to choose categories and tags, excerpt style, image style, anything your site does its own way.', 'publishing-desk' ); ?></p>
				<textarea name="<?php echo esc_attr( SiteProfile::GUIDELINES_OPTION ); ?>" rows="12" class="large-text code"><?php echo esc_textarea( (string) get_option( SiteProfile::GUIDELINES_OPTION, '' ) ); ?></textarea>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Connect an assistant', 'publishing-desk' ); ?></h2>
			<p>
				<?php esc_html_e( 'MCP endpoint (Streamable HTTP):', 'publishing-desk' ); ?>
				<code><?php echo esc_html( $endpoint ); ?></code>
			</p>

			<h3><?php esc_html_e( 'Sign in (OAuth)', 'publishing-desk' ); ?></h3>
			<p><?php esc_html_e( 'For web and desktop apps that support OAuth, such as claude.ai custom connectors, Claude Code and MCP Inspector: paste the endpoint URL above into the app. It sends you to this site to sign in and approve the connection. Each user connects with their own account, and can see and revoke connected apps on their profile.', 'publishing-desk' ); ?></p>
			<pre style="background:#fff;padding:12px;overflow:auto">claude mcp add --transport http publishing-desk <?php echo esc_html( $endpoint ); ?></pre>
			<?php if ( ! \PublishingDesk\OAuth\Http::transport_allowed() ) : ?>
				<p class="notice notice-warning inline" style="padding:8px 12px"><?php esc_html_e( 'This page was not loaded over HTTPS, so sign-in is refused. If the site sits behind a proxy or CDN that terminates TLS, WordPress must be told the request was secure: see the README.', 'publishing-desk' ); ?></p>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Application Password (HTTP header)', 'publishing-desk' ); ?></h3>
			<p><?php esc_html_e( 'For clients configured with a fixed Authorization header, and for automation such as n8n:', 'publishing-desk' ); ?></p>
			<ol>
				<li>
					<?php
					printf(
						/* translators: %s: link to the user profile screen. */
						esc_html__( 'Create an Application Password on %s. Use an account with the Editor role or below if the assistant only needs to write posts.', 'publishing-desk' ),
						'<a href="' . esc_url( admin_url( 'profile.php#application-passwords-section' ) ) . '">' . esc_html__( 'your profile', 'publishing-desk' ) . '</a>'
					);
					?>
				</li>
				<li><?php esc_html_e( 'Give your client the endpoint and an Authorization header with HTTP Basic credentials (username:application-password, base64-encoded).', 'publishing-desk' ); ?></li>
			</ol>
			<p><?php esc_html_e( 'Claude Code:', 'publishing-desk' ); ?></p>
			<pre style="background:#fff;padding:12px;overflow:auto">claude mcp add --transport http publishing-desk <?php echo esc_html( $endpoint ); ?> \
  --header "Authorization: Basic $(printf '%s' '<?php echo esc_html( $user->user_login ); ?>:APPLICATION PASSWORD' | base64)"</pre>
			<p><?php esc_html_e( 'Clients configured with JSON (Claude Desktop via mcp-remote, Cursor, LibreChat and others):', 'publishing-desk' ); ?></p>
			<pre style="background:#fff;padding:12px;overflow:auto">{
  "mcpServers": {
    "publishing-desk": {
      "type": "streamable-http",
      "url": "<?php echo esc_html( $endpoint ); ?>",
      "headers": { "Authorization": "Basic BASE64(<?php echo esc_html( $user->user_login ); ?>:APPLICATION PASSWORD)" }
    }
  }
}</pre>

			<h2><?php esc_html_e( 'Status', 'publishing-desk' ); ?></h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr><td><?php esc_html_e( 'Image generation', 'publishing-desk' ); ?></td><td>
						<?php
						if ( $provider && $provider->is_configured() ) {
							printf( '%s — %s', esc_html( $provider->id() ), esc_html( (string) Config::get( 'PUBLISHING_DESK_IMAGE_MODEL' ) ) );
						} else {
							esc_html_e( 'Not configured. Set PUBLISHING_DESK_OPENROUTER_API_KEY as a constant or environment variable.', 'publishing-desk' );
						}
						?>
					</td></tr>
					<tr><td><?php esc_html_e( 'Assistants may publish', 'publishing-desk' ); ?></td><td><?php echo Config::flag( 'PUBLISHING_DESK_ALLOW_PUBLISH' ) ? esc_html__( 'Yes', 'publishing-desk' ) : esc_html__( 'No: drafts and pending review only (PUBLISHING_DESK_ALLOW_PUBLISH)', 'publishing-desk' ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Assistants may schedule', 'publishing-desk' ); ?></td><td><?php echo Config::flag( 'PUBLISHING_DESK_ALLOW_SCHEDULE' ) ? esc_html__( 'Yes, for users who can publish', 'publishing-desk' ) : esc_html__( 'No', 'publishing-desk' ); ?></td></tr>
				</tbody>
			</table>

			<?php \PublishingDesk\OAuth\ConnectedApps::summary(); ?>
		</div>
		<?php
	}
}
