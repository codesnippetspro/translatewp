<?php

declare(strict_types=1);

// When the service will not take background work now (the site's budget or the day's capacity is spent), its answer is a
// deferral, not a failure: the rows it was asked about stay pending, nothing is marked done for them, no attempt or repair
// counter is spent, the engine finds nothing due, and the rows go when the hold is over. Work somebody asked for goes on.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslationProxyStorage;
use TranslateWP\Functionality\Indexer;

define( 'TRANSLATEWP_ENGINE_TRACE', true );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

define( 'TRANSLATEWP_DEMAND_READS', true );

$failures = 0;

function bd_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function bd_site(): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	EngineLock::$clock               = static fn(): int => time();
	$queue                           = new IndexQueue();
	DemandReads::$queue              = $queue;
	$GLOBALS['wp_test_remote_posts'] = [];

	return $queue;
}

function bd_row( int $id, string $purpose = 'background_refresh' ): array {
	return [ 'object_type' => 'post', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'Page ' . $id, 'language' => 'fr', 'priority' => 100, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Distinct public text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ];
}

function bd_rows( IndexQueue $queue, int $count, string $purpose = 'background_refresh', int $first = 1 ): array {
	$ids = [];
	for ( $i = $first; $i < $first + $count; $i++ ) {
		$ids[] = (int) $queue->enqueue_push( bd_row( $i, $purpose ) );
	}

	return $ids;
}

function bd_counts( IndexQueue $queue ): array {
	$totals = [];
	foreach ( $queue->counts() as $row ) {
		foreach ( $row as $key => $value ) {
			$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + (int) $value;
		}
	}

	return $totals;
}

function bd_paths( string $contains ): int {
	return count( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => false !== strpos( $r['path'], $contains ) ) );
}

function bd_deferral( int $seconds = 54000 ): array {
	return [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'The background translation budget of this site is spent for today.', 'code' => 'background_deferred', 'cause' => 'site_budget', 'retryAfterSeconds' => $seconds, 'notBefore' => gmdate( 'c', time() + $seconds ) ] ) ];
}

function bd_attempts( array $ids ): int {
	return array_sum( array_map( static fn( int $id ): int => (int) get_post_meta( $id, '_twp_attempts', true ), $ids ) );
}

// --- The service refuses the job: every background row waits, none is done, nothing is charged ---
$queue = bd_site();
$ids   = bd_rows( $queue, 25 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_deferral() ];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$counts = bd_counts( $queue );
bd_check( 1 === bd_paths( '/v1/translation/jobs' ) && 0 === bd_paths( '/batches' ), 'one job request is made, and no batch follows the refusal' );
bd_check( 10 === $result['deferred'] && 0 === $result['processed'] && 0 === $result['failed'], 'the ten rows it asked about are handed back: ' . wp_json_encode( $result ) );
bd_check( 0 === $counts['done'] && 0 === $counts['dead'], 'no row is marked done or dead, got ' . wp_json_encode( $counts ) );
bd_check( 0 === $counts['pending_push'] && 25 === $counts['waiting_push'], 'all 25 background rows wait, not only the ten asked about, got ' . wp_json_encode( $counts ) );
bd_check( 0 === bd_attempts( $ids ), 'no attempt is charged to any row' );
bd_check( $queue->background_held() && $queue->background_hold_until() > time() + 50000, 'the hold lasts as long as the service said' );
$GLOBALS['wp_test_remote_posts'] = [];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( [] === $GLOBALS['wp_test_remote_posts'], 'while the hold lasts a drain makes no request at all' );

// --- The engine finds nothing due and says so ---
$step = EngineStep::run();
bd_check( 'more' === $step['state'] && 0 === $step['pending']['push'] && 'idle' === ( $step['trace']['phase'] ?? '' ) && $queue->background_hold_until() === ( $step['nextDue'] ?? 0 ), 'the step has nothing due now and names the end of the hold as the time the held work is due, got ' . wp_json_encode( $step ) );
bd_check( [] === $GLOBALS['wp_test_remote_posts'], 'and sends nothing' );

