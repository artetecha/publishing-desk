<?php
/**
 * generate-image, import-image, list-media, update-image, preview-image and delete-image.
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

	/** Fields update-image can change, mapped to where WordPress stores them. */
	private const EDITABLE_FIELDS = array(
		'title'       => 'post_title',
		'caption'     => 'post_excerpt',
		'description' => 'post_content',
	);

	/** Key of the image block's _meta that carries the attachment's text fields. */
	public const PREVIEW_META_KEY = 'publishing-desk/image';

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

	/**
	 * Images in the media library, newest first, as the wp-admin media library
	 * shows them to the current user.
	 */
	public static function list( array $input ): array {
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$page     = (int) ( $input['page'] ?? 1 );
		$statuses = array( 'inherit' );
		if ( current_user_can( get_post_type_object( 'attachment' )->cap->read_private_posts ) ) {
			$statuses[] = 'private';
		}

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => $statuses,
			'post_mime_type' => 'image',
			's'              => $input['search'] ?? '',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			// The ID breaks ties, so images uploaded in the same second keep a stable order across pages.
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
		);
		if ( ! empty( $input['missing_alt'] ) ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_wp_attachment_image_alt',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_wp_attachment_image_alt',
					'value' => '',
				),
			);
		}

		// Match file names too, as the wp-admin media library search does. WP_Query removes the filter once read.
		add_filter( 'wp_allow_query_attachment_by_filename', '__return_true' );
		$query = new \WP_Query( $args );

		$images = array();
		foreach ( $query->posts as $post ) {
			$meta     = wp_get_attachment_metadata( $post->ID ) ?: array();
			$images[] = array( 'attachment_id' => $post->ID ) + MediaLibrary::details( $post->ID ) + array(
				'url'         => wp_get_attachment_url( $post->ID ),
				'mime_type'   => $post->post_mime_type,
				'width'       => $meta['width'] ?? null,
				'height'      => $meta['height'] ?? null,
				'uploaded_at' => $post->post_date,
				'editable'    => current_user_can( 'edit_post', $post->ID ),
				'edit_url'    => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
			);
		}

		return array(
			'images'      => $images,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
		);
	}

	public static function update( array $input ) {
		$attachment_id = (int) $input['attachment_id'];
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'publishing_desk_not_found', sprintf( 'There is no attachment with ID %d.', $attachment_id ) );
		}
		// Checked here rather than in the permission callback: WP_Ability::execute()
		// drops a permission callback's WP_Error message, and this one should reach the caller.
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			return new WP_Error( 'publishing_desk_forbidden', sprintf( 'Your WordPress account may not edit attachment %d.', $attachment_id ) );
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'publishing_desk_not_image', sprintf( 'Attachment %d is not an image (%s). update-image only edits images.', $attachment_id, get_post_mime_type( $attachment_id ) ?: 'unknown type' ) );
		}

		$fields = array_intersect_key( $input, array( 'alt_text' => true ) + self::EDITABLE_FIELDS );
		if ( ! $fields ) {
			return new WP_Error( 'publishing_desk_nothing_to_update', 'Give at least one of alt_text, title, caption or description to change.' );
		}

		foreach ( $fields as $key => $value ) {
			$fields[ $key ] = in_array( $key, array( 'title', 'alt_text' ), true ) ? sanitize_text_field( (string) $value ) : wp_kses_post( (string) $value );
			// Whitespace passes the schema's minLength but sanitizes to nothing.
			if ( '' === $fields[ $key ] && in_array( $key, array( 'title', 'alt_text' ), true ) ) {
				return new WP_Error( 'publishing_desk_empty_field', sprintf( '%s cannot be empty. Nothing was changed.', $key ) );
			}
		}

		$post = array( 'ID' => $attachment_id );
		foreach ( self::EDITABLE_FIELDS as $key => $column ) {
			if ( array_key_exists( $key, $fields ) ) {
				$post[ $column ] = $fields[ $key ];
			}
		}
		if ( count( $post ) > 1 ) {
			// wp_update_post() unslashes its input, so slash it to keep backslashes.
			$updated = wp_update_post( wp_slash( $post ), true );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}
		if ( array_key_exists( 'alt_text', $fields ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $fields['alt_text'] ) );
		}

		return array( 'attachment_id' => $attachment_id ) + MediaLibrary::details( $attachment_id ) + array(
			'url'      => wp_get_attachment_url( $attachment_id ),
			'edit_url' => admin_url( 'post.php?post=' . $attachment_id . '&action=edit' ),
		);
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
			// The adapter returns a single image block, so the text fields travel in its _meta.
			'_meta'    => array( self::PREVIEW_META_KEY => array( 'attachment_id' => $attachment_id ) + MediaLibrary::details( $attachment_id ) ),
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
