<?php

declare(strict_types=1);

// The engine's progress laws at the push stage. Work that was selected leaves with an attempt and a time before which it
// is not tried again, so the rows behind it go first; work that waits for a time is driven again at that time by the
// step and by the site's own drain; and once the engine has said done, unchanged input makes no new work.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslationUrl;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

const EH_JOBS = '/v1/translation/jobs';

/** The queue on a clock the test can move ahead, the engine's clock moving with it. */
class EhQueue extends IndexQueue {
	public static int $ahead = 0;

	protected function now(): int {
		return time() + self::$ahead;
	}
}

$failures = 0;

function eh_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function eh_site( array $languages = [ 'fr' ] ): EhQueue {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	$list = [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ];
	foreach ( $languages as $language ) {
		$list[ $language ] = [ 'locale' => $language, 'slug' => $language, 'active' => true, 'default' => false ];
	}
	Options::update( 'languages.list', $list );
	add_filter( 'translatewp_demand_reads', static fn(): bool => true );
	EhQueue::$ahead                                = 0;
	EngineLock::$clock                             = static fn(): int => time() + EhQueue::$ahead;
	$queue                                         = new EhQueue();
	DemandReads::$queue                            = $queue;
	$GLOBALS['wp_test_remote_posts']               = [];
	$GLOBALS['wp_test_translation_job_responses']  = [];
	$GLOBALS['wp_test_scheduled']                  = [];
	$GLOBALS['wp_test_option_update_fail']         = false;

	return $queue;
}

function eh_row( int $id, string $language = 'fr', string $purpose = 'background_refresh', string $type = 'post', int $priority = 100 ): array {
	return [ 'object_type' => $type, 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'Page ' . $id, 'language' => $language, 'priority' => $priority, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Public page words ' . $id . ' ' . $language, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ];
}

/** The next job requests are answered with this status. */
function eh_answer_jobs( int $times, int $status = 500, array $body = [ 'error' => 'Internal error' ] ): void {
	$GLOBALS['wp_test_translation_job_responses'] = array_fill( 0, $times, [ 'response' => [ 'code' => $status ], 'body' => wp_json_encode( $body ) ] );
}

function eh_deferral( int $seconds ): array {
	return [ 'error' => 'Background work is held', 'code' => 'background_deferred', 'retryAfterSeconds' => $seconds ];
}

/** The jobs asked of the service since the last call. */
function eh_jobs(): array {
	$jobs                            = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => EH_JOBS === $r['path'] ) );
	$GLOBALS['wp_test_remote_posts'] = [];

	return $jobs;
}

/** Fails every try of a row, each when its wait is over, until it is dead. */
function eh_fail_until_dead( IndexQueue $queue, int $id ): void {
	for ( $try = 0; $try < IndexQueue::MAX_ATTEMPTS; $try++ ) {
		EhQueue::$ahead = max( EhQueue::$ahead, $queue->row_hold( $id )['until'] - time() );
		eh_answer_jobs( 1 );
		eh_drain( $queue );
	}
}

function eh_drain( IndexQueue $queue, float $budget = 8.0 ): array {
	return ( new Indexer( '', '', $queue, null, false ) )->drain_tick( $budget );
}

function eh_meta( int $id, string $key ): string {
	return (string) get_post_meta( $id, $key, true );
}

/** Everything a step may write: the queue rows, the ledger and what was asked of the service. */
function eh_state(): string {
	return md5( serialize( [ $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] ?? [], DemandReads::ledger( true ), $GLOBALS['wp_test_remote_posts'] ] ) );
}

// --- 1. A failed push is charged an attempt and waits; the row behind it is sent meanwhile; the step says when the wait ends ---
/** Whether a wait is the given minutes, give or take the jitter. */
function eh_wait_of( int $until, int $from, int $minutes ): bool {
	$spread = intdiv( $minutes * 60 * IndexQueue::RETRY_JITTER_PERCENT, 100 );

	return $until >= $from + $minutes * 60 - $spread && $until <= $from + $minutes * 60 + $spread;
}

