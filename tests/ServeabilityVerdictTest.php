<?php
/**
 * The readiness pass records, per page and language, whether a crawler would be
 * served the translation, from the page's stored profile and the crawler's rule.
 *
 * @package TranslateWP
 */

declare(strict_types=1);

use TranslateWP\Components\FillCursor;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\ReadinessBudget;
use TranslateWP\Components\Serveability;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\ReadinessReconcile;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

define( 'TRANSLATEWP_DEMAND_READS', true );
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function sv_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const SV_TEXTS = [ 'Contact', 'Some words on the page', 'Another line of text', 'A third paragraph here', 'And one more sentence', 'A long paragraph that carries most of the characters on this page, so that one short text missing elsewhere stays well under the share the crawler tolerates.', 'Yes' ];

/** A site with French and German, one read page with a stored profile, and a push row per language. */
function sv_site(): array {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token', 'connection_status' => 'connected' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$page                                      = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_post_type_map']          = [ $page => 'page' ];
	$GLOBALS['wp_test_permalinks'][ $page ]    = 'https://example.com/contact/';
	$queue = new IndexQueue();
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/contact/', 'priority' => 1 ] ] );
	$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
	$items   = array_map( static fn ( int $n, string $text ): array => [ 'groupId' => 'g' . $n, 'markerPayload' => '⟪item_0001⟫' . $text, 'contextKind' => 'text-flow' ], array_keys( SV_TEXTS ), SV_TEXTS );
	$queue->append_extraction( (int) $claimed[0]['id'], $items, true );
	Serveability::record_profile( $page, '<h1>' . SV_TEXTS[0] . '</h1><p>' . implode( '</p><p>', array_slice( SV_TEXTS, 1 ) ) . '</p>' );
	$push = [];
	foreach ( [ 'fr', 'de' ] as $locale ) {
		$push[ $locale ] = (int) $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/contact/', 'page_title' => 'Contact', 'priority' => 1, 'language' => $locale, 'payload' => wp_json_encode( [ [ 'groupId' => 'g0' ] ] ) ] );
	}
	TranslationStore::flush_read_cache();

	return [ $page, (int) $claimed[0]['id'], $push ];
}

/** The service's cache: French holds every text but one short one, German only the heading; $fail makes German's answer an error. */
function sv_lookup( bool $fail = false, ?array &$asked = null ): callable {
	return static function ( string $locale, array $hashes ) use ( $fail, &$asked ) {
		$asked[] = $locale;
		if ( $fail && 'de' === $locale ) {
			return new WP_Error( 'down', 'down' );
		}
		$found = [];
		foreach ( SV_TEXTS as $n => $text ) {
			$hash = TranslationFingerprint::compute_hash( '⟪item_0001⟫' . $text, TranslationProxySettings::default_locale(), $locale, 'text-flow', TranslationProxySettings::ai_settings( $locale ) );
			if ( in_array( $hash, $hashes, true ) && ( ( 'fr' === $locale && 'Yes' !== $text ) || 0 === $n ) ) {
				$found[ $hash ] = '⟪item_0001⟫' . strtoupper( $locale ) . ' ' . $text;
			}
		}
		return $found;
	};
}

const SV_FILL = [ 'noindex' => [ 'perPost' => true, 'blogPublic' => false ], 'finishedCountsFailed' => true ];

// Fill off: nothing is judged.
[ $page, $read, $push ] = sv_site();
sv_check( 0 === Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() ) && '' === get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ), 'with fill off no page is judged' );

// Fill on: French is served, German is withdrawn with the rule that decided it.
FillCursor::observe( SV_FILL );
sv_check( FillCursor::on_since() > 0, 'turning fill on records when' );
sv_check( 2 === Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() ), 'both languages of the page are judged' );
sv_check( '' === get_post_meta( $push['fr'], Serveability::WITHDRAWN_META, true ) && (int) get_post_meta( $push['fr'], Serveability::CHECKED_META, true ) > 0, 'French, missing one short text, is served: no record, only when it was checked' );
$record = explode( '|', (string) get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ) );
sv_check( 3 === count( $record ) && (int) $record[1] > 0 && in_array( $record[2], [ 'nodes', 'share' ], true ) && Serveability::profile( $read )['modified'] === $record[0], 'German is withdrawn, with the profile\'s page date, when and the rule: ' . implode( '|', $record ) );

// Judged again only when something changed, or after a day.
$asked = [];
sv_check( 0 === Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup( false, $asked ) ) && [] === $asked, 'a page judged since its last reading is not looked up again' );
update_post_meta( $push['de'], Serveability::CHECKED_META, time() - Serveability::RECHECK_SECONDS );
sv_check( 1 === Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() ), 'after a day it is judged again' );

// A failed lookup never records a withdrawal.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( false );
FillCursor::observe( SV_FILL );
Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup( true ) );
sv_check( '' === get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ) && '' === get_post_meta( $push['de'], Serveability::CHECKED_META, true ), 'a German answer that failed is not taken as missing text: nothing is recorded' );
sv_check( (int) get_post_meta( $push['fr'], Serveability::CHECKED_META, true ) > 0, 'while French is judged as usual' );

