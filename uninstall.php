<?php
/**
 * Runs when the plugin is deleted from WordPress: removes the OAuth tables
 * (clients, codes and tokens), their schema version and the cleanup event.
 * The editorial guidelines option is kept.
 *
 * Posts, images and their metadata stay: they belong to the site.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The plugin is not loaded during uninstall, and Schema needs nothing else.
require_once __DIR__ . '/src/OAuth/Schema.php';

PublishingDesk\OAuth\Schema::drop();
