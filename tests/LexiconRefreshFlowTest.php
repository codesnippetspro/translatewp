<?php

declare(strict_types=1);

define( 'TRANSLATEWP_DEMAND_READS', true );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\DemandReads;
use TranslateWP\Components\EngineLock;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LexiconRefresh;
use TranslateWP\Components\LexiconRefreshPlanner;
use TranslateWP\Components\Options;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;

$failures = 0;
function lr_check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		++$failures;
	}
}

const LR_MARK = "\u{27EA}item_0001\u{27EB}";

function lr_site(): IndexQueue {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	Options::update(
		'languages.list',
		[
			'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
			'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
			'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
		]
	);
	EngineLock::$clock               = static fn (): int => 1790000000;
	$queue                           = new IndexQueue();
	LexiconRefreshPlanner::$queue    = $queue;
	DemandReads::$queue              = $queue;
	$GLOBALS['wp_test_remote_posts'] = [];

	return $queue;
}

function lr_read( IndexQueue $queue, int $page, string $title, array $texts ): void {
	$id = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title ] );
	$GLOBALS['lr_pages'][ $page ] = $id;
	$queue->enqueue_read( [ [ 'object_type' => 'post', 'object_id' => $id, 'url' => "https://example.com/p$page/", 'page_title' => $title, 'language' => IndexQueue::READ_LANGUAGE, 'priority' => 100 ] ] );
	$row   = (int) $queue->read_row_id( 'post', $id );
	$items = [];
	foreach ( array_values( $texts ) as $n => $text ) {
		$items[] = [ 'groupId' => "g$id-$n", 'markerPayload' => LR_MARK . $text, 'contextKey' => 'p', 'contextKind' => 'text-flow' ];
	}
	$queue->claim_rows( [ $row ] );
	$queue->append_extraction( $row, $items, true );
}

function lr_hash( string $text, string $language, string $kind = 'text-flow' ): string {
	return TranslationFingerprint::compute_hash( LR_MARK . $text, TranslationProxySettings::default_locale(), $language, $kind, TranslationProxySettings::ai_settings( $language ) );
}

function lr_sorted( array $values ): array {
	sort( $values );

	return $values;
}

function lr_walk(): void {
	$guard = 0;
	while ( LexiconRefreshPlanner::step()[1] && ++$guard < 50 ) {
	}
}

function lr_sent_items(): array {
	$items = [];
	foreach ( $GLOBALS['wp_test_remote_posts'] as $post ) {
		if ( 1 === preg_match( '#/batches$#', (string) $post['path'] ) ) {
			foreach ( (array) ( $post['body']['items'] ?? [] ) as $item ) {
				$items[] = [ 'language' => (string) ( $post['language'] ?? '' ), 'hash' => (string) ( $item['cache']['hash'] ?? '' ), 'text' => (string) $item['markerPayload'], 'retranslate' => ! empty( $post['body']['retranslate'] ) ];
			}
		}
	}

	return $items;
}

$queue = lr_site();
lr_read( $queue, 1, 'Plugin guide', [ 'Install our plugin today.', 'Fresh bread.' ] );
lr_read( $queue, 2, 'Second', [ 'Install our plugin today.', 'Our plugins are fast.' ] );
lr_read( $queue, 3, 'Bakery', [ 'Fresh bread.' ] );
lr_read( $queue, 4, 'Team', [ 'The plugin team.' ] );
lr_read( $queue, 5, 'About', [ 'We bake.', 'We deliver.', 'We care.', 'We open early.' ] );
$GLOBALS['wp_test_corrected_fingerprints'] = [ 'fr' => [ lr_hash( 'The plugin team.', 'fr' ) ] ];

lr_check( LexiconRefresh::begin( [ 'plugin' ] ), 'a changed term proposes a refresh' );
lr_check( 'not_ready' === LexiconRefresh::confirm( LexiconRefresh::plan()['id'] ), 'a proposal still being counted cannot be confirmed' );
lr_walk();
$summary = LexiconRefresh::summary()['plan'];
lr_check( [ 'found', 4, 3, 2, 7 ] === [ $summary['state'], $summary['texts'], $summary['pages'], $summary['languages'], $summary['translations'] ], 'four texts on three pages in two languages, seven translations (the corrected one left out): ' . wp_json_encode( $summary ) );
lr_check( 'This change affects 4 texts on 3 pages in 2 languages.' === $summary['sentence'], 'the owner reads: ' . $summary['sentence'] );
lr_check( [] === array_filter( $GLOBALS['wp_test_remote_posts'], static fn ( $p ) => false !== strpos( (string) $p['path'], '/translation/' ) ), 'counting sent nothing to translate' );

