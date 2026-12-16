<?php

declare(strict_types=1);

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\EngineStep;
use TranslateWP\Components\EngineSwitch;
use TranslateWP\Components\FillCursor;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\PageExclusion;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function fc_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const FC_SETTINGS = [
	'noindex'              => [
		'perPost'    => true,
		'blogPublic' => false,
	],
	'finishedCountsFailed' => true,
];

/** A connected site with $languages besides English and pages id => modified GMT, all of type page. */
function fc_site( array $languages, array $pages, bool $fill = true ): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ] ] );
	$list = [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ] ];
	foreach ( $languages as $language ) {
		$list[ $language ] = [ 'locale' => $language, 'slug' => $language, 'active' => true, 'default' => false ];
	}
	Options::update( 'languages.list', $list );
	$GLOBALS['wp_test_fill_pages'] = [];
	foreach ( $pages as $id => $modified ) {
		$GLOBALS['wp_test_fill_pages'][ $id ] = [ 'page', $modified ];
		$GLOBALS['wp_test_permalinks'][ $id ] = 'https://example.com/p' . $id . '/';
	}
	EngineLock::$clock = static fn(): int => 1800000000;
	EngineSwitch::called();
	update_option( IndexQueue::ROW_KEYS_OPTION, IndexQueue::ROW_KEYS_DONE );
	$GLOBALS['wp_test_permalink_cold'] = [];
	$GLOBALS['wp_test_permalink_cost'] = 0;
	$queue              = new IndexQueue();
	DemandReads::$queue = $queue;
	if ( $fill ) {
		FillCursor::observe( FC_SETTINGS );
	}

	return $queue;
}

function fc_indexer( IndexQueue $queue ): Indexer {
	return new Indexer( '', '', $queue, null, false );
}

/** Ids of the pages whose read row waits to be read for the fill, in queue order. */
function fc_fill_reads(): array {
	$ids = [];
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] ?? [] as $post ) {
		$meta = (array) ( $post['meta_input'] ?? [] );
		if ( 'fill' === ( $meta['_twp_translate_on_read'] ?? '' ) && IndexQueue::STAGE_EXTRACT === ( $meta['_twp_stage'] ?? '' ) ) {
			$ids[] = (int) $meta['_twp_object_id'];
		}
	}

	return $ids;
}

/** The fill's push rows as "page:language" => priority. */
function fc_fill_pushes(): array {
	$rows = [];
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] ?? [] as $post ) {
		$meta = (array) ( $post['meta_input'] ?? [] );
		if ( 'fill' === ( $meta['_twp_purpose'] ?? '' ) && IndexQueue::STAGE_PUSH === ( $meta['_twp_stage'] ?? '' ) ) {
			$rows[ $meta['_twp_object_id'] . ':' . $meta['_twp_language'] ] = (int) $meta['_twp_priority'];
		}
	}
	ksort( $rows );

	return $rows;
}

/** Reads page $id as the engine would: its read row is claimed and given an extraction, and the fill fans it out. */
function fc_read( IndexQueue $queue, int $id ): void {
	$read = (int) $queue->read_row_id( get_post_type( $id ), $id );
	$queue->claim_rows( [ $read ], IndexQueue::STAGE_EXTRACT );
	$queue->append_extraction( $read, [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Public text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
	fc_indexer( $queue )->translate_reread_page( $read );
}

function fc_pass(): array {
	return (array) ( get_option( FillCursor::OPTION, [] )['pass'] ?? [] );
}

// --- Switching: the service's settings turn fill on, false turns it off, anything else changes nothing ---
fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ], false );
fc_check( ! FillCursor::on(), 'fill is off until the service offers it' );
fc_check( 0 === FillCursor::step( new IndexQueue(), fc_indexer( new IndexQueue() ) ) && [] === fc_fill_reads(), 'while off the cursor queues nothing' );
FillCursor::observe( FC_SETTINGS );
fc_check( FillCursor::on(), 'the service settings switch fill on' );
FillCursor::observe( null );
FillCursor::observe( 'yes' );
fc_check( FillCursor::on(), 'a missing or malformed value leaves fill as it was' );
FillCursor::observe( false );
fc_check( ! FillCursor::on(), 'false switches fill off' );
FillCursor::observe(
	[
		'noindex'              => [ 'blogPublic' => true ],
		'finishedCountsFailed' => false,
	]
);
fc_check(
	[
		'noindex_per_post'       => true,
		'noindex_blog_public'    => true,
		'finished_counts_failed' => false,
	] === FillCursor::settings(),
	'the settings are kept as sent, with the defaults for what is missing: ' . wp_json_encode( FillCursor::settings() )
);

// --- The step endpoint passes the signed body's fill on ---
fc_site( [ 'fr' ], [], false );
$call = static fn ( string $body ) => ( new \TranslateWP\Functionality\Endpoints\Background() )->step( new WP_REST_Request( 'POST', '/step', [], [], $body ) );
$call( '{"fill":' . wp_json_encode( FC_SETTINGS ) . '}' );
fc_check( FillCursor::on(), 'a step that carries fill settings switches fill on' );
$call( '{}' );
fc_check( FillCursor::on(), 'a step without fill leaves it on' );
$call( '{"fill":false}' );
fc_check( ! FillCursor::on(), 'a step with fill false switches it off' );

