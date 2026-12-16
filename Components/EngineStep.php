<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;
use TranslateWP\Functionality\KeepWarm;
use TranslateWP\Functionality\ReadinessReconcile;

/**
 * One bounded step of the background engine for the pages search engines
 * asked for.
 */
class EngineStep {

	public const MAX_WANT        = 3;
	public const LOCK            = 'engine_step';
	public const LOCK_SECONDS    = 120;
	public const BUDGET_SECONDS  = 8;
	public const STALL_OPTION    = 'translatewp_engine_stall_count';
	public const STALL_THRESHOLD = 3;
	public const QUEUE_TTL_SECONDS = 259200;
	public const MIN_DEFER_SECONDS = 60;
	public const MAX_DEFER_SECONDS = 3600;

	/**
	 * Runs one step and answers the contract's shape.
	 *
	 * @param array         $body      The signed request body: `pages` (the service's answers) and `pause`.
	 * @param callable|null $handoff   Takes (int $post_id, array $entry, array $items): ?bool; null while another extractor holds the claim.
	 * @param callable|null $pusher    Takes nothing; returns [ rows changed, rows still pending ] for the push work already in the queue.
	 */
	public static function run( array $body = [], ?callable $handoff = null, ?callable $pusher = null ): array {
		$zero = [
			'read'    => 0,
			'push'    => 0,
			'refill'  => 0,
			'visitor' => 0,
		];
		if ( EngineSwitch::off() ) {
			return self::answer( 'paused', $zero );
		}
		// Demand reads switched off: no work, and the answer names why.
		if ( ! DemandReads::enabled() ) {
			return self::answer( 'paused', $zero ) + [
				'error' => [
					'code'    => 'demand_reads_off',
					'message' => 'Demand reads are switched off on this site.',
				],
			];
		}
		$token = EngineLock::acquire( self::LOCK, self::LOCK_SECONDS );
		if ( null === $token ) {
			return self::answer( 'busy', self::pending( DemandReads::ledger(), 0 ) );
		}

		try {
			return self::locked( $body, $handoff ?? [ self::class, 'default_handoff' ], $pusher ?? [ self::class, 'default_pusher' ], $token );
		} finally {
			EngineLock::release( self::LOCK, $token );
		}
	}

