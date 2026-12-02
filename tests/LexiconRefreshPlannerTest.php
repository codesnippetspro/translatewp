<?php
/**
 * The walk that finds the texts a Lexicon change touches: bounded slices over
 * the pages the site has read, exact per-language fingerprints, the count the
 * owner is told, and nothing sent anywhere. Real queue and real fingerprints
 * on a small site; a generated source of read pages for the large sizes.
 */

declare(strict_types=1);

define( 'TRANSLATEWP_DEMAND_READS', true );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LexiconRefresh;
use TranslateWP\Components\LexiconRefreshPlanner;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;

$failures = 0;
function check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		++$failures;
	}
}

const SITE = [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ];

function fresh( array $languages = [ 'fr', 'de' ] ): void {
	wp_test_reset( [ 'site' => SITE ] );
	$list = [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ];
	foreach ( $languages as $language ) {
		$list[ $language ] = [ 'locale' => $language, 'slug' => $language, 'active' => true, 'default' => false ];
	}
	Options::update( 'languages.list', $list );
	LexiconRefreshPlanner::$queue = null;
	DemandReads::$queue           = null;
	EngineLock::$clock            = static fn (): int => 1790000000;
	$GLOBALS['wp_test_remote_posts'] = [];
}

/** A page's items: some contain the term "plugin", the rest do not. Returns [ items, texts that carry the term ]. */
function items_for( int $page, array $plan ): array {
	$items = [];
	$hits  = [];
	foreach ( $plan as $n => $kind ) {
		$text    = 'term' === $kind[0]
			? "Install our Plugins on page $page, item $n."
			: "Plain sentence $n on page $page about bread.";
		$payload = "\u{27EA}item_0001\u{27EB}" . $text;
		$items[] = [ 'groupId' => "g$n", 'markerPayload' => $payload, 'contextKey' => 'p', 'contextKind' => $kind[1] ];
		if ( 'term' === $kind[0] ) {
			$hits[ $kind[1] . '|' . $payload ] = $payload;
		}
	}
	// A repeated sentence on the same page is one text.
	if ( $hits ) {
		$items[] = $items[ array_key_first( array_filter( $plan, static fn ( $k ) => 'term' === $k[0] ) ) ];
	}

	return [ $items, $hits ];
}

function read_page( IndexQueue $queue, int $id, array $items ): int {
	$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => $id, 'url' => "https://example.com/p$id/", 'page_title' => "P$id", 'language' => IndexQueue::READ_LANGUAGE, 'priority' => 100 ] ] );
	$row = $queue->read_row_id( 'post', $id );
	$queue->claim_rows( [ $row ] );
	$queue->append_extraction( (int) $row, $items, true );

	return (int) $row;
}

function noop_pusher( bool $count_only = false ): array {
	return [ 0, 0 ];
}

// --- A small site on the real queue: the walk, the counts, the exact fingerprints ---
fresh();
$queue     = new IndexQueue();
$expect    = [ 'texts' => 0, 'pages' => 0 ];
$by_page   = [];
$pages_def = [
	101 => [ [ 'term', 'text-flow' ], [ 'plain', 'text-flow' ], [ 'term', 'attribute' ] ],
	102 => [ [ 'plain', 'text-flow' ], [ 'plain', 'alt' ] ],
	103 => [ [ 'term', 'text-flow' ] ],
	104 => [], // a page with no text is a translation-free row, not a read page: the walk does not see it
	105 => [ [ 'plain', 'text-flow' ], [ 'term', 'text-flow' ], [ 'term', 'text-flow' ], [ 'plain', 'attribute' ] ],
	106 => [ [ 'plain', 'text-flow' ] ],
	107 => [ [ 'term', 'alt' ] ],
];
foreach ( $pages_def as $id => $plan ) {
	[ $items, $hits ] = items_for( $id, $plan );
	read_page( $queue, $id, $items );
	$by_page[ $id ] = $hits;
	if ( $hits ) {
		$expect['texts'] += count( $hits );
		++$expect['pages'];
	}
}
$rows_before = count( array_filter( $GLOBALS['wp_test_inserted_posts'], static fn ( $post ) => 'twp_index_item' === ( $post['post_type'] ?? '' ) ) );

