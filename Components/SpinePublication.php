<?php

namespace TranslateWP\Components;

/**
 * The first translation of a spine page is not counted against the
 * allowance. The service settles that only when this site reports that it
 * holds the translation of the page as it was read: a receipt is kept on the
 * queue row that was pushed, and sent once every segment of that push is
 * stored here unchanged. Until the service answers, the receipt is owed.
 */
class SpinePublication {

	public const CATALOG_OPTION = 'translatewp_spine_catalog';

	private const META          = '_twp_spine_receipt';
	// When a kept receipt is looked at next; a receipt is never given up for its age or for how often it was tried.
	private const DUE_META      = '_twp_spine_receipt_due';
	// The first looks follow the store's own pace; after them each receipt waits longer, up to the longest wait.
	private const QUICK_LOOKS         = 6;
	private const RECHECK_SECONDS     = 30;
	private const RETRY_BASE_SECONDS  = 300;
	private const RETRY_MAX_SECONDS   = 21600;
	private const BATCH_SIZE    = 25;
	private const REPORT_SECONDS = 4;
	private const POST_TIMEOUT_SECONDS = 2;
	private const UNREADABLE_STATUS = 400;
	private const UNREADABLE_CODE   = 'validation_error';
	private const HOME_OBJECT_TYPE = 'home';
	private const MISS_OBJECT_TYPE = 'miss';

	/**
	 * Keeps the catalog the service accepted, by the address a pushed row carries.
	 *
	 * @param array $sources Rows of [ key, pageUrl ]; none forgets the catalog.
	 */
	public static function remember_catalog( array $sources ): void {
		$catalog = [];
		foreach ( $sources as $source ) {
			$address = TranslationUrl::canonicalize( (string) ( $source['pageUrl'] ?? '' ) );
			if ( '' !== $address && '' !== (string) ( $source['key'] ?? '' ) ) {
				$catalog[ $address ] = (string) $source['key'];
			}
		}
		update_option( self::CATALOG_OPTION, $catalog, false );
	}

	/** The spine source a page address belongs to; empty when it is not in the catalog the service holds. */
	public static function source_key( string $url ): string {
		$catalog = get_option( self::CATALOG_OPTION, [] );
		$address = TranslationUrl::canonicalize( $url );

		return is_array( $catalog ) && '' !== $address ? (string) ( $catalog[ $address ] ?? '' ) : '';
	}

	/**
	 * Remembers what a pushed row must still hold when its receipt is sent.
	 *
	 * @param array  $row      The pushed queue row, with the job it was sent in.
	 * @param int    $store_id The post the store keeps the row's segments under, 0 when it keeps them by address.
	 * @param string $locale   Target language.
	 * @param array  $hashes   The segments recorded for the row.
	 */
	public static function track( array $row, int $store_id, string $locale, array $hashes ): void {
		$id       = (int) $row['id'];
		$key      = self::source_key( (string) $row['url'] );
		$manifest = TranslationReadiness::spine_manifest( $id, $locale );
		// A visitor's row lists only what the visitor missed, so it may carry no page manifest; any other row without one is incomplete.
		if ( '' === $key || ( '' === $manifest && self::MISS_OBJECT_TYPE !== (string) $row['object_type'] ) ) {
			return;
		}

		[ $type, $object_id ] = self::source_object( $key );
		$source               = ( new IndexQueue() )->finished_read_row( $type, $object_id );

		update_post_meta(
			$id,
			self::META,
			[
				'job_id'     => (string) $row['spine_job_id'],
				'url'        => (string) $row['url'],
				'key'        => $key,
				'store_id'   => $store_id,
				'locale'     => $locale,
				'hashes'     => $hashes,
				'read_at'    => $source ? (int) $source['read_at'] : 0,
				'tracked_at' => time(),
				'manifest'   => $manifest,
				'attempts'   => 0,
			]
		);
		update_post_meta( $id, self::DUE_META, time() );
	}

