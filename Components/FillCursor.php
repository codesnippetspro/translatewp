<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

class FillCursor {

	public const OPTION         = 'translatewp_fill';
	public const FRONTIER_MAX   = 200;
	public const WALK_PAGES     = 20;
	public const BUDGET_SECONDS = 2.0;
	public const MAX_QUERIES    = 50;
	public const SLICE_START_QUERIES = 8;
	public const SLICE_WRITE_QUERIES = 18;
	public const PAGE_QUERIES        = 3;
	public const PARENT_DEPTH        = 3;

	public static function observe( $fill ): void {
		$state = self::state();
		if ( false === $fill ) {
			if ( null !== $state['settings'] ) {
				$state['settings'] = null;
				self::save( $state );
				ActionLog::record( 'Search listing: fill is off, so every translated page is listed again.' );
				self::forget_reads();
			}
			return;
		}
		if ( ! is_array( $fill ) ) {
			return;
		}
		$noindex  = is_array( $fill['noindex'] ?? null ) ? $fill['noindex'] : [];
		$settings = [
			'noindex_per_post'       => true === ( $noindex['perPost'] ?? true ),
			'noindex_blog_public'    => true === ( $noindex['blogPublic'] ?? false ),
			'finished_counts_failed' => true === ( $fill['finishedCountsFailed'] ?? true ),
		];
		if ( $settings !== $state['settings'] ) {
			if ( null === $state['settings'] ) {
				$state['on_since'] = time();
				ActionLog::record( 'Search listing: fill is on, so sitemaps and hreflang list a page in a language only once a crawler is served it translated.' );
			}
			$state['settings'] = $settings;
			self::save( $state );
		}
	}

	/** When fill last went on, in Unix seconds; 0 when it never has. */
	public static function on_since(): int {
		return self::state()['on_since'];
	}

	public static function settings(): ?array {
		return self::state()['settings'];
	}

	public static function on(): bool {
		return '' === self::off_reason();
	}

	/** Why fill is off, in the admin's words; empty while it is on. */
	public static function off_reason(): string {
		if ( null === self::settings() ) {
			return 'not offered by the service';
		}
		$own = self::own_key_languages();
		if ( ! $own || true === apply_filters( 'translatewp_fill_own_key_allowed', false, $own ) ) {
			return '';
		}

		return sprintf( 'own AI key on %d of %d languages and not switched on', count( $own ), count( Indexer::target_languages( null ) ) );
	}

	/**
	 * The target languages translated on an own AI key.
	 *
	 * @return string[] Sorted.
	 */
	public static function own_key_languages(): array {
		$own = array_values( array_filter( array_map( 'strval', Indexer::target_languages( null ) ), static fn ( string $language ): bool => [] !== QuotaHandoff::providers_for( $language ) ) );
		sort( $own );

		return $own;
	}

	/**
	 * What switching fill on for the own AI key covers: the published pages, the
	 * languages on the key and an estimate of the tokens the provider bills (pages
	 * x languages x the site's average; actual use varies), null when the site has
	 * no usage to estimate from.
	 *
	 * @return array{pages: int, languages: string[], estimate: int|null}
	 */
	public static function own_key_figures(): array {
		$languages = self::own_key_languages();
		$pages     = Serveability::published_pages();
		$average   = $languages ? PageLanguageCost::average() : null;

		return [
			'pages'     => $pages,
			'languages' => $languages,
			'estimate'  => null === $average ? null : $pages * count( $languages ) * $average,
		];
	}

	public static function holds_completion( IndexQueue $queue, string $language, array $count ): bool {
		if ( ! self::on() ) {
			return false;
		}
		$pass = self::state()['pass'];
		if ( null === $pass || ! $pass['walked'] || ! in_array( $language, $pass['languages'], true ) ) {
			return true;
		}
		if ( ! self::settings()['finished_counts_failed'] && ( $count['dead'] > 0 || self::dead_reads( $queue ) > 0 ) ) {
			return true;
		}

		return self::live_reads( $queue ) > 0;
	}

