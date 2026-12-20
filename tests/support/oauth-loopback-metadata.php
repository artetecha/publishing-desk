<?php
/**
 * Plugin Name: Publishing Desk test: loopback client metadata
 * Description: Test-only mu-plugin. Lets the OAuth tests serve a Client ID Metadata Document from a second local PHP server. Publishing Desk honours this filter only when WP_ENVIRONMENT_TYPE is "local".
 *
 * tests/bin/install-wp.sh copies this file into wp-content/mu-plugins/.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_filter( 'publishing_desk_oauth_allow_loopback_client_metadata', '__return_true' );
