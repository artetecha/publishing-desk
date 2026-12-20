<?php
/**
 * Plugin Name: Publishing Desk test image provider
 * Description: Test-only mu-plugin. Registers an image provider with the ID "fake" that draws a PNG locally and selects it, so tests never call a real image API and need no API key.
 *
 * tests/bin/install-wp.sh copies this file into wp-content/mu-plugins/.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_filter(
	'publishing_desk_image_providers',
	static function ( array $providers ): array {
		// Mu-plugins load before Publishing Desk, so the interface only exists once this filter runs.
		if ( ! interface_exists( \PublishingDesk\Images\ImageProvider::class ) ) {
			return $providers;
		}

		$providers['fake'] = new class() implements \PublishingDesk\Images\ImageProvider {

			public function id(): string {
				return 'fake';
			}

			public function is_configured(): bool {
				return function_exists( 'imagecreatetruecolor' );
			}

			/**
			 * Draws a 2560 px wide PNG in the requested aspect ratio (2560x1440 for 16:9),
			 * wider than the default 2048 px limit, so tests can check the down-scaling.
			 */
			public function generate( string $prompt, array $options ) {
				[ $w, $h ] = array_map( 'intval', explode( ':', (string) ( $options['aspect_ratio'] ?? '16:9' ) ) + array( 16, 9 ) );
				$width     = 2560;
				$height    = (int) round( $width * max( 1, $h ) / max( 1, $w ) );

				$image = imagecreatetruecolor( $width, $height );
				imagefill( $image, 0, 0, imagecolorallocate( $image, 32, 64, 128 ) );
				imagefilledrectangle( $image, (int) ( $width / 4 ), (int) ( $height / 4 ), (int) ( $width * 3 / 4 ), (int) ( $height * 3 / 4 ), imagecolorallocate( $image, 240, 200, 80 ) );

				ob_start();
				imagepng( $image );
				$bytes = (string) ob_get_clean();

				return array(
					'bytes'     => $bytes,
					'mime_type' => 'image/png',
					'model'     => 'fake/test-pattern',
					'cost'      => 0.0,
				);
			}
		};

		return $providers;
	}
);

add_filter(
	'publishing_desk_config',
	static function ( array $values ): array {
		$values['PUBLISHING_DESK_IMAGE_PROVIDER'] = 'fake';
		return $values;
	}
);
