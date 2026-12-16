<?php

declare(strict_types=1);

// Finished visitor rows untouched for 30 days are set aside: out of the queue
// walks, still reached by the refreshes, brought back by a new visit.

use TranslateWP\Components\CacheVersions;
use TranslateWP\Components\DashboardTranslations;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationReadiness;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\Endpoints\Admin;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function iqa_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function iqa_reset(): IndexQueue {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ] ] ],
		]
	);
	return new IndexQueue();
}

/** A queue row of the given kind, status and age, made the way the queue makes it. */
function iqa_row( IndexQueue $queue, string $type, string $url, string $status = 'done', int $age_days = 40, string $language = 'de' ): int {
	$object_id = (int) hexdec( substr( hash( 'sha256', $url ), 0, 15 ) );
	$queue->enqueue( [ [ 'object_type' => $type, 'object_id' => $object_id, 'url' => $url, 'page_title' => '', 'language' => $language, 'priority' => 10 ] ] );
	foreach ( $queue->list_rows( true ) as $row ) {
		if ( $type === $row['object_type'] && $object_id === $row['object_id'] && $language === $row['language'] ) {
			update_post_meta( (int) $row['id'], '_twp_status', $status );
			update_post_meta( (int) $row['id'], '_twp_stage', IndexQueue::STAGE_PUSH );
			update_post_meta( (int) $row['id'], '_twp_updated_at', time() - $age_days * DAY_IN_SECONDS );
			update_post_meta( (int) $row['id'], '_twp_lexicon_version', CacheVersions::lexicon_version() );
			return (int) $row['id'];
		}
	}
	throw new RuntimeException( 'row not queued' );
}

function iqa_state( int $id ): string {
	return (string) get_post_field( 'post_status', $id );
}

function iqa_ids( array $rows ): array {
	$ids = array_map( static fn ( array $row ): int => (int) $row['id'], $rows );
	sort( $ids );
	return $ids;
}

/** A finished visitor row of the given age whose segments are recorded and proven, as the readiness pass leaves it. */
function iqa_ready_row( IndexQueue $queue, string $url, int $age_days, string $hash ): int {
	$id = iqa_row( $queue, 'miss', $url, 'done', $age_days );
	TranslationReadiness::record( $id, 'de', [ [ 'groupId' => 'body', 'cache' => [ 'hash' => str_repeat( $hash, 64 ) ], 'markerPayload' => '⟪item_0001⟫Hello' ] ] );
	return $id;
}

function iqa_prove( IndexQueue $queue, array $hashes ): void {
	TranslationReadiness::refresh( $queue->list_rows( true ), 0, static fn ( string $language, array $asked ): array => array_fill_keys( array_intersect( $asked, array_map( static fn ( string $hash ): string => str_repeat( $hash, 64 ), $hashes ) ), '⟪item_0001⟫Hallo' ) );
}

function iqa_overview( IndexQueue $queue ): array {
	return DashboardTranslations::summary( $queue, [ [ 'locale' => 'de', 'name' => 'German' ] ], time() );
}

const IQA_ITEMS = [ [ 'groupId' => 'body', 'markerPayload' => '⟪item_0001⟫Text' ] ];

// Archive by age: only finished visitor rows untouched for 30 days.
$queue   = iqa_reset();
$old     = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$recent  = iqa_row( $queue, 'miss', 'https://example.com/recent/', 'done', 29 );
$pending = iqa_row( $queue, 'miss', 'https://example.com/pending/', 'pending' );
$dead    = iqa_row( $queue, 'miss', 'https://example.com/dead/', 'dead' );
$page    = iqa_row( $queue, 'post', 'https://example.com/page/' );
iqa_check( 1 === $queue->archive_old_visitor_rows( 5 ), 'One finished visitor row is 30 days old' );
iqa_check( IndexQueue::POST_STATUS_ARCHIVED === iqa_state( $old ), 'The old finished visitor row is archived' );
foreach ( [ 'recent' => $recent, 'pending' => $pending, 'dead' => $dead, 'indexed page' => $page ] as $name => $id ) {
	iqa_check( 'private' === iqa_state( $id ), "The {$name} row stays live" );
}
iqa_check( 'done' === get_post_meta( $old, '_twp_status', true ) && 'https://example.com/old/' === get_post_meta( $old, '_twp_url', true ), 'Nothing of the archived row is deleted' );
iqa_check( 0 === $queue->archive_old_visitor_rows( 5 ), 'A second pass finds nothing more' );

