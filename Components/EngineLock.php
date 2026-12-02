<?php

namespace TranslateWP\Components;

/**
 * A short-lived lock per name, one option row whose value is the expiry and
 * the holder's token. The row is created with INSERT IGNORE so exactly one of
 * several simultaneous processes gets it; an expired lock is replaced with an
 * update that only succeeds while the row still holds the value that was seen
 * to expire, and a holder releases only the value it holds. A slow holder can
 * therefore never delete or release its successor's lock.
 */
class EngineLock {

	private const PREFIX = 'translatewp_engine_lock_';

	/**
	 * The clock tests replace.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/** The holder's token, or null when the lock is busy. */
	public static function acquire( string $name, int $ttl_seconds ): ?string {
		global $wpdb;

		$key   = self::PREFIX . $name;
		$token = bin2hex( random_bytes( 8 ) );
		$value = ( self::now() + $ttl_seconds ) . '|' . $token;

		// The statements hold only placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$created = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				$key,
				$value
			)
		);
		if ( 1 === (int) $created ) {
			self::forget( $key );

			return $token;
		}

		$observed = self::read( $key );
		if ( null === $observed || (int) $observed > self::now() ) {
			return null;
		}

		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$key,
				$observed
			)
		);
		// phpcs:enable
		self::forget( $key );

		return 1 === (int) $taken ? $token : null;
	}

	/** Whether the token still holds a lock that has not run out. */
	public static function owns( string $name, string $token ): bool {
		$value = self::read( self::PREFIX . $name );

		return '' !== $token && null !== $value && self::held_by( $value, $token ) && (int) $value > self::now();
	}

	/** Releases the lock only while this token holds it. */
	public static function release( string $name, string $token ): void {
		global $wpdb;

		$key   = self::PREFIX . $name;
		$value = self::read( $key );
		if ( '' === $token || null === $value || ! self::held_by( $value, $token ) ) {
			return;
		}

		$wpdb->delete(
			$wpdb->options,
			[
				'option_name'  => $key,
				'option_value' => $value,
			]
		);
		self::forget( $key );
	}

	/**
	 * Runs the callback under the lock, waiting up to $wait_ms for it; false
	 * when the lock stayed busy.
	 */
	public static function run( string $name, callable $callback, int $ttl_seconds = 10, int $wait_ms = 0 ): bool {
		$waited = 0;
		$token  = self::acquire( $name, $ttl_seconds );
		while ( null === $token && $waited < $wait_ms ) {
			usleep( 25000 );
			$waited += 25;
			$token   = self::acquire( $name, $ttl_seconds );
		}
		if ( null === $token ) {
			return false;
		}
		try {
			$callback();
		} finally {
			self::release( $name, $token );
		}

		return true;
	}

	public static function now(): int {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}

	/** The stored value, read from the table and not from a cache; null when there is no lock row. */
	private static function read( string $key ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );

		return null === $value ? null : (string) $value;
	}

	private static function held_by( string $value, string $token ): bool {
		return substr( $value, -strlen( $token ) - 1 ) === '|' . $token;
	}

	private static function forget( string $key ): void {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}