// --- Fill switched off: queued fill work waits, is not read, pushed or counted as due, and resumes when fill is back ---
$queue = fc_site( [ 'fr' ], [ 91 => '2026-12-01 10:00:00', 92 => '2026-12-01 09:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_read( $queue, 91 );
DemandReads::admit_rereads( DemandReads::ledger( true ), 3 );
fc_check( [ 92 ] === array_keys( DemandReads::ledger( true )['entries'] ), 'precondition: the fill page waits in the demand ledger' );
FillCursor::observe( false );
fc_check( in_array( Indexer::FILL_PURPOSE, $queue->held_purposes(), true ), 'with fill off its push rows are held' );
fc_check( [] === $queue->claim_batch( IndexQueue::STAGE_PUSH, 10 ), 'and none is claimed for pushing' );
DemandReads::admit_rereads( DemandReads::ledger( true ), 3 );
fc_check( [] === DemandReads::ledger( true )['entries'], 'its pages are not read: ' . wp_json_encode( DemandReads::ledger( true )['entries'] ) );
$answer = EngineStep::run();
fc_check( 'done' === $answer['state'] && 0 === $answer['pending']['read'] && 0 === $answer['pending']['push'], 'and the step has nothing due: ' . wp_json_encode( $answer ) );
fc_check( [ '91:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes() && [ 92 ] === fc_fill_reads(), 'the fill work is kept: ' . wp_json_encode( [ fc_fill_pushes(), fc_fill_reads() ] ) );
FillCursor::observe( FC_SETTINGS );
fc_check( ! in_array( Indexer::FILL_PURPOSE, $queue->held_purposes(), true ) && 1 === count( $queue->claim_batch( IndexQueue::STAGE_PUSH, 10 ) ), 'fill back on: its work goes again' );

// --- A site whose target language runs on its own key gets no fill ---
fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ] );
add_filter( 'translatewp_quota_handoff_providers', static fn ( $providers, $language ) => 'fr' === $language ? [ [ 'provider' => 'openai' ] ] : $providers, 10, 2 );
fc_check( ! FillCursor::on(), 'a target language on the site\'s own key turns fill off' );
fc_check( 0 === FillCursor::step( DemandReads::$queue, fc_indexer( DemandReads::$queue ) ) && [] === fc_fill_reads(), 'nothing is queued on an own-key site' );

// --- The walk goes from the most recently modified page down and queues each eligible page for reading ---
$queue = fc_site(
	[ 'fr', 'de' ],
	[
		11 => '2026-12-01 10:00:00',
		12 => '2026-12-03 10:00:00',
		13 => '2026-12-02 10:00:00',
		14 => '2026-12-02 10:00:00',
		15 => '2026-12-04 10:00:00',
		16 => '2026-12-05 10:00:00',
		17 => '2026-12-06 10:00:00',
	]
);
$GLOBALS['wp_test_post_statuses'][15]                      = 'draft';
$GLOBALS['wp_test_lexicon_meta'][16]['_yoast_wpseo_meta-robots-noindex'] = '1';
$GLOBALS['wp_test_lexicon_meta'][17]['rank_math_robots']   = [ 'index', 'noindex' ];
fc_check( 8 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'four eligible pages in two languages: eight page-languages queued' );
fc_check( [ 12, 14, 13, 11 ] === fc_fill_reads(), 'pages are queued newest first, ties by the higher id first; drafts and per-page noindex skipped: ' . wp_json_encode( fc_fill_reads() ) );
$pass = fc_pass();
fc_check( true === $pass['walked'] && [ 'de', 'fr' ] === $pass['languages'] && 6 === $pass['pages'], 'fewer pages than a walk takes: the pass is walked, over the languages it started with: ' . wp_json_encode( $pass ) );
$priority = (int) get_post_meta( (int) $queue->read_row_id( 'page', 12 ), '_twp_priority', true );
fc_check( Indexer::PRIORITY_FILL === $priority, 'a fill read waits behind every other kind of work, got priority ' . $priority );
fc_check( ! FillCursor::walking() && 0 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'a walked pass queues nothing more' );

// --- Read pages are translated as fill work, behind every other kind of work ---
fc_read( $queue, 12 );
fc_check( [ '12:de' => Indexer::PRIORITY_FILL, '12:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), 'a fill read fans out into fill rows in every language: ' . wp_json_encode( fc_fill_pushes() ) );

// --- Fill rows reach the service as fill jobs, and a background hold holds them too ---
$GLOBALS['wp_test_remote_posts'] = [];
EngineStep::default_pusher( false, 8.0 );
$jobs = array_values( array_filter( $GLOBALS['wp_test_remote_posts'] ?? [], static fn ( array $r ): bool => '/v1/translation/jobs' === $r['path'] ) );
fc_check( $jobs && array_unique( array_map( static fn ( array $job ): string => (string) ( $job['body']['purpose'] ?? '' ), $jobs ) ) === [ 'fill' ], 'fill rows open fill jobs: ' . wp_json_encode( array_column( $jobs, 'body' ) ) );
fc_read( $queue, 14 );
$queue->hold_background( time() + 600 );
fc_check( [] === $queue->claim_batch( IndexQueue::STAGE_PUSH, 10 ), 'a background hold holds the fill rows' );
fc_check( in_array( Indexer::FILL_PURPOSE, $queue->held_purposes(), true ), 'fill is among the held purposes while background work is held' );

// --- Engine reads take background pages before fill pages ---
$queue = fc_site( [ 'fr' ], [ 61 => '2026-12-01 10:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => 62, 'url' => 'https://example.com/p62/', 'page_title' => 'P', 'priority' => 100 ] ] );
$queue->reread_for_rewarm( 'page', 62, 'https://example.com/p62/', 'P', 0, Indexer::BACKGROUND_PURPOSE );
DemandReads::admit_rereads( DemandReads::ledger( true ), 1 );
fc_check( [ 62 ] === array_keys( DemandReads::ledger( true )['entries'] ), 'with one slot the background page is admitted first: ' . wp_json_encode( array_keys( DemandReads::ledger( true )['entries'] ) ) );
DemandReads::admit_rereads( DemandReads::ledger( true ), 2 );
fc_check( [ 61, 62 ] === array_values( array_map( 'intval', array_keys( DemandReads::ledger( true )['entries'] ) ) ) || [ 62, 61 ] === array_values( array_map( 'intval', array_keys( DemandReads::ledger( true )['entries'] ) ) ), 'a free slot takes the fill page: ' . wp_json_encode( array_keys( DemandReads::ledger( true )['entries'] ) ) );

// --- Through the engine: the service reads a fill page and the step fans it out as fill work ---
$queue = fc_site( [ 'fr' ], [ 71 => '2026-12-01 10:00:00' ] );
EngineStep::run();
$answer = EngineStep::run();
fc_check( [ [ 'url' => 'https://example.com/p71/' ] ] === ( $answer['want'] ?? [] ), 'the step asks the service to read the fill page: ' . wp_json_encode( $answer ) );
EngineStep::run( [ 'pages' => [ [ 'url' => 'https://example.com/p71/', 'error' => '', 'html' => '<html><body><main><p>A paragraph of public text that the fill translates.</p></main></body></html>' ] ] ] );
fc_check( [ '71:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), 'the page the service read is translated as fill work: ' . wp_json_encode( fc_fill_pushes() ) );

// --- A new target language starts a new pass ---
$queue = fc_site( [ 'fr' ], [ 81 => '2026-12-01 10:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
$before = fc_pass();
fc_check( true === $before['walked'], 'precondition: the pass is walked' );
Options::update( 'languages.list', Options::get( 'languages.list', [] ) + [ 'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ] ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( $before['id'] + 1 === fc_pass()['id'] && [ 'fr', 'it' ] === fc_pass()['languages'], 'a new target language starts a new pass: ' . wp_json_encode( fc_pass() ) );

// --- Blog-wide noindex counts only when the service says so ---
$queue = fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ] );
update_option( 'blog_public', '0' );
fc_check( 1 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'with blog_public off and the setting off, the page is filled' );
FillCursor::observe( [ 'noindex' => [ 'blogPublic' => true ] ] + FC_SETTINGS );
$queue = fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ], false );
update_option( 'blog_public', '0' );
FillCursor::observe( [ 'noindex' => [ 'perPost' => true, 'blogPublic' => true ] ] + FC_SETTINGS );
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'with the blog-wide setting on, a site hidden from search fills nothing' );
$queue = fc_site( [ 'fr' ], [ 16 => '2026-12-01 10:00:00' ], false );
$GLOBALS['wp_test_lexicon_meta'][16]['_yoast_wpseo_meta-robots-noindex'] = '1';
FillCursor::observe( [ 'noindex' => [ 'perPost' => false, 'blogPublic' => false ] ] + FC_SETTINGS );
fc_check( 1 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'with the per-page setting off, a page marked noindex is filled' );

// --- The frontier: never more than 200 page-languages queued, and the walk resumes where it stopped ---
$pages = [];
for ( $id = 101; $id <= 112; $id++ ) {
	$pages[ $id ] = sprintf( '2026-12-%02d 10:00:00', 30 - ( $id - 101 ) );
}
$languages = [];
foreach ( range( 1, 30 ) as $n ) {
	$languages[] = 'l' . $n;
}
$queue = fc_site( $languages, $pages );
fc_check( 180 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'thirty languages: six pages fit under the frontier' );
fc_check( range( 101, 106 ) === fc_fill_reads(), 'the six newest pages are queued: ' . wp_json_encode( fc_fill_reads() ) );
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ) && FillCursor::walking(), 'a full frontier queues nothing more and the pass is not walked' );
foreach ( range( 101, 102 ) as $id ) {
	fc_read( $queue, $id );
}
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'translations still waiting count toward the frontier' );
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
	if ( 'fill' === ( $post['meta_input']['_twp_purpose'] ?? '' ) ) {
		$queue->claim_rows( [ (int) $post['ID'] ] );
		$queue->complete( (int) $post['ID'] );
	}
}
fc_check( 60 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'two pages done: room for two more' );
fc_check( range( 103, 108 ) === fc_fill_reads(), 'the walk resumes after the sixth page, none repeated or skipped: ' . wp_json_encode( fc_fill_reads() ) );

// --- A language is reported complete only when its fill pass is walked and its fill work is finished ---
function fc_finish( IndexQueue $queue ): void {
	foreach ( fc_fill_reads() as $id ) {
		fc_read( $queue, $id );
	}
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( 'fill' === ( $post['meta_input']['_twp_purpose'] ?? '' ) && IndexQueue::STATUS_PENDING === ( $post['meta_input']['_twp_status'] ?? '' ) ) {
			$queue->claim_rows( [ (int) $post['ID'] ] );
			$queue->complete( (int) $post['ID'] );
		}
	}
}
function fc_reported( IndexQueue $queue ): array {
	$GLOBALS['wp_test_remote_posts'] = [];
	$report = new ReflectionMethod( Indexer::class, 'report_completed_languages' );
	$report->setAccessible( true );
	$report->invoke( fc_indexer( $queue ), $queue->counts() );
	$languages = [];
	foreach ( $GLOBALS['wp_test_remote_posts'] as $post ) {
		if ( '/v1/site/index-complete' === $post['path'] ) {
			$languages[] = (string) ( $post['body']['language'] ?? '' );
		}
	}
	sort( $languages );

	return $languages;
}
$queue = fc_site( $languages, $pages );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_finish( $queue );
fc_check( false === fc_pass()['walked'] && [] === fc_reported( $queue ), 'a drained frontier with pages left to walk is not complete' );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( true === fc_pass()['walked'], 'precondition: the pass is walked' );
$reported = fc_reported( $queue );
fc_check( [] === $reported, 'walked, but fill reads still wait: not complete, got ' . wp_json_encode( $reported ) );
fc_finish( $queue );
$expected = $languages;
sort( $expected );
fc_check( $expected === fc_reported( $queue ), 'walked and every fill row finished: every language is reported' );
fc_check( [] === fc_reported( $queue ), 'and only once' );

$queue = fc_site( [ 'fr' ], [ 51 => '2026-12-01 10:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_finish( $queue );
Options::update( 'languages.list', Options::get( 'languages.list', [] ) + [ 'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ] ] );
$queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 52, 'url' => 'https://example.com/p52/', 'page_title' => 'P', 'language' => 'it', 'priority' => 100, 'payload' => '[{"groupId":"g","markerPayload":"x"}]' ] );
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
	if ( 'it' === ( $post['meta_input']['_twp_language'] ?? '' ) ) {
		$queue->claim_rows( [ (int) $post['ID'] ] );
		$queue->complete( (int) $post['ID'] );
	}
}
fc_check( [ 'fr' ] === fc_reported( $queue ), 'a language added after the walk waits for its own pass: ' . wp_json_encode( fc_reported( $queue ) ) );

$queue = fc_site( [ 'fr' ], [ 53 => '2026-12-01 10:00:00', 54 => '2026-12-01 09:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_finish( $queue );
$dead = $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 55, 'url' => 'https://example.com/p55/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'purpose' => 'fill', 'payload' => '[{"groupId":"g","markerPayload":"x"}]' ] );
for ( $attempt = 0; $attempt < IndexQueue::MAX_ATTEMPTS; $attempt++ ) {
	delete_post_meta( (int) $dead, '_twp_held_until' );
	$queue->claim_rows( [ (int) $dead ] );
	$queue->fail( (int) $dead, 'job_create_failed' );
}
FillCursor::observe( [ 'finishedCountsFailed' => false ] + FC_SETTINGS );
fc_check( [] === fc_reported( $queue ), 'with failed pages not counted as finished, a failed page holds the report' );
FillCursor::observe( FC_SETTINGS );
fc_check( [ 'fr' ] === fc_reported( $queue ), 'with failed pages counted, the language is reported' );

$queue = fc_site( [ 'fr' ], [ 56 => '2026-12-01 10:00:00' ], false );
$done  = $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 56, 'url' => 'https://example.com/p56/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'payload' => '[{"groupId":"g","markerPayload":"x"}]' ] );
$queue->claim_rows( [ (int) $done ] );
$queue->complete( (int) $done );
fc_check( [ 'fr' ] === fc_reported( $queue ), 'a site without fill reports as before' );

// --- Fill waits while other work is pending, so it never takes the place of a higher reason ---
$queue = fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ] );
$queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 50, 'url' => 'https://example.com/p50/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'purpose' => Indexer::BACKGROUND_PURPOSE, 'payload' => '[]' ] );
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads(), 'pending background work: the fill waits' );
$queue = fc_site( [ 'fr' ], [ 11 => '2026-12-01 10:00:00' ] );
$queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 50, 'url' => 'https://example.com/p50/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'payload' => '[]' ] );
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'pending asked-for work: the fill waits' );

// --- A page already read is fanned out only into the missing languages; a changed one is read again ---
$queue = fc_site( [ 'fr', 'de' ], [ 21 => '2026-12-01 10:00:00', 22 => '2026-12-01 09:00:00' ], false );
foreach ( [ 21, 22 ] as $id ) {
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'P', 'priority' => 100 ] ] );
	$read = (int) $queue->read_row_id( 'page', $id );
	$queue->claim_rows( [ $read ], IndexQueue::STAGE_EXTRACT );
	$queue->append_extraction( $read, [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
}
$done = $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => 21, 'url' => 'https://example.com/p21/', 'page_title' => 'P', 'language' => 'fr', 'priority' => 100, 'payload' => '[]' ] );
$queue->claim_rows( [ $done ] );
$queue->complete( $done );
update_post_meta( (int) $queue->read_row_id( 'page', 22 ), '_twp_updated_at', strtotime( '2026-12-01 08:00:00 UTC' ) );
foreach ( [ 21 ] as $id ) {
	update_post_meta( (int) $queue->read_row_id( 'page', $id ), '_twp_updated_at', strtotime( '2026-12-01 11:00:00 UTC' ) );
}
FillCursor::observe( FC_SETTINGS );
fc_check( 3 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'one missing language of a fresh page and both languages of a changed page' );
fc_check( [ '21:de' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), 'the fresh page gets a fill row only where it has none: ' . wp_json_encode( fc_fill_pushes() ) );
fc_check( [ 22 ] === fc_fill_reads(), 'the changed page is read again for the fill' );

