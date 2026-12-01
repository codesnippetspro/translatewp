<?php

namespace TranslateWP\Components;

/**
 * What search engines got: the pages served translated and the pages served
 * as the original, counted per day for seven calendar days (UTC), and the last
 * pages that went out in the original language with how many texts they were
 * missing and a few of those texts. Recorded at most once a minute, so crawler
 * traffic never writes on every request; on a busy site the counts are of the
 * visits checked, not of all visits. Requests from logged-in visitors are never
 * recorded, and a text is kept only when the caller says it is public.
 */
class CrawlerOutcomes {

	public const OPTION      = 'translatewp_crawler_outcomes';
	public const LOCK_OPTION = 'translatewp_crawler_outcome_lock';

	private const DAYS        = 7;
	private const RECENT      = 20;
	private const WRITE_EVERY = 60;
	private const TEXTS       = 3;
	private const TEXT_LENGTH = 80;

	/**
	 * Notes one crawler visit and what it was given.
	 *
	 * @param bool                   $served   Whether the crawler got the translated page.
	 * @param string                 $address  The page's source address.
	 * @param string                 $language The translation language asked for.
	 * @param int|null               $missing  How many texts had no translation, null when none was found at all.
	 * @param string[]|callable|null $texts    Some of those texts, only ever public ones; a callable is run once, when the visit is written.
	 */
	public static function record( bool $served, string $address, string $language, ?int $missing = null, $texts = null ): void {
		if ( is_user_logged_in() || ! self::take_the_minute() ) {
			return;
		}

		$data = self::read();
		$day  = gmdate( 'Y-m-d' );
		$data['days'][ $day ][ $served ? 'translated' : 'original' ] = (int) ( $data['days'][ $day ][ $served ? 'translated' : 'original' ] ?? 0 ) + 1;

		if ( ! $served ) {
			$texts = is_callable( $texts ) ? $texts() : $texts;
			$entry = [
				'address'  => esc_url_raw( $address ),
				'language' => $language,
				'missing'  => $missing,
				'texts'    => array_map(
					static fn ( $text ): string => mb_substr( trim( wp_strip_all_tags( (string) $text ) ), 0, self::TEXT_LENGTH ),
					array_slice( array_values( is_array( $texts ) ? $texts : [] ), 0, self::TEXTS )
				),
				'at'       => time(),
			];
			$data['recent'] = array_slice(
				array_merge(
					[ $entry ],
					array_values( array_filter( $data['recent'], static fn ( array $old ): bool => $old['address'] !== $entry['address'] || $old['language'] !== $entry['language'] ) )
				),
				0,
				self::RECENT
			);
		}

		update_option( self::OPTION, $data, false );
	}

	/**
	 * The week's counts and the latest pages served in the original language.
	 *
	 * @return array{translated: int, original: int, recent: array<int,array>}
	 */
	public static function summary(): array {
		$data       = self::read();
		$translated = 0;
		$original   = 0;
		foreach ( $data['days'] as $counts ) {
			$translated += (int) ( $counts['translated'] ?? 0 );
			$original   += (int) ( $counts['original'] ?? 0 );
		}

		return [
			'translated' => $translated,
			'original'   => $original,
			'recent'     => $data['recent'],
		];
	}

	/** The record, with the days before the seven calendar days (UTC) dropped. */
	private static function read(): array {
		$data = get_option( self::OPTION, [] );
		$data = is_array( $data ) ? $data : [];
		$days = is_array( $data['days'] ?? null ) ? $data['days'] : [];
		$from = gmdate( 'Y-m-d', time() - ( self::DAYS - 1 ) * 86400 );

		return [
			'days'   => array_filter( $days, static fn ( $day ): bool => (string) $day >= $from, ARRAY_FILTER_USE_KEY ),
			'recent' => is_array( $data['recent'] ?? null ) ? array_values( array_filter( $data['recent'], 'is_array' ) ) : [],
		];
	}

	/**
	 * One worker takes each minute. The INSERT IGNORE lets exactly one of
	 * several simultaneous workers create the lock row; a lapsed lock is taken
	 * over with an update that only succeeds for the worker that still sees the
	 * old expiry. A get-then-set would let two workers both pass.
	 */
	private static function take_the_minute(): bool {
		global $wpdb;

		$now     = time();
		$expires = (string) ( $now + self::WRITE_EVERY );

		// The statements hold only placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$created = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
				self::LOCK_OPTION,
				$expires
			)
		);
		if ( 1 === (int) $created ) {
			return true;
		}

		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( null === $held || (int) $held > $now ) {
			return false;
		}

		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$expires,
				self::LOCK_OPTION,
				(string) $held
			)
		);
		// phpcs:enable

		return 1 === (int) $taken;
	}
}
