<?php

namespace TranslateWP\Components;

/** The explicit pause, and whether the service's engine works this site. */
class EngineSwitch {

	public const OPTION = 'translatewp_background_paused';

	public const CALLED_OPTION = 'translatewp_engine_called_at';

	// Longer than the engine's idle call interval and the longest wait a step asks for.
	public const CALLED_WITHIN_SECONDS = 7200;

	private const CALLED_WRITE_SECONDS = 60;

	/** Records a signed call of the engine; the stored time moves at most once a minute. */
	public static function called(): void {
		$now = EngineLock::now();
		if ( (int) get_option( self::CALLED_OPTION, 0 ) <= $now - self::CALLED_WRITE_SECONDS ) {
			update_option( self::CALLED_OPTION, $now, false );
		}
	}

	/** Whether the engine called this site recently, paused or not. */
	public static function runs(): bool {
		return (int) get_option( self::CALLED_OPTION, 0 ) > EngineLock::now() - self::CALLED_WITHIN_SECONDS;
	}

	public static function off(): bool {
		return defined( 'TRANSLATEWP_BACKGROUND_OFF' ) || (bool) get_option( self::OPTION, false );
	}

	public static function observe( array $response ): void {
		if ( isset( $response['backgroundPaused'] ) && is_bool( $response['backgroundPaused'] ) ) {
			self::set_paused( $response['backgroundPaused'] );
		}
	}

	public static function set_paused( bool $paused ): void {
		if ( $paused ) {
			if ( ! get_option( self::OPTION, false ) ) {
				update_option( self::OPTION, true, false );
			}
		} else {
			delete_option( self::OPTION );
		}
	}
}
