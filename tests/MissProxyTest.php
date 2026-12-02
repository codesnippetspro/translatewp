<?php

declare(strict_types=1);

use function TranslateWP\Components\class_exists;

use TranslateWP\Components\IndexQueue;
use TranslateWP\Components\TranslationFingerprint;
use TranslateWP\Components\TranslationProxyRateLimit;
use TranslateWP\Components\TranslationProxySettings;
use TranslateWP\Functionality\Endpoints\TranslationJobs;
use TranslateWP\Functionality\Indexer;

require_once __DIR__ . '/fixtures/formatting-runtime.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

if ( ! defined( 'TRANSLATEWP_VERSION' ) ) {
	define( 'TRANSLATEWP_VERSION', '0.9.0' );
}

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

function make_request( string $method, array $params = [] ): WP_REST_Request {
	// A visitor's report always names the page it came from.
	if ( ! array_key_exists( 'url', $params ) ) {
		$params['url'] = home_url( '/about/' );
	}
	return new WP_REST_Request( $method, '/translatewp/v1/translation/miss', $params, [], '' );
}

/**
 * In-memory queue capturing enqueue_push rows so the endpoint tests need no
 * posts backend. The endpoint constructs its own IndexQueue, so this double
 * is injected through the CPT post functions instead: simplest is to track
 * created rows via wp_insert_post capture.
 */
$connected_options = [
	'site'      => [
		'id'    => '00000000-0000-4000-8000-000000000001',
		'token' => 'secret-site-token',
	],
	'languages' => [
		'list' => [
			'en' => [
				'locale'  => 'en',
				'slug'    => 'en',
				'active'  => true,
				'default' => true,
			],
			'es' => [
				'locale'  => 'es',
				'slug'    => 'es',
				'active'  => true,
				'default' => false,
			],
		],
	],
];

$valid_item = [
	'groupId'       => 'group-1',
	'markerPayload' => '⟪item_0001⟫Shop the collection',
	'contextKey'    => 'div:nth-of-type(1) > p:nth-of-type(1)',
	'contextKind'   => 'text-flow',
];

// --- Unconfigured language rejected ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'de', 'items' => [ $valid_item ] ] ) );
assert_wp_error_code( $result, 'language_not_configured' );

// --- The site's own language is never a translation target ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'en', 'items' => [ $valid_item ] ] ) );
assert_wp_error_code( $result, 'language_not_configured' );

// --- Invalid items rejected ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
foreach ( [
	[],
	array_fill( 0, 41, $valid_item ),
	[ [ 'groupId' => '', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ],
	[ [ 'groupId' => 'g', 'markerPayload' => '  ', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ],
	[ [ 'groupId' => 'g', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'evil-kind' ] ],
] as $bad_items ) {
	$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $bad_items ] ) );
	assert_true( is_wp_error( $result ), 'Invalid items payload must be rejected: ' . wp_json_encode( $bad_items ? array_keys( $bad_items[0] ?? [] ) : 'empty' ) );
}

// --- Total payload cap: many individually-valid items whose sum exceeds the cap ---
// applies per item now ; the cap skips the items that would tip the running
// total over, it does not fail the whole batch.
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$big_items = [];
for ( $i = 0; $i < 40; $i++ ) {
	// Each payload is unique (index baked into the fixed-width prefix) so
	// dedupe never collapses these into a single accepted item ; the test
	// isolates the total-bytes cap, not the dedupe path.
	$big_items[] = [
		'groupId'       => 'group-' . $i,
		'markerPayload' => '⟪item_0001⟫' . sprintf( '%05d', $i ) . str_repeat( 'a', 7984 ),
		'contextKey'    => 'p',
		'contextKind'   => 'text-flow',
	];
}
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $big_items ] ) );
assert_true( ! is_wp_error( $result ), 'A batch with some items over the total-bytes cap must still accept the rest, got ' . wp_json_encode( $result ) );
// With 8000 bytes/item and a 262144 cap, 32 items fit before the 33rd tips
// the running total over ; that item and every one after it are skipped.
assert_true( 32 === ( $result['accepted'] ?? 0 ) && 8 === ( $result['skipped'] ?? 0 ), 'Expected 32 accepted and 8 skipped, got ' . wp_json_encode( $result ) );
$rows = array_values( array_filter( $GLOBALS['wp_test_inserted_posts'] ?? [], static fn ( $post ) => 'twp_index_item' === (string) ( $post['post_type'] ?? '' ) ) );
assert_true( 1 === count( $rows ), 'A miss report queues one row for the page and language, queued ' . count( $rows ) );
$queued_items = json_decode( \TranslateWP\Components\IndexQueue::decode_payload( (string) $rows[0]['post_content'] ), true );
assert_true( is_array( $queued_items ) && 32 === count( $queued_items ), 'The page row carries the 32 accepted groups, got ' . ( is_array( $queued_items ) ? count( $queued_items ) : 'none' ) );

