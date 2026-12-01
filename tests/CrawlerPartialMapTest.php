<?php

declare(strict_types=1);

// A page the site read gives its crawler the texts the service's cache holds,
// even when it holds only some of them; the page is still served translated
// only when no text on it is left without a translation.

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\LanguageUrl;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Components\TranslationStore;
use TranslateWP\Functionality\CrawlerResponse;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '1.2.0' );
}

$failures = 0;

function cpm_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

const CPM_GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

function cpm_hash( string $payload ): string {
	return TranslationFingerprint::compute_hash( $payload, TranslationProxySettings::default_locale(), 'de', 'text-flow', TranslationProxySettings::ai_settings( 'de' ) );
}

/** A read page whose read segments are $read ([ source => translation or null when the cache lacks it ]). */
function cpm_site( array $read ): CrawlerResponse {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'site-token' ],
			'setup'     => [ 'ended' => true ],
			'languages' => [ 'list' => [
				'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ],
				'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
			] ],
		]
	);
	$page_id                                                           = (int) wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Contact', 'post_status' => 'publish' ] );
	$GLOBALS['cpm_page_id']                                            = $page_id;
	$GLOBALS['wp_test_post_type_map']                                  = [ $page_id => 'page' ];
	$GLOBALS['wp_test_permalinks'][ $page_id ]                         = 'https://example.com/contact/';
	$GLOBALS['wp_test_url_to_postid']['https://example.com/contact/'] = $page_id;
	$GLOBALS['wp_test_queried_object_id']                              = $page_id;
	$GLOBALS['wp_test_is_singular']                                    = true;
	$queue = new IndexQueue();
	$queue->enqueue_read( [ [ 'object_type' => 'page', 'object_id' => $page_id, 'url' => 'https://example.com/contact/', 'priority' => 1 ] ] );
	$claimed = $queue->claim_batch( IndexQueue::STAGE_EXTRACT, 1 );
	$items   = [];
	foreach ( array_keys( $read ) as $n => $source ) {
		$items[] = [ 'groupId' => 'g' . $n, 'markerPayload' => '⟪item_0001⟫' . $source, 'contextKind' => 'text-flow' ];
	}
	$queue->append_extraction( (int) $claimed[0]['id'], $items, true );
	foreach ( $read as $source => $translated ) {
		$GLOBALS['wp_test_cache_lookup_items'][ cpm_hash( '⟪item_0001⟫' . $source ) ] = null === $translated ? null : '⟪item_0001⟫' . $translated;
	}
	$_SERVER['HTTP_USER_AGENT'] = CPM_GOOGLEBOT;
	$_SERVER['REQUEST_METHOD']  = 'GET';
	LanguageUrl::set_requested_locale( 'de' );
	CrawlerResponse::reset();
	TranslationStore::flush_read_cache();

	return new CrawlerResponse( 'translatewp', TRANSLATEWP_VERSION );
}

function cpm_store( array $pairs ): void {
	$segments = [];
	$answers  = [];
	foreach ( array_keys( $pairs ) as $n => $source ) {
		$segments[]             = [ 'hash' => 's' . $n, 'markerPayload' => '⟪item_0001⟫' . $source ];
		$answers[ 's' . $n ]    = '⟪item_0001⟫' . $pairs[ $source ];
	}
	TranslationStore::record_pending( 'https://example.com/contact/', $GLOBALS['cpm_page_id'], 'de', 'en', $segments );
	TranslationStore::resolve_pending( 'https://example.com/contact/', $GLOBALS['cpm_page_id'], 'de', static fn ( string $locale, array $hashes ): array => array_intersect_key( $answers, array_flip( $hashes ) ) );
}

const CPM_HTML = '<html lang="de"><head><title>Contact</title></head><body><h1>Contact</h1><p>Call us today.</p></body></html>';

// A read segment the cache lacks no longer blocks the page when the texts left on the page are covered by the rest and the store.
$response = cpm_site( [ 'Contact' => 'Kontakt', 'A banner that was removed' => null ] );
cpm_store( [ 'Call us today.' => 'Rufen Sie uns heute an.' ] );
$html = $response->render( CPM_HTML );
cpm_check( false !== strpos( $html, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), 'A page covered by its partial read map and its store is served translated, got ' . $html );
cpm_check( ! isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'Served translated, it sends no Retry-After' );

// A text nothing covers still sends the original page: nothing is served partly translated.
$response = cpm_site( [ 'Contact' => 'Kontakt', 'A banner that was removed' => null ] );
$html     = $response->render( str_replace( '<p>Call us today.</p>', '<p>Call us today.</p><p>Unknown text.</p>', CPM_HTML ) );
cpm_check( false !== strpos( $html, '<h1>Contact</h1>' ) && false === strpos( $html, 'Kontakt' ), 'A page with an uncovered text is served as the original, got ' . $html );
cpm_check( isset( CrawlerResponse::sent_headers()['Retry-After'] ), 'The original page asks the crawler to come back' );

// With nothing in the store, the read map alone is not enough for a page that has other texts.
$response = cpm_site( [ 'Contact' => 'Kontakt' ] );
$html     = $response->render( CPM_HTML );
cpm_check( false !== strpos( $html, '<h1>Contact</h1>' ), 'A page whose other text has no translation is served as the original, got ' . $html );

// Store segments still waiting for their translation keep the store out, but the read map is used.
$response = cpm_site( [ 'Contact' => 'Kontakt', 'Call us today.' => 'Rufen Sie uns heute an.' ] );
TranslationStore::record_pending( 'https://example.com/contact/', $GLOBALS['cpm_page_id'], 'de', 'en', [ [ 'hash' => 'p1', 'markerPayload' => '⟪item_0001⟫Something still waiting' ] ] );
$html = $response->render( CPM_HTML );
cpm_check( false !== strpos( $html, '<h1>Kontakt</h1><p>Rufen Sie uns heute an.</p>' ), 'A complete read map is served although the store has a segment pending, got ' . $html );

if ( $failures > 0 ) {
	fwrite( STDERR, "CrawlerPartialMapTest failed with {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "CrawlerPartialMapTest passed\n";
