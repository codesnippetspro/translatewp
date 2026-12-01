<?php

declare(strict_types=1);

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '0.9.0' );
}

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function connected_options(): array {
	return [ 'site' => [ 'id' => '00000000-0000-4000-8000-0000000000ab', 'token' => 'site-token' ] ];
}

/**
 * Counts every url_to_postid() lookup the stub answers, notes whether the
 * lean-query hook was on at that moment, and can fail one URL.
 */
final class CountingPostIds implements ArrayAccess {
	public array $lookups = [];
	public array $hooked = [];
	public string $fail_on = '';
	private array $ids;

	public function __construct( array $ids ) {
		$this->ids = $ids;
	}

	public function offsetExists( $offset ): bool {
		$this->lookups[] = (string) $offset;
		$this->hooked[]  = has_action( 'pre_get_posts' );
		if ( '' !== $this->fail_on && $this->fail_on === (string) $offset ) {
			throw new RuntimeException( 'lookup failed' );
		}
		return isset( $this->ids[ $offset ] );
	}

	public function offsetGet( $offset ): mixed {
		return $this->ids[ $offset ];
	}

	public function offsetSet( $offset, $value ): void {
		$this->ids[ $offset ] = $value;
	}

	public function offsetUnset( $offset ): void {
		unset( $this->ids[ $offset ] );
	}
}

function queue_row( string $object_type, int $object_id, string $url, string $language ): array {
	return [
		'object_type' => $object_type,
		'object_id'   => $object_id,
		'url'         => $url,
		'page_title'  => 'Page ' . $object_id,
		'language'    => $language,
		'priority'    => 100,
	];
}

wp_test_reset( connected_options() );
wp_test_set_filter( 'translatewp/indexer_objects', static fn( $objects ) => [ 1 => 'page', 2 => 'page' ] );
$GLOBALS['wp_test_inserted_posts'] = [
	[
		'ID'           => 1,
		'post_type'    => 'page',
		'post_title'   => 'Front page',
		'post_excerpt' => '',
		'post_content' => 'Welcome.',
		'post_status'  => 'publish',
	],
	[
		'ID'           => 2,
		'post_type'    => 'page',
		'post_title'   => 'About us',
		'post_excerpt' => '',
		'post_content' => 'Our story.',
		'post_status'  => 'publish',
	],
];
$GLOBALS['wp_test_posts']['page'] = [ 1, 2 ];

$queue   = new IndexQueue();
$indexer = new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue );

// A queue in every state the admin reads: read pages (one finished, one
// claimed), a done page row, a dead page row, a pending page row and a
// visitor miss row.
$indexer->enqueue_read_rows();
$read = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
$indexer->submit_extraction( (int) $read[0]['id'], [ [ 'groupId' => 'g1', 'markerPayload' => 'm1' ] ], true );

$queue->enqueue(
	[
		queue_row( 'page', 1, 'https://example.com/', 'de' ),
		queue_row( 'page', 2, 'https://example.com/about/', 'de' ),
		queue_row( 'page', 2, 'https://example.com/about/', 'fr' ),
	]
);
$row_ids = [];
foreach ( $queue->list_rows() as $listed ) {
	$row_ids[ $listed['object_id'] . '|' . $listed['language'] ] = (int) $listed['id'];
}
$queue->claim_rows( [ $row_ids['1|de'] ] );
$queue->store_payload( $row_ids['1|de'], (string) wp_json_encode( [ [ 'groupId' => 'g', 'markerPayload' => 'm' ] ] ) );
$queue->claim_rows( [ $row_ids['1|de'] ] );
$queue->complete( $row_ids['1|de'] );
$queue->mark_translated( [ $row_ids['1|de'] ] );
for ( $attempt = 0; $attempt < IndexQueue::MAX_ATTEMPTS; $attempt++ ) {
	$queue->claim_rows( [ $row_ids['2|de'] ] );
	$queue->fail( $row_ids['2|de'], 'page_fetch_403' );
}
$queue->enqueue_miss_page( queue_row( 'miss', 77, 'https://example.com/shop/item/', 'de' ), [ [ 'groupId' => 'g2', 'markerPayload' => 'm2' ] ] );

