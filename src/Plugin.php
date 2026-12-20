<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk;

use PublishingDesk\Abilities\Articles;
use PublishingDesk\Abilities\Registry;
use PublishingDesk\OAuth\OAuth;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public const MCP_NAMESPACE = 'publishing-desk';
	public const MCP_ROUTE     = 'mcp';

	public static function boot(): void {
		add_action( 'wp_abilities_api_categories_init', array( Registry::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Registry::class, 'register' ) );
		add_action( 'mcp_adapter_init', array( self::class, 'register_mcp_server' ) );
		add_action( 'init', array( self::class, 'register_meta' ) );
		add_action( 'wp_head', array( Frontend::class, 'head' ), 1 );

		OAuth::boot();

		if ( is_admin() ) {
			Admin::boot();
		}
	}

	public static function endpoint(): string {
		return rest_url( self::MCP_NAMESPACE . '/' . self::MCP_ROUTE );
	}

	/**
	 * A dedicated MCP server lists each ability as its own tool, with its full
	 * schema, so clients call save-article directly rather than through the
	 * default server's discover/execute indirection.
	 *
	 * @param \WP\MCP\Core\McpAdapter $adapter Adapter instance.
	 */
	public static function register_mcp_server( $adapter ): void {
		$result = $adapter->create_server(
			'publishing-desk',
			self::MCP_NAMESPACE,
			self::MCP_ROUTE,
			sprintf( 'Publishing Desk: %s', wp_strip_all_tags( get_bloginfo( 'name' ) ) ),
			'Hand finished articles and hero images to this WordPress site as drafts. Start with publishing-desk-get-site-profile.',
			PUBLISHING_DESK_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			Registry::ABILITIES,
			array(),
			array(),
			static function () {
				if ( ! is_user_logged_in() ) {
					return new \WP_Error( 'publishing_desk_unauthenticated', 'Sign in with OAuth, or authenticate with a WordPress username and Application Password.', array( 'status' => 401 ) );
				}
				return current_user_can( 'edit_posts' );
			}
		);

		if ( is_wp_error( $result ) ) {
			_doing_it_wrong( __METHOD__, esc_html( $result->get_error_message() ), PUBLISHING_DESK_VERSION );
		}
	}

	public static function register_meta(): void {
		register_post_meta(
			'post',
			Articles::TRANSLATIONS_META,
			array(
				'type'          => 'array',
				'single'        => true,
				'default'       => array(),
				'auth_callback' => static fn( $allowed, $key, $post_id ) => current_user_can( 'edit_post', $post_id ),
				'show_in_rest'  => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'locale' => array( 'type' => 'string' ),
								'url'    => array( 'type' => 'string', 'format' => 'uri' ),
							),
						),
					),
				),
			)
		);
	}
}