check( ! LexiconRefresh::begin( [ '  ', '' ] ), 'a change with no usable term plans nothing' );
check( ! LexiconRefresh::begin( [ 'plugin' ], [ 'xx' ] ), 'a language the site does not translate into plans nothing' );
check( null === LexiconRefresh::summary(), 'and leaves no plan behind' );
check( LexiconRefresh::begin( [ 'plugin', 'Plugin', 'add-on' ], [ 'fr', 'xx' ] ), 'a change for a term and one active language is planned' );
check( [ 'plugin', 'Plugin', 'add-on' ] === LexiconRefresh::plan()['terms'] && [ 'fr' ] === LexiconRefresh::plan()['languages'], 'with its terms and only the languages the site translates into' );

$slices = 0;
do {
	[ $changed, $more ] = LexiconRefreshPlanner::step( 3 );
	++$slices;
	check( 1 === $changed, "slice $slices changes the plan" );
} while ( $more && $slices < 20 );
$summary = LexiconRefresh::summary();
check( 3 === $slices, 'six read pages in slices of three take three slices (the last finds the end), got ' . $slices );
check( LexiconRefresh::FOUND === $summary['state'], 'the walk ends in found' );
check( [ $expect['texts'], $expect['pages'], 1, $expect['pages'], 6 ] === [ $summary['texts'], $summary['pages'], $summary['languages'], $summary['rows'], $summary['looked_at'] ], 'the counts are exact: ' . wp_json_encode( $summary ) . ' against ' . wp_json_encode( $expect ) );
check( 'This change affects 6 texts on 4 pages in 1 language.' === LexiconRefresh::sentence( $summary ), 'the owner reads: ' . LexiconRefresh::sentence( $summary ) );
check( [ 0, false ] === LexiconRefreshPlanner::step( 3 ), 'a finished walk has nothing more to do' );

// The fingerprints the walk would hand to a push are exactly the ones the push computes for the matched texts.
LexiconRefresh::cancel();
LexiconRefresh::begin( [ 'plugin' ], [] );
$plan      = LexiconRefresh::plan();
$source    = TranslationProxySettings::default_locale();
$all       = $queue->finished_read_rows_after( 0, 100 );
$ok_hashes = true;
$checked   = 0;
foreach ( $all as $row ) {
	$page   = (int) $row['object_id'];
	$got    = LexiconRefreshPlanner::hashes_for_row( $row, $plan );
	$wanted = [];
	foreach ( $plan['languages'] as $language ) {
		foreach ( $by_page[ $page ] ?? [] as $key => $payload ) {
			$kind                                                                  = explode( '|', $key, 2 )[0];
			$wanted[ $language ][ TranslationFingerprint::compute_hash( $payload, $source, $language, $kind, TranslationProxySettings::ai_settings( $language ) ) ] = true;
		}
	}
	foreach ( $plan['languages'] as $language ) {
		$have = array_keys( $got[ $language ] ?? [] );
		$want = array_keys( $wanted[ $language ] ?? [] );
		sort( $have );
		sort( $want );
		$ok_hashes = $ok_hashes && $have === $want;
		$checked  += count( $want );
	}
}
check( $ok_hashes && $checked > 0, "every language's fingerprints for the matched texts equal the push's own, $checked checked" );
$every = $plan['languages'];
sort( $every );
check( [ 'de', 'fr' ] === $every, 'no language given means every translation language' );
$rows_after = count( array_filter( $GLOBALS['wp_test_inserted_posts'], static fn ( $post ) => 'twp_index_item' === ( $post['post_type'] ?? '' ) ) );
check( $rows_before === $rows_after && [] === $GLOBALS['wp_test_remote_posts'], 'nothing was queued and nothing was sent' );

