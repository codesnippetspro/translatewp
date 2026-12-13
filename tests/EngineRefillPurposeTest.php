<?php

declare(strict_types=1);

// Pages the site refills or repairs on its own keep their background purpose through every drain while the
// demand engine is on: a rewarm after a save, a repair of a cold or dead page. Work somebody asked for stays
// ordinary, and with the engine off nothing carries a purpose, as before.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function rp_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function rp_site( bool $engine ): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	$GLOBALS['wp_test_permalinks'][7] = 'https://example.com/p7/';
	EngineLock::$clock  = static fn(): int => 1790000000;
	if ( $engine ) {
		EngineSwitch::called();
	}
	$queue              = new IndexQueue();
	DemandReads::$queue = $queue;

	return $queue;
}

function rp_row( int $id = 7, string $language = 'fr', string $purpose = '' ): array {
	return [ 'object_type' => 'post', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'Page ' . $id, 'language' => $language, 'priority' => 100, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Distinct public text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ];
}

/** A finished translation, as a page that was pushed and translated before. */
function rp_done( IndexQueue $queue, int $id = 7, string $language = 'fr' ): int {
	$row = $queue->enqueue_push( rp_row( $id, $language ) );
	$queue->claim_rows( [ $row ] );
	$queue->complete( $row );

	return (int) $row;
}

/** A page that failed its last attempt: dead. */
function rp_dead( IndexQueue $queue, int $row ): void {
	for ( $attempt = 0; $attempt < IndexQueue::MAX_ATTEMPTS; $attempt++ ) {
		// Each failure is followed by a wait; the wait is over before the next attempt.
		delete_post_meta( $row, '_twp_held_until' );
		$queue->claim_rows( [ $row ] );
		$queue->fail( $row, 'job_create_failed' );
	}
	rp_check( IndexQueue::STATUS_DEAD === (string) get_post_meta( $row, '_twp_status', true ), 'a page that failed its last attempt is dead' );
}

function rp_purpose( int $row ): string {
	return (string) get_post_meta( $row, '_twp_purpose', true );
}

function rp_jobs(): array {
	return array_values( array_filter( $GLOBALS['wp_test_remote_posts'] ?? [], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
}

function rp_batches(): int {
	return count( array_filter( $GLOBALS['wp_test_remote_posts'] ?? [], static fn( array $r ): bool => false !== strpos( $r['path'], '/batches' ) ) );
}

function rp_items( string $text = 'Changed public text.' ): array {
	return [ [ 'groupId' => 'new', 'markerPayload' => '⟪item_0001⟫' . $text, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ];
}

/** The page row the rewarm revived, claimed and given its new extraction, ready to be pushed. */
function rp_rewarmed( IndexQueue $queue, int $row ): void {
	$claimed = $queue->claim_rows( [ $row ] );
	rp_check( 1 === count( $claimed ), 'the revived row can be claimed' );
	rp_check( $queue->append_extraction( $row, rp_items(), true ), 'its extraction advances it to the push stage' );
}

// --- A rewarm after a save: the purpose reaches the job through the cron drain and through the engine's own step ---
foreach ( [ 'cron', 'step' ] as $driver ) {
	foreach ( [ 'echoed', 'not echoed' ] as $echo ) {
		$queue = rp_site( true );
		$row   = rp_done( $queue );
		( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
		rp_check( 'background_refresh' === rp_purpose( $row ), "$driver/$echo: the revived row says what it is for, got '" . rp_purpose( $row ) . "'" );
		rp_rewarmed( $queue, $row );
		rp_check( 'background_refresh' === rp_purpose( $row ), "$driver/$echo: the purpose survives the extraction" );

		$GLOBALS['wp_test_remote_posts']           = [];
		$GLOBALS['wp_test_job_purpose_not_echoed'] = 'not echoed' === $echo;
		'cron' === $driver ? ( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 ) : EngineStep::run();
		$jobs = rp_jobs();
		unset( $GLOBALS['wp_test_job_purpose_not_echoed'] );
		rp_check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), "$driver/$echo: the rewarm's job opens as background work" );
		rp_check( ( 'echoed' === $echo ? 1 : 0 ) === rp_batches(), "$driver/$echo: its batch follows the echo, got " . rp_batches() );
	}
}

// --- With the engine off the rewarm is the ordinary work it always was ---
$queue = rp_site( false );
$row   = rp_done( $queue );
( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
rp_rewarmed( $queue, $row );
$GLOBALS['wp_test_remote_posts'] = [];
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$jobs = rp_jobs();
rp_check( '' === rp_purpose( $row ) && 1 === count( $jobs ) && ! isset( $jobs[0]['body']['purpose'] ) && 1 === rp_batches(), 'engine off: the rewarm carries no purpose and is sent as before' );

// --- A page that was read: the rewarm reads it again and the translation that follows keeps the purpose ---
function rp_read_page( IndexQueue $queue, int $id = 7 ): int {
	$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'Page ' . $id, 'priority' => 1 ] ] );
	$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
	$read    = (int) $claimed[0]['id'];
	$queue->append_extraction( $read, rp_items( 'First reading.' ), true );

	return $read;
}
foreach ( [ 'engine on' => true, 'engine off' => false ] as $label => $engine ) {
	foreach ( [ 'a rewarm after a save' => 'rewarm', 'a manual re-read' => 'manual' ] as $what => $how ) {
		$queue = rp_site( $engine );
		$read  = rp_read_page( $queue );
		$row   = rp_done( $queue );
		if ( 'rewarm' === $how ) {
			( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
		} else {
			$queue->reread_for_rewarm( 'post', 7, 'https://example.com/p7/', 'Page 7', 0 );
		}
		$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 10 );
		rp_check( 1 === count( $claimed ) && $read === (int) $claimed[0]['id'], "$label, $what: the page is read again" );
		( new Indexer( '', '', $queue, null, false ) )->submit_extraction( $read, rp_items( 'Second reading.' ), true );
		$expected = $engine && 'rewarm' === $how ? 'background_refresh' : '';
		rp_check( $expected === rp_purpose( $row ), "$label, $what: the translation that follows is " . ( '' === $expected ? 'ordinary' : 'background work' ) . ", got '" . rp_purpose( $row ) . "'" );
	}
}

