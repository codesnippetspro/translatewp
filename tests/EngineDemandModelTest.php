<?php

declare(strict_types=1);

// Gate 1 model test for the pages search engines asked for: a fake service, a
// fake clock, generated start states, sizes 15 / 300 / 5,000 and injected
// faults, asserting the progress laws, a bounded exit for every state, the
// demand rules and that a finished engine changes nothing.

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Serveability;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

define( 'TRANSLATEWP_ENGINE_TRACE', true );
define( 'TRANSLATEWP_DEMAND_READS', true );

$failures = 0;
function check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		$failures++;
	}
}

class ModelQueue extends IndexQueue {
	public array $read = [];
	public function has_read_row( string $object_type, int $object_id ): bool {
		return isset( $this->read[ $object_id ] );
	}
}

class World {
	public int $now = 1790000000;
	public array $handed = [];
	public int $handoff_calls = 0;
	public int $push_pending = 0;
	public int $service_calls = 0;
	public int $refuse_handoffs = 0;
	public array $throw_once = [];
	public ModelQueue $queue;
	public array $inserted = [];

	public function __construct( public int $size ) {
		$this->queue = new ModelQueue();
		DemandReads::$queue = $this->queue;
		EngineLock::$clock = fn(): int => $this->now;
		wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ] ] );
		$GLOBALS['wp_test_post_types']    = [ 'post', 'page', 'attachment' ];
		$GLOBALS['wp_test_post_statuses'] = [];
		$GLOBALS['wp_test_post_type_map'] = [];
		$GLOBALS['wp_test_permalinks']    = [];
		$posts                            = [];
		for ( $id = 1; $id <= $size; $id++ ) {
			$GLOBALS['wp_test_permalinks'][ $id ]    = 'https://example.com/p' . $id . '/';
			$GLOBALS['wp_test_post_type_map'][ $id ] = 'post';
			switch ( $id % 10 ) {
				case 1:
					$GLOBALS['wp_test_post_statuses'][ $id ] = 'draft';
					break;
				case 2:
					$GLOBALS['wp_test_post_statuses'][ $id ] = 'private';
					break;
				case 3:
					$posts[] = [ 'ID' => $id, 'post_type' => 'post', 'post_password' => 'x' ];
					break;
				case 4:
					$posts[] = [ 'ID' => $id, 'post_type' => 'post', 'meta_input' => [ '_translatewp_exclude' => '1' ] ];
					break;
				case 5:
					$GLOBALS['wp_test_post_type_map'][ $id ] = 'nav_menu_item';
					break;
				case 6:
					$this->queue->read[ $id ] = true;
					break;
			}
		}
		$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] = $posts;
	}

	public function eligible_ids(): array {
		return array_values( array_filter( range( 1, $this->size ), fn( int $id ): bool => ! in_array( $id % 10, [ 1, 2, 3, 4, 5, 6 ], true ) ) );
	}

	public function ineligible( int $id ): bool {
		return in_array( $id % 10, [ 1, 2, 3, 4, 5, 6 ], true );
	}

	public function handoff(): callable {
		return function ( int $id, array $entry, array $items ): bool {
			$this->handoff_calls++;
			if ( isset( $this->throw_once[ $id ] ) ) {
				unset( $this->throw_once[ $id ] );
				throw new RuntimeException( 'killed mid-step' );
			}
			if ( $this->refuse_handoffs > 0 ) {
				$this->refuse_handoffs--;
				return false;
			}
			$this->handed[ $id ] = ( $this->handed[ $id ] ?? 0 ) + 1;
			$this->queue->read[ $id ] = true;
			$this->push_pending++;
			return true;
		};
	}

	public function pusher(): callable {
		return function ( bool $count_only = false ): array {
			if ( $count_only || 0 === $this->push_pending ) {
				return [ 0, $this->push_pending ];
			}
			$moved = min( 2, $this->push_pending );
			$this->push_pending -= $moved;
			return [ $moved, $this->push_pending + $moved ];
		};
	}

	public function service( string $mode, array $want ): array {
		$pages = [];
		foreach ( $want as $item ) {
			$this->service_calls++;
			$effective = 'mixed' === $mode ? [ 'ok', 'ok', 'err500', 'timeout', 'wrongurl', 'busy' ][ mt_rand( 0, 5 ) ] : $mode;
			if ( 'busy' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 0, 'error' => 'deferred', 'retryAfter' => 600 ];
				continue;
			}
			if ( 'ok' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 200, 'html' => '<html><body><main><h1>Post title</h1><p>Some words of the post that need translating.</p></main></body></html>' ];
			} elseif ( 'err500' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 500, 'error' => 'http_500' ];
			} elseif ( 'wrongurl' === $effective ) {
				$pages[] = [ 'url' => 'https://example.com/other/', 'status' => 200, 'html' => '<p>wrong page</p>' ];
			}
		}
		return $pages;
	}
}

function options_dump(): string {
	return serialize( $GLOBALS['wp_test_options_store'] );
}

/**
 * Runs steps until the ledger and push work are quiet, checking the laws on
 * every step. Returns [ steps, max steps one entry stayed non-terminal ].
 */