	/**
	 * Sends the receipts that are due and can be proven now. A receipt is kept
	 * until the service answers it, or until what it stands for is gone here
	 * (the page read again or edited, the language removed, the translation
	 * replaced): a request that fails is tried again later, however often.
	 *
	 * @return int Seconds until the next kept receipt is due, 0 when none is kept.
	 */
	public static function report(): int {
		$rows = get_posts(
			[
				'post_type'      => IndexQueue::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => self::BATCH_SIZE,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded receipt outbox on private queue rows.
				'meta_query'     => [
					[
						'key'     => self::DUE_META,
						'value'   => time() + 1,
						'compare' => '<',
						'type'    => 'NUMERIC',
					],
				],
			]
		);

		$queue    = new IndexQueue();
		$deadline = microtime( true ) + self::REPORT_SECONDS;
		foreach ( $rows as $id ) {
			$id      = (int) $id;
			$receipt = get_post_meta( $id, self::META, true );
			if ( ! is_array( $receipt ) ) {
				delete_post_meta( $id, self::META );
				delete_post_meta( $id, self::DUE_META );
				continue;
			}
			$state = self::still_holds( $queue, $id, $receipt )
				? TranslationStore::spine_state( $receipt['url'], $receipt['store_id'], $receipt['locale'], $receipt['job_id'], $receipt['hashes'] )
				: TranslationStore::SPINE_GONE;
			if ( TranslationStore::SPINE_GONE === $state ) {
				self::drop( $id, $receipt );
				continue;
			}
			if ( TranslationStore::SPINE_WAITING === $state ) {
				self::look_again( $id, $receipt );
				continue;
			}

			$timeout = min( self::POST_TIMEOUT_SECONDS, (int) floor( $deadline - microtime( true ) ) );
			if ( $timeout < 1 ) {
				break;
			}
			$answer = SiteRequests::post(
				'/v1/site/spine-publication',
				[
					'jobId'     => $receipt['job_id'],
					'sourceKey' => $receipt['key'],
					'language'  => $receipt['locale'],
				],
				$timeout
			);
			if ( self::answered( $answer ) ) {
				self::drop( $id, $receipt );
			} else {
				self::look_again( $id, $receipt );
			}
		}

		return self::seconds_to_next();
	}

	/**
	 * Only the service's own typed answer ends a receipt: settled true or false
	 * (false: it no longer holds this job's claim), or its refusal of a receipt
	 * it cannot read. Anything else, a failed request, an error, or a success
	 * that does not say so, leaves the receipt owed.
	 *
	 * @param array|\WP_Error $answer What the request returned.
	 */
	private static function answered( $answer ): bool {
		if ( is_wp_error( $answer ) ) {
			$data = (array) $answer->get_error_data();

			return self::UNREADABLE_STATUS === (int) ( $data['status'] ?? 0 ) && self::UNREADABLE_CODE === (string) ( $data['payload']['code'] ?? '' );
		}

		return is_array( $answer ) && is_bool( $answer['settled'] ?? null );
	}

	/** Keeps a receipt for a later look: soon for the first few, then after a wait that doubles up to the longest. */
	private static function look_again( int $id, array $receipt ): void {
		$looks = (int) $receipt['attempts'] + 1;
		$wait  = $looks < self::QUICK_LOOKS ? 0 : min( self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * ( 2 ** min( $looks - self::QUICK_LOOKS, 10 ) ) );
		if ( update_post_meta( $id, self::META, array_replace( $receipt, [ 'attempts' => $looks ] ), $receipt ) ) {
			update_post_meta( $id, self::DUE_META, time() + $wait );
		}
	}

	private static function seconds_to_next(): int {
		$next = ( new \WP_Query(
			[
				'post_type'      => IndexQueue::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded receipt outbox on private queue rows.
				'meta_key'       => self::DUE_META,
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
			]
		) )->posts;

		return $next ? max( self::RECHECK_SECONDS, (int) get_post_meta( (int) $next[0], self::DUE_META, true ) - time() ) : 0;
	}

	/** Whether the page, the language and the pushed text are still what the receipt was written for. */
	private static function still_holds( IndexQueue $queue, int $id, array $receipt ): bool {
		[ $type, $object_id ] = self::source_object( (string) $receipt['key'] );
		$source               = $queue->finished_read_row( $type, $object_id );
		$read_again           = $receipt['read_at'] > 0 && ( ! $source || (int) $source['read_at'] !== $receipt['read_at'] );
		$as_of                = $receipt['read_at'] > 0 ? $receipt['read_at'] : $receipt['tracked_at'];
		$edited               = $object_id > 0 && (int) get_post_modified_time( 'U', true, $object_id ) > $as_of;

		return IndexQueue::STATUS_DONE === $queue->row_status( $id )
			&& ! $read_again
			&& ! $edited
			&& TranslationProxySettings::is_target_language( $receipt['locale'] )
			&& TranslationReadiness::spine_manifest( $id, $receipt['locale'] ) === $receipt['manifest'];
	}

	/** The read page a source key names: [ object type, object id ]. */
	private static function source_object( string $key ): array {
		$parts = explode( ':', $key );

		return 'post' === $parts[0] && 3 === count( $parts ) ? [ $parts[1], (int) $parts[2] ] : [ self::HOME_OBJECT_TYPE, 0 ];
	}

	private static function drop( int $id, array $receipt ): void {
		if ( delete_post_meta( $id, self::META, $receipt ) ) {
			delete_post_meta( $id, self::DUE_META );
			TranslationStore::forget_spine( $receipt['url'], $receipt['store_id'], $receipt['locale'], $receipt['job_id'] );
		}
	}
}