// The pass works in batches and can be repeated until every old row is set aside.
$queue = iqa_reset();
for ( $n = 0; $n < 450; $n++ ) {
	iqa_row( $queue, 'miss', 'https://example.com/old-' . $n . '/' );
}
$first = $queue->archive_old_visitor_rows( 0 );
iqa_check( $first > 0 && $first < 450, "A pass out of time stops after a batch, archived {$first}" );
$total = $first;
for ( $pass = 0; $pass < 5 && $total < 450; $pass++ ) {
	$total += $queue->archive_old_visitor_rows( 0 );
}
iqa_check( 450 === $total, "Repeated passes reach every old row, archived {$total}" );

// The queue walks skip archived rows; the explicit reads still have them.
$queue    = iqa_reset();
$old      = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$recent   = iqa_row( $queue, 'miss', 'https://example.com/recent/', 'done', 2 );
CacheVersions::bump_lexicon_version();
$queue->archive_old_visitor_rows( 5 );
iqa_check( [ $recent ] === iqa_ids( $queue->list_rows() ), 'The row list skips the archived row' );
iqa_check( [ $old, $recent ] === iqa_ids( $queue->list_rows( true ) ), 'The row list can include the archived row' );
iqa_check( 1 === count( $queue->completed_rows() ), 'Completed rows skip the archived row' );
iqa_check( 2 === count( $queue->completed_rows( true ) ), 'Completed rows can include the archived row' );
iqa_check( 1 === count( $queue->stale_rows( IndexQueue::STALE_GROUP_LEXICON ) ), 'Stale rows skip the archived row' );
iqa_check( 2 === count( $queue->stale_rows( IndexQueue::STALE_GROUP_LEXICON, true ) ), 'Stale rows can include the archived row' );
iqa_check( 1 === ( $queue->counts()['de']['total'] ?? 0 ), 'The counts skip the archived row: ' . wp_json_encode( $queue->counts() ) );

// A new visitor miss brings the archived row back as the same row.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$queue->archive_old_visitor_rows( 5 );
$object_id = (int) hexdec( substr( hash( 'sha256', 'https://example.com/old/' ), 0, 15 ) );
$back      = $queue->enqueue_miss_page( [ 'object_type' => 'miss', 'object_id' => $object_id, 'url' => 'https://example.com/old/', 'page_title' => '', 'language' => 'de', 'priority' => 10 ], IQA_ITEMS );
iqa_check( $old === $back, 'The miss lands on the archived row, not a new one' );
iqa_check( 'private' === iqa_state( $old ), 'The archived row is live again' );
iqa_check( 'pending' === get_post_meta( $old, '_twp_status', true ) && IndexQueue::STAGE_PUSH === get_post_meta( $old, '_twp_stage', true ), 'The revived row is waiting to be pushed' );
iqa_check( [ $old ] === iqa_ids( $queue->list_rows() ) && 1 === count( $queue->list_rows( true ) ), 'The revived row is listed once' );

// Retranslate everything reaches an archived visitor page.
$queue   = iqa_reset();
$old     = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$queue->archive_old_visitor_rows( 5 );
$result  = ( new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) )->retranslate_everything();
iqa_check( 1 === $result['requeued'], 'Retranslate everything requeues the archived page: ' . wp_json_encode( $result ) );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'The requeued archived row is live and waiting' );

// The Lexicon refresh reaches an archived visitor page.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$queue->archive_old_visitor_rows( 5 );
CacheVersions::bump_lexicon_version();
iqa_check( 1 === KeepWarm::retranslate_stale( IndexQueue::STALE_GROUP_LEXICON ), 'The Lexicon refresh requeues the archived page' );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'The refreshed archived row is live and waiting' );

// The retranslation estimate counts an archived visitor page.
$queue = iqa_reset();
iqa_row( $queue, 'miss', 'https://example.com/old/' );
iqa_row( $queue, 'miss', 'https://example.com/recent/', 'done', 2 );
$queue->archive_old_visitor_rows( 5 );
$estimate = ( new Admin( 'translatewp', TRANSLATEWP_VERSION ) )->retranslation_estimate( new WP_REST_Request( 'GET', '/translatewp/v1/admin/retranslation-estimate', [], [], '' ) );
iqa_check( 2 === $estimate['pages'], 'The estimate counts the archived page too: ' . wp_json_encode( $estimate ) );

