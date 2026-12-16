<?php

namespace TranslateWP\Components;

/**
 * Runs an overdue cron handler inline from admin status routes, once per
 * request, under a transient lock. Never wired into visitor routes.
 */
class CronKick {

	private const OVERDUE_SECONDS = 60;
	private const LOCK_TTL_SECONDS = 30;

	public static function maybe_run_due( string $hook, callable $handler ): bool {
		$scheduled = wp_next_scheduled( $hook );
		if ( false === $scheduled ) {
			return false;
		}

		if ( (int) $scheduled > time() - self::OVERDUE_SECONDS ) {
			return false;
		}

		$lock_key = 'translatewp_cron_kick_' . md5( $hook );
		if ( false !== get_transient( $lock_key ) ) {
			return false;
		}
		set_transient( $lock_key, 1, self::LOCK_TTL_SECONDS );

		wp_unschedule_event( (int) $scheduled, $hook );
		$handler();

		return true;
	}
}
