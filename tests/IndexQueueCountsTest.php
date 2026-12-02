<?php

declare(strict_types=1);

// The queue's counts come from one grouped query instead of loading every row, and are the numbers the row walk gives,
// set-aside rows left out. Claiming rows reads their meta once.

use TranslateWP\Components\IndexQueue;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function qc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function qc_row( string $language, string $status, string $stage, array $extra = [], string $post_status = 'private' ): int {
	static $n = 0;
	++$n;

	return (int) wp_insert_post(
		[
			'post_type'   => 'twp_index_item',
			'post_status' => $post_status,
			'post_title'  => 'post:' . $n . ':' . $language,
			'meta_input'  => array_merge(
				[ '_twp_object_type' => 'post', '_twp_object_id' => $n, '_twp_url' => 'https://example.com/p' . $n . '/', '_twp_language' => $language, '_twp_status' => $status, '_twp_stage' => $stage, '_twp_priority' => 10 ],
				$extra
			),
		]
	);
}

wp_test_reset(
	[
		'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
		'languages' => [ 'list' => [ [ 'locale' => 'en', 'default' => true, 'active' => true ], [ 'locale' => 'de', 'active' => true ], [ 'locale' => 'it', 'active' => true ] ] ],
	]
);

// A mixed queue: every status and stage, translated and not, confirming, retranslating, repairing, forced, set-aside rows, a read row, a language the site does not translate, a row with no meta of the kind.
qc_row( 'de', 'done', 'push', [ '_twp_translated_at' => 100 ] );
qc_row( 'de', 'done', 'push', [ '_twp_translated_at' => 100 ] );
qc_row( 'de', 'done', 'push' );
qc_row( 'de', 'done', 'push', [ '_twp_retranslating' => 1 ] );
qc_row( 'de', 'dead', 'push' );
qc_row( 'de', 'pending', 'push' );
qc_row( 'de', 'pending', 'extract' );
qc_row( 'de', 'claimed', 'push', [ '_twp_cold_retries' => 2 ] );
qc_row( 'de', 'pending', 'push', [ '_twp_retranslate' => 1 ] );
qc_row( 'de', 'pending', 'push', [ '_twp_cold_retries' => 1, '_twp_retranslate' => 1 ] );
qc_row( 'it', 'done', 'push', [ '_twp_translated_at' => 5 ] );
qc_row( 'it', 'pending', 'extract', [ '_twp_cold_retries' => '0', '_twp_translated_at' => '' ] );
qc_row( 'it', 'dead', 'push' );
qc_row( 'de', 'done', 'push', [ '_twp_translated_at' => 100 ], 'twp_archived' );
qc_row( 'it', 'pending', 'push', [], 'twp_archived' );
qc_row( '', 'done', 'read', [ '_twp_translated_at' => 100 ] );
qc_row( 'xx', 'pending', 'push' );
qc_row( 'de', '', '' );

$expected = [
	'de' => [ 'total' => 11, 'done' => 4, 'dead' => 1, 'pending_extract' => 1, 'pending_push' => 5, 'translated' => 2, 'confirming' => 1, 'repairing' => 2, 'retranslating' => 2 ],
	'it' => [ 'total' => 3, 'done' => 1, 'dead' => 1, 'pending_extract' => 1, 'pending_push' => 0, 'translated' => 1, 'confirming' => 0, 'repairing' => 0, 'retranslating' => 0 ],
];

$queue                                  = new IndexQueue();
$GLOBALS['wp_test_queue_count_queries'] = 0;
$GLOBALS['wp_test_meta_reads']          = [];
$grouped                                = $queue->counts();
$rows_read                              = count( $GLOBALS['wp_test_meta_reads'] );
$walked                                 = $queue->with_snapshot( static fn (): array => $queue->counts() );

qc_check( $expected === $grouped, 'the grouped counts are the expected numbers: ' . wp_json_encode( $grouped ) );
qc_check( $walked === $grouped, 'the counts of the row walk and the grouped counts are the same numbers: ' . wp_json_encode( $walked ) );
qc_check( 1 === $GLOBALS['wp_test_queue_count_queries'], 'the grouped count is one query' );
qc_check( 0 === $rows_read, 'and loads no row' );
qc_check( ! isset( $grouped['xx'] ), 'a language the site does not translate and the read rows are left out' );

// A database that cannot answer: the rows are walked and the numbers are the same.
$GLOBALS['wpdb']->last_error = 'forced';
qc_check( $expected === ( new IndexQueue() )->counts(), 'when the grouped query fails the row walk gives the same counts' );
$GLOBALS['wpdb']->last_error = '';

// --- Claiming reads the rows' meta once ---
$ids = [];
foreach ( [ 'de', 'it', 'de' ] as $language ) {
	$ids[] = qc_row( $language, 'pending', 'push' );
}
$GLOBALS['wp_test_meta_cache_primed'] = [];
$claimed                              = $queue->claim_rows( $ids );
qc_check( 3 === count( $claimed ) && $ids === array_column( $claimed, 'id' ), 'the three rows are claimed in order' );
qc_check( [ [ 'post', $ids ] ] === $GLOBALS['wp_test_meta_cache_primed'], 'their meta is read in one go before the first row is claimed' );
$GLOBALS['wp_test_meta_cache_primed'] = [];
$batch                                = $queue->claim_batch( 'push', 5 );
$batch_ids = array_column( $batch, 'id' );
qc_check( count( $batch ) > 0 && in_array( [ 'post', $batch_ids ], $GLOBALS['wp_test_meta_cache_primed'], true ), 'a claimed batch reads its rows meta once' );
qc_check( 2 >= count( $GLOBALS['wp_test_meta_cache_primed'] ), 'and the claimed rows checked for staleness are read once, not one by one' );

if ( $failures > 0 ) {
	fwrite( STDERR, "IndexQueueCountsTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "IndexQueueCountsTest passed\n";