	private static function locked( array $body, callable $handoff, callable $pusher, string $token ): array {
		$now     = EngineLock::now();
		$ledger  = DemandReads::ledger( true );
		$touched = [];
		$phase  = 'idle';
		$rows   = 0;
		$want   = [];

		$queue = DemandReads::queue();
		$queue->reclaim_stale( [ ...Indexer::ENGINE_READ_PURPOSES, IndexQueue::OPERATOR_READ ] );
		$rewarm_due = DebouncedTask::run_due( KeepWarm::REWARM_DEBOUNCE_HOOK, $now );
		$queue->adopt_asked_rereads( Indexer::BACKGROUND_PURPOSE, $now - IndexQueue::STALE_CLAIM_SECONDS, self::MAX_WANT );
		$due_before     = self::due( $ledger, $now );
		$lexicon_before = LexiconRefresh::due( $now );
		$walking_before = null !== $lexicon_before && $lexicon_before <= $now;

		// 1. The service's answers for what it was asked to read.
		$pages = is_array( $body['pages'] ?? null ) ? array_slice( $body['pages'], 0, self::MAX_WANT ) : [];
		if ( $pages ) {
			$phase = 'read';
			$handed = 0;
			foreach ( $pages as $page ) {
				$id = self::wanted_id( $ledger, is_array( $page ) ? (string) ( $page['url'] ?? '' ) : '' );
				if ( null === $id ) {
					continue;
				}
				$rows++;
				$touched[ $id ]           = true;
				$ledger['entries'][ $id ] = self::accept( $id, $ledger['entries'][ $id ], $page, $handoff, $handed );
			}
		}

		// 2. Entries that waited too long to ever be read, and wanted entries the service never answered.
		if ( 0 === $rows ) {
			foreach ( $ledger['entries'] as $id => $entry ) {
				if ( self::expired( $entry, $now ) ) {
					$phase = 'expired';
					$rows++;
					$touched[ $id ] = true;
					$ledger['entries'][ $id ]['state']      = DemandReads::DEAD;
					$ledger['entries'][ $id ]['wanted_at']  = 0;
					$ledger['entries'][ $id ]['not_before'] = 0;
					$ledger['entries'][ $id ]['reason']     = 'expired';
				}
			}
		}
		if ( 0 === $rows ) {
			foreach ( $ledger['entries'] as $id => $entry ) {
				if ( DemandReads::WANTED === $entry['state'] && $entry['wanted_at'] + DemandReads::WANT_TIMEOUT_SECONDS <= $now ) {
					$phase = 'unanswered';
					$rows++;
					$touched[ $id ]           = true;
					$ledger['entries'][ $id ] = DemandReads::charge( $entry, 'no_answer' );
				}
			}
		}

		// 3. Queued entries that are due, oldest due first, handed to the service.
		if ( 0 === $rows ) {
			$is_due = static fn ( array $entry ): bool => DemandReads::QUEUED === $entry['state'] && $entry['not_before'] <= $now;
			$queued = array_filter( $ledger['entries'], $is_due );
			if ( count( $queued ) < self::MAX_WANT ) {
				$admitted = DemandReads::admit_rereads( $ledger, self::MAX_WANT - count( $queued ) );
				if ( null === $admitted ) {
					return self::answer( 'busy', self::pending( $ledger, 0 ) );
				}
				if ( $admitted ) {
					$ledger = DemandReads::ledger( true );
					$queued = array_filter( $ledger['entries'], $is_due );
				}
			}
			uasort( $queued, static fn ( array $a, array $b ): int => [ $a['not_before'], $a['added'] ] <=> [ $b['not_before'], $b['added'] ] );
			foreach ( array_slice( array_keys( $queued ), 0, self::MAX_WANT, true ) as $id ) {
				$phase = 'want';
				$rows++;
				$touched[ $id ] = true;
				if ( ! empty( $queued[ $id ]['reread_id'] ) ) {
					$url = DemandReads::extract_url( $id );
					if ( '' === $url ) {
						$ledger['entries'][ $id ]['state']  = DemandReads::DEAD;
						$ledger['entries'][ $id ]['reason'] = 'no_longer_eligible';
						continue;
					}
					$ledger['entries'][ $id ]['url'] = $url;
				}
				$ledger['entries'][ $id ]['state']     = DemandReads::WANTED;
				$ledger['entries'][ $id ]['wanted_at'] = $now;
				$want[]                              = [ 'url' => $ledger['entries'][ $id ]['url'] ];
			}
		}

		// 4. The push work already in the queue. A dead row whose automatic try has come due is put back first, so it is
		// this step's work and not a later timer's.
		$dead_retry = $queue->next_dead_retry( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS );
		if ( null !== $dead_retry && $dead_retry <= $now ) {
			$queue->retry_dead_automatically( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS, $now, Indexer::automatic_purpose() );
			$dead_retry = $queue->next_dead_retry( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS );
		}
		$push_pending = 0;
		if ( 0 === $rows ) {
			[ $changed, $push_pending ] = call_user_func( $pusher, false, (float) self::BUDGET_SECONDS );
			if ( $changed > 0 ) {
				$phase = 'push';
				$rows  = (int) $changed;
				// A row can have died in this push: what is due next is read again.
				$dead_retry = $queue->next_dead_retry( ReadinessReconcile::MAX_DEAD_ATTEMPTS, ReadinessReconcile::DEAD_BACKOFF_SECONDS );
			}
		} else {
			$push_pending = (int) ( call_user_func( $pusher, true )[1] ?? 0 );
		}

		if ( 0 === $rows && $walking_before ) {
			$rows += (int) LexiconRefreshPlanner::step()[0];
			$phase = $rows > 0 ? 'refill' : $phase;
		}
		if ( 0 === $rows && FillCursor::on() ) {
			$rows += FillCursor::step( $queue, self::indexer() );
			$phase = $rows > 0 ? 'fill' : $phase;
		}

		// The changes this step made are merged into the ledger as it is now, so a page that arrived meanwhile is kept.
		if ( $touched ) {
			if ( ! EngineLock::owns( self::LOCK, $token ) ) {
				return self::answer( 'busy', self::pending( DemandReads::ledger(), $push_pending ) );
			}
			foreach ( array_keys( $touched ) as $id ) {
				$entry = $ledger['entries'][ $id ];
				if ( ! empty( $entry['reread_id'] ) && DemandReads::DEAD === $entry['state'] ) {
					foreach ( self::extract_ids( $id, IndexQueue::STATUS_PENDING ) as $extract_id ) {
						$queue->fail_engine_extract( $extract_id, $entry );
					}
				}
			}
			if ( ! self::commit( $ledger, array_keys( $touched ) ) ) {
				return self::answer( 'busy', self::pending( DemandReads::ledger(), $push_pending ) );
			}
		}
		$ledger = DemandReads::ledger( true );

		$active   = DemandReads::open_entries( $ledger );
		$exclude  = array_keys( $active );
		$reading  = Indexer::engine_read_purposes();
		$extracts = $queue->engine_extracts( $reading, IndexQueue::STATUS_PENDING, 1, $exclude );
		$claims   = $queue->engine_extracts( $reading, IndexQueue::STATUS_CLAIMED, 1, $exclude );
		$lexicon  = LexiconRefresh::due( $now );
		$walking  = null !== $lexicon && $lexicon <= $now;
		$filling  = FillCursor::walking();
		$pending  = self::pending( $ledger, $push_pending, ( $walking ? 1 : 0 ) + ( $filling ? 1 : 0 ) );
		$untracked = $queue->engine_extracts( $reading, [ IndexQueue::STATUS_PENDING, IndexQueue::STATUS_CLAIMED ], 1, count: true, represented: array_column( $active, 'reread_id' ) );
		$pending['read'] += (int) $untracked->found_posts;
		$extract_due = $extracts->posts && count( $active ) < DemandReads::MAX_ENTRIES;
		$due      = self::due( $ledger, $now ) > 0 || $extract_due;
		$open     = DemandReads::counts( $ledger );
		// Push work that waits for a time (a hold, a failed push backing off, a dead row with an automatic try left) is not
		// finished work: the answer names the time it is due, so the site is asked again then.
		$waits    = array_filter( [ $queue->next_push_due(), $dead_retry, $rewarm_due, null !== $lexicon && $lexicon > $now ? $lexicon : null ], 'is_int' );
		$response = self::answer( ( $due || $push_pending > 0 || $walking || $filling || $open[ DemandReads::WANTED ] > 0 || $waits ) ? 'more' : 'done', $pending );
		if ( $want ) {
			$response['want'] = $want;
		}
		$listing = Serveability::active() ? Serveability::counts() : null;
		if ( null !== $listing ) {
			$response['listing'] = array_map( static fn ( array $counts ): array => array_map( 'intval', $counts ), $listing['languages'] );
		}

		$next = self::next_due( $ledger, $now );
		if ( $claims->posts ) {
			$claim_due = max( $now + 1, $queue->claim_due( (int) $claims->posts[0] ) );
			$next      = min( $next ?? $claim_due, $claim_due );
		} elseif ( null === $next && $untracked->found_posts > 0 ) {
			$next = $now + self::MIN_DEFER_SECONDS;
		}
		if ( $waits ) {
			$wait_due = max( $now + 1, min( $waits ) );
			$next     = min( $next ?? $wait_due, $wait_due );
		}
		if ( null !== $next && ! $due && 0 === $push_pending && ! $walking && ! $filling ) {
			$response['nextDue'] = $next;
		}

		return self::watch( $response, $due_before > 0 || $extract_due || $push_pending > 0 || $walking_before, $rows, $phase, $ledger, $now );
	}