// A page whose language was just translated is judged first, whatever the walk's place; a spent budget judges nothing.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( false );
FillCursor::observe( SV_FILL );
update_option( Serveability::CURSOR_OPTION, $read + 1000, false );
sv_check( 1 === Serveability::refresh( new ReadinessBudget( 30 ), [ $push['de'] ], sv_lookup() ) && '' !== get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ), 'a row just translated is judged before the walk' );
sv_check( 0 === (int) get_option( Serveability::CURSOR_OPTION ), 'a walk with nothing after its place starts over' );
update_post_meta( $push['fr'], Serveability::CHECKED_META, 0 );
sv_check( 0 === Serveability::refresh( new ReadinessBudget( 0 ), [ $push['fr'] ], sv_lookup() ), 'a spent budget judges nothing' );

// German becomes complete: the withdrawal goes.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( false );
FillCursor::observe( SV_FILL );
update_post_meta( $push['de'], Serveability::WITHDRAWN_META, 'x|1|nodes' );
$complete = static fn ( string $locale, array $hashes ): array => array_fill_keys( $hashes, '⟪item_0001⟫DE' );
Serveability::refresh( new ReadinessBudget( 30 ), [ $push['de'] ], $complete );
sv_check( '' === get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ), 'a page that is now served has its withdrawal removed' );

// Counts per language: withdrawn, listed and not yet judged, counted at most hourly, about the page as it is now.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( SV_FILL );
FillCursor::observe( SV_FILL );
FillCursor::observe( false );
FillCursor::observe( false );
FillCursor::observe( SV_FILL );
$logged = array_column( \TranslateWP\Components\ActionLog::entries(), 'message' );
sv_check( 2 === count( preg_grep( '/^Search listing: fill is on/', $logged ) ) && 1 === count( preg_grep( '/^Search listing: fill is off/', $logged ) ), 'each turn of fill is logged once: ' . wp_json_encode( $logged ) );
$other = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Other', 'post_status' => 'publish' ] );
Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() );
Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() );
$counts = Serveability::counts();
sv_check( null !== $counts && 2 === $counts['pages'], 'the published pages are counted: ' . wp_json_encode( $counts ) );
sv_check( [ 'withdrawn' => 0, 'listed' => 2, 'unknown' => 2 ] === ( $counts['languages']['de'] ?? null ), 'the first pass counts before it judges: ' . wp_json_encode( $counts ) );
update_option( Serveability::COUNTS_OPTION, [ 'at' => time() - Serveability::COUNTS_SECONDS ] + $counts, false );
Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() );
$gone  = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Gone', 'post_status' => 'trash' ] );
$ghost = (int) ( new IndexQueue() )->enqueue_push( [ 'object_type' => 'page', 'object_id' => $gone, 'url' => 'https://example.com/gone/', 'page_title' => 'Gone', 'priority' => 1, 'language' => 'de', 'payload' => wp_json_encode( [ [ 'groupId' => 'g0' ] ] ) ] );
update_post_meta( $ghost, Serveability::CHECKED_META, time() );
update_post_meta( $ghost, Serveability::WITHDRAWN_META, '|' . time() . '|nodes' );
update_option( Serveability::COUNTS_OPTION, [ 'at' => 0 ] + $counts, false );
Serveability::refresh( new ReadinessBudget( 0 ), [], sv_lookup() );
$counts = Serveability::counts();
sv_check( [ 'withdrawn' => 1, 'listed' => 1, 'unknown' => 1 ] === ( $counts['languages']['de'] ?? null ) && [ 'withdrawn' => 0, 'listed' => 2, 'unknown' => 1 ] === ( $counts['languages']['fr'] ?? null ), 'an hour later German counts one withdrawn and French none; a row of a page no longer published is not counted: ' . wp_json_encode( $counts ) );
$answer = \TranslateWP\Components\EngineStep::run( [], null, static fn ( bool $count = false ): array => [ 0, 0 ] );
sv_check( $counts['languages'] === ( $answer['listing'] ?? null ), 'the step answer carries the counts while fill is on: ' . wp_json_encode( $answer ) );
foreach ( $GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ] as $index => $post ) {
	if ( $page === (int) $post['ID'] ) {
		$GLOBALS[ wp_test_blog_store( 'wp_test_inserted_posts' ) ][ $index ]['post_modified_gmt'] = '2030-01-01 00:00:00';
	}
}
update_option( Serveability::COUNTS_OPTION, [ 'at' => 0 ] + $counts, false );
Serveability::refresh( new ReadinessBudget( 0 ), [], sv_lookup() );
sv_check( 0 === ( Serveability::counts()['languages']['de']['withdrawn'] ?? null ), 'a withdrawal about an earlier version of the page is not counted' );
FillCursor::observe( false );
$answer = \TranslateWP\Components\EngineStep::run( [], null, static fn ( bool $count = false ): array => [ 0, 0 ] );
sv_check( ! isset( $answer['listing'] ), 'with fill off the step answer carries no counts' );