// --- A change of languages starts a new pass; so does a page changed after a walked pass ---
$queue = fc_site( [ 'fr' ], [ 31 => '2026-12-01 10:00:00' ] );
FillCursor::step( $queue, fc_indexer( $queue ) );
$first = fc_pass();
fc_check( true === $first['walked'], 'precondition: the first pass is walked' );
$GLOBALS['wp_test_fill_pages'][32] = [ 'page', gmdate( 'Y-m-d H:i:s', 1800000000 + 60 ) ];
$GLOBALS['wp_test_permalinks'][32] = 'https://example.com/p32/';
fc_read( $queue, 31 );
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
	if ( 'fill' === ( $post['meta_input']['_twp_purpose'] ?? '' ) ) {
		$queue->claim_rows( [ (int) $post['ID'] ] );
		$queue->complete( (int) $post['ID'] );
	}
}
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( $first['id'] + 1 === fc_pass()['id'] && [ 32 ] === fc_fill_reads(), 'a page changed after the walk starts a new pass that reads it: ' . wp_json_encode( fc_pass() ) );
Options::update( 'languages.list', Options::get( 'languages.list', [] ) + [ 'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ] ] );
$before = fc_pass()['id'];
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( $before + 1 === fc_pass()['id'] && [ 'fr', 'it' ] === fc_pass()['languages'], 'a new target language starts a new pass: ' . wp_json_encode( fc_pass() ) );

// --- A language change takes back the fill reads not yet read, so the frontier holds for the new languages ---
$queue = fc_site( [ 'fr' ], fc_pages( 40, 400 ) );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( 40 === count( fc_fill_reads() ), 'precondition: forty pages wait to be read in one language' );
DemandReads::admit_rereads( DemandReads::ledger( true ), 3 );
Options::update( 'languages.list', Options::get( 'languages.list', [] ) + array_combine( array_slice( $languages, 0, 9 ), array_map( static fn ( string $code ): array => [ 'locale' => $code, 'slug' => $code, 'active' => true, 'default' => false ], array_slice( $languages, 0, 9 ) ) ) );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( 20 === count( fc_fill_reads() ), 'ten languages: the reads are taken back and twenty pages queued again, got ' . count( fc_fill_reads() ) );
fc_check( [] === array_filter( DemandReads::ledger( true )['entries'], static fn ( array $entry ): bool => ! empty( $entry['reread_id'] ) && ! in_array( (int) $entry['reread_id'], array_map( 'intval', array_column( array_filter( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ], static fn ( array $post ): bool => true ), 'ID' ) ), true ) ), 'no ledger entry points at a removed read' );
fc_finish( $queue );
fc_check( count( fc_fill_pushes() ) <= FillCursor::FRONTIER_MAX, 'once they are read, the fill rows stay within the frontier: ' . count( fc_fill_pushes() ) );

// --- A failed source read holds the report when failed pages do not count as finished ---
foreach ( [ true, false ] as $failed_counts ) {
	$queue = fc_site( [ 'fr' ], [ 41 => '2026-12-01 10:00:00', 42 => '2026-12-01 09:00:00' ] );
	FillCursor::observe( array_replace( FC_SETTINGS, [ 'finishedCountsFailed' => $failed_counts ] ) );
	FillCursor::step( $queue, fc_indexer( $queue ) );
	fc_read( $queue, 41 );
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
		if ( 'fill' === ( $post['meta_input']['_twp_purpose'] ?? '' ) ) {
			$queue->claim_rows( [ (int) $post['ID'] ] );
			$queue->complete( (int) $post['ID'] );
		}
	}
	$queue->fail_engine_extract( (int) $queue->read_row_id( 'page', 42 ), [ 'attempts' => 3, 'reason' => 'read_failed' ] );
	fc_check( $failed_counts !== FillCursor::holds_completion( $queue, 'fr', $queue->counts()['fr'] ), "a dead source read with failures counted: $failed_counts" );
	fc_check( ( $failed_counts ? [ 'fr' ] : [] ) === fc_reported( $queue ), "and the report follows it, failures counted: $failed_counts" );
}