// --- New background rows made during the hold wait too; work somebody asked for goes on ---
$late    = bd_rows( $queue, 3, 'background_refresh', 100 );
$visitor = (int) $queue->enqueue_push( bd_row( 200, '' ) );
$GLOBALS['wp_test_remote_posts'] = [];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$jobs   = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
bd_check( 1 === $result['processed'] && 0 === $result['deferred'] && 1 === count( $jobs ) && ! isset( $jobs[0]['body']['purpose'] ), 'an ordinary row is pushed during the hold, as ordinary work: ' . wp_json_encode( $result ) );
bd_check( 'done' === get_post_meta( $visitor, '_twp_status', true ), 'and is done' );
$counts = bd_counts( $queue );
bd_check( 28 === $counts['waiting_push'] && 0 === $counts['pending_push'], 'the three late background rows wait with the others, got ' . wp_json_encode( $counts ) );

// --- Next day: the hold is over and the rows go ---
update_option( IndexQueue::HOLD_OPTION, time() - 5, false );
$GLOBALS['wp_test_remote_posts'] = [];
bd_check( ! $queue->background_held() && 28 === bd_counts( $queue )['pending_push'], 'when the hold is over the rows count as due again' );
$pushed = 0;
for ( $tick = 0; $tick < 4 && $pushed < 28; $tick++ ) {
	$pushed += (int) ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 )['processed'];
}
$counts = bd_counts( $queue );
bd_check( 28 === $pushed && 29 === $counts['done'] && 0 === $counts['waiting_push'] && 0 === $counts['pending_push'], 'all 28 background rows are pushed, with the ordinary one all 29 are done, got ' . wp_json_encode( [ $pushed, $counts ] ) );
bd_check( ! $queue->background_held() && 0 === $queue->background_hold_until(), 'the hold is over' );
bd_check( 0 === bd_attempts( $ids ), 'still no attempt was charged' );
$jobs = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
bd_check( count( $jobs ) > 0 && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'and they go as background work' );

// --- Through the engine step: the step that meets the refusal changed rows (Law 1), the next finds nothing due ---
$queue = bd_site();
bd_rows( $queue, 25 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_deferral() ];
$first = EngineStep::run();
bd_check( 'push' === ( $first['trace']['phase'] ?? '' ) && 10 === ( $first['trace']['rows'] ?? 0 ), 'the step that met the refusal counts the ten rows it handed back as changed, got ' . wp_json_encode( $first ) );
$second = EngineStep::run();
bd_check( 'more' === $second['state'] && 'idle' === ( $second['trace']['phase'] ?? '' ) && 0 === $second['pending']['push'] && $queue->background_hold_until() === ( $second['nextDue'] ?? 0 ), 'the next step finds nothing due now and says when the held work is, got ' . wp_json_encode( $second ) );

// --- The refusal comes at the batch, after the job was opened: the job is closed and the rows wait ---
$queue = bd_site();
$ids   = bd_rows( $queue, 12 );
$GLOBALS['wp_test_translation_batch_responses'] = [ bd_deferral( 3600 ) ];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 1 === bd_paths( '/cancel' ), 'the job opened for the refused batch is cancelled' );
$counts = bd_counts( $queue );
bd_check( 0 === $counts['done'] && 12 === $counts['waiting_push'] && 0 === bd_attempts( $ids ), 'its rows wait, none done, none charged, got ' . wp_json_encode( $counts ) );
bd_check( $result['deferred'] > 0 && 0 === $result['processed'], 'the drain reports them as deferred' );
bd_check( $queue->background_hold_until() > time() + 3000 && $queue->background_hold_until() <= time() + 3700, 'and holds for the hour it was told' );