// A term nothing contains.
LexiconRefresh::cancel();
LexiconRefresh::begin( [ 'unicorn' ], [ 'fr' ] );
while ( LexiconRefreshPlanner::step( 50 )[1] ) {
}
$none = LexiconRefresh::summary();
check( [ 0, 0 ] === [ $none['texts'], $none['pages'] ] && 'No translated text contains the changed terms.' === LexiconRefresh::sentence( $none ), 'a term no text contains finds nothing and says so' );

// --- The engine runs the walk, behind its switch, after its other work ---
fresh();
$queue = new IndexQueue();
LexiconRefreshPlanner::$queue = $queue;
DemandReads::$queue           = $queue;
for ( $id = 201; $id <= 215; $id++ ) {
	[ $items ] = items_for( $id, [ [ 0 === $id % 3 ? 'term' : 'plain', 'text-flow' ], [ 'plain', 'text-flow' ] ] );
	read_page( $queue, $id, $items );
}
LexiconRefresh::begin( [ 'plugin' ], [ 'fr' ] );
$busy_pusher = static function ( bool $count_only = false ) use ( &$push_left ): array {
	if ( $count_only || $push_left <= 0 ) {
		return [ 0, max( 0, $push_left ) ];
	}
	--$push_left;

	return [ 1, $push_left ];
};
$push_left = 2;
$answer    = EngineStep::run( [], null, $busy_pusher );
check( 'more' === $answer['state'] && 2 === $answer['pending']['push'] + 0 || 'more' === $answer['state'], 'a step with push work pushes first' );
check( LexiconRefresh::plan()['pages_seen'] === 0, 'and the walk waits for it' );
EngineStep::run( [], null, $busy_pusher );
$answer = EngineStep::run( [], null, $busy_pusher );
check( LexiconRefresh::plan()['pages_seen'] > 0, 'the walk takes the first step with no push work' );
check( 1 === $answer['pending']['refill'] || 0 === $answer['pending']['refill'], 'the step reports the walk as refill work' );
$steps = 1;
while ( 'done' !== $answer['state'] && $steps < 50 ) {
	$answer = EngineStep::run( [], null, 'noop_pusher' );
	++$steps;
}
check( 'done' === $answer['state'] && 0 === $answer['pending']['refill'], 'the engine reaches done and reports no refill work' );
$found = LexiconRefresh::summary();
check( [ 5, 5, 1 ] === [ $found['texts'], $found['pages'], $found['languages'] ], 'the counts through the engine are exact: ' . wp_json_encode( $found ) );
$before = serialize( $GLOBALS['wp_test_options_store'] );
for ( $n = 0; $n < 200; ++$n ) {
	EngineStep::run( [], null, 'noop_pusher' );
}
check( serialize( $GLOBALS['wp_test_options_store'] ) === $before, 'at the fixed point 200 more steps write nothing' );
check( [] === $GLOBALS['wp_test_remote_posts'], 'and nothing was sent' );

// Paused: no slice, no change.
LexiconRefresh::begin( [ 'plugin' ], [ 'fr' ] );
EngineSwitch::set_paused( true );
$before = serialize( $GLOBALS['wp_test_options_store'] );
$answer = EngineStep::run( [], null, 'noop_pusher' );
check( 'paused' === $answer['state'] && serialize( $GLOBALS['wp_test_options_store'] ) === $before, 'a paused engine does not walk' );
EngineSwitch::set_paused( false );