$shown = $summary['id'];
lr_check( LexiconRefresh::begin( [ 'bread' ], [ 'fr' ] ), 'another change proposes again' );
lr_check( [ 'plugin', 'bread' ] === LexiconRefresh::plan()['terms'] && [ 'de', 'fr' ] === LexiconRefresh::plan()['languages'], 'with both changes\' terms and languages: ' . wp_json_encode( LexiconRefresh::plan()['languages'] ) );
lr_walk();
lr_check( 'changed' === LexiconRefresh::confirm( $shown ), 'the number shown before the second change cannot be confirmed' );
$both = LexiconRefresh::summary()['plan'];
lr_check( [ 5, 4, 9 ] === [ $both['texts'], $both['pages'], $both['translations'] ], 'the new number counts the bread too: ' . wp_json_encode( $both ) );

LexiconRefresh::cancel();
LexiconRefresh::begin( [ 'plugin' ] );
lr_walk();
$plan = LexiconRefresh::plan();

lr_check( 'started' === LexiconRefresh::confirm( $plan['id'] ), 'the owner confirms the number shown' );
lr_check( null === LexiconRefresh::plan() && LexiconRefresh::SENDING === LexiconRefresh::run()['state'], 'the proposal becomes the running refresh' );
lr_check( LexiconRefresh::begin( [ 'bread' ] ), 'a change made while the refresh runs proposes again' );
lr_walk();
lr_check( LexiconRefresh::FOUND === LexiconRefresh::plan()['state'] && LexiconRefresh::plan()['translations'] > 0, 'and its own count is ready' );
lr_check( 'busy' === LexiconRefresh::confirm( LexiconRefresh::plan()['id'] ), 'but it waits for the running refresh before it can be confirmed' );
LexiconRefresh::cancel();

LexiconRefreshPlanner::step();
$run = LexiconRefresh::run();
lr_check( 7 === $run['sent'] && LexiconRefresh::WAITING === $run['state'], 'all seven translations were queued: ' . wp_json_encode( $run ) );
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$sent = lr_sent_items();
$want = [];
foreach ( [ 'fr', 'de' ] as $language ) {
	foreach ( [ 'Install our plugin today.', 'Our plugins are fast.' ] as $text ) {
		$want[] = $language . '|' . lr_hash( $text, $language );
	}
	$want[] = $language . '|' . TranslationFingerprint::compute_hash( Indexer::title_item( 'Plugin guide' )['markerPayload'], 'en', $language, 'attribute', TranslationProxySettings::ai_settings( $language ) );
}
$want[] = 'de|' . lr_hash( 'The plugin team.', 'de' );
$got    = array_map( static fn ( $item ) => ( '' !== $item['language'] ? $item['language'] : 'x' ) . '|' . $item['hash'], $sent );
$hashes = array_map( static fn ( $item ) => explode( '|', $item )[1], $want );
sort( $hashes );
$got_hashes = array_column( $sent, 'hash' );
sort( $got_hashes );
lr_check( $hashes === $got_hashes, 'what the push sent is exactly the seven confirmed translations: ' . wp_json_encode( array_column( $sent, 'text' ) ) );
lr_check( count( $sent ) === $run['sent'] && [] === array_filter( $sent, static fn ( $item ) => ! $item['retranslate'] ), 'every one of them as a forced retranslation, and the count matches' );

LexiconRefreshPlanner::step();
lr_check( LexiconRefresh::WAITING === LexiconRefresh::run()['state'] && LexiconRefresh::run()['check_at'] > EngineLock::now(), 'the refresh waits while its jobs are open, and looks again later' );
lr_check( [] === array_filter( [ 1, 2, 4 ], static fn ( $page ) => TranslationStore::pending_count( "https://example.com/p$page/", 'fr', $GLOBALS['lr_pages'][ $page ] ) > 0 && 2 === $page ), 'a page that only holds a text another page sends is not asked to fetch it before the jobs end' );
foreach ( array_keys( ( new IndexQueue() )->remembered_jobs() ) as $job ) {
	$GLOBALS['wp_test_job_states'][ $job ] = 'finished';
}
EngineLock::$clock = static fn (): int => 1790000000 + LexiconRefreshPlanner::WAIT_CHECK_SECONDS + 1;
$guard             = 0;
while ( LexiconRefresh::running() && ++$guard < 10 ) {
	LexiconRefreshPlanner::step();
}
lr_check( LexiconRefresh::DONE === LexiconRefresh::run()['state'], 'the refresh ends: ' . LexiconRefresh::run()['state'] );
$pending = [];
foreach ( [ 1, 2, 3, 4 ] as $page ) {
	foreach ( [ 'fr', 'de' ] as $language ) {
		$pending[ "p$page-$language" ] = TranslationStore::pending_count( "https://example.com/p$page/", $language, $GLOBALS['lr_pages'][ $page ] );
	}
}
lr_check( [ 'p1-fr' => 2, 'p1-de' => 2, 'p2-fr' => 2, 'p2-de' => 2, 'p3-fr' => 0, 'p3-de' => 0, 'p4-fr' => 0, 'p4-de' => 1 ] === $pending, 'the store fetches again what each page holds, a shared text on both pages: ' . wp_json_encode( $pending ) );