// --- Refused fill work waits as fill work, behind the same hold ---
$queue = bd_site();
\TranslateWP\Components\FillCursor::observe( [ 'noindex' => [ 'perPost' => true, 'blogPublic' => false ], 'finishedCountsFailed' => true ] );
$ids   = bd_rows( $queue, 2, Indexer::FILL_PURPOSE );
$GLOBALS['wp_test_translation_batch_responses'] = [ bd_deferral( 3600 ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$purposes = array_unique( array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_twp_purpose', true ), $ids ) );
bd_check( [ Indexer::FILL_PURPOSE ] === array_values( $purposes ), 'deferred fill rows keep their purpose, got ' . wp_json_encode( $purposes ) );
bd_check( $queue->background_hold_until() > time() + 3000, 'and wait under the background hold' );

// --- A refusal that asks for a few seconds is held for at least a minute; one that asks for a week for a day and an hour ---
$queue = bd_site();
bd_rows( $queue, 1 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_deferral( 5 ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( $queue->background_hold_until() >= time() + 55 && $queue->background_hold_until() <= time() + 70, 'a short ask is held for a minute' );
$queue = bd_site();
bd_rows( $queue, 1 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_deferral( 7 * 86400 ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( $queue->background_hold_until() <= time() + 90005, 'a long ask is held for no more than a day and an hour' );

// --- Any other 429 is still the failure it was ---
$queue = bd_site();
$ids   = bd_rows( $queue, 2 );
$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'Too many requests', 'code' => 'rate_limited', 'retryAfterSeconds' => 30 ] ) ] ];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 0 === $result['deferred'] && $result['failed'] > 0 && ! $queue->background_held(), 'an ordinary rate limit still fails the rows it met and holds nothing: ' . wp_json_encode( $result ) );

// --- The service hands back groups after the job started: the pages go back in line, not translated, no repair counter spent ---
$queue = bd_site();
$read  = [];
foreach ( [ 31, 32, 33 ] as $page ) {
	$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => $page, 'url' => 'https://example.com/p' . $page . '/', 'page_title' => 'Page ' . $page, 'priority' => 1 ] ] );
	$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
	$queue->append_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'r' . $page, 'markerPayload' => '⟪item_0001⟫Public text of page ' . $page, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
}
$indexer = new Indexer( '', '', $queue, null, false );
foreach ( [ 31, 32, 33 ] as $page ) {
	$indexer->fan_out_page( 'post', $page, Indexer::BACKGROUND_PURPOSE );
}
$GLOBALS['wp_test_remote_posts'] = [];
$result = $indexer->drain_tick( 8.0 );
$counts = bd_counts( $queue );
bd_check( 3 === $result['processed'] && 3 === $counts['done'], 'the three pages are pushed and done: ' . wp_json_encode( $counts ) );
$job = '00000000-0000-4000-8000-000000000099';
$GLOBALS['wp_test_job_states'][ $job ]   = 'done';
$GLOBALS['wp_test_job_failures'][ $job ] = [ 'code' => 'background_deferred', 'retryAfterSeconds' => 40000 ];
$known = $indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
bd_check( 'deferred' === ( $known[ $job ] ?? '' ), 'the status poll reads the hand-back as deferred, got ' . wp_json_encode( $known ) );
$counts = bd_counts( $queue );
bd_check( 0 === $counts['done'] && 3 === $counts['waiting_push'] && 0 === $counts['translated'], 'the three pages are pending again and wait, not done, not translated: ' . wp_json_encode( $counts ) );
$rows = $queue->list_rows();
bd_check( 0 === array_sum( array_map( static fn( array $r ): int => (int) get_post_meta( (int) $r['id'], '_twp_cold_retries', true ), $rows ) ), 'no repair counter is spent' );
bd_check( 0 === array_sum( array_map( static fn( array $r ): int => (int) get_post_meta( (int) $r['id'], '_twp_attempts', true ), $rows ) ), 'no attempt is charged' );
bd_check( $queue->background_hold_until() > time() + 39000, 'and the hold is the time the service named' );
bd_check( 'push' === $rows[0]['stage'], 'the admin list still shows them in the push stage' );
$cold = array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => IndexQueue::STATUS_DONE === $r['status'] ) );
bd_check( [] === $cold, 'nothing reads as done, so nothing reads as cold to the repair pass' );

// --- A fill job the service hands back puts its pages back as fill work ---
$queue = bd_site();
\TranslateWP\Components\FillCursor::observe( [ 'noindex' => [ 'perPost' => true, 'blogPublic' => false ], 'finishedCountsFailed' => true ] );
$ids = bd_rows( $queue, 2, Indexer::FILL_PURPOSE, 41 );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->drain_tick( 8.0 );
$job = '00000000-0000-4000-8000-000000000099';
$GLOBALS['wp_test_job_states'][ $job ]   = 'done';
$GLOBALS['wp_test_job_failures'][ $job ] = [ 'code' => 'background_deferred', 'retryAfterSeconds' => 3600 ];
$indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
$requeued = array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => IndexQueue::STATUS_PENDING === $r['status'] ) );
$purposes = array_values( array_unique( array_map( static fn( array $r ): string => (string) get_post_meta( (int) $r['id'], '_twp_purpose', true ), $requeued ) ) );
bd_check( 2 === count( $requeued ) && [ Indexer::FILL_PURPOSE ] === $purposes, 'the handed-back fill pages wait again as fill work, got ' . wp_json_encode( [ count( $requeued ), $purposes ] ) );