// --- Before the queue's rows all carry their names, the fill waits: a read made by an earlier version is not read again ---
$queue = fc_site( [ 'fr', 'de' ], [ 51 => '2026-12-01 10:00:00' ], false );
$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => 51, 'url' => 'https://example.com/p51/', 'page_title' => 'P', 'priority' => 100 ] ] );
$legacy = (int) $queue->read_row_id( 'page', 51 );
$queue->claim_rows( [ $legacy ], IndexQueue::STAGE_EXTRACT );
$queue->append_extraction( $legacy, [ [ 'groupId' => 'legacy-51', 'markerPayload' => '⟪item_0001⟫Text 51', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
update_post_meta( $legacy, '_twp_updated_at', strtotime( '2026-12-30 00:00:00 UTC' ) );
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $index => $post ) {
	if ( (int) $post['ID'] === $legacy ) {
		$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][ $index ]['post_name'] = '';
	}
}
delete_option( IndexQueue::ROW_KEYS_OPTION );
FillCursor::observe( FC_SETTINGS );
fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads() && [] === fc_fill_pushes(), 'unnamed rows left: the fill waits' );
fc_check( FillCursor::walking(), 'and still has its pages to walk' );
$queue->name_unnamed_rows( 5 );
fc_check( IndexQueue::row_keys_complete(), 'precondition: the rows are named' );
fc_check( 2 === FillCursor::step( $queue, fc_indexer( $queue ) ), 'then the read made earlier is used' );
fc_check( [] === fc_fill_reads() && [ '51:de' => Indexer::PRIORITY_FILL, '51:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), 'no second read; its languages are filled from it: ' . wp_json_encode( [ fc_fill_reads(), fc_fill_pushes() ] ) );

// --- A read an earlier version named as unmatched is renamed and used, whether that version finished naming or not ---
foreach ( [ 'finished' => '1', 'unfinished' => null ] as $earlier => $flag ) {
	$queue = fc_site( [ 'fr', 'de' ], [ 52 => '2026-12-01 10:00:00' ], false );
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => 52, 'url' => 'https://example.com/p52/', 'page_title' => 'P', 'priority' => 100 ] ] );
	$legacy = (int) $queue->read_row_id( 'page', 52 );
	$queue->claim_rows( [ $legacy ], IndexQueue::STAGE_EXTRACT );
	$queue->append_extraction( $legacy, [ [ 'groupId' => 'legacy-52', 'markerPayload' => '⟪item_0001⟫Text 52', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
	update_post_meta( $legacy, '_twp_updated_at', strtotime( '2026-12-30 00:00:00 UTC' ) );
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $index => $post ) {
		if ( (int) $post['ID'] === $legacy ) {
			$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][ $index ]['post_name'] = 'twpq-unmatched-' . $legacy;
		}
	}
	null === $flag ? delete_option( IndexQueue::ROW_KEYS_OPTION ) : update_option( IndexQueue::ROW_KEYS_OPTION, $flag );
	FillCursor::observe( FC_SETTINGS );
	fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads(), "$earlier naming by an earlier version: the fill waits" );
	$queue->name_unnamed_rows( 5 );
	fc_check( IndexQueue::row_keys_complete() && $legacy === (int) $queue->read_row_id( 'page', 52 ), "$earlier naming by an earlier version: the read is found by its name" );
	fc_check( 2 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads() && [ '52:de' => Indexer::PRIORITY_FILL, '52:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), "$earlier naming by an earlier version: no second read: " . wp_json_encode( [ fc_fill_reads(), fc_fill_pushes() ] ) );
}

// --- A row whose rename fails is renamed on the next pass before naming finishes, and its read is used ---
foreach ( [ 'blank' => '', 'unmatched' => 'twpq-unmatched-' ] as $earlier => $name ) {
	$queue = fc_site( [ 'fr', 'de' ], [ 53 => '2026-12-01 10:00:00' ], false );
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => 53, 'url' => 'https://example.com/p53/', 'page_title' => 'P', 'priority' => 100 ] ] );
	$legacy = (int) $queue->read_row_id( 'page', 53 );
	$queue->claim_rows( [ $legacy ], IndexQueue::STAGE_EXTRACT );
	$queue->append_extraction( $legacy, [ [ 'groupId' => 'legacy-53', 'markerPayload' => '⟪item_0001⟫Text 53', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
	update_post_meta( $legacy, '_twp_updated_at', strtotime( '2026-12-30 00:00:00 UTC' ) );
	foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $index => $post ) {
		if ( (int) $post['ID'] === $legacy ) {
			$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][ $index ]['post_name'] = '' === $name ? '' : $name . $legacy;
		}
	}
	delete_option( IndexQueue::ROW_KEYS_OPTION );
	FillCursor::observe( FC_SETTINGS );
	$GLOBALS['wp_test_fail_post_updates'] = [ $legacy ];
	fc_check( 0 === $queue->name_unnamed_rows( 5 ) && ! IndexQueue::row_keys_complete(), "$earlier name, rename failed: nothing is counted as named and naming is not finished" );
	fc_check( 0 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads(), "$earlier name, rename failed: the fill waits" );
	$queue->name_unnamed_rows( 5 );
	fc_check( IndexQueue::row_keys_complete() && $legacy === (int) $queue->read_row_id( 'page', 53 ), "$earlier name, rename failed: the next pass renames it and naming finishes" );
	fc_check( 2 === FillCursor::step( $queue, fc_indexer( $queue ) ) && [] === fc_fill_reads() && [ '53:de' => Indexer::PRIORITY_FILL, '53:fr' => Indexer::PRIORITY_FILL ] === fc_fill_pushes(), "$earlier name, rename failed: its read is used, no second read: " . wp_json_encode( [ fc_fill_reads(), fc_fill_pushes() ] ) );
}

