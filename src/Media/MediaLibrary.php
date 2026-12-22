<?php
/**
 * Puts images into the media library with their accessibility and
 * editorial metadata filled in.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Media;

use PublishingDesk\Config;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class MediaLibrary {

	/** Post meta recording how an attachment came to exist (provider, model, prompt or source URL). */
	public const SOURCE_META = '_publishing_desk_source';

	private const ALLOWED_MIME = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif' );
	private const MAX_BYTES    = 20 * MB_IN_BYTES;

	/**
	 * @param string $bytes    Raw image data.
	 * @param array  $details  title, alt_text, caption, description, filename.
	 * @param array  $source   Provenance stored in SOURCE_META.
	 * @return int|WP_Error Attachment ID.
	 */
	public static function store( string $bytes, array $details, array $source ) {
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			return new WP_Error( 'publishing_desk_image_too_large', __( 'The image is larger than 20 MB.', 'publishing-desk' ) );
		}

		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $info || ! in_array( $info['mime'], self::ALLOWED_MIME, true ) ) {
			return new WP_Error( 'publishing_desk_not_an_image', __( 'The data is not a JPEG, PNG, WebP, GIF or AVIF image.', 'publishing-desk' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$base = sanitize_file_name( $details['filename'] ?? '' );
		$base = preg_replace( '/\.[a-z0-9]+$/i', '', $base );
		if ( '' === $base ) {
			$base = sanitize_title( $details['title'] ?? '' ) ?: 'image';
		}

		$temp = wp_tempnam( $base );
		file_put_contents( $temp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		[ $path, $mime ] = self::optimise( $temp, $info['mime'] );

		$extension = wp_get_default_extension_for_mime_type( $mime ) ?: 'img';
		$upload    = wp_upload_bits( $base . '.' . $extension, null, (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $temp );
		if ( $path !== $temp ) {
			wp_delete_file( $path );
		}
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'publishing_desk_upload_failed', $upload['error'] );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => sanitize_text_field( $details['title'] ?? $base ),
				'post_excerpt'   => wp_kses_post( $details['caption'] ?? '' ),
				'post_content'   => wp_kses_post( $details['description'] ?? '' ),
				'post_status'    => 'inherit',
			),
			$upload['file'],
			0,
			true
		);
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $upload['file'] );
			return $attachment_id;
		}

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $details['alt_text'] ?? '' ) );
		update_post_meta( $attachment_id, self::SOURCE_META, wp_slash( $source + array( 'created_by' => get_current_user_id() ) ) );

		return $attachment_id;
	}

	/**
	 * Downloads an image over HTTP(S) and stores it.
	 *
	 * @return int|WP_Error
	 */
	public static function import_url( string $url, array $details ) {
		if ( ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'publishing_desk_bad_url', __( 'The image URL is not a public http(s) address.', 'publishing-desk' ) );
		}
		$response = wp_safe_remote_get( $url, array( 'timeout' => 60, 'limit_response_size' => self::MAX_BYTES + 1 ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'publishing_desk_download_failed', sprintf( __( 'Downloading the image returned HTTP %d.', 'publishing-desk' ), wp_remote_retrieve_response_code( $response ) ) );
		}
		if ( empty( $details['filename'] ) ) {
			$details['filename'] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		}

		return self::store( wp_remote_retrieve_body( $response ), $details, array( 'type' => 'url', 'url' => esc_url_raw( $url ) ) );
	}

	/**
	 * Re-encodes and down-scales large images so a hero image does not ship as a 6 MB PNG.
	 *
	 * @return array{0: string, 1: string} Path and MIME type of the file to upload.
	 */
	private static function optimise( string $path, string $mime ): array {
		$format = strtolower( (string) Config::get( 'PUBLISHING_DESK_IMAGE_FORMAT' ) );
		if ( 'original' === $format || 'image/gif' === $mime ) {
			return array( $path, $mime );
		}
		$target = 'jpeg' === $format ? 'image/jpeg' : 'image/webp';

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( $target ) ) {
			return array( $path, $mime );
		}

		$max  = (int) Config::get( 'PUBLISHING_DESK_IMAGE_MAX_WIDTH' );
		$size = $editor->get_size();
		if ( $max > 0 && $size['width'] > $max ) {
			$editor->resize( $max, null );
		}
		$editor->set_quality( (int) Config::get( 'PUBLISHING_DESK_IMAGE_QUALITY' ) );

		$saved = $editor->save( $path . '-optimised.' . ( 'image/jpeg' === $target ? 'jpg' : 'webp' ), $target );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return array( $path, $mime );
		}

		return array( $saved['path'], $saved['mime-type'] );
	}

	/**
	 * The four editable text fields of an attachment, as stored (unfiltered).
	 *
	 * @return array{alt_text: string, title: string, caption: string, description: string}
	 */
	public static function details( int $attachment_id ): array {
		return array(
			'alt_text'    => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'       => (string) get_post_field( 'post_title', $attachment_id, 'raw' ),
			'caption'     => (string) get_post_field( 'post_excerpt', $attachment_id, 'raw' ),
			'description' => (string) get_post_field( 'post_content', $attachment_id, 'raw' ),
		);
	}

	/**
	 * Summary returned to the agent after an image is stored.
	 */
	public static function describe( int $attachment_id ): array {
		$meta    = wp_get_attachment_metadata( $attachment_id ) ?: array();
		$details = self::details( $attachment_id );
		// Stored values, not display-filtered ones, so every tool reports the same text.
		return array(
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
			'width'         => $meta['width'] ?? null,
			'height'        => $meta['height'] ?? null,
			'mime_type'     => get_post_mime_type( $attachment_id ),
			'title'         => $details['title'],
			'alt_text'      => $details['alt_text'],
			'caption'       => $details['caption'],
			'edit_url'      => admin_url( 'post.php?post=' . $attachment_id . '&action=edit' ),
		);
	}
}