// --- every read the status and page list make returns the same inside a snapshot ---
$reads = [ 'counts', 'list_rows', 'read_rows', 'read_counts', 'changed_since_read_count', 'read_scan_progress', 'failed_items' ];
$plain = [];
foreach ( $reads as $read_name ) {
	$plain[ $read_name ] = $queue->$read_name();
}
$snapshot = $queue->with_snapshot(
	static function () use ( $queue, $reads ): array {
		$result = [];
		foreach ( $reads as $read_name ) {
			$result[ $read_name ] = $queue->$read_name();
		}
		return $result;
	}
);
foreach ( $reads as $read_name ) {
	assert_true( $plain[ $read_name ] === $snapshot[ $read_name ], "{$read_name} must not change inside a snapshot: " . wp_json_encode( $plain[ $read_name ] ) . ' vs ' . wp_json_encode( $snapshot[ $read_name ] ) );
}
assert_true( 4 === count( $plain['list_rows'] ) && 1 === count( $plain['read_rows'] ) && 1 === count( $plain['failed_items'] ), 'precondition: the queue holds every row state, got ' . wp_json_encode( $plain['counts'] ) );

// --- a snapshot is dropped afterwards: a later write is seen ---
$queue->enqueue( [ queue_row( 'page', 1, 'https://example.com/', 'fr' ) ] );
assert_true( count( $queue->list_rows() ) === count( $plain['list_rows'] ) + 1, 'a row queued after the snapshot must be listed' );
assert_true( $queue->with_snapshot( static fn (): array => $queue->list_rows() ) === $queue->list_rows(), 'a new snapshot must see the new row' );

// --- the store resolves each URL once inside cached reads, with the same results ---
$miss_url = 'https://example.com/shop/item/';
$page_url = 'https://example.com/about/';
TranslationStore::record_pending( $miss_url, 0, 'de', 'en', [ [ 'hash' => 'h-miss', 'markerPayload' => '⟪item_0001⟫Artikel' ] ] );
TranslationStore::record_pending( $page_url, 2, 'de', 'en', [ [ 'hash' => 'h-about', 'markerPayload' => '⟪item_0001⟫Über uns' ] ] );
$ids = new CountingPostIds( [ $page_url => 2 ] );
$GLOBALS['wp_test_url_to_postid'] = $ids;

$read_store = static function () use ( $miss_url, $page_url ): array {
	$result = [];
	foreach ( [ $miss_url, $page_url ] as $url ) {
		foreach ( [ 'de', 'fr' ] as $locale ) {
			$result[] = [
				TranslationStore::segment_count( $url, $locale, 0 ),
				TranslationStore::title_state( $url, 'About us', $locale, 0 ),
				TranslationStore::resolve_post_id( $url ),
			];
		}
	}
	return $result;
};
$uncached         = $read_store();
$uncached_lookups = count( $ids->lookups );
$ids->lookups     = [];
$cached           = TranslationStore::with_cached_reads( $read_store );
assert_true( $uncached === $cached, 'cached reads must return what uncached reads return: ' . wp_json_encode( $uncached ) . ' vs ' . wp_json_encode( $cached ) );
assert_true( 2 === count( $ids->lookups ), 'cached reads must resolve each URL once, got ' . count( $ids->lookups ) . ' (uncached ' . $uncached_lookups . ')' );
assert_true( 1 === $uncached[0][0] && 1 === $uncached[2][0], 'precondition: both URLs hold one pending segment, got ' . wp_json_encode( $uncached ) );

