<?php
/**
 * With fill on, a page's hreflang tags leave out the languages a crawler would
 * not be served; the default language and x-default always stay.
 *
 * @package TranslateWP
 */

declare(strict_types=1);

use TranslateWP\Components\FillCursor;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Serveability;
use TranslateWP\Functionality\SEO;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
require_once __DIR__ . '/seo-test-stubs.php';

$failures = 0;

function sh_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const SH_MODIFIED = '2026-12-01 10:00:00';
const SH_FILL     = [ 'noindex' => [ 'perPost' => true, 'blogPublic' => false ], 'finishedCountsFailed' => true ];

/** A page in English with French and German, a push row per language, fill on or off. */
function sh_site( bool $fill ): array {
	wp_test_reset(
		[
			'languages' => [
				'list' => [
					'en-us' => [ 'locale' => 'en-us', 'slug' => 'en', 'active' => true, 'default' => true ],
					'fr-fr' => [ 'locale' => 'fr-fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
					'de-de' => [ 'locale' => 'de-de', 'slug' => 'de', 'active' => true, 'default' => false ],
				],
				'seo'  => [ 'url_structure' => 'query_string' ],
			],
		]
	);
	seo_test_request_language( '' );
	$page                                  = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'About', 'post_status' => 'publish', 'post_modified_gmt' => SH_MODIFIED ] );
	$GLOBALS['wp_test_post_type_map']      = [ $page => 'page' ];
	$GLOBALS['wp_test_is_singular']        = true;
	$GLOBALS['wp_test_queried_object_id']  = $page;
	$GLOBALS['wp_test_permalinks'][ $page ] = 'https://example.com/about/';
	$queue = new IndexQueue();
	$rows  = [];
	foreach ( [ 'en-us', 'fr-fr', 'de-de' ] as $locale ) {
		$rows[ $locale ] = (int) $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/about/', 'page_title' => 'About', 'priority' => 1, 'language' => $locale, 'payload' => wp_json_encode( [ [ 'groupId' => 'g0' ] ] ) ] );
	}
	if ( $fill ) {
		FillCursor::observe( SH_FILL );
	}
	$GLOBALS['wp_test_meta_by_keys_queries'] = 0;

	return $rows;
}

function sh_tags(): string {
	return seo_test_capture( static fn () => ( new SEO( 'translatewp', '1.2.0' ) )->add_hreflang_tags() );
}

function sh_withdraw( int $row, string $modified = SH_MODIFIED, ?int $at = null ): void {
	update_post_meta( $row, Serveability::WITHDRAWN_META, $modified . '|' . ( $at ?? time() ) . '|nodes' );
}

// Fill off: the tags are exactly today's, and nothing is looked up.
$rows     = sh_site( false );
$baseline = sh_tags();
sh_withdraw( $rows['de-de'] );
sh_check( $baseline === sh_tags() && 0 === $GLOBALS['wp_test_meta_by_keys_queries'], 'with fill off the tags are unchanged and no query runs' );
sh_check( 4 === substr_count( $baseline, 'hreflang=' ), 'today a page lists three languages and x-default: ' . $baseline );

// Fill on, German withdrawn: German leaves; English, French and x-default stay; one query.
$rows = sh_site( true );
sh_check( $baseline === sh_tags(), 'with fill on and no withdrawal the tags are unchanged' );
sh_withdraw( $rows['de-de'] );
sh_withdraw( $rows['en-us'] );
$GLOBALS['wp_test_meta_by_keys_queries'] = 0;
$tags = sh_tags();
sh_check( false === strpos( $tags, 'hreflang="de' ) && false !== strpos( $tags, 'hreflang="fr' ) && false !== strpos( $tags, 'hreflang="en' ) && false !== strpos( $tags, 'x-default' ), 'a withdrawn German is left out; the default language and x-default stay: ' . $tags );
sh_check( 1 === $GLOBALS['wp_test_meta_by_keys_queries'], 'one query for the page: ' . $GLOBALS['wp_test_meta_by_keys_queries'] );

// A withdrawal about an older version of the page, or from before fill last went on, does not count.
$rows = sh_site( true );
sh_withdraw( $rows['de-de'], '2026-11-01 10:00:00' );
sh_check( $baseline === sh_tags(), 'a withdrawal recorded before the page was edited does not count' );
$rows = sh_site( true );
sh_withdraw( $rows['de-de'], SH_MODIFIED, FillCursor::on_since() - 1 );
sh_check( $baseline === sh_tags(), 'a withdrawal recorded before fill last went on does not count' );

// A listing is not filtered and asks nothing.
$rows = sh_site( true );
sh_withdraw( $rows['de-de'] );
$GLOBALS['wp_test_is_singular'] = false;
$GLOBALS['wp_test_is_home']     = true;
$listing = sh_tags();
sh_check( false !== strpos( $listing, 'hreflang="de' ) && 0 === $GLOBALS['wp_test_meta_by_keys_queries'], 'a listing keeps every language and asks nothing: ' . $listing );

// Many pages are asked in chunks of a bounded size; a withdrawal in the last chunk is found.
$rows    = sh_site( true );
$page    = (int) $GLOBALS['wp_test_queried_object_id'];
sh_withdraw( $rows['de-de'] );
$objects = array_map( static fn ( int $id ): array => [ 'page', $id, SH_MODIFIED ], range( 100000, 100000 + IndexQueue::KEY_CHUNK / 2 - 1 ) );
$objects[] = [ 'page', $page, SH_MODIFIED ];
$GLOBALS['wp_test_meta_by_keys_queries'] = 0;
$found   = Serveability::withdrawn( $objects, [ 'fr-fr', 'de-de' ] );
sh_check( [ $page => [ 'de-de' ] ] === $found && 2 === $GLOBALS['wp_test_meta_by_keys_queries'], 'two chunks for one key over the chunk size, and the last chunk is read: ' . wp_json_encode( [ $found, $GLOBALS['wp_test_meta_by_keys_queries'] ] ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "SEOServeableHreflangTest failed with $failures assertion(s)\n" );
	exit( 1 );
}
echo "SEOServeableHreflangTest passed\n";