	private static function coverage_exclusions( array $types, array $settings ): array {
		$query    = [
			'post_type'      => $types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'none',
		];
		$excluded = array_fill_keys( get_posts( $query + [ 'has_password' => true ] ), true );
		$flags    = [
			[
				'key'     => PageExclusion::META_KEY,
				'compare' => 'NOT IN',
				'value'   => [ '', '0' ],
			],
		];
		if ( $settings['noindex_per_post'] ) {
			$flags[] = [
				'key'   => '_yoast_wpseo_meta-robots-noindex',
				'value' => '1',
			];
			$flags[] = [
				'key'     => 'rank_math_robots',
				'compare' => 'LIKE',
				'value'   => serialize( 'noindex' ),
			];
		}
		foreach ( $flags as $flag ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- IDs matching one exclusion flag.
			foreach ( get_posts( $query + [ 'meta_query' => [ $flag ] ] ) as $id ) {
				$excluded[ $id ] = true;
			}
		}

		return $excluded;
	}

	/**
	 * Published page coverage by target language.
	 *
	 * @return array{pages: int, ready: array<string, int>, running: bool}|null
	 */
	public static function coverage( IndexQueue $queue, array $rows ): ?array {
		if ( ! self::on() ) {
			return null;
		}
		$languages = Indexer::target_languages( null );
		if ( ! $languages ) {
			return null;
		}
		sort( $languages );
		$pass    = self::state()['pass'];
		$running = empty( $pass['walked'] ) || $pass['languages'] !== $languages
			|| $queue->live_push_rows( Indexer::FILL_PURPOSE ) > 0 || self::live_reads( $queue ) > 0;

		$ready    = array_fill_keys( $languages, 0 );
		$types    = Indexer::indexable_post_types();
		$settings = self::settings();
		if ( ! $types || ( $settings['noindex_blog_public'] && '0' === (string) get_option( 'blog_public', '1' ) ) ) {
			return [
				'pages'   => 0,
				'ready'   => $ready,
				'running' => false,
			];
		}

		$excluded   = self::coverage_exclusions( $types, $settings );
		$translated = array_fill_keys( $types, [] );
		foreach ( $rows as $row ) {
			if ( $row['translated'] && $row['object_id'] > 0 && ! isset( $excluded[ $row['object_id'] ] )
				&& isset( $translated[ $row['object_type'] ], $ready[ $row['language'] ] ) ) {
				$translated[ $row['object_type'] ][ $row['object_id'] ][ $row['language'] ] = true;
			}
		}
		foreach ( $translated as $type => $pages ) {
			if ( ! $pages ) {
				continue;
			}
			$published = get_posts(
				[
					'post_type'      => $type,
					'post_status'    => 'publish',
					'post__in'       => array_keys( $pages ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'none',
				]
			);
			foreach ( $published as $id ) {
				foreach ( array_keys( $pages[ $id ] ) as $language ) {
					++$ready[ $language ];
				}
			}
		}

		return [
			'pages'   => Serveability::published_pages() - count( $excluded ),
			'ready'   => $ready,
			'running' => $running,
		];
	}

	public static function walking(): bool {
		return self::on() && empty( self::state()['pass']['walked'] );
	}

	public static function step( IndexQueue $queue, Indexer $indexer ): int {
		global $wpdb;

		$queries = (int) $wpdb->num_queries;
		$started = microtime( true );
		if ( ! self::on() || ! IndexQueue::row_keys_complete() ) {
			return 0;
		}
		$languages = Indexer::target_languages( null );
		sort( $languages );
		if ( ! $languages ) {
			return 0;
		}

		$state   = self::state();
		$types   = Indexer::indexable_post_types();
		$pass    = $state['pass'];
		if ( null !== $pass && $pass['languages'] !== $languages ) {
			self::forget_reads();
			$queue->delete_rows( $queue->engine_extracts( Indexer::FILL_PURPOSE, IndexQueue::STATUS_PENDING, -1 )->posts );
		}
		if ( null === $pass || $pass['languages'] !== $languages || ( $pass['walked'] && self::changed_since( (int) $pass['started_at'], $types ) ) ) {
			$pass = [
				'id'         => (int) ( $pass['id'] ?? 0 ) + 1,
				'started_at' => EngineLock::now(),
				'languages'  => $languages,
				'cursor'     => null,
				'walked'     => false,
				'pages'      => 0,
			];
		}
		if ( $pass['walked'] || $queue->other_work_pending( Indexer::FILL_PURPOSE ) ) {
			$state['pass'] = $pass;
			self::save( $state );
			return 0;
		}

		$per_page = count( $languages );
		$frontier = $queue->live_push_rows( Indexer::FILL_PURPOSE ) + $per_page * self::live_reads( $queue );
		$queued   = 0;
		$complete = false;
		$stopped  = false;
		while ( ! $complete && ! $stopped && self::room( $queries, $started, self::SLICE_START_QUERIES + self::SLICE_WRITE_QUERIES ) ) {
			$pages    = self::next_pages( $types, $pass['cursor'] );
			$complete = count( $pages ) < self::WALK_PAGES;
			self::prime( array_column( $pages, 0 ) );
			$slice = [];
			foreach ( $pages as [ $post_id, $modified ] ) {
				if ( ! self::room( $queries, $started, self::PAGE_QUERIES + self::SLICE_WRITE_QUERIES ) ) {
					$stopped = true;
					break;
				}
				if ( self::eligible( $post_id, $state['settings'] ) ) {
					if ( $frontier + $per_page * ( count( $slice ) + 1 ) > self::FRONTIER_MAX ) {
						$stopped = true;
						break;
					}
					$slice[ $post_id ] = $modified;
				}
				$pass['cursor'] = [ $modified, $post_id ];
				++$pass['pages'];
			}
			$added     = self::queue_slice( $queue, $indexer, $slice, $languages );
			$frontier += $added;
			$queued   += $added;
		}
		if ( $complete && ! $stopped ) {
			$pass['walked'] = true;
		}
		$state['pass'] = $pass;
		self::save( $state );

		return $queued;
	}

	private static function room( int $queries, float $started, int $reserve ): bool {
		global $wpdb;

		return microtime( true ) - $started <= self::BUDGET_SECONDS
			&& (int) $wpdb->num_queries - $queries + $reserve + 1 <= self::MAX_QUERIES;
	}

	private static function prime( array $ids ): void {
		for ( $depth = 0; $ids && $depth < self::PARENT_DEPTH; ++$depth ) {
			_prime_post_caches( $ids, true, true );
			$ids = array_values( array_unique( array_filter( array_map( static fn ( $id ): int => (int) get_post_field( 'post_parent', (int) $id ), $ids ) ) ) );
		}
	}

	private static function dead_reads( IndexQueue $queue ): int {
		return (int) $queue->engine_extracts( Indexer::FILL_PURPOSE, IndexQueue::STATUS_DEAD, 1, count: true )->found_posts;
	}

	private static function live_reads( IndexQueue $queue ): int {
		return (int) $queue->engine_extracts( Indexer::FILL_PURPOSE, [ IndexQueue::STATUS_PENDING, IndexQueue::STATUS_CLAIMED ], 1, count: true )->found_posts;
	}

	private static function forget_reads(): void {
		$reads = array_map( 'intval', DemandReads::queue()->engine_extracts( Indexer::FILL_PURPOSE, [ IndexQueue::STATUS_PENDING, IndexQueue::STATUS_CLAIMED ], -1 )->posts );
		if ( ! $reads ) {
			return;
		}
		DemandReads::update(
			static function ( array &$ledger ) use ( $reads ): void {
				foreach ( $ledger['entries'] as $id => $entry ) {
					if ( in_array( (int) ( $entry['reread_id'] ?? 0 ), $reads, true ) ) {
						unset( $ledger['entries'][ $id ] );
					}
				}
			}
		);
	}

	private static function queue_slice( IndexQueue $queue, Indexer $indexer, array $slice, array $languages ): int {
		if ( ! $slice ) {
			return 0;
		}
		$types = [];
		$keys  = [];
		foreach ( array_keys( $slice ) as $post_id ) {
			$types[ $post_id ] = (string) get_post_type( $post_id );
			$keys[]            = IndexQueue::row_key( $types[ $post_id ], $post_id, IndexQueue::READ_LANGUAGE );
			foreach ( $languages as $language ) {
				$keys[] = IndexQueue::row_key( $types[ $post_id ], $post_id, (string) $language );
			}
		}
		$rows = $queue->rows_by_keys( $keys );

		$reads    = [];
		$rereads  = [];
		$fan_outs = [];
		foreach ( $slice as $post_id => $modified ) {
			$type = $types[ $post_id ];
			$read = $rows[ IndexQueue::row_key( $type, $post_id, IndexQueue::READ_LANGUAGE ) ] ?? null;
			if ( null === $read ) {
				$reads[] = [
					'object_type' => $type,
					'object_id'   => $post_id,
					'language'    => IndexQueue::READ_LANGUAGE,
					'url'         => (string) get_permalink( $post_id ),
					'page_title'  => PlainText::title( $post_id ),
					'stage'       => IndexQueue::STAGE_EXTRACT,
					'priority'          => Indexer::PRIORITY_FILL,
					'translate_on_read' => Indexer::FILL_PURPOSE,
				];
				continue;
			}
			$finished = IndexQueue::STAGE_READ === $read['stage'] && IndexQueue::STATUS_DONE === $read['status'];
			if ( IndexQueue::STATUS_DEAD === $read['status'] || ( $finished && $read['updated_at'] < (int) strtotime( $modified . ' UTC' ) ) ) {
				$rereads[] = $read['id'];
				continue;
			}
			if ( ! $finished ) {
				continue;
			}
			$missing = array_values( array_filter( $languages, static fn ( $language ): bool => ! isset( $rows[ IndexQueue::row_key( $type, $post_id, (string) $language ) ] ) ) );
			if ( $missing ) {
				$fan_outs[ $read['id'] ] = $missing;
			}
		}

		$pushes = [];
		if ( $fan_outs ) {
			_prime_post_caches( array_keys( $fan_outs ), false, true );
			$pages = [];
			foreach ( $fan_outs as $read_id => $missing ) {
				$pages[] = [ $queue->read_row_by_id( (int) $read_id ), $missing ];
			}
			foreach ( $indexer->push_rows_for( $pages, Indexer::FILL_PURPOSE ) as $row ) {
				$pushes[] = $row + [ 'stage' => IndexQueue::STAGE_PUSH ];
			}
		}
		$queue->insert_rows( $reads );
		$queue->reread_rows( $rereads, Indexer::FILL_PURPOSE );
		$queue->insert_rows( $pushes );

		return count( $languages ) * ( count( $reads ) + count( $rereads ) ) + count( $pushes );
	}

	private static function eligible( int $post_id, array $settings ): bool {
		if ( ! DemandReads::eligible( $post_id, false ) ) {
			return false;
		}
		if ( $settings['noindex_blog_public'] && '0' === (string) get_option( 'blog_public', '1' ) ) {
			return false;
		}
		if ( $settings['noindex_per_post'] ) {
			$robots = get_post_meta( $post_id, 'rank_math_robots', true );
			if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true )
				|| ( is_array( $robots ) && in_array( 'noindex', $robots, true ) ) ) {
				return false;
			}
		}

