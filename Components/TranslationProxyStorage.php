<?php

namespace TranslateWP\Components;

/**
 * TTL store for the translation proxy: segment dedupe claims, rate-limit
 * counters, and the short-lived job→language map.
 * Rate-limit counters and the job map are transients: core owns their expiry.
 * Segment claims are one option per site and language holding every live
 * claim with its expiry, never one row per segment: a push claims hundreds
 * of segments and a row each (two with the timeout) filled the options table
 * until core's daily cleanup. Claim/increment operations are read-modify-write:
 * the rare concurrent double-claim is harmless because the remote API dedupes
 * pushed segments, and a lost counter increment only makes a rate limit
 * marginally more permissive.
 */
class TranslationProxyStorage {

	private const KEY_PREFIX = 'twp_px_';
	private const CACHE_GROUP = 'translatewp_proxy';
	// The claims of one site and language: [ segment hash => time its claim ends ], never autoloaded, pruned at every write.
	private const CLAIMS_PREFIX = 'twp_px_claims_';
	// More live claims than this means the oldest give way: the window is a couple of minutes, so this is far above any real push rate.
	private const CLAIMS_MAX = 20000;

	public static function purge_expired(): void {
		// Core purges expired transients (on access + daily cleanup).
	}

	public static function claim_segment( string $site_id, string $target_lang, string $segment_hash ) {
		if ( '' === $site_id || '' === $target_lang || '' === $segment_hash ) {
			return new \WP_Error(
				'invalid_parameter',
				'Segment claim parameters are invalid',
				[ 'status' => 400 ]
			);
		}

		$owned = self::claim_segments( $site_id, $target_lang, [ $segment_hash ] );
		if ( null === $owned ) {
			return self::storage_error( 'Segment claim storage failed' );
		}
		if ( ! $owned ) {
			return new \WP_Error(
				'duplicate_segment',
				'Segment already queued for this site and target language',
				[ 'status' => 409 ]
			);
		}

		return true;
	}

	/**
	 * Claims many segments with one read and one write. Returns the hashes
	 * that were free (the first of a hash repeated in the list wins), in the
	 * order given, or null when the claims could not be stored.
	 */
	public static function claim_segments( string $site_id, string $target_lang, array $segment_hashes ): ?array {
		$ttl = TranslationProxyDedupe::window_seconds();
		$now = time();

		// Atomic test-and-set on a persistent object cache (Redis/Memcached):
		// wp_cache_add fails if the key already exists, closing the
		// get-then-set race two concurrent misses would otherwise slip through.
		if ( wp_using_ext_object_cache() ) {
			$owned = [];
			foreach ( $segment_hashes as $hash ) {
				if ( wp_cache_add( self::segment_claim_key( $site_id, $target_lang, (string) $hash ), 1, self::CACHE_GROUP, $ttl ) ) {
					$owned[] = (string) $hash;
				}
			}

			return $owned;
		}

		$key    = self::claims_key( $site_id, $target_lang );
		$claims = self::live_claims( $key, $now );
		$owned  = [];
		foreach ( $segment_hashes as $hash ) {
			$hash = (string) $hash;
			if ( isset( $claims[ $hash ] ) ) {
				continue;
			}
			$claims[ $hash ] = $now + $ttl;
			$owned[]         = $hash;
		}

		return $owned && ! self::store_claims( $key, $claims ) ? null : $owned;
	}

	/** Whether a segment is claimed right now. */
	public static function segment_claimed( string $site_id, string $target_lang, string $segment_hash ): bool {
		if ( wp_using_ext_object_cache() ) {
			return false !== wp_cache_get( self::segment_claim_key( $site_id, $target_lang, $segment_hash ), self::CACHE_GROUP );
		}

		return isset( self::live_claims( self::claims_key( $site_id, $target_lang ), time() )[ $segment_hash ] );
	}

	public static function release_segment( string $site_id, string $target_lang, string $segment_hash ): void {
		self::release_segments( $site_id, $target_lang, [ $segment_hash ] );
	}

	public static function release_segments( string $site_id, string $target_lang, array $segment_hashes ): void {
		$segment_hashes = array_values( array_filter( array_map( 'strval', $segment_hashes ), static fn( string $hash ): bool => '' !== $hash ) );
		if ( '' === $site_id || '' === $target_lang || ! $segment_hashes ) {
			return;
		}

		if ( wp_using_ext_object_cache() ) {
			foreach ( $segment_hashes as $hash ) {
				wp_cache_delete( self::segment_claim_key( $site_id, $target_lang, $hash ), self::CACHE_GROUP );
			}

			return;
		}

		$key    = self::claims_key( $site_id, $target_lang );
		$claims = self::live_claims( $key, time() );
		$kept   = array_diff_key( $claims, array_flip( $segment_hashes ) );
		if ( count( $kept ) !== count( $claims ) ) {
			self::store_claims( $key, $kept );
		}
	}

