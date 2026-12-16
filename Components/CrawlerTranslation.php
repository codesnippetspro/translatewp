<?php

namespace TranslateWP\Components;

/**
 * The translation of one page for a crawler. The segments the site last read
 * from the page are fingerprinted for the language and looked up in the
 * service's cache; the map holds the texts of every segment the cache has,
 * and says whether it holds them all. Nothing is translated here: a segment
 * the cache does not hold yet is left to the normal indexing, and the caller
 * serves the page translated only when no text of it is left without one.
 */
class CrawlerTranslation {

	private const LOOKUP_BATCH_SIZE = 100;

	// A complete answer is reused longer than an incomplete one.
	private const COMPLETE_TTL   = 600;
	private const INCOMPLETE_TTL = 60;

	private const CACHE_PREFIX = 'twp_crawler_lookup_';

	/** What a page that has no read segments to look up gives. */
	public const NO_PAGE_MAP = [
		'map'      => [],
		'complete' => false,
	];

	// The texts of the segments that stand on at least two read pages (header,
	// footer, menus, widgets), kept for the pages the site never read. Built by
	// the readiness pass, only read by a crawler request.
	private const SHARED_PREFIX        = 'twp_crawler_shared_';
	private const SHARED_TTL           = 3600;
	private const SHARED_REBUILD_AFTER = 600;
	private const SHARED_MAX_PAGES     = 200;

	/**
	 * The page's source text => translated text map: every text the service's
	 * cache holds for the page's read segments, which may be only some of them.
	 *
	 * @param int           $post_id The page; 0 for the posts index home page.
	 * @param string        $locale  The translation language.
	 * @param callable|null $lookup  fn( string $locale, string[] $hashes ): array|\WP_Error, the service's cache by default.
	 */
	public static function map( int $post_id, string $locale, ?callable $lookup = null ): array {
		return self::lookup( $post_id, $locale, $lookup )['map'];
	}