// --- inside cached reads, URLs differing only in their query resolve once ---
$variants = [ $page_url . '?orderby=price', $page_url . '?orderby=date', $page_url . '#reviews', $page_url . '?p=5' ];
foreach ( $variants as $variant ) {
	// As url_to_postid() resolves them: the query and fragment dropped, a p= parameter first.
	$ids[ $variant ] = false !== strpos( $variant, '?p=5' ) ? 5 : 2;
}
$expected = array_map( [ TranslationStore::class, 'resolve_post_id' ], $variants );
$ids->lookups = [];
$resolved     = TranslationStore::with_cached_reads( static fn (): array => array_map( [ TranslationStore::class, 'resolve_post_id' ], $variants ) );
assert_true( $expected === $resolved, 'query variants must resolve as url_to_postid() resolves them: ' . wp_json_encode( $expected ) . ' vs ' . wp_json_encode( $resolved ) );
assert_true( [ 2, 2, 2, 5 ] === $expected, 'precondition: the variants resolve, got ' . wp_json_encode( $expected ) );
assert_true( [ $variants[0], $variants[3] ] === $ids->lookups, 'query variants must share one lookup and a p= URL keep its own, got ' . wp_json_encode( $ids->lookups ) );

// --- a store write inside cached reads is seen by the next read ---
$after_write = TranslationStore::with_cached_reads(
	static function () use ( $miss_url ): int {
		TranslationStore::segment_count( $miss_url, 'de', 0 );
		TranslationStore::record_pending( $miss_url, 0, 'de', 'en', [ [ 'hash' => 'h-miss-2', 'markerPayload' => '⟪item_0001⟫Preis' ] ] );
		return TranslationStore::segment_count( $miss_url, 'de', 0 );
	}
);
assert_true( 2 === $after_write, 'a write inside cached reads must be seen by the next read, got ' . $after_write );

// --- a hooked url_to_postid filter keeps every URL to its own lookup ---
add_filter( 'url_to_postid', static fn ( $url ) => $url );
$ids->lookups = [];
TranslationStore::with_cached_reads( static fn (): array => array_map( [ TranslationStore::class, 'resolve_post_id' ], $variants ) );
remove_filter( 'url_to_postid' );
assert_true( $variants === $ids->lookups, 'with a url_to_postid filter hooked every variant must be looked up, got ' . wp_json_encode( $ids->lookups ) );

// --- the lean-query hook is on only for a lookup inside cached reads ---
$ids->hooked = [];
TranslationStore::with_cached_reads( static fn (): int => TranslationStore::resolve_post_id( $page_url . 'lean/' ) );
TranslationStore::resolve_post_id( $page_url . 'outside/' );
assert_true( [ true, false ] === $ids->hooked, 'the lean-query hook must be on inside cached reads only, got ' . wp_json_encode( $ids->hooked ) );
assert_true( ! has_action( 'pre_get_posts' ), 'the lean-query hook must be removed after cached reads' );

// --- a failing lookup still removes the hook and ends cached reads ---
$ids->fail_on = $page_url . 'boom/';
$thrown       = false;
try {
	TranslationStore::with_cached_reads( static fn (): int => TranslationStore::resolve_post_id( $page_url . 'boom/' ) );
} catch ( RuntimeException $error ) {
	$thrown = true;
}
$ids->fail_on = '';
assert_true( $thrown, 'precondition: the lookup failure must reach the caller' );
assert_true( ! has_action( 'pre_get_posts' ), 'the lean-query hook must be removed when a lookup throws' );
$ids->lookups = [];
TranslationStore::resolve_post_id( $page_url );
TranslationStore::resolve_post_id( $page_url );
assert_true( 2 === count( $ids->lookups ), 'cached reads must end when their callback throws, got ' . count( $ids->lookups ) . ' lookups for two reads' );

// --- a failing snapshot read still drops the snapshot ---
$rows_before = count( $queue->list_rows() );
$thrown      = false;
try {
	$queue->with_snapshot(
		static function (): void {
			throw new RuntimeException( 'read failed' );
		}
	);
} catch ( RuntimeException $error ) {
	$thrown = true;
}
$queue->enqueue( [ queue_row( 'page', 2, 'https://example.com/about/', 'it' ) ] );
assert_true( $thrown, 'precondition: the snapshot read failure must reach the caller' );
assert_true( count( $queue->list_rows() ) === $rows_before + 1, 'a snapshot must be dropped when its callback throws: a row queued afterwards must be listed' );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexQueueSnapshotTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "IndexQueueSnapshotTest: ok\n";
