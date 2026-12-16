<?php

declare(strict_types=1);

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\LinkLocalizer;
use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;
use TranslateWP\Functionality\LocalizedLinks;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function ppr_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

const PPR_HOME       = 'https://example.com/team';
const PPR_FRONT      = 3047;
const PPR_POSTS_PAGE = 3046;
const PPR_POST       = 3019;
const PPR_READ_AT    = 1797071360;

function ppr_site( string $show_on_front = 'page' ): void {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-0000000000aa', 'token' => 'secret-site-token' ],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
					'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
				],
			],
		]
	);
	$GLOBALS['wp_test_home_url']   = PPR_HOME;
	$GLOBALS['wp_test_permalinks'] = [
		PPR_FRONT      => PPR_HOME . '/',
		PPR_POSTS_PAGE => PPR_HOME . '/journal/',
		PPR_POST       => PPR_HOME . '/2026/10/12/preserving-the-last-of-the-summer-tomatoes/',
	];
	$GLOBALS['wp_test_post_type_map'] = [ PPR_FRONT => 'page', PPR_POSTS_PAGE => 'page', PPR_POST => 'post' ];
	$GLOBALS['wp_test_inserted_posts'] = [
		[ 'ID' => PPR_FRONT, 'post_type' => 'page', 'post_title' => 'Team', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-12 10:00:00' ],
		[ 'ID' => PPR_POSTS_PAGE, 'post_type' => 'page', 'post_title' => 'Journal', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-12 10:00:00' ],
		[ 'ID' => PPR_POST, 'post_type' => 'post', 'post_title' => 'Preserving the Last of the Summer Tomatoes', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-13 21:57:24' ],
	];
	update_option( 'show_on_front', $show_on_front );
	update_option( 'page_on_front', 'page' === $show_on_front ? PPR_FRONT : 0 );
	update_option( 'page_for_posts', 'page' === $show_on_front ? PPR_POSTS_PAGE : 0 );
}

/** A page read and translated into German and French at the first indexing. */
function ppr_read_page( IndexQueue $queue, string $object_type, int $object_id, string $url ): void {
	$queue->enqueue_read( [ [ 'object_type' => $object_type, 'object_id' => $object_id, 'url' => $url, 'page_title' => 'Journal', 'priority' => Indexer::PRIORITY_HOME ] ] );
	$queue->enqueue(
		array_map(
			static fn ( string $language ): array => [ 'object_type' => $object_type, 'object_id' => $object_id, 'url' => $url, 'language' => $language, 'priority' => Indexer::PRIORITY_HOME ],
			[ 'de', 'fr' ]
		)
	);
	foreach ( ppr_rows( $object_type, $object_id ) as $id => $language ) {
		update_post_meta( $id, '_twp_stage', '' === $language ? IndexQueue::STAGE_READ : IndexQueue::STAGE_PUSH );
		update_post_meta( $id, '_twp_status', IndexQueue::STATUS_DONE );
		update_post_meta( $id, '_twp_updated_at', PPR_READ_AT );
	}
}

/** @return array<int,string> row id => language */
function ppr_rows( string $object_type, int $object_id ): array {
	$rows = [];
	foreach ( $GLOBALS['wp_test_inserted_posts'] as $post ) {
		if ( 'twp_index_item' === ( $post['post_type'] ?? '' )
			&& $object_type === (string) get_post_meta( (int) $post['ID'], '_twp_object_type', true )
			&& $object_id === (int) get_post_meta( (int) $post['ID'], '_twp_object_id', true ) ) {
			$rows[ (int) $post['ID'] ] = (string) get_post_meta( (int) $post['ID'], '_twp_language', true );
		}
	}

	return $rows;
}

function ppr_read_row( string $object_type, int $object_id ): int {
	return (int) array_search( '', ppr_rows( $object_type, $object_id ), true );
}

function ppr_reread( string $object_type, int $object_id ): bool {
	$id = ppr_read_row( $object_type, $object_id );

	return $id > 0 && IndexQueue::STAGE_EXTRACT === get_post_meta( $id, '_twp_stage', true ) && IndexQueue::STATUS_PENDING === get_post_meta( $id, '_twp_status', true );
}

// A post edited after the site was read: the post is read again, and so is the posts page that shows it.
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/journal/' );
ppr_read_page( $queue, 'post', PPR_POST, PPR_HOME . '/2026/10/12/preserving-the-last-of-the-summer-tomatoes/' );
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_POST, 'post' );
ppr_check( ppr_reread( 'post', PPR_POST ), 'the edited post is read again' );
ppr_check( ppr_reread( 'page', PPR_POSTS_PAGE ), 'the posts page that shows the edited post is read again' );
ppr_check( Indexer::automatic_purpose() === (string) get_post_meta( ppr_read_row( 'page', PPR_POSTS_PAGE ), '_twp_translate_on_read', true ) || '' === Indexer::automatic_purpose(), 'the posts page is read again as background work' );
foreach ( ppr_rows( 'page', PPR_POSTS_PAGE ) as $id => $language ) {
	if ( '' !== $language ) {
		ppr_check( IndexQueue::STATUS_DONE === get_post_meta( $id, '_twp_status', true ), "the {$language} posts page keeps serving while it is read again" );
	}
}

// Only a finished reading older than a known save is read again: a dead reading, one already waiting with its own purpose, and a save with no date are left as they are.
foreach ( [ 'dead', 'fill', 'no-date' ] as $case ) {
	ppr_site();
	$queue = new IndexQueue();
	ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/journal/' );
	$read = ppr_read_row( 'page', PPR_POSTS_PAGE );
	if ( 'dead' === $case ) {
		update_post_meta( $read, '_twp_stage', IndexQueue::STAGE_EXTRACT );
		update_post_meta( $read, '_twp_status', IndexQueue::STATUS_DEAD );
	} elseif ( 'fill' === $case ) {
		update_post_meta( $read, '_twp_stage', IndexQueue::STAGE_EXTRACT );
		update_post_meta( $read, '_twp_status', IndexQueue::STATUS_PENDING );
		update_post_meta( $read, '_twp_translate_on_read', Indexer::FILL_PURPOSE );
	} else {
		$GLOBALS['wp_test_inserted_posts'][2]['post_modified_gmt'] = '0000-00-00 00:00:00';
	}
	$before = [ get_post_meta( $read, '_twp_status', true ), get_post_meta( $read, '_twp_stage', true ), get_post_meta( $read, '_twp_translate_on_read', true ) ];
	( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_POST, 'post' );
	$after = [ get_post_meta( $read, '_twp_status', true ), get_post_meta( $read, '_twp_stage', true ), get_post_meta( $read, '_twp_translate_on_read', true ) ];
	ppr_check( $before === $after, "the posts page reading is left as it was ({$case}): " . wp_json_encode( [ $before, $after ] ) );
}

// A posts page read after the post changed is left alone; so is a site whose posts page was never read.
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/journal/' );
foreach ( array_keys( ppr_rows( 'page', PPR_POSTS_PAGE ) ) as $id ) {
	update_post_meta( $id, '_twp_updated_at', strtotime( '2026-12-13 22:00:00 UTC' ) );
}
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_POST, 'post' );
ppr_check( ! ppr_reread( 'page', PPR_POSTS_PAGE ), 'a posts page read after the edit is not read again' );

