<?php

declare(strict_types=1);

// The texts the site's read pages share (header, footer, menus) are looked up
// once per language, kept, and used for the pages the site never read. The
// readiness pass builds them; a crawler request only reads them.

use TranslateWP\Components\CrawlerTranslation;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function csm_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function csm_hash( string $source, string $locale = 'de', string $kind = 'text-flow' ): string {
	return TranslationFingerprint::compute_hash( '⟪item_0001⟫' . $source, TranslationProxySettings::default_locale(), $locale, $kind, TranslationProxySettings::ai_settings( $locale ) );
}

/** Two read pages: both carry the header and footer; each has its own body. */
function csm_site( array $extra_items = [] ): IndexQueue {
	// $extra_items: further segments on both pages, each [ source, kind ].
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$queue = new IndexQueue();
	foreach ( [ 7 => 'Welcome', 8 => 'Contact' ] as $id => $body ) {
		$GLOBALS['wp_test_post_type_map'][ $id ] = 'page';
		$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $id, 'url' => 'https://example.com/page-' . $id . '/', 'priority' => 1 ] ] );
		$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
		$items   = [];
		foreach ( array_merge( [ [ 'Skip to content', 'text-flow' ], [ 'Imprint', 'text-flow' ], [ $body . ' text', 'text-flow' ] ], $extra_items ) as $n => [ $source, $kind ] ) {
			$items[] = [ 'groupId' => 'g' . $n, 'markerPayload' => '⟪item_0001⟫' . $source, 'contextKind' => $kind ];
		}
		$queue->append_extraction( (int) $claimed[0]['id'], $items, true );
	}

	return $queue;
}

function csm_lookup( array &$asked, array $answers ): callable {
	return static function ( string $locale, array $hashes ) use ( &$asked, $answers ) {
		$asked[] = [ $locale, $hashes ];
		return array_intersect_key( $answers[ $locale ] ?? [], array_flip( $hashes ) );
	};
}

function csm_de(): array {
	return [
		csm_hash( 'Skip to content' ) => '⟪item_0001⟫Zum Inhalt springen',
		csm_hash( 'Imprint' )         => '⟪item_0001⟫Impressum',
		csm_hash( 'Welcome text' )    => '⟪item_0001⟫Willkommenstext',
	];
}

// Only the segments on two or more read pages are looked up, once per language, and the texts are kept.
csm_site();
$de      = csm_de();
$asked   = [];
$rebuilt = CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => $de ] ) );
csm_check( [ 'de' ] === $rebuilt, 'The German map is built' );
csm_check( 1 === count( $asked ) && 2 === count( $asked[0][1] ) && [ csm_hash( 'Skip to content' ), csm_hash( 'Imprint' ) ] === array_values( array_intersect( [ csm_hash( 'Skip to content' ), csm_hash( 'Imprint' ) ], $asked[0][1] ) ), 'Only the two shared segments are asked for, in one call, got ' . wp_json_encode( $asked ) );
csm_check( [ 'Skip to content' => 'Zum Inhalt springen', 'Imprint' => 'Impressum' ] === CrawlerTranslation::shared_map( 'de' ), 'The shared texts are kept, got ' . wp_json_encode( CrawlerTranslation::shared_map( 'de' ) ) );
csm_check( [] === CrawlerTranslation::shared_map( 'fr' ), 'A language never built has no shared texts' );

// Not rebuilt before ten minutes have passed; rebuilt after.
$asked = [];
csm_check( [] === CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => $de ] ) ) && [] === $asked, 'A map built a moment ago is not built again' );
$key = 'twp_crawler_shared_' . md5( 'de|' . TranslationStore::cache_generation_for( 'de' ) );
set_transient( $key, [ 'built' => time() - 700, 'map' => CrawlerTranslation::shared_map( 'de' ) ], 3600 );
csm_check( [ 'de' ] === CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => $de ] ) ) && 1 === count( $asked ), 'A map older than ten minutes is built again' );