// --- A page the site has no saved reading of (a rewarm that read the page into its own row) is read again, not left done ---
$queue = bd_site();
$id    = (int) $queue->enqueue_push( bd_row( 7, '' ) );
$queue->claim_rows( [ $id ] );
$queue->complete( $id );
( new \TranslateWP\Functionality\KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
$queue->append_extraction( (int) $claimed[0]['id'], json_decode( bd_row( 7 )['payload'], true ), true );
bd_check( 'background_refresh' === get_post_meta( $id, '_twp_purpose', true ) && null === $queue->finished_read_row( 'post', 7 ), 'the refill carries the background purpose and has no saved reading' );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->drain_tick( 8.0 );
bd_check( 'done' === get_post_meta( $id, '_twp_status', true ), 'the refill is pushed and done' );
$job = '00000000-0000-4000-8000-000000000099';
$GLOBALS['wp_test_job_states'][ $job ]   = 'done';
$GLOBALS['wp_test_job_failures'][ $job ] = [ 'code' => 'background_deferred', 'retryAfterSeconds' => 3600 ];
$indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
bd_check( 'pending' === get_post_meta( $id, '_twp_status', true ) && IndexQueue::STAGE_EXTRACT === get_post_meta( $id, '_twp_stage', true ), 'the handed-back page is waiting to be read again, not done: ' . wp_json_encode( bd_counts( $queue ) ) );
bd_check( 'background_refresh' === get_post_meta( $id, '_twp_purpose', true ), 'as background work' );
bd_check( 0 === (int) get_post_meta( $id, '_twp_cold_retries', true ) && 0 === (int) get_post_meta( $id, '_twp_dead_retries', true ) && 0 === bd_attempts( [ $id ] ), 'no repair counter or attempt is spent' );
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
bd_check( 1 === count( $claimed ), 'reading the page again is not held back' );
$queue->append_extraction( (int) $claimed[0]['id'], json_decode( bd_row( 7 )['payload'], true ), true );
$GLOBALS['wp_test_remote_posts'] = [];
bd_check( 0 === $indexer->drain_tick( 8.0 )['processed'] && [] === $GLOBALS['wp_test_remote_posts'], 'its translation waits for the hold' );
update_option( IndexQueue::HOLD_OPTION, time() - 5, false );
bd_check( 1 === $indexer->drain_tick( 8.0 )['processed'] && 'done' === get_post_meta( $id, '_twp_status', true ), 'and goes when the hold is over' );

// --- Visitor work that takes over a held background row is not held with it, on the cron path or the inline one ---
$queue = bd_site();
$row   = bd_row( 22, '' );
$row['object_type'] = 'miss';
$id    = (int) $queue->enqueue_push( $row );
for ( $i = 0; $i < IndexQueue::MAX_ATTEMPTS; $i++ ) {
	// Each failure is followed by a wait; the wait is over before the next attempt.
	delete_post_meta( $id, '_twp_held_until' );
	$queue->claim_rows( [ $id ] );
	$queue->fail( $id, 'job_create_failed' );
}
( new Indexer( '', '', $queue, null, false ) )->retry_dead_automatically( 3, 0, time() + 3600 );
bd_check( 'background_refresh' === get_post_meta( $id, '_twp_purpose', true ), 'the dead visitor row is revived as background work' );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_deferral( 3600 ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$GLOBALS['wp_test_remote_posts'] = [];
bd_check( [] === $queue->claim_rows( [ $id ] ), 'a held background row is not taken by an inline drain' );
$visitor = $row;
unset( $visitor['purpose'] );
$queue->enqueue_miss_page( $visitor, json_decode( $row['payload'], true ) );
bd_check( '' === get_post_meta( $id, '_twp_purpose', true ), 'the visitor makes it ordinary work' );
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 1 === $result['processed'] && 'done' === get_post_meta( $id, '_twp_status', true ), 'and the cron drain pushes it during the hold: ' . wp_json_encode( $result ) );
$queue = bd_site();
$row   = bd_row( 23 );
$row['object_type'] = 'miss';
$id    = (int) $queue->enqueue_push( $row );
$queue->hold_background( time() + 3600 );
bd_check( [] === $queue->claim_rows( [ $id ] ), 'a held background row is not taken inline' );
$visitor = $row;
unset( $visitor['purpose'] );
$queue->enqueue_miss_page( $visitor, json_decode( $row['payload'], true ) );
$claimed = $queue->claim_rows( [ $id ] );
bd_check( 1 === count( $claimed ), 'the inline drain takes the row a visitor made ordinary during the hold' );

// --- A hold that ends, or is interrupted in the middle of ending, strands no row: the rows were never moved ---
$queue = bd_site();
$ids   = bd_rows( $queue, 3 );
$queue->hold_background( time() + 3600 );
update_option( IndexQueue::HOLD_OPTION, time() - 1, false );
$GLOBALS['wp_test_before_post_meta'] = static function ( int $id, string $key, $value ) {
	if ( '_twp_stage' === $key ) {
		throw new RuntimeException( 'a worker interrupted while the hold ended' );
	}
};
$interrupted = false;
try {
	( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
} catch ( RuntimeException $e ) {
	$interrupted = true;
}
unset( $GLOBALS['wp_test_before_post_meta'] );
bd_check( ! $interrupted, 'ending a hold changes no row, so there is nothing to interrupt' );
bd_check( array_fill( 0, 3, 'done' ) === array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_twp_status', true ), $ids ), 'the first drain after the hold pushes all three rows' );
$queue = bd_site();
$ids   = bd_rows( $queue, 3 );
$queue->hold_background( time() + 3600 );
$queue->hold_background( time() + 60 );
bd_check( $queue->background_hold_until() > time() + 3000, 'a shorter hold does not shorten a hold that is running' );
bd_check( 3 === bd_counts( $queue )['waiting_push'] && [] === $queue->claim_batch( IndexQueue::STAGE_PUSH, 10 ), 'and the rows stay held' );
update_option( IndexQueue::HOLD_OPTION, time() - 1, false );
$queue->hold_background( time() + 7200 );
bd_check( $queue->background_hold_until() > time() + 7000 && [] === $queue->claim_batch( IndexQueue::STAGE_PUSH, 10 ), 'a hold renewed after it ended holds the rows again' );

// --- A claim released after a failed push is not brought back by another request, so no row is finished for work nobody sent ---
$queue    = bd_site();
$site     = '00000000-0000-4000-8000-000000000001';
$row      = bd_row( 81 );
$row['page_title'] = '';
$stamp    = new ReflectionMethod( Indexer::class, 'stamp_hashes' );
$stamp->setAccessible( true );
$stamped  = $stamp->invoke( new Indexer( '', '', $queue, null, false ), 'fr', json_decode( $row['payload'], true ) );
$hash     = $stamped[0]['cache']['hash'];
$id       = (int) $queue->enqueue_push( $row );
$queue->claim_rows( [ $id ] );
TranslationProxyStorage::claim_segments( $site, 'fr', [ $hash ] );
$key = TranslationProxyStorage::claims_key( $site, 'fr' );
$GLOBALS['wp_test_after_option_read'][ $key ] = static function () use ( $site, $queue, $id, $hash ): void {
	TranslationProxyStorage::release_segments( $site, 'fr', [ $hash ] );
	$queue->fail( $id, 'job_create_failed' );
};
TranslationProxyStorage::claim_segments( $site, 'fr', [ 'unrelated' ] );
$GLOBALS['wp_test_remote_posts'] = [];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$paths = array_column( $GLOBALS['wp_test_remote_posts'], 'path' );
bd_check( 0 === bd_counts( $queue )['translated'], 'the failed row is not translated' );
bd_check( ! in_array( '/v1/translation/jobs', $paths, true ) && $queue->row_hold( $id )['until'] > time(), 'it is not sent again at once: it waits for its next try: ' . wp_json_encode( $paths ) );
delete_post_meta( $id, '_twp_held_until' );
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( in_array( '/v1/translation/jobs', array_column( $GLOBALS['wp_test_remote_posts'], 'path' ), true ), 'and is sent to the service again when the wait is over' );

// --- A row whose every segment another request holds is finished, but only proven translations make it translated ---
$queue   = bd_site();
$row     = bd_row( 82 );
$row['page_title'] = '';
$stamped = $stamp->invoke( new Indexer( '', '', $queue, null, false ), 'fr', json_decode( $row['payload'], true ) );
$id      = (int) $queue->enqueue_push( $row );
TranslationProxyStorage::claim_segments( $site, 'fr', [ $stamped[0]['cache']['hash'] ] );
$GLOBALS['wp_test_remote_posts'] = [];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$counts = bd_counts( $queue );
bd_check( 1 === $result['processed'] && 1 === $counts['done'] && 0 === $counts['translated'] && 1 === $counts['confirming'], 'a row waiting on another request is done and still confirming, not translated: ' . wp_json_encode( $counts ) );
bd_check( [] === array_filter( array_column( $GLOBALS['wp_test_remote_posts'], 'path' ), static fn( string $path ): bool => false !== strpos( $path, '/translation/jobs' ) ), 'and no job is opened for it' );

// --- The site's own provider key (added to job and batch bodies by the Pro addon) goes with every kind of work ---
$queue = bd_site();
$own_key = [ 'provider' => 'openai', 'modelId' => 'gpt-4o-mini', 'apiKey' => 'sk-own' ];
wp_test_set_filter( 'translatewp_translation_job_request_body', static fn( array $body ): array => $body + [ 'byok' => $own_key ] );
wp_test_set_filter( 'translatewp_translation_batch_request_body', static fn( array $body ): array => $body + [ 'byok' => $own_key ] );
bd_rows( $queue, 1, 'background_refresh', 300 );
bd_rows( $queue, 1, '', 301 );
$GLOBALS['wp_test_remote_posts'] = [];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$sent = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => false !== strpos( $r['path'], '/v1/translation/jobs' ) && false === strpos( $r['path'], '/cancel' ) ) );
$jobs    = array_values( array_filter( $sent, static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
$batches = array_values( array_filter( $sent, static fn( array $r ): bool => false !== strpos( $r['path'], '/batches' ) ) );
bd_check( 2 === count( $jobs ) && 2 === count( array_filter( $jobs, static fn( array $r ): bool => isset( $r['body']['byok'] ) ) ), 'background and ordinary jobs both open with the site\'s own key' );
bd_check( 2 === count( $batches ) && 2 === count( array_filter( $batches, static fn( array $r ): bool => isset( $r['body']['byok'] ) ) ), 'and both batches carry it' );

// --- The own key cannot be used: that language's rows wait, uncharged, with the code and the time the service named ---
function bd_own_key_hold( string $code, int $seconds, string $provider = '' ): array {
	return [ 'response' => [ 'code' => 409 ], 'body' => wp_json_encode( [ 'error' => 'Your AI provider refused the key.', 'code' => $code, 'retryAfterSeconds' => $seconds ] + ( '' === $provider ? [] : [ 'provider' => $provider ] ) ) ];
}
function bd_holds( array $ids ): array {
	return array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_twp_hold_reason', true ) . '@' . ( (int) get_post_meta( $id, '_twp_held_until', true ) > time() + 800 ? 'later' : 'soon' ), $ids );
}
$queue = bd_site();
Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ], 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ] ] );
$fr = bd_rows( $queue, 2, 'background_refresh', 400 );
$de = [ (int) $queue->enqueue_push( array_merge( bd_row( 410 ), [ 'language' => 'de' ] ) ) ];
$GLOBALS['wp_test_translation_job_responses'] = [ bd_own_key_hold( 'byok_invalid_key', 900 ) ];
$result  = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$refused = (string) ( array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) )[0]['body']['targetLang'] ?? '' );
[ $held, $other ] = 'fr' === $refused ? [ $fr, $de ] : [ $de, $fr ];
bd_check( 0 === $result['failed'] && count( $held ) === $result['deferred'] && 0 === bd_attempts( $held ), 'the refused language\'s rows are handed back, none charged: ' . wp_json_encode( $result ) );
bd_check( array_fill( 0, count( $held ), 'byok_invalid_key@later' ) === bd_holds( $held ), 'each waits with the code for the time the service named: ' . wp_json_encode( bd_holds( $held ) ) );
bd_check( ! $queue->background_held(), 'background work as a whole is not held' );
bd_check( [] === array_filter( $other, static fn( int $id ): bool => IndexQueue::STATUS_DONE !== (string) get_post_meta( $id, '_twp_status', true ) ), 'the other language, on a key that works, goes ahead' );
$languages = ( new Indexer( '', '', $queue, null, false ) )->status()['languages'];
bd_check( [ 'byok_invalid_key' => count( $held ) ] === $languages[ $refused ]['held_reasons'] && [] === $languages[ 'fr' === $refused ? 'de' : 'fr' ]['held_reasons'], 'the status says which language waits for the key and why: ' . wp_json_encode( array_map( static fn( array $language ): array => $language['held_reasons'], $languages ) ) );