// --- A later miss on the same page and language merges into the pending row ---
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ [ 'groupId' => 'group-late', 'markerPayload' => '⟪item_0001⟫Late arrival', 'contextKey' => 'p', 'contextKind' => 'text-flow' ] ] ] ) );
assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ), 'A later miss on the same page is accepted, got ' . wp_json_encode( $result ) );
$rows = array_values( array_filter( $GLOBALS['wp_test_inserted_posts'] ?? [], static fn ( $post ) => 'twp_index_item' === (string) ( $post['post_type'] ?? '' ) ) );
assert_true( 1 === count( $rows ), 'A later miss on the same page merges into the existing row, rows: ' . count( $rows ) );
$queued_items = json_decode( \TranslateWP\Components\IndexQueue::decode_payload( (string) $rows[0]['post_content'] ), true );
assert_true( is_array( $queued_items ) && 33 === count( $queued_items ), 'The merged row carries 33 groups, got ' . ( is_array( $queued_items ) ? count( $queued_items ) : 'none' ) );

// --- One oversized item among valid ones is skipped, not fatal to the batch ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$oversized_item = [
	'groupId'       => 'group-oversized',
	'markerPayload' => '⟪item_0001⟫' . str_repeat( 'a', 70000 ),
	'contextKey'    => 'p',
	'contextKind'   => 'text-flow',
];
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item, $oversized_item ] ] ) );
assert_true( ! is_wp_error( $result ), 'A batch with one oversized item must still accept the valid one, got ' . wp_json_encode( $result ) );
assert_true( 1 === ( $result['accepted'] ?? 0 ) && 1 === ( $result['skipped'] ?? 0 ), 'Expected 1 accepted and 1 skipped, got ' . wp_json_encode( $result ) );
$subscription_post = end( $GLOBALS['wp_test_remote_posts'] );
assert_true(
	1 === count( $subscription_post['body']['hashes'] ?? [] ),
	'A skipped item must not be bound into the translation subscription'
);

// --- Long contextKey (over the raised 1024-char cap) is skipped, not fatal ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$long_context_item = [
	'groupId'       => 'group-long-key',
	'markerPayload' => '⟪item_0001⟫Shop the collection',
	'contextKey'    => str_repeat( 'div:nth-of-type(1) > ', 60 ),
	'contextKind'   => 'text-flow',
];
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item, $long_context_item ] ] ) );
assert_true( ! is_wp_error( $result ), 'A batch with one long-contextKey item must still accept the valid one, got ' . wp_json_encode( $result ) );
assert_true( 1 === ( $result['accepted'] ?? 0 ) && 1 === ( $result['skipped'] ?? 0 ), 'Expected 1 accepted and 1 skipped, got ' . wp_json_encode( $result ) );

// --- Multiple invalid items with nothing valid alongside them: 400 ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [
	'language' => 'es',
	'items'    => [
		[ 'groupId' => '', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'text-flow' ],
		[ 'groupId' => 'g', 'markerPayload' => 'x', 'contextKey' => 'p', 'contextKind' => 'evil-kind' ],
	],
] ) );
assert_wp_error_code( $result, 'invalid_parameter' );
assert_true( 400 === ( is_wp_error( $result ) ? ( $result->get_error_data()['status'] ?? 0 ) : 0 ), 'A batch where every item is invalid must be a 400' );

// --- Valid miss: fingerprint recomputed server-side, queued at miss priority ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( ! is_wp_error( $result ), 'Valid miss must be accepted' );
assert_true( 1 === ( $result['accepted'] ?? 0 ) && 0 === ( $result['deduped'] ?? -1 ), 'One accepted, none deduped, got ' . wp_json_encode( $result ) );

$queued = $GLOBALS['wp_test_inserted_posts'] ?? [];
assert_true( 1 === count( $queued ), 'Exactly one queue row must be inserted' );
$row  = $queued[0];
$meta = $row['meta_input'];
assert_true( 'miss' === $meta['_twp_object_type'], 'Row must be a miss row' );
assert_true( 'push' === $meta['_twp_stage'] && 'pending' === $meta['_twp_status'], 'Miss row must be pending push' );
assert_true( 10 === $meta['_twp_priority'], 'Miss row must use the miss priority' );

