<?php
/**
 * generate-image, import-image, preview-image and delete-image.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Abilities;

use PublishingDesk\Images\Providers;
use PublishingDesk\Media\MediaLibrary;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Images {

	private const DETAIL_KEYS = array( 'alt_text', 'title', 'caption', 'description', 'filename' );

	public static function generate( array $input ) {
		$provider = Providers::current();
		if ( ! $provider || ! $provider->is_configured() ) {
			return new WP_Error( 'publishing_desk_no_provider', 'Image generation is not configured on this site. Ask the site owner to set an image provider API key, or use import-image with an existing image.' );
		}

		$generated = $provider->generate(
			$input['prompt'],
			array(
				'aspect_ratio' => $input['aspect_ratio'] ?? '16:9',
				'model'        => $input['model'] ?? '',
			)
		);
		if ( is_wp_error( $generated ) ) {
			return $generated;
		}

		$details = self::details( $input );

		$attachment_id = MediaLibrary::store(
			$generated['bytes'],
			$details,
			array(
				'type'     => 'generated',
				'provider' => $provider->id(),
				'model'    => $generated['model'],
				'prompt'   => $input['prompt'],
				'cost'     => $generated['cost'] ?? null,
			)
		);
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		return MediaLibrary::describe( $attachment_id ) + array(
			'model' => $generated['model'],
			'cost'  => $generated['cost'] ?? null,
			'next'  => 'Call preview-image to look at it. If it suits the article, pass attachment_id as featured_image_id to save-article; otherwise delete-image and generate again.',
		);
	}

	public static function import( array $input ) {
		$details = self::details( $input );

		if ( ! empty( $input['url'] ) ) {
			$attachment_id = MediaLibrary::import_url( $input['url'], $details );
		} elseif ( ! empty( $input['data_base64'] ) ) {
			$data  = preg_replace( '/^data:[^;]+;base64,/', '', $input['data_base64'] );
			$bytes = base64_decode( (string) $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $bytes ) {
				return new WP_Error( 'publishing_desk_bad_base64', 'data_base64 is not valid base64.' );
			}
			$attachment_id = MediaLibrary::store( $bytes, $details, array( 'type' => 'upload' ) );
		} else {
			return new WP_Error( 'publishing_desk_no_image', 'Give either url or data_base64.' );
		}

		return is_wp_error( $attachment_id ) ? $attachment_id : MediaLibrary::describe( $attachment_id );
	}

	public static function preview( array $input ) {
		$attachment_id = (int) $input['attachment_id'];
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'publishing_desk_not_image', 'That attachment is not an image.' );
		}

		$size = $input['size'] ?? 'medium_large';
		$file = get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['sizes'][ $size ]['file'] ) ) {
			$file = path_join( dirname( $file ), $meta['sizes'][ $size ]['file'] );
		}
		if ( ! $file || ! is_readable( $file ) ) {
			return new WP_Error( 'publishing_desk_missing_file', 'The image file is missing from the uploads directory.' );
		}

		// The MCP Adapter turns this shape into an MCP image content block.
		return array(
			'type'     => 'image',
			'results'  => (string) file_get_contents( $file ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			'mimeType' => wp_get_image_mime( $file ) ?: 'image/jpeg',
		);
	}

	public static function delete( array $input ) {
		$attachment_id = (int) $input['attachment_id'];
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'publishing_desk_not_found', 'No such attachment.' );
		}
		if ( ! get_post_meta( $attachment_id, MediaLibrary::SOURCE_META, true ) ) {
			return new WP_Error( 'publishing_desk_not_ours', 'Only images created through Publishing Desk can be deleted with this tool.' );
		}

		$users = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'meta_key'       => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $attachment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'         => 'ids',
				'posts_per_page' => 5,
			)
		);
		if ( $users ) {
			return new WP_Error( 'publishing_desk_in_use', sprintf( 'The image is the featured image of post(s) %s. Replace it there first.', implode( ', ', $users ) ) );
		}

		return array(
			'deleted'       => (bool) wp_delete_attachment( $attachment_id, true ),
			'attachment_id' => $attachment_id,
		);
	}

	private static function details( array $input ): array {
		$details = array_intersect_key( $input, array_flip( self::DETAIL_KEYS ) );
		if ( empty( $details['title'] ) ) {
			// "abraham-under-the-stars" reads better in the media library as "Abraham under the stars".
			$details['title'] = ! empty( $details['filename'] )
				? ucfirst( trim( str_replace( array( '-', '_' ), ' ', preg_replace( '/\.[a-z0-9]+$/i', '', $details['filename'] ) ) ) )
				: wp_trim_words( (string) ( $input['alt_text'] ?? '' ), 12, '' );
		}
		return $details;
	}
}