$queue = bd_site();
$ids   = bd_rows( $queue, 3, 'background_refresh', 420 );
$GLOBALS['wp_test_translation_batch_responses'] = [ bd_own_key_hold( 'byok_model_unavailable', 900 ) ];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 1 === bd_paths( '/cancel' ) && 0 === bd_attempts( $ids ) && array_fill( 0, 3, 'byok_model_unavailable@later' ) === bd_holds( $ids ), 'refused at the batch: the job is closed and the rows wait the same way: ' . wp_json_encode( bd_holds( $ids ) ) );

$queue = bd_site();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 431, 'url' => 'https://example.com/p431/', 'page_title' => 'Page 431', 'priority' => 1 ] ] );
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
$queue->append_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'r431', 'markerPayload' => '⟪item_0001⟫Public text of page 431', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->fan_out_page( 'post', 431, Indexer::BACKGROUND_PURPOSE );
$indexer->drain_tick( 8.0 );
$job = '00000000-0000-4000-8000-000000000099';
$GLOBALS['wp_test_job_states'][ $job ]   = 'done';
$GLOBALS['wp_test_job_failures'][ $job ] = [ 'code' => 'byok_model_unavailable', 'retryAfterSeconds' => 900 ];
$known = $indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
$row   = (int) ( array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => 'fr' === $r['language'] ) )[0]['id'] ?? 0 );
bd_check( 'deferred' === ( $known[ $job ] ?? '' ) && 'pending' === (string) get_post_meta( $row, '_twp_status', true ) && [ 'byok_model_unavailable@later' ] === bd_holds( [ $row ] ) && ! $queue->background_held(), 'a finished job the key could not do puts its page back, held on its own: ' . wp_json_encode( [ $known, bd_holds( [ $row ] ) ] ) );

