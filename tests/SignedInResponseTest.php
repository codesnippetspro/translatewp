<?php

declare(strict_types=1);

use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Entities\Scripts\TranslateWP;
use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\SEO;
use TranslateWP\Functionality\SignedInResponse;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.0.0' );
}

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return (object) [ 'cart' => new class() {
		public function is_empty(): bool {
			return true;
		}
	} ];
}
function is_checkout(): bool {
	return 'checkout' === ( $GLOBALS['si_screen'] ?? '' );
}
function is_account_page(): bool {
	return 'account' === ( $GLOBALS['si_screen'] ?? '' );
}
function is_cart(): bool {
	return false;
}

const FIREFOX   = 'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0';
const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

const PAGE = '<html lang="de"><head><title>Contact</title></head><body>'
	. '<div id="wpadminbar" class="nojq"><a href="/wp-admin/">Contact</a></div>'
	. '<header><p>Hello Ana</p></header><h1>Contact</h1><p>Call us today.</p><p>A line never translated.</p></body></html>';

/** A signed-in (or not) browser request for the contact page in $locale, with every remote request recorded. */
function seed_request( string $locale, bool $signed_in, array $roles = [ 'administrator' ], string $agent = FIREFOX ): SignedInResponse {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [
				'list' => [
					'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
					'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
				],
			],
		]
	);
	$page_id = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['wp_test_permalinks'][ $page_id ]                        = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page_id;
	$GLOBALS['wp_test_queried_object_id']                             = $page_id;
	$GLOBALS['wp_test_is_singular']                                   = true;
	$GLOBALS['wp_test_logged_in']                                     = $signed_in;
	$GLOBALS['wp_test_current_user_id']                               = $signed_in ? 7 : 0;
	$GLOBALS['wp_test_current_user_roles']                            = $signed_in ? $roles : [];
	$GLOBALS['si_screen']                                             = '';
	$GLOBALS['si_requests']                                           = [];
	$GLOBALS['wp_test_after_request']                                 = static function ( string $url ): void {
		$GLOBALS['si_requests'][] = $url;
	};
	$_SERVER['HTTP_USER_AGENT'] = $agent;
	$_SERVER['REQUEST_METHOD']  = 'GET';
	unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );
	LanguageUrl::set_requested_locale( $locale );
	SignedInResponse::reset();
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();

	return new SignedInResponse( 'translatewp', TRANSLATEWP_VERSION );
}

/** Stores answered translations for the contact page in German, and optionally segments still pending. */
function store_translation( array $pairs, array $pending = [] ): void {
	$segments = [];
	$answers  = [];
	$index    = 0;
	foreach ( $pairs as $source => $translated ) {
		$hash             = 'h' . ( ++$index );
		$segments[]       = [ 'hash' => $hash, 'markerPayload' => '⟪item_0001⟫' . $source ];
		$answers[ $hash ] = '⟪item_0001⟫' . $translated;
	}
	TranslationStore::record_pending( 'https://example.com/contact/', 0, 'de', 'en', $segments );
	TranslationStore::resolve_pending(
		'https://example.com/contact/',
		0,
		'de',
		static fn( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) )
	);
	if ( $pending ) {
		$waiting = [];
		foreach ( $pending as $source ) {
			$waiting[] = [ 'hash' => 'p' . ( ++$index ), 'markerPayload' => '⟪item_0001⟫' . $source ];
		}
		TranslationStore::record_pending( 'https://example.com/contact/', 0, 'de', 'en', $waiting );
	}
	TranslationStore::flush_read_cache();
	$GLOBALS['si_requests']             = [];
	$GLOBALS['wp_test_remote_get_urls'] = [];
}

function nothing_sent( string $who ): void {
	assert_true( [] === $GLOBALS['si_requests'] && [] === $GLOBALS['wp_test_remote_get_urls'], "{$who}: nothing may leave the site, sent " . wp_json_encode( array_merge( $GLOBALS['si_requests'], $GLOBALS['wp_test_remote_get_urls'] ) ) );
}

function script_context(): array {
	$script = ( new TranslateWP( 'translatewp', TRANSLATEWP_VERSION ) )->frontend_data();
	preg_match( '/window\.TranslateWP = (\{.*\});/s', (string) $script, $match );

	return (array) ( json_decode( $match[1] ?? '{}', true )['context'] ?? [] );
}

$pairs = [ 'Contact' => 'Kontakt', 'Call us today.' => 'Rufen Sie uns heute an.' ];

// --- A signed-in administrator on an ordinary page gets what the site stores, and nothing is sent ---
$response = seed_request( 'de', true );
store_translation( $pairs );
assert_true( SignedInResponse::is_active(), 'A signed-in administrator on a translated address gets the site-translated page' );
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), 'The stored translations are applied, got ' . $html );
assert_true( false !== strpos( $html, '<p>A line never translated.</p>' ), 'A text the site has no translation for stays as written' );
assert_true( false !== strpos( $html, '<p>Hello Ana</p>' ), "A person's own greeting stays as written" );
assert_true( false !== strpos( $html, '<div id="wpadminbar" translate="no" class="nojq"><a href="/wp-admin/">Contact</a></div>' ), 'The admin bar is left as WordPress drew it, got ' . $html );
nothing_sent( 'A signed-in ordinary page' );
assert_true( true === ( script_context()['server_translated'] ?? null ), 'The runtime is told the site translated the page' );
assert_true( true === ( script_context()['personal'] ?? null ), 'The runtime stays in its local-only mode' );