// A page previously read by the engine can be read again without the indexing tab.
$queue = rp_site( true );
$GLOBALS['wp_test_post_type_map'][7] = 'post';
$url   = get_permalink( 7 );
rp_check( DemandReads::note( 7 ), 'precondition: crawler demand was admitted' );
$read = rp_read_page( $queue );
$row  = rp_done( $queue );
DemandReads::update(
	static function ( array &$ledger ): void {
		$ledger['entries'][7]['state'] = DemandReads::READ;
		$ledger['taken'] = DemandReads::DAILY_CAP;
	}
);
( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
rp_check( 'pending' === $queue->read_state( 'post', 7 ), 'precondition: the edit left a pending source read' );
$queue->hold_background( time() + 3600 );
$now = EngineLock::now();
EngineLock::$clock = static function () use ( &$now ): int {
	return $now;
};
$step = EngineStep::run();
rp_check( 'more' === $step['state'] && [ [ 'url' => $url ] ] === ( $step['want'] ?? [] ), 'the heartbeat requests the pending source re-read even with exhausted crawler and push budgets' );
$step = EngineStep::run( [ 'pages' => [ [ 'url' => $url, 'error' => 'deferred', 'retry_after' => 60 ] ] ] );
rp_check( $now + 60 === ( $step['nextDue'] ?? null ) && 0 === (int) get_post_meta( $read, '_twp_attempts', true ), 'a deferred read waits without charging an attempt' );
$step = EngineStep::run();
rp_check( 'done' === $step['state'] && empty( $step['want'] ), 'the pending extract does not bypass the service retry time' );
$now += 60;
$step = EngineStep::run();
rp_check( [ [ 'url' => $url ] ] === ( $step['want'] ?? [] ), 'the heartbeat requests the re-read again when due' );
$step = EngineStep::run( [ 'pages' => [ [ 'url' => $url, 'status' => 200, 'html' => '<html><body><main><h1>A revised heading</h1><p>The newly edited page text.</p></main></body></html>' ] ] ] );
rp_check( 'read' === $queue->read_state( 'post', 7 ) && DemandReads::READ === DemandReads::ledger()['entries'][7]['state'], 'the service answer finishes the original source read row' );
rp_check( 'background_refresh' === rp_purpose( $row ) && 1 === ( $queue->counts()['fr']['waiting_push'] ?? 0 ), 'the refreshed translation waits for the budget instead of being sent or marked done' );
rp_check( DemandReads::DAILY_CAP === DemandReads::ledger()['taken'], 'the re-read did not spend another crawler slot' );
$step = EngineStep::run();
rp_check( empty( $step['want'] ), 'the next heartbeat does not request the completed re-read again' );
rp_check( 'more' === $step['state'] && $queue->background_hold_until() === ( $step['nextDue'] ?? 0 ), 'and names the end of the hold as the time the waiting translation is due, got ' . wp_json_encode( $step ) );

// --- Repair the site starts itself: a cold page, a page that died ---
foreach ( [ 'engine on' => true, 'engine off' => false ] as $label => $engine ) {
	$expected = $engine ? 'background_refresh' : '';

	// A cold page with a reading is pushed again from it.
	$queue = rp_site( $engine );
	rp_read_page( $queue );
	$row = rp_done( $queue );
	$cold = [ [ 'id' => $row, 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'Page 7', 'language' => 'fr', 'priority' => 100 ] ];
	( new Indexer( '', '', $queue, null, false ) )->self_heal_cold( $cold, 3 );
	rp_check( $expected === rp_purpose( $row ), "$label: a cold page pushed again from its reading is " . ( $engine ? 'background work' : 'ordinary' ) . ", got '" . rp_purpose( $row ) . "'" );

	// A cold page with no reading is extracted again.
	$queue = rp_site( $engine );
	$row   = rp_done( $queue );
	$cold  = [ [ 'id' => $row, 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'Page 7', 'language' => 'fr', 'priority' => 100 ] ];
	( new Indexer( '', '', $queue, null, false ) )->self_heal_cold( $cold, 3 );
	rp_check( $expected === rp_purpose( $row ), "$label: a cold page extracted again is " . ( $engine ? 'background work' : 'ordinary' ) . ", got '" . rp_purpose( $row ) . "'" );

	// A page that died is revived on its own once its back-off has passed.
	$queue = rp_site( $engine );
	$row   = (int) $queue->enqueue_push( rp_row( 7, 'fr', $engine ? '' : 'background_refresh' ) );
	rp_dead( $queue, $row );
	( new Indexer( '', '', $queue, null, false ) )->retry_dead_automatically( 3, 0, time() + 3600 );
	rp_check( $expected === rp_purpose( $row ), "$label: a page revived on its own is " . ( $engine ? 'background work' : 'ordinary' ) . ", got '" . rp_purpose( $row ) . "'" );
}

// --- Work somebody asked for is ordinary, whatever the row carried before ---
$queue = rp_site( true );

$row = (int) $queue->enqueue_push( rp_row( 7, 'fr', 'background_refresh' ) );
rp_dead( $queue, $row );
rp_check( 'background_refresh' === rp_purpose( $row ), 'precondition: the dead page still carries its purpose' );
( new Indexer( '', '', $queue, null, false ) )->retry_failed();
rp_check( '' === rp_purpose( $row ), "an operator's retry of failed pages is ordinary, got '" . rp_purpose( $row ) . "'" );

// A retried page with no text left is read by the engine, with no dashboard open, and stays ordinary work.
$queue  = rp_site( true );
$unread = (int) $queue->enqueue_push( rp_row( 7, 'fr', 'background_refresh' ) );
rp_dead( $queue, $unread );
wp_update_post( [ 'ID' => $unread, 'post_content' => '' ] );
( new Indexer( '', '', $queue, null, false ) )->retry_failed();
rp_check( IndexQueue::STAGE_EXTRACT === (string) get_post_meta( $unread, '_twp_stage', true ) && '' === rp_purpose( $unread ), 'precondition: the retried page goes back to be read, ordinary' );
rp_check( [ $unread ] === array_map( 'intval', $queue->engine_extracts( Indexer::engine_read_purposes(), IndexQueue::STATUS_PENDING, 5 )->posts ), 'the engine sees the retried page' );
rp_check( true === DemandReads::admit_rereads( DemandReads::ledger( true ), 5 ) && $unread === (int) ( DemandReads::ledger( true )['entries'][7]['reread_id'] ?? 0 ), 'and takes it into the pages it asks the service to read' );
$items = json_decode( (string) rp_row()['payload'], true );
rp_check( true === EngineStep::default_handoff( 7, [ 'reread_id' => $unread ], $items ) && IndexQueue::STAGE_PUSH === (string) get_post_meta( $unread, '_twp_stage', true ), 'the read page is handed on to be translated' );
rp_check( '' === rp_purpose( $unread ), "and its translation is ordinary work, got '" . rp_purpose( $unread ) . "'" );
rp_check( '' === (string) get_post_meta( $unread, '_twp_translate_on_read', true ), 'and the read mark goes once the page is read' );
$queue = rp_site( true );

$row = (int) $queue->enqueue_push( rp_row( 8, 'fr', 'background_refresh' ) );
rp_dead( $queue, $row );
rp_check( null !== $queue->revive_failed_row( $row ), 'precondition: the dead page is revived' );
rp_check( '' === rp_purpose( $row ), "an operator's retry of one page is ordinary, got '" . rp_purpose( $row ) . "'" );

$row = (int) $queue->enqueue_push( rp_row( 9, 'fr', 'background_refresh' ) );
( new Indexer( '', '', $queue, null, false ) )->retranslate( [ [ 'object_type' => 'post', 'object_id' => 9, 'url' => 'https://example.com/p9/', 'page_title' => 'Page 9', 'language' => 'fr', 'priority' => 100 ] ] );
rp_check( '' === rp_purpose( $row ), "an operator's retranslation is ordinary, got '" . rp_purpose( $row ) . "'" );

$queue->enqueue_retranslate( [ [ 'object_type' => 'post', 'object_id' => 10, 'url' => 'https://example.com/p10/', 'page_title' => 'Page 10', 'language' => 'fr', 'priority' => 100 ] ] );
$new = array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => 10 === (int) $r['object_id'] ) );
rp_check( 1 === count( $new ) && '' === rp_purpose( (int) $new[0]['id'] ), 'a retranslation of a page with no row yet is ordinary' );