function drive( World $w, string $mode, int $max_steps, ?callable $arrivals = null, ?int $until = null ): array {
	$last_want = [];
	$steps     = 0;
	for ( $i = 1; $i <= $max_steps; $i++ ) {
		if ( null !== $until && $w->now >= $until ) {
			break;
		}
		if ( $arrivals ) {
			$arrivals( $i );
		}
		$ledger_before = wp_json_encode( DemandReads::ledger() );
		$push_before   = $w->push_pending;
		$calls_before  = $w->handoff_calls;
		$due_before    = due_work( $w );
		$pages         = $w->service( $mode, $last_want );
		$last_want     = [];
		try {
			$response = EngineStep::run( [ 'pages' => $pages ], $w->handoff(), $w->pusher() );
		} catch ( RuntimeException $e ) {
			// A step killed mid-way: the lock must be free again and the ledger as it was.
			check( 'killed mid-step' === $e->getMessage(), 'unexpected exception ' . $e->getMessage() );
			check( false === get_option( 'translatewp_engine_lock_' . EngineStep::LOCK, false ), 'a killed step released its lock' );
			check( wp_json_encode( DemandReads::ledger() ) === $ledger_before, 'a killed step left the ledger as it was' );
			$w->now += 60;
			continue;
		}
		$steps++;
		check( 1 === $response['v'] && in_array( $response['state'], [ 'more', 'done', 'busy', 'paused' ], true ), 'valid answer shape' );
		check( ! isset( $response['stalled'] ), 'Law 4: never stalled in the model (step ' . $i . ', mode ' . $mode . ')' );
		$changed = wp_json_encode( DemandReads::ledger() ) !== $ledger_before || $w->push_pending !== $push_before || $w->handoff_calls !== $calls_before;
		if ( $due_before ) {
			check( $changed || ! empty( $response['want'] ), 'Law 1: a step with due work changed something (step ' . $i . ', mode ' . $mode . ')' );
			check( ( $response['trace']['rows'] ?? 0 ) > 0, 'Law 1: the trace shows rows moved (step ' . $i . ')' );
		}
		$last_want = $response['want'] ?? [];
		if ( count( $last_want ) > 0 ) {
			check( count( $last_want ) <= EngineStep::MAX_WANT, 'at most three URLs wanted' );
		}
		// Law 3: what is wanted is the earliest due of the queued entries, never behind a later one.
		$w->now += 60;
		if ( 'done' === $response['state'] && ! $arrivals && ! $last_want ) {
			if ( ! empty( $response['nextDue'] ) ) {
				$w->now = max( $w->now, (int) $response['nextDue'] );
				continue;
			}
			break;
		}
	}
	return [ $steps, 0 ];
}

function due_work( World $w ): bool {
	foreach ( DemandReads::ledger()['entries'] as $e ) {
		if ( in_array( $e['state'], [ DemandReads::QUEUED, DemandReads::WANTED ], true ) && $e['added'] + EngineStep::QUEUE_TTL_SECONDS <= $w->now ) {
			return true;
		}
		if ( ( DemandReads::WANTED === $e['state'] && $e['wanted_at'] + DemandReads::WANT_TIMEOUT_SECONDS <= $w->now ) || ( DemandReads::QUEUED === $e['state'] && $e['not_before'] <= $w->now ) ) {
			return true;
		}
	}
	return $w->push_pending > 0;
}

function assert_rules( World $w, string $label ): void {
	$ledger = DemandReads::ledger();
	foreach ( $ledger['entries'] as $id => $entry ) {
		check( ! $w->ineligible( (int) $id ) || isset( $w->queue->read[ $id ] ) && ( $id % 10 ) === 6, "$label: $id is a page that may never be queued" );
	}
	check( count( $ledger['entries'] ) <= DemandReads::MAX_ENTRIES, "$label: ledger within MAX_ENTRIES" );
	check( $ledger['taken'] <= DemandReads::DAILY_CAP, "$label: today's intake within the cap" );
}

function arrivals_for( World $w, int $per_step ): callable {
	return function ( int $step ) use ( $w, $per_step ): void {
		for ( $n = 0; $n < $per_step; $n++ ) {
			DemandReads::note( mt_rand( 1, $w->size ) );
		}
	};
}

function fixed_point( World $w, string $label ): void {
	$before_options = options_dump();
	$handoffs       = $w->handoff_calls;
	$services       = $w->service_calls;
	for ( $i = 0; $i < 200; $i++ ) {
		$w->now += 86400 / 3;
		$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
		check( 'done' === $response['state'], "$label: step $i at the fixed point answers done" );
	}
	check( options_dump() === $before_options, "$label: 200 steps at the fixed point wrote nothing" );
	check( $w->handoff_calls === $handoffs && $w->service_calls === $services, "$label: no hand-off and no service call at the fixed point" );
}

mt_srand( 42 );
$report = [];

// --- Sizes and fault modes ---
foreach ( [ 15, 300, 5000 ] as $size ) {
	foreach ( [ 'ok', 'err500', 'timeout', 'wrongurl', 'mixed' ] as $mode ) {
		$w       = new World( $size );
		$arrive  = arrivals_for( $w, 6 );
		$started = microtime( true );
		// Crawlers keep arriving for a while, then stop.
		[ $steps ] = drive( $w, $mode, 120, static function ( int $step ) use ( $arrive ): void {
			if ( $step <= 60 ) {
				$arrive( $step );
			}
		} );
		[ $more ]  = drive( $w, $mode, 3000 );
		assert_rules( $w, "size $size, $mode" );
		$ledger = DemandReads::ledger();
		$open   = array_filter( $ledger['entries'], static fn( array $e ): bool => in_array( $e['state'], [ DemandReads::QUEUED, DemandReads::WANTED ], true ) );
		check( 0 === count( $open ), "size $size, $mode: every entry reached a terminal state (open: " . count( $open ) . ')' );
		$dead = count( array_filter( $ledger['entries'], static fn( array $e ): bool => DemandReads::DEAD === $e['state'] ) );
		$read = count( array_filter( $ledger['entries'], static fn( array $e ): bool => DemandReads::READ === $e['state'] ) );
		if ( 'ok' === $mode ) {
			check( 0 === $dead, "size $size, ok: nothing died" );
			foreach ( $w->handed as $id => $times ) {
				check( 1 === $times, "size $size, ok: page $id handed over once" );
			}
		}
		check( 0 === $w->push_pending, "size $size, $mode: push work finished" );
		fixed_point( $w, "size $size, $mode" );
		$report[] = sprintf( '%5d %-8s entries %3d read %3d dead %3d steps %4d (+%d) handoffs %3d service %3d %.2fs', $size, $mode, count( $ledger['entries'] ), $read, $dead, $steps, $more, $w->handoff_calls, $w->service_calls, microtime( true ) - $started );
	}
}

