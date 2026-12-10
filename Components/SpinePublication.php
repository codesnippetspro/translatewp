<?php

namespace TranslateWP\Components;

/**
 * The first translation of a spine page is not counted against the
 * allowance. The service settles that only when this site reports that it
 * holds the translation of the page as it was read: a receipt is kept on the
 * queue row that was pushed, and sent once every segment of that push is
 * stored here unchanged.
 */
class SpinePublication {

	public const CATALOG_OPTION = 'translatewp_spine_catalog';

	private const META          = '_twp_spine_receipt';
	private const LEASE_SECONDS = 600;
	private const MAX_ATTEMPTS  = 5;
	private const BATCH_SIZE    = 25;
	private const REPORT_SECONDS = 4;
	private const POST_TIMEOUT_SECONDS = 2;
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
				'not_after'  => time() + self::LEASE_SECONDS,
				'attempts'   => 0,
			]
		);
	}

	/** Sends the receipts that can be proven now; true while any receipt is still kept. */
	public static function report(): bool {
		$rows = get_posts(
			[
				'post_type'      => IndexQueue::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => self::BATCH_SIZE,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded receipt outbox on private queue rows.
				'meta_key'       => self::META,
			]
		);
		if ( ! $rows ) {
			return false;
		}

		$queue    = new IndexQueue();
		$deadline = microtime( true ) + self::REPORT_SECONDS;
		$kept     = count( $rows );
		foreach ( $rows as $id ) {
			$id      = (int) $id;
			$receipt = get_post_meta( $id, self::META, true );
			if ( ! is_array( $receipt ) ) {
				delete_post_meta( $id, self::META );
				--$kept;
				continue;
			}
			if ( ! self::still_holds( $queue, $id, $receipt ) ) {
				self::drop( $id, $receipt );
				--$kept;
				continue;
			}
			if ( ! TranslationStore::spine_applied( $receipt['url'], $receipt['store_id'], $receipt['locale'], $receipt['job_id'], $receipt['hashes'] ) ) {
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
			if ( ( ! is_wp_error( $answer ) && ! empty( $answer['settled'] ) ) || $receipt['attempts'] + 1 >= self::MAX_ATTEMPTS ) {
				self::drop( $id, $receipt );
				--$kept;
			} else {
				update_post_meta( $id, self::META, array_replace( $receipt, [ 'attempts' => $receipt['attempts'] + 1 ] ), $receipt );
			}
		}

		return $kept > 0;
	}

	/** Whether the page, the language and the pushed text are still what the receipt was written for. */
	private static function still_holds( IndexQueue $queue, int $id, array $receipt ): bool {
		[ $type, $object_id ] = self::source_object( (string) $receipt['key'] );
		$source               = $queue->finished_read_row( $type, $object_id );
		$read_again           = $receipt['read_at'] > 0 && ( ! $source || (int) $source['read_at'] !== $receipt['read_at'] );
		$as_of                = $receipt['read_at'] > 0 ? $receipt['read_at'] : $receipt['tracked_at'];
		$edited               = $object_id > 0 && (int) get_post_modified_time( 'U', true, $object_id ) > $as_of;

		return $receipt['not_after'] > time()
			&& IndexQueue::STATUS_DONE === $queue->row_status( $id )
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
			TranslationStore::forget_spine( $receipt['url'], $receipt['store_id'], $receipt['locale'], $receipt['job_id'] );
		}
	}
}