// --- A signed-in customer gets the same page ---
$response = seed_request( 'de', true, [ 'subscriber' ] );
store_translation( $pairs );
$html = $response->render( PAGE );
assert_true( SignedInResponse::is_active() && false !== strpos( $html, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), 'A signed-in customer gets the same translated page, got ' . $html );
nothing_sent( "A signed-in customer's ordinary page" );

// --- Segments still pending: what is stored is applied, the rest is never looked up ---
$response = seed_request( 'de', true );
store_translation( $pairs, [ 'A line never translated.' ] );
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<h1>Kontakt</h1>' ) && false !== strpos( $html, '<p>A line never translated.</p>' ), 'A page with segments still pending gets what is stored, got ' . $html );
nothing_sent( 'A signed-in page with pending segments' );

// --- A page map the crawler path looked up earlier is used; a missing one is never fetched ---
$response = seed_request( 'de', true );
$page_id  = (int) $GLOBALS['wp_test_queried_object_id'];
set_transient( 'twp_crawler_lookup_' . md5( $page_id . '|de|' . TranslationStore::cache_generation_for( 'de' ) ), [ 'map' => [ 'Call us today.' => 'Rufen Sie uns heute an.' ], 'complete' => false ], 600 );
$GLOBALS['si_requests'] = [];
$html                   = $response->render( PAGE );
assert_true( false !== strpos( $html, '<p>Rufen Sie uns heute an.</p>' ) && false !== strpos( $html, '<h1>Contact</h1>' ), 'The cached page map is applied as far as it goes, got ' . $html );
nothing_sent( 'A signed-in page with only a cached map' );

$response = seed_request( 'de', true );
$html     = $response->render( PAGE );
assert_true( PAGE === $html, 'With nothing stored, the page is served as written' );
nothing_sent( 'A signed-in page with nothing stored' );

// --- The output handler holds the page to its end and honours a clean ---
$response = seed_request( 'de', true );
store_translation( $pairs );
$first  = $response->collect( substr( PAGE, 0, 60 ), PHP_OUTPUT_HANDLER_START );
$second = $response->collect( substr( PAGE, 60 ), PHP_OUTPUT_HANDLER_FINAL );
assert_true( '' === $first && false !== strpos( $second, '<h1>Kontakt</h1>' ) && 0 === strpos( $second, '<html' ), 'A page flushed in parts is translated whole at its end' );
$response->collect( 'discarded', PHP_OUTPUT_HANDLER_START );
$after_clean = $response->collect( PAGE, PHP_OUTPUT_HANDLER_CLEAN | PHP_OUTPUT_HANDLER_FINAL );
assert_true( false === strpos( $after_clean, 'discarded' ) && false !== strpos( $after_clean, '<h1>Kontakt</h1>' ), 'Output another plugin cleaned away is not served' );

// --- Pages that stay as before ---
$response = seed_request( 'de', true );
$GLOBALS['si_screen'] = 'checkout';
assert_true( ! SignedInResponse::is_active(), 'A shop personal screen stays local-only and untranslated by the site' );
assert_true( false === ( script_context()['server_translated'] ?? null ), 'The runtime of a shop personal screen is not told otherwise' );

$response = seed_request( 'de', true );
$GLOBALS['si_screen'] = 'account';
assert_true( ! SignedInResponse::is_active(), 'An account screen stays as before' );

$response = seed_request( 'de', false );
assert_true( ! SignedInResponse::is_active(), 'An anonymous visitor keeps the browser-delivered translation' );
assert_true( false === ( script_context()['server_translated'] ?? null ) && false === ( script_context()['personal'] ?? null ), 'The anonymous runtime is unchanged' );

$response = seed_request( 'de', false, [], GOOGLEBOT );
assert_true( ! SignedInResponse::is_active() && CrawlerResponse::is_active(), 'A search engine keeps the crawler response' );

$response = seed_request( '', true );
assert_true( ! SignedInResponse::is_active(), 'A signed-in page on its plain address is left alone' );

$response = seed_request( 'de', true );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
assert_true( ! SignedInResponse::is_active(), 'The editor gets the page as written' );
unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );

$response = seed_request( 'de', true );
$GLOBALS['wp_test_is_preview'] = true;
assert_true( ! SignedInResponse::is_active(), 'A preview is left as written' );

$response = seed_request( 'de', true );
$_SERVER['REQUEST_METHOD'] = 'POST';
assert_true( ! SignedInResponse::is_active(), 'A form post is left alone' );

// --- The signed-in response stays out of page caches ---
$response = seed_request( 'de', true );
$GLOBALS['wp_test_sent_headers'] = [];
( new SEO( 'translatewp', TRANSLATEWP_VERSION ) )->prevent_personalized_page_caching();
assert_true( in_array( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private', $GLOBALS['wp_test_sent_headers'], true ), 'A signed-in translated page is sent private and no-store, sent ' . wp_json_encode( $GLOBALS['wp_test_sent_headers'] ) );
assert_true( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'Page cache plugins are told not to store it' );

LanguageUrl::set_requested_locale( '' );
unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['wp_test_after_request'] );

if ( $failures > 0 ) {
	fwrite( STDERR, "SignedInResponseTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "SignedInResponseTest: all assertions passed\n";