// --- A step keeps within its query limit when permalinks cost queries, and the walk resumes where it stopped ---
$queue = fc_site( [ 'fr' ], fc_pages( 120, 500 ) );
$GLOBALS['wp_test_permalink_cost'] = 3;
$first = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
fc_check( $first <= FillCursor::MAX_QUERIES, "one step stays within the query limit: $first calls" );
$walked = count( fc_fill_reads() );
fc_check( $walked > 0 && $walked < 120 && false === fc_pass()['walked'], "it stops part way: $walked pages" );
for ( $step = 0; $step < 20 && ! fc_pass()['walked']; $step++ ) {
	$calls = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
	fc_check( $calls <= FillCursor::MAX_QUERIES, "every step stays within the query limit: $calls calls" );
	foreach ( fc_fill_reads() as $id ) {
		fc_read( $queue, $id );
	}
}
$read_pages = [];
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $post ) {
	if ( '' === ( $post['meta_input']['_twp_language'] ?? null ) ) {
		$read_pages[] = (int) $post['meta_input']['_twp_object_id'];
	}
}
sort( $read_pages );
fc_check( range( 500, 619 ) === $read_pages, 'every page is read exactly once across the steps: ' . count( $read_pages ) . ' reads, ' . count( array_unique( $read_pages ) ) . ' pages' );

