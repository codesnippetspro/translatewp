<?php

namespace TranslateWP\Components;

class DebouncedTask {

	public const DEBOUNCE_SECONDS = 120;

	public static function schedule( string $hook, array $args = [] ): void {
		$timestamp = wp_next_scheduled( $hook, $args );
		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook, $args );
			$timestamp = wp_next_scheduled( $hook, $args );
		}

		wp_schedule_single_event( time() + self::DEBOUNCE_SECONDS, $hook, $args );
	}

	/** Runs the hook's events that are due at $now in this request; returns when the next one is due, or null. */
	public static function run_due( string $hook, int $now ): ?int {
		$next = null;
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			foreach ( (array) ( $hooks[ $hook ] ?? [] ) as $event ) {
				$args = array_values( (array) ( $event['args'] ?? [] ) );
				if ( (int) $timestamp > $now ) {
					$next = null === $next ? (int) $timestamp : min( $next, (int) $timestamp );
					continue;
				}
				wp_unschedule_event( (int) $timestamp, $hook, $args );
				do_action( $hook, ...$args );
			}
		}

		return $next;
	}
}
