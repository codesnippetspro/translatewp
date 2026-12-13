<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\CrawlerResponse;
use TranslateWP\Functionality\Indexer;

/**
 * Whether a page in a language is served translated, judged by the crawler's
 * own rule from the text the engine last read of the page.
 */
class Serveability {

	public const PROFILE_META     = '_twp_coverage_profile';
	public const PROFILE_VERSION  = 1;
	public const WITHDRAWN_META   = '_twp_withdrawn';
	public const CHECKED_META     = '_twp_serveable_checked';
	public const CURSOR_OPTION    = 'translatewp_serveable_cursor';
	public const PAGES_PER_PASS   = 20;
	public const RECHECK_SECONDS  = 86400;
	public const COUNTS_OPTION    = 'translatewp_serveable_counts';
	public const COUNTS_SECONDS   = 3600;

	/** Keeps the profile of a page the engine read, on the page's read row. */
	public static function record_profile( int $post_id, string $html ): void {
		$row = ( new IndexQueue() )->read_row_id( (string) get_post_type( $post_id ), $post_id );
		if ( null === $row ) {
			return;
		}
		update_post_meta(
			$row,
			self::PROFILE_META,
			[
				'v'        => self::PROFILE_VERSION,
				'read_at'  => time(),
				'modified' => (string) get_post_field( 'post_modified_gmt', $post_id ),
				'entries'  => PageTextTranslator::profile( $html ),
			]
		);
	}

	/** Drops the profile of a page read elsewhere and the judgements made from it, so an older reading never judges or withdraws it. */
	public static function forget_profile( int $read_row_id ): void {
		delete_post_meta( $read_row_id, self::PROFILE_META );
		$queue = new IndexQueue();
		$page  = $queue->row_identity( $read_row_id );
		$keys  = array_map( static fn ( string $locale ): string => IndexQueue::row_key( $page['object_type'], $page['object_id'], $locale ), TranslationProxySettings::target_languages() );
		foreach ( $queue->rows_by_keys( $keys ) as $push ) {
			delete_post_meta( (int) $push['id'], self::WITHDRAWN_META );
			delete_post_meta( (int) $push['id'], self::CHECKED_META );
		}
	}

	/** The stored profile of a read row; null when there is none of this version. */
	public static function profile( int $read_row_id ): ?array {
		$profile = get_post_meta( $read_row_id, self::PROFILE_META, true );

		return is_array( $profile ) && self::PROFILE_VERSION === ( $profile['v'] ?? null ) && is_array( $profile['entries'] ?? null ) ? $profile : null;
	}

	/**
	 * Judges pages from their profiles with the crawler's rule while fill is on:
	 * first the pages whose push rows were just translated, then the next pages of
	 * the walk. A withdrawn page-language is recorded on its push row; a served one
	 * has no record. A judgement whose lookup failed is not recorded.
	 *
	 * @param ReadinessBudget $budget     The pass's time.
	 * @param int[]           $translated Push rows marked translated in this pass.
	 * @param callable|null   $lookup     fn( string $locale, string[] $hashes ): array|\WP_Error, the service's cache by default.
	 */
	public static function refresh( ReadinessBudget $budget, array $translated = [], ?callable $lookup = null ): int {
		if ( ! self::active() ) {
			return 0;
		}
		$counts = self::counts();
		if ( null === $counts || time() - $counts['at'] >= self::COUNTS_SECONDS ) {
			self::count();
		}
		$queue   = new IndexQueue();
		$locales = TranslationProxySettings::target_languages();
		$judged  = 0;
		foreach ( $translated as $push_id ) {
			if ( $budget->remaining_seconds() <= 0 ) {
				return $judged;
			}
			$push = $queue->row_identity( (int) $push_id );
			$read = $queue->read_row_id( $push['object_type'], $push['object_id'] );
			$profile = null === $read ? null : self::profile( $read );
			if ( null !== $profile && in_array( $push['language'], $locales, true ) ) {
				$judged += self::judge( (int) $push_id, $push['object_id'], $push['language'], $profile, $lookup ) ? 1 : 0;
			}
		}

		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$rows   = $queue->read_rows_with_meta_after( self::PROFILE_META, $cursor, self::PAGES_PER_PASS );
		foreach ( $rows as $row ) {
			if ( $budget->remaining_seconds() <= 0 ) {
				update_option( self::CURSOR_OPTION, $cursor, false );
				return $judged;
			}
			$profile = self::profile( (int) $row['id'] );
			if ( null !== $profile && $row['object_id'] > 0 ) {
				$keys   = array_map( static fn ( string $locale ): string => IndexQueue::row_key( $row['object_type'], $row['object_id'], $locale ), $locales );
				$pushes = $queue->rows_by_keys( $keys );
				foreach ( $locales as $index => $locale ) {
					$push = $pushes[ $keys[ $index ] ] ?? null;
					if ( null === $push || ! self::due( $push['id'], $profile, (int) $push['updated_at'] ) ) {
						continue;
					}
					// The page is taken up again next pass; the languages judged so far are not due then.
					if ( $budget->remaining_seconds() <= 0 ) {
						update_option( self::CURSOR_OPTION, $cursor, false );
						return $judged;
					}
					$judged += self::judge( $push['id'], $row['object_id'], $locale, $profile, $lookup ) ? 1 : 0;
				}
			}
			$cursor = (int) $row['id'];
		}
		update_option( self::CURSOR_OPTION, count( $rows ) < self::PAGES_PER_PASS ? 0 : $cursor, false );

		return $judged;
	}

