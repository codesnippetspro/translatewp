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
	delete_option( CrawlerOutcomes::LOCK_OPTION );
}

/** The UTC date $days ago. */
function cot_day( int $days ): string {
	return gmdate( 'Y-m-d', time() - $days * 86400 );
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

// Seven calendar days (UTC) are counted, on write and on read; older counts are dropped even when the site was quiet.
wp_test_reset( [] );
update_option( CrawlerOutcomes::OPTION, [ 'days' => [
	cot_day( 300 ) => [ 'translated' => 5, 'original' => 17 ],
	cot_day( 7 )   => [ 'translated' => 4, 'original' => 4 ],
	cot_day( 6 )   => [ 'translated' => 1, 'original' => 0 ],
	cot_day( 3 )   => [ 'translated' => 2, 'original' => 1 ],
], 'recent' => [] ] );
$summary = CrawlerOutcomes::summary();
cot_check( 3 === $summary['translated'] && 1 === $summary['original'], 'Reading counts the last seven calendar days only, got ' . wp_json_encode( $summary ) );
CrawlerOutcomes::record( false, 'https://example.com/a/', 'de', 1, [ 'X' ] );
$stored = get_option( CrawlerOutcomes::OPTION );
cot_check( [ cot_day( 6 ), cot_day( 3 ), cot_day( 0 ) ] === array_keys( $stored['days'] ), 'Writing keeps only the last seven calendar days, got ' . wp_json_encode( array_keys( $stored['days'] ) ) );
$summary = CrawlerOutcomes::summary();
cot_check( 3 === $summary['translated'] && 2 === $summary['original'], 'The week holds the last seven days of counts, got ' . wp_json_encode( $summary ) );

// A quiet site: counts older than a week are gone from what is reported.
wp_test_reset( [] );
update_option( CrawlerOutcomes::OPTION, [ 'days' => [ cot_day( 300 ) => [ 'translated' => 0, 'original' => 17 ] ], 'recent' => [] ] );
cot_check( 0 === CrawlerOutcomes::summary()['original'], 'Old counts are not reported on a quiet site' );

// Nothing is recorded for a logged-in visitor, and such a visit does not use up the minute.
wp_test_reset( [] );
$GLOBALS['wp_test_logged_in'] = true;
CrawlerOutcomes::record( false, 'https://example.com/me/', 'de', 2, [ 'Hello Jane Citizen' ] );
$GLOBALS['wp_test_logged_in'] = false;
cot_check( [ 'translated' => 0, 'tolerated' => 0, 'original' => 0, 'recent' => [] ] === CrawlerOutcomes::summary(), 'A logged-in visit records nothing' );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
cot_check( 1 === CrawlerOutcomes::summary()['translated'], 'A logged-in visit leaves the minute to the next visitor' );

// The texts of a callable are asked for once, only when the visit is written.
wp_test_reset( [] );
$asked = 0;
$texts = static function () use ( &$asked ): array {
	++$asked;
	return [ 'Sale' ];
};
CrawlerOutcomes::record( false, 'https://example.com/a/', 'de', 1, $texts );
CrawlerOutcomes::record( false, 'https://example.com/b/', 'de', 1, $texts );
cot_check( 1 === $asked && [ 'Sale' ] === CrawlerOutcomes::summary()['recent'][0]['texts'], 'The texts are asked for only for the visit that is written, asked ' . $asked );
CrawlerOutcomes::record( true, 'https://example.com/c/', 'de', null, $texts );
cot_check( 1 === $asked, 'A page served translated asks for no texts' );

// Two workers that find the lock lapsed at the same moment: one writes, the other does not.
wp_test_reset( [] );
update_option( CrawlerOutcomes::LOCK_OPTION, (string) ( time() - 10 ) );
$GLOBALS['wp_test_after_raw_option_read'] = static function (): void {
	CrawlerOutcomes::record( true, 'https://example.com/worker-b/', 'de' );
};
CrawlerOutcomes::record( false, 'https://example.com/worker-a/', 'de', 1, [ 'X' ] );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] + $summary['original'], 'Two workers on a lapsed lock write one visit, got ' . wp_json_encode( $summary ) );

// Two workers starting together on a free lock: one writes.
wp_test_reset( [] );
$GLOBALS['wp_test_before_lock_insert'] = static function (): void {
	CrawlerOutcomes::record( true, 'https://example.com/worker-b/', 'de' );
};
CrawlerOutcomes::record( false, 'https://example.com/worker-a/', 'de', 1, [ 'X' ] );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] + $summary['original'], 'Two workers on a free lock write one visit, got ' . wp_json_encode( $summary ) );

// A held lock is respected, and a lapsed one is taken over after its minute.
wp_test_reset( [] );
update_option( CrawlerOutcomes::LOCK_OPTION, (string) ( time() + 30 ) );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
cot_check( 0 === CrawlerOutcomes::summary()['translated'], 'A lock still held lets nothing through' );
update_option( CrawlerOutcomes::LOCK_OPTION, (string) ( time() - 1 ) );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de' );
cot_check( 1 === CrawlerOutcomes::summary()['translated'] && (int) get_option( CrawlerOutcomes::LOCK_OPTION ) > time(), 'A lapsed lock is taken over for the next minute' );