// A lookup that fails keeps the map the language had; a language never built stays empty.
set_transient( $key, [ 'built' => time() - 700, 'map' => [ 'Imprint' => 'Impressum' ] ], 3600 );
csm_check( [] === CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, static fn () => new WP_Error( 'http', 'down' ) ) && [ 'Imprint' => 'Impressum' ] === CrawlerTranslation::shared_map( 'de' ), 'A failed lookup keeps the old map' );
csm_site();
csm_check( [] === CrawlerTranslation::rebuild_shared_maps( [ 'fr' ], 5.0, static fn () => new WP_Error( 'http', 'down' ) ) && [] === CrawlerTranslation::shared_map( 'fr' ), 'A failed first lookup leaves the language without a map' );

// A segment the cache does not hold adds nothing; nothing half is kept.
csm_site();
$asked = [];
CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => [ csm_hash( 'Imprint' ) => '⟪item_0001⟫Impressum' ] ] ) );
csm_check( [ 'Imprint' => 'Impressum' ] === CrawlerTranslation::shared_map( 'de' ), 'A shared segment missing from the cache adds no text, got ' . wp_json_encode( CrawlerTranslation::shared_map( 'de' ) ) );

// A text two shared segments translate differently is dropped.
// The same words again as a segment of another kind, on both pages.
csm_site( [ [ 'Skip to content', 'button' ] ] );
$asked    = [];
$conflict = [
	csm_hash( 'Skip to content' )                 => '⟪item_0001⟫Zum Inhalt springen',
	csm_hash( 'Skip to content', 'de', 'button' ) => '⟪item_0001⟫Weiter zum Inhalt',
	csm_hash( 'Imprint' )                         => '⟪item_0001⟫Impressum',
];
CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => $conflict ] ) );
csm_check( [ 'Imprint' => 'Impressum' ] === CrawlerTranslation::shared_map( 'de' ), 'A text translated two ways is not shared, got ' . wp_json_encode( CrawlerTranslation::shared_map( 'de' ) ) );

// No time left: nothing is built.
csm_site();
$de    = csm_de();
$asked = [];
csm_check( [] === CrawlerTranslation::rebuild_shared_maps( [ 'de', 'fr' ], 0.0, csm_lookup( $asked, [ 'de' => $de ] ) ) && [] === $asked, 'A spent budget builds nothing' );

// The readiness pass builds the maps of the translation languages.
csm_site();
$de    = csm_de();
$asked = [];
$pass  = new ReadinessReconcile( 'translate', TRANSLATEWP_VERSION, new Indexer( 'translate', TRANSLATEWP_VERSION, new IndexQueue() ), csm_lookup( $asked, [ 'de' => $de ] ), static fn (): int => time(), false );
$pass->run();
csm_check( [ 'Skip to content' => 'Zum Inhalt springen', 'Imprint' => 'Impressum' ] === CrawlerTranslation::shared_map( 'de' ), 'The readiness pass builds the shared map, got ' . wp_json_encode( CrawlerTranslation::shared_map( 'de' ) ) );

// A crawler request reads the map and asks the service for nothing of it.
csm_site();
$de    = csm_de();
$asked = [];
CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, csm_lookup( $asked, [ 'de' => $de ] ) );
$GLOBALS['wp_test_remote_posts'] = [];
$GLOBALS['wp']                   = (object) [ 'request' => 'category/news', 'query_string' => '' ];
$GLOBALS['wp_test_is_archive']   = true;
$_SERVER['HTTP_USER_AGENT']      = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
$_SERVER['REQUEST_METHOD']       = 'GET';
LanguageUrl::set_requested_locale( 'de' );
CrawlerResponse::reset();
TranslationStore::flush_read_cache();
$response = new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION );
$html     = $response->render( '<html lang="de"><head><title>News</title></head><body><a href="#">Skip to content</a><footer>Imprint</footer></body></html>' );
csm_check( false !== strpos( $html, 'Zum Inhalt springen' ) && false !== strpos( $html, 'Impressum' ), 'A page the site never read is served translated when its texts are all shared, got ' . $html );
csm_check( [] === array_filter( $GLOBALS['wp_test_remote_posts'], static fn ( array $post ): bool => false !== strpos( (string) ( $post['path'] ?? '' ), 'lookup' ) ), 'The crawler request asked the service for no lookup' );
$html = $response->render( '<html lang="de"><head><title>News</title></head><body><a href="#">Skip to content</a><p>Own news text.</p></body></html>' );
csm_check( false !== strpos( $html, 'Own news text.' ) && false === strpos( $html, 'Zum Inhalt' ) && isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'A page with a text of its own that nothing covers is still served as the original' );

