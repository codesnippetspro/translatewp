<?php

declare(strict_types=1);

// The front page always gets a read row: when the front page option changes and
// when the front page is saved, a page with none is queued for reading.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function fpr_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

function fpr_options( bool $connected = true, bool $languages = true ): array {
	return ( $connected ? [ 'site' => [ 'id' => '00000000-0000-4000-8000-0000000000aa', 'token' => 'secret-site-token' ] ] : [] )
		+ ( $languages ? [ 'languages' => [ 'list' => [
			'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
			'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
		] ] ] : [] );
}

function fpr_site( int $front = 2, string $show = 'page', array $options = [], int $posts = 0 ): array {
	wp_test_reset( $options ?: fpr_options() );
	$GLOBALS['wp_test_raw_options']   = [ 'show_on_front' => $show, 'page_on_front' => $front, 'page_for_posts' => $posts ];
	$GLOBALS['wp_test_inserted_posts'] = [];
	foreach ( [ 1 => 'Old home', 2 => 'New home', 3 => 'About' ] as $id => $title ) {
		$GLOBALS['wp_test_inserted_posts'][] = [ 'ID' => $id, 'post_type' => 'page', 'post_title' => $title, 'post_excerpt' => '', 'post_content' => $title . ' text.', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-01 10:00:00' ];
		$GLOBALS['wp_test_permalinks'][ $id ] = 'https://example.com/' . strtolower( str_replace( ' ', '-', $title ) ) . '/';
	}
	$GLOBALS['wp_test_posts']['page'] = [ 1, 2, 3 ];
	$GLOBALS['wp_test_post_statuses'] = [];
	$queue = new IndexQueue();

	return [ $queue, new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) ];
}

function fpr_read_rows(): array {
	$rows = [];
	foreach ( $GLOBALS['wp_test_inserted_posts'] as $post ) {
		if ( 'twp_index_item' === ( $post['post_type'] ?? '' ) && '' === (string) ( $post['meta_input']['_twp_language'] ?? 'x' ) ) {
			$rows[ (string) $post['meta_input']['_twp_object_type'] . ':' . (int) $post['meta_input']['_twp_object_id'] ] = $post['meta_input'];
		}
	}
	return $rows;
}

function fpr_registered( string $tag, string $method ): bool {
	foreach ( $GLOBALS['wp_test_action_registrations'] ?? [] as $entry ) {
		if ( $tag === $entry['tag'] && is_array( $entry['callback'] ) && $method === ( $entry['callback'][1] ?? '' ) ) {
			return true;
		}
	}
	return false;
}

// The Indexer watches both front page options and judges the page shortly after, once both are written.
[ $queue, $indexer ] = fpr_site();
fpr_check( fpr_registered( 'update_option_page_on_front', 'watch_front_page_options' ), 'The front page option is watched' );
fpr_check( fpr_registered( 'update_option_page_for_posts', 'watch_front_page_options' ), 'The posts page option is watched' );
fpr_check( fpr_registered( 'update_option_show_on_front', 'watch_front_page_options' ), 'The show-on-front option is watched' );
fpr_check( fpr_registered( Indexer::FRONT_PAGE_READ_HOOK, 'queue_front_page_read' ), 'The scheduled check queues the front page read' );
fpr_check( false === wp_next_scheduled( Indexer::FRONT_PAGE_READ_HOOK ), 'Nothing is scheduled before an option changes' );
$indexer->watch_front_page_options();
fpr_check( false !== wp_next_scheduled( Indexer::FRONT_PAGE_READ_HOOK ), 'A front page option change schedules the check' );
$first = wp_next_scheduled( Indexer::FRONT_PAGE_READ_HOOK );
$indexer->watch_front_page_options();
fpr_check( is_int( wp_next_scheduled( Indexer::FRONT_PAGE_READ_HOOK ) ) && wp_next_scheduled( Indexer::FRONT_PAGE_READ_HOOK ) >= $first, 'Both options changing in one request leave one pending check' );
fpr_check( [] === fpr_read_rows(), 'The change itself queues nothing until the check runs' );
fpr_check( (bool) get_option( Indexer::FRONT_PAGE_READ_PENDING_OPTION ), 'A scheduled check is marked as not run yet' );
$indexer->queue_front_page_read( 2 );
fpr_check( (bool) get_option( Indexer::FRONT_PAGE_READ_PENDING_OPTION ), 'Reading one page does not count as the check' );
$indexer->queue_front_page_read();
fpr_check( false === get_option( Indexer::FRONT_PAGE_READ_PENDING_OPTION ), 'Running the check clears the mark' );