// A page served translated with a few texts missing is counted on its own and listed with the rule and its texts.
wp_test_reset( [] );
CrawlerOutcomes::record( true, 'https://example.com/a/', 'de', 2, [ 'Sale', 'Cart' ], 'tolerated' );
$summary = CrawlerOutcomes::summary();
cot_check( 0 === $summary['translated'] && 1 === $summary['tolerated'] && 0 === $summary['original'], 'A page served with texts missing is its own count, got ' . wp_json_encode( $summary ) );
cot_check( true === $summary['recent'][0]['served'] && 'tolerated' === $summary['recent'][0]['rule'] && 2 === $summary['recent'][0]['missing'] && [ 'Sale', 'Cart' ] === $summary['recent'][0]['texts'], 'and listed as served, with its rule, count and texts, got ' . wp_json_encode( $summary['recent'] ) );
cot_next_minute();
CrawlerOutcomes::record( true, 'https://example.com/b/', 'de', 0, null, 'complete' );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['translated'] && 1 === $summary['tolerated'] && 1 === count( $summary['recent'] ), 'A complete page is counted as translated and is not listed, got ' . wp_json_encode( $summary ) );
cot_next_minute();
CrawlerOutcomes::record( false, 'https://example.com/c/', 'de', 12, [ 'X' ], 'nodes' );
$entry = CrawlerOutcomes::summary()['recent'][0];
cot_check( false === $entry['served'] && 'nodes' === $entry['rule'], 'A page that fell back is listed with the rule that decided, got ' . wp_json_encode( $entry ) );

// A damaged option reads as empty.
update_option( CrawlerOutcomes::OPTION, 'garbage' );
cot_check( [ 'translated' => 0, 'tolerated' => 0, 'original' => 0, 'recent' => [] ] === CrawlerOutcomes::summary(), 'A damaged record reads as empty' );

// The endpoint hands the summary to the admin.
wp_test_reset( [] );
CrawlerOutcomes::record( false, 'https://example.com/b/', 'de', 2, [ 'Sale' ] );
$answer = ( new Indexing( 'translatewp', TRANSLATEWP_VERSION ) )->search_engines( new WP_REST_Request( 'GET', '/translatewp/v1/indexing/search-engines', [], [], '' ) );
cot_check( 1 === $answer['original'] && 'https://example.com/b/' === $answer['recent'][0]['address'], 'The endpoint answers with the summary, got ' . wp_json_encode( $answer ) );

// The crawler response records what the crawler was given.
/** $pairs: source => translation in the page's store; $read: source texts the page's last read collected. */
function cot_crawler( string $html, array $pairs, array $read = [] ): CrawlerResponse {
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
	$GLOBALS['wp_test_post_type_map']                                 = [ $page => 'page' ];
	$GLOBALS['wp_test_permalinks'][ $page ]                           = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page;
	$GLOBALS['wp_test_queried_object_id']                             = $page;
	$GLOBALS['wp_test_is_singular']                                   = true;
	$_SERVER['HTTP_USER_AGENT']                                       = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
	$_SERVER['REQUEST_METHOD']                                        = 'GET';
	LanguageUrl::set_requested_locale( 'de' );
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();
	if ( $read ) {
		$queue = new IndexQueue();
		$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/contact/', 'priority' => 1 ] ] );
		$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
		$items   = [];
		foreach ( $read as $n => $source ) {
			$items[] = [ 'groupId' => 'r' . $n, 'markerPayload' => '⟪item_0001⟫' . $source, 'contextKind' => 'text-flow' ];
		}
		$queue->append_extraction( (int) $claimed[0]['id'], $items, true );
	}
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

$response = cot_crawler( COT_HTML, [ 'Contact' => 'Kontakt' ], [ 'Contact', 'Call us today.' ] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 0 === $summary['translated'] && 1 === $summary['original'] && 1 === $summary['recent'][0]['missing'] && [ 'Call us today.' ] === $summary['recent'][0]['texts'] && 'https://example.com/contact/' === $summary['recent'][0]['address'], 'A page with a text of its last read left over is recorded with that text, got ' . wp_json_encode( $summary ) );

// A text the page's last read did not collect (what one visitor was shown) is counted, never kept.
$personal = '<html lang="de"><head><title>Contact</title></head><body><h1>Contact</h1><p>Hello Jane Citizen, your email is jane@example.com.</p></body></html>';
$response = cot_crawler( $personal, [ 'Contact' => 'Kontakt' ], [ 'Contact', 'Call us today.' ] );
$response->render( $personal );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['original'] && 1 === $summary['recent'][0]['missing'] && [] === $summary['recent'][0]['texts'], 'A text that is not part of the last read is counted but not kept, got ' . wp_json_encode( $summary ) );
cot_check( false === strpos( wp_json_encode( get_option( CrawlerOutcomes::OPTION ) ), 'Jane' ), 'No visitor text reaches the stored record' );

// A page that was never read keeps no text either.
$response = cot_crawler( COT_HTML, [ 'Contact' => 'Kontakt' ] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['original'] && [] === $summary['recent'][0]['texts'], 'A page without a read keeps no text, got ' . wp_json_encode( $summary ) );

// A logged-in visitor with a crawler user agent is not recorded at all.
$response = cot_crawler( $personal, [ 'Contact' => 'Kontakt' ], [ 'Contact', 'Call us today.' ] );
$GLOBALS['wp_test_logged_in'] = true;
$response->render( $personal );
$GLOBALS['wp_test_logged_in'] = false;
cot_check( [ 'translated' => 0, 'tolerated' => 0, 'original' => 0, 'recent' => [] ] === CrawlerOutcomes::summary(), 'A logged-in visitor is not recorded, got ' . wp_json_encode( CrawlerOutcomes::summary() ) );

$response = cot_crawler( COT_HTML, [] );
$response->render( COT_HTML );
$summary = CrawlerOutcomes::summary();
cot_check( 1 === $summary['original'] && null === $summary['recent'][0]['missing'], 'A page with no translation at all is recorded without a count, got ' . wp_json_encode( $summary ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerOutcomesTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerOutcomesTest passed\n";
