<?php
/**
 * Two requests, each keeping the demand ledger it read in its own memory the
 * way WordPress does for an option that is not autoloaded: a change made under
 * the lock starts from the database, not from the request's copy, so an
 * arrival that another request was accepted for is never lost.
 */

namespace TranslateWP\Components {
	// Model WordPress's per-request cache for the ledger option only.
	function get_option( $key, $default = false ) {
		if ( DemandReads::OPTION !== $key ) {
			return \get_option( $key, $default );
		}
		$request = $GLOBALS['request'];
		if ( array_key_exists( $key, $GLOBALS['request_cache'][ $request ] ?? [] ) ) {
			return $GLOBALS['request_cache'][ $request ][ $key ];
		}

		return $GLOBALS['request_cache'][ $request ][ $key ] = \get_option( $key, $default );
	}

	function update_option( $key, $value, ...$rest ) {
		$result = \update_option( $key, $value );
		if ( DemandReads::OPTION === $key ) {
			$GLOBALS['request_cache'][ $GLOBALS['request'] ][ $key ] = $value;
		}

		return $result;
	}

	function wp_cache_delete( $key, $group = '' ) {
		if ( 'options' === $group ) {
			unset( $GLOBALS['request_cache'][ $GLOBALS['request'] ][ $key ] );
		}

		return \wp_cache_delete( $key, $group );
	}
}

namespace {
	define( 'TRANSLATEWP_DEMAND_READS', true );

	require dirname( __DIR__ ) . '/vendor/autoload.php';
	require_once __DIR__ . '/wp-test-stubs.php';

	use TranslateWP\Components\DemandReads;
	use TranslateWP\Components\EngineLock;
	use TranslateWP\Components\EngineStep;

	$failures = 0;
	function check( bool $ok, string $message ): void {
		global $failures;
		if ( ! $ok ) {
			fwrite( STDERR, "FAIL: $message\n" );
			++$failures;
		}
	}

	function as_request( string $name, callable $work ) {
		$before             = $GLOBALS['request'];
		$GLOBALS['request'] = $name;
		try {
			return $work();
		} finally {
			$GLOBALS['request'] = $before;
		}
	}

	function fresh_site(): void {
		wp_test_reset( [ 'site' => [ 'id' => '00000000-0000-4000-8000-000000000001', 'token' => 't' ] ] );
		$GLOBALS['request']       = 'A';
		$GLOBALS['request_cache'] = [];
		EngineLock::$clock        = static fn (): int => 1790000000;
		DemandReads::$queue       = null;
		$GLOBALS['wp_test_permalinks'] = [ 7 => 'https://example.com/p7/', 17 => 'https://example.com/p17/', 18 => 'https://example.com/p18/' ];
	}

	// A step in request A hands a page over while request B admits another one.
	fresh_site();
	DemandReads::note( 7 );
	EngineStep::run( [], static fn (): bool => true, static fn (): array => [ 0, 0 ] );
	$accepted = false;
	EngineStep::run(
		[ 'pages' => [ [ 'url' => 'https://example.com/p7/', 'html' => '<p>Some ordinary public content.</p>' ] ] ],
		static function () use ( &$accepted ): bool {
			$accepted = as_request( 'B', static fn (): bool => DemandReads::note( 17 ) );

			return true;
		},
		static fn (): array => [ 0, 0 ]
	);
	$stored = \get_option( DemandReads::OPTION );
	check( $accepted, 'the second request was told its page was accepted' );
	check( isset( $stored['entries'][17], $stored['entries'][7] ), 'and both pages are in the persisted ledger, not only the one the step knew: ' . wp_json_encode( array_keys( $stored['entries'] ?? [] ) ) );
	check( 2 === ( $stored['taken'] ?? 0 ), 'with the admissions of both counted, got ' . ( $stored['taken'] ?? 'none' ) );

	// Two requests that both read the ledger early and admit later: the daily cap holds.
	fresh_site();
	DemandReads::save( [ 'entries' => [], 'day' => gmdate( 'Y-m-d', 1790000000 ), 'taken' => 198 ] );
	as_request( 'A', static fn () => DemandReads::ledger() );
	as_request( 'B', static fn () => DemandReads::ledger() );
	$a = as_request( 'A', static fn (): bool => DemandReads::note( 7 ) );
	$b = as_request( 'B', static fn (): bool => DemandReads::note( 17 ) );
	$c = as_request( 'A', static fn (): bool => DemandReads::note( 18 ) );
	$after = \get_option( DemandReads::OPTION );
	check( [ true, true, false ] === [ $a, $b, $c ], 'two slots left, three requests with early copies: the third is refused, got ' . wp_json_encode( [ $a, $b, $c ] ) );
	check( 200 === ( $after['taken'] ?? 0 ) && [ 7, 17 ] === array_keys( $after['entries'] ?? [] ), 'the cap holds at 200 and both accepted pages are kept' );

	if ( $failures > 0 ) {
		fwrite( STDERR, "DemandLedgerCacheTest: {$failures} failure(s)\n" );
		exit( 1 );
	}
	echo "DemandLedgerCacheTest: all assertions passed\n";
}
