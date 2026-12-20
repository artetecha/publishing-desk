<?php
/**
 * Image generation through OpenRouter's images endpoint, which fronts
 * several model families (Gemini, GPT Image, FLUX, Seedream and others)
 * behind one key.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Images;

use PublishingDesk\Config;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class OpenRouterProvider implements ImageProvider {

	private const ENDPOINT = 'https://openrouter.ai/api/v1/images';

	public function id(): string {
		return 'openrouter';
	}

	public function is_configured(): bool {
		return '' !== (string) Config::get( 'PUBLISHING_DESK_OPENROUTER_API_KEY' );
	}

	public function generate( string $prompt, array $options ) {
		$model = (string) ( $options['model'] ?? '' ) ?: (string) Config::get( 'PUBLISHING_DESK_IMAGE_MODEL' );

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 180,
				'headers' => array(
					'Authorization' => 'Bearer ' . Config::get( 'PUBLISHING_DESK_OPENROUTER_API_KEY' ),
					'Content-Type'  => 'application/json',
					// OpenRouter's optional app attribution.
					'HTTP-Referer'  => home_url( '/' ),
					'X-Title'       => 'Publishing Desk (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
				),
				'body'    => wp_json_encode(
					array(
						'model'           => $model,
						'prompt'          => $prompt,
						'aspect_ratio'    => $options['aspect_ratio'] ?? '16:9',
						'response_format' => 'b64_json',
						'n'               => 1,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $data ) ) {
			$message = is_array( $data ) ? ( $data['error']['message'] ?? wp_json_encode( $data ) ) : wp_remote_retrieve_body( $response );
			return new WP_Error( 'publishing_desk_provider_error', sprintf( 'OpenRouter returned HTTP %d: %s', $status, wp_strip_all_tags( (string) $message ) ) );
		}

		$image = $data['data'][0] ?? null;
		if ( ! empty( $image['b64_json'] ) ) {
			$bytes = base64_decode( $image['b64_json'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		} elseif ( ! empty( $image['url'] ) ) {
			$download = wp_safe_remote_get( $image['url'], array( 'timeout' => 60 ) );
			$bytes    = is_wp_error( $download ) ? false : wp_remote_retrieve_body( $download );
		} else {
			$bytes = false;
		}
		if ( false === $bytes || '' === $bytes ) {
			return new WP_Error( 'publishing_desk_provider_empty', 'OpenRouter returned no image data.' );
		}

		return array(
			'bytes'     => $bytes,
			'mime_type' => (string) ( $image['media_type'] ?? 'image/png' ),
			'model'     => $model,
			'cost'      => isset( $data['usage']['cost'] ) ? (float) $data['usage']['cost'] : null,
		);
	}
}