	/** Writes this step's changed entries into the freshly read ledger; false when the ledger could not be locked. */
	private static function commit( array $ledger, array $ids ): bool {
		return DemandReads::update(
			static function ( array &$fresh ) use ( $ledger, $ids ): void {
				foreach ( $ids as $id ) {
					if ( isset( $fresh['entries'][ $id ], $ledger['entries'][ $id ] ) ) {
						$fresh['entries'][ $id ] = $ledger['entries'][ $id ];
					}
				}
			}
		);
	}

	/** An answer for one wanted entry: handed to the queue, or charged. */
	private static function accept( int $id, array $entry, $page, callable $handoff, int &$handed ): array {
		if ( is_array( $page ) && 'deferred' === (string) ( $page['error'] ?? '' ) ) {
			// Waits as asked; no attempt is charged.
			$entry['state']      = DemandReads::QUEUED;
			$entry['wanted_at']  = 0;
			$entry['not_before'] = EngineLock::now() + max( self::MIN_DEFER_SECONDS, min( self::MAX_DEFER_SECONDS, (int) ( $page['retry_after'] ?? 0 ) ) );
			$entry['reason']     = 'deferred';

			return $entry;
		}

		$html = is_array( $page ) && is_string( $page['html'] ?? null ) ? $page['html'] : '';
		if ( ! is_array( $page ) || '' === $html || '' !== (string) ( $page['error'] ?? '' ) ) {
			$reason = is_array( $page ) && '' !== (string) ( $page['error'] ?? '' ) ? sanitize_key( (string) $page['error'] ) : 'empty';

			return DemandReads::charge( $entry, $reason );
		}

		try {
			$items = RenderedPageExtraction::extract( $html );
		} catch ( \Throwable $error ) {
			$reason = sanitize_key( $error->getMessage() );

			return DemandReads::charge( $entry, '' === $reason ? 'extract_failed' : $reason );
		}

		if ( empty( $entry['reread_id'] ) && self::already_read( $id ) ) {
			$entry['state']     = DemandReads::READ;
			$entry['wanted_at'] = 0;
			$entry['reason']    = 'already_read';

			return $entry;
		}
		if ( '' === DemandReads::extract_url( $id ) ) {
			$entry['state']     = DemandReads::DEAD;
			$entry['wanted_at'] = 0;
			$entry['reason']    = 'no_longer_eligible';

			return $entry;
		}

		$result = $items ? call_user_func( $handoff, $id, $entry, $items ) : false;
		if ( null === $result ) {
			$entry['state']     = DemandReads::QUEUED;
			$entry['wanted_at'] = 0;
			$entry['reason']    = 'claimed';
			$entry['not_before'] = EngineLock::now() + self::MIN_DEFER_SECONDS;

			return $entry;
		}
		if ( ! $result ) {
			return DemandReads::charge( $entry, $items ? 'handoff_refused' : 'no_text' );
		}

		$handed++;
		Serveability::record_profile( $id, $html );
		$entry['state']      = DemandReads::READ;
		$entry['wanted_at']  = 0;
		$entry['not_before'] = 0;
		$entry['reason']     = '';

		return $entry;
	}