$queue = bd_site();
$ids   = bd_rows( $queue, 2, '', 435 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_own_key_hold( 'byok_invalid_key', 900 ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 0 === bd_attempts( $ids ) && array_fill( 0, 2, 'byok_invalid_key@later' ) === bd_holds( $ids ), 'work somebody asked for waits the same way, not retried at once: ' . wp_json_encode( bd_holds( $ids ) ) );

$queue = bd_site();
$ids   = bd_rows( $queue, 1, 'background_refresh', 440 );
$GLOBALS['wp_test_translation_job_responses'] = [ [ 'response' => [ 'code' => 409 ], 'body' => wp_json_encode( [ 'error' => 'Conflict.', 'code' => 'something_else' ] ) ] ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 1 === bd_attempts( $ids ), 'any other 409 is still charged' );

// --- A rate limit on the site's own key: the rows wait for the time the service named, with the provider it named ---
function bd_providers( array $ids ): array {
	return array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_twp_hold_provider', true ), $ids );
}
$queue = bd_site();
Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ], 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ] ] );
$fr = bd_rows( $queue, 2, 'background_refresh', 450 );
$de = [ (int) $queue->enqueue_push( array_merge( bd_row( 460 ), [ 'language' => 'de' ] ) ) ];
$GLOBALS['wp_test_translation_job_responses'] = [ bd_own_key_hold( 'byok_rate_limited', 900, 'openai' ) ];
$result  = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$refused = (string) ( array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) )[0]['body']['targetLang'] ?? '' );
[ $held, $other ] = 'fr' === $refused ? [ $fr, $de ] : [ $de, $fr ];
bd_check( 0 === $result['failed'] && 0 === bd_attempts( $held ) && array_fill( 0, count( $held ), 'byok_rate_limited@later' ) === bd_holds( $held ), 'a rate limit on the own key holds that language\'s rows uncharged, for the time named: ' . wp_json_encode( bd_holds( $held ) ) );
bd_check( array_fill( 0, count( $held ), 'openai' ) === bd_providers( $held ), 'each held row keeps the provider the service named: ' . wp_json_encode( bd_providers( $held ) ) );
$languages = ( new Indexer( '', '', $queue, null, false ) )->status()['languages'];
$wait      = $languages[ $refused ]['key_wait'] ?? null;
bd_check( is_array( $wait ) && 'openai' === $wait['provider'] && abs( $wait['until'] - ( time() + 900 ) ) <= 5, 'the status gives that language the end of the wait and the provider: ' . wp_json_encode( $wait ) );
bd_check( ! isset( $languages[ 'fr' === $refused ? 'de' : 'fr' ]['key_wait'] ), 'and nothing for the language whose key works' );
update_post_meta( $held[0], '_twp_held_until', time() + 300 );
$wait = ( new Indexer( '', '', $queue, null, false ) )->status()['languages'][ $refused ]['key_wait'] ?? null;
bd_check( is_array( $wait ) && abs( $wait['until'] - ( time() + 300 ) ) <= 5, 'the earliest end of the language\'s holds is the one shown: ' . wp_json_encode( $wait ) );
foreach ( $held as $id ) {
	update_post_meta( $id, '_twp_held_until', time() - 10 );
}
bd_check( ! isset( ( new Indexer( '', '', $queue, null, false ) )->status()['languages'][ $refused ]['key_wait'] ), 'a wait that is over is not shown' );
$queue->hold_row( $held[0], time() + 900, 'byok_invalid_key', 10 );
bd_check( [ '' ] === bd_providers( [ $held[0] ] ), 'a later hold of another kind leaves no provider behind' );