$queue = eh_site();
add_filter( 'translatewp_drain_batch_size', static fn(): int => 1 );
$first  = (int) $queue->enqueue_push( eh_row( 1, 'fr', 'background_refresh', 'post', 1 ) );
$second = (int) $queue->enqueue_push( eh_row( 2, 'fr', 'background_refresh', 'post', 2 ) );
eh_answer_jobs( 1 );
$result = eh_drain( $queue );
$hold   = $queue->row_hold( $first );
eh_check( 1 === $result['failed'] && '1' === eh_meta( $first, '_twp_attempts' ) && 'pending' === eh_meta( $first, '_twp_status' ), 'the failed push is charged one attempt and stays in the queue' );
eh_check( IndexQueue::RETRY_REASON === $hold['reason'] && eh_wait_of( $hold['until'], time(), 1 ), 'and is not to be tried again for about a minute, got ' . wp_json_encode( $hold ) );
eh_jobs();
$result = eh_drain( $queue );
eh_check( 1 === $result['processed'] && 'done' === eh_meta( $second, '_twp_status' ) && '1' === eh_meta( $first, '_twp_attempts' ), 'the next drain at the same time sends the row behind it and leaves the failed one alone: ' . wp_json_encode( $result ) );
eh_check( 1 === ( $queue->counts()['fr']['waiting_push'] ?? 0 ) && 0 === ( $queue->counts()['fr']['pending_push'] ?? 0 ), 'the failed row counts as waiting, not as work to do now' );
eh_jobs();
$step = EngineStep::run();
eh_check( 'more' === $step['state'] && $hold['until'] === ( $step['nextDue'] ?? 0 ) && [] === eh_jobs(), 'the step sends nothing and names the end of the wait as the time work is due, got ' . wp_json_encode( $step ) );
eh_check( false !== wp_next_scheduled( Indexer::DRAIN_HOOK ) && wp_next_scheduled( Indexer::DRAIN_HOOK ) <= $hold['until'], 'and a drain of the site\'s own is planned for that time at the latest' );
foreach ( [ 2 => 5, 3 => 30 ] as $failed_tries => $minutes ) {
	EhQueue::$ahead = $queue->row_hold( $first )['until'] - time();
	eh_answer_jobs( 1 );
	$result = eh_drain( $queue );
	$again  = $queue->row_hold( $first );
	eh_check( 1 === $result['failed'] && (string) $failed_tries === eh_meta( $first, '_twp_attempts' ) && eh_wait_of( $again['until'], time() + EhQueue::$ahead, $minutes ), "when the wait is over the row is tried again, and failure $failed_tries waits about $minutes minutes, got " . wp_json_encode( [ $again['until'] - time() - EhQueue::$ahead ] ) );
}
EhQueue::$ahead = $queue->row_hold( $first )['until'] - time();
eh_answer_jobs( 1 );
eh_drain( $queue );
eh_check( 4 === IndexQueue::MAX_ATTEMPTS && 'dead' === eh_meta( $first, '_twp_status' ) && '4' === eh_meta( $first, '_twp_attempts' ) && 'job_create_failed' === eh_meta( $first, '_twp_fail_reason' ), 'the fourth failure, the first try and three retries, leaves the row failed with its reason' );
eh_check( 0 === $queue->row_hold( $first )['until'] && '' === eh_meta( $first, '_twp_held_until' ), 'a dead row carries no wait' );
remove_filter( 'translatewp_drain_batch_size' );

// The waits are spread, so many sites that failed together do not all come back at one moment.
$queue = eh_site();
$ends  = [];
for ( $page = 0; $page < 40; $page++ ) {
	$id = (int) $queue->enqueue_push( eh_row( 200 + $page ) );
	$queue->claim_rows( [ $id ] );
	$queue->fail( $id, 'remote_failure' );
	$ends[ $queue->row_hold( $id )['until'] ] = true;
}
eh_check( count( $ends ) > 10, 'forty rows failing at one moment do not all wait to the same second, got ' . count( $ends ) . ' different times' );

// A row somebody asks to translate again starts a fresh round: it does not keep the wait of the failed one.
$queue = eh_site();
$fresh = (int) $queue->enqueue_push( eh_row( 33 ) );
eh_answer_jobs( 1 );
eh_drain( $queue );
eh_check( $queue->row_hold( $fresh )['until'] > time(), 'the failed row waits' );
$queue->enqueue_retranslate( [ eh_row( 33 ) ] );
eh_check( 0 === $queue->row_hold( $fresh )['until'] && '0' === eh_meta( $fresh, '_twp_attempts' ) && 'extract' === eh_meta( $fresh, '_twp_stage' ), 'asked to translate it again, the row starts over with no wait' );

