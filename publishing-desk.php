<?php
/**
 * Plugin Name:       Publishing Desk
 * Plugin URI:        https://github.com/artetecha/publishing-desk
 * Description:       Lets any MCP-capable AI assistant hand a finished article to WordPress: blocks, footnotes, taxonomies, excerpt and a generated, fully described hero image, saved as a draft for a human to publish.
 * Version:           0.1.1
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  mcp-adapter
 * Author:            ArteTecha
 * Author URI:        https://artetecha.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       publishing-desk
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'PUBLISHING_DESK_VERSION', '0.1.1' );
define( 'PUBLISHING_DESK_FILE', __FILE__ );
define( 'PUBLISHING_DESK_DIR', __DIR__ );

// Composer's autoloader when installed as a package or built for release; a PSR-4 fallback for src/ otherwise.
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'PublishingDesk\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( PublishingDesk\OAuth\Schema::class, 'install' ) );
register_deactivation_hook( __FILE__, array( PublishingDesk\OAuth\OAuth::class, 'deactivate' ) );

PublishingDesk\Plugin::boot();