// --- A tone, brief or model change proposes a refresh of every text in its languages, and runs nothing ---
$queue = lr_site();
lr_read( $queue, 1, 'Home', [ 'Welcome.', 'Fresh bread.' ] );
lr_read( $queue, 2, 'Shop', [ 'Fresh bread.', 'Order now.' ] );
lr_read( $queue, 3, 'About', [ 'We bake.' ] );
$GLOBALS['wp_test_corrected_fingerprints'] = [ 'fr' => [ lr_hash( 'Order now.', 'fr' ) ] ];
TranslationStore::record_pending( 'https://example.com/p1/', $GLOBALS['lr_pages'][1], 'fr', 'en', [ [ 'hash' => lr_hash( 'Welcome.', 'fr' ), 'markerPayload' => LR_MARK . 'Welcome.', 'kind' => 'text-flow' ] ] );
TranslationStore::resolve_pending( 'https://example.com/p1/', $GLOBALS['lr_pages'][1], 'fr', static fn ( string $locale, array $hashes ): array => array_fill_keys( $hashes, LR_MARK . 'Bienvenue.' ) );
new KeepWarm( 'translatewp', '1.0' );
do_action( 'translatewp_translation_affecting_settings_saved', [ 'fr' ] );
lr_check( false === wp_next_scheduled( KeepWarm::SETTINGS_DEBOUNCE_HOOK ), 'with the engine on, the change schedules no retranslation' );
lr_check( LexiconRefresh::SCOPE_ALL === LexiconRefresh::plan()['scope'] && [ 'fr' ] === LexiconRefresh::plan()['languages'], 'it proposes every text of the changed language: ' . wp_json_encode( LexiconRefresh::plan() ) );
lr_walk();
$summary = LexiconRefresh::summary()['plan'];
lr_check( [ 'found', 6, 3, 1, 6 ] === [ $summary['state'], $summary['texts'], $summary['pages'], $summary['languages'], $summary['translations'] ], 'every text once, titles counted, the corrected one left out: ' . wp_json_encode( $summary ) );
lr_check( 'This change affects all 6 texts on 3 pages in 1 language.' === $summary['sentence'], 'the owner reads: ' . $summary['sentence'] );
lr_check( [] === array_filter( $GLOBALS['wp_test_remote_posts'], static fn ( $p ) => false !== strpos( (string) $p['path'], '/translation/' ) ), 'counting sent nothing' );

lr_check( 'started' === LexiconRefresh::confirm( $summary['id'] ), 'the owner confirms' );
LexiconRefreshPlanner::step();
( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
$sent = lr_sent_items();
lr_check( 6 === count( $sent ) && 6 === LexiconRefresh::run()['sent'] && [] === array_filter( $sent, static fn ( $item ) => ! $item['retranslate'] ), 'exactly the six translations leave, forced: ' . wp_json_encode( array_column( $sent, 'text' ) ) );
lr_check( ! in_array( lr_hash( 'Order now.', 'fr' ), array_column( $sent, 'hash' ), true ), 'the corrected text is not sent' );
TranslationStore::flush_read_cache();
lr_check( 'Bienvenue.' === ( TranslationStore::for_url( 'https://example.com/p1/', 'fr', $GLOBALS['lr_pages'][1] )['Welcome.'] ?? null ), 'the old translation keeps serving while the refresh runs' );

// --- A format change proposes every text in every language; a waiting Lexicon change joins a tone change ---
$queue = lr_site();
lr_read( $queue, 1, 'Home', [ 'Open at 8:00.' ] );
new KeepWarm( 'translatewp', '1.0' );
do_action( 'translatewp_localizer_settings_saved' );
lr_check( LexiconRefresh::SCOPE_ALL === LexiconRefresh::plan()['scope'] && [ 'de', 'fr' ] === lr_sorted( LexiconRefresh::plan()['languages'] ), 'a format change proposes every language: ' . wp_json_encode( LexiconRefresh::plan()['languages'] ) );
$queue = lr_site();
lr_read( $queue, 1, 'Home', [ 'Fresh bread.' ] );
new KeepWarm( 'translatewp', '1.0' );
LexiconRefresh::begin( [ 'bread' ], [ 'fr' ] );
do_action( 'translatewp_translation_affecting_settings_saved', [ 'de' ] );
lr_check( LexiconRefresh::SCOPE_ALL === LexiconRefresh::plan()['scope'] && [ 'de', 'fr' ] === lr_sorted( LexiconRefresh::plan()['languages'] ), 'a waiting Lexicon change and a tone change become one refresh of every text in both languages' );
LexiconRefresh::begin( [ 'cake' ] );
lr_check( LexiconRefresh::SCOPE_ALL === LexiconRefresh::plan()['scope'], 'a later term change keeps it a refresh of every text' );
do_action( 'translatewp_default_language_moved' );
lr_check( false !== wp_next_scheduled( KeepWarm::SETTINGS_DEBOUNCE_HOOK ), 'moving the default language still retranslates as before' );

if ( $failures > 0 ) {
	fwrite( STDERR, "LexiconRefreshFlowTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "LexiconRefreshFlowTest: all assertions passed\n";
