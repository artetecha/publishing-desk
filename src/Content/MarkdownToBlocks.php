<?php
/**
 * Converts Markdown into serialised block markup that the block editor
 * accepts without "unexpected content" warnings, with Markdown footnotes
 * turned into native core/footnotes.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\Content;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

final class MarkdownToBlocks {

	/** Leading characters that mark the last paragraph of a blockquote as its attribution. */
	private const CITATION_MARKERS = array( '—', '–', '―', '-- ', '~' );

	private DOMDocument $dom;

	/**
	 * @param string $markdown Markdown source.
	 * @return array{content: string, footnotes: array<int, array{id: string, content: string}>, title: ?string, warnings: string[]}
	 */
	public function convert( string $markdown, bool $extract_title = false ): array {
		$html = $this->markdown_to_html( str_replace( array( "\r\n", "\r" ), "\n", $markdown ) );

		$this->dom = new DOMDocument( '1.0', 'UTF-8' );
		$previous  = libxml_use_internal_errors( true );
		$this->dom->loadHTML( '<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$body     = $this->dom->getElementsByTagName( 'body' )->item( 0 );
		$warnings = array();

		$footnotes = $this->convert_footnotes( $body );

		$title = null;
		if ( $extract_title ) {
			$first = $this->first_element( $body );
			if ( $first && 'h1' === strtolower( $first->nodeName ) ) {
				$title = trim( $first->textContent );
				$body->removeChild( $first );
			}
		}

		$blocks = array();
		foreach ( iterator_to_array( $body->childNodes ) as $node ) {
			$block = $this->node_to_block( $node, $warnings );
			if ( null !== $block && '' !== $block ) {
				$blocks[] = $block;
			}
		}

		if ( $footnotes ) {
			$blocks[] = '<!-- wp:footnotes /-->';
		}

		return array(
			'content'   => implode( "\n\n", $blocks ),
			'footnotes' => $footnotes,
			'title'     => $title,
			'warnings'  => array_values( array_unique( $warnings ) ),
		);
	}

	private function markdown_to_html( string $markdown ): string {
		if ( ! class_exists( MarkdownConverter::class ) ) {
			throw new RuntimeException( 'league/commonmark is not installed. Run composer install in the plugin directory.' );
		}

		$environment = new Environment(
			array(
				'html_input'         => 'allow',
				'allow_unsafe_links' => false,
				'footnote'           => array(
					'backref_class'      => 'footnote-backref',
					'container_add_hr'   => false,
					'footnote_id_prefix' => 'fn:',
					'ref_id_prefix'      => 'fnref:',
				),
			)
		);
		$environment->addExtension( new CommonMarkCoreExtension() );
		$environment->addExtension( new GithubFlavoredMarkdownExtension() );
		$environment->addExtension( new FootnoteExtension() );

		return ( new MarkdownConverter( $environment ) )->convert( $markdown )->getContent();
	}

	/**
	 * Replaces CommonMark footnote markup with the markup the core footnotes
	 * format produces, and returns the footnotes for the `footnotes` post meta.
	 *
	 * @return array<int, array{id: string, content: string}>
	 */
	private function convert_footnotes( DOMElement $body ): array {
		$xpath     = new DOMXPath( $this->dom );
		$container = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " footnotes ")]' )->item( 0 );
		if ( ! $container ) {
			return array();
		}

		$footnotes = array();
		$ids       = array();
		foreach ( $xpath->query( './/li[starts-with(@id, "fn:")]', $container ) as $item ) {
			foreach ( iterator_to_array( $xpath->query( './/a[contains(@class, "footnote-backref")]', $item ) ) as $backref ) {
				$backref->parentNode->removeChild( $backref );
			}
			// A single-paragraph note is stored without its <p>, as the editor does.
			$elements = array_values( array_filter( iterator_to_array( $item->childNodes ), static fn( $n ) => $n instanceof DOMElement ) );
			$content  = ( 1 === count( $elements ) && 'p' === $elements[0]->nodeName )
				? $this->inner_html( $elements[0] )
				: $this->inner_html( $item );

			$uuid                    = wp_generate_uuid4();
			$ids[ $item->getAttribute( 'id' ) ] = $uuid;
			$footnotes[]             = array(
				'content' => trim( preg_replace( '/(\x{00A0}|&nbsp;|\s)+$/u', '', $content ) ),
				'id'      => $uuid,
			);
		}
		$container->parentNode->removeChild( $container );

		$numbers = array_flip( array_keys( $ids ) );
		$seen    = array();
		foreach ( iterator_to_array( $xpath->query( '//sup[starts-with(@id, "fnref:")]' ) ) as $sup ) {
			$link   = $xpath->query( './/a', $sup )->item( 0 );
			$target = $link ? ltrim( $link->getAttribute( 'href' ), '#' ) : '';
			if ( ! isset( $ids[ $target ] ) ) {
				continue;
			}
			$uuid = $ids[ $target ];

			$new = $this->dom->createElement( 'sup' );
			$new->setAttribute( 'data-fn', $uuid );
			$new->setAttribute( 'class', 'fn' );
			$anchor = $this->dom->createElement( 'a', (string) ( $numbers[ $target ] + 1 ) );
			$anchor->setAttribute( 'href', '#' . $uuid );
			// Only the first reference carries the id the footnote's back link points to.
			if ( ! isset( $seen[ $uuid ] ) ) {
				$anchor->setAttribute( 'id', $uuid . '-link' );
				$seen[ $uuid ] = true;
			}
			$new->appendChild( $anchor );
			$sup->parentNode->replaceChild( $new, $sup );
		}

		return $footnotes;
	}

	private function node_to_block( DOMNode $node, array &$warnings ): ?string {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			$text = trim( $node->textContent );
			return '' === $text ? null : $this->block( 'paragraph', array(), '<p>' . esc_html( $text ) . '</p>' );
		}
		if ( XML_COMMENT_NODE === $node->nodeType ) {
			return null;
		}
		if ( ! $node instanceof DOMElement ) {
			return null;
		}

		$tag = strtolower( $node->nodeName );
		switch ( $tag ) {
			case 'p':
				$image = $this->sole_image( $node );
				if ( $image ) {
					return $this->image_block( $image );
				}
				return $this->block( 'paragraph', array(), '<p>' . $this->inner_html( $node ) . '</p>' );

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = (int) substr( $tag, 1 );
				if ( 1 === $level ) {
					// The post title is the page's only h1; demote the rest.
					$level      = 2;
					$warnings[] = 'Level-one headings in the body were turned into level-two headings; the post title is the page heading.';
				}
				$attributes = 2 === $level ? array() : array( 'level' => $level );
				return $this->block( 'heading', $attributes, sprintf( '<h%1$d class="wp-block-heading">%2$s</h%1$d>', $level, $this->inner_html( $node ) ) );

			case 'ul':
			case 'ol':
				return $this->list_block( $node );

			case 'blockquote':
				return $this->quote_block( $node, $warnings );

			case 'pre':
				$code = $node->getElementsByTagName( 'code' )->item( 0 );
				$text = $code ? $this->inner_html( $code ) : $this->inner_html( $node );
				return $this->block( 'code', array(), '<pre class="wp-block-code"><code>' . rtrim( $text, "\n" ) . '</code></pre>' );

			case 'hr':
				return $this->block( 'separator', array(), '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );

			case 'table':
				return $this->table_block( $node );

			case 'img':
				return $this->image_block( $node );

			default:
				$warnings[] = sprintf( 'An unsupported <%s> element was kept as a Custom HTML block.', $tag );
				return $this->block( 'html', array(), $this->dom->saveHTML( $node ) );
		}
	}

	private function list_block( DOMElement $list ): string {
		$ordered    = 'ol' === strtolower( $list->nodeName );
		$attributes = array();
		$open       = $ordered ? '<ol' : '<ul';
		if ( $ordered ) {
			$attributes['ordered'] = true;
			$start                 = (int) $list->getAttribute( 'start' );
			if ( $start > 1 ) {
				$attributes['start'] = $start;
				$open               .= ' start="' . $start . '"';
			}
		}
		$open .= ' class="wp-block-list">';

		$items = array();
		foreach ( $list->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'li' === strtolower( $child->nodeName ) ) {
				$items[] = $this->list_item_block( $child );
			}
		}

		return $this->block( 'list', $attributes, $open . implode( "\n\n", $items ) . ( $ordered ? '</ol>' : '</ul>' ) );
	}

	private function list_item_block( DOMElement $item ): string {
		// Inline content accumulates into one segment; each paragraph of a loose list is its own segment.
		$segments = array();
		$buffer   = '';
		$nested   = array();
		foreach ( $item->childNodes as $child ) {
			$name = $child instanceof DOMElement ? strtolower( $child->nodeName ) : '';
			if ( 'ul' === $name || 'ol' === $name ) {
				$nested[] = $this->list_block( $child );
			} elseif ( 'p' === $name ) {
				$segments[] = $buffer;
				$segments[] = $this->inner_html( $child );
				$buffer     = '';
			} else {
				$buffer .= $this->dom->saveHTML( $child );
			}
		}
		$segments[] = $buffer;

		// List items hold rich text directly, so paragraphs become line breaks.
		$html = implode( '<br>', array_filter( array_map( 'trim', $segments ), 'strlen' ) );
		return $this->block( 'list-item', array(), '<li>' . $html . implode( '', $nested ) . '</li>' );
	}

	private function quote_block( DOMElement $quote, array &$warnings ): string {
		$children = array_values( array_filter( iterator_to_array( $quote->childNodes ), static fn( $n ) => $n instanceof DOMElement ) );
		$citation = '';

		$last = end( $children );
		if ( count( $children ) > 1 && $last && 'p' === strtolower( $last->nodeName ) ) {
			$text = trim( $last->textContent );
			foreach ( self::CITATION_MARKERS as $marker ) {
				if ( 0 === strpos( $text, $marker ) ) {
					$citation = preg_replace( '/^\s*(—|–|―|--|~)\s*/u', '', $this->inner_html( $last ) );
					array_pop( $children );
					break;
				}
			}
		}

		$inner = array();
		foreach ( $children as $child ) {
			$block = $this->node_to_block( $child, $warnings );
			if ( $block ) {
				$inner[] = $block;
			}
		}

		$html = '<blockquote class="wp-block-quote">' . implode( "\n\n", $inner );
		if ( '' !== $citation ) {
			$html .= '<cite>' . $citation . '</cite>';
		}
		$html .= '</blockquote>';

		return $this->block( 'quote', array(), $html );
	}

	private function table_block( DOMElement $table ): string {
		// The table block's saved markup carries no cell attributes; GFM alignment would fail validation.
		foreach ( iterator_to_array( $table->getElementsByTagName( '*' ) ) as $element ) {
			foreach ( iterator_to_array( $element->attributes ) as $attribute ) {
				$element->removeAttribute( $attribute->nodeName );
			}
		}
		// The editor saves tables without whitespace between rows and cells.
		$xpath = new DOMXPath( $this->dom );
		foreach ( iterator_to_array( $xpath->query( './/text()[normalize-space(.) = ""]', $table ) ) as $blank ) {
			if ( ! in_array( strtolower( $blank->parentNode->nodeName ), array( 'td', 'th' ), true ) ) {
				$blank->parentNode->removeChild( $blank );
			}
		}

		return $this->block( 'table', array(), '<figure class="wp-block-table"><table class="has-fixed-layout">' . $this->inner_html( $table ) . '</table></figure>' );
	}

	private function image_block( DOMElement $image ): string {
		return $this->block(
			'image',
			array(),
			sprintf(
				'<figure class="wp-block-image"><img src="%s" alt="%s"/></figure>',
				esc_url( $image->getAttribute( 'src' ) ),
				esc_attr( $image->getAttribute( 'alt' ) )
			)
		);
	}

	private function sole_image( DOMElement $paragraph ): ?DOMElement {
		$image = null;
		foreach ( $paragraph->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType && '' === trim( $child->textContent ) ) {
				continue;
			}
			if ( $child instanceof DOMElement && 'img' === strtolower( $child->nodeName ) && ! $image ) {
				$image = $child;
				continue;
			}
			return null;
		}
		return $image;
	}

	private function block( string $name, array $attributes, string $html ): string {
		$json = $attributes ? ' ' . serialize_block_attributes( $attributes ) : '';
		return sprintf( "<!-- wp:%1\$s%2\$s -->\n%3\$s\n<!-- /wp:%1\$s -->", $name, $json, $html );
	}

	private function inner_html( DOMNode $node ): string {
		$html = '';
		foreach ( $node->childNodes as $child ) {
			$html .= $this->dom->saveHTML( $child );
		}
		return trim( $html );
	}

	private function first_element( DOMElement $parent ): ?DOMElement {
		foreach ( $parent->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				return $child;
			}
			if ( XML_TEXT_NODE === $child->nodeType && '' !== trim( $child->textContent ) ) {
				return null;
			}
		}
		return null;
	}
}