// Language removal and the unindexable-row cleanup also remove archived rows.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$admin = iqa_row( $queue, 'miss', 'https://example.com/wp-admin/options.php', 'done', 40, 'fr' );
$queue->archive_old_visitor_rows( 5 );
iqa_check( 1 === $queue->delete_language_rows( 'de' ), 'Removing a language deletes its archived rows' );
iqa_check( 1 === $queue->delete_unindexable_rows(), 'The cleanup deletes an archived row with an unindexable address' );
iqa_check( [] === $queue->list_rows( true ), 'No row is left' );

// The scheduled pass of the queue upkeep archives old visitor rows.
$queue   = iqa_reset();
$old     = iqa_row( $queue, 'miss', 'https://example.com/old/' );
$indexer = new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue );
( new ReadinessReconcile( 'translatewp', TRANSLATEWP_VERSION, $indexer, static fn ( string $language, array $hashes ): array => [], static fn (): int => time(), false ) )->run();
iqa_check( IndexQueue::POST_STATUS_ARCHIVED === iqa_state( $old ), 'The scheduled pass archives the old visitor row' );

// A visit that lands after the archive pass chose a row but before it moved it keeps the row live.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/busy/' );
$url   = 'https://example.com/busy/';
$GLOBALS['wp_test_before_post_status_update'] = static function () use ( $queue, $url ): void {
	$queue->enqueue_miss_page( [ 'object_type' => 'miss', 'object_id' => (int) hexdec( substr( hash( 'sha256', $url ), 0, 15 ) ), 'url' => $url, 'page_title' => '', 'language' => 'de', 'priority' => 10 ], IQA_ITEMS );
};
iqa_check( 0 === $queue->archive_old_visitor_rows( 5 ), 'A row a visit made pending is not archived' );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'The visited row stays live and pending' );
iqa_check( [ $old ] === iqa_ids( $queue->list_rows() ), 'The visited row is still in the queue walks' );

// A visit that overlaps the other way round: the row is archived while the visit is being written.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/busy/' );
$GLOBALS['wp_test_before_update_post'] = static function () use ( $queue ): void {
	$queue->archive_old_visitor_rows( 5 );
};
$queue->enqueue_miss_page( [ 'object_type' => 'miss', 'object_id' => (int) hexdec( substr( hash( 'sha256', 'https://example.com/busy/' ), 0, 15 ) ), 'url' => 'https://example.com/busy/', 'page_title' => '', 'language' => 'de', 'priority' => 10 ], IQA_ITEMS );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'A visit written while the pass archived the row leaves it live and pending: ' . iqa_state( $old ) );
iqa_check( [ $old ] === iqa_ids( $queue->list_rows() ), 'That row is in the queue walks' );

// The same overlap while a refresh puts the row back to work: Retranslate everything, the Lexicon refresh and a rewarm all end live and pending.
$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/refresh/' );
$GLOBALS['wp_test_before_post_meta'] = static function ( int $post_id, string $key ) use ( $queue, $old ): void {
	if ( $post_id === $old && '_twp_retranslate' === $key ) {
		$queue->archive_old_visitor_rows( 5 );
	}
};
$result = ( new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) )->retranslate_everything();
iqa_check( 1 === $result['requeued'], 'Retranslate everything requeued the row' );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'A row archived while Retranslate everything wrote it ends live and pending: ' . iqa_state( $old ) );
iqa_check( [ $old ] === iqa_ids( $queue->list_rows() ), 'The refreshed row is in the queue walks' );

$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/refresh/' );
$row   = [ 'object_type' => 'miss', 'object_id' => (int) hexdec( substr( hash( 'sha256', 'https://example.com/refresh/' ), 0, 15 ) ), 'url' => 'https://example.com/refresh/', 'page_title' => '', 'language' => 'de', 'priority' => 0 ];
$GLOBALS['wp_test_before_post_meta'] = static function ( int $post_id, string $key ) use ( $queue, $old ): void {
	if ( $post_id === $old && '_twp_retranslate' === $key ) {
		$queue->archive_old_visitor_rows( 5 );
	}
};
$queue->enqueue_retranslate( [ $row ] );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'A row archived while a retranslation wrote it ends live and pending: ' . iqa_state( $old ) );

