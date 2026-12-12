<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

class FillCursor {

	public const OPTION         = 'translatewp_fill';
	public const FRONTIER_MAX   = 200;
	public const WALK_PAGES     = 20;
	public const BUDGET_SECONDS = 2.0;
	public const MAX_QUERIES    = 50;

	public static function observe( $fill ): void {
		$state = self::state();
		if ( false === $fill ) {
			if ( null !== $state['settings'] ) {
				$state['settings'] = null;
				self::save( $state );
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
			$state['settings'] = $settings;
			self::save( $state );
		}
	}

	public static function settings(): ?array {
		return self::state()['settings'];
	}

	public static function on(): bool {
		if ( null === self::settings() ) {
			return false;
		}
		foreach ( Indexer::target_languages( null ) as $language ) {
			if ( QuotaHandoff::providers_for( (string) $language ) ) {
				return false;
			}
		}

		return true;
	}

	public static function walking(): bool {
		return self::on() && empty( self::state()['pass']['walked'] );
	}

	public static function step( IndexQueue $queue, Indexer $indexer ): int {
		global $wpdb;

		if ( ! self::on() ) {
			return 0;
		}
		$languages = Indexer::target_languages( null );
		sort( $languages );
		if ( ! $languages ) {
			return 0;
		}

		$queries = (int) $wpdb->num_queries;
		$started = microtime( true );
		$state   = self::state();
		$types   = Indexer::indexable_post_types();
		$pass    = $state['pass'];
		if ( null === $pass || $pass['languages'] !== $languages || ( $pass['walked'] && self::changed_since( (int) $pass['started_at'], $types ) ) ) {
			$pass = [
				'id'         => (int) ( $pass['id'] ?? 0 ) + 1,
				'started_at' => EngineLock::now(),
				'languages'  => $languages,
				'cursor'     => null,
				'walked'     => false,
				'walked_at'  => 0,
				'pages'      => 0,
			];
		}
		if ( $pass['walked'] || $queue->other_work_pending( Indexer::FILL_PURPOSE ) ) {
			$state['pass'] = $pass;
			self::save( $state );
			return 0;
		}

		$per_page = count( $languages );
		$frontier = $queue->live_purpose_rows( Indexer::FILL_PURPOSE, IndexQueue::STAGE_PUSH )
			+ $per_page * $queue->live_purpose_rows( Indexer::FILL_PURPOSE, IndexQueue::STAGE_EXTRACT );
		$pages    = self::next_pages( $types, $pass['cursor'] );
		$complete = count( $pages ) < self::WALK_PAGES;
		$queued   = 0;
		foreach ( $pages as [ $post_id, $modified ] ) {
			if ( $frontier + $per_page > self::FRONTIER_MAX || microtime( true ) - $started > self::BUDGET_SECONDS
				|| (int) $wpdb->num_queries - $queries >= self::MAX_QUERIES ) {
				$complete = false;
				break;
			}
			$added     = self::eligible( $post_id, $state['settings'] ) ? self::queue_page( $queue, $indexer, $post_id, $modified, $per_page ) : 0;
			$frontier += $added;
			$queued   += $added;
			$pass['cursor'] = [ $modified, $post_id ];
			++$pass['pages'];
		}
		if ( $complete ) {
			$pass['walked']    = true;
			$pass['walked_at'] = EngineLock::now();
		}
		$state['pass'] = $pass;
		self::save( $state );

		return $queued;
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

	private static function queue_page( IndexQueue $queue, Indexer $indexer, int $post_id, string $modified, int $per_page ): int {
		$type  = (string) get_post_type( $post_id );
		$state = $queue->read_state( $type, $post_id );
		if ( 'pending' === $state || 'claimed' === $state ) {
			return 0;
		}

		$url   = (string) get_permalink( $post_id );
		$title = PlainText::title( $post_id );
		if ( 'none' === $state ) {
			$queue->enqueue_read(
				[
					[
						'object_type' => $type,
						'object_id'   => $post_id,
						'url'         => $url,
						'page_title'  => $title,
						'priority'    => Indexer::PRIORITY_FILL,
					],
				]
			);
		}
		if ( $queue->reread_for_rewarm( $type, $post_id, $url, $title, (int) strtotime( $modified . ' UTC' ), Indexer::FILL_PURPOSE ) ) {
			return $per_page;
		}

		$missing = 0;
		foreach ( Indexer::target_languages( null ) as $language ) {
			$missing += $queue->has_live_row( $type, $post_id, (string) $language ) ? 0 : 1;
		}
		if ( $missing > 0 ) {
			$indexer->fan_out_page( $type, $post_id, Indexer::FILL_PURPOSE );
		}

		return $missing;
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
		];
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