ppr_site();
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_POST, 'post' );
ppr_check( [] === ppr_rows( 'page', PPR_POSTS_PAGE ), 'a posts page with no reading gets no rows from a post edit' );

// A saved page is on no listing; posts on the front page put the blog home in its place.
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/journal/' );
$GLOBALS['wp_test_inserted_posts'][0]['post_modified_gmt'] = '2026-12-13 21:57:24';
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_FRONT, 'page' );
ppr_check( ! ppr_reread( 'page', PPR_POSTS_PAGE ), 'a saved page does not read the posts page again' );

ppr_site( 'posts' );
$queue = new IndexQueue();
ppr_read_page( $queue, 'home', 0, PPR_HOME . '/' );
( new KeepWarm( 'translatewp', TRANSLATEWP_VERSION ) )->rewarm_saved_object( PPR_POST, 'post' );
ppr_check( ppr_reread( 'home', 0 ), 'with posts on the front page, the blog home is read again' );

// A row made during a German request keeps the page's own address, not the German one.
ppr_site();
new LocalizedLinks( 'translatewp', TRANSLATEWP_VERSION );
LanguageUrl::set_requested_locale( 'de' );
ppr_check( PPR_HOME . '/de/journal/' === get_permalink( PPR_POSTS_PAGE ), 'a German request links the German posts page' );
ppr_check( PPR_HOME . '/journal/' === Indexer::object_url( PPR_POSTS_PAGE, 'page' ), 'a row made during a German request gets the source address' );
LanguageUrl::set_requested_locale( '' );
LinkLocalizer::reset();

