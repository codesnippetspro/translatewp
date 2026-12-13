<?php

declare(strict_types=1);

// A queue row is found by one indexed name instead of a three-clause meta search over every row, a queue made by an
// earlier version is named in batches, and "is anything waiting to be pushed" stops at the first row instead of counting the queue.

use TranslateWP\Components\IndexQueue;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function rk_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function rk_reset(): IndexQueue {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ], [ 'locale' => 'it', 'active' => true ] ] ],
		]
	);
	$GLOBALS['wp_test_queue_meta_queries'] = 0;

	return new IndexQueue();
}

function rk_miss( IndexQueue $queue, int $id, string $language = 'de', string $text = 'a' ) {
	return $queue->enqueue_miss_page(
		[ 'object_type' => 'miss', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => '', 'language' => $language, 'priority' => 10 ],
		[ [ 'groupId' => 'g' . $text, 'markerPayload' => '⟪item_0001⟫Text ' . $text, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ]
	);
}

function rk_name( int $id ): string {
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( (int) $post['ID'] === $id ) {
			return (string) ( $post['post_name'] ?? '' );
		}
	}

	return '';
}

// --- New rows carry their key, and every lookup is by name: no meta search at all once the queue is named ---
$queue = rk_reset();
update_option( IndexQueue::ROW_KEYS_OPTION, IndexQueue::ROW_KEYS_DONE );
$first = (int) rk_miss( $queue, 11 );
rk_check( IndexQueue::row_key( 'miss', 11, 'de' ) === rk_name( $first ), 'a new miss row is named by its key' );
rk_check( IndexQueue::row_key( 'miss', 11, 'de' ) !== IndexQueue::row_key( 'miss', 11, 'it' ) && IndexQueue::row_key( 'miss', 11, 'de' ) !== IndexQueue::row_key( 'page', 11, 'de' ), 'the key tells language and kind apart' );
for ( $i = 12; $i < 60; $i++ ) {
	rk_miss( $queue, $i, 'it' );
}
$GLOBALS['wp_test_queue_meta_queries'] = 0;
$again = (int) rk_miss( $queue, 11, 'de', 'b' );
$none  = rk_miss( $queue, 999, 'de' );
rk_check( $again === $first, 'a second miss on the page lands in the same row' );
rk_check( false !== $none && (int) $none !== $first, 'a page with no row gets a new one' );
rk_check( 0 === $GLOBALS['wp_test_queue_meta_queries'], 'with the queue named, neither lookup runs a meta search' );

// --- A page, a read row and an extraction row are found the same way ---
$queue->enqueue( [ [ 'object_type' => 'post', 'object_id' => 5, 'url' => 'https://example.com/five/', 'page_title' => '', 'language' => 'de', 'priority' => 10 ] ] );
rk_check( 1 === $queue->enqueue( [ [ 'object_type' => 'post', 'object_id' => 6, 'url' => 'https://example.com/six/', 'page_title' => '', 'language' => 'de', 'priority' => 10 ] ] ), 'a page row is queued once' );
rk_check( 0 === $queue->enqueue( [ [ 'object_type' => 'post', 'object_id' => 5, 'url' => 'https://example.com/five/', 'page_title' => '', 'language' => 'de', 'priority' => 10 ] ] ), 'queueing the same page and language again adds no row' );

// --- A queue made by an earlier version: found by meta until named, named when touched, named in batches ---
$queue = rk_reset();
$legacy = [];
foreach ( [ 21, 22, 23 ] as $oid ) {
	$legacy[ $oid ] = wp_insert_post(
		[
			'post_type'   => 'twp_index_item',
			'post_status' => 'private',
			'post_title'  => 'miss:' . $oid . ':de',
			'post_name'   => 'miss' . $oid . 'de',
			'meta_input'  => [ '_twp_object_type' => 'miss', '_twp_object_id' => $oid, '_twp_language' => 'de', '_twp_url' => 'https://example.com/p' . $oid . '/', '_twp_stage' => 'push', '_twp_status' => 'done', '_twp_priority' => 10 ],
		]
	);
}
$orphan = wp_insert_post( [ 'post_type' => 'twp_index_item', 'post_status' => 'private', 'post_title' => 'x', 'post_name' => 'x', 'meta_input' => [] ] );
$legacy_read = wp_insert_post( [ 'post_type' => 'twp_index_item', 'post_status' => 'private', 'post_title' => 'page:24:', 'post_name' => '', 'meta_input' => [ '_twp_object_type' => 'page', '_twp_object_id' => 24, '_twp_language' => IndexQueue::READ_LANGUAGE, '_twp_stage' => IndexQueue::STAGE_READ, '_twp_status' => IndexQueue::STATUS_DONE ] ] );
rk_check( ! IndexQueue::row_keys_complete(), 'a queue with unnamed rows is not complete' );
$found = (int) rk_miss( $queue, 21, 'de', 'z' );
rk_check( $found === (int) $legacy[21], 'an unnamed row is still found, by its meta, and gets the new text' );
rk_check( IndexQueue::row_key( 'miss', 21, 'de' ) === rk_name( $found ), 'and it is named when touched' );
$GLOBALS['wp_test_queue_meta_queries'] = 0;
rk_miss( $queue, 21, 'de', 'y' );
rk_check( 0 === $GLOBALS['wp_test_queue_meta_queries'], 'the next lookup of that page is by name' );

