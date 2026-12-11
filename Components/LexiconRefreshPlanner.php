<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\TranslationStoreSync;

/**
 * A Lexicon refresh, one bounded slice per engine step: the walk records on
 * each read page the texts that hold a changed term, with their fingerprint
 * per language and corrected ones left out; the first page holding a text
 * sends it. After the owner confirms, each text is pushed once per language,
 * the run waits for those jobs to end, then every page holding a refreshed
 * text asks the store for it again.
 */
class LexiconRefreshPlanner {

	public const SLICE_ROWS          = 100;
	public const SLICE_SECONDS       = 1.5;
	public const RETRY_SECONDS       = 60;
	public const WAIT_CHECK_SECONDS  = 60;
	public const JOB_POLLS_PER_CHECK = 3;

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
	 * One slice of whichever work is due: the proposal's walk first, then the
	 * confirmed refresh. Returns whether anything changed and whether more is
	 * due now.
	 *
	 * @return array{0:int,1:bool}
	 */
	public static function step( int $rows_limit = self::SLICE_ROWS, float $seconds = self::SLICE_SECONDS ): array {
		$now  = EngineLock::now();
		$plan = LexiconRefresh::plan();
		if ( null !== $plan && LexiconRefresh::WALKING === $plan['state'] && (int) $plan['retry_at'] <= $now ) {
			$changed = self::walk( $plan, $rows_limit, $seconds, $now );
		} elseif ( LexiconRefresh::running() ) {
			$changed = self::advance( $rows_limit, $seconds, $now );
		} else {
			return [ 0, false ];
		}

		$due = LexiconRefresh::due( $now );

		return [ $changed, null !== $due && $due <= $now ];
	}

	private static function walk( array $plan, int $rows_limit, float $seconds, int $now ): int {
		if ( null === $plan['corrections'] ) {
			$corrections = self::corrections();
			if ( null === $corrections ) {
				$plan['retry_at'] = $now + self::RETRY_SECONDS;
				LexiconRefresh::save( $plan );

				return 1;
			}
			$plan['corrections'] = $corrections;
		}

		if ( '' !== $plan['wide'] ) {
			return self::finish_wide( $plan );
		}

		$compiled = LexiconMatcher::compile( (array) $plan['terms'] );
		$indexer  = new Indexer( '', '', null, null, false );
		$source   = TranslationProxySettings::default_locale();
		$settings = [];
		foreach ( (array) $plan['languages'] as $language ) {
			$settings[ $language ] = TranslationProxySettings::ai_settings( (string) $language );
		}

		$started = microtime( true );
		$rows    = self::queue()->finished_read_rows_after( (int) $plan['cursor'], $rows_limit );
		$taken   = 0;
		foreach ( $rows as $row ) {
			if ( $taken > 0 && ( microtime( true ) - $started ) >= $seconds ) {
				break;
			}

			$items                  = self::page_items( $row );
			$matched                = self::matched_items( $items, $compiled );
			$plan['items_total']   += count( $items );
			$plan['items_matched'] += count( $matched );
			$entries                = [];
			foreach ( $matched as $key => $item ) {
				$hashes = [];
				foreach ( $settings as $language => $ai_settings ) {
					$stamped = $indexer->stamp_hashes( (string) $language, [ $item ], $source, $ai_settings );
					$hash    = (string) ( $stamped[0]['cache']['hash'] ?? '' );
					if ( '' !== $hash && ! in_array( $hash, (array) ( $plan['corrections'][ $language ] ?? [] ), true ) ) {
						$hashes[ $language ] = $hash;
					}
				}
				if ( ! $hashes ) {
					continue;
				}

				$owner = ! isset( $plan['keys'][ $key ] );
				if ( $owner ) {
					if ( count( $plan['keys'] ) >= LexiconRefresh::MAX_DISTINCT_TEXTS ) {
						$plan['wide'] = LexiconRefresh::WIDE_MANY;

						return self::finish_wide( $plan );
					}
					$plan['keys'][ $key ]  = (int) $row['id'];
					$plan['texts']        += 1;
					$plan['translations'] += count( $hashes );
				}
				$entries[] = [
					'key'    => $key,
					'item'   => $item,
					'hashes' => $hashes,
					'owner'  => $owner,
				];
			}
			if ( $entries ) {
				update_post_meta( (int) $row['id'], LexiconRefresh::META_PREFIX . $plan['id'], $entries );
				++$plan['pages'];
			}

			$plan['cursor'] = (int) $row['id'];
			++$plan['pages_seen'];
			++$taken;
		}

		if ( $taken < $rows_limit && count( $rows ) === $taken ) {
			if ( $plan['items_matched'] * 100 > $plan['items_total'] * LexiconRefresh::MAX_SHARE_PERCENT ) {
				$plan['wide'] = LexiconRefresh::WIDE_MOST;

				return self::finish_wide( $plan );
			}
			$plan['state'] = LexiconRefresh::FOUND;
		}
		LexiconRefresh::save( $plan );

		return 1;
	}

