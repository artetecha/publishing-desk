<?php
/**
 * Plugin Name: Publishing Desk test: early current user
 * Description: Test-only mu-plugin. Asks for the current user on plugins_loaded, before WordPress creates $wp_rewrite, as some plugins do. Bearer token checks must not depend on it.
 *
 * tests/bin/install-wp.sh copies this file into wp-content/mu-plugins/.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_action( 'plugins_loaded', 'get_current_user_id', 0 );
