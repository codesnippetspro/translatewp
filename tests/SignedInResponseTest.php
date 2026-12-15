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
function is_feed(): bool {
	return ! empty( $GLOBALS['si_feed'] );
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
	$GLOBALS['si_feed']                                               = false;
	$GLOBALS['wp_test_doing_ajax']                                    = false;
	$GLOBALS['wp_test_is_admin']                                      = false;
	SignedInResponse::$headers                                        = static fn (): array => [];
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
assert_true( true === ( script_context()['server_translates'] ?? null ), 'The runtime is told the site translates the signed-in person\'s pages' );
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

// --- The buffer, through PHP's own output buffering ---
/** Runs $body inside the response's buffer, inside a capturing buffer, and returns what reached the visitor. */
function through_buffer( SignedInResponse $response, callable $body ): string {
	ob_start();
	$level = ob_get_level();
	$response->start();
	$body();
	while ( ob_get_level() > $level ) {
		ob_end_flush();
	}

	return (string) ob_get_clean();
}

$response = seed_request( 'de', true );
store_translation( $pairs );
$out = through_buffer( $response, static function (): void {
	echo PAGE;
} );
assert_true( false !== strpos( $out, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), 'A whole page handed over at the end is translated, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo 'Discarded by another plugin';
	ob_clean();
	echo PAGE;
} );
assert_true( false === strpos( $out, 'Discarded' ), 'Output another plugin cleaned away never comes back, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo substr( PAGE, 0, 60 );
	ob_flush();
	echo substr( PAGE, 60 );
} );
assert_true( PAGE === $out, 'A page streamed with a flush passes as it came, untranslated and unheld, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	ob_end_clean();
} );
assert_true( '' === $out, 'A buffer another plugin ended clean outputs nothing, got ' . $out );

$taken = '';
$out   = through_buffer( $response, static function () use ( &$taken ): void {
	echo PAGE;
	$taken = (string) ob_get_clean();
} );
assert_true( '' === $out && PAGE === $taken, 'A plugin taking the buffer gets the page as written' );

$download = "%PDF-1.7\n<html>Contact</html>";
$out      = through_buffer( $response, static function () use ( $download ): void {
	echo $download;
} );
assert_true( $download === $out, 'A download is passed as it came, got ' . $out );

// --- Only a response that ends as an HTML page is translated: the headers are read when the buffer ends ---
$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'Content-Type: text/html; charset=UTF-8', 'Content-Disposition: attachment; filename="report.html"' ];
} );
assert_true( PAGE === $out, 'An HTML file sent as a download, its headers set after the buffer opened, passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'Content-Type: application/octet-stream' ];
} );
assert_true( PAGE === $out, 'A response declared as another type passes as it came, got ' . $out );

$out = through_buffer( $response, static function (): void {
	echo PAGE;
	SignedInResponse::$headers = static fn (): array => [ 'Content-Type: text/html; charset=UTF-8' ];
} );
assert_true( false !== strpos( $out, '<h1>Kontakt</h1>' ), 'A response declared as an HTML page is translated, got ' . $out );
SignedInResponse::$headers = static fn (): array => [];

// --- Responses that are not a page are left alone ---
$response = seed_request( 'de', true );
$GLOBALS['si_feed'] = true;
assert_true( ! SignedInResponse::is_active(), 'A feed is left alone' );

$response = seed_request( 'de', true );
$GLOBALS['wp_test_doing_ajax'] = true;
assert_true( ! SignedInResponse::is_active(), 'An AJAX request is left alone' );

$response = seed_request( 'de', true );
$GLOBALS['wp_test_is_admin'] = true;
assert_true( ! SignedInResponse::is_active(), 'An admin screen is left alone' );

// --- The editor: the page as written, with the page's stored texts for the browser to apply ---
$response = seed_request( 'de', true );
store_translation( $pairs );
$_GET[ SignedInResponse::EDIT_MODE_PARAM ] = '1';
assert_true( ! SignedInResponse::is_active() && 'Kontakt' === ( SignedInResponse::editor_texts()['Contact'] ?? '' ), 'A page opened for the editor is served as written and carries its stored texts' );
$GLOBALS['wp_test_caps'] = [ 'manage_options' ];
$context = script_context();
assert_true( 'Kontakt' === ( $context['site_texts']['Contact'] ?? '' ), 'The editor\'s runtime gets the stored texts: ' . wp_json_encode( $context['site_texts'] ?? null ) );
$GLOBALS['si_screen'] = 'checkout';
assert_true( [] === SignedInResponse::editor_texts(), 'A shop personal screen gets no stored texts' );
$GLOBALS['si_screen'] = '';
$GLOBALS['wp_test_logged_in'] = false;
assert_true( [] === SignedInResponse::editor_texts(), 'A visitor with the edit parameter gets no stored texts' );
unset( $_GET[ SignedInResponse::EDIT_MODE_PARAM ] );
nothing_sent( 'The editor page' );

// --- A source-language page: the language switch loads the translated address ---
$response = seed_request( '', true );
assert_true( ! SignedInResponse::is_active() && true === ( script_context()['server_translates'] ?? null ), 'On the source language the runtime is told to load a translated address, not switch in place' );

// --- A signed-in person whose browser reads like a crawler gets the signed-in page, and nothing is sent ---
$response = seed_request( 'de', true, [ 'administrator' ], GOOGLEBOT );
store_translation( $pairs, [ 'A line never translated.' ] );
assert_true( ! CrawlerResponse::is_active() && SignedInResponse::is_active(), 'Signed in wins over a crawler user agent' );
if ( CrawlerResponse::is_active() ) {
	( new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION ) )->render( PAGE );
}
$html = $response->render( PAGE );
assert_true( false !== strpos( $html, '<h1>Kontakt</h1>' ), 'The signed-in page is translated from the store, got ' . $html );
nothing_sent( 'A signed-in page with a crawler user agent' );

// --- Pages that stay as before ---
$response = seed_request( 'de', true );
$GLOBALS['si_screen'] = 'checkout';
assert_true( ! SignedInResponse::is_active(), 'A shop personal screen stays local-only and untranslated by the site' );
assert_true( false === ( script_context()['server_translates'] ?? null ), 'The runtime of a shop personal screen is not told otherwise' );

$response = seed_request( 'de', true );
$GLOBALS['si_screen'] = 'account';
assert_true( ! SignedInResponse::is_active(), 'An account screen stays as before' );

$response = seed_request( 'de', false );
assert_true( ! SignedInResponse::is_active(), 'An anonymous visitor keeps the browser-delivered translation' );
assert_true( false === ( script_context()['server_translates'] ?? null ) && false === ( script_context()['personal'] ?? null ), 'The anonymous runtime is unchanged' );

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

// --- A REST request is left alone ---
$response = seed_request( 'de', true );
define( 'REST_REQUEST', true );
assert_true( ! SignedInResponse::is_active(), 'A REST request is left alone' );

LanguageUrl::set_requested_locale( '' );
unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['wp_test_after_request'] );

if ( $failures > 0 ) {
	fwrite( STDERR, "SignedInResponseTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "SignedInResponseTest: all assertions passed\n";