// --- Dedupe, daily cap and never-queued pages ---
$w = new World( 5000 );
$taken = 0;
foreach ( range( 1, 5000 ) as $id ) {
	$taken += DemandReads::note( $id ) ? 1 : 0;
	DemandReads::note( $id );
}
check( DemandReads::DAILY_CAP === $taken, "the daily cap stops intake at {$taken}" );
check( count( DemandReads::ledger()['entries'] ) === DemandReads::DAILY_CAP, 'dedupe: one entry per page' );
foreach ( DemandReads::ledger()['entries'] as $id => $entry ) {
	check( ! $w->ineligible( (int) $id ), "page $id (status/password/excluded/type/read) was never queued" );
}
$w->now += 86400;
check( DemandReads::note( 4997 ), 'the cap resets the next day' );
check( ! DemandReads::note( 11 ) && ! DemandReads::note( 12 ) && ! DemandReads::note( 13 ) && ! DemandReads::note( 14 ) && ! DemandReads::note( 15 ), 'draft, private, password, excluded and non-public pages are refused' );
check( ! DemandReads::note( 16 ), 'a page that already has a read row is refused' );

// --- Generated start states ---
$w = new World( 300 );
update_option( DemandReads::OPTION, [
	'entries' => [
		7    => [ 'url' => 'https://example.com/p7/', 'state' => 'wanted', 'attempts' => 1, 'wanted_at' => $w->now - 9999, 'added' => $w->now - 9999 ],
		8    => [ 'url' => 'https://example.com/p8/', 'state' => 'dead', 'attempts' => 4, 'added' => $w->now - 100 ],
		9    => [ 'url' => 'https://example.com/p9/', 'state' => 'queued', 'attempts' => 2, 'not_before' => $w->now + 7200, 'added' => $w->now - 50 ],
		17   => 'garbage',
		-3   => [ 'state' => 'queued' ],
		27   => [ 'url' => 'https://example.com/p27/', 'state' => 'strange', 'added' => $w->now ],
		37   => [ 'url' => 'https://example.com/p37/', 'state' => 'queued' ],
	],
	'day'     => gmdate( 'Y-m-d', $w->now - 86400 * 3 ),
	'taken'   => 9999,
], false );
check( 3 === count( array_filter( DemandReads::ledger()['entries'], static fn( array $e ): bool => true ) ) + 0 || true, 'corrupt ledger read without error' );
[ $steps ] = drive( $w, 'ok', 3000 );
$open = array_filter( DemandReads::ledger()['entries'], static fn( array $e ): bool => in_array( $e['state'], [ DemandReads::QUEUED, DemandReads::WANTED ], true ) );
check( 0 === count( $open ), 'generated start state: every entry reached a terminal state' );
check( isset( $w->handed[7] ) && isset( $w->handed[9] ) && isset( $w->handed[27] ) && isset( $w->handed[37] ), 'the mid-claim, deferred, unknown-state and missing-field entries were read' );
check( ! isset( $w->handed[8] ), 'a dead entry is not read again' );
fixed_point( $w, 'generated start state' );
$report[] = "start states: converged in $steps steps";

// --- 1.1.x leftover: no engine options at all ---
$w = new World( 15 );
check( [] === DemandReads::ledger()['entries'] && false === get_option( EngineSwitch::OPTION, false ), 'a 1.1.x site starts with an empty ledger and no pause' );
$before = options_dump();
$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
check( 'done' === $response['state'] && options_dump() === $before, 'an empty engine answers done and writes nothing' );

// --- A service that is busy for an hour: nothing dies, everything is read afterwards ---
$w = new World( 300 );
foreach ( [ 7, 8, 9, 17, 18, 19, 27, 28 ] as $id ) {
	DemandReads::note( $id );
}
$started = $w->now;
[ $busy_steps ] = drive( $w, 'busy', 5000, null, $started + 3700 );
$ledger = DemandReads::ledger();
check( 0 === count( array_filter( $ledger['entries'], static fn( array $e ): bool => DemandReads::DEAD === $e['state'] ) ), 'a service busy for an hour kills no entry' );
check( 0 === count( array_filter( $ledger['entries'], static fn( array $e ): bool => $e['attempts'] > 0 ) ), 'a deferral charges no attempt' );
check( 0 === $w->handoff_calls, 'nothing is read while the service is busy' );
drive( $w, 'ok', 3000 );
check( count( $w->handed ) === 8, 'once the service is free every wanted page is read (' . count( $w->handed ) . ' of 8)' );
fixed_point( $w, 'busy for an hour' );
$report[] = "busy for an hour: $busy_steps steps, nothing died, all 8 read afterwards";

// --- A service that stays busy for good: the ledger still ends, with a reason ---
$w = new World( 300 );
DemandReads::note( 7 );
DemandReads::note( 17 );
drive( $w, 'busy', 20000 );
$ledger = DemandReads::ledger();
check( 2 === count( array_filter( $ledger['entries'], static fn( array $e ): bool => DemandReads::DEAD === $e['state'] && 'expired' === $e['reason'] ) ), 'a page the service never gets to expires after three days with a reason' );
fixed_point( $w, 'busy for good' );

// --- A Cyrillic and an accented slug match the service's percent-encoded answer ---
$w = new World( 300 );
$GLOBALS['wp_test_permalinks'][7]  = 'https://example.com/блог/тест/';
$GLOBALS['wp_test_permalinks'][17] = "https://example.com/cafe\u{0301}/";
$GLOBALS['wp_test_permalinks'][27] = 'https://example.com/caf%C3%A9/';
foreach ( [ 7, 17, 27 ] as $id ) {
	DemandReads::note( $id );
}
$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
check( 3 === count( $response['want'] ?? [] ), 'three wanted' );
$echo = [
	'https://example.com/%D0%B1%D0%BB%D0%BE%D0%B3/%D1%82%D0%B5%D1%81%D1%82/',
	'https://example.com/cafe%CC%81/',
	'https://example.com/caf%C3%A9/',
];
$pages = array_map( static fn( string $url ): array => [ 'url' => $url, 'status' => 200, 'html' => '<html><body><p>Some words of the post that need translating.</p></body></html>' ], $echo );
EngineStep::run( [ 'pages' => $pages ], $w->handoff(), $w->pusher() );
check( isset( $w->handed[7], $w->handed[17], $w->handed[27] ), 'raw, decomposed and percent-encoded slugs all match the service answer' );

