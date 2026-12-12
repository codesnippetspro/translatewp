<?php

declare(strict_types=1);

use function TranslateWP\Components\class_exists;

use TranslateWP\Components\TranslationProxyDedupe;
use TranslateWP\Components\TranslationProxyStorage;
use TranslateWP\Components\TranslationProxyRateLimit;

require_once __DIR__ . '/fixtures/formatting-runtime.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;

function assert_true( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		$failures++;
	}
}

function assert_wp_error_code( $result, string $code ): void {
	assert_true( is_wp_error( $result ), "Expected WP_Error for {$code}" );
	if ( is_wp_error( $result ) ) {
		assert_true( $code === $result->get_error_code(), "Expected error code {$code}, got " . $result->get_error_code() );
	}
}

$site_id     = '00000000-0000-4000-8000-000000000001';
$target_lang = 'lv';
$segment     = str_repeat( 'a', 64 );

// --- Claim lifecycle: claim, duplicate, release, reclaim ---
wp_test_reset( [] );
$first = TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment );
assert_true( true === $first, 'First segment claim must succeed' );

$concurrent_loser = TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment );
assert_wp_error_code( $concurrent_loser, 'duplicate_segment' );

TranslationProxyStorage::release_segment( $site_id, $target_lang, $segment );
$retry = TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment );
assert_true( true === $retry, 'Released segment claim must allow retry' );

// --- Claim isolation: other language and other site are independent ---
$other_lang = TranslationProxyStorage::claim_segment( $site_id, 'de', $segment );
assert_true( true === $other_lang, 'Same segment in another language must claim independently' );
$other_site = TranslationProxyStorage::claim_segment( '00000000-0000-4000-8000-000000000002', $target_lang, $segment );
assert_true( true === $other_site, 'Same segment for another site must claim independently' );

// --- Claim expiry: expired claims reclaim (TTL = dedupe window) ---
wp_test_reset( [] );
TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment );
$claims_key = TranslationProxyStorage::claims_key( $site_id, $target_lang );
assert_true(
	( (array) json_decode( (string) get_option( $claims_key ), true ) )[ $segment ] === time() + TranslationProxyDedupe::window_seconds(),
	'Claim TTL must equal the dedupe window'
);
update_option( $claims_key, (string) wp_json_encode( [ $segment => time() - 1 ] ), false );
assert_true( ! TranslationProxyStorage::segment_claimed( $site_id, $target_lang, $segment ), 'An expired claim is no claim' );
$after_expiry = TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment );
assert_true( true === $after_expiry, 'Expired segment claim must allow a new claim' );

// --- Invalid claim params ---
assert_wp_error_code( TranslationProxyStorage::claim_segment( '', $target_lang, $segment ), 'invalid_parameter' );
assert_wp_error_code( TranslationProxyStorage::claim_segment( $site_id, '', $segment ), 'invalid_parameter' );
assert_wp_error_code( TranslationProxyStorage::claim_segment( $site_id, $target_lang, '' ), 'invalid_parameter' );

// --- Storage failure surfaces as 503 ---
wp_test_reset( [] );
$GLOBALS['wp_test_option_update_fail'] = true;
assert_wp_error_code( TranslationProxyStorage::claim_segment( $site_id, $target_lang, $segment ), 'storage_unavailable' );
$GLOBALS['wp_test_option_update_fail'] = false;

// --- Rate limit: within limit passes, over limit blocks, keeps counting ---
wp_test_reset( [] );
for ( $i = 1; $i <= 5; $i++ ) {
	$result = TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.10', 5, 60 );
	assert_true( true === $result, "Rate limit request {$i}/5 must pass" );
}
$limited = TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.10', 5, 60 );
assert_wp_error_code( $limited, 'rate_limited' );

// --- Rate limit isolation: another IP and another bucket are independent ---
assert_true(
	true === TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.99', 5, 60 ),
	'Another IP must have its own counter'
);
assert_true(
	true === TranslationProxyStorage::increment_rate_limit( 'status', $site_id, '203.0.113.10', 5, 60 ),
	'Another bucket must have its own counter'
);

// --- Rate limit window expiry resets the counter ---
$rate_key = TranslationProxyStorage::rate_limit_key( 'mutation', $site_id, '203.0.113.10', 60 );
$GLOBALS['wp_test_transient_expirations'][ $rate_key ] = time() - 1;
assert_true(
	true === TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.10', 5, 60 ),
	'Expired window must reset the counter'
);
assert_true( 1 === (int) get_transient( $rate_key ), 'Counter must restart at 1 after the window expires' );

