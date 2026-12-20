<?php
/**
 * Converter tests. Run inside a WordPress install with the plugin active:
 *
 *     wp eval-file wp-content/plugins/publishing-desk/tests/converter-test.php
 *
 * Writes tests/output/*.html so tests/validate-blocks.cjs can check them
 * with the block editor's own validator.
 *
 * @package PublishingDesk
 */

use PublishingDesk\Content\MarkdownToBlocks;

$failures = 0;
$check    = static function ( string $label, bool $ok ) use ( &$failures ): void {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	$failures += $ok ? 0 : 1;
};

$out = __DIR__ . '/output';
wp_mkdir_p( $out );

foreach ( glob( __DIR__ . '/fixtures/*.md' ) as $fixture ) {
	$name   = basename( $fixture, '.md' );
	$result = ( new MarkdownToBlocks() )->convert( (string) file_get_contents( $fixture ), true );
	file_put_contents( "$out/$name.html", wp_kses_post( $result['content'] ) );

	$blocks = array_values( array_filter( parse_blocks( $result['content'] ), static fn( $b ) => null !== $b['blockName'] ) );
	$check( "$name: parses into blocks", count( $blocks ) > 0 );
	$check( "$name: no freeform content between blocks", ! array_filter( parse_blocks( $result['content'] ), static fn( $b ) => null === $b['blockName'] && '' !== trim( $b['innerHTML'] ) ) );
	$check( "$name: survives wp_kses_post unchanged in structure", substr_count( wp_kses_post( $result['content'] ), '<!-- wp:' ) === substr_count( $result['content'], '<!-- wp:' ) );
}

$article = ( new MarkdownToBlocks() )->convert( (string) file_get_contents( __DIR__ . '/fixtures/article.md' ), true );
$check( 'title taken from leading H1', 'Grace That Does Not Wait' === $article['title'] );
$check( 'two footnotes collected in order', 2 === count( $article['footnotes'] ) && 'Second note.' === $article['footnotes'][1]['content'] );
$check( 'footnote keeps inline formatting', false !== strpos( $article['footnotes'][0]['content'], '<em>Romans</em>' ) );
$check( 'repeated reference reuses the same footnote', 2 === substr_count( $article['content'], 'data-fn="' . $article['footnotes'][0]['id'] . '"' ) );
$check( 'back-link anchor id appears once', 1 === substr_count( $article['content'], 'id="' . $article['footnotes'][0]['id'] . '-link"' ) );
$check( 'footnotes block appended', str_ends_with( $article['content'], '<!-- wp:footnotes /-->' ) );
$check( 'quote attribution becomes cite', false !== strpos( $article['content'], '<cite>Galatians 3:6 (KJV)</cite>' ) );
$check( 'ordered list marked ordered', false !== strpos( $article['content'], '<!-- wp:list {"ordered":true} -->' ) );
$check( 'table cells lose alignment attributes', false === strpos( $article['content'], 'align=' ) );

$edge = ( new MarkdownToBlocks() )->convert( (string) file_get_contents( __DIR__ . '/fixtures/edge-cases.md' ) );
$check( 'body H1 demoted with a warning', false === strpos( $edge['content'], '<h1' ) && $edge['warnings'] );
$check( 'ordered list start kept', false !== strpos( $edge['content'], '"start":5' ) && false !== strpos( $edge['content'], 'start="5"' ) );
$check( 'code escaped inside code block', false !== strpos( $edge['content'], '&lt;b&gt;' ) );
$check( 'standalone image becomes image block', false !== strpos( $edge['content'], '<!-- wp:image -->' ) );
$check( 'loose list paragraphs flattened', false === strpos( $edge['content'], '<li><p>' ) );
$check( 'inline formatting in list item kept on one line', false !== strpos( $edge['content'], 'two with <strong>bold</strong></li>' ) );

echo PHP_EOL . ( $failures ? "$failures failure(s)" : 'All converter tests passed' ) . PHP_EOL;
if ( $failures ) {
	exit( 1 );
}