	/** Read and translated onward: the extraction is stored and every target language has its push row. */
	private static function already_read( int $id ): bool {
		$type = (string) get_post_type( $id );

		return 'read' === DemandReads::queue()->read_state( $type, $id ) && ! self::indexer()->fan_out_missing( $type, $id );
	}

	private static function indexer(): Indexer {
		return new Indexer( '', '', DemandReads::queue(), null, false );
	}

	private static function wanted_id( array $ledger, string $url ): ?int {
		$url = TranslationUrl::match_key( $url );
		foreach ( $ledger['entries'] as $id => $entry ) {
			if ( DemandReads::WANTED === $entry['state'] && TranslationUrl::match_key( $entry['url'] ) === $url ) {
				return (int) $id;
			}
		}

		return null;
	}


	private static function expired( array $entry, int $now ): bool {
		return in_array( $entry['state'], [ DemandReads::QUEUED, DemandReads::WANTED ], true ) && $entry['added'] + self::QUEUE_TTL_SECONDS <= $now;
	}

	private static function due( array $ledger, int $now ): int {
		$due = 0;
		foreach ( $ledger['entries'] as $entry ) {
			if ( self::expired( $entry, $now ) ) {
				++$due;
				continue;
			}
			if ( DemandReads::QUEUED === $entry['state'] && $entry['not_before'] <= $now ) {
				$due++;
			}
			if ( DemandReads::WANTED === $entry['state'] && $entry['wanted_at'] + DemandReads::WANT_TIMEOUT_SECONDS <= $now ) {
				$due++;
			}
		}

		return $due;
	}

	private static function next_due( array $ledger, int $now ): ?int {
		$next = null;
		foreach ( $ledger['entries'] as $entry ) {
			$at = null;
			if ( DemandReads::QUEUED === $entry['state'] && $entry['not_before'] > $now ) {
				$at = $entry['not_before'];
			} elseif ( DemandReads::WANTED === $entry['state'] && $entry['wanted_at'] + DemandReads::WANT_TIMEOUT_SECONDS > $now ) {
				$at = $entry['wanted_at'] + DemandReads::WANT_TIMEOUT_SECONDS;
			}
			if ( null !== $at ) {
				$next = null === $next ? $at : min( $next, $at );
			}
		}

		return $next;
	}

	private static function pending( array $ledger, int $push, int $refill = 0 ): array {
		$counts = DemandReads::counts( $ledger );

		return [
			'read'    => $counts[ DemandReads::QUEUED ] + $counts[ DemandReads::WANTED ],
			'push'    => $push,
			'refill'  => $refill,
			'visitor' => 0,
		];
	}

	private static function answer( string $state, array $pending ): array {
		return [
			'state'   => $state,
			'pending' => $pending,
			'v'       => 1,
		];
	}