	/** A plan that cannot be narrowed counts what a retranslation of every page in its languages queues. */
	private static function finish_wide( array $plan ): int {
		delete_post_meta_by_key( LexiconRefresh::META_PREFIX . $plan['id'] );
		$plan['keys']         = [];
		$plan['texts']        = 0;
		$plan['pages']        = 0;
		$plan['translations'] = 0;
		$plan['rows']         = count( ( new Indexer() )->everything_rows( (array) $plan['languages'] )[0] );
		$plan['state']        = LexiconRefresh::FOUND;
		LexiconRefresh::save( $plan );

		return 1;
	}

	/**
	 * The corrected fingerprints per language: none on a 404, null on any
	 * other failure.
	 *
	 * @return array<string,string[]>|null
	 */
	private static function corrections(): ?array {
		$response = SiteRequests::get( '/v1/site/translation-overrides/fingerprints' );
		if ( is_wp_error( $response ) ) {
			$data = (array) $response->get_error_data();

			return 404 === (int) ( $data['status'] ?? 0 ) ? [] : null;
		}

		$corrections = [];
		foreach ( is_array( $response['fingerprints'] ?? null ) ? $response['fingerprints'] : [] as $language => $fingerprints ) {
			$corrections[ (string) $language ] = array_values( array_map( 'strval', (array) $fingerprints ) );
		}

		return $corrections;
	}

	/** A read page's items and its title, the way a push sends them. */
	public static function page_items( array $row ): array {
		$items = is_array( $row['items'] ?? null ) ? array_values( array_filter( $row['items'], 'is_array' ) ) : [];
		$title = Indexer::title_item( (string) ( $row['page_title'] ?? '' ) );
		if ( null !== $title ) {
			$items[] = $title;
		}

		$distinct = [];
		foreach ( $items as $item ) {
			if ( '' !== (string) ( $item['markerPayload'] ?? '' ) ) {
				$distinct[ self::key( $item ) ] = $item;
			}
		}

		return $distinct;
	}

	/**
	 * The items whose text holds a term, keyed like page_items(): the same
	 * text of the same kind is one text, however often a page repeats it.
	 *
	 * @param array       $items    From page_items().
	 * @param string|null $compiled From LexiconMatcher::compile().
	 */
	public static function matched_items( array $items, ?string $compiled ): array {
		return array_filter( $items, static fn ( array $item ): bool => LexiconMatcher::matches( $compiled, (string) $item['markerPayload'] ) );
	}

	private static function key( array $item ): string {
		return substr( md5( (string) ( $item['contextKind'] ?? '' ) . '|' . (string) $item['markerPayload'] ), 0, 16 );
	}

	private static function advance( int $rows_limit, float $seconds, int $now ): int {
		$run = LexiconRefresh::run();
		if ( (int) $run['check_at'] > $now ) {
			return 0;
		}
		if ( LexiconRefresh::SENDING === $run['state'] ) {
			$run = self::send( $run, $rows_limit, $seconds, $now );
		} elseif ( LexiconRefresh::WAITING === $run['state'] ) {
			$run = self::wait( $run, $now );
		} elseif ( LexiconRefresh::SETTLING === $run['state'] ) {
			$run = self::settle( $run, $rows_limit, $seconds );
		} else {
			return 0;
		}
		LexiconRefresh::save_run( $run );

		return 1;
	}

	/** One push row per page and language; a row already waiting or being pushed is retried after the rest. */
	private static function send( array $run, int $rows_limit, float $seconds, int $now ): array {
		$queue   = self::queue();
		$started = microtime( true );
		$rows    = $queue->read_rows_with_meta_after( LexiconRefresh::META_PREFIX . $run['id'], (int) $run['cursor'], $rows_limit );
		if ( ! $rows && $run['deferred'] ) {
			$retry           = $run['deferred'];
			$run['deferred'] = [];
			foreach ( $retry as $owed ) {
				[ $row_id, $language ] = $owed;
				$row                   = $queue->read_rows_with_meta_after( LexiconRefresh::META_PREFIX . $run['id'], $row_id - 1, 1 )[0] ?? null;
				if ( null !== $row && (int) $row['id'] === (int) $row_id ) {
					$run = self::push( $queue, $run, $row, [ $language ] );
				}
			}
			if ( $run['deferred'] ) {
				$run['check_at'] = $now + self::RETRY_SECONDS;
			} else {
				$run['state']    = LexiconRefresh::WAITING;
				$run['check_at'] = 0;
			}

			return $run;
		}

		$taken = 0;
		foreach ( $rows as $row ) {
			if ( $taken > 0 && ( microtime( true ) - $started ) >= $seconds ) {
				break;
			}
			$run           = self::push( $queue, $run, $row, (array) $run['languages'] );
			$run['cursor'] = (int) $row['id'];
			++$taken;
		}
		if ( $taken < $rows_limit && count( $rows ) === $taken && ! $run['deferred'] ) {
			$run['state']    = LexiconRefresh::WAITING;
			$run['check_at'] = 0;
		}
		Indexer::schedule_drain();

		return $run;
	}