// --- A refused request does not count, and the window does not move ---
wp_test_reset( [] );
$window_key = TranslationProxyStorage::rate_limit_key( 'mutation', $site_id, '203.0.113.20', 60 );
for ( $i = 0; $i < 5; $i++ ) {
	TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.20', 5, 60 );
}
$ends_at = time() + 10;
$GLOBALS['wp_test_transient_expirations'][ $window_key ]                                            = $ends_at;
$GLOBALS['wp_test_transient_expirations'][ TranslationProxyStorage::rate_limit_reset_key( $window_key ) ] = $ends_at;
$GLOBALS['wp_test_transients'][ TranslationProxyStorage::rate_limit_reset_key( $window_key ) ]             = $ends_at;
for ( $i = 0; $i < 3; $i++ ) {
	$refused = TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.20', 5, 60 );
	assert_wp_error_code( $refused, 'rate_limited' );
}
assert_true( 5 === (int) get_transient( $window_key ), 'Refused requests must not add to the counter, got ' . (int) get_transient( $window_key ) );
assert_true( $ends_at === ( $GLOBALS['wp_test_transient_expirations'][ $window_key ] ?? null ), 'Refused requests must not push the window end back' );
$refused_data = is_wp_error( $refused ) ? $refused->get_error_data() : [];
assert_true( isset( $refused_data['retry_after'] ) && $refused_data['retry_after'] >= 1 && $refused_data['retry_after'] <= 10, 'A refusal must carry the seconds until the window ends, got ' . wp_json_encode( $refused_data ) );

wp_test_reset( [] );
$slide_key = TranslationProxyStorage::rate_limit_key( 'mutation', $site_id, '203.0.113.21', 60 );
TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.21', 5, 60 );
$slide_ends = time() + 10;
$GLOBALS['wp_test_transient_expirations'][ $slide_key ]                                            = $slide_ends;
$GLOBALS['wp_test_transient_expirations'][ TranslationProxyStorage::rate_limit_reset_key( $slide_key ) ] = $slide_ends;
$GLOBALS['wp_test_transients'][ TranslationProxyStorage::rate_limit_reset_key( $slide_key ) ]             = $slide_ends;
TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.21', 5, 60 );
assert_true( 2 === (int) get_transient( $slide_key ), 'An accepted request inside the window adds to the counter' );
assert_true( $slide_ends === ( $GLOBALS['wp_test_transient_expirations'][ $slide_key ] ?? null ), 'An accepted request must not push the window end back' );