	/**
	 * Reports a stall after STALL_THRESHOLD idle steps while work is due.
	 */
	private static function watch( array $response, bool $work_was_due, int $rows, string $phase, array $ledger, int $now ): array {
		$count = (int) get_option( self::STALL_OPTION, 0 );
		if ( ! $work_was_due || $rows > 0 ) {
			if ( 0 !== $count ) {
				delete_option( self::STALL_OPTION );
			}

			return self::trace( $response, $phase, $rows );
		}

		update_option( self::STALL_OPTION, ++$count, false );
		if ( $count >= self::STALL_THRESHOLD ) {
			$response['stalled'] = [
				'phase' => $phase,
				'rows'  => array_slice( array_keys( array_filter( $ledger['entries'], static fn ( array $entry ): bool => in_array( $entry['state'], [ DemandReads::QUEUED, DemandReads::WANTED ], true ) ) ), 0, 10 ),
			];
		}

		return self::trace( $response, $phase, $rows );
	}

	private static function trace( array $response, string $phase, int $rows ): array {
		if ( defined( 'TRANSLATEWP_ENGINE_TRACE' ) ) {
			$response['trace'] = [
				'phase' => $phase,
				'rows' => $rows,
			];
		}

		return $response;
	}

	/**
	 * The real hand-off, resumable from wherever the queue was left: a missing
	 * row is created, a pending one claimed and given the items, one whose
	 * extraction is stored only needs its fan-out. True when the page is read
	 * and has a push row for every target language.
	 */
	public static function default_handoff( int $post_id, array $entry, array $items ): ?bool {
		if ( ! empty( $entry['reread_id'] ) ) {
			return self::submit_engine_extracts( $post_id, $items );
		}

		$type  = (string) get_post_type( $post_id );
		$queue = DemandReads::queue();
		$state = $queue->read_state( $type, $post_id );
		if ( 'claimed' === $state ) {
			// A claim left by a step that died before it stored the extraction goes back to pending once it is stale.
			$queue->reclaim_stale();
			$state = $queue->read_state( $type, $post_id );
		}
		if ( 'none' === $state || 'dead' === $state ) {
			$queue->enqueue_read(
				[
					[
						'object_type' => $type,
						'object_id'   => $post_id,
						'url'         => $entry['url'],
						'page_title'  => PlainText::title( $post_id ),
						'language'    => IndexQueue::READ_LANGUAGE,
						'priority'    => Indexer::PRIORITY_DEFAULT,
					],
				]
			);
			$state = $queue->read_state( $type, $post_id );
		}

		if ( 'pending' === $state ) {
			$id = $queue->read_row_id( $type, $post_id );
			if ( null !== $id && $queue->claim_rows( [ $id ], IndexQueue::STAGE_EXTRACT ) && ! $queue->append_extraction( $id, $items, true ) ) {
				return false;
			}
			$state = $queue->read_state( $type, $post_id );
		}

		if ( 'claimed' === $state ) {
			return null;
		}

		return 'read' === $state && self::indexer()->fan_out_page( $type, $post_id, Indexer::BACKGROUND_PURPOSE );
	}

	private static function extract_ids( int $object_id, string $status ): array {
		return array_map( 'intval', DemandReads::queue()->engine_extracts( [ ...Indexer::ENGINE_READ_PURPOSES, IndexQueue::OPERATOR_READ ], $status, -1, [], $object_id )->posts );
	}

	private static function submit_engine_extracts( int $object_id, array $items ): ?bool {
		$queue   = DemandReads::queue();
		$indexer = self::indexer();
		foreach ( self::extract_ids( $object_id, IndexQueue::STATUS_PENDING ) as $id ) {
			if ( ! $queue->claim_rows( [ $id ], IndexQueue::STAGE_EXTRACT ) ) {
				continue;
			}
			if ( ! $queue->append_extraction( $id, $items, true ) ) {
				return false;
			}
			$indexer->translate_reread_page( $id );
		}

		// Another extractor can have finished the row between selection and claim.
		return self::extract_ids( $object_id, IndexQueue::STATUS_CLAIMED ) ? null : true;
	}

	/** The push work already in the queue: driven by the existing drain under the engine's budget and its background purpose; reported only when counting. */
	public static function default_pusher( bool $count_only = false, ?float $budget = null ): array {
		$counts  = DemandReads::queue()->counts();
		$pending = 0;
		foreach ( $counts as $language => $row ) {
			if ( is_array( $row ) && IndexQueue::is_target_row_language( (string) $language ) ) {
				$pending += (int) ( $row['pending_push'] ?? 0 );
			}
		}
		if ( $count_only || 0 === $pending ) {
			return [ 0, $pending ];
		}

		$result = self::indexer()->drain_tick( $budget ?? (float) self::BUDGET_SECONDS );

		return [ (int) ( $result['processed'] ?? 0 ) + (int) ( $result['failed'] ?? 0 ) + (int) ( $result['deferred'] ?? 0 ), $pending ];
	}
}