// A short outage does not spend every try: three passes at one time used to kill the head row.
$queue = eh_site();
$head  = (int) $queue->enqueue_push( eh_row( 3 ) );
eh_answer_jobs( 3 );
for ( $pass = 0; $pass < 3; $pass++ ) {
	EngineStep::run();
}
eh_check( 'pending' === eh_meta( $head, '_twp_status' ) && '1' === eh_meta( $head, '_twp_attempts' ) && 1 === count( eh_jobs() ), 'three steps in a row during an outage make one try, not three' );

// A drain already planned for later than a row's wait is brought forward to the end of the wait.
$queue = eh_site();
$early = (int) $queue->enqueue_push( eh_row( 34 ) );
Indexer::schedule_drain( 7200 );
eh_answer_jobs( 1 );
eh_drain( $queue );
eh_check( $queue->row_hold( $early )['until'] === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'a drain planned two hours out is brought forward to the end of the failed row\'s wait' );
wp_clear_scheduled_hook( Indexer::DRAIN_HOOK );
Indexer::schedule_drain( 10 );
$planned = wp_next_scheduled( Indexer::DRAIN_HOOK );
eh_drain( $queue );
eh_check( $planned === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'and a drain planned sooner than the wait is kept' );

// The inline drain is a driver too: a row it fails gets its next try planned.
$queue  = eh_site();
$inline = (int) $queue->enqueue_push( eh_row( 31, 'fr', '' ) );
eh_answer_jobs( 1 );
$result = ( new Indexer( '', '', $queue, null, false ) )->drain_rows( [ $inline ] );
eh_check( 1 === $result['failed'] && $queue->row_hold( $inline )['until'] > time() && $queue->row_hold( $inline )['until'] === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'a row the inline drain fails waits, and a drain is planned for the end of its wait' );
eh_check( [] === $queue->claim_rows( [ $inline ] ), 'and it cannot be claimed by name before then' );

// --- 2. A dead row with automatic tries left is not "done": the step names when it is due, revives it then, and ends bounded ---
$queue = eh_site();
$dead  = (int) $queue->enqueue_push( eh_row( 4 ) );
eh_fail_until_dead( $queue, $dead );
$died = time() + EhQueue::$ahead;
eh_check( 'dead' === eh_meta( $dead, '_twp_status' ), 'the row died after its own tries' );
eh_jobs();
$step = EngineStep::run();
eh_check( 'more' === $step['state'] && $died + ReadinessReconcile::DEAD_BACKOFF_SECONDS === ( $step['nextDue'] ?? 0 ), 'a dead row with an automatic try left is work with a due time, not a finished queue, got ' . wp_json_encode( $step ) );
eh_check( [] === eh_jobs() && 'dead' === eh_meta( $dead, '_twp_status' ), 'nothing is sent before that time' );
EhQueue::$ahead += ReadinessReconcile::DEAD_BACKOFF_SECONDS;
$step            = EngineStep::run();
eh_check( 1 === count( eh_jobs() ) && 'done' === eh_meta( $dead, '_twp_status' ), 'at that time the step itself puts the row back and sends it; no other timer is needed, got ' . wp_json_encode( $step ) );

$queue = eh_site();
$dead  = (int) $queue->enqueue_push( eh_row( 5 ) );
$steps = 0;
$sent  = 0;
do {
	eh_answer_jobs( 1 );
	$step            = EngineStep::run();
	$sent           += count( eh_jobs() );
	EhQueue::$ahead  = max( EhQueue::$ahead, (int) ( $step['nextDue'] ?? 0 ) - time() );
} while ( 'done' !== $step['state'] && ++$steps < 60 );
eh_check( 'done' === $step['state'] && $sent === IndexQueue::MAX_ATTEMPTS * ( 1 + ReadinessReconcile::MAX_DEAD_ATTEMPTS ), 'a page the service never takes ends after its own tries and its automatic ones, got ' . $sent . ' jobs in ' . $steps . ' steps' );
$before          = eh_state();
EhQueue::$ahead += 86400;
$revived         = ( new Indexer( '', '', $queue, null, false ) )->retry_dead_automatically( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS, time() + EhQueue::$ahead );
$states          = [];
for ( $idle = 0; $idle < 200; $idle++ ) {
	EhQueue::$ahead           += 1800;
	$states[ EngineStep::run()['state'] ] = true;
}
eh_check( 0 === $revived && [ 'done' => true ] === $states && $before === eh_state(), 'after done, days of idle steps and the readiness pass\'s own revival change nothing: no row, no ledger entry, no request' );