$payload = json_decode( IndexQueue::decode_payload( (string) $row['post_content'] ), true );
$expected_hash = TranslationFingerprint::compute_hash(
	$valid_item['markerPayload'],
	TranslationProxySettings::default_locale(),
	'es',
	$valid_item['contextKind'],
	TranslationProxySettings::ai_settings()
);
assert_true( $expected_hash === ( $payload[0]['cache']['hash'] ?? '' ), 'Queued hash must equal the server-recomputed fingerprint' );
assert_true( '00000000-0000-4000-8000-000000000001' === ( $payload[0]['cache']['siteId'] ?? '' ), 'Queued row must carry the site id' );
assert_true( $valid_item['markerPayload'] === ( $payload[0]['markerPayload'] ?? '' ), 'Queued payload must carry the submitted content' );
assert_true( false !== wp_next_scheduled( Indexer::DRAIN_HOOK ), 'Accepted miss must schedule a drain' );
$subscription_post = end( $GLOBALS['wp_test_remote_posts'] );
assert_true(
	'/v1/translation/cache/subscriptions' === ( $subscription_post['path'] ?? '' ),
	'Accepted miss must mint a translation subscription'
);
assert_true(
	[ 'language' => 'es', 'hashes' => [ $expected_hash ] ] === ( $subscription_post['body'] ?? [] ),
	'Subscription mint must contain only the recomputed valid fingerprint'
);
assert_true(
	isset( $result['subscription']['url'], $result['subscription']['expiresAt'] ),
	'Accepted miss must return sanitized subscription metadata'
);
assert_true( false === strpos( wp_json_encode( $result ), 'secret-site-token' ), 'Miss response must never expose the Site bearer token' );

// --- Miss page title is stored on the queue row for the context block ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [
	'language'  => 'es',
	'pageTitle' => 'Salle principale',
	'items'     => [ $valid_item ],
] ) );
assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ), 'Valid miss with a page title must be accepted' );
$title_row = ( $GLOBALS['wp_test_inserted_posts'] ?? [] )[0] ?? null;
assert_true(
	null !== $title_row && 'Salle principale' === ( $title_row['meta_input']['_twp_page_title'] ?? '' ),
	'Miss row must store the page title for the context block, got ' . wp_json_encode( $title_row['meta_input']['_twp_page_title'] ?? null )
);

// --- A Customizer preview or admin page url is accepted for translation but
//     never recorded against a page, same as any other invalid url ---
foreach ( [
	'https://example.com/about/?customize_changeset_uuid=abc-123',
	'https://example.com/wp-admin/customize.php',
	'https://example.com/wp-login.php',
] as $unindexable_url ) {
	wp_test_reset( $connected_options );
	$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
	$result = $jobs->report_misses( make_request( 'POST', [
		'language' => 'es',
		'url'      => $unindexable_url,
		'items'    => [ $valid_item ],
	] ) );
	assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ), "Miss on {$unindexable_url} must still queue the segment for translation" );
	$url_row = ( $GLOBALS['wp_test_inserted_posts'] ?? [] )[0] ?? null;
	assert_true(
		null !== $url_row && '' === ( $url_row['meta_input']['_twp_url'] ?? null ),
		"Miss on {$unindexable_url} must never be recorded as a page url, got " . wp_json_encode( $url_row['meta_input']['_twp_url'] ?? null )
	);
}

// --- An ordinary same-host https url is recorded as the page ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [
	'language' => 'es',
	'url'      => 'https://example.com/about/',
	'items'    => [ $valid_item ],
] ) );
assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ), 'Miss with an ordinary page url must be accepted' );
$about_row = ( $GLOBALS['wp_test_inserted_posts'] ?? [] )[0] ?? null;
assert_true(
	null !== $about_row && 'https://example.com/about' === ( $about_row['meta_input']['_twp_url'] ?? '' ),
	'An ordinary page url must be recorded canonicalized, got ' . wp_json_encode( $about_row['meta_input']['_twp_url'] ?? null )
);

// --- Client-supplied hash is ignored (server recompute is authoritative) ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$forged = $valid_item + [ 'hash' => str_repeat( 'f', 64 ) ];
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $forged ] ] ) );
assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ), 'Forged-hash item still accepted (hash ignored)' );
$payload = json_decode( IndexQueue::decode_payload( (string) ( $GLOBALS['wp_test_inserted_posts'][0]['post_content'] ?? '' ) ), true );
assert_true( str_repeat( 'f', 64 ) !== ( $payload[0]['cache']['hash'] ?? '' ), 'Client hash must NEVER reach the queue' );

