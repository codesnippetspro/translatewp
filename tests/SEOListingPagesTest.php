<?php

declare(strict_types=1);

// Translated listing pages (category, tag, taxonomy, shop, later pages) carry the
// same hreflang set, x-default and per-language canonical as single pages.

use TranslateWP\Functionality\SEO;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
require_once __DIR__ . '/seo-test-stubs.php';

$failures = 0;

function slp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function slp_reset( array $seo = [] ): SEO {
	wp_test_reset(
		[
			'languages' => [
				'list' => [
					'en-us' => [ 'locale' => 'en-us', 'slug' => 'en', 'active' => true, 'default' => true ],
					'es-es' => [ 'locale' => 'es-es', 'slug' => 'es', 'active' => true, 'default' => false ],
				],
				'seo'  => $seo + [ 'output_hreflang' => true, 'include_x_default' => true ],
			],
		]
	);
	seo_test_request_language( '' );
	$GLOBALS['wp_test_removed_actions'] = [];
	$seo_class                          = new SEO( 'translatewp', '1.2.0' );
	$seo_class->register_language_tags();

	return $seo_class;
}

/** A listing the visitor opened: WordPress resolved this request path (the language folder is off it). */
function slp_listing( string $request, bool $paged = false, string $query_string = '' ): void {
	$GLOBALS['wp']                        = (object) [ 'request' => $request, 'query_string' => $query_string ];
	$GLOBALS['wp_test_is_archive']        = true;
	$GLOBALS['wp_test_is_paged']          = $paged;
	// A term's id is the queried object's; a post of the same id must never be taken for the page.
	$GLOBALS['wp_test_queried_object_id'] = 42;
	$GLOBALS['wp_test_permalinks'][42]    = 'https://example.com/an-unrelated-post/';
}

function slp_hreflang( SEO $seo ): array {
	preg_match_all( '/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)" \/>/', seo_test_capture( [ $seo, 'add_hreflang_tags' ] ), $matches, PREG_SET_ORDER );

	return array_column( $matches, 2, 1 );
}

// A category, a tag, a taxonomy, the shop and a product category: the same set, at the language addresses.
foreach ( [ 'category/news', 'tag/dance', 'genre/jazz', 'shop', 'product-category/shoes' ] as $request ) {
	$seo = slp_reset();
	slp_listing( $request );
	$tags = slp_hreflang( $seo );
	slp_check(
		[
			'en-US'     => "https://example.com/{$request}/",
			'es-ES'     => "https://example.com/es/{$request}/",
			'x-default' => "https://example.com/{$request}/",
		] === $tags,
		"The listing {$request} carries both languages and x-default, got " . wp_json_encode( $tags )
	);
}

// The canonical is the listing's own language address, one tag, never another page's.
$seo = slp_reset();
slp_listing( 'category/news' );
seo_test_request_language( 'es-es' );
$canonical = seo_test_capture( [ $seo, 'add_canonical_tag' ] );
slp_check( '<link rel="canonical" href="https://example.com/es/category/news/" />' . "\n" === $canonical, 'A translated listing canonicalizes to its own address, got: ' . $canonical );
seo_test_request_language( '' );
$canonical = seo_test_capture( [ $seo, 'add_canonical_tag' ] );
slp_check( '<link rel="canonical" href="https://example.com/category/news/" />' . "\n" === $canonical, 'The default-language listing canonicalizes to itself, got: ' . $canonical );
slp_check( false === strpos( $canonical . seo_test_capture( [ $seo, 'add_hreflang_tags' ] ), 'an-unrelated-post' ), 'A post with the term id is not taken for the listing' );