$named = $queue->name_unnamed_rows( 5 );
rk_check( 4 === $named, 'the batch names the rows still unnamed (two legacy rows, a read row and one without meta): ' . $named );
rk_check( IndexQueue::row_key( 'page', 24, IndexQueue::READ_LANGUAGE ) === rk_name( (int) $legacy_read ), 'a read row, whose language is empty, is named by its own key: ' . rk_name( (int) $legacy_read ) );
rk_check( (int) $legacy_read === $queue->read_row_id( 'page', 24 ), 'so its page finds it after the queue is complete' );
rk_check( IndexQueue::row_key( 'miss', 22, 'de' ) === rk_name( (int) $legacy[22] ) && IndexQueue::row_key( 'miss', 23, 'de' ) === rk_name( (int) $legacy[23] ), 'each legacy row is named from its meta' );
rk_check( 0 === strpos( rk_name( (int) $orphan ), IndexQueue::ROW_KEY_PREFIX ), 'a row without its meta is named too, so it is not looked at again' );
rk_check( IndexQueue::row_keys_complete(), 'with none left the queue is complete' );
rk_check( 0 === $queue->name_unnamed_rows( 5 ), 'a complete queue is not walked again' );
rk_check( IndexQueue::ROW_KEY_PREFIX . 'unmatched-' . $orphan === rk_name( (int) $orphan ), 'a row without its meta keeps its unmatched name' );
rk_check( false === get_option( IndexQueue::ROW_KEYS_CURSOR, false ), 'and the naming position is cleared once naming is done' );
update_option( IndexQueue::ROW_KEYS_OPTION, '1' );
$queue->name_unnamed_rows( 5 );
rk_check( IndexQueue::row_keys_complete() && IndexQueue::ROW_KEY_PREFIX . 'unmatched-' . $orphan === rk_name( (int) $orphan ), 'a rename that leaves the name as it was changes no row and is not a failure: naming finishes' );

$queue = rk_reset();
for ( $row = 0; $row <= IndexQueue::NAMING_BATCH_SIZE; $row++ ) {
	wp_insert_post( [ 'post_type' => 'twp_index_item', 'post_status' => 'private', 'post_title' => 'x', 'post_name' => 'twpq-unmatched-old', 'meta_input' => [] ] );
}
$passes = [ $queue->name_unnamed_rows( 0 ), $queue->name_unnamed_rows( 0 ), $queue->name_unnamed_rows( 0 ) ];
rk_check( [ IndexQueue::NAMING_BATCH_SIZE, 1, 0 ] === $passes && IndexQueue::row_keys_complete(), 'more unmatched rows than a batch: each pass goes on where the last stopped, and naming finishes: ' . wp_json_encode( $passes ) );
$GLOBALS['wp_test_queue_meta_queries'] = 0;
rk_check( false !== rk_miss( $queue, 31, 'de' ), 'a new page is queued' );
rk_check( 0 === $GLOBALS['wp_test_queue_meta_queries'], 'and, the queue being named, a page without a row costs no meta search' );

// --- The lookup by name returns what the meta search returned, for every page and language ---
$queue   = rk_reset();
$by_meta = new ReflectionMethod( IndexQueue::class, 'find_row_by_meta' );
$by_meta->setAccessible( true );
$by_name = new ReflectionMethod( IndexQueue::class, 'find_row' );
$by_name->setAccessible( true );
update_option( IndexQueue::ROW_KEYS_OPTION, IndexQueue::ROW_KEYS_DONE );
$same = true;
foreach ( [ 'de', 'it' ] as $language ) {
	for ( $i = 100; $i < 110; $i++ ) {
		rk_miss( $queue, $i, $language );
	}
}
foreach ( [ 'de', 'it', 'en' ] as $language ) {
	foreach ( [ 100, 105, 109, 500 ] as $oid ) {
		$meta = $by_meta->invoke( $queue, 'miss', $oid, $language );
		$name = $by_name->invoke( $queue, 'miss', $oid, $language );
		$same = $same && ( $meta ? (int) $meta[0] : null ) === $name;
	}
}
rk_check( $same, 'finding a row by name gives the row the meta search gives' );