	private static function push( IndexQueue $queue, array $run, array $row, array $languages ): array {
		foreach ( $languages as $language ) {
			$items = [];
			foreach ( is_array( $row['meta'] ) ? $row['meta'] : [] as $entry ) {
				if ( ! empty( $entry['owner'] ) && isset( $entry['hashes'][ $language ] ) ) {
					$items[] = $entry['item'];
				}
			}
			if ( ! $items ) {
				continue;
			}

			$pushed = $queue->enqueue_push(
				[
					'object_type' => (string) $row['object_type'],
					'object_id'   => (int) $row['object_id'],
					'url'         => (string) $row['url'],
					'page_title'  => (string) $row['page_title'],
					'language'    => (string) $language,
					'priority'    => Indexer::PRIORITY_DEFAULT,
					'purpose'     => Indexer::BACKGROUND_PURPOSE,
					'payload'     => (string) wp_json_encode( array_values( $items ) ),
				],
				IndexQueue::RETRANSLATE_ONLY_THESE
			);
			if ( false === $pushed ) {
				$run['deferred'][] = [ (int) $row['id'], (string) $language ];
				continue;
			}
			update_post_meta( (int) $pushed, IndexQueue::META_REFRESH_PLAN, (string) $run['id'] );
			$run['sent'] += count( $items );
		}

		return $run;
	}

	/** The refresh waits until no page row it pushed is still in line or in an open job. */
	private static function wait( array $run, int $now ): array {
		$queue        = self::queue();
		[ $open, $jobs ] = $queue->open_refresh_pushes( (string) $run['id'], self::JOB_POLLS_PER_CHECK );
		if ( $jobs ) {
			$indexer = new Indexer();
			$known   = [];
			foreach ( $jobs as $row_id ) {
				$indexer->job_outcome_for_row( (int) $row_id, $known );
			}
			// A job that ended frees every row it carried.
			$open = $queue->open_refresh_pushes( (string) $run['id'], 0 )[0];
		}
		if ( $open > 0 ) {
			$run['check_at'] = $now + self::WAIT_CHECK_SECONDS;

			return $run;
		}

		$queue->forget_refresh_pushes();
		$run['state']  = LexiconRefresh::SETTLING;
		$run['cursor'] = 0;

		return $run;
	}

	/** Marks every page that holds a refreshed text for the store back-fill, then bumps the cache generation. */
	private static function settle( array $run, int $rows_limit, float $seconds ): array {
		$started = microtime( true );
		$meta    = LexiconRefresh::META_PREFIX . $run['id'];
		$rows    = self::queue()->read_rows_with_meta_after( $meta, (int) $run['cursor'], $rows_limit );
		$source  = TranslationProxySettings::default_locale();
		$taken   = 0;
		foreach ( $rows as $row ) {
			if ( $taken > 0 && ( microtime( true ) - $started ) >= $seconds ) {
				break;
			}
			foreach ( (array) $run['languages'] as $language ) {
				$segments = [];
				foreach ( is_array( $row['meta'] ) ? $row['meta'] : [] as $entry ) {
					if ( isset( $entry['hashes'][ $language ] ) ) {
						$segments[] = [
							'hash'          => (string) $entry['hashes'][ $language ],
							'markerPayload' => (string) $entry['item']['markerPayload'],
							'kind'          => (string) ( $entry['item']['contextKind'] ?? '' ),
						];
					}
				}
				if ( $segments ) {
					TranslationStore::record_pending( (string) $row['url'], (int) $row['object_id'], (string) $language, $source, $segments );
				}
			}
			$run['cursor'] = (int) $row['id'];
			++$taken;
		}

		if ( $taken < $rows_limit && count( $rows ) === $taken ) {
			delete_post_meta_by_key( $meta );
			TranslationStore::bump_cache_generation( (array) $run['languages'] );
			$run['state'] = LexiconRefresh::DONE;
		}
		TranslationStoreSync::schedule_backfill( 0 );

		return $run;
	}
}