// --- The site's own daily limit reached: the rows wait uncharged until the time the service named (00:00 UTC) ---
$queue = bd_site();
$ids   = bd_rows( $queue, 2, 'background_refresh', 470 );
$GLOBALS['wp_test_translation_job_responses'] = [ bd_own_key_hold( 'byok_daily_limit', 5400 ) ];
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 0 === $result['failed'] && 0 === bd_attempts( $ids ) && array_fill( 0, 2, 'byok_daily_limit@later' ) === bd_holds( $ids ), 'the daily limit on the own key holds the rows uncharged until it resets: ' . wp_json_encode( bd_holds( $ids ) ) );

$queue = bd_site();
$pair  = bd_rows( $queue, 2, 'background_refresh', 465 );
$queue->hold_row( $pair[0], time() - 10, 'byok_rate_limited', 10, 'openai' );
$queue->hold_row( $pair[1], time() + 900, 'byok_rate_limited', 10, 'openai' );
$wait = $queue->held_until_by_language( 'byok_rate_limited' )['fr'] ?? null;
bd_check( is_array( $wait ) && abs( $wait['until'] - ( time() + 900 ) ) <= 5, 'beside a hold that is over, the one still running is the end shown: ' . wp_json_encode( $wait ) );

$queue = bd_site();
$ids   = bd_rows( $queue, 2, 'background_refresh', 470 );
$GLOBALS['wp_test_translation_batch_responses'] = [ bd_own_key_hold( 'byok_rate_limited', 900, 'anthropic' ) ];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
bd_check( 0 === bd_attempts( $ids ) && array_fill( 0, 2, 'byok_rate_limited@later' ) === bd_holds( $ids ) && array_fill( 0, 2, 'anthropic' ) === bd_providers( $ids ), 'a rate limit at the batch holds the rows the same way, with the provider: ' . wp_json_encode( [ bd_holds( $ids ), bd_providers( $ids ) ] ) );