// Rows already saved with the German address: the address is repaired once, and the page is read again.
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/de/journal/' );
$queue->enqueue( [ [ 'object_type' => 'miss', 'object_id' => 0, 'url' => PPR_HOME . '/de/contact/', 'language' => 'de', 'priority' => Indexer::PRIORITY_DEFAULT ] ] );
ppr_check( 3 === $queue->repair_translated_addresses( 100 ), 'the read row and both translated rows get their address back' );
foreach ( array_keys( ppr_rows( 'page', PPR_POSTS_PAGE ) ) as $id ) {
	ppr_check( PPR_HOME . '/journal/' === get_post_meta( $id, '_twp_url', true ), 'row ' . $id . ' carries the source address' );
}
ppr_check( ppr_reread( 'page', PPR_POSTS_PAGE ), 'a page read under its German address is read again' );
ppr_check( PPR_HOME . '/de/contact/' === get_post_meta( (int) array_key_first( ppr_rows( 'miss', 0 ) ), '_twp_url', true ), "a visitor's missed address is left as it was" );
ppr_check( 'done' === get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ), 'the repair finishes in one batch here' );
ppr_check( 0 === $queue->repair_translated_addresses( 100 ), 'the repair runs once' );

// A repair that cannot read or write keeps its place and finishes on a later pass.
class PprFailedRead extends WP_Testwpdb {
	private bool $repair = false;

	public function prepare( string $query, ...$args ): string {
		$this->repair = false !== strpos( $query, 'address.meta_value LIKE' );

		return parent::prepare( $query, ...$args );
	}

	public function get_col( string $query ): array {
		if ( $this->repair ) {
			$this->last_error = 'simulated read failure';

			return [];
		}

		return parent::get_col( $query );
	}
}
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/de/journal/' );
$database        = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new PprFailedRead();
ppr_check( 0 === $queue->repair_translated_addresses( 100 ) && 'done' !== get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION, 0 ), 'a failed read does not finish the repair' );
$GLOBALS['wpdb'] = $database;
ppr_check( 3 === $queue->repair_translated_addresses( 100 ) && 'done' === get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ), 'the next pass repairs the rows' );

ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/de/journal/' );
$rows    = array_keys( ppr_rows( 'page', PPR_POSTS_PAGE ) );
$refused = end( $rows );
$GLOBALS['wp_test_refuse_post_meta'] = [ $refused => '_twp_url' ];
ppr_check( 2 === $queue->repair_translated_addresses( 100 ), 'a refused write is not counted as repaired' );
ppr_check( 'done' !== get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ) && (int) get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ) < $refused, 'the repair keeps its place before the refused row' );
unset( $GLOBALS['wp_test_refuse_post_meta'] );
ppr_check( 1 === $queue->repair_translated_addresses( 100 ) && PPR_HOME . '/journal/' === get_post_meta( $refused, '_twp_url', true ) && 'done' === get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ), 'the next pass repairs the refused row and finishes' );

// A larger site is repaired in batches.
ppr_site();
$queue = new IndexQueue();
ppr_read_page( $queue, 'page', PPR_POSTS_PAGE, PPR_HOME . '/fr/journal/' );
ppr_check( 2 === $queue->repair_translated_addresses( 2 ) && 'done' !== get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ), 'a bounded batch, and more to come' );
ppr_check( 1 === $queue->repair_translated_addresses( 2 ) && 'done' === get_option( IndexQueue::SOURCE_ADDRESS_CURSOR_OPTION ), 'the last batch finishes it' );

if ( $failures > 0 ) {
	fwrite( STDERR, "PostsPageRereadTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "PostsPageRereadTest passed\n";