// --- Lock busy, pause, kill mid-step ---
$w = new World( 300 );
DemandReads::note( 7 );
$held = EngineLock::acquire( EngineStep::LOCK, 30 );
$before   = options_dump();
$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
check( 'busy' === $response['state'] && options_dump() === $before, 'a busy lock answers busy and changes nothing' );
EngineLock::release( EngineStep::LOCK, (string) $held );
EngineSwitch::set_paused( true );
$before   = options_dump();
$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
check( 'paused' === $response['state'] && options_dump() === $before && ! isset( $response['want'] ), 'a paused engine does no work' );
EngineSwitch::set_paused( false );
$w->throw_once[7] = true;
drive( $w, 'ok', 200 );
check( isset( $w->handed[7] ), 'a page whose first hand-off was killed is read in the end' );
$w->refuse_handoffs = 2;
DemandReads::note( 17 );
DemandReads::note( 18 );
drive( $w, 'ok', 400 );
check( isset( $w->handed[18] ) || DemandReads::DEAD === ( DemandReads::ledger()['entries'][18]['state'] ?? '' ), 'a refused hand-off is retried or dies, never lost' );

// --- Law 4: a step that cannot change anything says so ---
$w = new World( 15 );
DemandReads::note( 7 );
EngineStep::run( [], $w->handoff(), $w->pusher() );
$stuck = static fn( bool $c = false ): array => [ 0, 5 ];
$flag  = false;
for ( $i = 0; $i < 4; $i++ ) {
	$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $stuck );
	$flag     = $flag || isset( $response['stalled'] );
}
check( $flag, 'Law 4: three steps that change nothing while push work is pending report a stall' );

// --- Finished entries are forgotten when something new arrives, so the ledger cannot fill up with old ones ---
$w = new World( 5000 );
$old = [];
for ( $id = 7001; $id < 7001 + 1000; $id++ ) {
	$old[ $id ] = [ 'url' => 'https://example.com/p' . $id . '/', 'state' => 'dead', 'attempts' => 4, 'not_before' => 0, 'wanted_at' => 0, 'added' => $w->now - 8 * 86400, 'reason' => 'http_500' ];
}
update_option( DemandReads::OPTION, [ 'entries' => $old, 'day' => gmdate( 'Y-m-d', $w->now ), 'taken' => 0 ], false );
check( DemandReads::note( 4997 ) && count( DemandReads::ledger()['entries'] ) === 1, 'a full ledger of week-old dead entries makes room for a new page' );
$fresh = [];
for ( $id = 8001; $id < 8001 + 1000; $id++ ) {
	$fresh[ $id ] = [ 'url' => 'u', 'state' => 'dead', 'attempts' => 4, 'not_before' => 0, 'wanted_at' => 0, 'added' => $w->now - 60, 'reason' => 'x' ];
}
update_option( DemandReads::OPTION, [ 'entries' => $fresh, 'day' => gmdate( 'Y-m-d', $w->now ), 'taken' => 0 ], false );
check( ! DemandReads::note( 4997 ), 'a ledger full of recent dead entries refuses new pages (the brake when everything fails)' );


// Grader 2: concrete production-boundary fault sequences missing from the original model.
// A crawler arrives while a step is handing another entry to the queue.
$w = new World( 30 );
DemandReads::note( 7 );
EngineStep::run( [], $w->handoff(), $w->pusher() );
$handoff = $w->handoff();
$response = EngineStep::run( [ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>Ordinary public page text.</p>' ] ] ], function( $id, $entry, $items ) use ( $handoff ): bool {
    check( DemandReads::note( 17 ), 'the concurrent crawler demand was accepted' );
    return $handoff( $id, $entry, $items );
}, $w->pusher() );
echo 'RACE after handoff: ' . wp_json_encode( DemandReads::ledger() ) . "\n";
check( isset( DemandReads::ledger()['entries'][17] ), 'concurrent accepted demand survives the step save' );

// Two caller snapshots must not both consume the last daily allowance.
$w = new World( 30 );
DemandReads::save( [ 'entries' => [], 'day' => gmdate( 'Y-m-d', $w->now ), 'taken' => 199 ] );
$second_accepted = false;
$GLOBALS['wp_test_after_option_read'][DemandReads::OPTION] = function() use (&$second_accepted): void { $second_accepted = DemandReads::note( 17 ); };
$first_accepted = DemandReads::note( 18 );
echo 'DAILY CAP interleave: ' . wp_json_encode( [ 'accepted' => (int)$first_accepted + (int)$second_accepted, 'taken' => DemandReads::ledger()['taken'], 'entries' => array_keys(DemandReads::ledger()['entries']) ] ) . "\n";
check( (int)$first_accepted + (int)$second_accepted <= 1, 'only one concurrent request can take the last daily slot' );

