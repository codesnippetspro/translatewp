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
use TranslateWP\Functionality\Indexer;

define( 'TRANSLATEWP_ENGINE_TRACE', true );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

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
	add_filter( 'translatewp_demand_reads', static fn(): bool => true );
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
bd_check( 'done' === $step['state'] && 0 === $step['pending']['push'], 'the step answers done with nothing due, got ' . wp_json_encode( $step ) );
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
bd_check( false === get_option( IndexQueue::HOLD_OPTION, false ), 'the hold is cleared' );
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
bd_check( 'done' === $second['state'] && 'idle' === ( $second['trace']['phase'] ?? '' ) && 0 === $second['pending']['push'], 'the next step finds nothing due, got ' . wp_json_encode( $second ) );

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

if ( $failures > 0 ) {
	fwrite( STDERR, "BackgroundDeferralTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "BackgroundDeferralTest: all assertions passed\n";
