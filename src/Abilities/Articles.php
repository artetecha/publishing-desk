<?php
/**
 * list-articles, get-article and save-article.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Abilities;

use PublishingDesk\Config;
use PublishingDesk\Content\MarkdownToBlocks;
use PublishingDesk\Media\MediaLibrary;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Articles {

	/** Post meta marking posts this plugin created. */
	public const MANAGED_META = '_publishing_desk_managed';

	/** Post meta: list of {locale, url} for the same article in other languages. */
	public const TRANSLATIONS_META = 'publishing_desk_translations';

	public static function allowed_statuses(): array {
		$statuses = array( 'draft', 'pending' );
		if ( current_user_can( 'publish_posts' ) ) {
			if ( Config::flag( 'PUBLISHING_DESK_ALLOW_SCHEDULE' ) ) {
				$statuses[] = 'future';
			}
			if ( Config::flag( 'PUBLISHING_DESK_ALLOW_PUBLISH' ) ) {
				$statuses[] = 'publish';
			}
		}
		return $statuses;
	}

	public static function list( array $input ): array {
		$status  = $input['status'] ?? 'any';
		$orderby = 'date' === ( $input['orderby'] ?? 'modified' ) ? 'date' : 'modified';
		$query   = new \WP_Query(
			array(
				'post_type'           => 'post',
				'post_status'         => 'any' === $status ? array( 'draft', 'pending', 'future', 'publish', 'private' ) : $status,
				's'                   => $input['search'] ?? '',
				'posts_per_page'      => (int) ( $input['per_page'] ?? 20 ),
				// The post ID breaks ties, so posts saved in the same second keep a stable order.
				'orderby'             => array(
					$orderby => 'DESC',
					'ID'     => 'DESC',
				),
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);

		$articles = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$articles[] = self::summary( $post );
			}
		}
		return array( 'articles' => $articles );
	}

	public static function get( array $input ) {
		$post = get_post( (int) $input['post_id'] );
		if ( ! $post || 'post' !== $post->post_type ) {
			return new WP_Error( 'publishing_desk_not_found', 'No post with that ID.' );
		}

		$terms = array();
		foreach ( get_object_taxonomies( 'post' ) as $taxonomy ) {
			$names = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $names ) && $names ) {
				$terms[ $taxonomy ] = $names;
			}
		}

		$thumbnail = get_post_thumbnail_id( $post );
		$footnotes = json_decode( (string) get_post_meta( $post->ID, 'footnotes', true ), true );

		return self::summary( $post ) + array(
			'excerpt'        => $post->post_excerpt,
			'slug'           => $post->post_name,
			'content_blocks' => $post->post_content,
			'footnotes'      => is_array( $footnotes ) ? $footnotes : array(),
			'terms'          => $terms,
			'featured_image' => $thumbnail ? MediaLibrary::describe( (int) $thumbnail ) : null,
			'translations'   => get_post_meta( $post->ID, self::TRANSLATIONS_META, true ) ?: array(),
		);
	}

	public static function save( array $input ) {
		$post_id  = (int) ( $input['post_id'] ?? 0 );
		$existing = $post_id ? get_post( $post_id ) : null;
		$warnings = array();

		if ( $post_id && ( ! $existing || 'post' !== $existing->post_type ) ) {
			return new WP_Error( 'publishing_desk_not_found', 'No post with that ID.' );
		}
		if ( $existing && in_array( $existing->post_status, array( 'publish', 'private' ), true ) && ! in_array( 'publish', self::allowed_statuses(), true ) ) {
			return new WP_Error( 'publishing_desk_live_post', 'This post is already live. Live posts can only be changed in WordPress itself on this site.' );
		}
		if ( ! $existing && empty( $input['content_markdown'] ) ) {
			return new WP_Error( 'publishing_desk_no_content', 'content_markdown is required when creating a post.' );
		}

		// 1. Content.
		$converted = null;
		if ( isset( $input['content_markdown'] ) ) {
			$converted = ( new MarkdownToBlocks() )->convert( $input['content_markdown'], empty( $input['title'] ) );
			$warnings  = array_merge( $warnings, $converted['warnings'] );
		}
		$title = $input['title'] ?? ( $converted['title'] ?? null );
		if ( ! $existing && ( null === $title || '' === trim( $title ) ) ) {
			return new WP_Error( 'publishing_desk_no_title', 'Give a title, or start the Markdown with a "# Title" line.' );
		}

		// 2. Status and date.
		$status = $input['status'] ?? ( $existing ? $existing->post_status : 'draft' );
		if ( ! $existing || isset( $input['status'] ) ) {
			if ( ! in_array( $status, self::allowed_statuses(), true ) ) {
				return new WP_Error( 'publishing_desk_status_not_allowed', sprintf( 'Status "%s" is not allowed here. Allowed: %s.', $status, implode( ', ', self::allowed_statuses() ) ) );
			}
		}
		$date = null;
		if ( 'future' === $status && isset( $input['status'] ) ) {
			$date = empty( $input['publish_date'] ) ? false : date_create( $input['publish_date'], wp_timezone() );
			if ( ! $date || $date->getTimestamp() <= time() ) {
				return new WP_Error( 'publishing_desk_bad_date', 'Scheduling needs a publish_date in the future, e.g. "2027-01-10 07:00" (site time zone ' . wp_timezone_string() . ').' );
			}
		}

		// 3. Taxonomies: resolve everything before writing anything.
		$requested = (array) ( $input['terms'] ?? array() );
		if ( isset( $input['categories'] ) ) {
			$requested['category'] = $input['categories'];
		}
		if ( isset( $input['tags'] ) ) {
			$requested['post_tag'] = $input['tags'];
		}
		$plan = self::plan_terms( $requested, ! empty( $input['allow_new_categories'] ) );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		// 4. Featured image.
		$featured = (int) ( $input['featured_image_id'] ?? 0 );
		if ( $featured && ! wp_attachment_is_image( $featured ) ) {
			return new WP_Error( 'publishing_desk_bad_image', 'featured_image_id is not an image in the media library.' );
		}

		// 5. Write the post.
		$postarr = array(
			'post_type'   => 'post',
			'post_status' => $status,
		);
		if ( $existing ) {
			$postarr['ID'] = $existing->ID;
		} else {
			$postarr['post_author'] = get_current_user_id();
		}
		if ( null !== $title ) {
			$postarr['post_title'] = sanitize_text_field( $title );
		}
		if ( $converted ) {
			/**
			 * Whether to pass agent-supplied content through wp_kses_post() even for users who may post unfiltered HTML.
			 * Defaults to true: a prompt-injected <script> should never reach a page because an administrator's key was used.
			 */
			$postarr['post_content'] = apply_filters( 'publishing_desk_filter_content', true ) ? wp_kses_post( $converted['content'] ) : $converted['content'];
		}
		if ( isset( $input['excerpt'] ) ) {
			$postarr['post_excerpt'] = sanitize_textarea_field( $input['excerpt'] );
		}
		if ( isset( $input['slug'] ) ) {
			$postarr['post_name'] = sanitize_title( $input['slug'] );
		}
		if ( $date ) {
			$postarr['post_date']     = $date->format( 'Y-m-d H:i:s' );
			$postarr['post_date_gmt'] = get_gmt_from_date( $postarr['post_date'] );
			$postarr['edit_date']     = true;
		}

		$result = $existing ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$post_id = (int) $result;

		// 6. Everything that hangs off the post.
		if ( $converted ) {
			if ( $converted['footnotes'] ) {
				update_post_meta( $post_id, 'footnotes', wp_slash( wp_json_encode( $converted['footnotes'] ) ) );
			} else {
				delete_post_meta( $post_id, 'footnotes' );
			}
		}

		$created = array();
		foreach ( $plan as $taxonomy => $entry ) {
			$ids = $entry['ids'];
			foreach ( $entry['create'] as $name ) {
				$term = wp_insert_term( $name, $taxonomy );
				if ( is_wp_error( $term ) ) {
					$existing_id = $term->get_error_data( 'term_exists' );
					if ( $existing_id ) {
						$ids[] = (int) $existing_id;
						continue;
					}
					$warnings[] = sprintf( 'Could not create %s "%s": %s', $taxonomy, $name, $term->get_error_message() );
					continue;
				}
				$ids[]                  = (int) $term['term_id'];
				$created[ $taxonomy ][] = $name;
			}
			wp_set_object_terms( $post_id, array_values( array_unique( array_map( 'intval', $ids ) ) ), $taxonomy );
		}
		if ( ! $existing && empty( $plan['category'] ) ) {
			$warnings[] = sprintf( 'No category was given, so WordPress used the default category "%s".', get_cat_name( (int) get_option( 'default_category' ) ) );
		}

		if ( $featured ) {
			set_post_thumbnail( $post_id, $featured );
			if ( 0 === (int) get_post_field( 'post_parent', $featured ) ) {
				wp_update_post( array( 'ID' => $featured, 'post_parent' => $post_id ) );
			}
		} elseif ( ! $existing ) {
			$warnings[] = 'No featured image was set.';
		}

		if ( isset( $input['translations'] ) ) {
			$translations = array();
			foreach ( $input['translations'] as $translation ) {
				$translations[] = array(
					'locale' => sanitize_text_field( $translation['locale'] ),
					'url'    => esc_url_raw( $translation['url'] ),
				);
			}
			update_post_meta( $post_id, self::TRANSLATIONS_META, $translations );
		}

		update_post_meta( $post_id, self::MANAGED_META, gmdate( 'c' ) );

		$post = get_post( $post_id );
		return self::summary( $post ) + array(
			'created'       => ! $existing,
			'footnotes'     => $converted ? count( $converted['footnotes'] ) : null,
			'word_count'    => str_word_count( wp_strip_all_tags( $post->post_content ) ),
			'created_terms' => $created,
			'warnings'      => array_values( array_unique( $warnings ) ),
			'next'          => 'live' === self::visibility( $post ) ? 'The post is live.' : 'Give the user the preview_url to review, and edit_url to publish it from WordPress.',
		);
	}

	/**
	 * Works out term IDs to assign and names to create, or fails without side effects.
	 *
	 * @param array<string, array> $requested Taxonomy => names, slugs or IDs.
	 * @return array<string, array{ids: int[], create: string[]}>|WP_Error
	 */
	private static function plan_terms( array $requested, bool $allow_new_hierarchical ) {
		$allowed = array_filter( get_object_taxonomies( 'post', 'objects' ), static fn( $t ) => $t->show_ui && 'post_format' !== $t->name );
		$plan    = array();
		$errors  = array();

		foreach ( $requested as $taxonomy => $values ) {
			if ( ! isset( $allowed[ $taxonomy ] ) ) {
				$errors[] = sprintf( '"%s" is not a taxonomy for posts on this site. Available: %s.', $taxonomy, implode( ', ', array_keys( $allowed ) ) );
				continue;
			}
			$hierarchical = (bool) $allowed[ $taxonomy ]->hierarchical;
			$plan[ $taxonomy ] = array( 'ids' => array(), 'create' => array() );

			foreach ( (array) $values as $value ) {
				$term = self::find_term( $value, $taxonomy );
				if ( $term ) {
					$plan[ $taxonomy ]['ids'][] = $term->term_id;
				} elseif ( is_int( $value ) || ctype_digit( (string) $value ) ) {
					$errors[] = sprintf( 'There is no %s with ID %s.', $taxonomy, $value );
				} elseif ( $hierarchical && ! $allow_new_hierarchical ) {
					$existing = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'names', 'number' => 40, 'orderby' => 'count', 'order' => 'DESC' ) );
					$errors[] = sprintf( 'Unknown %s "%s". Existing: %s. Pick one of these, or set allow_new_categories if the user wants a new one.', $allowed[ $taxonomy ]->labels->singular_name, $value, implode( ', ', (array) $existing ) );
				} else {
					$plan[ $taxonomy ]['create'][] = trim( (string) $value );
				}
			}
		}

		if ( $errors ) {
			return new WP_Error( 'publishing_desk_terms', implode( ' ', $errors ) . ' Nothing was saved.' );
		}
		return $plan;
	}

	private static function find_term( $value, string $taxonomy ): ?\WP_Term {
		if ( is_int( $value ) || ctype_digit( (string) $value ) ) {
			$term = get_term( (int) $value, $taxonomy );
			return $term instanceof \WP_Term ? $term : null;
		}
		$value = trim( (string) $value );
		foreach ( array( 'slug' => sanitize_title( $value ), 'name' => $value ) as $field => $needle ) {
			$term = get_term_by( $field, $needle, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}
		// Case- and entity-insensitive name match (term names are stored HTML-escaped).
		$all = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'search' => $value ) );
		foreach ( is_wp_error( $all ) ? array() : $all as $term ) {
			if ( 0 === strcasecmp( html_entity_decode( $term->name, ENT_QUOTES ), $value ) ) {
				return $term;
			}
		}
		return null;
	}

	private static function visibility( WP_Post $post ): string {
		return in_array( $post->post_status, array( 'publish', 'private' ), true ) ? 'live' : 'not live';
	}

	private static function summary( WP_Post $post ): array {
		$live = 'live' === self::visibility( $post );
		return array(
			'post_id'     => $post->ID,
			'title'       => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
			'status'      => $post->post_status,
			'date'        => $post->post_date,
			'modified'    => $post->post_modified,
			'url'         => $live ? get_permalink( $post ) : null,
			'preview_url' => $live ? null : get_preview_post_link( $post ),
			'edit_url'    => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
			'via_desk'    => (bool) get_post_meta( $post->ID, self::MANAGED_META, true ),
		);
	}
}