// --- Same segment twice: proxy claim dedupes the second report ---
wp_test_reset( $connected_options );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$first  = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
$second = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 1 === ( $first['accepted'] ?? 0 ), 'First report accepted' );
assert_true( 0 === ( $second['accepted'] ?? -1 ) && 1 === ( $second['deduped'] ?? 0 ), 'Second report must dedupe, got ' . wp_json_encode( $second ) );
assert_true( 1 === count( $GLOBALS['wp_test_inserted_posts'] ?? [] ), 'Dedupe must not insert a second queue row' );
assert_true(
	isset( $second['subscription'] ),
	'A deduped segment already claimed by another request must still receive a subscription'
);
$deduped_subscription_post = end( $GLOBALS['wp_test_remote_posts'] );
assert_true(
	[ $expected_hash ] === ( $deduped_subscription_post['body']['hashes'] ?? [] ),
	'A deduped valid fingerprint must remain bound into the translation subscription'
);

// --- Invalid or failed subscription responses never reject accepted work ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$GLOBALS['wp_test_subscription_response'] = [
	'response' => [ 'code' => 200 ],
	'body'     => wp_json_encode(
		[
			'url'       => 'https://attacker.example/events?token=stolen',
			'expiresAt' => gmdate( 'c', time() + 300 ),
		]
	),
];
$unsafe_subscription = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 1 === ( $unsafe_subscription['accepted'] ?? 0 ), 'Unsafe subscription metadata must not reject accepted work' );
assert_true( ! isset( $unsafe_subscription['subscription'] ), 'A cross-origin subscription URL must be omitted' );

wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$GLOBALS['wp_test_subscription_response'] = [
	'response' => [ 'code' => 200 ],
	'body'     => wp_json_encode(
		[
			'url'       => 'https://api.translatewp.ai/v1/translation/cache/events?token=opaque-token',
			'expiresAt' => 'not-a-time',
		]
	),
];
$invalid_expiry = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 1 === ( $invalid_expiry['accepted'] ?? 0 ), 'Invalid expiry metadata must not reject accepted work' );
assert_true( ! isset( $invalid_expiry['subscription'] ), 'Invalid expiry metadata must be omitted' );

wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$GLOBALS['wp_test_subscription_response'] = new WP_Error( 'remote_error', 'mint unavailable' );
$unavailable_subscription = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 1 === ( $unavailable_subscription['accepted'] ?? 0 ), 'Mint failure must not reject accepted work' );
assert_true( ! isset( $unavailable_subscription['subscription'] ), 'Mint failure must omit subscription metadata' );

// --- Enqueue failure releases the claim so a second miss re-enqueues ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$GLOBALS['wp_test_insert_post_fail'] = true;
$failed = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 0 === ( $failed['accepted'] ?? -1 ) && 1 === ( $failed['deduped'] ?? 0 ), 'Enqueue failure must dedupe the report, got ' . wp_json_encode( $failed ) );
assert_true( [] === ( $GLOBALS['wp_test_inserted_posts'] ?? [] ), 'Enqueue failure must not insert a queue row' );

$expected_hash = TranslationFingerprint::compute_hash(
	$valid_item['markerPayload'],
	TranslationProxySettings::default_locale(),
	'es',
	$valid_item['contextKind'],
	TranslationProxySettings::ai_settings()
);
$claim_key = \TranslateWP\Components\TranslationProxyStorage::segment_claim_key(
	'00000000-0000-4000-8000-000000000001',
	'es',
	$expected_hash
);
assert_true( false === get_transient( $claim_key ), 'Enqueue failure must release the dedupe claim' );

$GLOBALS['wp_test_insert_post_fail'] = false;
$retried = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( 1 === ( $retried['accepted'] ?? 0 ), 'A second miss after the release must re-enqueue, got ' . wp_json_encode( $retried ) );
assert_true( 1 === count( $GLOBALS['wp_test_inserted_posts'] ?? [] ), 'The retried miss must insert exactly one queue row' );

// --- Mutation rate limit: one unit per CALL, not per item ---
// A call with many items must cost the same single unit as a call with one,
// so the mutation ceiling (raised for coalesced miss reports) is the number
// of CALLS a visitor IP may make per minute, never the number of items in
// them.
wp_test_reset( $connected_options );
$jobs           = new TranslationJobs( 'translatewp', '0.0.0-test' );
$mutation_limit = TranslationProxyRateLimit::limit_for_bucket( TranslationProxyRateLimit::BUCKET_MUTATION );
assert_true( 300 === $mutation_limit, 'MUTATION_MAX must be raised to 300, got ' . $mutation_limit );

