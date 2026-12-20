<?php
/**
 * Front-end output: hreflang alternates for translated articles, and a meta
 * description from the excerpt when no SEO plugin is providing one.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk;

use PublishingDesk\Abilities\Articles;

defined( 'ABSPATH' ) || exit;

final class Frontend {

	/** Constants or classes whose presence means an SEO plugin owns the meta description. */
	private const SEO_PLUGINS = array( 'WPSEO_VERSION', 'RANK_MATH_VERSION', 'SEOPRESS_VERSION', 'AIOSEO_VERSION', 'THE_SEO_FRAMEWORK_VERSION', 'SLIM_SEO_VER' );

	public static function head(): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$translations = get_post_meta( $post->ID, Articles::TRANSLATIONS_META, true );
		if ( is_array( $translations ) && $translations ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( str_replace( '_', '-', get_locale() ) ), esc_url( get_permalink( $post ) ) );
			foreach ( $translations as $translation ) {
				if ( ! empty( $translation['locale'] ) && ! empty( $translation['url'] ) ) {
					printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $translation['locale'] ), esc_url( $translation['url'] ) );
				}
			}
		}

		if ( Config::flag( 'PUBLISHING_DESK_META_DESCRIPTION' ) && has_excerpt( $post ) && ! self::seo_plugin_active() ) {
			printf( '<meta name="description" content="%s" />' . "\n", esc_attr( wp_strip_all_tags( get_the_excerpt( $post ) ) ) );
		}
	}

	private static function seo_plugin_active(): bool {
		foreach ( self::SEO_PLUGINS as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}
		/**
		 * Filters whether another plugin already prints a meta description.
		 *
		 * @param bool $active Whether an SEO plugin was detected.
		 */
		return (bool) apply_filters( 'publishing_desk_seo_plugin_active', false );
	}
}