/** A queue of $n finished read rows of 40 ordinary paragraphs each. */
function csm_many_read_rows( int $n ): void {
	csm_site();
	$template = $GLOBALS['wp_test_inserted_posts'][0];
	$items    = [];
	for ( $j = 0; $j < 40; $j++ ) {
		$items[] = [
			'groupId'       => 'g' . $j,
			'markerPayload' => '⟪item_0001⟫' . str_repeat( 'Article content words ', 25 ) . $j,
			'contextKind'   => 'text-flow',
		];
	}
	$template['post_content'] = wp_json_encode( $items );
	$GLOBALS['wp_test_inserted_posts'] = [];
	for ( $j = 0; $j < $n; $j++ ) {
		$row                                 = $template;
		$row['ID']                           = 100 + $j;
		$row['meta_input']['_twp_object_id'] = 10000 + $j;
		$GLOBALS['wp_test_inserted_posts'][] = $row;
	}
	$GLOBALS['wp_test_posts']['twp_index_item'] = array_column( $GLOBALS['wp_test_inserted_posts'], 'ID' );
}

// A big queue: no more than 200 read pages are decoded, none when the time is spent, and other readers of the queue still get every row.
csm_many_read_rows( 300 );
$none = static fn (): array => [];
$GLOBALS['wp_test_post_content_reads'] = 0;
CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 0.0, $none );
csm_check( 0 === $GLOBALS['wp_test_post_content_reads'], 'With no time left no page is decoded, got ' . $GLOBALS['wp_test_post_content_reads'] );
CrawlerTranslation::rebuild_shared_maps( [ 'de' ], 5.0, $none );
csm_check( 200 === $GLOBALS['wp_test_post_content_reads'], 'The rebuild decodes at most 200 read pages of 300, got ' . $GLOBALS['wp_test_post_content_reads'] );
$GLOBALS['wp_test_post_content_reads'] = 0;
csm_check( 300 === count( ( new IndexQueue() )->read_rows() ) && 300 === $GLOBALS['wp_test_post_content_reads'], 'read_rows() without a limit still returns and decodes every row' );
$GLOBALS['wp_test_post_content_reads'] = 0;
csm_check( 5 === count( ( new IndexQueue() )->read_rows( 5 ) ) && 5 === $GLOBALS['wp_test_post_content_reads'], 'read_rows( 5 ) decodes five rows' );

// Rows that are not finished read rows are never decoded.
csm_site();
$queue = new IndexQueue();
$queue->enqueue( [ [ 'object_type' => 'page', 'object_id' => 91, 'url' => 'https://example.com/page-91/', 'language' => 'de', 'priority' => 1 ] ] );
$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => 92, 'url' => 'https://example.com/page-92/', 'priority' => 1 ] ] );
$GLOBALS['wp_test_post_content_reads'] = 0;
csm_check( 2 === count( $queue->read_rows( 200 ) ) && 2 === $GLOBALS['wp_test_post_content_reads'], 'Only the finished read rows are returned and decoded, got ' . count( $queue->read_rows( 200 ) ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerSharedMapTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerSharedMapTest passed\n";