wp_test_reset( [] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'Missing first-pass state uses the normal limit for its first request' );
assert_true( 2000 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'A persisted first observation enables the 2000-item first-pass limit' );
$observed = get_option( TranslationProxyRateLimit::FIRST_PASS_OPTION );
$record = $observed[ $site_id ]['de'];
TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' );
assert_true( $record === get_option( TranslationProxyRateLimit::FIRST_PASS_OPTION )[ $site_id ]['de'], 'Visitors cannot move first observation forward' );
$observed[ $site_id ]['de']['observed_at'] = time() - 14 * DAY_IN_SECONDS;
update_option( TranslationProxyRateLimit::FIRST_PASS_OPTION, $observed );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'The first-pass allowance expires after fourteen days' );
TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' );
assert_true( 2000 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' ), 'One language expiry does not affect a new language' );
$grace = get_option( TranslationProxyRateLimit::FIRST_PASS_OPTION );
$grace[ $site_id ]['es']['observed_at'] = time() - 21;
update_option( TranslationProxyRateLimit::FIRST_PASS_OPTION, $grace );
TranslationProxyRateLimit::complete_first_pass( $site_id, 'es' );
update_option( 'translatewp_index_reported_languages', [ 'es' ] );
assert_true( 2000 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' ), 'A spine completed after 21 seconds preserves the first 600 seconds for visitors' );
$grace = get_option( TranslationProxyRateLimit::FIRST_PASS_OPTION );
$grace[ $site_id ]['es']['observed_at'] = time() - 600;
update_option( TranslationProxyRateLimit::FIRST_PASS_OPTION, $grace );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' ), 'Completion restores 400 once the minimum 600 seconds have elapsed' );
update_option( 'translatewp_index_reported_languages', [] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' ), 'Clearing reported languages for retranslation cannot renew the allowance' );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( 'another-site', 'de' ), 'A different site starts without trusted first-pass state' );
wp_test_reset( [] );
update_option( 'translatewp_index_reported_languages', [ 'de' ] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'Already reported languages seed as completed' );
update_option( 'translatewp_index_reported_languages', [] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'A seeded completion survives retranslation' );
update_option( TranslationProxyRateLimit::FIRST_PASS_OPTION, 'invalid' );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' ), 'Corrupt state cannot grant extra item capacity' );

wp_test_reset( [] );
update_option( 'translatewp_index_reported_languages', [ 'de' ] );
TranslationProxyRateLimit::miss_items_limit( $site_id, 'es' );
update_option( 'translatewp_index_reported_languages', [] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'Seed every reported language before retranslation can clear the list' );
assert_true( ! \TranslateWP\Components\TranslationFormatting::is_free( '⟪x⟫Paid text⟪x⟫100', 'en', 'de' ), 'Duplicate marker ids cannot hide paid text from the exemption check' );

assert_true( '4302552a498eeb989ea7a6e524bc82efab596aaf63d27a557c34badcde3e986e' === hash_file( 'sha256', __DIR__ . '/fixtures/numeric-formatting-eligibility.json' ), 'The shared service eligibility fixture has the same pinned bytes in both repositories' );
wp_test_reset( [] );
TranslationProxyRateLimit::complete_first_pass( $site_id, 'fr' );
assert_true( 2000 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'fr' ), 'A new language first observed at index completion still receives its visitor window' );
TranslationProxyStorage::increment_rate_limit( 'partial', $site_id, '203.0.113.10', 400, 600, 398 );
$partial_key = TranslationProxyStorage::rate_limit_key( 'partial', $site_id, '203.0.113.10', 600 );
$end = get_transient( TranslationProxyStorage::rate_limit_reset_key( $partial_key ) );
$admission = TranslationProxyStorage::increment_rate_limit( 'partial', $site_id, '203.0.113.10', 400, 600, 4, true );
assert_true( is_array( $admission ) && 2 === $admission['accepted'] && 400 === get_transient( $partial_key ), 'One reservation admits only the remaining room and charges its count once' );
assert_true( $end === get_transient( TranslationProxyStorage::rate_limit_reset_key( $partial_key ) ), 'A partial reservation preserves the fixed window end' );
assert_wp_error_code( TranslationProxyStorage::increment_rate_limit( 'partial', $site_id, '203.0.113.10', 400, 600, 4, true ), 'rate_limited' );

wp_test_reset( [] );
update_option( 'translatewp_index_reported_languages', [ 'de' ] );
update_option( TranslationProxyRateLimit::FIRST_PASS_OPTION, [ $site_id => [ 'de' => [ 'observed_at' => time(), 'completed' => 'invalid', 'grace_eligible' => true ] ] ] );
assert_true( 400 === TranslationProxyRateLimit::miss_items_limit( $site_id, 'de' ), 'Seeding an old language cannot promote a corrupt completion record into a visitor grace window' );

$format_vectors = json_decode( file_get_contents( __DIR__ . '/fixtures/numeric-formatting-eligibility.json' ), true );
foreach ( $format_vectors as $vector ) {
    $expected = class_exists( '\NumberFormatter' ) ? $vector['free'] : $vector['withoutIntl'];
    assert_true( $expected === \TranslateWP\Components\TranslationFormatting::is_free( $vector['payload'], $vector['source'], $vector['target'] ), 'Formatting eligibility matches the service fixture: ' . wp_json_encode( $vector ) );
}

// --- Invalid rate limit params ---
assert_wp_error_code( TranslationProxyStorage::increment_rate_limit( '', $site_id, '203.0.113.10', 5, 60 ), 'invalid_parameter' );
assert_wp_error_code( TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '', 5, 60 ), 'invalid_parameter' );
assert_wp_error_code( TranslationProxyStorage::increment_rate_limit( 'mutation', $site_id, '203.0.113.10', 0, 60 ), 'invalid_parameter' );

// --- Job language map: remember, read, forget, expiry ---
wp_test_reset( [] );
$job_id = '00000000-0000-4000-8000-0000000000aa';
assert_true( true === TranslationProxyStorage::remember_job_languages( $job_id, 'en', 'lv' ), 'Job languages must store' );
assert_true(
	[ 'sourceLang' => 'en', 'targetLang' => 'lv' ] === TranslationProxyStorage::job_languages( $job_id ),
	'Job languages must read back'
);

TranslationProxyStorage::forget_job_languages( $job_id );
assert_true( null === TranslationProxyStorage::job_languages( $job_id ), 'Forgotten job languages must be gone' );

TranslationProxyStorage::remember_job_languages( $job_id, 'en', 'lv' );
$GLOBALS['wp_test_transient_expirations'][ TranslationProxyStorage::job_lang_key( $job_id ) ] = time() - 1;
assert_true( null === TranslationProxyStorage::job_languages( $job_id ), 'Expired job languages must be gone' );

assert_wp_error_code( TranslationProxyStorage::remember_job_languages( '', 'en', 'lv' ), 'invalid_parameter' );
assert_true( null === TranslationProxyStorage::job_languages( '' ), 'Empty job id must read as null' );

// --- Atomic claim on a persistent object cache (audit hardening) ---
wp_test_reset( [] );
$GLOBALS['wp_test_ext_object_cache'] = true;
$claim_site = '00000000-0000-4000-8000-000000000001';
$first_ext  = TranslationProxyStorage::claim_segment( $claim_site, 'es', str_repeat( 'c', 64 ) );
assert_true( true === $first_ext, 'First claim on object cache succeeds via wp_cache_add' );
$dup_ext = TranslationProxyStorage::claim_segment( $claim_site, 'es', str_repeat( 'c', 64 ) );
assert_wp_error_code( $dup_ext, 'duplicate_segment' );
// Release must clear the object-cache key so a re-claim can succeed.
TranslationProxyStorage::release_segment( $claim_site, 'es', str_repeat( 'c', 64 ) );
$reclaim_ext = TranslationProxyStorage::claim_segment( $claim_site, 'es', str_repeat( 'c', 64 ) );
assert_true( true === $reclaim_ext, 'Released object-cache claim must allow a re-claim' );
$GLOBALS['wp_test_ext_object_cache'] = false;

if ( $failures > 0 ) {
	fwrite( STDERR, "TranslationProxyStorageTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "TranslationProxyStorageTest: all assertions passed\n";