// A later page of a listing keeps its page in every address, and so does a later page of the blog home.
$seo = slp_reset();
slp_listing( 'category/news/page/2', true );
$tags = slp_hreflang( $seo );
slp_check( 'https://example.com/es/category/news/page/2/' === ( $tags['es-ES'] ?? '' ) && 'https://example.com/category/news/page/2/' === ( $tags['x-default'] ?? '' ), 'A later page keeps its page number, got ' . wp_json_encode( $tags ) );
seo_test_request_language( 'es-es' );
slp_check( false !== strpos( seo_test_capture( [ $seo, 'add_canonical_tag' ] ), 'href="https://example.com/es/category/news/page/2/"' ), 'A later page canonicalizes to itself' );
seo_test_request_language( '' );

$seo = slp_reset();
$GLOBALS['wp']                 = (object) [ 'request' => 'page/3', 'query_string' => '' ];
$GLOBALS['wp_test_is_home']    = true;
$GLOBALS['wp_test_is_paged']   = true;
$tags = slp_hreflang( $seo );
slp_check( 'https://example.com/es/page/3/' === ( $tags['es-ES'] ?? '' ), 'A later page of the blog home is not the home page, got ' . wp_json_encode( $tags ) );
$GLOBALS['wp']               = (object) [ 'request' => '', 'query_string' => '' ];
$GLOBALS['wp_test_is_paged'] = false;
$tags = slp_hreflang( $seo );
slp_check( 'https://example.com/es/' === ( $tags['es-ES'] ?? '' ), 'The first page of the blog home is the home address, got ' . wp_json_encode( $tags ) );
unset( $GLOBALS['wp_test_is_home'] );

// Plain permalinks name the listing by its query variables.
$seo = slp_reset();
slp_listing( '', true, 'cat=3&paged=2' );
$tags = slp_hreflang( $seo );
slp_check( 'https://example.com/es/?cat=3&paged=2' === ( $tags['es-ES'] ?? '' ), 'A plain-permalink listing keeps its query variables, got ' . wp_json_encode( $tags ) );

// A page a plugin draws without a post announces its own address in every language,
// also when the plugin names an unrelated post as the queried object.
foreach ( [ 0, 42 ] as $queried ) {
	$seo = slp_reset();
	$GLOBALS['wp']                        = (object) [ 'request' => 'knowledge-base', 'query_string' => '' ];
	$GLOBALS['wp_test_queried_object_id'] = $queried;
	$GLOBALS['wp_test_permalinks'][42]    = 'https://example.com/an-unrelated-post/';
	$tags = slp_hreflang( $seo );
	slp_check(
		[ 'en-US' => 'https://example.com/knowledge-base/', 'es-ES' => 'https://example.com/es/knowledge-base/', 'x-default' => 'https://example.com/knowledge-base/' ] === $tags,
		"A plugin page (queried object {$queried}) carries its own alternates, got " . wp_json_encode( $tags )
	);
}

// Search results, a missing page, and the setting that turns the tags off.
$seo = slp_reset();
$GLOBALS['wp']                        = (object) [ 'request' => 'search/dance', 'query_string' => '' ];
$GLOBALS['wp_test_queried_object_id'] = 0;
$GLOBALS['wp_test_is_search']         = true;
slp_check( [] === slp_hreflang( $seo ), 'A search page carries no hreflang' );
$seo = slp_reset();
$GLOBALS['wp']                        = (object) [ 'request' => 'no-such-page', 'query_string' => '' ];
$GLOBALS['wp_test_is_404']            = true;
slp_check( [] === slp_hreflang( $seo ), 'A missing page carries no hreflang' );
$GLOBALS['wp_test_is_404'] = false;
$seo = slp_reset( [ 'output_hreflang' => false ] );
slp_listing( 'category/news' );
slp_check( [] === slp_hreflang( $seo ), 'A listing prints no hreflang when the setting is off' );
$seo = slp_reset( [ 'include_x_default' => false ] );
slp_listing( 'category/news' );
slp_check( ! isset( slp_hreflang( $seo )['x-default'] ), 'A listing prints no x-default when the setting is off' );

if ( $failures > 0 ) {
	fwrite( STDERR, "SEOListingPagesTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "SEOListingPagesTest passed\n";