// A front page with no read row is queued, ahead of other work, and not sent anywhere.
[ $queue, $indexer ] = fpr_site();
fpr_check( 1 === $indexer->queue_front_page_read(), 'A front page without a read row is queued' );
$rows = fpr_read_rows();
fpr_check( [ 'page:2' ] === array_keys( $rows ), 'Only the front page is queued, got ' . wp_json_encode( array_keys( $rows ) ) );
fpr_check( IndexQueue::STAGE_EXTRACT === ( $rows['page:2']['_twp_stage'] ?? '' ) && IndexQueue::STATUS_PENDING === ( $rows['page:2']['_twp_status'] ?? '' ), 'It waits to be read' );
fpr_check( Indexer::PRIORITY_HOME === (int) ( $rows['page:2']['_twp_priority'] ?? -1 ) && 'https://example.com/new-home/' === ( $rows['page:2']['_twp_url'] ?? '' ), 'It carries the home priority and its address' );
fpr_check( 'New home' === ( $rows['page:2']['_twp_page_title'] ?? '' ), 'It carries its title' );

// Once read, the front page is left alone: no second reading is queued.
$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 5 );
$indexer->submit_extraction( (int) $claimed[0]['id'], [ [ 'groupId' => 'g1', 'markerPayload' => '⟪item_0001⟫New home text.', 'contextKey' => 'main > p', 'contextKind' => 'text-flow' ] ], true );
fpr_check( IndexQueue::STAGE_READ === ( fpr_read_rows()['page:2']['_twp_stage'] ?? '' ), 'Precondition: the front page was read' );
fpr_check( 0 === $indexer->queue_front_page_read(), 'A front page that was read queues nothing' );
fpr_check( IndexQueue::STAGE_READ === ( fpr_read_rows()['page:2']['_twp_stage'] ?? '' ), 'A read front page is not read again' );

// The old front page's read row does not stand for the new front page.
[ $queue, $indexer ] = fpr_site( 1 );
$indexer->queue_front_page_read();
$old = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 5 );
$indexer->submit_extraction( (int) $old[0]['id'], [ [ 'groupId' => 'g1', 'markerPayload' => '⟪item_0001⟫Old home text.', 'contextKey' => 'main > p', 'contextKind' => 'text-flow' ] ], true );
$GLOBALS['wp_test_raw_options']['page_on_front'] = 2;
fpr_check( 1 === $indexer->queue_front_page_read(), 'A new front page is queued although the old one was read' );
fpr_check( [ 'page:1', 'page:2' ] === array_keys( fpr_read_rows() ), 'Both read rows exist, got ' . wp_json_encode( array_keys( fpr_read_rows() ) ) );

// A blog front page is the home row.
[ $queue, $indexer ] = fpr_site( 0, 'posts' );
fpr_check( 1 === $indexer->queue_front_page_read(), 'A posts front page is queued' );
fpr_check( [ 'home:0' ] === array_keys( fpr_read_rows() ) && 'https://example.com/' === ( fpr_read_rows()['home:0']['_twp_url'] ?? '' ), 'It is the home row at the home address' );