$queue = iqa_reset();
$old   = iqa_row( $queue, 'miss', 'https://example.com/refresh/' );
$GLOBALS['wp_test_before_post_meta'] = static function ( int $post_id, string $key ) use ( $queue, $old ): void {
	if ( $post_id === $old && '_twp_stage' === $key ) {
		$queue->archive_old_visitor_rows( 5 );
	}
};
$queue->enqueue_rewarm( [ $row ] );
iqa_check( 'private' === iqa_state( $old ) && 'pending' === get_post_meta( $old, '_twp_status', true ), 'A row archived while a rewarm wrote it ends live and pending: ' . iqa_state( $old ) );
unset( $GLOBALS['wp_test_before_post_meta'] );

// The Overview keeps counting translated visitor pages that were set aside.
$queue  = iqa_reset();
$old_a  = iqa_ready_row( $queue, 'https://example.com/old-a/', 40, 'a' );
$recent = iqa_ready_row( $queue, 'https://example.com/recent/', 2, 'b' );
$cold   = iqa_ready_row( $queue, 'https://example.com/cold/', 41, 'c' );
iqa_row( $queue, 'miss', 'https://example.com/bare/', 'done', 42 );
iqa_prove( $queue, [ 'a', 'b' ] );
$before = iqa_overview( $queue );
iqa_check( 2 === ( $before['languageUsage'][0]['translations'] ?? 0 ), 'Precondition: two ready pages before archiving: ' . wp_json_encode( $before['languageUsage'] ) );
iqa_check( 3 === $queue->archive_old_visitor_rows( 5 ), 'Three old rows are archived' );
$after = iqa_overview( $queue );
iqa_check( $before === $after, 'The Overview is the same after archiving: ' . wp_json_encode( [ $before, $after ] ) );
iqa_check( 2 === count( $after['recentContent'] ), 'The recent list still has both pages' );

// The Overview uses one rule for live and archived pages: a page counts while its translation is proven.
$queue = iqa_reset();
iqa_ready_row( $queue, 'https://example.com/cold/', 41, 'c' );
iqa_row( $queue, 'miss', 'https://example.com/bare/', 'done', 42 );
$queue->archive_old_visitor_rows( 5 );
iqa_check( [] === iqa_overview( $queue )['languageUsage'], 'Unproven and bare archived pages are not translations' );

$queue  = iqa_reset();
$marked = iqa_ready_row( $queue, 'https://example.com/old-a/', 40, 'a' );
iqa_prove( $queue, [ 'a' ] );
$queue->mark_translated( [ $marked ] );
$queue->archive_old_visitor_rows( 5 );
iqa_check( 1 === ( iqa_overview( $queue )['languageUsage'][0]['translations'] ?? 0 ), 'A proven archived page counts' );
TranslationStore::bump_cache_generation( [ 'de' ] );
iqa_check( [] === iqa_overview( $queue )['languageUsage'], 'A settings change withdraws archived pages like live ones' );

// Proofs that expire, with the translated mark kept, withdraw a page whether or not it was archived.
foreach ( [ false, true ] as $archive ) {
	$queue = iqa_reset();
	$id    = iqa_ready_row( $queue, 'https://example.com/proven/', 40, 'a' );
	iqa_prove( $queue, [ 'a' ] );
	$queue->mark_translated( [ $id ] );
	foreach ( array_keys( $GLOBALS['wp_test_transients'] ) as $key ) {
		if ( 0 === strpos( $key, 'twp_ready_' ) ) {
			delete_transient( $key );
		}
	}
	$before = iqa_overview( $queue );
	if ( $archive ) {
		$queue->archive_old_visitor_rows( 5 );
	}
	iqa_check( [] === iqa_overview( $queue )['languageUsage'], 'An unproven page does not count' . ( $archive ? ' once archived' : ' while live' ) );
}
$queue = iqa_reset();
$id    = iqa_ready_row( $queue, 'https://example.com/proven/', 40, 'a' );
iqa_prove( $queue, [ 'a' ] );
$queue->mark_translated( [ $id ] );
$live = iqa_overview( $queue );
$queue->archive_old_visitor_rows( 5 );
iqa_check( $live === iqa_overview( $queue ), 'Archiving changes nothing about the Overview' );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexQueueArchiveTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "IndexQueueArchiveTest passed\n";
