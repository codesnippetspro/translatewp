<?php
/**
 * The service learns the site's own language from each job and takes it out of
 * the languages the site saved: the job's source language must be the same
 * code as the default language in the saved list, whatever shape the locale has.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\Options;
use TranslateWP\Components\SiteLanguageSync;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Functionality\Indexer;

$failures = 0;
function sl_check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		++$failures;
	}
}

foreach ( [ 'en', 'en-us', 'pt-BR' ] as $default ) {
	wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't', 'connection_status' => 'connected' ] ] );
	Options::update(
		'languages.list',
		[
			'fr'          => [ 'locale' => 'fr', 'slug' => 'fr', 'active' => true, 'default' => false ],
			'en'          => [ 'locale' => $default, 'slug' => 'en', 'active' => true, 'default' => true ],
			'de'          => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ],
		]
	);

	SiteLanguageSync::sync_active_languages();
	$saved = (array) ( end( $GLOBALS['wp_test_remote_puts'] )['body']['languages'] ?? [] );

	$queue = new IndexQueue();
	$queue->enqueue_push( [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'Seven', 'language' => 'fr', 'priority' => 100, 'payload' => wp_json_encode( [ [ 'groupId' => 'g', 'markerPayload' => '⟪item_0001⟫Some text', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
	( new Indexer( '', '', $queue, null, false ) )->drain_tick( 8.0 );
	$jobs   = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn ( array $post ): bool => '/v1/translation/jobs' === $post['path'] ) );
	$source = (string) ( $jobs[0]['body']['sourceLang'] ?? '' );

	sl_check( $default === TranslationProxySettings::default_locale(), "$default: the default locale is read as stored" );
	sl_check( in_array( $default, $saved, true ), "$default: the saved list holds the default as stored: " . wp_json_encode( $saved ) );
	sl_check( $default === $source, "$default: the job names the same code as its source, got '$source'" );
}

if ( $failures > 0 ) {
	fwrite( STDERR, "SourceLanguageCodeTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "SourceLanguageCodeTest: all assertions passed\n";