$queue->enqueue_retranslate( [ [ 'object_type' => 'post', 'object_id' => 11, 'url' => 'https://example.com/p11/', 'page_title' => 'Page 11', 'language' => 'fr', 'priority' => 100, 'purpose' => 'background_refresh' ] ] );
$new = array_values( array_filter( $queue->list_rows(), static fn( array $r ): bool => 11 === (int) $r['object_id'] ) );
rp_check( 1 === count( $new ) && 'background_refresh' === rp_purpose( (int) $new[0]['id'] ), 'and a new row made by an automatic producer keeps its purpose' );

function rp_service_answer(): array {
	return [ 'pages' => [ [ 'url' => get_permalink( 7 ), 'status' => 200, 'html' => '<html><body><main><p>Engine source reading text.</p></main></body></html>' ] ] ];
}

// Automatic producers with no saved source reading still finish their target extraction.
foreach ( [ 'rewarm', 'self-heal', 'retry-dead-empty' ] as $producer ) {
	$queue = rp_site( true );
	$GLOBALS['wp_test_post_type_map'][7] = 'post';
	$row = rp_done( $queue );
	$ix  = new Indexer( '', '', $queue, null, false );
	if ( 'self-heal' === $producer ) {
		$ix->self_heal_cold( [ $queue->row_identity( $row ) ], 3 );
	} else {
		( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );
		if ( 'retry-dead-empty' === $producer ) {
			rp_dead( $queue, $row );
			$ix->retry_dead_automatically( 3, 0, time() + 3600 );
		}
	}
	$queue->hold_background( time() + 3600 );
	$step = EngineStep::run();
	rp_check( [ [ 'url' => get_permalink( 7 ) ] ] === ( $step['want'] ?? [] ) && 1 === $step['pending']['read'], "$producer: the engine sees target extraction even while pushes are held" );
	$step = EngineStep::run( rp_service_answer() );
	rp_check( 0 === $step['pending']['read'] && 1 === ( $queue->counts()['fr']['waiting_push'] ?? 0 ) && 'background_refresh' === rp_purpose( $row ), "$producer: the same target row advances to a held background push" );
}