for ( $i = 0; $i < $mutation_limit - 1; $i++ ) {
	$item   = [
		'groupId'       => 'rl-' . $i,
		'markerPayload' => '⟪item_0001⟫rate limit payload ' . $i,
		'contextKey'    => 'p',
		'contextKind'   => 'text-flow',
	];
	$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $item ] ] ) );
	assert_true( ! is_wp_error( $result ), "Call {$i} within the mutation limit must pass" );
}

$bulk_items = [];
for ( $i = 0; $i < 40; $i++ ) {
	$bulk_items[] = [
		'groupId'       => 'bulk-' . $i,
		'markerPayload' => '⟪item_0001⟫bulk payload ' . $i,
		'contextKey'    => 'p',
		'contextKind'   => 'text-flow',
	];
}
$bulk_result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $bulk_items ] ) );
assert_true(
	! is_wp_error( $bulk_result ) && 40 === ( $bulk_result['accepted'] ?? 0 ),
	'A single 40-item call must still cost exactly one unit and be accepted as the last call before the limit, got ' . wp_json_encode( $bulk_result )
);

$over_limit_item = [
	'groupId'       => 'over-limit',
	'markerPayload' => '⟪item_0001⟫over limit payload',
	'contextKey'    => 'p',
	'contextKind'   => 'text-flow',
];
$over_limit = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $over_limit_item ] ] ) );
assert_true( $over_limit instanceof WP_REST_Response && 429 === $over_limit->get_status() && (int) ( $over_limit->get_headers()['Retry-After'] ?? 0 ) > 0, 'A report over the request limit must be refused with 429 and Retry-After, got ' . wp_json_encode( $over_limit ) );

// --- A report for another host is refused, not stored without a page ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$off_site = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'url' => 'https://other.example/page/', 'items' => [ $valid_item ] ] ) );
assert_wp_error_code( $off_site, 'invalid_page_url' );
$no_url = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'url' => '', 'items' => [ $valid_item ] ] ) );
assert_wp_error_code( $no_url, 'invalid_page_url' );
// A file is not a page: scripts, data and robots files reported by a visitor's
// browser never become queue rows.
foreach ( [ '/locales/fr/translation.json', '/llms.txt', '/robots.txt', '/wp-content/app.js', '/feed.xml', '/sitemap_index.xml', '/image.png' ] as $file ) {
	$as_page = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'url' => home_url( $file ), 'items' => [ $valid_item ] ] ) );
	assert_wp_error_code( $as_page, 'invalid_page_url' );
}
$html_page = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'url' => home_url( '/about/index.html' ), 'items' => [ $valid_item ] ] ) );
assert_true( ! is_wp_error( $html_page ) || 'invalid_page_url' !== $html_page->get_error_code(), 'An .html address is still a page' );

// --- A miss item is one group of a page: one over 16 KB is skipped ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$long_item = $valid_item;
$long_item['markerPayload'] = '⟪item_0001⟫' . str_repeat( 'b', 17000 );
$too_long = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $long_item ] ] ) );
assert_wp_error_code( $too_long, 'invalid_parameter' );

// --- One client's items are budgeted: 400 in ten minutes, then the report is refused ---
wp_test_reset( $connected_options );
update_option( 'translatewp_index_reported_languages', [ 'es' ] );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$fill = [];
for ( $i = 0; $i < 40; $i++ ) {
	$fill[] = [
		'groupId'       => 'fill-' . $i,
		'markerPayload' => '⟪item_0001⟫Late segment ' . $i,
		'contextKey'    => 'p',
		'contextKind'   => 'text-flow',
	];
}
for ( $round = 0; $round < 10; $round++ ) {
	$round_items = array_map(
		static function ( array $item ) use ( $round ): array {
			$item['markerPayload'] .= ' round ' . $round;
			return $item;
		},
		$fill
	);
	$within = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $round_items ] ) );
	assert_true( ! is_wp_error( $within ), 'Report ' . ( $round + 1 ) . ' of ten within the item budget must be accepted, got ' . wp_json_encode( $within ) );
}
$over_budget = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( $over_budget instanceof WP_REST_Response && 429 === $over_budget->get_status(), 'A report over the item budget must be refused with 429, got ' . wp_json_encode( $over_budget ) );
$retry_after = $over_budget instanceof WP_REST_Response ? (int) ( $over_budget->get_headers()['Retry-After'] ?? 0 ) : 0;
assert_true( $retry_after > 0 && $retry_after <= TranslationProxyRateLimit::MISS_ITEMS_WINDOW_SECONDS, 'The refusal must say when to retry, got Retry-After ' . $retry_after );
assert_true( 'rate_limited' === ( $over_budget instanceof WP_REST_Response ? ( $over_budget->get_data()['code'] ?? '' ) : '' ), 'The refusal keeps the rate_limited code' );