$queue = fc_site( [ 'fr' ], fc_pages( 120, 700 ) );
$GLOBALS['wp_test_after_option_read'][ IndexQueue::ROW_KEYS_OPTION ] = static function (): void {
	for ( $call = 0; $call < 40; $call++ ) {
		wp_test_db_call();
	}
};
$calls = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
fc_check( $calls <= FillCursor::MAX_QUERIES, "queries before the walk count against the step's limit: $calls calls" );
FillCursor::step( $queue, fc_indexer( $queue ) );
fc_check( count( fc_fill_reads() ) > 0, 'and the next step walks: ' . count( fc_fill_reads() ) . ' reads' );
$GLOBALS['wp_test_permalink_cost'] = 0;

// --- A slice costs the same few database calls however many pages it queues ---
function fc_calls( callable $run ): int {
	$before = (int) ( $GLOBALS['wp_test_db_calls'] ?? 0 );
	$run();

	return (int) ( $GLOBALS['wp_test_db_calls'] ?? 0 ) - $before;
}
function fc_pages( int $count, int $first = 300 ): array {
	$pages = [];
	for ( $id = $first; $id < $first + $count; $id++ ) {
		$pages[ $id ] = sprintf( '2026-11-%02d 10:00:00', 1 + ( $id % 28 ) );
	}

	return $pages;
}
$queue = fc_site( [ 'fr', 'de' ], fc_pages( 5 ) );
$small = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
fc_check( 5 === count( fc_fill_reads() ), 'five new pages are queued' );
$queue = fc_site( [ 'fr', 'de' ], fc_pages( 19 ) );
$large = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
fc_check( 19 === count( fc_fill_reads() ), 'nineteen new pages are queued' );
fc_check( $small === $large, "a slice of 19 new pages costs what a slice of 5 does: $small and $large calls" );

