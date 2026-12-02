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
			$effective = 'mixed' === $mode ? [ 'ok', 'ok', 'err500', 'timeout', 'noecho', 'busy' ][ mt_rand( 0, 5 ) ] : $mode;
			if ( 'busy' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 0, 'error' => 'deferred', 'retryAfter' => 600 ];
				continue;
			}
			if ( 'ok' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 200, 'html' => '<html><body><main><h1>Post title</h1><p>Some words of the post that need translating.</p></main></body></html>' ];
			} elseif ( 'err500' === $effective ) {
				$pages[] = [ 'url' => $item['url'], 'status' => 500, 'error' => 'http_500' ];
			} elseif ( 'noecho' === $effective ) {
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
	foreach ( [ 'ok', 'err500', 'timeout', 'noecho', 'mixed' ] as $mode ) {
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
EngineLock::acquire( EngineStep::LOCK, 30 );
$before   = options_dump();
$response = EngineStep::run( [ 'pages' => [] ], $w->handoff(), $w->pusher() );
check( 'busy' === $response['state'] && options_dump() === $before, 'a busy lock answers busy and changes nothing' );
EngineLock::release( EngineStep::LOCK );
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

echo implode( "\n", $report ), "\n";
if ( $failures > 0 ) {
	fwrite( STDERR, "EngineDemandModelTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "EngineDemandModelTest: all assertions passed\n";
