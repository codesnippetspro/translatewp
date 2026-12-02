<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

/**
 * Walks the pages the site has read, in id order and in bounded slices, and
 * finds the texts that contain a changed Lexicon term. No page is read again
 * and nothing is sent anywhere: a slice only looks at the read pages' stored
 * items, so it costs a little time and one small write.
 */
class LexiconRefreshPlanner {

	public const SLICE_ROWS    = 200;
	public const SLICE_SECONDS = 3.0;

	/**
	 * The queue tests replace.
	 *
	 * @var IndexQueue|null
	 */
	public static ?IndexQueue $queue = null;

	private static function queue(): IndexQueue {
		return self::$queue ?? new IndexQueue();
	}

	/**
	 * One slice of the walk. Returns whether the plan changed (a cursor moved
	 * or the walk ended) and whether more of the walk is left.
	 *
	 * @return array{0:int,1:bool}
	 */
	public static function step( int $rows_limit = self::SLICE_ROWS, float $seconds = self::SLICE_SECONDS ): array {
		$plan = LexiconRefresh::plan();
		if ( null === $plan || LexiconRefresh::WALKING !== $plan['state'] ) {
			return [ 0, false ];
		}

		$compiled = LexiconMatcher::compile( (array) $plan['terms'] );
		$started  = microtime( true );
		$rows     = self::queue()->finished_read_rows_after( (int) $plan['cursor'], $rows_limit );
		$taken    = 0;
		foreach ( $rows as $row ) {
			if ( $taken > 0 && ( microtime( true ) - $started ) >= $seconds ) {
				break;
			}
			$matched = self::matched_items( $row, $compiled );
			if ( [] !== $matched ) {
				$plan['texts'] += count( $matched );
				++$plan['pages'];
			}
			$plan['cursor'] = (int) $row['id'];
			++$plan['pages_seen'];
			++$taken;
		}

		if ( $taken < $rows_limit && count( $rows ) === $taken ) {
			$plan['state'] = LexiconRefresh::FOUND;
		}
		LexiconRefresh::save( $plan );

		return [ 1, LexiconRefresh::WALKING === $plan['state'] ];
	}

	/**
	 * The items of a read page whose text contains a term, one for each
	 * distinct fingerprint the page would send.
	 *
	 * @param array       $row      A finished read row.
	 * @param string|null $compiled From LexiconMatcher::compile().
	 */
	public static function matched_items( array $row, ?string $compiled ): array {
		$matched = [];
		foreach ( is_array( $row['items'] ?? null ) ? $row['items'] : [] as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['markerPayload'] ?? '' ) || ! LexiconMatcher::matches( $compiled, (string) $item['markerPayload'] ) ) {
				continue;
			}

			// The same text of the same kind is one fingerprint, however often the page repeats it.
			$matched[ (string) ( $item['contextKind'] ?? '' ) . '|' . (string) $item['markerPayload'] ] = $item;
		}

		$matched = array_values( $matched );

		return $matched;
	}

	/**
	 * The exact fingerprint of each matched item in each language of a plan,
	 * the same ones the push sends: language => hash => item. The walk counts
	 * them; whatever pushes them later asks for them here.
	 *
	 * @param array $row  A finished read row.
	 * @param array $plan The plan (terms and languages).
	 */
	public static function hashes_for_row( array $row, array $plan, ?Indexer $indexer = null ): array {
		$matched = self::matched_items( $row, LexiconMatcher::compile( (array) $plan['terms'] ) );
		if ( [] === $matched ) {
			return [];
		}

		$indexer     = $indexer ?? new Indexer( '', '', null, null, false );
		$source_lang = TranslationProxySettings::default_locale();
		$out         = [];
		foreach ( (array) $plan['languages'] as $language ) {
			foreach ( $indexer->stamp_hashes( (string) $language, $matched, $source_lang, TranslationProxySettings::ai_settings( (string) $language ) ) as $item ) {
				$out[ (string) $language ][ (string) $item['cache']['hash'] ] = $item;
			}
		}

		return $out;
	}
}