wp_test_reset( $connected_options );
update_option( 'translatewp_index_reported_languages', [ 'es' ] );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$site_id = $connected_options['site']['id'];
TranslationProxyRateLimit::charge_miss_items( $site_id, '203.0.113.10', 398 );
$partial_items = array_slice( $fill, 0, 4 );
$partial = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $partial_items ] ) );
assert_true( is_array( $partial ) && 2 === ( $partial['accepted'] ?? 0 ), 'A report accepts the two items that fit instead of refusing all four' );
assert_true( is_array( $partial ) && 2 === count( $partial['acceptedHashes'] ?? [] ) && 2 === count( $partial['retryHashes'] ?? [] ), 'A partial response identifies accepted and refused hashes' );
assert_true( is_array( $partial ) && ( $partial['retryAfter'] ?? 0 ) > 0, 'A partial response names the existing fixed-window retry delay' );
$partial_subscription = end( $GLOBALS['wp_test_remote_posts'] );
assert_true( is_array( $partial ) && ( $partial['acceptedHashes'] ?? [] ) === ( $partial_subscription['body']['hashes'] ?? null ), 'Partial subscriptions cover only admitted hashes' );
if ( is_array( $partial ) ) {
    foreach ( $partial['retryHashes'] ?? [] as $hash ) {
        $claim = \TranslateWP\Components\TranslationProxyDedupe::claim_segment( $site_id, 'es', $hash );
        assert_true( ! is_wp_error( $claim ), 'A refused hash releases its claim for a later retry' );
    }
}

wp_test_reset( $connected_options );
update_option( 'translatewp_index_reported_languages', [ 'es' ] );
TranslationProxyRateLimit::charge_miss_items( $site_id, '203.0.113.10', 400 );
$free_item = $valid_item;
$free_item['markerPayload'] = '⟪item_0001⟫€⟪item_0002⟫ 14.50';
if ( ! class_exists( '\NumberFormatter' ) ) {
    $free_item['markerPayload'] = '⟪item_0001⟫50%';
}
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$free_result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item, $free_item ] ] ) );
assert_true( is_array( $free_result ) && 1 === ( $free_result['accepted'] ?? 0 ), 'A formatting-rule group is admitted even when paid groups exhaust the item budget' );
assert_true( is_array( $free_result ) && 1 === count( $free_result['retryHashes'] ?? [] ), 'Only the paid group is refused at the limit' );

if ( ! class_exists( '\NumberFormatter' ) ) {
    wp_test_reset( $connected_options );
    update_option( 'translatewp_index_reported_languages', [ 'es' ] );
    $jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
    $separator_items = [];
    foreach ( [ '14.50', '14,50', '1,234.56', '1.234,56' ] as $index => $amount ) {
        $separator_items[] = array_merge( $valid_item, [ 'groupId' => 'separator-' . $index, 'markerPayload' => '⟪item_0001⟫' . $amount ] );
    }
    $separator_result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $separator_items ] ) );
    $counter_key = \TranslateWP\Components\TranslationProxyStorage::rate_limit_key( TranslationProxyRateLimit::BUCKET_MISS_ITEMS, $site_id, '203.0.113.10', 600 );
    assert_true( is_array( $separator_result ) && 4 === get_transient( $counter_key ), 'Without Intl every separator-dependent item is counted' );
}

wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
for ( $round = 0; $round < 50; $round++ ) {
    $items = array_map( static function ( array $item ) use ( $round ): array {
        $item['markerPayload'] .= ' first pass ' . $round;
        return $item;
    }, $fill );
    $first_pass_report = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $items ] ) );
    assert_true( is_array( $first_pass_report ) && 40 === ( $first_pass_report['accepted'] ?? 0 ), 'First-pass report fits its 2000-item window: ' . $round );
}
$first_pass_over = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( $first_pass_over instanceof WP_REST_Response && 429 === $first_pass_over->get_status(), 'A first-pass window still refuses paid item 2001' );
$item_key = \TranslateWP\Components\TranslationProxyStorage::rate_limit_key( TranslationProxyRateLimit::BUCKET_MISS_ITEMS, $site_id, '203.0.113.10', 600 );
assert_true( 2000 === get_transient( $item_key ), 'The first-pass item counter is capped at 2000 for the unchanged 600-second key' );