// The scheduled readiness pass judges a page-language as it marks its row translated; the dashboard's reconcile does not.
function sv_finished_german(): array {
	[ $page, $read, $push ] = sv_site();
	FillCursor::observe( false );
	FillCursor::observe( SV_FILL );
	$queue = new IndexQueue();
	$queue->claim_batch( IndexQueue::STAGE_PUSH, 20 );
	$queue->remember_job( $push['de'], 'job-de' );
	$queue->complete( $push['de'] );
	$GLOBALS['wp_test_job_states'] = [ 'job-de' => 'done' ];
	update_option( Serveability::CURSOR_OPTION, $read + 1000, false );

	return [ $push, new ReadinessReconcile( 'translatewp', TRANSLATEWP_VERSION, new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ), sv_lookup(), null, false ) ];
}
[ $push, $reconcile ] = sv_finished_german();
$reconcile->reconcile( 0 );
sv_check( '' === get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ), 'the dashboard\'s reconcile judges nothing' );
[ $push, $reconcile ] = sv_finished_german();
$reconcile->run();
sv_check( '' !== get_post_meta( $push['de'], Serveability::WITHDRAWN_META, true ), 'the scheduled readiness pass records the verdict of the row it marked translated, before the walk' );

// A browser reading of the page drops its profile and the withdrawals judged from it: the page is listed again
// and stays listed when its language is translated, until the engine reads it again. A refused submission keeps both.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( SV_FILL );
Serveability::refresh( new ReadinessBudget( 30 ), [], sv_lookup() );
$objects = [ [ 'page', $page, (string) get_post_field( 'post_modified_gmt', $page ) ] ];
sv_check( [ $page => [ 'de' ] ] === Serveability::withdrawn( $objects, [ 'fr', 'de' ] ), 'the page starts withdrawn in German' );
$queue    = new IndexQueue();
$indexer  = new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue, null, false );
$browser  = [ [ 'groupId' => 'browser', 'markerPayload' => '⟪item_0001⟫Fresh browser reading', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ];
$refused  = $indexer->submit_extraction( $read, $browser, true );
sv_check( false === $refused && null !== Serveability::profile( $read ), 'a submission for a row not claimed for reading is refused and keeps the profile' );
sv_check( [ $page => [ 'de' ] ] === Serveability::withdrawn( $objects, [ 'fr', 'de' ] ), 'a refused submission keeps the withdrawal' );
$queue->reread_rows( [ $read ], '' );
$queue->claim_rows( [ $read ], IndexQueue::STAGE_EXTRACT );
sv_check( $indexer->submit_extraction( $read, $browser, true ) && null === Serveability::profile( $read ), 'the browser reading is stored and drops the profile' );
sv_check( [] === Serveability::withdrawn( $objects, [ 'fr', 'de' ] ), 'the browser reading lists the page again in German' );
Serveability::refresh( new ReadinessBudget( 30 ), [ $push['de'] ], static fn ( string $locale, array $hashes ): array => array_fill_keys( $hashes, '⟪item_0001⟫Translated' ) );
sv_check( [] === Serveability::withdrawn( $objects, [ 'fr', 'de' ] ), 'German stays listed when it is translated' );

// A lookup that spends the pass's time ends the pass before the next language; the next pass takes the page up again.
[ $page, $read, $push ] = sv_site();
FillCursor::observe( SV_FILL );
$now    = 0.0;
$calls  = [];
$lookup = sv_lookup();
$timed  = static function ( string $locale, array $hashes ) use ( &$now, &$calls, $lookup ) {
	$calls[] = $locale;
	$now    += 2.0;
	return $lookup( $locale, $hashes );
};
Serveability::refresh( new ReadinessBudget( 1.0, static function () use ( &$now ): float { return $now; } ), [], $timed );
sv_check( 1 === count( $calls ), 'no lookup starts after the pass\'s time is spent, got ' . wp_json_encode( $calls ) );
sv_check( (int) get_option( Serveability::CURSOR_OPTION, 0 ) < $read, 'the walk stays before the unfinished page' );
Serveability::refresh( new ReadinessBudget( 30 ), [], $timed );
sv_check( 2 === count( $calls ) && $calls[0] !== $calls[1], 'the next pass judges only the language left, got ' . wp_json_encode( $calls ) );
sv_check( [ $page => [ 'de' ] ] === Serveability::withdrawn( [ [ 'page', $page, (string) get_post_field( 'post_modified_gmt', $page ) ] ], [ 'fr', 'de' ] ), 'both languages end up judged' );

if ( $failures > 0 ) {
	fwrite( STDERR, "ServeabilityVerdictTest failed with $failures assertion(s)\n" );
	exit( 1 );
}
echo "ServeabilityVerdictTest passed\n";
