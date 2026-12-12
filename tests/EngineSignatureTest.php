<?php

declare(strict_types=1);

// The signed step: the shared test vector verifies, and every way to fail is the same refusal.

use TranslateWP\Components\EngineSignature;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/wp-test-stubs.php';

$failures = 0;
function check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $message\n" );
		$failures++;
	}
}

wp_test_reset( [] );
update_option( EngineSignature::KEY_OPTION, 'f0a9873b1fbe3b934e27535af79af167abbcb050ba23634c9f99211bbc9d1ec9', false );
$body    = '{"ts":1763574300,"nonce":"0123456789abcdef0123456789abcdef"}';
$headers = [ 'X-TranslateWP-Signature' => 'v2=ff67ae76cfdf403358c5aa13d53fe4bbde6d48800a791fc469ea1eb54dbe732a', 'Content-Type' => 'application/json' ];
$request = static fn( string $raw, array $h ) => new WP_REST_Request( 'POST', '/step', [], $h, $raw );

check( true === EngineSignature::verify( $request( $body, $headers ), 1763574310 ), 'the shared vector verifies' );
check( false === EngineSignature::verify( $request( $body, $headers ), 1763574310 ), 'the same nonce is refused the second time' );

wp_test_reset( [] );
update_option( EngineSignature::KEY_OPTION, 'f0a9873b1fbe3b934e27535af79af167abbcb050ba23634c9f99211bbc9d1ec9', false );
check( false === EngineSignature::verify( $request( $body, $headers ), 1763574300 + 121 ), 'a stale timestamp is refused' );
check( false === EngineSignature::verify( $request( $body . ' ', $headers ), 1763574310 ), 'a changed body is refused' );
check( false === EngineSignature::verify( $request( $body, [ 'X-TranslateWP-Signature' => 'v1=' . str_repeat( 'a', 64 ), 'Content-Type' => 'application/json' ] ), 1763574310 ), 'v1 is never accepted' );
check( false === EngineSignature::verify( $request( $body, [ 'X-TranslateWP-Signature' => $headers['X-TranslateWP-Signature'], 'Content-Type' => 'text/plain' ] ), 1763574310 ), 'a body that is not JSON content is refused' );
$signed = static function ( string $tail, int $n ) use ( $request ) {
	$nonce = str_pad( (string) $n, 32, '0', STR_PAD_LEFT );
	$raw   = '{"ts":1763574300,"nonce":"' . $nonce . '"' . $tail . '}';
	$mac   = hash_hmac( 'sha256', '1763574300.' . $nonce . '.' . hash( 'sha256', $raw ), hex2bin( 'f0a9873b1fbe3b934e27535af79af167abbcb050ba23634c9f99211bbc9d1ec9' ) );

	return $request( $raw, [ 'X-TranslateWP-Signature' => 'v2=' . $mac, 'Content-Type' => 'application/json' ] );
};
check( true === EngineSignature::verify( $signed( ',"fill":{"noindex":{"perPost":true,"blogPublic":false},"finishedCountsFailed":true}', 1 ), 1763574310 ), 'fill settings are accepted' );
check( true === EngineSignature::verify( $signed( ',"fill":false', 2 ), 1763574310 ), 'fill false is accepted' );
check( false === EngineSignature::verify( $signed( ',"fill":true', 3 ), 1763574310 ), 'fill true is refused' );
check( false === EngineSignature::verify( $signed( ',"fill":"yes"', 4 ), 1763574310 ), 'a fill string is refused' );
delete_option( EngineSignature::KEY_OPTION );
check( false === EngineSignature::verify( $request( $body, $headers ), 1763574310 ), 'no stored key refuses everything' );

if ( $failures > 0 ) {
	fwrite( STDERR, "EngineSignatureTest: {$failures} failure(s)\n" );
	exit( 1 );
}
echo "EngineSignatureTest: all assertions passed\n";