		return true;
	}

	private static function next_pages( array $types, ?array $cursor ): array {
		global $wpdb;

		if ( ! $types ) {
			return [];
		}
		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args = $types;
		$after = '';
		if ( null !== $cursor ) {
			$after = ' AND ( post_modified_gmt < %s OR ( post_modified_gmt = %s AND ID < %d ) )';
			array_push( $args, (string) $cursor[0], (string) $cursor[0], (int) $cursor[1] );
		}
		$args[] = self::WALK_PAGES;
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_type IN ( {$in} ) AND post_status = 'publish'{$after} ORDER BY post_modified_gmt DESC, ID DESC LIMIT %d", $args ), ARRAY_N );

		return array_map( static fn ( $row ): array => [ (int) $row[0], (string) $row[1] ], $rows );
	}

	private static function changed_since( int $since, array $types ): bool {
		global $wpdb;

		if ( ! $types ) {
			return false;
		}
		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( $types, [ gmdate( 'Y-m-d H:i:s', $since ) ] );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( {$in} ) AND post_status = 'publish' AND post_modified_gmt > %s LIMIT 1", $args ) );
	}

	private static function state(): array {
		$state = get_option( self::OPTION, [] );
		$state = is_array( $state ) ? $state : [];

		return [
			'settings' => is_array( $state['settings'] ?? null ) ? $state['settings'] : null,
			'pass'     => is_array( $state['pass'] ?? null ) ? $state['pass'] : null,
			'on_since' => (int) ( $state['on_since'] ?? 0 ),
		];
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