	public static function claims_key( string $site_id, string $target_lang ): string {
		return self::CLAIMS_PREFIX . substr( md5( $site_id . '|' . $target_lang ), 0, 20 );
	}

	/** The claims that have not ended. */
	private static function live_claims( string $key, int $now ): array {
		$claims = get_option( $key, [] );

		return is_array( $claims ) ? array_filter( $claims, static fn( $ends ): bool => (int) $ends > $now ) : [];
	}

	private static function store_claims( string $key, array $claims ): bool {
		if ( ! $claims ) {
			delete_option( $key );

			return true;
		}
		if ( count( $claims ) > self::CLAIMS_MAX ) {
			asort( $claims );
			$claims = array_slice( $claims, -self::CLAIMS_MAX, null, true );
		}

		return update_option( $key, $claims, false ) || get_option( $key, [] ) === $claims;
	}

	public static function increment_rate_limit( string $bucket, string $site_id, string $client_ip, int $max, int $window_seconds, int $amount = 1, bool $allow_partial = false ) {
		if ( '' === $bucket || '' === $client_ip || $max < 1 || $window_seconds < 1 || $amount < 1 ) {
			return new \WP_Error(
				'invalid_parameter',
				'Rate limit parameters are invalid',
				[ 'status' => 400 ]
			);
		}

		$key       = self::rate_limit_key( $bucket, $site_id, $client_ip, $window_seconds );
		$reset_key = self::rate_limit_reset_key( $key );
		$now       = time();
		$current   = get_transient( $key );
		$ends_at   = (int) get_transient( $reset_key );

		// A window is fixed from its first request: later requests, refused or
		// not, never move its end.
		if ( false === $current || $ends_at <= $now ) {
			$current = 0;
			$ends_at = $now + $window_seconds;
			if ( ! set_transient( $reset_key, $ends_at, $window_seconds ) ) {
				return self::storage_error( 'Rate limit storage failed' );
			}
		}

		$admitted = $allow_partial ? min( $amount, max( 0, $max - (int) $current ) ) : $amount;
		$count = (int) $current + $admitted;
		if ( $admitted < 1 || $count > $max ) {
			return new \WP_Error(
				'rate_limited',
				'Too many translation requests',
				[
					'status'      => 429,
					'retry_after' => max( 1, $ends_at - $now ),
				]
			);
		}

		if ( ! set_transient( $key, $count, max( 1, $ends_at - $now ) ) ) {
			return self::storage_error( 'Rate limit storage failed' );
		}

		if ( $allow_partial ) {
			return [
				'accepted' => $admitted,
				'retry_after' => max( 1, $ends_at - $now ),
			];
		}

		return true;
	}

	public static function remember_job_languages( string $job_id, string $source_lang, string $target_lang ) {
		if ( '' === $job_id || '' === $source_lang || '' === $target_lang ) {
			return new \WP_Error(
				'invalid_parameter',
				'Job language parameters are invalid',
				[ 'status' => 400 ]
			);
		}

		$stored = set_transient(
			self::job_lang_key( $job_id ),
			[
				'sourceLang' => $source_lang,
				'targetLang' => $target_lang,
			],
			self::JOB_LANG_SECONDS
		);

		if ( ! $stored ) {
			return self::storage_error( 'Job language storage failed' );
		}

		return true;
	}

	public static function job_languages( string $job_id ): ?array {
		if ( '' === $job_id ) {
			return null;
		}

		$value = get_transient( self::job_lang_key( $job_id ) );
		if ( ! is_array( $value ) ) {
			return null;
		}

		$source_lang = (string) ( $value['sourceLang'] ?? '' );
		$target_lang = (string) ( $value['targetLang'] ?? '' );
		if ( '' === $source_lang || '' === $target_lang ) {
			return null;
		}

		return [
			'sourceLang' => $source_lang,
			'targetLang' => $target_lang,
		];
	}

	public static function forget_job_languages( string $job_id ): void {
		if ( '' === $job_id ) {
			return;
		}

		delete_transient( self::job_lang_key( $job_id ) );
	}

	public const JOB_LANG_SECONDS = 130;

	public static function segment_claim_key( string $site_id, string $target_lang, string $segment_hash ): string {
		return self::KEY_PREFIX . 'seg_' . md5( $site_id . '|' . $target_lang . '|' . $segment_hash );
	}

	public static function job_lang_key( string $job_id ): string {
		return self::KEY_PREFIX . 'job_' . md5( $job_id );
	}

	public static function rate_limit_key( string $bucket, string $site_id, string $client_ip, int $window_seconds ): string {
		return self::KEY_PREFIX . 'rate_' . md5( $bucket . '|' . $site_id . '|' . $client_ip . '|' . $window_seconds );
	}

	public static function rate_limit_reset_key( string $rate_limit_key ): string {
		return $rate_limit_key . '_end';
	}

	private static function storage_error( string $message ): \WP_Error {
		return new \WP_Error(
			'storage_unavailable',
			$message,
			[ 'status' => 503 ]
		);
	}
}
