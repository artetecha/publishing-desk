<?php
/**
 * Contract for text-to-image services.
 *
 * Register another provider with the `publishing_desk_image_providers`
 * filter and select it with PUBLISHING_DESK_IMAGE_PROVIDER.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Images;

use WP_Error;

defined( 'ABSPATH' ) || exit;

interface ImageProvider {

	/** Short identifier, e.g. "openrouter". */
	public function id(): string;

	/** Whether credentials are present. */
	public function is_configured(): bool;

	/**
	 * @param string $prompt  Description of the image.
	 * @param array  $options aspect_ratio (e.g. "16:9"), model (optional override).
	 * @return array{bytes: string, mime_type: string, model: string, cost?: float}|WP_Error
	 */
	public function generate( string $prompt, array $options );
}
