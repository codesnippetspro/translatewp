<?php

namespace TranslateWP\Components;

class AfterResponse {

	/**
	 * Runs work after the response has reached the visitor, on a server that
	 * can send it before the request ends (PHP-FPM, LiteSpeed). Null on any
	 * other server, where work started here would keep the visitor waiting.
	 *
	 * @return callable|null fn( callable $work ): void
	 */
	public static function runner(): ?callable {
		foreach ( [ 'fastcgi_finish_request', 'litespeed_finish_request' ] as $finish ) {
			if ( function_exists( $finish ) ) {
				return static function ( callable $work ) use ( $finish ): void {
					register_shutdown_function(
						static function () use ( $finish, $work ): void {
							$finish();
							$work();
						}
					);
				};
			}
		}

		return null;
	}
}