	/** A page-language is judged again once its page was read or its row changed since, or after a day. */
	private static function due( int $push_id, array $profile, int $updated_at ): bool {
		$checked = (int) get_post_meta( $push_id, self::CHECKED_META, true );

		return $checked < (int) $profile['read_at'] || $checked < $updated_at || time() - $checked >= self::RECHECK_SECONDS;
	}

	/** Records whether the page-language is withdrawn; false when the answer could not be trusted. */
	private static function judge( int $push_id, int $post_id, string $locale, array $profile, ?callable $lookup ): bool {
		$asked  = false;
		$failed = false;
		$tracked = static function ( string $language, array $hashes ) use ( $lookup, &$asked, &$failed ) {
			$asked  = true;
			$answer = call_user_func( $lookup ?? [ TranslationStore::class, 'remote_lookup_result' ], $language, $hashes );
			$failed = $failed || ! is_array( $answer );
			return $answer;
		};
		CrawlerTranslation::forget( $post_id, $locale );
		$source = LanguageUrl::source( (string) get_permalink( $post_id ) );
		$rule   = CrawlerResponse::coverage_rule(
			PageTextTranslator::coverage( $profile['entries'], CrawlerResponse::page_map( $post_id, $source, $locale, false, $tracked ) )
		);
		$served = in_array( $rule, [ CrawlerResponse::RULE_COMPLETE, CrawlerResponse::RULE_TOLERATED ], true );
		if ( ! $served && ( ! $asked || $failed ) ) {
			return false;
		}
		if ( $served ) {
			delete_post_meta( $push_id, self::WITHDRAWN_META );
		} else {
			update_post_meta( $push_id, self::WITHDRAWN_META, $profile['modified'] . '|' . time() . '|' . $rule );
		}
		update_post_meta( $push_id, self::CHECKED_META, time() );

		return true;
	}

	/** Whether listings are limited to served page-languages: while fill is on. */
	public static function active(): bool {
		return FillCursor::on();
	}

	/**
	 * The languages each page is withdrawn in. A withdrawal counts only while it
	 * is about the page as it is now and was recorded since fill last went on.
	 *
	 * @param array<int, array{0: string, 1: int, 2: string}> $objects Pages as [ object type, id, modified GMT ].
	 * @param string[]                                        $locales Languages to ask about.
	 * @return array<int, string[]> Page id => withdrawn languages, for withdrawn pages only.
	 */
	public static function withdrawn( array $objects, array $locales ): array {
		if ( ! self::active() || ! $objects || ! $locales ) {
			return [];
		}
		$asked = [];
		foreach ( $objects as [ $type, $id, $modified ] ) {
			foreach ( $locales as $locale ) {
				$asked[ IndexQueue::row_key( (string) $type, (int) $id, (string) $locale ) ] = [ (int) $id, (string) $locale, (string) $modified ];
			}
		}
		$since     = FillCursor::on_since();
		$withdrawn = [];
		foreach ( ( new IndexQueue() )->meta_by_keys( array_keys( $asked ), self::WITHDRAWN_META ) as $key => $record ) {
			[ $id, $locale, $modified ] = $asked[ $key ];
			$parts = explode( '|', $record );
			if ( 3 === count( $parts ) && $parts[0] === $modified && (int) $parts[1] >= $since ) {
				$withdrawn[ $id ][] = $locale;
			}
		}

		return $withdrawn;
	}

	/**
	 * The last counts per language: withdrawn, listed (pages less withdrawn) and
	 * unknown (pages not judged, so listed). Null before the first count.
	 *
	 * @return array{at: int, pages: int, languages: array<string, array{withdrawn: int, listed: int, unknown: int}>}|null
	 */
	public static function counts(): ?array {
		$counts = get_option( self::COUNTS_OPTION, null );

		return is_array( $counts ) && isset( $counts['at'], $counts['pages'], $counts['languages'] ) ? $counts : null;
	}

	public static function published_pages(): int {
		$pages = 0;
		foreach ( Indexer::indexable_post_types() as $type ) {
			$pages += (int) ( wp_count_posts( $type )->publish ?? 0 );
		}

		return $pages;
	}

	private static function count(): void {
		$pages     = self::published_pages();
		$judged    = ( new IndexQueue() )->judged_by_language( self::CHECKED_META, self::WITHDRAWN_META, FillCursor::on_since() );
		$languages = [];
		foreach ( TranslationProxySettings::target_languages() as $locale ) {
			$withdrawn            = $judged[ $locale ]['withdrawn'] ?? 0;
			$languages[ $locale ] = [
				'withdrawn' => $withdrawn,
				'listed'    => max( 0, $pages - $withdrawn ),
				'unknown'   => max( 0, $pages - ( $judged[ $locale ]['judged'] ?? 0 ) ),
			];
		}
		update_option(
			self::COUNTS_OPTION,
			[
				'at'        => time(),
				'pages'     => $pages,
				'languages' => $languages,
			],
			false
		);
	}
}
