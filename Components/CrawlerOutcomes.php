<?php

namespace TranslateWP\Components;

/**
 * What search engines got: the pages served translated and the pages served
 * as the original, counted per day for a week, and the last pages that went out
 * in the original language with the texts they were missing. Recorded at most
 * once a minute, so crawler traffic never writes on every request; on a busy
 * site the counts are of the visits checked, not of all visits.
 */
class CrawlerOutcomes {

	public const OPTION         = 'translatewp_crawler_outcomes';
	public const LOCK_TRANSIENT = 'twp_crawler_outcome_lock';

	private const DAYS        = 7;
	private const RECENT      = 20;
	private const WRITE_EVERY = 60;
	private const TEXTS       = 3;
	private const TEXT_LENGTH = 80;

	/**
	 * Notes one crawler visit and what it was given.
	 *
	 * @param bool     $served   Whether the crawler got the translated page.
	 * @param string   $address  The page's source address.
	 * @param string   $language The translation language asked for.
	 * @param int|null $missing  How many texts had no translation, null when none was found at all.
	 * @param string[] $texts    Some of those texts.
	 */
	public static function record( bool $served, string $address, string $language, ?int $missing = null, array $texts = [] ): void {
		if ( false !== get_transient( self::LOCK_TRANSIENT ) ) {
			return;
		}
		set_transient( self::LOCK_TRANSIENT, 1, self::WRITE_EVERY );

		$data = self::read();
		$day  = gmdate( 'Y-m-d' );
		$data['days'][ $day ][ $served ? 'translated' : 'original' ] = (int) ( $data['days'][ $day ][ $served ? 'translated' : 'original' ] ?? 0 ) + 1;
		$data['days'] = array_slice( $data['days'], -self::DAYS, null, true );

		if ( ! $served ) {
			$entry = [
				'address'  => esc_url_raw( $address ),
				'language' => $language,
				'missing'  => $missing,
				'texts'    => array_map(
					static fn ( $text ): string => mb_substr( trim( wp_strip_all_tags( (string) $text ) ), 0, self::TEXT_LENGTH ),
					array_slice( array_values( $texts ), 0, self::TEXTS )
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

	private static function read(): array {
		$data = get_option( self::OPTION, [] );
		$data = is_array( $data ) ? $data : [];

		return [
			'days'   => is_array( $data['days'] ?? null ) ? $data['days'] : [],
			'recent' => is_array( $data['recent'] ?? null ) ? array_values( array_filter( $data['recent'], 'is_array' ) ) : [],
		];
	}
}