// Any number of dead rows that may not be retried (given up as cold, out of automatic tries, of a language the site no
// longer translates) cannot hide one that may: the step still names it and puts it back.
$queue = eh_site( [ 'fr', 'de' ] );
$died  = time() - ReadinessReconcile::DEAD_BACKOFF_SECONDS - 100;
$dead  = static function ( int $page, string $language, array $meta ) use ( $queue, $died ): int {
	$id = (int) $queue->enqueue_push( eh_row( $page, $language ) );
	foreach ( $meta + [ '_twp_status' => 'dead', '_twp_updated_at' => $died ] as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}

	return $id;
};
for ( $page = 0; $page < 120; $page++ ) {
	$dead( 1000 + $page, 'fr', [ '_twp_cold_exhausted' => 1 ] );
	$dead( 2000 + $page, 'fr', [ '_twp_dead_retries' => ReadinessReconcile::MAX_DEAD_ATTEMPTS ] );
	$dead( 3000 + $page, 'de', [] );
}
Options::update( 'languages.list', array_diff_key( Options::get( 'languages.list' ), [ 'de' => true ] ) );
$later    = $dead( 4001, 'fr', [ '_twp_updated_at' => $died + 50 ] );
$eligible = $dead( 4000, 'fr', [ '_twp_dead_retries' => ReadinessReconcile::MAX_DEAD_ATTEMPTS - 1 ] );
eh_check( $died + ReadinessReconcile::DEAD_BACKOFF_SECONDS === $queue->next_dead_retry( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS ), 'behind 360 dead rows that may not be retried, the earliest one that may is found' );
eh_jobs();
$step = EngineStep::run();
$sent = eh_jobs();
eh_check( 'done' === eh_meta( $eligible, '_twp_status' ) && 'done' === eh_meta( $later, '_twp_status' ) && 1 === count( $sent ), 'and the step puts both rows that may be retried back and sends them, got ' . wp_json_encode( [ $step, eh_meta( $eligible, '_twp_status' ), eh_meta( $later, '_twp_status' ), eh_meta( $eligible, '_twp_stage' ), count( $sent ) ] ) );
eh_check( null === $queue->next_dead_retry( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS ) && 'done' === EngineStep::run()['state'], 'after which only rows that may not be retried are left, and the engine is done' );
eh_check( 0 === ( new Indexer( '', '', $queue, null, false ) )->retry_dead_automatically( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS, time() + 86400 ), 'and the readiness pass finds nothing to revive either' );

// --- 3. A hold the service sets in the middle of a drain stops the background groups that drain has not sent yet ---
foreach ( [ 'the drain' => false, 'the inline drain' => true ] as $driver => $inline ) {
	$queue = eh_site( [ 'fr', 'de' ] );
	$rows  = [ (int) $queue->enqueue_push( eh_row( 6, 'fr' ) ), (int) $queue->enqueue_push( eh_row( 6, 'de' ) ) ];
	$asked = (int) $queue->enqueue_push( eh_row( 7, 'de', '' ) );
	eh_answer_jobs( 1, 429, eh_deferral( 3600 ) );
	$indexer = new Indexer( '', '', $queue, null, false );
	$result  = $inline ? $indexer->drain_rows( array_merge( $rows, [ $asked ] ) ) : $indexer->drain_tick( 8.0 );
	$jobs    = eh_jobs();
	eh_check( 2 === count( $jobs ) && [ 'background_refresh', '' ] === array_map( static fn( array $job ): string => (string) ( $job['body']['purpose'] ?? '' ), $jobs ), "$driver asks for one background job, is refused, and asks for no other background job: " . wp_json_encode( array_column( array_column( $jobs, 'body' ), 'targetLang' ) ) );
	eh_check( 2 === $result['deferred'] && 1 === $result['processed'] && 0 === $result['failed'], "both background rows are handed back uncharged and the page somebody asked for is still sent ($driver): " . wp_json_encode( $result ) );
	eh_check( '0' === eh_meta( $rows[1], '_twp_attempts' ) && 'pending' === eh_meta( $rows[1], '_twp_status' ) && 'done' === eh_meta( $asked, '_twp_status' ), "the held row keeps its place ($driver)" );
}

