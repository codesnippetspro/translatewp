<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

/**
 * The pages a search engine asked for that nothing has read yet, kept in a
 * small bounded ledger until the engine has had them read and translated.
 *
 * Every entry is in exactly one state: queued (waiting its turn), wanted
 * (handed to the service, answer pending), read (handed to the queue) or
 * dead (gave up, with a reason). Every non-terminal state has a bounded exit:
 * a wanted entry that is not answered within WANT_TIMEOUT_SECONDS is charged
 * like a failure, and a charged entry is dead after MAX_ATTEMPTS.
 */
class DemandReads {

	public const OPTION             = 'translatewp_demand_reads';
	public const DAILY_CAP          = 200;
	public const MAX_ENTRIES        = 1000;
	public const MAX_ATTEMPTS       = 4;
	public const WANT_TIMEOUT_SECONDS = 300;
	public const KEEP_READ_SECONDS  = 86400;
	public const KEEP_DEAD_SECONDS  = 604800;
	public const BACKOFF_SECONDS    = [ 300, 1800, 7200, 21600 ];

	public const QUEUED = 'queued';
	public const WANTED = 'wanted';
	public const READ   = 'read';
	public const DEAD   = 'dead';

	/**
	 * The queue tests replace.
	 *
	 * @var IndexQueue|null
	 */
	public static ?IndexQueue $queue = null;

	public static function queue(): IndexQueue {
		return self::$queue ?? new IndexQueue();
	}

	/** Demand reads follow the engine; the constant overrides both ways. */
	public static function enabled(): bool {
		if ( defined( 'TRANSLATEWP_DEMAND_READS' ) ) {
			return (bool) constant( 'TRANSLATEWP_DEMAND_READS' );
		}

		return EngineSwitch::runs();
	}

	public const LEDGER_LOCK = 'demand_ledger';

	/**
	 * A crawler was answered in the original for this page: remember it, once,
	 * when it is a page that may be read. The read, check and save run under
	 * the ledger lock; a request that cannot get the lock does not queue the page.
	 */
	public static function note( int $post_id ): bool {
		if ( ! self::enabled() || ! self::eligible( $post_id ) ) {
			return false;
		}

		$taken = false;
		self::update(
			static function ( array &$ledger ) use ( $post_id, &$taken ): void {
				if ( isset( $ledger['entries'][ $post_id ] ) ) {
					return;
				}

				// Finished entries are dropped only here, when something new arrives, so an engine with nothing to do never writes.
				$ledger = self::forget_finished( $ledger );
				if ( count( $ledger['entries'] ) >= self::MAX_ENTRIES ) {
					return;
				}

				$today = gmdate( 'Y-m-d', EngineLock::now() );
				if ( $ledger['day'] !== $today ) {
					$ledger['day']   = $today;
					$ledger['taken'] = 0;
				}
				if ( $ledger['taken'] >= self::DAILY_CAP ) {
					return;
				}

				++$ledger['taken'];
				$ledger['entries'][ $post_id ] = self::queued_entry( $post_id );
				$taken = true;
			}
		);

		return $taken;
	}

	private static function queued_entry( int $post_id ): array {
		return [
			'url'        => $post_id > 0 ? (string) Indexer::object_url( $post_id, (string) get_post_type( $post_id ) ) : '',
			'state'      => self::QUEUED,
			'attempts'   => 0,
			'not_before' => 0,
			'wanted_at'  => 0,
			'added'      => EngineLock::now(),
			'reason'     => '',
		];
	}

