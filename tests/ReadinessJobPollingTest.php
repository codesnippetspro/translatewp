<?php

declare(strict_types=1);

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Migrations;
use TranslateWP\Components\ReadinessBudget;
use TranslateWP\Components\TranslationReadiness;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
define( 'TRANSLATEWP_VERSION', '1.0.3' );

$failures = 0;
function polling_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}
function polling_reset(): array {
	wp_test_reset( [ 'site' => [ 'id' => 'site', 'token' => 'fixture-token' ] ] );
	$queue = new IndexQueue();
	return [ $queue, new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) ];
}
function polling_row( IndexQueue $queue, int $object, string $job ): int {
	$queue->enqueue( [ [ 'object_type' => 'page', 'object_id' => $object, 'language' => 'it', 'url' => 'https://example.com/page-' . $object, 'priority' => 1 ] ] );
	$rows = $queue->list_rows();
	$id = (int) end( $rows )['id'];
	update_post_meta( $id, '_twp_status', IndexQueue::STATUS_DONE );
	$queue->remember_job( $id, $job );
	return $id;
}

foreach ( [ 'done', 'failed', 'cancelled', 'expired', 'unknown', 'finished', 'completed', 'canceled', 'missing' ] as $state ) {
	[ $queue, $indexer ] = polling_reset();
	$first = polling_row( $queue, 1, 'terminal' );
	$second = polling_row( $queue, 2, 'terminal' );
	$GLOBALS['wp_test_job_states']['terminal'] = $state;
	if ( 'missing' === $state ) {
		$GLOBALS['wp_test_job_missing'] = [ 'terminal' ];
	}
	$indexer->poll_remembered_jobs( new ReadinessBudget() );
	polling_check( [] === $queue->remembered_jobs(), "$state clears every row's polling reference" );
	$expected = in_array( $state, [ 'done', 'finished', 'completed' ], true ) ? 'done' : ( 'missing' === $state ? 'unknown' : ( 'canceled' === $state ? 'cancelled' : $state ) );
	polling_check( $expected === $queue->job_outcome( $first ) && $expected === $queue->job_outcome( $second ), "$state retains the outcome for every row" );
	$known = [];
	polling_check( $expected === $indexer->job_outcome_for_row( $second, $known ), "$state stays settled without another service call" );
	polling_check( 1 === count( $GLOBALS['wp_test_job_status_requests'] ), "$state polls the shared job only once" );
	$queue->remember_job( $first, 'replacement' );
	polling_check( 'unknown' === $queue->job_outcome( $first ), 'A replacement job clears the previous completion evidence' );
}

// One status call reads a batch of jobs; a pass makes at most three calls and a later pass goes on where the last one stopped.
[ $queue, $indexer ] = polling_reset();
$count = 2 * Indexer::JOB_STATUS_BATCH + 1;
for ( $i = 1; $i <= $count; ++$i ) {
	polling_row( $queue, $i, 'job-' . $i );
}
$now = 100.0;
$clock = static function () use ( &$now ): float { return $now; };
wp_test_set_filter( 'translatewp_site_request_headers', static function ( $headers ) use ( &$now ) { $now += 1.6; return $headers; } );
$budget = new ReadinessBudget( 3.0, $clock );
$indexer->poll_remembered_jobs( $budget );
polling_check( 2 === count( $GLOBALS['wp_test_job_status_calls'] ), 'Elapsed time stops the request before a third slow call' );
$timeouts = array_column( $GLOBALS['wp_test_job_status_args'], 'timeout' );
polling_check( 3.0 === $timeouts[0] && abs( 1.4 - $timeouts[1] ) < 0.00001, 'Each HTTP timeout is bounded by the remaining shared budget' );
polling_check( 0.0 === $budget->remaining_seconds(), 'The exhausted budget cannot admit further remote work' );
polling_check( [ Indexer::JOB_STATUS_BATCH, Indexer::JOB_STATUS_BATCH ] === array_map( 'count', $GLOBALS['wp_test_job_status_calls'] ) && 'job-1' === $GLOBALS['wp_test_job_status_calls'][0][0], 'Each call reads a batch of jobs, in order' );
wp_test_set_filter( 'translatewp_site_request_headers', static fn ( $headers ) => $headers );
$indexer->poll_remembered_jobs( new ReadinessBudget() );
$later = array_slice( $GLOBALS['wp_test_job_status_calls'], 2 );
polling_check( 'job-' . ( Indexer::JOB_STATUS_BATCH + 1 ) === ( $later[0][0] ?? '' ), 'Answers that arrive after the deadline are not applied; the next pass reads those jobs again' );
polling_check( [ 'job-' . $count, 'job-1' ] === [ $later[1][0] ?? '', $later[1][1] ?? '' ] && count( $later ) <= 3, 'Open jobs cannot starve later job IDs, and a request makes at most three status calls' );
polling_check( $count === count( $queue->remembered_jobs() ), 'Open jobs keep all their references' );