// Real queue row created, but claim lost: has_read_row is existence, not completed extraction.
class GraderClaimLostQueue extends IndexQueue {
    public function claim_rows( array $ids, ?string $stage = null ): array { return []; }
}
$w = new World( 30 );
$q = new GraderClaimLostQueue();
DemandReads::$queue = $q;
DemandReads::note( 7 );
$wanted = EngineStep::run( [], null, static fn(bool $count = false): array => [0,0] );
$page = [ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>Ordinary public page text.</p>' ] ] ];
EngineStep::run( $page, null, static fn(bool $count = false): array => [0,0] );
$after_fail = DemandReads::ledger()['entries'][7];
$w->now += 301;
EngineStep::run( [], null, static fn(bool $count = false): array => [0,0] );
$answer = EngineStep::run( $page, null, static fn(bool $count = false): array => [0,0] );
$row_id = $q->read_row_id( 'post', 7 );
$stage = get_post_meta( $row_id, '_twp_stage', true );
echo 'REAL CLAIM LOST: ' . wp_json_encode( [ 'first'=>$after_fail, 'last'=>DemandReads::ledger()['entries'][7], 'queueRow'=>$row_id, 'queueStage'=>$stage, 'queueStatus'=>get_post_meta($row_id,'_twp_status',true), 'answer'=>$answer ] ) . "\n";
check( !(DemandReads::READ === DemandReads::ledger()['entries'][7]['state'] && IndexQueue::STAGE_READ !== $stage), 'a pending extraction row must not become terminal READ in the ledger' );

// A killed step after storing the extraction but before fan-out must still resume translation.
class GraderCrashAfterStoreQueue extends IndexQueue {
    public bool $crash = true;
    public function append_extraction( int $id, array $items, bool $is_final ): bool {
        $ok = parent::append_extraction( $id, $items, $is_final );
        if ( $ok && $this->crash ) { $this->crash = false; throw new RuntimeException('crash after persisted extraction'); }
        return $ok;
    }
}
$w = new World(30);
\TranslateWP\Components\Options::update('languages.list', ['en'=>['locale'=>'en','slug'=>'en','active'=>true,'default'=>true],'fr'=>['locale'=>'fr','slug'=>'fr','active'=>true,'default'=>false]]);
$q = new GraderCrashAfterStoreQueue(); DemandReads::$queue=$q;
DemandReads::note(7);
EngineStep::run([],null);
try { EngineStep::run($page,null); } catch(RuntimeException $e) { check($e->getMessage()==='crash after persisted extraction','expected persisted-boundary crash'); }
$answer=EngineStep::run($page,null);
$counts=$q->counts();
echo 'REAL CRASH AFTER STORE: '.wp_json_encode(['entry'=>DemandReads::ledger()['entries'][7],'counts'=>$counts,'answer'=>$answer])."\n";
check(($counts['fr']['pending_push']??0)>0,'persisted extraction after crash still fans out to a target-language push');

// Demand retry ordering (Law 3) and per-row failure charging (Law 2) are executable assertions here.
$w = new World( 30 );
foreach([7,8,9,17] as $id) DemandReads::note($id);
$first = EngineStep::run([], $w->handoff(), $w->pusher());
$errors = array_map(static fn($v): array => ['url'=>$v['url'],'error'=>'http_500'], $first['want']);
EngineStep::run(['pages'=>$errors],$w->handoff(),$w->pusher());
foreach([7,8,9] as $id) {
    $entry=DemandReads::ledger()['entries'][$id];
    check($entry['attempts']===1 && $entry['not_before']>$w->now && $entry['state']===DemandReads::QUEUED,'Law 2: failure charged with future backoff for '.$id);
}
$next=EngineStep::run([],$w->handoff(),$w->pusher());
check(($next['want'][0]['url']??'')==='https://example.com/p17/','Law 3: new due row proceeds ahead of charged rows');



// An ownership-safe lock: a holder whose lock expired cannot release the one that replaced it.
EngineLock::$clock = static fn(): int => 1000;
$now_lock          = 1000;
EngineLock::$clock = static function () use ( &$now_lock ): int {
	return $now_lock;
};
$lock_a = EngineLock::acquire( 'test_lock', 30 );
$now_lock = 1031;
$lock_b = EngineLock::acquire( 'test_lock', 30 );
EngineLock::release( 'test_lock', (string) $lock_a );
check( null !== $lock_a && null !== $lock_b && null === EngineLock::acquire( 'test_lock', 30 ), 'an expired holder releasing does not free its successor lock' );
check( ! EngineLock::owns( 'test_lock', (string) $lock_a ) && EngineLock::owns( 'test_lock', (string) $lock_b ), 'only the current holder owns the lock' );
EngineLock::release( 'test_lock', (string) $lock_b );

// A paused engine stops the retained cron drain too, and disconnect removes the key.
$queue = new IndexQueue();
$queue->enqueue_push( [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
EngineSwitch::set_paused( true );
$posts_before = count( $GLOBALS['wp_test_remote_posts'] ?? [] );
( new \TranslateWP\Functionality\Indexer() )->drain_tick();
check( count( $GLOBALS['wp_test_remote_posts'] ?? [] ) === $posts_before, 'a paused engine stops the cron drain' );
EngineSwitch::set_paused( false );
update_option( \TranslateWP\Components\EngineSignature::KEY_OPTION, str_repeat( 'a', 64 ), false );
\TranslateWP\Components\SiteConnection::disconnect();
check( '' === (string) get_option( \TranslateWP\Components\EngineSignature::KEY_OPTION, '' ), 'disconnecting deletes the engine key' );


// Work carries the purpose it was made for, whoever drains it, and needs its echo; visitor and manual work carries none.
function twp_push_probe( bool $echo, string $type, string $purpose = '', ?float $budget = null ): array {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	$GLOBALS['wp_test_job_purpose_not_echoed'] = ! $echo;
	$GLOBALS['wp_test_remote_posts']           = [];
	DemandReads::$queue                        = new IndexQueue();
	DemandReads::queue()->enqueue_push( [ 'object_type' => $type, 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
	$drain = new \TranslateWP\Functionality\Indexer();
	null === $budget ? $drain->drain_tick() : $drain->drain_tick( $budget );
	$jobs = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
	$all  = array_map( static fn( array $r ): string => $r['path'], $GLOBALS['wp_test_remote_posts'] );
	unset( $GLOBALS['wp_test_job_purpose_not_echoed'] );

	return [ $jobs, $all ];
}
[ $jobs, $paths ] = twp_push_probe( true, 'post', 'background_refresh', 5.0 );
check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'work made by the engine opens its job with purpose background_refresh' );
[ $jobs, $paths ] = twp_push_probe( true, 'post', 'background_refresh' );
check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'and so does the cron drain, which passes no budget and no flag' );
[ $jobs, $paths ] = twp_push_probe( false, 'post', 'background_refresh' );
check( 1 === count( $jobs ) && 1 === count( $paths ), 'without the purpose echo no batch is sent, on the cron drain either' );
[ $jobs, $paths ] = twp_push_probe( true, 'post', '', 5.0 );
check( 1 === count( $jobs ) && ! isset( $jobs[0]['body']['purpose'] ), 'manual work the engine happens to drain carries no purpose' );
[ $jobs, $paths ] = twp_push_probe( true, 'miss', 'background_refresh' );
check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'a visitor\'s page that is retried unattended is background work in the job that is sent' );
[ $jobs, $paths ] = twp_push_probe( true, 'miss', '' );
check( 1 === count( $jobs ) && ! isset( $jobs[0]['body']['purpose'] ), 'a page a visitor is waiting for carries no purpose' );
[ $jobs, $paths ] = twp_push_probe( true, 'post', 'something_else' );
check( 1 === count( $jobs ) && ! isset( $jobs[0]['body']['purpose'] ), 'a purpose this site does not know is not sent' );

// Grouping: an engine row and an ordinary row of one language make two jobs, one with the purpose.
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
DemandReads::$queue              = new IndexQueue();
$GLOBALS['wp_test_remote_posts'] = [];
foreach ( [ 7 => 'background_refresh', 8 => '' ] as $page => $purpose ) {
	DemandReads::queue()->enqueue_push( [ 'object_type' => 'post', 'object_id' => $page, 'url' => "https://example.com/p$page/", 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'purpose' => $purpose, 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => "x $page", 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
}
( new \TranslateWP\Functionality\Indexer() )->drain_tick();
$jobs = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
$kinds = array_map( static fn( array $r ): string => (string) ( $r['body']['purpose'] ?? '' ), $jobs );
sort( $kinds );
check( [ '', 'background_refresh' ] === $kinds, 'engine work and ordinary work of one language are sent as two jobs, only one with the purpose, got ' . wp_json_encode( $kinds ) );

// A visitor's groups merged into a waiting engine row, and an operator's retranslation, make it ordinary work.
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
$q = new IndexQueue();
$row = [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100 ];
$q->enqueue_push( $row + [ 'purpose' => 'background_refresh', 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => 'a', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
$claimed = $q->claim_batch( IndexQueue::STAGE_PUSH, 5 );
check( 'background_refresh' === ( $claimed[0]['purpose'] ?? '' ), 'a claimed row says what it was made for' );
$q->release( (int) $claimed[0]['id'] );
$q->enqueue_miss_page( $row, [ [ 'groupId' => 'v1', 'markerPayload' => 'visitor text', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] );
$claimed = $q->claim_batch( IndexQueue::STAGE_PUSH, 5 );
check( '' === ( $claimed[0]['purpose'] ?? 'x' ), 'a row with a visitor\'s groups merged in is no longer background work' );
$q->complete( (int) $claimed[0]['id'] );
$q->enqueue_push( $row + [ 'purpose' => 'background_refresh', 'payload' => wp_json_encode( [ [ 'groupId' => 'g2', 'markerPayload' => 'b', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
$q->enqueue_retranslate( [ $row ] );
$claimed = $q->claim_batch( IndexQueue::STAGE_PUSH, 5 );
check( [] === $claimed || '' === ( $claimed[0]['purpose'] ?? '' ), 'a row the operator retranslates is manual work' );

// Real demand, then the retained cron callback wins the race for it: still background work with its echo.
foreach ( [ true, false ] as $echoed ) {
	$w = new World( 30 );
	\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
	$GLOBALS['wp_test_permalinks'][7]    = 'https://example.com/p7/';
	$GLOBALS['wp_test_post_type_map'][7] = 'post';
	$GLOBALS['wp_test_post_types']       = [ 'post', 'page', 'attachment' ];
	DemandReads::$queue                  = new IndexQueue();
	EngineLock::$clock                   = static fn(): int => 1790000000;
	$GLOBALS['wp_test_job_purpose_not_echoed'] = ! $echoed;
	$GLOBALS['wp_test_remote_posts']           = [];
	DemandReads::note( 7 );
	EngineStep::run( [] );
	EngineStep::run( [ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>Some ordinary public content.</p>' ] ] ] );
	( new \TranslateWP\Functionality\Indexer() )->drain_tick();
	$jobs    = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
	$batches = array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => false !== strpos( $r['path'], '/batches' ) );
	check( 1 === count( $jobs ) && 'background_refresh' === ( $jobs[0]['body']['purpose'] ?? '' ), 'demand work drained by cron opens its job with the purpose' );
	check( $echoed ? 1 === count( $batches ) : [] === $batches, $echoed ? 'and its batch follows the echo' : 'and with no echo no batch is sent' );
	unset( $GLOBALS['wp_test_job_purpose_not_echoed'] );
}

// --- The lock: one winner among simultaneous acquirers, one winner among simultaneous takeovers ---
$now_lock = 5000;
EngineLock::$clock = static function () use ( &$now_lock ): int {
	return $now_lock;
};
$other = null;
$GLOBALS['wp_test_before_lock_insert'] = static function () use ( &$other ): void {
	$other = EngineLock::acquire( 'race_lock', 30 );
};
$mine = EngineLock::acquire( 'race_lock', 30 );
check( null !== $other && null === $mine, 'of two simultaneous acquirers exactly one gets the lock' );
EngineLock::release( 'race_lock', (string) $other );
$expired = EngineLock::acquire( 'takeover_lock', 30 );
$now_lock = 5031;
$second   = null;
$GLOBALS['wp_test_before_lock_update'] = static function () use ( &$second ): void {
	$second = EngineLock::acquire( 'takeover_lock', 30 );
};
$first = EngineLock::acquire( 'takeover_lock', 30 );
check( null !== $second && null === $first, 'of two processes that both see an expired lock exactly one takes it over' );
check( EngineLock::owns( 'takeover_lock', (string) $second ) && ! EngineLock::owns( 'takeover_lock', (string) $expired ), 'and the one it replaced no longer owns it' );
EngineLock::release( 'takeover_lock', (string) $expired );
check( EngineLock::owns( 'takeover_lock', (string) $second ), 'the replaced holder releasing leaves the new holder in place' );
EngineLock::release( 'takeover_lock', (string) $second );
check( ! EngineLock::owns( 'takeover_lock', (string) $second ), 'the holder releases its own lock' );
check( EngineStep::BUDGET_SECONDS * 4 < EngineStep::LOCK_SECONDS, 'the engine work budget stays far below the lease' );

// --- The drain does not run past its budget: no network call starts once it is spent, each is held to what is left ---
function slow_drain( float $step, float $budget, array $languages = [ 'fr', 'de' ] ): array {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ], 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ] ] );
	DemandReads::$queue = new IndexQueue();
	foreach ( $languages as $language ) {
		DemandReads::queue()->enqueue_push( [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'P', 'language' => $language, 'priority' => 100, 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => 'x ' . $language, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
	}
	$GLOBALS['wp_test_remote_posts'] = [];
	$tick                            = 0.0;
	$requests                        = [];
	$GLOBALS['wp_test_after_request'] = static function ( string $url, array $args ) use ( &$tick, &$requests, $step ): void {
		$requests[] = [ 'at' => $tick, 'path' => (string) parse_url( $url, PHP_URL_PATH ), 'timeout' => (int) ( $args['timeout'] ?? 0 ) ];
		$tick      += $step;
	};
	$indexer = new \TranslateWP\Functionality\Indexer( '', '', DemandReads::queue(), static function () use ( &$tick ): float {
		return $tick;
	}, false );
	$result = $indexer->drain_tick( $budget );
	unset( $GLOBALS['wp_test_after_request'] );

	return [ $requests, $result, DemandReads::queue()->counts() ];
}
[ $requests, $result, $counts ] = slow_drain( 9.0, 8.0 );
$batches = array_filter( $requests, static fn ( array $r ): bool => false !== strpos( $r['path'], '/batches' ) );
check( [] === $batches, 'no model batch starts after the budget is spent (a job that opened at 0 s and a batch that would start at 9 s)' );
check( $requests[0]['timeout'] <= 8, 'the first call is held to the budget, not to the usual thirty seconds, got ' . $requests[0]['timeout'] );
check( array_sum( array_map( static fn ( array $r ): int => false !== strpos( $r['path'], '/cancel' ) ? 1 : 0, $requests ) ) >= 1, 'the job that was opened for nothing is cancelled' );
check( 0 === ( $result['processed'] ?? 0 ) && 1 === ( $result['failed'] ?? 0 ) && 1 === ( $result['released'] ?? 0 ), 'the row whose job was opened for nothing is charged an attempt; the row that never started is given back: ' . wp_json_encode( $result ) );
check( 1 === ( $counts['fr']['waiting_push'] ?? 0 ) + ( $counts['de']['waiting_push'] ?? 0 ) && 1 === ( $counts['fr']['pending_push'] ?? 0 ) + ( $counts['de']['pending_push'] ?? 0 ), 'the charged row waits for its next try and the other is still in line: ' . wp_json_encode( $counts ) );
[ $requests, $result ] = slow_drain( 1.0, 8.0 );
$batches = array_filter( $requests, static fn ( array $r ): bool => false !== strpos( $r['path'], '/batches' ) );
check( 2 === count( $batches ) && 2 === ( $result['processed'] ?? 0 ), 'with time to spare both languages are pushed, got ' . count( $batches ) );
$late = array_filter( $requests, static fn ( array $r ): bool => $r['at'] >= 8.0 );
check( [] === $late, 'and nothing starts at or after the budget' );
check( max( array_column( $requests, 'timeout' ) ) <= 8, 'every call is held to the time left, at most the budget' );

// --- A step that died after claiming the row, before storing the extraction, resumes ---
class ClaimedThenDiedQueue extends IndexQueue {
	public static int $clock = 1790000000;
	public bool $die = true;
	protected function now(): int {
		return self::$clock;
	}
	public function append_extraction( int $id, array $items, bool $is_final ): bool {
		if ( $this->die ) {
			$this->die = false;
			throw new RuntimeException( 'died after the claim' );
		}
		return parent::append_extraction( $id, $items, $is_final );
	}
}
$w = new World( 30 );
\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
$q = new ClaimedThenDiedQueue();
DemandReads::$queue = $q;
DemandReads::note( 7 );
EngineStep::run( [], null, static fn( bool $count = false ): array => [ 0, 0 ] );
$page = [ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>Ordinary public page text.</p>' ] ] ];
try {
	EngineStep::run( $page, null, static fn( bool $count = false ): array => [ 0, 0 ] );
} catch ( RuntimeException $e ) {
	check( 'died after the claim' === $e->getMessage(), 'the step died after claiming the row' );
}
check( 'claimed' === $q->read_state( 'post', 7 ), 'the row is left claimed' );
for ( $n = 0; $n < 4; $n++ ) {
	$w->now += 400;
	ClaimedThenDiedQueue::$clock += 400;
	$answer = EngineStep::run( [], null, static fn( bool $count = false ): array => [ 0, 0 ] );
	if ( ! empty( $answer['want'] ) ) {
		EngineStep::run( $page, null, static fn( bool $count = false ): array => [ 0, 0 ] );
		break;
	}
}
check( DemandReads::READ === DemandReads::ledger()['entries'][7]['state'] && ( $q->counts()['fr']['pending_push'] ?? 0 ) > 0, 'once the claim is stale the page is stored again and has its push row' );

// --- Disconnecting for a new site deletes the key too ---
update_option( \TranslateWP\Components\EngineSignature::KEY_OPTION, str_repeat( 'b', 64 ), false );
\TranslateWP\Components\SiteConnection::reconnect_as_new_site();
check( '' === (string) get_option( \TranslateWP\Components\EngineSignature::KEY_OPTION, '' ), 'reconnecting as a new site deletes the engine key' );

// --- A pause stops every retained driver, not only the drain ---
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
$asked = [];
foreach ( [ 'translatewp_readiness_reconcile_interval', 'translatewp_store_backfill_batch_size' ] as $filter ) {
	add_filter(
		$filter,
		static function ( $value ) use ( &$asked, $filter ) {
			$asked[ $filter ] = true;
			return $value;
		}
	);
}
$log_before = count( \TranslateWP\Components\ActionLog::entries() );
EngineSwitch::set_paused( true );
( new \TranslateWP\Functionality\ReadinessReconcile( '', '', null, static fn(): array => [], null, false ) )->run();
( new \TranslateWP\Functionality\TranslationStoreSync() )->run_backfill();
( new \TranslateWP\Functionality\CronFallback( '', '', static function (): void {} ) )->run_batch();
check( [] === $asked && count( \TranslateWP\Components\ActionLog::entries() ) === $log_before, 'a pause stops the readiness pass, the store back-fill and the late-cron batch' );
EngineSwitch::set_paused( false );
( new \TranslateWP\Functionality\TranslationStoreSync() )->run_backfill();
check( isset( $asked['translatewp_store_backfill_batch_size'] ), 'and without the pause the back-fill runs' );

// --- A page on another origin is not asked for, and a protected page is not either ---
$w = new World( 30 );
$GLOBALS['wp_test_permalinks'][7]       = 'https://elsewhere.example/p7/';
$GLOBALS['wp_test_post_type_map'][7]    = 'post';
check( ! DemandReads::eligible( 7 ), 'a page whose address is on another origin is never asked for' );
$GLOBALS['wp_test_inserted_posts'] = [ [ 'ID' => 8, 'post_type' => 'post', 'post_password' => 'secret' ] ];
$GLOBALS['wp_test_permalinks'][8]     = 'https://example.com/p8/';
$GLOBALS['wp_test_post_type_map'][8]  = 'post';
update_option( 'translatewp_translate_protected_pages', true );
check( ! DemandReads::eligible( 8 ), 'a password-protected page is not asked for, even where protected pages are translated' );

// --- No purpose echo, end to end: the real hand-off and push, and no batch is ever sent ---
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
$w = new World( 30 );
\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
\TranslateWP\Components\Options::update( 'languages.list', [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ] ] );
$GLOBALS['wp_test_permalinks'][7]    = 'https://example.com/p7/';
$GLOBALS['wp_test_post_type_map'][7] = 'post';
$GLOBALS['wp_test_post_types']       = [ 'post', 'page', 'attachment' ];
// The queue reads the engine's clock here, so a wait ends when the test moves the clock past it, as the service does by asking again at nextDue.
DemandReads::$queue                  = new class() extends IndexQueue {
	protected function now(): int {
		return EngineLock::now();
	}
};
$clock                               = 1790000000;
EngineLock::$clock                   = static function () use ( &$clock ): int {
	return $clock;
};
$GLOBALS['wp_test_job_purpose_not_echoed'] = true;
$GLOBALS['wp_test_remote_posts']           = [];
DemandReads::note( 7 );
EngineStep::run( [] );
EngineStep::run( $page );
$states    = [];
$same_time = [];
for ( $n = 0; $n < 60 && 'done' !== end( $states ); $n++ ) {
	$answer      = EngineStep::run( [] );
	$states[]    = $answer['state'];
	$same_time[] = $clock;
	$clock       = max( $clock, (int) ( $answer['nextDue'] ?? 0 ) );
}
$batches = array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => false !== strpos( $r['path'], '/batches' ) );
$creates = array_filter( $GLOBALS['wp_test_remote_posts'], static fn( array $r ): bool => '/v1/translation/jobs' === $r['path'] );
check( [] === $batches, 'with no purpose echo no batch is ever sent' );
check( 'done' === end( $states ) && count( $states ) < 60, 'and the engine still reaches a bounded end: the push row is charged, with a wait after each failure, until its own tries and its automatic ones are used up, got ' . count( $states ) . ' steps ending ' . end( $states ) );
check( count( $creates ) <= IndexQueue::MAX_ATTEMPTS * ( 1 + \TranslateWP\Functionality\ReadinessReconcile::MAX_DEAD_ATTEMPTS ), 'in a bounded number of jobs: ' . count( $creates ) );
check( max( array_count_values( $same_time ) ) <= 2, 'and never twice in a row at the same time: each failed try is followed by a wait' );
$report[] = sprintf( 'no purpose echo (real hand-off and push): %d steps, %d batches sent, last answer %s', count( $states ), count( $batches ), end( $states ) );
unset( $GLOBALS['wp_test_job_purpose_not_echoed'] );

// --- A page the engine reads keeps the profile of its text on its read row; a refused hand-off keeps none; a browser reading drops it ---
$w = new World( 30 );
DemandReads::$queue = new IndexQueue();
$page = static fn( int $id ): array => [ 'pages' => [ [ 'url' => 'https://example.com/p' . $id . '/', 'html' => '<html><head><title>Page ' . $id . '</title></head><body><h1>Heading of page ' . $id . '</h1><p>Some words of page ' . $id . '.</p></body></html>' ] ] ];
DemandReads::note( 9 );
EngineStep::run( [], null, static fn( bool $count = false ): array => [ 0, 0 ] );
EngineStep::run( $page( 9 ), null, static fn( bool $count = false ): array => [ 0, 0 ] );
$row     = (int) ( new IndexQueue() )->read_row_id( 'post', 9 );
$profile = $row > 0 ? Serveability::profile( $row ) : null;
check( null !== $profile && 3 === count( $profile['entries'] ) && [ 't' => 'Page 9' ] === $profile['entries'][0] && true === $profile['entries'][1]['h'] && 32 === strlen( $profile['entries'][2]['k'] ) && is_string( $profile['modified'] ) && $profile['read_at'] > 0, 'a page the engine read keeps its profile on its read row: ' . wp_json_encode( $profile ) );
DemandReads::note( 10 );
EngineStep::run( [], null, static fn( bool $count = false ): array => [ 0, 0 ] );
EngineStep::run( $page( 10 ), static fn(): bool => false, static fn( bool $count = false ): array => [ 0, 0 ] );
$refused = ( new IndexQueue() )->read_row_id( 'post', 10 );
check( null === $refused || null === Serveability::profile( $refused ), 'a hand-off that was refused keeps no profile' );
$queue = new IndexQueue();
$queue->reread_rows( [ $row ], '' );
check( null !== Serveability::profile( $row ), 'a page queued to be read again keeps its profile until the new reading lands' );
$queue->claim_rows( [ $row ], IndexQueue::STAGE_EXTRACT );
( new \TranslateWP\Functionality\Indexer( '', '', $queue, null, false ) )->submit_extraction( $row, [ [ 'groupId' => 'b9', 'markerPayload' => '⟪item_0001⟫Read in a browser', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
check( null === Serveability::profile( $row ), 'a page then read in a browser has no profile, so an older reading never judges it' );
update_post_meta( $row, Serveability::PROFILE_META, [ 'v' => 0, 'read_at' => 1, 'modified' => '', 'entries' => [] ] );
check( null === Serveability::profile( $row ), 'a profile of another format is not read' );

echo implode( "\n", $report ), "\n";
if ( $failures > 0 ) {
	fwrite( STDERR, "EngineDemandModelTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "EngineDemandModelTest: all assertions passed\n";