// --- Anything waiting to be pushed: stops at the first row, only target languages count ---
$queue = rk_reset();
rk_check( ! $queue->has_pending_push(), 'an empty queue has nothing to push' );
$row = (int) rk_miss( $queue, 41, 'de' );
rk_check( $queue->has_pending_push(), 'a pending push row is found' );
update_post_meta( $row, '_twp_status', 'done' );
rk_check( ! $queue->has_pending_push(), 'a finished row is not' );
update_post_meta( $row, '_twp_status', 'pending' );
update_post_meta( $row, '_twp_stage', 'extract' );
rk_check( ! $queue->has_pending_push(), 'a row waiting for extraction is not' );
update_post_meta( $row, '_twp_stage', 'push' );
update_post_meta( $row, '_twp_status', 'dead' );
rk_check( ! $queue->has_pending_push(), 'a dead row is not' );
$GLOBALS['wp_test_queue_meta_queries'] = 0;
update_post_meta( $row, '_twp_status', 'pending' );
$queue->has_pending_push();
rk_check( 1 === $GLOBALS['wp_test_queue_meta_queries'], 'the check is one bounded query, not a pass over every row' );

// --- Twenty newer rows of a removed language do not hide older work of an active one, and the overdue drain stays scheduled ---
function rk_legacy( int $oid, string $language, string $status, string $date ): int {
	return (int) wp_insert_post(
		[
			'post_type'   => 'twp_index_item',
			'post_status' => 'private',
			'post_name'   => 'legacy-' . $oid . '-' . $language,
			'post_title'  => 'legacy',
			'post_date'   => $date,
			'meta_input'  => [ '_twp_object_type' => 'miss', '_twp_object_id' => $oid, '_twp_language' => $language, '_twp_url' => 'https://example.com/p' . $oid . '/', '_twp_stage' => 'push', '_twp_status' => $status, '_twp_priority' => 10 ],
		]
	);
}
$queue = rk_reset();
for ( $i = 0; $i < 20; $i++ ) {
	rk_legacy( 1000 + $i, 'fr', 'pending', '2026-12-02 10:00:00' );
}
rk_legacy( 1, 'de', 'pending', '2026-12-01 10:00:00' );
rk_check( 1 === ( $queue->counts()['de']['pending_push'] ?? 0 ), 'the active language has one pending push row' );
rk_check( $queue->has_pending_push(), 'work of an active language behind twenty rows of a removed language is found' );
$GLOBALS['wp_test_scheduled'][ \TranslateWP\Functionality\Indexer::DRAIN_HOOK ] = time() - 120;
$behind = ( new \TranslateWP\Functionality\CronFallback( 'translatewp', TRANSLATEWP_VERSION ) )->is_behind();
rk_check( $behind && false !== wp_next_scheduled( \TranslateWP\Functionality\Indexer::DRAIN_HOOK ), 'the site is behind and its overdue drain stays scheduled' );
$queue = rk_reset();
for ( $i = 0; $i < 3; $i++ ) {
	rk_legacy( 2000 + $i, 'fr', 'pending', '2026-12-02 10:00:00' );
}
rk_check( ! $queue->has_pending_push(), 'rows of a removed language alone are no work' );

// --- A failed read of the unnamed rows is not proof that none is left ---
class RkFailingRead extends WP_Testwpdb {
	public string $last_error = '';

	public function get_col( string $query ): array {
		unset( $query );
		$this->last_error = 'Lost connection to MySQL server during query';

		return [];
	}
}
$queue  = rk_reset();
$old    = rk_legacy( 71, 'de', 'done', '2026-12-01 10:00:00' );
$saved  = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new RkFailingRead();
$named  = $queue->name_unnamed_rows( 1 );
$flag   = IndexQueue::row_keys_complete();
$GLOBALS['wpdb'] = $saved;
$after  = (int) rk_miss( $queue, 71, 'de' );
rk_check( 0 === $named && ! $flag, 'a failed read names nothing and does not mark the queue complete' );
rk_check( $old === $after, 'after the database recovers the existing row is still found, not duplicated' );
$queue->name_unnamed_rows( 5 );
$queue->name_unnamed_rows( 5 );
rk_check( IndexQueue::row_keys_complete(), 'a later clean pass completes the naming' );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexQueueRowKeyTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "IndexQueueRowKeyTest passed\n";