$queue = fc_site( [ 'fr', 'de' ], fc_pages( 19 ), false );
foreach ( range( 306, 318 ) as $id ) {
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $id, 'url' => 'https://example.com/p' . $id . '/', 'page_title' => 'P', 'priority' => 100 ] ] );
	$read = (int) $queue->read_row_id( 'page', $id );
	$queue->claim_rows( [ $read ], IndexQueue::STAGE_EXTRACT );
	$queue->append_extraction( $read, [ [ 'groupId' => 'g' . $id, 'markerPayload' => '⟪item_0001⟫Text ' . $id, 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ], true );
	update_post_meta( $read, '_twp_updated_at', $id <= 311 ? strtotime( '2026-10-01 00:00:00 UTC' ) : strtotime( '2026-12-30 00:00:00 UTC' ) );
}
$dead = (int) $queue->read_row_id( 'page', 318 );
update_post_meta( $dead, '_twp_status', IndexQueue::STATUS_DEAD );
update_post_meta( $dead, '_twp_stage', IndexQueue::STAGE_EXTRACT );
FillCursor::observe( FC_SETTINGS );
$mixed = fc_calls( static fn () => FillCursor::step( $queue, fc_indexer( $queue ) ) );
fc_check( $mixed <= $small + FillCursor::SLICE_WRITE_QUERIES, "a slice of new, changed and read pages stays within the slice bound: $mixed calls against $small for new pages only" );
$reads = fc_fill_reads();
sort( $reads );
fc_check( array_merge( range( 300, 311 ), [ 318 ] ) === $reads, 'new, changed and dead pages are read for the fill: ' . wp_json_encode( $reads ) );
$pushes = fc_fill_pushes();
fc_check( 12 === count( $pushes ) && [ Indexer::PRIORITY_FILL ] === array_values( array_unique( $pushes ) ), 'the six read pages get fill rows in both languages: ' . wp_json_encode( $pushes ) );

// --- The engine step runs the walk when it has nothing else to do and reports it as refill work ---
$queue = fc_site( [ 'fr' ], [ 41 => '2026-12-01 10:00:00' ] );
$answer = EngineStep::run();
fc_check( [ 41 ] === fc_fill_reads(), 'an idle engine step walks the fill: ' . wp_json_encode( fc_fill_reads() ) . ' ' . wp_json_encode( $answer ) );
fc_check( 'more' === $answer['state'], 'with a fill read waiting the step asks to be called again: ' . wp_json_encode( $answer ) );
$drafts = [];
for ( $id = 201; $id <= 700; $id++ ) {
	$drafts[ $id ] = '2026-12-01 10:00:00';
}
$queue = fc_site( [ 'fr' ], $drafts );
foreach ( array_keys( $drafts ) as $id ) {
	$GLOBALS['wp_test_lexicon_meta'][ $id ]['_yoast_wpseo_meta-robots-noindex'] = '1';
}
$answer = EngineStep::run();
fc_check( 1 === $answer['pending']['refill'] && 'more' === $answer['state'] && ! isset( $answer['nextDue'] ), 'a walk that queued nothing but has pages left asks to be called again: ' . wp_json_encode( $answer ) );
$queue = fc_site( [ 'fr' ], [], true );
$GLOBALS['wp_test_fill_pages'] = [];
$answer = EngineStep::run();
fc_check( 0 === $answer['pending']['refill'] && 'done' === $answer['state'], 'nothing left to walk: no refill and done: ' . wp_json_encode( $answer ) );

$queue   = fc_site( [ 'it', 'es' ], [] );
$indexer = fc_indexer( $queue );
$pages   = [];
foreach ( [ 'page', 'post' ] as $type ) {
	$id = wp_insert_post( [ 'post_type' => $type, 'post_status' => 'publish' ] );
	$pages[ $type ] = $id;
	$GLOBALS['wp_test_fill_pages'][ $id ] = [ $type, '2026-12-01 10:00:00' ];
	$GLOBALS['wp_test_post_type_map'][ $id ] = $type;
}
$coverage = static function ( int $es, int $it, bool $running, string $step, int $total = 2 ) use ( $indexer ): void {
	$fill = $indexer->status()['fill'] ?? null;
	fc_check( [ 'pages' => $total, 'ready' => [ 'es' => $es, 'it' => $it ], 'running' => $running ] === $fill, $step . ': ' . wp_json_encode( $fill ) );
};
$coverage( 0, 0, true, 'published pages before discovery' );
FillCursor::step( $queue, $indexer );
fc_check( ! empty( fc_pass()['walked'] ), 'the walk has ended with reads outstanding' );
$coverage( 0, 0, true, 'reads keep the pass running' );
foreach ( $pages as $id ) {
	fc_read( $queue, $id );
}
$coverage( 0, 0, true, 'untranslated pushes keep the pass running' );
$finish = static function ( array $ids ) use ( $queue ): void {
	$queue->claim_rows( $ids, IndexQueue::STAGE_PUSH );
	foreach ( $ids as $id ) {
		$queue->complete( $id );
	}
	$queue->mark_translated( $ids );
};
$pushes = $queue->list_rows();
$last   = array_column( array_filter( $pushes, static fn ( $row ) => 'page' === $row['object_type'] && 'it' === $row['language'] ), 'id' );
$finish( array_values( array_diff( array_column( $pushes, 'id' ), $last ) ) );
$finish( [
	$queue->enqueue_push( [ 'object_type' => 'not_found', 'object_id' => -1, 'language' => 'it', 'priority' => 100, 'payload' => '[]' ] ),
	$queue->enqueue_push( [ 'object_type' => 'miss', 'object_id' => $pages['page'], 'language' => 'it', 'priority' => 100, 'payload' => '[]' ] ),
] );
$coverage( 2, 1, true, 'one result outstanding despite the 404 and a visitor translation' );
$finish( $last );
$coverage( 2, 2, false, 'finished pass keeps published counts' );
fc_check( $indexer->status()['fill'] === fc_indexer( $queue )->status()['fill'], 'refresh preserves finished coverage' );

$edit = [];
foreach ( [ 'it', 'es' ] as $language ) {
	$edit[] = $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => $pages['page'], 'language' => $language, 'priority' => 100, 'payload' => '[]' ] );
}
$coverage( 1, 1, false, 'editing a page is not another fill pass' );
$finish( $edit );
$coverage( 2, 2, false, 'edited page ready again' );