// Pages that are no front page to read.
[ $queue, $indexer ] = fpr_site();
$GLOBALS['wp_test_post_statuses'][2] = 'draft';
fpr_check( 0 === $indexer->queue_front_page_read() && [] === fpr_read_rows(), 'A front page that is not published is not queued' );
[ $queue, $indexer ] = fpr_site();
$GLOBALS['wp_test_inserted_posts'][1]['meta_input']['_translatewp_exclude'] = '1';
fpr_check( 0 === $indexer->queue_front_page_read() && [] === fpr_read_rows(), 'A front page left out of translation is not queued' );
[ $queue, $indexer ] = fpr_site( 2, 'page', fpr_options( false ) );
fpr_check( 0 === $indexer->queue_front_page_read() && [] === fpr_read_rows(), 'A site that is not connected queues nothing' );
[ $queue, $indexer ] = fpr_site( 2, 'page', fpr_options( true, false ) );
fpr_check( 0 === $indexer->queue_front_page_read() && [] === fpr_read_rows(), 'A site with no translation language queues nothing' );

// Saving the front page queues its read; saving another page does not, nor does saving a read page.
[ $queue, $indexer ] = fpr_site();
$keepwarm = new KeepWarm( 'translatewp', TRANSLATEWP_VERSION );
$keepwarm->rewarm_saved_object( 3, 'page' );
fpr_check( [] === fpr_read_rows(), 'Saving another page does not queue the front page' );
$keepwarm->rewarm_saved_object( 2, 'page' );
fpr_check( [ 'page:2' ] === array_keys( fpr_read_rows() ), 'Saving the front page queues its read, got ' . wp_json_encode( array_keys( fpr_read_rows() ) ) );
$read = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 5 );
$indexer->submit_extraction( (int) $read[0]['id'], [ [ 'groupId' => 'g1', 'markerPayload' => '⟪item_0001⟫New home text.', 'contextKey' => 'main > p', 'contextKind' => 'text-flow' ] ], true );
$before = fpr_read_rows();
$keepwarm->rewarm_saved_object( 2, 'page' );
fpr_check( $before === fpr_read_rows() && 1 === count( $before ), 'Saving a front page that was read after its last save changes nothing' );

[ $queue, $indexer ] = fpr_site( 2, 'page', [], 3 );
fpr_check( 2 === $indexer->queue_front_page_read(), 'The front page and the posts page are queued' );
fpr_check( [ 'page:2', 'page:3' ] === array_keys( fpr_read_rows() ) && 'https://example.com/about/' === ( fpr_read_rows()['page:3']['_twp_url'] ?? '' ), 'The posts page row carries its address, got ' . wp_json_encode( array_keys( fpr_read_rows() ) ) );
fpr_check( Indexer::PRIORITY_DEFAULT === (int) ( fpr_read_rows()['page:3']['_twp_priority'] ?? -1 ), 'The posts page keeps the default priority' );
fpr_check( 0 === $indexer->queue_front_page_read(), 'Rows that exist are not queued again' );
[ $queue, $indexer ] = fpr_site( 2, 'page', [], 1 );
$GLOBALS['wp_test_post_statuses'][1] = 'draft';
fpr_check( 1 === $indexer->queue_front_page_read() && [ 'page:2' ] === array_keys( fpr_read_rows() ), 'A posts page that is not published is not queued' );
[ $queue, $indexer ] = fpr_site( 0, 'posts', [], 3 );
fpr_check( 1 === $indexer->queue_front_page_read() && [ 'home:0' ] === array_keys( fpr_read_rows() ), 'A posts front page queues the home only, not a left-over posts page' );
[ $queue, $indexer ] = fpr_site( 2, 'page', [], 3 );
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( 3, 'page' );
fpr_check( [ 'page:3' ] === array_keys( fpr_read_rows() ), 'Saving the posts page queues its read only, got ' . wp_json_encode( array_keys( fpr_read_rows() ) ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "FrontPageReadRowTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "FrontPageReadRowTest passed\n";
