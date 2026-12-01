<?php

declare(strict_types=1);

// What search engines got is counted per day for a week and the last pages
// served in the original language are kept with the texts they were missing;
// at most one visit a minute is written.

use TranslateWP\Components\CrawlerOutcomes;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\Endpoints\Indexing;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function cot_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

/** A minute later: the write lock is gone. */
function cot_next_minute(): void {
	delete_transient( CrawlerOutcomes::LOCK_TRANSIENT );
}

wp_test_reset( [] );

// A translated visit and an original one are counted; the original one is kept with its missing texts.
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
cot_next_minute();
CrawlerOutcomes::record( false, 'https://example.com/b/', 'de', 4, [ 'Sale', 'Cart', 'Checkout', 'Fourth text', '<b>Tags</b> go' ] );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] && 1 === $summary['original'], 'One of each is counted, got ' . wp_json_encode( $summary ) );
cot_check( 1 === count( $summary['recent'] ) && 'https://example.com/b/' === $summary['recent'][0]['address'] && 'de' === $summary['recent'][0]['language'] && 4 === $summary['recent'][0]['missing'], 'The original page is kept, got ' . wp_json_encode( $summary['recent'] ) );
cot_check( [ 'Sale', 'Cart', 'Checkout' ] === $summary['recent'][0]['texts'], 'At most three texts are kept, got ' . wp_json_encode( $summary['recent'][0]['texts'] ) );
cot_next_minute();
CrawlerOutcomes::record( false, 'https://example.com/c/', 'de', null, [ '<b>Tags</b> go ' . str_repeat( 'x', 200 ) ] );
$texts = CrawlerOutcomes::summary()['recent'][0]['texts'];
cot_check( 80 >= mb_strlen( $texts[0] ) && false === strpos( $texts[0], '<b>' ), 'A kept text is plain and short, got ' . wp_json_encode( $texts ) );
cot_check( null === CrawlerOutcomes::summary()['recent'][0]['missing'], 'A page with no translation at all has no missing count' );

// At most one visit a minute is written.
wp_test_reset( [] );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
CrawlerOutcomes::record( false, 'https://example.com/z/', 'de', 1, [ 'X' ] );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] && 0 === $summary['original'] && [] === $summary['recent'], 'Only the first visit of the minute is written, got ' . wp_json_encode( $summary ) );

// The same page and language is listed once, the newest first, and no more than twenty are kept.
wp_test_reset( [] );
for ( $n = 1; $n <= 25; $n++ ) {
	cot_next_minute();
	CrawlerOutcomes::record( false, 'https://example.com/p' . $n . '/', 'de', $n, [ 'Text ' . $n ] );
}
cot_next_minute();
CrawlerOutcomes::record( false, 'https://example.com/p10/', 'de', 99, [ 'Again' ] );
$recent = CrawlerOutcomes::summary()['recent'];
cot_check( 20 === count( $recent ) && 'https://example.com/p10/' === $recent[0]['address'] && 99 === $recent[0]['missing'], 'The newest is first and the list holds twenty, got ' . count( $recent ) . ' first ' . ( $recent[0]['address'] ?? '' ) );
cot_check( 1 === count( array_filter( $recent, static fn ( array $entry ): bool => 'https://example.com/p10/' === $entry['address'] ) ), 'A page is listed once' );
cot_check( 'https://example.com/p6/' === $recent[19]['address'], 'The oldest kept is the twentieth newest, got ' . ( $recent[19]['address'] ?? '' ) );

// Only the last seven days are counted.
wp_test_reset( [] );
update_option( CrawlerOutcomes::OPTION, [ 'days' => [
	'2026-01-01' => [ 'translated' => 5, 'original' => 5 ],
	'2026-11-24' => [ 'translated' => 1, 'original' => 0 ],
	'2026-11-25' => [ 'translated' => 1, 'original' => 0 ],
	'2026-11-26' => [ 'translated' => 1, 'original' => 0 ],
	'2026-11-27' => [ 'translated' => 1, 'original' => 0 ],
	'2026-11-28' => [ 'translated' => 1, 'original' => 0 ],
	'2026-11-29' => [ 'translated' => 1, 'original' => 0 ],
], 'recent' => [] ] );
CrawlerOutcomes::record( false, 'https://example.com/a/', 'de', 1, [ 'X' ] );
$summary = CrawlerOutcomes::summary();
cot_check( 6 === $summary['translated'] && 1 === $summary['original'], 'The week holds the last seven days of counts, got ' . wp_json_encode( $summary ) );

// A damaged option reads as empty.
update_option( CrawlerOutcomes::OPTION, 'garbage' );
cot_check( [ 'translated' => 0, 'original' => 0, 'recent' => [] ] === CrawlerOutcomes::summary(), 'A damaged record reads as empty' );

// The endpoint hands the summary to the admin.
wp_test_reset( [] );
CrawlerOutcomes::record( false, 'https://example.com/b/', 'de', 2, [ 'Sale' ] );
$answer = ( new Indexing( 'translatewp', TRANSLATEWP_VERSION ) )->search_engines( new WP_REST_Request( 'GET', '/translatewp/v1/indexing/search-engines', [], [], '' ) );
cot_check( 1 === $answer['original'] && 'https://example.com/b/' === $answer['recent'][0]['address'], 'The endpoint answers with the summary, got ' . wp_json_encode( $answer ) );

// The crawler response records what the crawler was given.
function cot_crawler( string $html, array $pairs ): CrawlerResponse {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$page = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_permalinks'][ $page ]                           = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page;
	$GLOBALS['wp_test_queried_object_id']                             = $page;
	$GLOBALS['wp_test_is_singular']                                   = true;
	$_SERVER['HTTP_USER_AGENT']                                       = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	$_SERVER['REQUEST_METHOD']                                        = 'GET';
	LanguageUrl::set_requested_locale( 'de' );
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();
	if ( $pairs ) {
		$segments = [];
		$answers  = [];
		foreach ( array_keys( $pairs ) as $n => $source ) {
			$segments[]          = [ 'hash' => 's' . $n, 'markerPayload' => '⟪item_0001⟫' . $source ];
			$answers[ 's' . $n ] = '⟪item_0001⟫' . $pairs[ $source ];
		}
		TranslationStore::record_pending( 'https://example.com/contact/', $page, 'de', 'en', $segments );
		TranslationStore::resolve_pending( 'https://example.com/contact/', $page, 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) ) );
	}

	return new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION );
}

const COT_HTML = '<html lang="de"><head><title>Contact</title></head><body><h1>Contact</h1><p>Call us today.</p></body></html>';

$response = cot_crawler( COT_HTML, [ 'Contact' => 'Kontakt', 'Call us today.' => 'Rufen Sie uns heute an.' ] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] && 0 === $summary['original'], 'A page served translated is counted as translated, got ' . wp_json_encode( $summary ) );

$response = cot_crawler( COT_HTML, [ 'Contact' => 'Kontakt' ] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 0 === $summary['translated'] && 1 === $summary['original'] && 1 === $summary['recent'][0]['missing'] && [ 'Call us today.' ] === $summary['recent'][0]['texts'] && 'https://example.com/contact/' === $summary['recent'][0]['address'], 'A page with a text left over is recorded with that text, got ' . wp_json_encode( $summary ) );

$response = cot_crawler( COT_HTML, [] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['original'] && null === $summary['recent'][0]['missing'], 'A page with no translation at all is recorded without a count, got ' . wp_json_encode( $summary ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerOutcomesTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerOutcomesTest passed\n";