$page    = $pages['page'];
$indexed = $indexer->status()['languages'];
$yoast   = '_yoast_wpseo_meta-robots-noindex';
$robots  = 'rank_math_robots';
wp_update_post( [ 'ID' => $page, 'post_password' => 'restricted' ] );
$coverage( 1, 1, false, 'protected pages and their stale translations are omitted', 1 );
Options::update( 'translations.settings', [ PageExclusion::PROTECTED_SETTING => true ] );
$coverage( 1, 1, false, 'allowing protected translations does not add them to fill', 1 );
update_post_meta( $page, PageExclusion::META_KEY, '1' );
update_post_meta( $page, $yoast, '1' );
update_post_meta( $page, $robots, [ 'nofollow', 'noindex' ] );
$coverage( 1, 1, false, 'overlapping exclusions remove one page only', 1 );
wp_update_post( [ 'ID' => $page, 'post_password' => '' ] );
update_post_meta( $page, $yoast, '2' );
update_post_meta( $page, $robots, [ 'index', 'nofollow' ] );
$coverage( 1, 1, false, 'editor exclusion alone removes a translated page', 1 );
update_post_meta( $page, PageExclusion::META_KEY, '0' );
update_post_meta( $pages['post'], PageExclusion::META_KEY, '' );
$coverage( 2, 2, false, 'cleared exclusions and index flags restore coverage' );
update_post_meta( $page, $yoast, '1' );
$coverage( 1, 1, false, 'Yoast noindex removes a translated page', 1 );
update_post_meta( $pages['post'], $robots, [ 'nofollow', 'noindex' ] );
$coverage( 0, 0, false, 'Rank Math noindex also removes the post', 0 );
update_option( 'blog_public', '0' );
FillCursor::observe( [ 'noindex' => [ 'perPost' => false, 'blogPublic' => false ] ] );
$coverage( 2, 2, false, 'both noindex checks disabled' );
update_post_meta( $page, PageExclusion::META_KEY, '1' );
$coverage( 1, 1, false, 'editor exclusion still applies with noindex off', 1 );
FillCursor::observe( [ 'noindex' => [ 'perPost' => false, 'blogPublic' => true ] ] );
$coverage( 0, 0, false, 'site hidden from search with site-wide check enabled', 0 );
update_option( 'blog_public', '1' );
$coverage( 1, 1, false, 'visible site resumes per-page counting', 1 );
FillCursor::observe( false );
$status = $indexer->status();
fc_check( null === $status['fill'] && $indexed === $status['languages'], 'without fill the original indexed counts remain unchanged' );
delete_post_meta( $page, PageExclusion::META_KEY );
delete_post_meta( $page, $yoast );
delete_post_meta( $pages['post'], $robots );
FillCursor::observe( FC_SETTINGS );

$extra   = $queue->list_rows();
$extra[] = [ 'translated' => true ] + $pushes[0];
foreach ( [ [ 'page', $pages['post'] ], [ 'page', 99999 ] ] as [ $type, $id ] ) {
	$extra[] = [ 'object_type' => $type, 'object_id' => $id, 'language' => 'es', 'translated' => true ];
}
$extra[] = [ 'object_type' => 'page', 'object_id' => $pages['page'], 'language' => 'fr', 'translated' => true ];
fc_check( $indexer->status()['fill'] === FillCursor::coverage( $queue, $extra ), 'duplicates, visitor results, the 404, stale IDs, wrong types and inactive targets add nothing' );
wp_update_post( [ 'ID' => $page, 'post_status' => 'draft', 'post_password' => 'restricted' ] );
update_post_meta( $page, PageExclusion::META_KEY, '1' );
$fill = $indexer->status()['fill'];
fc_check( 1 === $fill['pages'] && [ 'es' => 1, 'it' => 1 ] === $fill['ready'], 'unpublishing removes the page from both counts' );
Options::update( 'languages.list', Options::get( 'languages.list' ) + [ 'fr' => [ 'locale' => 'fr', 'active' => true ] ] );
$fill = $indexer->status()['fill'];
fc_check( $fill['running'] && [ 'es' => 1, 'fr' => 0, 'it' => 1 ] === $fill['ready'], 'new target starts at zero and needs a new pass' );
FillCursor::observe( false );
fc_check( null === $indexer->status()['fill'], 'disabled fill leaves indexed readiness alone' );
fc_check( null === fc_indexer( fc_site( [], [] ) )->status()['fill'], 'no coverage without a target language' );

$queue   = fc_site( [ 'it', 'es', 'fr', 'de' ], [] );
$indexer = fc_indexer( $queue );
Options::update( 'translations.settings', [ PageExclusion::PROTECTED_SETTING => true ] );
$protected = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'restricted' ] );
$GLOBALS['wp_test_fill_pages'][ $protected ] = [ 'page', '2026-12-01 10:00:00' ];
wp_insert_post( [ 'post_type' => 'attachment', 'post_status' => 'publish', 'post_password' => 'restricted' ] );
wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'private', 'post_password' => 'restricted' ] );
$empty = [ 'pages' => 0, 'ready' => [ 'de' => 0, 'es' => 0, 'fr' => 0, 'it' => 0 ], 'running' => true ];
fc_check( $empty === $indexer->status()['fill'], 'only a protected page before discovery' );
fc_check( 0 === FillCursor::step( $queue, $indexer ) && ! fc_fill_reads(), 'the protected page is never queued for fill' );
$empty['running'] = false;
fc_check( $empty === $indexer->status()['fill'], 'no missing translations after skipping the protected page' );

if ( $failures > 0 ) {
	fwrite( STDERR, "FillCursorTest failed with $failures assertion(s)\n" );
	exit( 1 );
}

echo "FillCursorTest passed\n";
