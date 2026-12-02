<?php

namespace TranslateWP\Components;

/**
 * One short-lived lock per name, taken with an option insert so only one
 * process wins. An expired lock is taken over.
 */
class EngineLock {

	private const PREFIX = 'translatewp_engine_lock_';

	/**
	 * The clock tests replace.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	public static function acquire( string $name, int $ttl_seconds ): bool {
		$key = self::PREFIX . $name;
		if ( add_option( $key, self::now() + $ttl_seconds, '', false ) ) {
			return true;
		}

		wp_cache_delete( $key, 'options' );
		if ( (int) get_option( $key, 0 ) > self::now() ) {
			return false;
		}

		delete_option( $key );

		return (bool) add_option( $key, self::now() + $ttl_seconds, '', false );
	}

	public static function release( string $name ): void {
		delete_option( self::PREFIX . $name );
	}

	/** Runs the callback under the lock; false when the lock was busy. */
	public static function run( string $name, callable $callback, int $ttl_seconds = 10 ): bool {
		if ( ! self::acquire( $name, $ttl_seconds ) ) {
			return false;
		}
		try {
			$callback();
		} finally {
			self::release( $name );
		}

		return true;
	}

	public static function now(): int {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}
}