// --- 4. When a hold ends the held work is driven again without anybody asking ---
$queue = eh_site();
$held  = (int) $queue->enqueue_push( eh_row( 8 ) );
Indexer::schedule_drain( 30 );
$early = wp_next_scheduled( Indexer::DRAIN_HOOK );
eh_answer_jobs( 1, 429, eh_deferral( 3600 ) );
EngineStep::run();
$until = $queue->background_hold_until();
eh_check( $until > time() + 3500 && $early === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'the hold is set while an earlier drain is already planned' );
// WordPress takes a single event off the schedule before it runs it.
wp_unschedule_event( (int) $early, Indexer::DRAIN_HOOK );
eh_jobs();
eh_drain( $queue );
eh_check( [] === eh_jobs() && $until === wp_next_scheduled( Indexer::DRAIN_HOOK ), 'the earlier drain finds the work held, sends nothing, and plans the next drain for the end of the hold, got ' . wp_json_encode( wp_next_scheduled( Indexer::DRAIN_HOOK ) ) );
$step = EngineStep::run();
eh_check( 'more' === $step['state'] && $until === ( $step['nextDue'] ?? 0 ), 'the step does not say done while held work exists: it names the end of the hold, got ' . wp_json_encode( $step ) );
EhQueue::$ahead = 3601;
$step           = EngineStep::run();
eh_check( 1 === count( eh_jobs() ) && 'done' === eh_meta( $held, '_twp_status' ), 'after the hold the next step sends the work, with no edit and no other producer, got ' . wp_json_encode( $step ) );
eh_check( 'done' === EngineStep::run()['state'], 'and then the engine is done' );

// A hold is a due time only while background work waits under it.
$queue = eh_site();
$asked = (int) $queue->enqueue_push( eh_row( 32, 'fr', '' ) );
$queue->hold_background( time() + 3600 );
eh_drain( $queue );
eh_check( 'done' === eh_meta( $asked, '_twp_status' ) && null === $queue->next_push_due() && 'done' === EngineStep::run()['state'], 'with a hold in force and no background row waiting, the engine is done and nothing is planned for the end of the hold' );

// --- 5. A visitor's page that is retried unattended is background work in the job that is sent ---
$queue = eh_site();
$miss  = (int) $queue->enqueue_push( eh_row( 9, 'fr', '', 'miss' ) );
eh_fail_until_dead( $queue, $miss );
( new Indexer( '', '', $queue, null, false ) )->retry_dead_automatically( ReadinessReconcile::MAX_DEAD_ATTEMPTS, 0, time() + EhQueue::$ahead );
eh_jobs();
eh_drain( $queue );
$jobs = eh_jobs();
eh_check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'the automatic retry of a visitor\'s page opens its job as background work, got ' . wp_json_encode( array_column( $jobs, 'body' ) ) );

// --- 6. A job that opens too late to be used is charged and waits; the next pass does not open and close another ---
$queue = eh_site();
$slow  = (int) $queue->enqueue_push( eh_row( 10 ) );
$tick  = 0.0;
$GLOBALS['wp_test_after_request'] = static function ( string $url ) use ( &$tick ): void {
	$tick += '/jobs' === substr( $url, -5 ) ? 7.5 : 0.5;
};
$indexer = new Indexer( '', '', $queue, static function () use ( &$tick ): float {
	return $tick;
}, false );
$result = $indexer->drain_tick( 8.0 );
$paths  = array_column( $GLOBALS['wp_test_remote_posts'], 'path' );
eh_check( 1 === $result['failed'] && 0 === $result['released'] && '1' === eh_meta( $slow, '_twp_attempts' ) && $queue->row_hold( $slow )['until'] > time(), 'the row whose job opened too late is charged an attempt and waits: ' . wp_json_encode( $result ) );
eh_check( 2 === count( $paths ) && EH_JOBS === $paths[0] && '/cancel' === substr( $paths[1], -7 ), 'the job that was opened for nothing is closed' );
eh_jobs();
$tick   = 0.0;
$result = $indexer->drain_tick( 8.0 );
eh_check( [] === eh_jobs() && 0 === $result['released'] + $result['failed'] + $result['processed'], 'the next pass opens no job for it: ' . wp_json_encode( $result ) );
unset( $GLOBALS['wp_test_after_request'] );

