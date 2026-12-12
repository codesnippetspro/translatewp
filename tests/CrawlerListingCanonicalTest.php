<?php

declare(strict_types=1);

// A crawler on a translated listing never gets an empty canonical: the original
// page it receives points at the listing's own source address, and what visitors
// reported for that address reaches it.

use TranslateWP\Components\CrawlerDetection;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function clc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const CLC_GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

function clc_site( string $request, bool $paged = false ): CrawlerResponse {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				],
			],
		]
	);
	$GLOBALS['wp']                        = (object) [ 'request' => $request, 'query_string' => '' ];
	$GLOBALS['wp_test_is_archive']        = true;
	$GLOBALS['wp_test_is_paged']          = $paged;
	// The queried object of a category is its term; a post of that id belongs to another page.
	$GLOBALS['clc_other_post']                                        = (int) wp_insert_post( [ 'post_type' => 'post', 'post_title' => 'Unrelated', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_queried_object_id']                             = $GLOBALS['clc_other_post'];
	$GLOBALS['wp_test_permalinks'][ $GLOBALS['clc_other_post'] ]      = 'https://example.com/an-unrelated-post/';
	$_SERVER['HTTP_USER_AGENT']           = CLC_GOOGLEBOT;
	$_SERVER['REQUEST_METHOD']            = 'GET';
	LanguageUrl::set_requested_locale( 'de' );
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();

	return new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION );
}

const CLC_PAGE = '<html lang="de"><head><title>News</title><link rel="canonical" href="https://example.com/de/category/news/" /></head>'
	. '<body><h1>News</h1><p>Latest posts.</p></body></html>';

// Nothing is translated yet: the original page, its canonical the listing's source address.
$response = clc_site( 'category/news' );
$html     = $response->render( CLC_PAGE );
clc_check( 1 === substr_count( $html, 'rel="canonical"' ), 'Exactly one canonical, got: ' . $html );
clc_check( false !== strpos( $html, '<link rel="canonical" href="https://example.com/category/news/" />' ), 'The canonical is the listing source address, got: ' . $html );
clc_check( false === strpos( $html, 'href=""' ) && false === strpos( $html, 'an-unrelated-post' ), 'No empty canonical and no other page address, got: ' . $html );
clc_check( isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'The crawler is asked to come back' );

// A post that shares the term's id does not lend its translation to the listing.
$response = clc_site( 'category/news' );
TranslationStore::record_pending( 'https://example.com/an-unrelated-post/', $GLOBALS['clc_other_post'], 'de', 'en', [
	[ 'hash' => 'x1', 'markerPayload' => '⟪item_0001⟫News' ],
	[ 'hash' => 'x2', 'markerPayload' => '⟪item_0001⟫Latest posts.' ],
] );
TranslationStore::resolve_pending( 'https://example.com/an-unrelated-post/', $GLOBALS['clc_other_post'], 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( [ 'x1' => '⟪item_0001⟫Fremd', 'x2' => '⟪item_0001⟫Fremder Text.' ], array_flip( $hashes ) ) );
$html = $response->render( CLC_PAGE );
clc_check( false === strpos( $html, 'Fremd' ), 'The listing is not translated with another page\'s text, got: ' . $html );
clc_check( false !== strpos( $html, '<link rel="canonical" href="https://example.com/category/news/" />' ), 'It is still served as the original with its own canonical' );

// A later page of the listing names itself.
$response = clc_site( 'category/news/page/2', true );
$html     = $response->render( CLC_PAGE );
clc_check( false !== strpos( $html, '<link rel="canonical" href="https://example.com/category/news/page/2/" />' ), 'A later page is its own canonical, got: ' . $html );

// A page without any canonical gets one too, and a single page whose address is unknown does not print an empty one.
$response = clc_site( 'tag/dance' );
$html     = $response->render( '<html lang="de"><head><title>Dance</title></head><body><p>Dance</p></body></html>' );
clc_check( false !== strpos( $html, '<link rel="canonical" href="https://example.com/tag/dance/" />' ), 'A listing without a canonical gets the source one, got: ' . $html );

$response = clc_site( 'about' );
$GLOBALS['wp_test_is_archive']     = false;
$GLOBALS['wp_test_is_singular']    = true;
$GLOBALS['wp_test_permalinks'][ $GLOBALS['clc_other_post'] ] = '';
$html = $response->render( CLC_PAGE );
clc_check( false === strpos( $html, 'href=""' ) && false !== strpos( $html, 'rel="canonical" href="https://example.com/about/"' ), 'A page whose permalink is unknown falls back to its source address, got: ' . $html );

// What visitors reported for the listing's address reaches the crawler.
$response = clc_site( 'category/news' );
TranslationStore::record_pending( 'https://example.com/category/news/', 0, 'de', 'en', [
	[ 'hash' => 'n1', 'markerPayload' => '⟪item_0001⟫News' ],
	[ 'hash' => 'n2', 'markerPayload' => '⟪item_0001⟫Latest posts.' ],
] );
TranslationStore::resolve_pending( 'https://example.com/category/news/', 0, 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( [ 'n1' => '⟪item_0001⟫Nachrichten', 'n2' => '⟪item_0001⟫Neueste Beiträge.' ], array_flip( $hashes ) ) );
$html = $response->render( CLC_PAGE );
clc_check( false !== strpos( $html, '<h1>Nachrichten</h1><p>Neueste Beiträge.</p>' ), 'A listing translated by visitors is served translated, got: ' . $html );
clc_check( ! isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'A complete translation sends no Retry-After' );

// The posts page of a site with a static front page is served from what is stored under that page.
$response = clc_site( 'journal' );
$GLOBALS['wp_test_is_archive']  = false;
$GLOBALS['wp_test_is_home']     = true;
$posts_page                     = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Journal', 'post_status' => 'publish' ] );
$GLOBALS['wp_test_queried_object_id']          = $posts_page;
$GLOBALS['wp_test_permalinks'][ $posts_page ] = 'https://example.com/journal/';
TranslationStore::record_pending( 'https://example.com/journal/', $posts_page, 'de', 'en', [
	[ 'hash' => 'j1', 'markerPayload' => '⟪item_0001⟫News' ],
	[ 'hash' => 'j2', 'markerPayload' => '⟪item_0001⟫Latest posts.' ],
] );
TranslationStore::resolve_pending( 'https://example.com/journal/', $posts_page, 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( [ 'j1' => '⟪item_0001⟫Journal', 'j2' => '⟪item_0001⟫Neueste Beiträge.' ], array_flip( $hashes ) ) );
$html = $response->render( CLC_PAGE );
clc_check( false !== strpos( $html, '<h1>Journal</h1><p>Neueste Beiträge.</p>' ), 'The posts page is served translated from its own store, got: ' . $html );
$GLOBALS['wp_test_is_home'] = false;

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerListingCanonicalTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerListingCanonicalTest passed\n";