// --- Re-reporting text that is already queued costs no item budget ---
wp_test_reset( $connected_options );
$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
$first_report = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $fill ] ) );
assert_true( ! is_wp_error( $first_report ) && 40 === ( $first_report['accepted'] ?? 0 ), 'The first report queues its forty items' );
for ( $round = 0; $round < 20; $round++ ) {
	$repeat = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => $fill ] ) );
	assert_true( is_array( $repeat ) && 40 === ( $repeat['deduped'] ?? 0 ), 'Repeat report ' . ( $round + 1 ) . ' must be answered as already queued, got ' . wp_json_encode( $repeat ) );
}
$fresh = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
assert_true( is_array( $fresh ) && 1 === ( $fresh['accepted'] ?? 0 ), 'New text after repeated reports must still be accepted, got ' . wp_json_encode( $fresh ) );

$enqueue_results = [];
foreach ( [ 'report_misses', 'enqueue_misses' ] as $method ) {
	wp_test_reset( $connected_options );
	$jobs = new TranslationJobs( 'translatewp', '0.0.0-test' );
	assert_wp_error_code( $jobs->$method( make_request( 'POST', [ 'language' => 'de', 'items' => [ $valid_item ] ] ) ), 'language_not_configured' );
	assert_wp_error_code( $jobs->$method( make_request( 'POST', [ 'language' => 'es', 'items' => [] ] ) ), 'invalid_parameter' );
	wp_test_reset( $connected_options );
	$result = $jobs->$method( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ], 'subscribe' => false ] ) );
	assert_true( 1 === ( $result['accepted'] ?? 0 ), $method . ' must accept the same valid item' );
	$subscriptions = array_values( array_filter( $GLOBALS['wp_test_remote_posts'], static fn( $call ) => '/v1/translation/cache/subscriptions' === $call['path'] ) );
	assert_true( ( 'report_misses' === $method ? 1 : 0 ) === count( $subscriptions ), $method . ' must mint only for public reports; a body flag cannot disable it' );
	assert_true( ( 'report_misses' === $method ) === isset( $result['subscription'] ), $method . ' subscription response must match ticket minting' );
	unset( $result['subscription'] );
	$enqueue_results[ $method ] = [ $result, $GLOBALS['wp_test_inserted_posts'] ];
	wp_test_reset( $connected_options );
	update_option( 'translatewp_index_reported_languages', [ 'es' ] );
	TranslationProxyRateLimit::charge_miss_items( $connected_options['site']['id'], '203.0.113.10', 400 );
	$refused = $jobs->$method( make_request( 'POST', [ 'language' => 'es', 'items' => [ $valid_item ] ] ) );
	assert_true( $refused instanceof WP_REST_Response && 429 === $refused->get_status(), $method . ' must enforce the same item throttle' );
	assert_true( [] === $GLOBALS['wp_test_inserted_posts'], $method . ' must not queue refused work' );
}
assert_true( $enqueue_results['report_misses'] === $enqueue_results['enqueue_misses'], 'Both methods must queue identical work and return identical counts' );

// --- The words of an address are asked for by the site itself, never by a visitor's browser ---
$address_item = [
	'groupId'       => 'group-address',
	'markerPayload' => '⟪twp_pro_0001⟫about us',
	'contextKey'    => 'seo:slug',
	'contextKind'   => 'address',
	'neighbours'    => [ 'before' => 'About our team' ],
];
foreach ( [ 'report_misses', 'enqueue_misses' ] as $method ) {
	wp_test_reset( $connected_options );
	update_option( 'translatewp_index_reported_languages', [ 'es' ] );
	$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
	$result = $jobs->$method( make_request( 'POST', [ 'language' => 'es', 'items' => [ $address_item ] ] ) );
	$queued = array_values( array_filter( $GLOBALS['wp_test_inserted_posts'], static fn( $post ) => 'twp_index_item' === ( $post['post_type'] ?? '' ) ) );
	assert_true( ( 'enqueue_misses' === $method ? 1 : 0 ) === count( $queued ), $method . ': an address wording is queued only when the site asks for it, got ' . count( $queued ) );
}
assert_true(
	TranslationFingerprint::compute_hash( '⟪twp_pro_0001⟫about us', 'en', 'es', 'address', [] ) !== TranslationFingerprint::compute_hash( '⟪twp_pro_0001⟫about us', 'en', 'es', 'attribute', [] ),
	'An address wording and the same words as ordinary text never share a fingerprint'
);
assert_true( ! TranslationFingerprint::is_allowed_context_kind( 'address' ) && TranslationFingerprint::is_site_context_kind( 'address' ), 'The address kind is the site\'s own, not a visitor kind' );