// The real case: a fill job translated 1 of the page's 21 groups and handed 20 back for pace; the bulk read puts the page back in line.
[ $queue, $indexer ] = polling_reset();
$queue->enqueue( [ [ 'object_type' => 'post', 'object_id' => 1749, 'language' => 'it', 'url' => 'https://example.com/aktualitates/block-quotes/', 'priority' => 1000 ] ] );
$rows  = $queue->list_rows();
$quote = (int) end( $rows )['id'];
update_post_meta( $quote, '_twp_status', IndexQueue::STATUS_DONE );
$queue->remember_job( $quote, '580bc006-c039-4460-9945-ca5d93bc7b9f' );
$GLOBALS['wp_test_job_states']['580bc006-c039-4460-9945-ca5d93bc7b9f']   = 'done';
$GLOBALS['wp_test_job_failures']['580bc006-c039-4460-9945-ca5d93bc7b9f'] = [
	'code'              => 'background_deferred',
	'reason'            => 'pace',
	'retryAfterSeconds' => 0,
	'pages'             => [ [ 'pageUrl' => 'https://example.com/aktualitates/block-quotes', 'reason' => 'pace', 'retryAfterSeconds' => 0 ] ],
];
$known = $indexer->poll_remembered_jobs( new ReadinessBudget() );
polling_check( [ '580bc006-c039-4460-9945-ca5d93bc7b9f' => 'deferred' ] === $known, 'the handed-back job is read as deferred, got ' . wp_json_encode( $known ) );
$again = array_values( array_filter( $queue->list_rows(), static fn ( array $row ): bool => 1749 === (int) $row['object_id'] && 'it' === $row['language'] && IndexQueue::STATUS_PENDING === ( $row['status'] ?? '' ) ) );
polling_check( 1 === count( $again ), 'and the page is back in line to be translated, got ' . wp_json_encode( array_map( static fn ( array $row ): array => [ $row['status'] ?? '', $row['stage'] ?? '' ], $queue->list_rows() ) ) );

// A service without the batch read: one job per call, as before.
[ $queue, $indexer ] = polling_reset();
polling_row( $queue, 1, 'single-1' );
polling_row( $queue, 2, 'single-2' );
$GLOBALS['wp_test_job_states']['single-1'] = 'done';
$GLOBALS['wp_test_job_status_response']    = [ 'response' => [ 'code' => 404 ], 'body' => '{"error":"not found"}' ];
$known = $indexer->poll_remembered_jobs( new ReadinessBudget() );
polling_check( 'done' === ( $known['single-1'] ?? '' ) && [ 'single-2' ] === array_keys( $queue->remembered_jobs() ), 'without the batch read each call still reads one job, got ' . wp_json_encode( $known ) );

[ $queue, $indexer ] = polling_reset();
$id = polling_row( $queue, 1, 'retry' );
$GLOBALS['wp_test_job_status_response'] = [ 'response' => [ 'code' => 503 ], 'body' => '{}' ];
update_option( Migrations::JOB_CLEANUP_OPTION, [ 'retry' ] );
$indexer->poll_remembered_jobs( new ReadinessBudget() );
polling_check( 'retry' === $queue->job_id( $id ), 'A service failure keeps its polling reference' );
polling_check( [ 'retry' ] === get_option( Migrations::JOB_CLEANUP_OPTION ), 'An inconclusive cleanup retries on a later request' );
$GLOBALS['wp_test_job_status_response'] = [ 'response' => [ 'code' => 200 ], 'body' => '{}' ];
$indexer->poll_remembered_jobs( new ReadinessBudget() );
polling_check( 'retry' === $queue->job_id( $id ) && [ 'retry' ] === get_option( Migrations::JOB_CLEANUP_OPTION ), 'A malformed status response is inconclusive, not a completed cleanup' );

[ $queue, $indexer ] = polling_reset();
for ( $i = 1; $i <= 8; ++$i ) {
	polling_row( $queue, $i, 'old-' . $i );
	$GLOBALS['wp_test_job_states'][ 'old-' . $i ] = 'done';
}
update_option( Migrations::VERSION_OPTION, TRANSLATEWP_VERSION );
Migrations::maybe_run();
polling_check( 8 === count( get_option( Migrations::JOB_CLEANUP_OPTION ) ), 'The one-time cleanup records old references even on a prior release candidate' );
polling_check( [] === $GLOBALS['wp_test_job_status_requests'], 'Migration never polls the service during page rendering' );
for ( $pass = 0; $pass < 3; ++$pass ) {
	$before = count( $GLOBALS['wp_test_job_status_calls'] );
	$indexer->poll_remembered_jobs( new ReadinessBudget() );
	polling_check( count( $GLOBALS['wp_test_job_status_calls'] ) - $before <= 3, 'Cleanup shares the per-request call cap' );
}
polling_check( [] === $queue->remembered_jobs() && [] === get_option( Migrations::JOB_CLEANUP_OPTION ), 'Bounded passes empty the historical done-job list' );
polling_row( $queue, 9, 'new-open' );
Migrations::maybe_run();
polling_check( [] === get_option( Migrations::JOB_CLEANUP_OPTION ), 'Completed migration does not resnapshot later jobs' );
$indexer->poll_remembered_jobs( new ReadinessBudget() );
polling_check( [ 'new-open' ] === array_keys( $queue->remembered_jobs() ), 'Later active work survives migration and polling' );

[ $queue ] = polling_reset();
$id = polling_row( $queue, 1, 'unused' );
TranslationReadiness::record( $id, 'it', [ [ 'groupId' => 'seo:seo:title', 'cache' => [ 'hash' => str_repeat( 'a', 64 ) ], 'markerPayload' => '⟪item_0001⟫Title' ] ] );
$rows = $queue->list_rows();
TranslationReadiness::refresh( $rows, 0, static fn() => [ str_repeat( 'a', 64 ) => '⟪item_0001⟫Titolo' ] );
$result = TranslationReadiness::refresh( $rows, 0, static function () { throw new RuntimeException( 'No lookup fits the budget' ); }, new ReadinessBudget( 0 ) );
polling_check( [] === $result['rowIds'] && TranslationReadiness::is_ready( $rows[0] ), 'Budget exhaustion neither withdraws proof nor triggers self-heal' );

if ( $failures > 0 ) {
	exit( 1 );
}
echo "ReadinessJobPollingTest: all assertions passed\n";