// --- 7a. The drain hook runs when WordPress fires it with no arguments, as the late-cron fallback does ---
$queue = eh_site();
$row   = (int) $queue->enqueue_push( eh_row( 11, 'fr', '' ) );
new Indexer( '', '', $queue );
$error = null;
try {
	do_action( Indexer::DRAIN_HOOK );
} catch ( \TypeError $caught ) {
	$error = $caught->getMessage();
}
eh_check( null === $error && 'done' === eh_meta( $row, '_twp_status' ), 'a plain do_action of the drain hook drains the queue, got ' . wp_json_encode( $error ) );

// --- 7b. A ledger that could not be saved is not progress ---
$queue = eh_site();
DemandReads::note( 7 );
$GLOBALS['wp_test_option_update_fail'] = DemandReads::OPTION;
$saved                                 = DemandReads::update(
	static function ( array &$ledger ): void {
		$ledger['taken'] = 5;
	}
);
$step                                  = EngineStep::run();
$GLOBALS['wp_test_option_update_fail'] = false;
eh_check( false === $saved, 'an update whose save failed says so' );
eh_check( true === DemandReads::update( static fn( array &$ledger ) => null ) && true === DemandReads::update(
	static function ( array &$ledger ): void {
		$ledger['taken'] = 6;
	}
), 'an update with nothing to save, or one that saved, says yes' );
eh_check( 'busy' === $step['state'] && empty( $step['want'] ), 'and the step that could not save what it did answers busy instead of reporting work, got ' . wp_json_encode( $step ) );

// --- 7c. A look-up that fails says nothing about the cache: translated rows are not sent again ---
$queue = eh_site();
$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => 12, 'url' => 'https://example.com/p12/', 'page_title' => '', 'priority' => 100 ] ] );
$read = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 )[0];
$queue->append_extraction( (int) $read['id'], json_decode( eh_row( 12 )['payload'], true ), true );
$indexer = new Indexer( '', '', $queue, null, false );
$indexer->fan_out_page( 'post', 12, Indexer::BACKGROUND_PURPOSE );
$indexer->drain_tick( 8.0 );
$indexer->mark_translated( array_column( $queue->list_rows(), 'id' ) );
$queue->finish_job( '00000000-0000-4000-8000-000000000099', 'done' );
$before = $queue->counts()['fr'];
eh_jobs();
foreach ( [ 'a timeout' => new \WP_Error( 'timeout', 'lookup unavailable' ), 'a server error' => new \WP_Error( 'remote_error', 'Internal', [ 'status' => 500 ] ) ] as $what => $failure ) {
	$reconcile = new ReadinessReconcile( '', '', $indexer, static fn() => $failure, static fn(): int => time() + 1000, false );
	$result    = $reconcile->reconcile();
	eh_check( $before === $queue->counts()['fr'] && 1 === $before['translated'] && 0 === (int) ( $result['requeued'] ?? 0 ) && [] === eh_jobs(), "after $what the translated page is still translated and nothing is queued or sent: " . wp_json_encode( [ $result, $queue->counts()['fr'] ] ) );
}

// --- 7d. Two different pages never share a match key; the same page written two ways still does ---
$key = static fn( string $path ): string => TranslationUrl::match_key( 'https://example.com/' . $path );
eh_check( $key( 'a%2Fb' ) !== $key( 'a/b' ), 'an escaped slash in a name is not a path separator' );
eh_check( $key( '?product=research%26type%3Dbrief' ) !== $key( '?product=research&type=brief' ), 'an escaped & or = in a value is not a query separator' );
eh_check( $key( 'a%3Fb' ) !== $key( 'a?b' ) && $key( 'a%23b' ) !== $key( 'a' ) && $key( '100%25' ) !== $key( '100%' ), 'nor are an escaped ?, # or %' );
eh_check( $key( 'a%2fb' ) === $key( 'a%2Fb' ), 'an escape is the same in either letter case' );
eh_check( $key( 'caf%C3%A9' ) === $key( 'café' ) && $key( '%7Euser' ) === $key( '~user' ) && $key( 'a%2Db' ) === $key( 'a-b' ), 'a letter or an unreserved sign is the same escaped or not' );

if ( $failures > 0 ) {
	fwrite( STDERR, "EngineHardeningTest: $failures assertion(s) failed\n" );
	exit( 1 );
}

echo "EngineHardeningTest: all assertions passed\n";
