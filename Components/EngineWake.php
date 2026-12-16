<?php

namespace TranslateWP\Components;

/**
 * Tells the service the site has queued work for its engine, so the engine
 * calls within about a minute instead of at its next idle call. One wake a
 * minute at most; a wake that fails is not retried, the idle call still comes.
 */
class EngineWake {

	public const HOOK            = 'translatewp_engine_wake';
	public const SENT_AT_OPTION  = 'translatewp_engine_wake_sent_at';
	public const ROUTE           = '/v1/background/wake';
	public const EVERY_SECONDS   = 60;
	private const TIMEOUT_SECONDS = 3;

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'send' ], 10, 0 );
	}

	/**
	 * Asks for a wake after the site queued engine work on its own: sent at
	 * once from a scheduled task or WP-CLI, from a scheduled event after an
	 * admin's action, never from a visitor's request.
	 */
	public static function request(): void {
		if ( EngineSwitch::off() || ! SiteConnection::is_connected() || self::recently_sent() ) {
			return;
		}

		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::send();
			return;
		}

		if ( current_user_can( 'manage_options' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	public static function send(): void {
		if ( EngineSwitch::off() || ! SiteConnection::is_connected() || self::recently_sent() ) {
			return;
		}

		update_option( self::SENT_AT_OPTION, time(), false );
		SiteRequests::post( self::ROUTE, [], self::TIMEOUT_SECONDS );
	}

	private static function recently_sent(): bool {
		return (int) get_option( self::SENT_AT_OPTION, 0 ) > time() - self::EVERY_SECONDS;
	}
}