// --- A visitor cannot pick the address prompt by dressing its context key as an ordinary kind ---
function queued_miss_items(): array {
	$rows  = array_values( array_filter( $GLOBALS['wp_test_inserted_posts'], static fn( $post ) => 'twp_index_item' === ( $post['post_type'] ?? '' ) ) );
	$items = [];
	foreach ( $rows as $row ) {
		$items = array_merge( $items, (array) json_decode( \TranslateWP\Components\IndexQueue::decode_payload( (string) $row['post_content'] ), true ) );
	}

	return $items;
}
foreach ( [ 'seo:slug', 'SEO:SLUG', ' seo:slug ' ] as $slug_key ) {
	foreach ( [ 'attribute', 'text-flow', 'alt', 'address' ] as $kind ) {
		wp_test_reset( $connected_options );
		update_option( 'translatewp_index_reported_languages', [ 'es' ] );
		$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
		$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ [ 'contextKey' => $slug_key, 'contextKind' => $kind ] + $address_item ] ] ) );
		assert_true( [] === queued_miss_items(), "A visitor's '$slug_key' as '$kind' is never queued, got " . count( queued_miss_items() ) );
		assert_true( is_wp_error( $result ) || 0 === ( $result['accepted'] ?? 0 ), "A visitor's '$slug_key' as '$kind' is not accepted" );
	}
}

// The grader's disguise: the slug context under the attribute kind, among ordinary items that are still taken.
wp_test_reset( $connected_options );
update_option( 'translatewp_index_reported_languages', [ 'es' ] );
$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
$result = $jobs->report_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ [ 'contextKind' => 'attribute' ] + $address_item, $valid_item ] ] ) );
$queued = queued_miss_items();
assert_true( ! is_wp_error( $result ) && 1 === ( $result['accepted'] ?? 0 ) && 1 === ( $result['skipped'] ?? 0 ), 'Only the ordinary item is accepted, got ' . wp_json_encode( $result ) );
assert_true( 1 === count( $queued ) && 'group-1' === ( $queued[0]['groupId'] ?? '' ) && 'seo:slug' !== ( $queued[0]['contextKey'] ?? '' ), 'and it is the ordinary one that is queued' );
assert_true(
	( $queued[0]['cache']['hash'] ?? '' ) === TranslationFingerprint::compute_hash( $valid_item['markerPayload'], 'en', 'es', 'text-flow', \TranslateWP\Components\TranslationProxySettings::ai_settings( 'es' ) ),
	'and its fingerprint is the ordinary one, unchanged'
);

// The site's own path pairs the address prompt with the address kind, both ways, before anything is hashed.
foreach ( [
	'slug key under an ordinary kind' => [ 'seo:slug', 'attribute', 0 ],
	'slug key under text flow'        => [ 'seo:slug', 'text-flow', 0 ],
	'address kind with another key'   => [ 'main > p', 'address', 0 ],
	'address kind with no key'        => [ '', 'address', 0 ],
	'the pair'                        => [ 'seo:slug', 'address', 1 ],
	'an ordinary attribute key'       => [ 'seo:title', 'attribute', 1 ],
] as $label => [ $key, $kind, $queued_count ] ) {
	wp_test_reset( $connected_options );
	update_option( 'translatewp_index_reported_languages', [ 'es' ] );
	$jobs   = new TranslationJobs( 'translatewp', '0.0.0-test' );
	$jobs->enqueue_misses( make_request( 'POST', [ 'language' => 'es', 'items' => [ [ 'contextKey' => $key, 'contextKind' => $kind ] + $address_item ] ] ) );
	$queued = queued_miss_items();
	assert_true( $queued_count === count( $queued ), "Site path, $label: expected $queued_count queued, got " . count( $queued ) );
	if ( 'the pair' === $label && $queued ) {
		assert_true(
			( $queued[0]['cache']['hash'] ?? '' ) === TranslationFingerprint::compute_hash( $address_item['markerPayload'], 'en', 'es', 'address', \TranslateWP\Components\TranslationProxySettings::ai_settings( 'es' ) )
			&& 'address' === ( $queued[0]['contextKind'] ?? '' ),
			'The pair is queued under the address fingerprint'
		);
	}
}
assert_true( TranslationFingerprint::context_pairs_with_kind( '', 'text-flow' ) && TranslationFingerprint::context_pairs_with_kind( 'div > p', 'attribute' ) && ! TranslationFingerprint::context_pairs_with_kind( 'seo:slug', 'alt' ), 'Ordinary keys pair with ordinary kinds, the slug key only with the address kind' );

if ( $failures > 0 ) {
	fwrite( STDERR, "MissProxyTest: {$failures} assertion(s) failed\n" );
	exit( 1 );
}

echo "MissProxyTest: all assertions passed\n";