$queue = rp_site( true );
$GLOBALS['wp_test_post_type_map'][7] = 'post';
$fr = rp_done( $queue, 7, 'fr' );
$it = rp_done( $queue, 7, 'it' );
( new Indexer( '', '', $queue, null, false ) )->self_heal_cold( [ $queue->row_identity( $fr ), $queue->row_identity( $it ) ], 3 );
$step = EngineStep::run();
rp_check( 2 === $step['pending']['read'] && 1 === count( $step['want'] ?? [] ), 'two target rows for a page are counted but fetched once' );
EngineStep::run( rp_service_answer() );
rp_check( IndexQueue::STAGE_PUSH === get_post_meta( $fr, '_twp_stage', true ) && IndexQueue::STAGE_PUSH === get_post_meta( $it, '_twp_stage', true ), 'one source answer advances both target rows' );

function rp_engine_source( IndexQueue $queue ): int {
	$GLOBALS['wp_test_post_type_map'][7] = 'post';
	$read = rp_read_page( $queue );
	rp_done( $queue );
	( new KeepWarm( 'translatewp', '1.0' ) )->rewarm_saved_object( 7, 'post' );

	return $read;
}

// A fresh claim reports when to come back, and an expired one is reclaimed without any push rows.
rp_site( true );
$queue = new class() extends IndexQueue {
	protected function now(): int {
		return EngineLock::now();
	}
};
DemandReads::$queue = $queue;
$now = EngineLock::now();
EngineLock::$clock = static function () use ( &$now ): int { return $now; };
$read = rp_engine_source( $queue );
rp_check( 1 === count( $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 ) ), 'another extractor claimed the source row' );
$step = EngineStep::run();
rp_check( empty( $step['want'] ) && 1 === $step['pending']['read'] && $now + IndexQueue::STALE_CLAIM_SECONDS === ( $step['nextDue'] ?? null ), 'a fresh extraction claim is counted and reports its due time' );
$now += IndexQueue::STALE_CLAIM_SECONDS;
$step = EngineStep::run();
rp_check( ! empty( $step['want'] ) && 'pending' === $queue->read_state( 'post', 7 ), 'the heartbeat recovers the expired source claim and requests it' );
$step = EngineStep::run();
rp_check( empty( $step['want'] ) && isset( $step['nextDue'] ), 'the outstanding service read is not requested twice' );