	/** Returns null if the ledger lock stayed busy. Re-reads do not spend crawler slots. */
	public static function admit_rereads( array $ledger, int $limit ): ?bool {
		$active = static fn ( array $entry ): bool => in_array( $entry['state'], [ self::QUEUED, self::WANTED ], true );
		$open   = self::open_entries( $ledger );
		$limit  = min( $limit, self::MAX_ENTRIES - count( $open ) );
		if ( $limit < 1 ) {
			return false;
		}

		$queue = self::queue();
		$ids   = $queue->engine_extracts( [ IndexQueue::OPERATOR_READ, Indexer::BACKGROUND_PURPOSE ], IndexQueue::STATUS_PENDING, $limit, array_keys( $open ) )->posts;
		if ( count( $ids ) < $limit && FillCursor::on() ) {
			$ids = array_merge( $ids, $queue->engine_extracts( Indexer::FILL_PURPOSE, IndexQueue::STATUS_PENDING, $limit - count( $ids ), array_keys( $open ) )->posts );
		}
		if ( ! $ids ) {
			return false;
		}

		$updated = self::update(
			static function ( array &$fresh ) use ( $active, $ids, $queue ): void {
				$finished = array_keys( array_filter( $fresh['entries'], static fn ( array $entry ): bool => ! $active( $entry ) ) );
				foreach ( $ids as $read_id ) {
					$post_id = $queue->row_identity( (int) $read_id )['object_id'];
					if ( isset( $fresh['entries'][ $post_id ] ) && $active( $fresh['entries'][ $post_id ] ) ) {
						continue;
					}
					if ( ! isset( $fresh['entries'][ $post_id ] ) && count( $fresh['entries'] ) >= self::MAX_ENTRIES ) {
						do {
							$evict = array_shift( $finished );
						} while ( null !== $evict && ( ! isset( $fresh['entries'][ $evict ] ) || $active( $fresh['entries'][ $evict ] ) ) );
						if ( null === $evict ) {
							break;
						}
						unset( $fresh['entries'][ $evict ] );
					}
					$fresh['entries'][ $post_id ] = self::queued_entry( $post_id ) + [ 'reread_id' => $read_id ];
				}
			}
		);

		return $updated ? true : null;
	}

	public static function extract_url( int $id ): string {
		if ( 0 === $id || Indexer::NOT_FOUND_OBJECT_ID === $id ) {
			return (string) Indexer::object_url( $id, 0 === $id ? 'home' : Indexer::NOT_FOUND_OBJECT_TYPE );
		}

		return self::eligible( $id, false ) ? (string) Indexer::object_url( $id, (string) get_post_type( $id ) ) : '';
	}

	public static function open_entries( array $ledger ): array {
		return array_filter( $ledger['entries'], static fn ( array $entry ): bool => in_array( $entry['state'], [ self::QUEUED, self::WANTED ], true ) );
	}

	/** Reads the ledger fresh under the lock, lets the callback change it, and saves it when it changed. False when the lock stayed busy or the changed ledger could not be saved. */
	public static function update( callable $change ): bool {
		$saved  = true;
		$locked = EngineLock::run(
			self::LEDGER_LOCK,
			static function () use ( $change, &$saved ): void {
				$ledger = self::ledger( true );
				$before = wp_json_encode( $ledger );
				$change( $ledger );
				if ( wp_json_encode( $ledger ) !== $before ) {
					$saved = self::save( $ledger );
				}
			},
			10,
			250
		);

		return $locked && $saved;
	}

	/** Entries that ended their time in the ledger: read ones after a day (the read row remembers them), dead ones after a week. */
	private static function forget_finished( array $ledger ): array {
		$now = EngineLock::now();
		foreach ( $ledger['entries'] as $id => $entry ) {
			$keep = self::READ === $entry['state'] ? self::KEEP_READ_SECONDS : self::KEEP_DEAD_SECONDS;
			if ( in_array( $entry['state'], [ self::READ, self::DEAD ], true ) && $entry['added'] + $keep <= $now ) {
				unset( $ledger['entries'][ $id ] );
			}
		}

		return $ledger;
	}

	/** A published, public, readable page nothing has read yet. */
	public static function eligible( int $post_id, bool $unread_only = true ): bool {
		if ( $post_id <= 0 || 'publish' !== get_post_status( $post_id ) || PageExclusion::is_excluded( $post_id ) ) {
			return false;
		}

		// Protected pages are skipped.
		if ( '' !== (string) get_post_field( 'post_password', $post_id ) ) {
			return false;
		}

		$type = (string) get_post_type( $post_id );
		if ( ! in_array( $type, ( new Indexer( '', '', null, null, false ) )->indexable_post_types(), true ) ) {
			return false;
		}

		$url = Indexer::object_url( $post_id, $type );
		if ( ! is_string( $url ) || '' === $url || ! TranslationUrl::is_indexable_url( $url ) || ! self::same_origin( $url ) ) {
			return false;
		}

		return ! $unread_only || ! self::queue()->has_read_row( $type, $post_id );
	}

