<?php

declare(strict_types=1);

// Background fill on an own-key site runs only once switched on for that key, and
// the switch shows what the provider may bill, measured from this site's own jobs.

use TranslateWP\Components\FillCursor;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\PageLanguageCost;
use TranslateWP\Components\ReadinessBudget;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';
if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;
function okf_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const OKF_FILL = [ 'noindex' => [ 'perPost' => true, 'blogPublic' => false ], 'finishedCountsFailed' => true ];

function okf_site(): array {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token', 'connection_status' => 'connected' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'fr' => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				'it' => [ 'locale' => 'it', 'slug' => 'it', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$queue = new IndexQueue();

	return [ $queue, new Indexer( 'translatewp', TRANSLATEWP_VERSION, $queue ) ];
}

/** A translated page-language: a push row done at $at. */
function okf_done_row( IndexQueue $queue, int $page, int $at ): int {
	$id = (int) $queue->enqueue_push( [ 'object_type' => 'page', 'object_id' => $page, 'url' => 'https://example.com/p' . $page . '/', 'page_title' => 'P', 'priority' => 1, 'language' => 'fr', 'payload' => '[]' ] );
	update_post_meta( $id, '_twp_status', IndexQueue::STATUS_DONE );
	update_post_meta( $id, '_twp_updated_at', $at );

	return $id;
}

/** The dashboard usage: one point per day with its tokens. */
function okf_usage( array $tokens ): array {
	return [ 'available' => true, 'tokenTrend' => array_map( static fn ( int $day_tokens ): array => [ 'period' => 'Dec 1', 'totalTokens' => $day_tokens ], $tokens ) ];
}

// The average cost of a translated page-language: the usage trend's tokens over the page-languages translated in those days.
[ $queue ] = okf_site();
okf_done_row( $queue, 1, time() - 12 * HOUR_IN_SECONDS );
okf_done_row( $queue, 2, time() - 36 * HOUR_IN_SECONDS );
okf_done_row( $queue, 3, time() - 40 * DAY_IN_SECONDS );
okf_check( 1500 === PageLanguageCost::average( okf_usage( array_merge( [ 1000, 2000 ], array_fill( 0, 28, 0 ) ) ), $queue ), '3,000 tokens over 30 days for the two page-languages translated in them is 1,500 each, got ' . wp_json_encode( PageLanguageCost::average( okf_usage( array_merge( [ 1000, 2000 ], array_fill( 0, 28, 0 ) ) ), $queue ) ) );
okf_check( 900 === PageLanguageCost::average( okf_usage( [ 900 ] ), $queue ), 'a one-day trend counts only the page-language translated that day' );
okf_check( null === PageLanguageCost::average( okf_usage( array_fill( 0, 30, 0 ) ), $queue ), 'no usage, no estimate' );
okf_check( null === PageLanguageCost::average( [ 'available' => false, 'tokenTrend' => [] ], $queue ), 'usage that could not be read gives no estimate' );
[ $queue ] = okf_site();
okf_check( null === PageLanguageCost::average( okf_usage( [ 5000 ] ), $queue ), 'usage without a translated page gives no estimate' );

// Fill on a site with an own key on some languages: off until switched on for exactly those languages.
[ $queue, $indexer ] = okf_site();
FillCursor::observe( OKF_FILL );
okf_check( FillCursor::on(), 'without an own key the offered fill is on' );
add_filter( 'translatewp_quota_handoff_providers', static fn ( $providers, $language ) => in_array( $language, [ 'it', 'de' ], true ) ? [ [ 'provider' => 'openai' ] ] : $providers, 10, 2 );
okf_check( [ 'de', 'it' ] === FillCursor::own_key_languages(), 'the own-key languages, sorted' );
okf_check( ! FillCursor::on() && 'own AI key on 2 of 3 languages and not switched on' === FillCursor::off_reason(), 'an own key keeps fill off until switched on, got ' . FillCursor::off_reason() );
$asked = null;
add_filter( 'translatewp_fill_own_key_allowed', static function ( $allowed, $own ) use ( &$asked ) { $asked = $own; return $allowed; }, 10, 2 );
okf_check( ! FillCursor::on() && [ 'de', 'it' ] === $asked, 'the switch is asked about the own-key languages and is off by default' );
add_filter( 'translatewp_fill_own_key_allowed', static fn ( $allowed, $own ) => 'yes', 10, 2 );
okf_check( ! FillCursor::on(), 'only a plain true switches fill on' );
add_filter( 'translatewp_fill_own_key_allowed', static fn ( $allowed, $own ) => true, 10, 2 );
okf_check( FillCursor::on() && '' === FillCursor::off_reason(), 'switched on, fill runs on the own key' );
FillCursor::observe( false );
okf_check( 'not offered by the service' === FillCursor::off_reason(), 'the switch never turns on fill the service did not offer' );

// What the switch shows: published pages, the own-key languages and the estimate from the site's usage.
wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'A', 'post_status' => 'publish' ] );
wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'B', 'post_status' => 'publish' ] );
wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Draft', 'post_status' => 'draft' ] );
$figures = FillCursor::own_key_figures();
okf_check( [ 'de', 'it' ] === $figures['languages'] && null === $figures['estimate'] && $figures['pages'] >= 2, 'the figures name the own-key languages and say unknown without usage, got ' . wp_json_encode( $figures ) );
okf_done_row( $queue, 7, time() );
$GLOBALS['wp_test_remote_get_response'] = [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'tokensToday' => 800, 'daily' => [ [ 'date' => '2026-12-13', 'totalTokens' => 800 ] ] ] ) ];
$figures = FillCursor::own_key_figures();
unset( $GLOBALS['wp_test_remote_get_response'] );
okf_check( $figures['pages'] * 2 * 800 === $figures['estimate'], 'the estimate is pages x own-key languages x the average per translated page-language, got ' . wp_json_encode( $figures ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "OwnKeyFillTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}
echo "OwnKeyFillTest passed\n";