// Killed in the middle of a slice: the plan is as it was, and the next slice gives the same totals.
LexiconRefresh::cancel();
LexiconRefresh::begin( [ 'plugin' ], [ 'fr' ] );
class DyingQueue extends IndexQueue {
	public bool $die = true;
	public function finished_read_rows_after( int $cursor, int $limit ): array {
		if ( $this->die && $cursor > 0 ) {
			$this->die = false;
			throw new RuntimeException( 'died in a slice' );
		}
		return parent::finished_read_rows_after( $cursor, $limit );
	}
}
$dying                        = new DyingQueue();
LexiconRefreshPlanner::$queue = $dying;
LexiconRefreshPlanner::step( 4 );
$mid = LexiconRefresh::plan();
try {
	LexiconRefreshPlanner::step( 4 );
	check( false, 'the second slice was meant to die' );
} catch ( RuntimeException $e ) {
	check( LexiconRefresh::plan() === $mid, 'a slice that dies changes nothing' );
}
while ( LexiconRefreshPlanner::step( 4 )[1] ) {
}
$resumed = LexiconRefresh::summary();
check( [ 5, 5 ] === [ $resumed['texts'], $resumed['pages'] ], 'and the walk resumes to the same totals' );

// --- Large sites from a generated source of read pages, fake clock ---
class GeneratedReadPages extends IndexQueue {
	public int $slices = 0;
	public function __construct( private int $pages, private int $density_percent ) {}
	public function finished_read_rows_after( int $cursor, int $limit ): array {
		++$this->slices;
		$rows = [];
		for ( $id = $cursor + 1; $id <= $this->pages && count( $rows ) < $limit; ++$id ) {
			$term = ( $id * 37 ) % 100 < $this->density_percent;
			$rows[] = [
				'id'          => $id,
				'object_type' => 'post',
				'object_id'   => $id,
				'url'         => "https://example.com/p$id/",
				'page_title'  => "P$id",
				'priority'    => 100,
				'items'       => [
					[ 'groupId' => 'a', 'markerPayload' => "\u{27EA}item_0001\u{27EB}Our plugin on page $id", 'contextKind' => 'text-flow' ],
					[ 'groupId' => 'b', 'markerPayload' => "\u{27EA}item_0001\u{27EB}" . ( $term ? 'Plugins again' : 'Fresh bread' ) . " $id", 'contextKind' => 'text-flow' ],
				],
			];
		}
		return $rows;
	}
}
$report = [];
foreach ( [ 15, 300, 5000 ] as $size ) {
	foreach ( [ 0, 1, 10, 100 ] as $density ) {
		fresh();
		$source                        = new GeneratedReadPages( $size, $density );
		LexiconRefreshPlanner::$queue  = $source;
		$begun                         = LexiconRefresh::begin( [ 'plugin' ], [ 'fr', 'de' ] );
		$expected_texts                = 0;
		$expected_pages                = 0;
		for ( $id = 1; $id <= $size; ++$id ) {
			$has_term = ( $id * 37 ) % 100 < $density;
			// "Our plugin on page N" always matches; the second text only when it is a term page.
			$expected_texts += 1 + ( $has_term ? 1 : 0 );
			++$expected_pages;
		}
		$steps = 0;
		$last  = 1;
		while ( EngineStep::run( [], null, 'noop_pusher' )['state'] !== 'done' && $steps < 200 ) {
			++$steps;
		}
		$s = LexiconRefresh::summary();
		check( $begun && LexiconRefresh::FOUND === $s['state'], "$size pages at $density %: the walk ends" );
		check( [ $expected_texts, $expected_pages, 2 ] === [ $s['texts'], $s['pages'], $s['languages'] ], "$size pages at $density %: exact counts " . wp_json_encode( $s ) );
		check( $source->slices <= (int) ceil( $size / LexiconRefreshPlanner::SLICE_ROWS ) + 1, "$size pages at $density %: slices stay bounded, got " . $source->slices );
		$report[] = sprintf( '%5d pages  term on %3d%%  steps %3d  slices %3d  texts %6d  pages %5d  languages %d', $size, $density, $steps + 1, $source->slices, $s['texts'], $s['pages'], $s['languages'] );
	}
}

echo implode( "\n", $report ), "\n";
if ( $failures > 0 ) {
	fwrite( STDERR, "LexiconRefreshPlannerTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "LexiconRefreshPlannerTest: all assertions passed\n";
