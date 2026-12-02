<?php

namespace TranslateWP\Components;

/** The explicit pause: set by a signed step or by the eligibility answer, always won by the constant. */
class EngineSwitch {

	public const OPTION = 'translatewp_background_paused';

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