// Another driver can finish the selected row just before the engine's conditional claim.
$queue = rp_site( true );
$read = rp_engine_source( $queue );
EngineStep::run();
$stored = false;
$GLOBALS['wp_test_before_meta_write'] = static function ( string $kind, int $id ) use ( $queue, $read, &$stored ): void {
	if ( 'take' === $kind && $read === $id ) {
		$ix = new Indexer( '', '', $queue, null, false );
		$stored = [] !== $ix->claim_extract_batch( 1 ) && $ix->submit_extraction( $read, rp_items( 'Other driver finished its reading.' ) );
	}
};
EngineStep::run( rp_service_answer() );
$entry = DemandReads::ledger()['entries'][7];
rp_check( $stored && 'read' === $queue->read_state( 'post', 7 ) && DemandReads::READ === $entry['state'] && 0 === $entry['attempts'], 'the engine respects the other driver’s finished extraction without charging an attempt' );

$queue = rp_site( true );
$read = rp_engine_source( $queue );
$now = EngineLock::now();
EngineLock::$clock = static function () use ( &$now ): int { return $now; };
EngineStep::run();
for ( $attempt = 0; $attempt < DemandReads::MAX_ATTEMPTS; $attempt++ ) {
	EngineStep::run( [ 'pages' => [ [ 'url' => get_permalink( 7 ), 'error' => 'http_500' ] ] ] );
	$entry = DemandReads::ledger()['entries'][7];
	if ( DemandReads::QUEUED === $entry['state'] ) {
		$now = $entry['not_before'];
		EngineSwitch::called();
		EngineStep::run();
	}
}
$step = EngineStep::run();
rp_check( 'dead' === $queue->read_state( 'post', 7 ) && 'http_500' === get_post_meta( $read, '_twp_fail_reason', true ) && 'done' === $step['state'] && 0 === $step['pending']['read'], 'repeated real read failures eventually terminate both the row and its ledger entry with a reason' );

if ( $failures > 0 ) {
	fwrite( STDERR, "EngineRefillPurposeTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "EngineRefillPurposeTest: all assertions passed\n";
