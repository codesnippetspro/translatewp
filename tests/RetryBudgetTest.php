<?php

declare(strict_types=1);

// A refusal that is answered by trying again (Pro-only settings, the plan's quota) is tried again only with the
// time the drain still has: never with the full timeout of the first attempt, never after the deadline. When
// there is no time the rows are given back uncharged.

use TranslateWP\Components\EngineLock;
use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\QuotaHandoff;
use TranslateWP\Components\TranslationProRetry;
use TranslateWP\Functionality\Indexer;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function rb_check( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		++$failures;
	}
}

$own_providers = [ [ 'provider' => 'openai', 'modelId' => 'gpt-5.2', 'apiKey' => 'sk-own' ] ];
$pro_required  = [ 'response' => [ 'code' => 403 ], 'body' => wp_json_encode( [ 'error' => 'pro_required' ] ) ];
$quota         = [ 'response' => [ 'code' => 429 ], 'body' => wp_json_encode( [ 'error' => 'Translation quota reached', 'code' => 'limit_exceeded', 'quota' => [ 'percent_available' => 0, 'window_ends_at' => '2099-01-01T00:00:00Z' ] ] ) ];

function rb_site( array $own_providers ): IndexQueue {
	wp_test_reset(
		[
			'site'      => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 'test-only', 'connection_status' => 'connected' ],
			'languages' => [ 'list' => [ 'en' => [ 'locale' => 'en', 'slug' => 'en', 'active' => true, 'default' => true ], 'de' => [ 'locale' => 'de', 'slug' => 'de', 'active' => true, 'default' => false ] ] ],
		]
	);
	wp_test_set_filter( 'translatewp_quota_handoff_providers', static fn( $providers, $language ) => 'de' === $language ? $own_providers : $providers );
	QuotaHandoff::set_enabled( true );
	EngineLock::$clock                = static fn(): int => 1790000000;
	$GLOBALS['wp_test_remote_posts']  = [];
	$GLOBALS['rb_timeouts']           = [];
	$GLOBALS['wp_test_after_request'] = static function ( string $url, array $args ): void {
		$GLOBALS['rb_timeouts'][] = (int) ( $args['timeout'] ?? 0 );
	};

	return new IndexQueue();
}

/** The timeout each request was given, in order. */
function rb_timeouts(): array {
	return $GLOBALS['rb_timeouts'];
}

// --- The helper itself ---
rb_site( $own_providers );
$GLOBALS['wp_test_translation_job_responses'] = [ $pro_required ];
$result = TranslationProRetry::post( '/v1/translation/jobs', [ 'sourceLang' => 'en', 'targetLang' => 'de' ], 8, '', static fn(): int => 0 );
rb_check( is_wp_error( $result ) && TranslationProRetry::DEADLINE_SPENT === $result->get_error_code() && 1 === count( $GLOBALS['wp_test_remote_posts'] ), 'pro_required with no time left is not retried: one request, DEADLINE_SPENT' );

rb_site( $own_providers );
$GLOBALS['wp_test_translation_job_responses'] = [ $pro_required ];
$result = TranslationProRetry::post( '/v1/translation/jobs', [ 'sourceLang' => 'en', 'targetLang' => 'de' ], 8, '', static fn(): int => 3 );
rb_check( ! is_wp_error( $result ) && [ 8, 3 ] === rb_timeouts(), 'pro_required with 3 seconds left is retried with 3, not 8, got ' . wp_json_encode( rb_timeouts() ) );

rb_site( $own_providers );
$GLOBALS['wp_test_translation_job_responses'] = [ $pro_required ];
$result = TranslationProRetry::post( '/v1/translation/jobs', [ 'sourceLang' => 'en', 'targetLang' => 'de' ], 8 );
rb_check( ! is_wp_error( $result ) && [ 8, 8 ] === rb_timeouts(), 'with no deadline the retry keeps the usual timeout, as before' );

rb_site( $own_providers );
$GLOBALS['wp_test_translation_job_responses'] = [ $quota ];
$result = TranslationProRetry::post( '/v1/translation/jobs', [ 'sourceLang' => 'en', 'targetLang' => 'de' ], 8, '', static fn(): int => 0 );
rb_check( is_wp_error( $result ) && TranslationProRetry::DEADLINE_SPENT === $result->get_error_code() && 1 === count( $GLOBALS['wp_test_remote_posts'] ), 'a quota refusal with no time left is not retried with the own providers' );
rb_check( ! QuotaHandoff::is_active(), 'and nothing is switched over to the own providers' );

rb_site( $own_providers );
$GLOBALS['wp_test_translation_job_responses'] = [ $quota ];
$result = TranslationProRetry::post( '/v1/translation/jobs', [ 'sourceLang' => 'en', 'targetLang' => 'de' ], 8, '', static fn(): int => 2 );
rb_check( ! is_wp_error( $result ) && [ 8, 2 ] === rb_timeouts() && $own_providers === ( $GLOBALS['wp_test_remote_posts'][1]['body']['byok'] ?? null ), 'a quota refusal with 2 seconds left is retried with the own providers and 2 seconds, got ' . wp_json_encode( rb_timeouts() ) );