	/** Whether the URL is on the home's own origin. */
	private static function same_origin( string $url ): bool {
		$page = wp_parse_url( $url );
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $page ) || ! is_array( $home ) ) {
			return false;
		}
		$origin = static fn( array $parts ): string => strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://' . strtolower( (string) ( $parts['host'] ?? '' ) ) . ':' . ( $parts['port'] ?? ( 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80 ) );

		return $origin( $page ) === $origin( $home );
	}

	/**
	 * The stored ledger, read defensively: unknown states become queued, broken entries are dropped.
	 *
	 * @param bool $fresh Read it again from the database instead of this request's copy; what a change under the lock must start from.
	 * @return array{entries: array<int, array>, day: string, taken: int}
	 */
	public static function ledger( bool $fresh = false ): array {
		if ( $fresh ) {
			// A request keeps the option it read in its own memory, and another request cannot clear that: read it again, past the cache.
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		$entries = [];
		foreach ( (array) ( $stored['entries'] ?? [] ) as $id => $entry ) {
			if ( ! is_array( $entry ) || ( (int) $id <= 0 && ( empty( $entry['reread_id'] ) || (int) $id < Indexer::NOT_FOUND_OBJECT_ID ) ) ) {
				continue;
			}
			$state = (string) ( $entry['state'] ?? '' );
			$entries[ (int) $id ] = [
				'url'        => (string) ( $entry['url'] ?? '' ),
				'state'      => in_array( $state, [ self::QUEUED, self::WANTED, self::READ, self::DEAD ], true ) ? $state : self::QUEUED,
				'attempts'   => max( 0, (int) ( $entry['attempts'] ?? 0 ) ),
				'not_before' => max( 0, (int) ( $entry['not_before'] ?? 0 ) ),
				'wanted_at'  => max( 0, (int) ( $entry['wanted_at'] ?? 0 ) ),
				'added'      => (int) ( $entry['added'] ?? 0 ) > 0 ? (int) $entry['added'] : EngineLock::now(),
				'reason'     => (string) ( $entry['reason'] ?? '' ),
			];
			if ( ! empty( $entry['reread_id'] ) ) {
				$entries[ (int) $id ]['reread_id'] = (int) $entry['reread_id'];
			}
		}

		return [
			'entries' => $entries,
			'day'     => (string) ( $stored['day'] ?? '' ),
			'taken'   => max( 0, (int) ( $stored['taken'] ?? 0 ) ),
		];
	}

	/** False when the ledger could not be written: what a step did with it is then not done. */
	public static function save( array $ledger ): bool {
		return (bool) update_option( self::OPTION, $ledger, false );
	}

	/** An entry charged for a failed or unanswered attempt: back-off, or dead at the cap. */
	public static function charge( array $entry, string $reason ): array {
		$entry['attempts']++;
		$entry['wanted_at'] = 0;
		$entry['reason']    = $reason;
		if ( $entry['attempts'] >= self::MAX_ATTEMPTS ) {
			$entry['state']      = self::DEAD;
			$entry['not_before'] = 0;

			return $entry;
		}

		$entry['state']      = self::QUEUED;
		$entry['not_before'] = EngineLock::now() + self::BACKOFF_SECONDS[ min( $entry['attempts'] - 1, count( self::BACKOFF_SECONDS ) - 1 ) ];

		return $entry;
	}

	/** Counts for the step answer and the Indexing tab. */
	public static function counts( ?array $ledger = null ): array {
		$ledger = $ledger ?? self::ledger();
		$counts = [
			self::QUEUED => 0,
			self::WANTED => 0,
			self::READ => 0,
			self::DEAD => 0,
		];
		foreach ( $ledger['entries'] as $entry ) {
			$counts[ $entry['state'] ]++;
		}

		return $counts;
	}
}