$queue = bd_site();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 481, 'url' => 'https://example.com/p481/', 'page_title' => 'Page 481', 'priority' => 1 ] ] );
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
$queue->append_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'r481', 'markerPayload' => '⟪item_0001⟫Public text of page 481', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->fan_out_page( 'post', 481, Indexer::BACKGROUND_PURPOSE );
$indexer->drain_tick( 8.0 );
$job = '00000000-0000-4000-8000-000000000099';
$GLOBALS['wp_test_job_states'][ $job ]   = 'done';
$GLOBALS['wp_test_job_failures'][ $job ] = [ 'code' => 'byok_rate_limited', 'reason' => 'google', 'retryAfterSeconds' => 900 ];
$known = $indexer->poll_remembered_jobs( new \TranslateWP\Components\ReadinessBudget() );
$row   = (int) ( array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => 'fr' === $r['language'] ) )[0]['id'] ?? 0 );
bd_check( 'deferred' === ( $known[ $job ] ?? '' ) && [ 'byok_rate_limited@later' ] === bd_holds( [ $row ] ) && [ 'google' ] === bd_providers( [ $row ] ), 'a finished job the own key was rate limited for puts its page back, held with the provider it named: ' . wp_json_encode( [ $known, bd_holds( [ $row ] ), bd_providers( [ $row ] ) ] ) );
unset( $GLOBALS['wp_test_filters']['translatewp_translation_job_request_body'], $GLOBALS['wp_test_filters']['translatewp_translation_batch_request_body'] );

if ( $failures > 0 ) {
	fwrite( STDERR, "BackgroundDeferralTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "BackgroundDeferralTest: all assertions passed\n";