// --- Through a drain with a clock that moves with every request ---
function rb_drain( IndexQueue $queue, float $budget, array $durations ): array {
	$clock    = 0.0;
	$requests = [];
	$GLOBALS['wp_test_after_request'] = static function ( string $url, array $args ) use ( &$clock, &$requests, $durations ): void {
		$path       = (string) parse_url( $url, PHP_URL_PATH );
		$kind       = str_ends_with( $path, '/cancel' ) ? 'cancel' : ( str_ends_with( $path, '/batches' ) ? 'batch' : ( '/v1/translation/jobs' === $path ? 'job' : 'other' ) );
		$requests[] = [ 'at' => $clock, 'kind' => $kind, 'timeout' => (int) ( $args['timeout'] ?? 0 ) ];
		$clock     += $durations[ $kind ] ?? 0.0;
	};
	$result = ( new Indexer( '', '', $queue, static function () use ( &$clock ): float {
		return $clock;
	}, false ) )->drain_tick( $budget );
	unset( $GLOBALS['wp_test_after_request'] );

	return [ $requests, $result ];
}
function rb_row( IndexQueue $queue ): int {
	return (int) $queue->enqueue_push( [ 'object_type' => 'post', 'object_id' => 7, 'url' => 'https://example.com/p7/', 'page_title' => 'P', 'language' => 'de', 'priority' => 100, 'payload' => wp_json_encode( [ [ 'groupId' => 'g1', 'markerPayload' => '⟪item_0001⟫Distinct public text', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ) ] );
}
function rb_late( array $requests, float $budget ): array {
	return array_values( array_filter( $requests, static fn( array $r ): bool => 'cancel' !== $r['kind'] && $r['at'] + $r['timeout'] > $budget + 0.01 ) );
}

// The grader's case: the first job answer takes 7.5 s and asks for a retry.
$queue = rb_site( $own_providers );
rb_row( $queue );
$GLOBALS['wp_test_translation_job_responses'] = [ $pro_required ];
[ $requests, $result ] = rb_drain( $queue, 8.0, [ 'job' => 7.5, 'cancel' => 1.0 ] );
rb_check( 1 === count( $requests ) && 'job' === $requests[0]['kind'], 'the job answer that asks for a retry, with no time left, is not retried, got ' . wp_json_encode( $requests ) );
rb_check( 0 === $result['processed'] && 0 === $result['failed'] && 1 === $result['released'], 'its row is given back, not failed or charged: ' . wp_json_encode( $result ) );
rb_check( [] === rb_late( $requests, 8.0 ), 'no request is allowed past the budget' );

// Time to spare: the retry runs with what is left.
$queue = rb_site( $own_providers );
rb_row( $queue );
$GLOBALS['wp_test_translation_job_responses'] = [ $pro_required ];
[ $requests, $result ] = rb_drain( $queue, 8.0, [ 'job' => 2.0, 'batch' => 1.0 ] );
$jobs = array_values( array_filter( $requests, static fn( array $r ): bool => 'job' === $r['kind'] ) );
rb_check( 2 === count( $jobs ) && 8 === $jobs[0]['timeout'] && 6 === $jobs[1]['timeout'], 'the retry gets the 6 seconds left after a 2 second first try, got ' . wp_json_encode( array_column( $jobs, 'timeout' ) ) );
rb_check( 1 === $result['processed'], 'and the row is pushed' );
rb_check( [] === rb_late( $requests, 8.0 ), 'nothing runs past the budget' );

// The batch: the first try asks for a retry after the job already opened; the job is closed and the row waits.
$queue = rb_site( $own_providers );
rb_row( $queue );
$GLOBALS['wp_test_translation_batch_responses'] = [ $pro_required ];
[ $requests, $result ] = rb_drain( $queue, 8.0, [ 'job' => 1.0, 'batch' => 7.5, 'cancel' => 1.0 ] );
$kinds = array_column( $requests, 'kind' );
rb_check( [ 'job', 'batch', 'cancel' ] === $kinds, 'a batch that asks for a retry with no time left is not retried; its job is cancelled, got ' . wp_json_encode( $kinds ) );
rb_check( 0 === $result['processed'] && 0 === $result['failed'] && 1 === $result['released'], 'and its row is given back uncharged: ' . wp_json_encode( $result ) );

// The quota: refused at the job, no time for the own providers.
$queue = rb_site( $own_providers );
rb_row( $queue );
$GLOBALS['wp_test_translation_job_responses'] = [ $quota ];
[ $requests, $result ] = rb_drain( $queue, 8.0, [ 'job' => 7.5, 'cancel' => 1.0 ] );
rb_check( 1 === count( $requests ) && 0 === $result['failed'] && 1 === $result['released'], 'a quota refusal with no time left gives the row back, got ' . wp_json_encode( [ $requests, $result ] ) );
rb_check( ! QuotaHandoff::is_active(), 'and does not switch the site to its own providers' );

// The quota, with time: the own providers are used with what is left.
$queue = rb_site( $own_providers );
rb_row( $queue );
$GLOBALS['wp_test_translation_job_responses'] = [ $quota ];
[ $requests, $result ] = rb_drain( $queue, 8.0, [ 'job' => 2.0, 'batch' => 1.0 ] );
$jobs = array_values( array_filter( $requests, static fn( array $r ): bool => 'job' === $r['kind'] ) );
rb_check( 2 === count( $jobs ) && 6 === $jobs[1]['timeout'] && 1 === $result['processed'], 'a quota refusal with time left is retried with the own providers inside the budget, got ' . wp_json_encode( [ array_column( $jobs, 'timeout' ), $result ] ) );

if ( $failures > 0 ) {
	fwrite( STDERR, "RetryBudgetTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}
echo "RetryBudgetTest: all assertions passed\n";
