<?php
/**
 * Resolves the configured image provider.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Images;

use PublishingDesk\Config;

defined( 'ABSPATH' ) || exit;

final class Providers {

	/** @return array<string, ImageProvider> */
	public static function all(): array {
		$providers = array( 'openrouter' => new OpenRouterProvider() );

		/**
		 * Filters the available image providers.
		 *
		 * @param array<string, ImageProvider> $providers Provider ID => instance.
		 */
		$providers = (array) apply_filters( 'publishing_desk_image_providers', $providers );

		return array_filter( $providers, static fn( $provider ) => $provider instanceof ImageProvider );
	}

	public static function current(): ?ImageProvider {
		return self::all()[ (string) Config::get( 'PUBLISHING_DESK_IMAGE_PROVIDER' ) ] ?? null;
	}
}
