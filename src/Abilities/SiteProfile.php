<?php
/**
 * get-site-profile: everything an agent needs to prepare a post the way this site does things.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Abilities;

use PublishingDesk\Config;
use PublishingDesk\Images\Providers;

defined( 'ABSPATH' ) || exit;

final class SiteProfile {

	/** Option holding free-text editorial guidelines for agents. */
	public const GUIDELINES_OPTION = 'publishing_desk_guidelines';

	private const MAX_TERMS = 1000;

	public static function execute(): array {
		$provider = Providers::current();

		return array(
			'site'       => array(
				'name'        => get_bloginfo( 'name' ),
				'description' => get_bloginfo( 'description' ),
				'url'         => home_url( '/' ),
				'language'    => str_replace( '_', '-', get_locale() ),
				'timezone'    => wp_timezone_string(),
			),
			'guidelines' => (string) get_option( self::GUIDELINES_OPTION, '' ),
			'publishing' => array(
				'allowed_statuses' => Articles::allowed_statuses(),
				'default_status'   => 'draft',
				'note'             => 'Publishing is a human decision unless "publish" is listed above. Return the preview link to the user.',
			),
			'taxonomies' => self::taxonomies(),
			'images'     => array(
				'generation_available' => null !== $provider && $provider->is_configured(),
				'provider'             => $provider ? $provider->id() : null,
				'default_model'        => Config::get( 'PUBLISHING_DESK_IMAGE_MODEL' ),
				'default_aspect_ratio' => '16:9',
				'stored_as'            => Config::get( 'PUBLISHING_DESK_IMAGE_FORMAT' ),
			),
		);
	}

	private static function taxonomies(): array {
		$result = array();
		foreach ( get_object_taxonomies( 'post', 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->show_ui || 'post_format' === $taxonomy->name ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => false,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => self::MAX_TERMS,
				)
			);

			$result[] = array(
				'name'         => $taxonomy->name,
				'label'        => $taxonomy->label,
				'hierarchical' => (bool) $taxonomy->hierarchical,
				'input_field'  => 'category' === $taxonomy->name ? 'categories' : ( 'post_tag' === $taxonomy->name ? 'tags' : 'terms.' . $taxonomy->name ),
				'new_terms'    => $taxonomy->hierarchical ? 'refused unless allow_new_categories is true' : 'created automatically',
				'terms'        => is_wp_error( $terms ) ? array() : array_map(
					static fn( \WP_Term $term ) => array_filter(
						array(
							'id'          => $term->term_id,
							'name'        => html_entity_decode( $term->name, ENT_QUOTES ),
							'slug'        => $term->slug,
							'parent'      => $term->parent ?: null,
							'count'       => $term->count,
							'description' => $term->description ? wp_trim_words( $term->description, 30 ) : null,
						),
						static fn( $value ) => null !== $value
					),
					$terms
				),
			);
		}
		return $result;
	}
}