	/**
	 * The page's map and whether the cache held every segment of the page. A
	 * complete answer is kept longer than one that still lacks segments.
	 *
	 * @return array{map: array<string,string>, complete: bool}
	 */
	public static function lookup( int $post_id, string $locale, ?callable $lookup = null ): array {
		$cached = get_transient( self::cache_key( $post_id, $locale ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$answer = self::build( $post_id, $locale, $lookup ?? [ TranslationStore::class, 'remote_lookup_result' ] );
		set_transient( self::cache_key( $post_id, $locale ), $answer, $answer['complete'] ? self::COMPLETE_TTL : self::INCOMPLETE_TTL );

		return $answer;
	}

	/** The page's map as last looked up, [] when no lookup is cached; never asks the service. */
	public static function cached( int $post_id, string $locale ): array {
		$cached = get_transient( self::cache_key( $post_id, $locale ) );

		return is_array( $cached ) && is_array( $cached['map'] ?? null ) ? $cached['map'] : [];
	}

	/** The language's shared texts, [] until the readiness pass has built them. */
	public static function shared_map( string $locale ): array {
		$cached = get_transient( self::shared_key( $locale ) );

		return is_array( $cached ) && is_array( $cached['map'] ?? null ) ? $cached['map'] : [];
	}

	/**
	 * Builds the shared map of each language whose map is missing or older than
	 * ten minutes, until the time is spent. A language whose lookup fails keeps
	 * the map it had.
	 *
	 * @param string[]      $locales The translation languages.
	 * @param float         $seconds How long the rebuild may take.
	 * @param callable|null $lookup  fn( string $locale, string[] $hashes ): array|\WP_Error, the service's cache by default.
	 * @return string[] The languages rebuilt.
	 */
	public static function rebuild_shared_maps( array $locales, float $seconds, ?callable $lookup = null ): array {
		$deadline = microtime( true ) + $seconds;
		$due      = array_values(
			array_filter(
				$locales,
				static function ( $locale ): bool {
					$cached = get_transient( self::shared_key( (string) $locale ) );

					return ! is_array( $cached ) || (int) ( $cached['built'] ?? 0 ) < time() - self::SHARED_REBUILD_AFTER;
				}
			)
		);
		if ( ! $due ) {
			return [];
		}

		if ( microtime( true ) >= $deadline ) {
			return [];
		}

		$pages = [];
		foreach ( ( new IndexQueue() )->read_rows( self::SHARED_MAX_PAGES ) as $row ) {
			$pages[] = array_values( array_filter( (array) $row['items'], static fn ( $item ): bool => '' !== (string) ( $item['markerPayload'] ?? '' ) ) );
		}

		$rebuilt = [];
		foreach ( $due as $locale ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}

			$map = self::build_shared_map( $pages, (string) $locale, $lookup ?? [ TranslationStore::class, 'remote_lookup_result' ], $deadline );
			if ( null === $map ) {
				continue;
			}

			set_transient(
                self::shared_key( (string) $locale ),
                [
					'built' => time(),
					'map' => $map,
				],
                self::SHARED_TTL
            );
			$rebuilt[] = (string) $locale;
		}

		return $rebuilt;
	}

	/** The shared texts of one language, null when the cache could not be asked. */
	private static function build_shared_map( array $pages, string $locale, callable $lookup, float $deadline ): ?array {
		$source_lang = TranslationProxySettings::default_locale();
		$ai_settings = TranslationProxySettings::ai_settings( $locale );
		$payloads    = [];
		$page_count  = [];
		foreach ( $pages as $index => $items ) {
			foreach ( $items as $item ) {
				$payload          = (string) $item['markerPayload'];
				$hash             = TranslationFingerprint::compute_hash( $payload, $source_lang, $locale, (string) ( $item['contextKind'] ?? TranslationFingerprint::CONTEXT_KIND_TEXT_FLOW ), $ai_settings );
				$payloads[ $hash ] = $payload;
				$page_count[ $hash ][ $index ] = true;
			}
		}
		$shared = array_values( array_filter( array_keys( $payloads ), static fn ( string $hash ): bool => count( $page_count[ $hash ] ) >= 2 ) );

		$seen = [];
		foreach ( array_chunk( $shared, self::LOOKUP_BATCH_SIZE ) as $hashes ) {
			if ( microtime( true ) >= $deadline ) {
				return null;
			}

			$found = call_user_func( $lookup, $locale, $hashes );
			if ( ! is_array( $found ) ) {
				return null;
			}

			foreach ( $hashes as $hash ) {
				foreach ( self::group_texts( $payloads[ $hash ], $found[ $hash ] ?? null ) ?? [] as $source_text => $translated_text ) {
					$seen[ $source_text ][ $translated_text ] = true;
				}
			}
		}

		$map = [];
		foreach ( $seen as $source_text => $translations ) {
			// A text two segments translate differently is context-dependent; it is not shared.
			if ( 1 === count( $translations ) ) {
				$map[ (string) $source_text ] = (string) array_key_first( $translations );
			}
		}

		return $map;
	}

	/**
	 * Of the given texts, the ones that are part of what the page's last read
	 * collected: public source text, never what one visitor was shown.
	 *
	 * @param int      $post_id The page; 0 for the posts index home page.
	 * @param string[] $texts   Texts found on the rendered page.
	 * @return string[]
	 */
	public static function read_texts( int $post_id, array $texts ): array {
		if ( ! $texts ) {
			return [];
		}

		$read = [];
		foreach ( ( new IndexQueue() )->read_items( self::object_type( $post_id ), $post_id ) as $item ) {
			foreach ( TranslationMarkerPayload::parse( (string) ( $item['markerPayload'] ?? '' ) ) as $text ) {
				$read[ trim( (string) $text ) ] = true;
			}
		}

		return array_values( array_filter( $texts, static fn ( $text ): bool => isset( $read[ trim( (string) $text ) ] ) ) );
	}

	public static function forget( int $post_id, string $locale ): void {
		delete_transient( self::cache_key( $post_id, $locale ) );
	}

	private static function object_type( int $post_id ): string {
		if ( $post_id > 0 ) {
			return (string) get_post_type( $post_id );
		}

		return \TranslateWP\Functionality\Indexer::NOT_FOUND_OBJECT_ID === $post_id ? \TranslateWP\Functionality\Indexer::NOT_FOUND_OBJECT_TYPE : 'home';
	}

	private static function build( int $post_id, string $locale, callable $lookup ): array {
		$items = ( new IndexQueue() )->read_items( self::object_type( $post_id ), $post_id );
		if ( ! $items ) {
			return [
				'map' => [],
				'complete' => false,
			];
		}

		$source_lang = TranslationProxySettings::default_locale();
		$ai_settings = TranslationProxySettings::ai_settings( $locale );
		$sources     = [];
		foreach ( $items as $item ) {
			$payload = (string) ( $item['markerPayload'] ?? '' );
			if ( '' === $payload ) {
				continue;
			}
			$context_kind     = (string) ( $item['contextKind'] ?? TranslationFingerprint::CONTEXT_KIND_TEXT_FLOW );
			$hash             = TranslationFingerprint::compute_hash( $payload, $source_lang, $locale, $context_kind, $ai_settings );
			$sources[ $hash ] = $payload;
		}

		$map      = [];
		$complete = true;
		foreach ( array_chunk( array_keys( $sources ), self::LOOKUP_BATCH_SIZE ) as $hashes ) {
			$found = call_user_func( $lookup, $locale, $hashes );
			if ( ! is_array( $found ) ) {
				return [
					'map' => $map,
					'complete' => false,
				];
			}

			foreach ( $hashes as $hash ) {
				$texts = self::group_texts( $sources[ $hash ], $found[ $hash ] ?? null );
				if ( null === $texts ) {
					$complete = false;
					continue;
				}
				$map = array_merge( $map, $texts );
			}
		}

		return [
			'map' => $map,
			'complete' => $complete,
		];
	}

	/**
	 * The source text => translated text pairs of one segment, null when the
	 * answer is missing or leaves any of its texts without a translation.
	 */
	private static function group_texts( string $payload, $translated ): ?array {
		if ( ! is_string( $translated ) || '' === trim( $translated ) ) {
			return null;
		}

		$translated_entries = TranslationMarkerPayload::parse( $translated );
		$texts              = [];
		foreach ( TranslationMarkerPayload::parse( $payload ) as $id => $source_text ) {
			$source_text     = trim( $source_text );
			$translated_text = trim( (string) ( $translated_entries[ $id ] ?? '' ) );
			if ( '' === $source_text ) {
				continue;
			}
			if ( '' === $translated_text ) {
				return null;
			}
			$texts[ $source_text ] = $translated_text;
		}

		return $texts;
	}

	private static function shared_key( string $locale ): string {
		return self::SHARED_PREFIX . md5( $locale . '|' . TranslationStore::cache_generation_for( $locale ) );
	}

	private static function cache_key( int $post_id, string $locale ): string {
		return self::CACHE_PREFIX . md5( $post_id . '|' . $locale . '|' . TranslationStore::cache_generation_for( $locale ) );
	}
}
