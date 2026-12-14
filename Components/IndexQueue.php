<?php

namespace TranslateWP\Components;

use TranslateWP\Functionality\Indexer;

/**
 * CPT-backed store for the index queue (core APIs only, except the batched
 * bulk delete in delete_all(), see CleanupInventory, and the snapshot read
 * in load_snapshot()).
 * Rows are unique per (object_type, object_id, language) and move
 * extract → push → done, with a retry cap that dead-letters instead of
 * looping forever. Claim transitions are read-modify-write through the
 * posts API.
 */
class IndexQueue {

	private ?array $snapshot = null;
	private array $snapshot_payloads = [];

	public const ROW_KEY_PREFIX     = 'twpq-';
	public const ROW_KEYS_OPTION    = 'translatewp_queue_keys_named';
	public const ROW_KEYS_DONE      = '2';
	public const ROW_KEYS_CURSOR    = 'translatewp_queue_keys_cursor';
	public const NAMING_BATCH_SIZE  = 500;
	public const KEY_CHUNK          = 2000;
	public const POST_TYPE = 'twp_index_item';
	public const REVIVE_COLD_OPTION = 'translatewp_revive_cold_exhausted';
	public const SOURCE_ADDRESS_CURSOR_OPTION = 'translatewp_source_address_cursor';

	public const STAGE_EXTRACT = 'extract';
	public const STAGE_PUSH    = 'push';
	// The time background work is held until, set when the service answers with a deferral.
	public const HOLD_OPTION = 'translatewp_background_hold';
	public const SPINE_HOLD_OPTION = 'translatewp_spine_hold';
	// A page read from the site and held until languages are chosen.
	public const STAGE_READ    = 'read';
	public const READ_LANGUAGE = '';

	public const STATUS_PENDING = 'pending';
	public const STATUS_CLAIMED = 'claimed';
	public const STATUS_DONE    = 'done';
	public const STATUS_DEAD    = 'dead';

	public const MAX_ATTEMPTS = 4;
	public const STALE_CLAIM_SECONDS = 300;

	private const META_OBJECT_TYPE = '_twp_object_type';
	private const META_OBJECT_ID   = '_twp_object_id';
	private const META_URL         = '_twp_url';
	private const META_PAGE_TITLE  = '_twp_page_title';

	/** The stored title as plain text, whatever a past version wrote. */
	private function stored_title( int $post_id ): string {
		return PlainText::decode( (string) $this->meta( $post_id, self::META_PAGE_TITLE ) );
	}
	private const META_LANGUAGE    = '_twp_language';
	private const META_STAGE       = '_twp_stage';
	private const META_STATUS      = '_twp_status';
	private const META_PRIORITY    = '_twp_priority';
	private const META_ATTEMPTS    = '_twp_attempts';
	private const META_FAIL_REASON = '_twp_fail_reason';
	private const META_CLAIMED_AT  = '_twp_claimed_at';
	private const META_STARTED_AT  = '_twp_started_at';
	private const META_RETRANSLATE = '_twp_retranslate';
	public const RETRANSLATE_ONLY_THESE = 2;
	public const META_REFRESH_PLAN = '_twp_lexicon_push';
	private const META_PURPOSE     = '_twp_purpose';
	private const META_UPDATED_AT  = '_twp_updated_at';
	private const META_COLD_RETRIES = '_twp_cold_retries';
	private const META_COLD_EXHAUSTED = '_twp_cold_exhausted';
	private const META_DEAD_RETRIES = '_twp_dead_retries';
	private const META_JOB_ID = '_twp_job_id';
	private const META_JOB_PURPOSE = '_twp_job_purpose';
	// A pending push row that is not to be sent before this time, and why; other rows are not held by it.
	private const META_HELD_UNTIL  = '_twp_held_until';
	private const META_HOLD_REASON = '_twp_hold_reason';
	private const META_HOLD_PROVIDER = '_twp_hold_provider';
	private const DUE_HOLDS_BATCH  = 100;
	public const RETRY_REASON          = 'retry';
	public const RETRY_WAIT_SECONDS    = [ 60, 300, 1800 ];
	public const RETRY_JITTER_PERCENT  = 20;
	private const PERCENT              = 100;
	private const META_JOB_OUTCOME = '_twp_job_outcome';
	private const META_TRANSLATED_AT = '_twp_translated_at';
	private const META_RETRANSLATING = '_twp_retranslating';
	// A read row re-queued because its page changed; its next reading is translated.
	private const META_TRANSLATE_ON_READ = '_twp_translate_on_read';
	// Its value when somebody asked for the re-reading; an automatic one holds its purpose instead.
	private const TRANSLATE_ON_READ_ASKED = '1';
	// A page an admin's "Retry failed" sent back to be read: the engine may read it, and it stays ordinary work.
	public const OPERATOR_READ = 'operator';
	// The lexicon and localizer versions a finished row was translated under.
	private const META_LEXICON_VERSION   = '_twp_lexicon_version';
	private const META_LOCALIZER_VERSION = '_twp_localizer_version';

	// The row meta the admin status and page list read; a snapshot loads only these.
	private const SNAPSHOT_META_KEYS = [
		self::META_OBJECT_TYPE => true,
		self::META_OBJECT_ID => true,
		self::META_URL => true,
		self::META_PAGE_TITLE => true,
		self::META_LANGUAGE => true,
		self::META_STAGE => true,
		self::META_STATUS => true,
		self::META_PRIORITY => true,
		self::META_ATTEMPTS => true,
		self::META_FAIL_REASON => true,
		self::META_CLAIMED_AT => true,
		self::META_STARTED_AT => true,
		self::META_RETRANSLATE => true,
		self::META_UPDATED_AT => true,
		self::META_COLD_RETRIES => true,
		self::META_TRANSLATED_AT => true,
		self::META_RETRANSLATING => true,
	];
	private const SNAPSHOT_BATCH_SIZE = 1000;

	public const STALE_GROUP_LEXICON   = 'lexicon';
	public const STALE_GROUP_LOCALIZER = 'localizer';

	public const POST_STATUS_ARCHIVED = 'twp_archived';
	public const ARCHIVE_AFTER_DAYS   = 30;
	private const ARCHIVE_BATCH_SIZE  = 200;

	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => [],
				'rewrite'             => false,
			]
		);
		register_post_status(
			self::POST_STATUS_ARCHIVED,
			[
				'public'              => false,
				'internal'            => true,
				'exclude_from_search' => true,
			]
		);
	}

	public static function delete_all(): void {
		CleanupInventory::delete_posts_of_type( self::POST_TYPE );
	}

	/**
	 * Delete every queue row for one language and return how many were removed.
	 * Used to retire rows the pipeline can never resolve, such as the source
	 * locale, whose source->source job never completes.
	 */
	public function delete_language_rows( string $language ): int {
		if ( '' === $language ) {
			return 0;
		}

		$ids = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => self::row_statuses( true ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded private queue, admin/cron context.
				'meta_query'     => [
					[
						'key'   => self::META_LANGUAGE,
						'value' => $language,
					],
				],
			]
		);

		$deleted = 0;
		foreach ( $ids as $post_id ) {
			if ( wp_delete_post( (int) $post_id, true ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * Delete queue rows whose stored URL is a WordPress preview/builder or
	 * admin URL (TranslationUrl::is_indexable_url false), left by the
	 * indexer or the miss-report path before either enforced the guard.
	 * Returns how many rows were removed.
	 */
	public function delete_unindexable_rows(): int {
		$deleted = 0;

		foreach ( $this->all_row_ids( true ) as $post_id ) {
			$url = (string) get_post_meta( $post_id, self::META_URL, true );
			if ( '' === $url || TranslationUrl::is_indexable_url( $url ) ) {
				continue;
			}

			if ( wp_delete_post( $post_id, true ) ) {
				$deleted++;
			}
		}

		return $deleted;
	}

	protected function now(): int {
		return time();
	}

	/**
	 * Marks when this round of work on a row began, once: later claims of the
	 * same round (batches, the push stage, retries) keep it.
	 *
	 * @param int $id The queue row.
	 */
	private function mark_started( int $id ): void {
		if ( (int) get_post_meta( $id, self::META_STARTED_AT, true ) <= 0 ) {
			update_post_meta( $id, self::META_STARTED_AT, $this->now() );
		}
	}

	/**
	 * Insert missing rows; revive dead rows for re-enumerated objects.
	 * Rows already live (pending/claimed/done) are left untouched.
	 */
	public function enqueue( array $rows ): int {
		$inserted = 0;

		foreach ( $rows as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];
			$language    = (string) $row['language'];

			$existing_id = $this->find_row( $object_type, $object_id, $language );

			if ( null === $existing_id ) {
				$post_id = wp_insert_post(
					[
						'post_type'   => self::POST_TYPE,
						'post_status' => 'private',
						'post_title'  => $object_type . ':' . $object_id . ':' . $language,
						'post_name'   => self::row_key( $object_type, $object_id, $language ),
						'meta_input'  => [
							self::META_OBJECT_TYPE => $object_type,
							self::META_OBJECT_ID   => $object_id,
							self::META_URL         => (string) $row['url'],
							self::META_PAGE_TITLE  => (string) ( $row['page_title'] ?? '' ),
							self::META_LANGUAGE    => $language,
							self::META_STAGE       => self::STAGE_EXTRACT,
							self::META_STATUS      => self::STATUS_PENDING,
							self::META_PRIORITY    => (int) $row['priority'],
							self::META_ATTEMPTS    => 0,
							self::META_FAIL_REASON => '',
							self::META_RETRANSLATE => 0,
						],
					],
					false
				);

				if ( $post_id && ! is_wp_error( $post_id ) ) {
					$inserted++;
				}
				continue;
			}

			if ( self::STATUS_DEAD === $this->row_status( $existing_id ) ) {
				update_post_meta( $existing_id, self::META_STAGE, self::STAGE_EXTRACT );
				update_post_meta( $existing_id, self::META_STATUS, self::STATUS_PENDING );
				update_post_meta( $existing_id, self::META_PRIORITY, (int) $row['priority'] );
				update_post_meta( $existing_id, self::META_ATTEMPTS, 0 );
				$this->clear_hold( $existing_id );
				update_post_meta( $existing_id, self::META_FAIL_REASON, '' );
				update_post_meta( $existing_id, self::META_RETRANSLATE, 0 );
				$this->forget_purpose( $existing_id );
				update_post_meta( $existing_id, self::META_URL, (string) $row['url'] );
				update_post_meta( $existing_id, self::META_PAGE_TITLE, (string) ( $row['page_title'] ?? '' ) );
				delete_post_meta( $existing_id, self::META_CLAIMED_AT );
				delete_post_meta( $existing_id, self::META_STARTED_AT );
				wp_update_post(
					[
						'ID'           => $existing_id,
						'post_content' => '',
					]
				);
				$inserted++;
			}
		}

		return $inserted;
	}

	/** What the next pass of a row is for: the purpose an automatic producer names, none for work somebody asked for. */
	private function mark_purpose( int $id, string $purpose ): void {
		if ( '' === $purpose ) {
			$this->forget_purpose( $id );
		} else {
			update_post_meta( $id, self::META_PURPOSE, $purpose );
		}
	}

	/**
	 * Rewarm path (save_post): revive done/dead rows for a changed object.
	 * Rows that never existed stay absent — the miss path serves that
	 * content on first visit. Live pending/claimed rows stay untouched, and so
	 * do rows last indexed at or after $modified_at (the object's last save).
	 * A row's `purpose` says what the revived pass is for; none means work
	 * somebody asked for.
	 */
	public function enqueue_rewarm( array $rows, int $modified_at = 0 ): int {
		$inserted = 0;

		foreach ( $rows as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];
			$language    = (string) $row['language'];

			$existing_id = $this->find_row( $object_type, $object_id, $language, true );
			if ( null === $existing_id ) {
				continue;
			}

			$status = $this->row_status( $existing_id );
			if ( self::STATUS_DEAD !== $status && self::STATUS_DONE !== $status ) {
				continue;
			}

			if ( $modified_at > 0 && (int) get_post_meta( $existing_id, self::META_UPDATED_AT, true ) >= $modified_at ) {
				continue;
			}

			update_post_meta( $existing_id, self::META_STAGE, self::STAGE_EXTRACT );
			$this->mark_pending( $existing_id );
			update_post_meta( $existing_id, self::META_PRIORITY, (int) $row['priority'] );
			update_post_meta( $existing_id, self::META_ATTEMPTS, 0 );
			$this->clear_hold( $existing_id );
			update_post_meta( $existing_id, self::META_FAIL_REASON, '' );
			update_post_meta( $existing_id, self::META_RETRANSLATE, 0 );
			$this->mark_purpose( $existing_id, (string) ( $row['purpose'] ?? '' ) );
			update_post_meta( $existing_id, self::META_URL, (string) $row['url'] );
			delete_post_meta( $existing_id, self::META_CLAIMED_AT );
			delete_post_meta( $existing_id, self::META_STARTED_AT );
			wp_update_post(
				[
					'ID'           => $existing_id,
					'post_content' => '',
				]
			);
			$inserted++;
		}

		return $inserted;
	}

	/**
	 * Retranslate path: re-queue the given objects for a fresh pass that
	 * overwrites the server cache. New rows and every existing row not claimed
	 * right now (re)enter the extract stage with the retranslate flag and a
	 * dropped payload, so the tab re-extracts fresh neighbours, title and
	 * context instead of the drain resending a stored payload. A row claimed
	 * right now is mid-extract or mid-push and cannot be interrupted: it keeps
	 * its pass but is marked so that pass still sends the flag. A non-empty page
	 * title on the request is carried onto the row. Returns how many rows were
	 * (re)queued.
	 */
	public function enqueue_retranslate( array $rows ): int {
		$queued = 0;

		foreach ( $rows as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];
			$language    = (string) $row['language'];

			$existing_id = $this->find_row( $object_type, $object_id, $language, true );

			if ( null === $existing_id ) {
				$post_id = wp_insert_post(
					[
						'post_type'   => self::POST_TYPE,
						'post_status' => 'private',
						'post_title'  => $object_type . ':' . $object_id . ':' . $language,
						'post_name'   => self::row_key( $object_type, $object_id, $language ),
						'meta_input'  => [
							self::META_OBJECT_TYPE => $object_type,
							self::META_OBJECT_ID   => $object_id,
							self::META_URL         => (string) ( $row['url'] ?? '' ),
							self::META_PAGE_TITLE  => (string) ( $row['page_title'] ?? '' ),
							self::META_LANGUAGE    => $language,
							self::META_STAGE       => self::STAGE_EXTRACT,
							self::META_STATUS      => self::STATUS_PENDING,
							self::META_PRIORITY    => (int) $row['priority'],
							self::META_ATTEMPTS    => 0,
							self::META_FAIL_REASON => '',
							self::META_RETRANSLATE => 1,
							self::META_RETRANSLATING => 1,
						] + ( '' !== (string) ( $row['purpose'] ?? '' ) ? [ self::META_PURPOSE => (string) $row['purpose'] ] : [] ),
					],
					false
				);

				if ( $post_id && ! is_wp_error( $post_id ) ) {
					$queued++;
				}
				continue;
			}

			update_post_meta( $existing_id, self::META_RETRANSLATE, 1 );
			$this->mark_purpose( $existing_id, (string) ( $row['purpose'] ?? '' ) );
			update_post_meta( $existing_id, self::META_RETRANSLATING, 1 );
			if ( empty( $row['self_heal'] ) ) {
				delete_post_meta( $existing_id, self::META_COLD_RETRIES );
				delete_post_meta( $existing_id, self::META_COLD_EXHAUSTED );
			}

			$row_title = (string) ( $row['page_title'] ?? '' );
			if ( '' !== $row_title ) {
				update_post_meta( $existing_id, self::META_PAGE_TITLE, $row_title );
			}

			// A row claimed right now is mid-extract or mid-push and cannot be
			// safely interrupted: it keeps its current pass and the flag it now
			// carries. Every other row (pending, finished or dead) returns to the
			// extract stage with its stored payload dropped, so the tab
			// re-extracts fresh neighbours, title and context instead of the
			// drain resending the stored payload.
			if ( self::STATUS_CLAIMED === $this->row_status( $existing_id ) ) {
				$queued++;
				continue;
			}

			update_post_meta( $existing_id, self::META_STAGE, self::STAGE_EXTRACT );
			$this->mark_pending( $existing_id );
			update_post_meta( $existing_id, self::META_PRIORITY, (int) $row['priority'] );
			update_post_meta( $existing_id, self::META_ATTEMPTS, 0 );
			$this->clear_hold( $existing_id );
			update_post_meta( $existing_id, self::META_FAIL_REASON, '' );
			update_post_meta( $existing_id, self::META_URL, (string) ( $row['url'] ?? '' ) );
			delete_post_meta( $existing_id, self::META_CLAIMED_AT );
			delete_post_meta( $existing_id, self::META_STARTED_AT );
			wp_update_post(
				[
					'ID'           => $existing_id,
					'post_content' => '',
				]
			);
			$queued++;
		}

		return $queued;
	}

	/**
	 * Every queue row shaped for the admin page list: object identity, page
	 * url/title, language, its stage/status, the retranslate flag, the failure
	 * reason, and the time its status last changed.
	 */
	public function list_rows( bool $with_archived = false ): array {
		$rows = [];

		foreach ( $with_archived ? $this->all_row_ids( true ) : $this->row_ids() as $post_id ) {
			if ( self::READ_LANGUAGE === (string) $this->meta( $post_id, self::META_LANGUAGE ) ) {
				continue;
			}
			$rows[] = $this->list_row( (int) $post_id );
		}

		return $rows;
	}

	/**
	 * The archived rows that recorded readiness groups: the only archived rows
	 * that can still count as translated pages on the Overview.
	 */
	public function archived_rows_with_groups(): array {
		$ids = array_map(
			'intval',
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::POST_STATUS_ARCHIVED,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one query over the archived rows.
					'meta_query'     => [
						[
							'key'     => TranslationReadiness::META,
							'value'   => 's:6:"groups";a:0:{}',
							'compare' => 'NOT LIKE',
						],
					],
				]
			)
		);
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return array_map( [ $this, 'list_row' ], $ids );
	}

	private function list_row( int $post_id ): array {
		return [
			'id'          => $post_id,
			'object_type' => (string) $this->meta( $post_id, self::META_OBJECT_TYPE ),
			'object_id'   => (int) $this->meta( $post_id, self::META_OBJECT_ID ),
			'url'         => TranslationUrl::rebase_to_home( (string) $this->meta( $post_id, self::META_URL ) ),
			'page_title'  => $this->stored_title( $post_id ),
			'language'    => (string) $this->meta( $post_id, self::META_LANGUAGE ),
			'stage'       => (string) $this->meta( $post_id, self::META_STAGE ),
			'status'      => $this->row_status( $post_id ),
			'retranslate' => (int) $this->meta( $post_id, self::META_RETRANSLATE ) > 0,
			'reason'      => (string) $this->meta( $post_id, self::META_FAIL_REASON ),
			'updated'     => (int) $this->meta( $post_id, self::META_UPDATED_AT ),
			'claimed_at'  => (int) $this->meta( $post_id, self::META_CLAIMED_AT ),
			'started_at'  => (int) $this->meta( $post_id, self::META_STARTED_AT ),
			'translated'  => $this->is_translated( $post_id ),
			'cold_retries' => (int) $this->meta( $post_id, self::META_COLD_RETRIES ),
		];
	}

	/**
	 * The ids of the rows for one page and language, in list order: the rows
	 * whose address, rebased onto the home address and canonicalized, is the
	 * given canonical URL. The meta query only narrows the candidates by the
	 * page path; each candidate is then compared exactly.
	 */
	public function page_row_ids( string $language, string $canonical_url ): array {
		if ( '' === $language || self::READ_LANGUAGE === $language || '' === $canonical_url ) {
			return [];
		}

		$meta_query = [
			[
				'key'   => self::META_LANGUAGE,
				'value' => $language,
			],
		];
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path      = (string) wp_parse_url( $canonical_url, PHP_URL_PATH );
		$tail      = untrailingslashit( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ? substr( $path, strlen( $home_path ) ) : $path );
		if ( '' !== $tail ) {
			$meta_query[] = [
				'key'     => self::META_URL,
				'value'   => $tail,
				'compare' => 'LIKE',
			];
		}

		$ids = array_map(
			'intval',
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'private',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrows the lookup to one page's rows.
					'meta_query'     => $meta_query,
				]
			)
		);
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return array_values(
			array_filter(
				$ids,
				fn( int $id ): bool => (string) $this->meta( $id, self::META_LANGUAGE ) === $language
					&& TranslationUrl::canonicalize( TranslationUrl::rebase_to_home( (string) $this->meta( $id, self::META_URL ) ) ) === $canonical_url
			)
		);
	}

	/**
	 * A done row is translated once its job was seen finished or every segment
	 * of it was proven present; the flag is only meaningful while the row is
	 * done, so it is cleared on completion and set again by the reconcile.
	 */
	public function is_translated( int $id ): bool {
		return self::STATUS_DONE === $this->row_status( $id )
			&& (int) $this->meta( $id, self::META_TRANSLATED_AT ) > 0;
	}

	public function mark_translated( array $ids ): void {
		foreach ( $ids as $id ) {
			if ( self::STATUS_DONE !== $this->row_status( (int) $id ) ) {
				continue;
			}
			delete_post_meta( (int) $id, self::META_RETRANSLATING );
			if ( (int) get_post_meta( (int) $id, self::META_TRANSLATED_AT, true ) <= 0 ) {
				update_post_meta( (int) $id, self::META_TRANSLATED_AT, $this->now() );
			}
		}
	}

	/**
	 * Every finished (done) queue row with its page identity, language and the
	 * time it completed. The source for the dashboard's translation widgets:
	 * rows are unique per object and language, so a done row is one translated
	 * page in one language.
	 */
	public function completed_rows( bool $with_archived = false ): array {
		$rows = [];

		foreach ( $this->all_row_ids( $with_archived ) as $post_id ) {
			if ( self::STATUS_DONE !== $this->row_status( $post_id )
				|| self::READ_LANGUAGE === (string) get_post_meta( $post_id, self::META_LANGUAGE, true ) ) {
				continue;
			}

			$rows[] = [
				'object_type' => (string) get_post_meta( $post_id, self::META_OBJECT_TYPE, true ),
				'object_id'   => (int) get_post_meta( $post_id, self::META_OBJECT_ID, true ),
				'url'         => TranslationUrl::rebase_to_home( (string) get_post_meta( $post_id, self::META_URL, true ) ),
				'page_title'  => $this->stored_title( $post_id ),
				'language'    => (string) get_post_meta( $post_id, self::META_LANGUAGE, true ),
				'updated'     => (int) get_post_meta( $post_id, self::META_UPDATED_AT, true ),
			];
		}

		return $rows;
	}

	/**
	 * Collapse duplicate queue rows for the same page and language: an earlier
	 * warm-up run and the visitor miss path can each leave a row for one page
	 * URL in one language, so the admin list shows the same page several times.
	 * Rows are keyed by TranslationUrl::canonicalize() so a scheme, trailing
	 * slash or `lang` query param difference still collapses to one page. Keep
	 * the newest row (highest post id) per canonical URL and language and
	 * delete the rest. Returns how many stale rows were removed.
	 */
	public function collapse_stale_duplicates(): int {
		$by_key    = [];
		$canonical = [];

		foreach ( $this->row_ids() as $post_id ) {
			$url      = (string) $this->meta( $post_id, self::META_URL );
			$language = (string) $this->meta( $post_id, self::META_LANGUAGE );
			$canonical[ $url ] ??= TranslationUrl::canonicalize( $url );
			$key      = ( '' !== $canonical[ $url ] ? $canonical[ $url ] : $url ) . "\n" . $language;

			$by_key[ $key ][] = (int) $post_id;
		}

		$deleted = 0;

		foreach ( $by_key as $ids ) {
			if ( count( $ids ) < 2 ) {
				continue;
			}

			sort( $ids, SORT_NUMERIC );
			array_pop( $ids );

			foreach ( $ids as $stale_id ) {
				if ( wp_delete_post( $stale_id, true ) ) {
					unset( $this->snapshot[ $stale_id ] );
					$deleted++;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Upsert a ready-to-push row (miss-proxy path): new and finished rows
	 * (re)enter the push stage with a fresh payload; in-flight rows dedupe.
	 */
	public function enqueue_push( array $row, int $retranslate = 0 ) {
		$object_type = (string) $row['object_type'];
		$object_id   = (int) $row['object_id'];
		$language    = (string) $row['language'];
		$payload     = (string) $row['payload'];
		if ( '' === trim( $payload ) ) {
			return false;
		}

		$existing_id = $this->find_row( $object_type, $object_id, $language, true );

		if ( null === $existing_id ) {
			$post_id = wp_insert_post(
				[
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'private',
					'post_title'   => $object_type . ':' . $object_id . ':' . $language,
					'post_name'    => self::row_key( $object_type, $object_id, $language ),
					'post_content' => wp_slash( self::encode_payload( $payload ) ),
					'meta_input'   => [
						self::META_OBJECT_TYPE => $object_type,
						self::META_OBJECT_ID   => $object_id,
						self::META_URL         => (string) ( $row['url'] ?? '' ),
						self::META_PAGE_TITLE  => (string) ( $row['page_title'] ?? '' ),
						self::META_LANGUAGE    => $language,
						self::META_STAGE       => self::STAGE_PUSH,
						self::META_STATUS      => self::STATUS_PENDING,
						self::META_PRIORITY    => (int) $row['priority'],
						self::META_ATTEMPTS    => 0,
						self::META_FAIL_REASON => '',
						self::META_RETRANSLATE => $retranslate,
					] + ( '' !== (string) ( $row['purpose'] ?? '' ) ? [ self::META_PURPOSE => (string) $row['purpose'] ] : [] ),
				],
				false
			);

			return ( $post_id && ! is_wp_error( $post_id ) ) ? (int) $post_id : false;
		}

		$status = $this->row_status( $existing_id );
		if ( self::STATUS_PENDING === $status || self::STATUS_CLAIMED === $status ) {
			return false;
		}

		$updated = wp_update_post(
			[
				'ID'           => $existing_id,
				'post_content' => wp_slash( self::encode_payload( $payload ) ),
			],
			true
		);
		if ( is_wp_error( $updated ) ) {
			return false;
		}

		update_post_meta( $existing_id, self::META_STAGE, self::STAGE_PUSH );
		$this->mark_pending( $existing_id );
		update_post_meta( $existing_id, self::META_PRIORITY, (int) $row['priority'] );
		update_post_meta( $existing_id, self::META_ATTEMPTS, 0 );
		$this->clear_hold( $existing_id );
		update_post_meta( $existing_id, self::META_FAIL_REASON, '' );
		update_post_meta( $existing_id, self::META_RETRANSLATE, $retranslate );
		if ( '' !== (string) ( $row['purpose'] ?? '' ) ) {
			update_post_meta( $existing_id, self::META_PURPOSE, (string) $row['purpose'] );
		} else {
			$this->forget_purpose( $existing_id );
		}
		update_post_meta( $existing_id, self::META_PAGE_TITLE, (string) ( $row['page_title'] ?? '' ) );
		delete_post_meta( $existing_id, self::META_CLAIMED_AT );
		delete_post_meta( $existing_id, self::META_STARTED_AT );

		return (int) $existing_id;
	}

	/**
	 * Queue every group a visitor missed on one page and language as ONE row.
	 * A pending or claimed row for that page takes the new groups into its
	 * payload (merged by group id); a finished or dead row re-enters the push
	 * stage carrying only the new groups, so nothing already translated is
	 * sent again; a page without a row gets a new one. Returns the row id.
	 */
	public function enqueue_miss_page( array $row, array $items ) {
		$object_type = (string) $row['object_type'];
		$object_id   = (int) $row['object_id'];
		$language    = (string) $row['language'];
		$items       = self::encodable_items( $items );
		if ( ! $items ) {
			return false;
		}
		$existing_id = $this->find_row( $object_type, $object_id, $language, true );

		if ( null === $existing_id ) {
			$row['payload'] = (string) wp_json_encode( array_values( $items ) );

			return $this->enqueue_push( $row );
		}

		$status = $this->row_status( $existing_id );

		if ( self::STATUS_PENDING !== $status && self::STATUS_CLAIMED !== $status ) {
			$row['payload'] = (string) wp_json_encode( array_values( $items ) );

			return $this->enqueue_push( $row );
		}

		$stored = json_decode( self::decode_payload( (string) get_post_field( 'post_content', $existing_id ) ), true );
		$merged = [];
		foreach ( is_array( $stored ) ? $stored : [] as $item ) {
			if ( is_array( $item ) && isset( $item['groupId'] ) ) {
				$merged[ (string) $item['groupId'] ] = $item;
			}
		}
		foreach ( $items as $item ) {
			$merged[ (string) $item['groupId'] ] = $item;
		}

		$encoded = wp_json_encode( array_values( $merged ) );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return false;
		}

		$updated = wp_update_post(
			[
				'ID'           => $existing_id,
				'post_content' => wp_slash( self::encode_payload( $encoded ) ),
			],
			true
		);
		// A visitor's groups are waiting in this row now: it is no longer background work.
		$this->forget_purpose( $existing_id );

		return is_wp_error( $updated ) ? false : (int) $existing_id;
	}

	/**
	 * The items that can be stored: every string field made valid UTF-8, and
	 * any item that still cannot be JSON-encoded dropped, so a row never holds
	 * an empty payload that no attempt can translate.
	 */
	public static function encodable_items( array $items ): array {
		$kept = [];
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$item = self::valid_utf8_deep( $item );
			if ( false === wp_json_encode( $item ) ) {
				continue;
			}
			$kept[] = $item;
		}

		return $kept;
	}

	private static function valid_utf8_deep( $value ) {
		if ( is_string( $value ) ) {
			return function_exists( 'wp_check_invalid_utf8' ) ? wp_check_invalid_utf8( $value, true ) : $value;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $inner ) {
				$value[ $key ] = self::valid_utf8_deep( $inner );
			}
		}

		return $value;
	}

	/**
	 * Claim exactly the given pending rows, never a full tick.
	 */
	/**
	 * Holds the work the site makes for itself (the rows that carry a purpose)
	 * until $until, after the service said it will not take it before then:
	 * those rows stay as they are, counted as waiting, and nothing is charged
	 * to them. The hold is only a time; no row is changed, so a row that
	 * somebody takes over, or a hold that ends, needs no restoring. Work
	 * somebody asked for is not held.
	 */
	public function hold_background( int $until ): void {
		update_option( self::HOLD_OPTION, max( $until, (int) get_option( self::HOLD_OPTION, 0 ) ), false );
	}

	/** Whether background work is held now. */
	public function background_held(): bool {
		return (int) get_option( self::HOLD_OPTION, 0 ) > $this->now();
	}

	/** The time the hold ends, 0 when there is none. */
	public function background_hold_until(): int {
		$until = (int) get_option( self::HOLD_OPTION, 0 );

		return $until > $this->now() ? $until : 0;
	}

	/** Holds spine work until a time, with the reason the service gave; a longer hold replaces a shorter one. */
	public function hold_spine( int $until, string $reason = '' ): void {
		if ( $until > $this->spine_hold()['until'] ) {
			update_option(
				self::SPINE_HOLD_OPTION,
				[
					'until'  => $until,
					'reason' => $reason,
				],
				false
			);
		}
	}

	/** The hold on spine work: [ until, reason ], until 0 when there is none. */
	public function spine_hold(): array {
		$hold  = get_option( self::SPINE_HOLD_OPTION, [] );
		$until = is_array( $hold ) ? (int) ( $hold['until'] ?? 0 ) : 0;

		return [
			'until'  => $until > $this->now() ? $until : 0,
			'reason' => $until > $this->now() ? (string) ( $hold['reason'] ?? '' ) : '',
		];
	}

	/** The purposes whose push rows wait now. */
	public function held_purposes(): array {
		return array_values(
			array_unique(
				array_merge(
					$this->background_held() ? [ Indexer::BACKGROUND_PURPOSE, Indexer::FILL_PURPOSE ] : [],
					$this->spine_hold()['until'] > 0 ? [ Indexer::SPINE_PURPOSE ] : [],
					FillCursor::on() ? [] : [ Indexer::FILL_PURPOSE ]
				)
			)
		);
	}

	/** Work that is no longer of a held kind is no longer held for its kind; a failed push still waits out its retry. */
	private function forget_purpose( int $id ): void {
		delete_post_meta( $id, self::META_PURPOSE );
		if ( self::RETRY_REASON !== (string) get_post_meta( $id, self::META_HOLD_REASON, true ) ) {
			$this->clear_hold( $id );
		}
	}

	/**
	 * Holds one pending row until a time, with the reason the service gave,
	 * and keeps its place in the line. Other rows are not held by it.
	 */
	public function hold_row( int $id, int $until, string $reason, int $priority, string $provider = '' ): void {
		if ( self::STATUS_PENDING !== $this->row_status( $id ) ) {
			return;
		}
		update_post_meta( $id, self::META_HELD_UNTIL, $until );
		update_post_meta( $id, self::META_HOLD_REASON, $reason );
		update_post_meta( $id, self::META_PRIORITY, $priority );
		if ( '' === $provider ) {
			delete_post_meta( $id, self::META_HOLD_PROVIDER );
		} else {
			update_post_meta( $id, self::META_HOLD_PROVIDER, $provider );
		}
	}

	/**
	 * Per language, the earliest end of the live holds with this reason and the provider named with it.
	 *
	 * @return array<string,array{until:int,provider:string}>
	 */
	public function held_until_by_language( string $reason ): array {
		$ids = array_map(
			'intval',
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'private',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded: only rows held for this reason carry it.
					'meta_query'     => [
						[
							'key'   => self::META_HOLD_REASON,
							'value' => $reason,
						],
					],
				]
			)
		);
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}
		$waits = [];
		foreach ( $ids as $id ) {
			$until = (int) get_post_meta( $id, self::META_HELD_UNTIL, true );
			if ( $until <= $this->now() || self::STATUS_PENDING !== $this->row_status( $id ) || (string) get_post_meta( $id, self::META_HOLD_REASON, true ) !== $reason ) {
				continue;
			}
			$language = (string) get_post_meta( $id, self::META_LANGUAGE, true );
			if ( ! isset( $waits[ $language ] ) || $until < $waits[ $language ]['until'] ) {
				$waits[ $language ] = [
					'until'    => $until,
					'provider' => (string) get_post_meta( $id, self::META_HOLD_PROVIDER, true ),
				];
			}
		}

		return $waits;
	}

	/** The seconds a push waits after its nth failure. */
	private static function retry_wait( int $failures ): int {
		$wait   = self::RETRY_WAIT_SECONDS[ min( $failures, count( self::RETRY_WAIT_SECONDS ) ) - 1 ];
		$spread = intdiv( $wait * self::RETRY_JITTER_PERCENT, self::PERCENT );

		return $wait + random_int( -$spread, $spread );
	}

	/** The hold on one row: [ until, reason ], until 0 when it is not held. */
	public function row_hold( int $id ): array {
		$until = (int) get_post_meta( $id, self::META_HELD_UNTIL, true );

		return [
			'until'  => $until > $this->now() ? $until : 0,
			'reason' => $until > $this->now() ? (string) get_post_meta( $id, self::META_HOLD_REASON, true ) : '',
		];
	}

	/** Takes a row's hold off: on a claim, and wherever a row starts a fresh round of attempts. A row without one costs no write. */
	private function clear_hold( int $id ): void {
		if ( '' !== (string) get_post_meta( $id, self::META_HELD_UNTIL, true ) ) {
			delete_post_meta( $id, self::META_HELD_UNTIL );
			delete_post_meta( $id, self::META_HOLD_REASON );
			delete_post_meta( $id, self::META_HOLD_PROVIDER );
		}
	}

	/** Frees the rows whose own hold has ended, so a held row is one that carries a hold. */
	private function release_due_holds(): void {
		$due = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => self::DUE_HOLDS_BATCH,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded: only rows that failed or were handed back carry the key.
				'meta_query'     => [
					[
						'key'     => self::META_HELD_UNTIL,
						'value'   => $this->now() + 1,
						'compare' => '<',
						'type'    => 'NUMERIC',
					],
				],
			]
		);
		foreach ( $due as $id ) {
			$this->clear_hold( (int) $id );
		}
	}

	/**
	 * The earliest time waiting push work can go: the end of the nearest row
	 * hold, and the end of the background or spine hold while rows of that
	 * kind wait under it. Null when no push row waits for a time.
	 */
	public function next_push_due(): ?int {
		$times = [];
		$held  = ( new \WP_Query(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded: only rows that failed or were handed back carry the key.
				'meta_key'       => self::META_HELD_UNTIL,
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the same bounded set, narrowed to rows still waiting to be pushed.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
				],
			]
		) )->posts;
		if ( $held ) {
			$times[] = (int) get_post_meta( (int) $held[0], self::META_HELD_UNTIL, true );
		}
		$background = $this->background_hold_until();
		if ( $background > 0 && $this->has_waiting( Indexer::ENGINE_READ_PURPOSES ) ) {
			$times[] = $background;
		}
		$spine = $this->spine_hold()['until'];
		if ( $spine > 0 && $this->has_waiting( Indexer::SPINE_PURPOSE ) ) {
			$times[] = $spine;
		}

		return $times ? min( $times ) : null;
	}

	/**
	 * The earliest time a dead row may be tried again on its own: a row of a
	 * language the site translates, with automatic tries left and not given up
	 * as cold, that long after it died. One query selects exactly those rows,
	 * oldest first, so no number of other dead rows can hide one. Null when no
	 * dead row has a try left.
	 */
	public function next_dead_retry( int $max_attempts, int $backoff_seconds ): ?int {
		$language = $this->target_language_clause();
		if ( null === $language ) {
			return null;
		}

		$oldest = ( new \WP_Query(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row: the oldest of the dead rows that may still be retried.
				'meta_key'       => self::META_UPDATED_AT,
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded to one row by the query itself.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_DEAD,
					],
					[
						'relation' => 'OR',
						[
							'key'     => self::META_DEAD_RETRIES,
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => self::META_DEAD_RETRIES,
							'value'   => $max_attempts,
							'compare' => '<',
							'type'    => 'NUMERIC',
						],
					],
					[
						'relation' => 'OR',
						[
							'key'     => self::META_COLD_EXHAUSTED,
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => self::META_COLD_EXHAUSTED,
							'value'   => '1',
							'compare' => '!=',
						],
					],
					$language,
				],
			]
		) )->posts;

		return $oldest ? (int) get_post_meta( (int) $oldest[0], self::META_UPDATED_AT, true ) + $backoff_seconds : null;
	}

	private function has_waiting( string|array $purpose ): bool {
		return [] !== get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- stops at the first match.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
					[
						'key'     => self::META_PURPOSE,
						'value'   => (array) $purpose,
						'compare' => 'IN',
					],
				],
			]
		);
	}

	/** Where a row is: its page, its language, its address and place in the line. */
	public function row_identity( int $id ): array {
		return [
			'id'          => $id,
			'object_type' => (string) get_post_meta( $id, self::META_OBJECT_TYPE, true ),
			'object_id'   => (int) get_post_meta( $id, self::META_OBJECT_ID, true ),
			'language'    => (string) get_post_meta( $id, self::META_LANGUAGE, true ),
			'url'         => (string) get_post_meta( $id, self::META_URL, true ),
			'priority'    => (int) get_post_meta( $id, self::META_PRIORITY, true ),
		];
	}

	public function claim_rows( array $ids, ?string $stage = null ): array {
		$claimed = [];
		foreach ( array_map( 'intval', $ids ) as $post_id ) {
			if ( $this->is_held( $post_id ) || ! $this->take_pending_row( $post_id, $stage ) ) {
				continue;
			}
			$this->clear_hold( $post_id );

			update_post_meta( $post_id, self::META_CLAIMED_AT, $this->now() );
			$this->mark_started( (int) $post_id );

			$claimed[] = [
				'id'          => $post_id,
				'object_type' => (string) get_post_meta( $post_id, self::META_OBJECT_TYPE, true ),
				'object_id'   => (int) get_post_meta( $post_id, self::META_OBJECT_ID, true ),
				'url'         => TranslationUrl::rebase_to_home( (string) get_post_meta( $post_id, self::META_URL, true ) ),
				'page_title'  => $this->stored_title( $post_id ),
				'language'    => (string) get_post_meta( $post_id, self::META_LANGUAGE, true ),
				'stage'       => (string) get_post_meta( $post_id, self::META_STAGE, true ),
				'priority'    => (int) get_post_meta( $post_id, self::META_PRIORITY, true ),
				'payload'     => self::decode_payload( (string) get_post_field( 'post_content', $post_id ) ),
				'attempts'    => (int) get_post_meta( $post_id, self::META_ATTEMPTS, true ),
				'retranslate' => (int) get_post_meta( $post_id, self::META_RETRANSLATE, true ) > 0,
				'only_these'  => self::RETRANSLATE_ONLY_THESE === (int) get_post_meta( $post_id, self::META_RETRANSLATE, true ),
				'purpose'     => (string) get_post_meta( $post_id, self::META_PURPOSE, true ),
			];
		}

		return $claimed;
	}

	/** A push row of a kind of work the service has held back; reading a page for it is never held. */
	private function is_held( int $post_id ): bool {
		return self::STAGE_PUSH === (string) get_post_meta( $post_id, self::META_STAGE, true )
			&& ( in_array( (string) get_post_meta( $post_id, self::META_PURPOSE, true ), $this->held_purposes(), true ) || $this->row_hold( $post_id )['until'] > 0 );
	}

	/**
	 * Claim up to $limit pending rows of a stage. Stale claims (an extraction
	 * tab that closed, a crashed drain) are reclaimed first.
	 */
	public function claim_batch( string $stage, int $limit ): array {
		$this->reclaim_stale();

		$meta_query = [
			[
				'key'   => self::META_STATUS,
				'value' => self::STATUS_PENDING,
			],
			[
				'key'   => self::META_STAGE,
				'value' => $stage,
			],
		];
		$held = self::STAGE_PUSH === $stage ? $this->held_purposes() : [];
		if ( self::STAGE_PUSH === $stage ) {
			$this->release_due_holds();
			$meta_query[] = [
				'key'     => self::META_HELD_UNTIL,
				'compare' => 'NOT EXISTS',
			];
		}
		if ( $held ) {
			$meta_query[] = [
				'relation' => 'OR',
				[
					'key'     => self::META_PURPOSE,
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => self::META_PURPOSE,
					'value'   => $held,
					'compare' => 'NOT IN',
				],
			];
		}

		$candidates = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => max( 1, $limit ),
				'fields'         => 'ids',
				'meta_key'       => self::META_PRIORITY,
				'orderby'        => [
					'meta_value_num' => 'ASC',
					'ID'             => 'ASC',
				],
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded private queue, admin/cron context.
				'meta_query'     => $meta_query,
			]
		);

		$claimed = [];
		foreach ( $candidates as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! $this->take_pending_row( $post_id, $stage ) ) {
				continue;
			}

			update_post_meta( $post_id, self::META_CLAIMED_AT, $this->now() );
			$this->mark_started( (int) $post_id );

			$claimed[] = [
				'id'          => $post_id,
				'object_type' => (string) get_post_meta( $post_id, self::META_OBJECT_TYPE, true ),
				'object_id'   => (int) get_post_meta( $post_id, self::META_OBJECT_ID, true ),
				'url'         => TranslationUrl::rebase_to_home( (string) get_post_meta( $post_id, self::META_URL, true ) ),
				'page_title'  => $this->stored_title( $post_id ),
				'language'    => (string) get_post_meta( $post_id, self::META_LANGUAGE, true ),
				'stage'       => (string) get_post_meta( $post_id, self::META_STAGE, true ),
				'priority'    => (int) get_post_meta( $post_id, self::META_PRIORITY, true ),
				'payload'     => self::decode_payload( (string) get_post_field( 'post_content', $post_id ) ),
				'attempts'    => (int) get_post_meta( $post_id, self::META_ATTEMPTS, true ),
				'retranslate' => (int) get_post_meta( $post_id, self::META_RETRANSLATE, true ) > 0,
				'only_these'  => self::RETRANSLATE_ONLY_THESE === (int) get_post_meta( $post_id, self::META_RETRANSLATE, true ),
				'purpose'     => (string) get_post_meta( $post_id, self::META_PURPOSE, true ),
			];
		}

		return $claimed;
	}

	public function has_pending_spine(): bool {
		return 0 === $this->spine_hold()['until'] && (bool) get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded queue check after a drain.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
					[
						'key'   => self::META_PURPOSE,
						'value' => Indexer::SPINE_PURPOSE,
					],
					[
						'key'     => self::META_HELD_UNTIL,
						'compare' => 'NOT EXISTS',
					],
				],
			]
		);
	}

	/**
	 * Queued payloads are JSON that may carry text looking like markup; the
	 * content filters WordPress applies on save rewrite such text and break the
	 * JSON, so the payload is stored as base64 with a marker prefix, which no
	 * filter touches.
	 */
	private const PAYLOAD_PREFIX = 'b64:';

	private static function encode_payload( string $payload ): string {
		return self::PAYLOAD_PREFIX . base64_encode( $payload );
	}

	/** The page-languages translated since a time: push rows done and last updated after it. */
	public function done_push_rows_since( int $since ): int {
		return count(
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'private',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the dashboard's cost estimate, read on demand.
					'meta_query'     => [
						[
							'key'   => self::META_STATUS,
							'value' => self::STATUS_DONE,
						],
						[
							'key'   => self::META_STAGE,
							'value' => self::STAGE_PUSH,
						],
						[
							'key'     => self::META_UPDATED_AT,
							'value'   => $since,
							'compare' => '>=',
							'type'    => 'NUMERIC',
						],
					],
				]
			)
		);
	}

	/**
	 * Reads a stored payload; a row written before the encoding holds plain
	 * JSON and is returned as it is.
	 */
	public static function decode_payload( string $stored ): string {
		if ( 0 !== strpos( $stored, self::PAYLOAD_PREFIX ) ) {
			return $stored;
		}
		$decoded = base64_decode( substr( $stored, strlen( self::PAYLOAD_PREFIX ) ), true );

		return false === $decoded ? '' : $decoded;
	}

	public function store_payload( int $id, string $payload ): bool {
		if ( self::STATUS_CLAIMED !== $this->row_status( $id )
			|| self::STAGE_EXTRACT !== (string) get_post_meta( $id, self::META_STAGE, true ) ) {
			return false;
		}

		$updated = wp_update_post(
			[
				'ID'           => $id,
				'post_content' => wp_slash( self::encode_payload( $payload ) ),
			],
			true
		);
		if ( is_wp_error( $updated ) ) {
			return false;
		}

		if ( self::READ_LANGUAGE === (string) get_post_meta( $id, self::META_LANGUAGE, true ) ) {
			// A read row keeps its payload and rests in the read stage; the
			// fan-out copies it into per-language push rows later.
			update_post_meta( $id, self::META_STAGE, self::STAGE_READ );
			update_post_meta( $id, self::META_STATUS, self::STATUS_DONE );
			update_post_meta( $id, self::META_ATTEMPTS, 0 );
			$this->clear_hold( $id );
			update_post_meta( $id, self::META_FAIL_REASON, '' );
			update_post_meta( $id, self::META_UPDATED_AT, $this->now() );
			delete_post_meta( $id, self::META_CLAIMED_AT );

			return true;
		}

		update_post_meta( $id, self::META_STAGE, self::STAGE_PUSH );
		update_post_meta( $id, self::META_STATUS, self::STATUS_PENDING );
		update_post_meta( $id, self::META_ATTEMPTS, 0 );
		$this->clear_hold( $id );
		update_post_meta( $id, self::META_FAIL_REASON, '' );
		delete_post_meta( $id, self::META_CLAIMED_AT );
		if ( self::OPERATOR_READ === (string) get_post_meta( $id, self::META_TRANSLATE_ON_READ, true ) ) {
			delete_post_meta( $id, self::META_TRANSLATE_ON_READ );
		}

		return true;
	}

	/**
	 * Queue the site's pages for reading only, one row per page with
	 * no language. A page already read is read again: its row returns to the
	 * extract stage with its payload dropped.
	 */
	public function enqueue_read( array $rows ): int {
		$queued = 0;

		foreach ( $rows as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];
			$existing_id = $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );

			if ( null === $existing_id ) {
				$row['language'] = self::READ_LANGUAGE;
				$queued         += $this->enqueue( [ $row ] );
				continue;
			}

			if ( self::STATUS_CLAIMED === $this->row_status( $existing_id ) ) {
				continue;
			}

			update_post_meta( $existing_id, self::META_STAGE, self::STAGE_EXTRACT );
			update_post_meta( $existing_id, self::META_STATUS, self::STATUS_PENDING );
			update_post_meta( $existing_id, self::META_PRIORITY, (int) $row['priority'] );
			update_post_meta( $existing_id, self::META_ATTEMPTS, 0 );
			$this->clear_hold( $existing_id );
			update_post_meta( $existing_id, self::META_FAIL_REASON, '' );
			update_post_meta( $existing_id, self::META_URL, (string) $row['url'] );
			update_post_meta( $existing_id, self::META_PAGE_TITLE, (string) ( $row['page_title'] ?? '' ) );
			delete_post_meta( $existing_id, self::META_CLAIMED_AT );
			delete_post_meta( $existing_id, self::META_STARTED_AT );
			wp_update_post(
				[
					'ID'           => $existing_id,
					'post_content' => '',
				]
			);
			$queued++;
		}

		return $queued;
	}

	public function read_row_id( string $object_type, int $object_id ): ?int {
		return $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );
	}

	private static function engine_extract_meta( string|array $purpose ): array {
		return [
			[
				'key' => self::META_STAGE,
				'value' => self::STAGE_EXTRACT,
			],
			[
				'relation' => 'OR',
				[
					'key' => self::META_TRANSLATE_ON_READ,
					'value' => (array) $purpose,
					'compare' => 'IN',
				],
				[
					'key' => self::META_PURPOSE,
					'value' => (array) $purpose,
					'compare' => 'IN',
				],
			],
		];
	}

	public function engine_extracts( string|array $purpose, string|array $status, int $limit, array $exclude = [], ?int $object_id = null, bool $count = false, array $represented = [] ): \WP_Query {
		$meta_query   = self::engine_extract_meta( $purpose );
		$meta_query[] = [
			'key'     => self::META_STATUS,
			'value'   => (array) $status,
			'compare' => 'IN',
		];
		if ( $exclude ) {
			$meta_query[] = [
				'key' => self::META_OBJECT_ID,
				'value' => $exclude,
				'compare' => 'NOT IN',
			];
		}
		if ( null !== $object_id ) {
			$meta_query[] = [
				'key' => self::META_OBJECT_ID,
				'value' => $object_id,
			];
		}
		$oldest_claim = self::STATUS_CLAIMED === $status && null === $object_id;

		return new \WP_Query(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => $limit,
				'orderby'        => $oldest_claim ? [
					'meta_value_num' => 'ASC',
					'ID' => 'ASC',
				] : 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'post__not_in'   => $represented,
				'no_found_rows'  => ! $count || null !== $object_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow private-queue queries; only the oldest live claim is needed.
				'meta_key'       => $oldest_claim ? self::META_CLAIMED_AT : '',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => $meta_query,
			]
		);
	}

	public function claim_due( int $id ): int {
		$claimed_at = (int) get_post_meta( $id, self::META_CLAIMED_AT, true );

		return ( $claimed_at > 0 ? $claimed_at : $this->now() ) + self::STALE_CLAIM_SECONDS;
	}

	public function fail_engine_extract( int $id, array $entry ): void {
		if ( ! $this->set_status_if( $id, self::STATUS_PENDING, self::STATUS_DEAD, self::STAGE_EXTRACT ) ) {
			return;
		}

		update_post_meta( $id, self::META_ATTEMPTS, $entry['attempts'] );
		update_post_meta( $id, self::META_FAIL_REASON, $entry['reason'] );
		update_post_meta( $id, self::META_UPDATED_AT, $this->now() );
	}

	/** The finished read row of a page, with its items; null while it is missing or not yet read. */
	public function finished_read_row( string $object_type, int $object_id ): ?array {
		$id = $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );

		return null !== $id && $this->is_finished_read_row( $id ) ? $this->read_row( $id ) : null;
	}

	/** Where a page's read row is: none, pending (waiting to be claimed), claimed, read (extraction stored) or dead. */
	public function read_state( string $object_type, int $object_id ): string {
		$id = $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );
		if ( null === $id ) {
			return 'none';
		}
		if ( $this->is_finished_read_row( $id ) ) {
			return 'read';
		}

		$status = $this->row_status( $id );

		return self::STATUS_DEAD === $status ? 'dead' : ( self::STATUS_CLAIMED === $status ? 'claimed' : 'pending' );
	}

	public function live_push_rows( string $purpose ): int {
		$query = new \WP_Query(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one count over the private queue.
				'meta_query'     => [
					[
						'key'     => self::META_STATUS,
						'value'   => [ self::STATUS_PENDING, self::STATUS_CLAIMED ],
						'compare' => 'IN',
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
					[
						'key'   => self::META_PURPOSE,
						'value' => $purpose,
					],
				],
			]
		);

		return (int) $query->found_posts;
	}

	public function other_work_pending( string $purpose ): bool {
		$push = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- stops at the first match.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
					[
						'relation' => 'OR',
						[
							'key'     => self::META_PURPOSE,
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => self::META_PURPOSE,
							'value'   => $purpose,
							'compare' => '!=',
						],
					],
				],
			]
		);

		return [] !== $push || [] !== $this->engine_extracts( Indexer::BACKGROUND_PURPOSE, self::STATUS_PENDING, 1 )->posts;
	}

	public function rows_by_keys( array $keys ): array {
		global $wpdb;

		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		if ( ! $keys ) {
			return [];
		}
		$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$args = array_merge( [ self::META_STATUS, self::META_STAGE, self::META_UPDATED_AT, self::POST_TYPE ], $keys );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_name, p.post_status, st.meta_value AS status, sg.meta_value AS stage, up.meta_value AS updated_at FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s LEFT JOIN {$wpdb->postmeta} sg ON sg.post_id = p.ID AND sg.meta_key = %s LEFT JOIN {$wpdb->postmeta} up ON up.post_id = p.ID AND up.meta_key = %s WHERE p.post_type = %s AND p.post_name IN ( {$in} ) ORDER BY p.ID ASC", $args ), ARRAY_A );

		$rows = [];
		foreach ( $found as $row ) {
			$key = (string) $row['post_name'];
			if ( isset( $rows[ $key ] ) || ! in_array( (string) $row['post_status'], self::row_statuses( true ), true ) ) {
				continue;
			}
			$rows[ $key ] = [
				'id'          => (int) $row['ID'],
				'post_status' => (string) $row['post_status'],
				'status'      => (string) $row['status'],
				'stage'       => (string) $row['stage'],
				'updated_at'  => (int) $row['updated_at'],
			];
		}

		return $rows;
	}

	/**
	 * One meta value of the rows named by $keys, read in chunks so the IN list stays bounded.
	 *
	 * @param string[] $keys     Row keys (see row_key()).
	 * @param string   $meta_key The meta to read.
	 * @return array<string,string> Row key => value, for the rows that carry the meta.
	 */
	public function meta_by_keys( array $keys, string $meta_key ): array {
		global $wpdb;

		$values = [];
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $keys ) ) ), self::KEY_CHUNK ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// The clause holds only placeholders.
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
			$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.post_name, m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_name IN ( {$in} )", array_merge( [ $meta_key, self::POST_TYPE ], $chunk ) ), ARRAY_A );
			foreach ( $found as $row ) {
				$values[ (string) $row['post_name'] ] = (string) $row['meta_value'];
			}
		}

		return $values;
	}

	/**
	 * Per language, how many published page-languages were judged and how many of
	 * those are withdrawn for the page as it is now, recorded at or after $since.
	 *
	 * @param string $judged_meta    Meta present on every judged row.
	 * @param string $withdrawn_meta Meta present on withdrawn rows, "modified|at|rule".
	 * @param int    $since          Earliest withdrawal that counts.
	 * @return array<string, array{judged: int, withdrawn: int}>
	 */
	public function judged_by_language( string $judged_meta, string $withdrawn_meta, int $since ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.meta_value AS language, COUNT(*) AS judged, SUM( w.meta_value IS NOT NULL AND SUBSTRING_INDEX( w.meta_value, '|', 1 ) = src.post_modified_gmt AND CAST( SUBSTRING_INDEX( SUBSTRING_INDEX( w.meta_value, '|', 2 ), '|', -1 ) AS UNSIGNED ) >= %d ) AS withdrawn FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = %s JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s JOIN {$wpdb->posts} src ON src.ID = o.meta_value AND src.post_status = 'publish' LEFT JOIN {$wpdb->postmeta} w ON w.post_id = p.ID AND w.meta_key = %s WHERE p.post_type = %s GROUP BY l.meta_value",
				$since,
				$judged_meta,
				self::META_LANGUAGE,
				self::META_OBJECT_ID,
				$withdrawn_meta,
				self::POST_TYPE
			),
			ARRAY_A
		);
		$counts = [];
		foreach ( $found as $row ) {
			$counts[ (string) $row['language'] ] = [
				'judged'    => (int) $row['judged'],
				'withdrawn' => (int) $row['withdrawn'],
			];
		}

		return $counts;
	}

	public function insert_rows( array $rows ): int {
		global $wpdb;

		if ( ! $rows ) {
			return 0;
		}
		$now      = current_time( 'mysql' );
		$now_gmt  = current_time( 'mysql', true );
		$values   = [];
		$args     = [];
		$by_key   = [];
		foreach ( $rows as $row ) {
			$key            = self::row_key( (string) $row['object_type'], (int) $row['object_id'], (string) $row['language'] );
			$by_key[ $key ] = $row;
			$values[]       = '( 0, %s, %s, %s, %s, \'\', \'private\', \'closed\', \'closed\', %s, \'\', \'\', %s, %s, \'\', %s )';
			array_push(
				$args,
				$now,
				$now_gmt,
				isset( $row['payload'] ) ? self::encode_payload( (string) $row['payload'] ) : '',
				$row['object_type'] . ':' . $row['object_id'] . ':' . $row['language'],
				$key,
				$now,
				$now_gmt,
				self::POST_TYPE
			);
		}
		// The statement holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_type ) VALUES " . implode( ', ', $values ), $args ) );

		$keys = array_keys( $by_key );
		$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$ids  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = %s AND post_name IN ( {$in} ) ORDER BY ID DESC", array_merge( [ self::POST_TYPE ], $keys ) ), ARRAY_A );

		$meta    = [];
		$args    = [];
		$written = [];
		foreach ( $ids as $found ) {
			$key = (string) $found['post_name'];
			if ( isset( $written[ $key ] ) || ! isset( $by_key[ $key ] ) ) {
				continue;
			}
			$written[ $key ] = (int) $found['ID'];
			$row             = $by_key[ $key ];
			$fields          = [
				self::META_OBJECT_TYPE => (string) $row['object_type'],
				self::META_OBJECT_ID   => (int) $row['object_id'],
				self::META_URL         => (string) $row['url'],
				self::META_PAGE_TITLE  => (string) $row['page_title'],
				self::META_LANGUAGE    => (string) $row['language'],
				self::META_STAGE       => (string) $row['stage'],
				self::META_STATUS      => self::STATUS_PENDING,
				self::META_PRIORITY    => (int) $row['priority'],
				self::META_ATTEMPTS    => 0,
				self::META_FAIL_REASON => '',
				self::META_RETRANSLATE => 0,
			] + ( '' !== (string) ( $row['purpose'] ?? '' ) ? [ self::META_PURPOSE => (string) $row['purpose'] ] : [] )
				+ ( '' !== (string) ( $row['translate_on_read'] ?? '' ) ? [ self::META_TRANSLATE_ON_READ => (string) $row['translate_on_read'] ] : [] );
			foreach ( $fields as $name => $value ) {
				$meta[] = '( %d, %s, %s )';
				array_push( $args, (int) $found['ID'], (string) $name, (string) $value );
			}
		}
		if ( $meta ) {
			// The statement holds only placeholders.
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES " . implode( ', ', $meta ), $args ) );
		}
		self::forget_cached_rows( array_values( $written ) );

		return count( $written );
	}

	public function reread_rows( array $ids, string $purpose ): void {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$reset = [
			self::META_STAGE       => self::STAGE_EXTRACT,
			self::META_STATUS      => self::STATUS_PENDING,
			self::META_ATTEMPTS    => '0',
			self::META_FAIL_REASON => '',
		];
		foreach ( $reset as $name => $value ) {
			// The clause holds only placeholders.
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id IN ( {$in} )", array_merge( [ $value, $name ], $ids ) ) );
		}
		$gone = [ self::META_CLAIMED_AT, self::META_STARTED_AT, self::META_HELD_UNTIL, self::META_HOLD_REASON, self::META_TRANSLATE_ON_READ ];
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s, %s, %s, %s ) AND post_id IN ( {$in} )", array_merge( $gone, $ids ) ) );
		$values = implode( ', ', array_fill( 0, count( $ids ), '( %d, %s, %s )' ) );
		$args   = [];
		foreach ( $ids as $id ) {
			array_push( $args, $id, self::META_TRANSLATE_ON_READ, $purpose );
		}
		// The statement holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES {$values}", $args ) );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = '', post_status = 'private' WHERE post_type = %s AND ID IN ( {$in} )", array_merge( [ self::POST_TYPE ], $ids ) ) );
		self::forget_cached_rows( $ids );
	}

	public function delete_rows( array $ids ): void {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( {$in} )", $ids ) );
		// The clause holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE post_type = %s AND ID IN ( {$in} )", array_merge( [ self::POST_TYPE ], $ids ) ) );
		self::forget_cached_rows( $ids );
	}

	public function read_row_by_id( int $id ): array {
		return $this->read_row( $id );
	}

	public function has_read_row( string $object_type, int $object_id ): bool {
		return null !== $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );
	}

	/**
	 * The pages read so far, with their extracted items.
	 *
	 * @return array<int, array{id:int,object_type:string,object_id:int,url:string,page_title:string,priority:int,items:array}>
	 */
	public function read_rows( int $limit = 0 ): array {
		$rows = [];

		foreach ( $this->read_row_ids( $limit ) as $post_id ) {
			if ( $limit > 0 && count( $rows ) >= $limit ) {
				break;
			}
			if ( $this->is_finished_read_row( $post_id ) ) {
				$rows[] = $this->read_row( $post_id );
			}
		}

		return $rows;
	}

	public function finished_read_rows_after( int $cursor, int $limit ): array {
		$after = static function ( $where, $query = null ) use ( $cursor ): string {
			global $wpdb;

			return (string) $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", max( 0, $cursor ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name; the id is a placeholder.
		};

		add_filter( 'posts_where', $after, 10, 2 );
		try {
			$ids = array_map(
				'intval',
				get_posts(
					[
						'post_type'            => self::POST_TYPE,
						'post_status'          => self::row_statuses( false ),
						'posts_per_page'       => max( 1, $limit ),
						'orderby'              => 'ID',
						'order'                => 'ASC',
						'fields'               => 'ids',
						'no_found_rows'        => true,
						'suppress_filters'     => false,
						'translatewp_after_id' => max( 0, $cursor ),
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- picks the finished read rows out of the private queue.
						'meta_query'           => [
							[
								'key'   => self::META_LANGUAGE,
								'value' => self::READ_LANGUAGE,
							],
							[
								'key'   => self::META_STAGE,
								'value' => self::STAGE_READ,
							],
							[
								'key'   => self::META_STATUS,
								'value' => self::STATUS_DONE,
							],
						],
					]
				)
			);
		} finally {
			remove_filter( 'posts_where', $after, 10 );
		}

		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return array_map( fn ( int $post_id ): array => $this->read_row( $post_id ), $ids );
	}

	public function read_rows_with_meta_after( string $meta_key, int $cursor, int $limit ): array {
		$ids = $this->ids_after(
			$cursor,
			$limit,
			[
				[
					'key'     => $meta_key,
					'compare' => 'EXISTS',
				],
			]
		);

		return array_map( fn ( int $post_id ): array => $this->read_row( $post_id ) + [ 'meta' => get_post_meta( $post_id, $meta_key, true ) ], $ids );
	}

	public function open_refresh_pushes( string $plan_id, int $sample ): array {
		$open = 0;
		$jobs = [];
		foreach (
			$this->ids_after(
				0,
				-1,
				[
					[
						'key'   => self::META_REFRESH_PLAN,
						'value' => $plan_id,
					],
				]
			) as $id
		) {
			$status = $this->row_status( $id );
			if ( self::STATUS_PENDING === $status || self::STATUS_CLAIMED === $status ) {
				++$open;
			} elseif ( '' !== $this->job_id( $id ) ) {
				++$open;
				if ( count( $jobs ) < $sample ) {
					$jobs[] = $id;
				}
			}
		}

		return [ $open, $jobs ];
	}

	public function forget_refresh_pushes(): void {
		delete_post_meta_by_key( self::META_REFRESH_PLAN );
	}

	private function ids_after( int $cursor, int $limit, array $meta_query ): array {
		$after = static function ( $where ) use ( $cursor ): string {
			global $wpdb;

			return (string) $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", max( 0, $cursor ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name; the id is a placeholder.
		};

		add_filter( 'posts_where', $after, 10, 1 );
		try {
			$ids = array_map(
				'intval',
				get_posts(
					[
						'post_type'            => self::POST_TYPE,
						'post_status'          => self::row_statuses( false ),
						'posts_per_page'       => $limit,
						'orderby'              => 'ID',
						'order'                => 'ASC',
						'fields'               => 'ids',
						'no_found_rows'        => true,
						'suppress_filters'     => false,
						'translatewp_after_id' => max( 0, $cursor ),
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- picks the rows a refresh marked out of the private queue.
						'meta_query'           => $meta_query,
					]
				)
			);
		} finally {
			remove_filter( 'posts_where', $after, 10 );
		}

		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return $ids;
	}

	/**
	 * The rows to look through for finished read rows. With a limit, only the
	 * finished read rows are selected, that many of them, so the rest of the
	 * queue is neither loaded nor decoded.
	 */
	private function read_row_ids( int $limit ): array {
		if ( $limit < 1 || null !== $this->snapshot ) {
			return $this->row_ids();
		}

		$ids = array_map(
			'intval',
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::row_statuses( false ),
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- picks the finished read rows out of the private queue.
					'meta_query'     => [
						[
							'key'   => self::META_LANGUAGE,
							'value' => self::READ_LANGUAGE,
						],
						[
							'key'   => self::META_STAGE,
							'value' => self::STAGE_READ,
						],
						[
							'key'   => self::META_STATUS,
							'value' => self::STATUS_DONE,
						],
					],
				]
			)
		);
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return $ids;
	}

	/**
	 * Rewarm path for a site that was read: the changed page is
	 * read again, once, while its translated rows keep serving and stay done;
	 * the new reading is translated when it lands. Returns null when the page
	 * has no read row, false when the page was read at or after $modified_at
	 * (its last save), and true when a new reading is queued or already under
	 * way.
	 */
	public function reread_for_rewarm( string $object_type, int $object_id, string $url, string $page_title, int $modified_at, string $purpose = '', bool $only_finished = false ): ?bool {
		$read_id = $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );
		if ( null === $read_id ) {
			return null;
		}

		if ( $only_finished && ( $modified_at <= 0 || ! $this->is_finished_read_row( $read_id ) ) ) {
			return false;
		}

		if ( $this->is_finished_read_row( $read_id ) && $modified_at > 0
			&& (int) get_post_meta( $read_id, self::META_UPDATED_AT, true ) >= $modified_at ) {
			return false;
		}

		if ( $this->is_finished_read_row( $read_id ) || self::STATUS_DEAD === $this->row_status( $read_id ) ) {
			$this->enqueue_read(
				[
					[
						'object_type' => $object_type,
						'object_id'   => $object_id,
						'url'         => $url,
						'page_title'  => $page_title,
						'priority'    => (int) get_post_meta( $read_id, self::META_PRIORITY, true ),
					],
				]
			);
		}

		// The mark says what the translation that follows the reading is for.
		update_post_meta( $read_id, self::META_TRANSLATE_ON_READ, '' === $purpose ? self::TRANSLATE_ON_READ_ASKED : $purpose );

		return true;
	}

	/**
	 * Gives $purpose to pending re-reads that carry no purpose and were queued
	 * at or before $queued_before, at most $limit of them; returns how many.
	 */
	public function adopt_asked_rereads( string $purpose, int $queued_before, int $limit ): int {
		$query = new \WP_Query(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 50,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- narrow private-queue query.
				'meta_query'     => [
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_EXTRACT,
					],
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_TRANSLATE_ON_READ,
						'value' => self::TRANSLATE_ON_READ_ASKED,
					],
				],
			]
		);

		$adopted = 0;
		foreach ( $query->posts as $id ) {
			if ( $adopted >= $limit ) {
				break;
			}
			$queued = strtotime( (string) get_post_field( 'post_modified_gmt', (int) $id ) . ' UTC' );
			if ( false === $queued || $queued > $queued_before ) {
				continue;
			}
			update_post_meta( (int) $id, self::META_TRANSLATE_ON_READ, $purpose );
			++$adopted;
		}

		return $adopted;
	}

	/**
	 * The read row just finished reading when its page was queued by a
	 * rewarm, with the rewarm mark cleared and the purpose it was made for
	 * (empty when somebody asked); null for any other row.
	 */
	public function take_translate_on_read( int $id ): ?array {
		$mark = (string) get_post_meta( $id, self::META_TRANSLATE_ON_READ, true );
		if ( '' === $mark || self::STATUS_DONE !== $this->row_status( $id ) ) {
			return null;
		}

		delete_post_meta( $id, self::META_TRANSLATE_ON_READ );

		return $this->is_finished_read_row( $id )
			? $this->read_row( $id ) + [ 'purpose' => self::TRANSLATE_ON_READ_ASKED === $mark ? '' : $mark ]
			: null;
	}

	/**
	 * The source segments last read from one page, every text of the page
	 * with the site's header and footer included. Empty when the page was
	 * never read or its reading is not finished.
	 */
	public function read_items( string $object_type, int $object_id ): array {
		$row_id = $this->find_row( $object_type, $object_id, self::READ_LANGUAGE );
		if ( null === $row_id || ! $this->is_finished_read_row( $row_id ) ) {
			return [];
		}

		return $this->read_row( $row_id )['items'];
	}

	private function is_finished_read_row( int $post_id ): bool {
		return self::READ_LANGUAGE === (string) $this->meta( $post_id, self::META_LANGUAGE )
			&& self::STAGE_READ === (string) $this->meta( $post_id, self::META_STAGE )
			&& self::STATUS_DONE === $this->row_status( $post_id );
	}

	private function read_row( int $post_id ): array {
		$items = $this->read_payload( $post_id );

		return [
			'id'          => $post_id,
			'object_type' => (string) $this->meta( $post_id, self::META_OBJECT_TYPE ),
			'object_id'   => (int) $this->meta( $post_id, self::META_OBJECT_ID ),
			'url'         => TranslationUrl::rebase_to_home( (string) $this->meta( $post_id, self::META_URL ) ),
			'page_title'  => $this->stored_title( $post_id ),
			'priority'    => (int) $this->meta( $post_id, self::META_PRIORITY ),
			'items'       => is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : [],
		];
	}

	/**
	 * How many read pages were saved after they were read, using the same
	 * comparison as the rewarm path (a read at or after the last save is
	 * up to date). Read-only: no row is touched and no page is re-read.
	 */
	public function changed_since_read_count(): int {
		$changed = 0;

		foreach ( $this->row_ids() as $post_id ) {
			if ( ! $this->is_finished_read_row( $post_id ) ) {
				continue;
			}

			$object_id  = (int) $this->meta( $post_id, self::META_OBJECT_ID );
			$updated_at = (int) $this->meta( $post_id, self::META_UPDATED_AT );
			if ( $object_id < 1 || $updated_at < 1 ) {
				continue;
			}

			$modified_at = $this->object_modified_at( $object_id );
			if ( $modified_at > $updated_at ) {
				$changed++;
			}
		}

		return $changed;
	}

	/**
	 * Re-read only the pages saved since they were read, reusing the rewarm
	 * path: each changed page is read again once and its new reading is
	 * translated when it lands. Returns how many pages were queued.
	 */
	public function reread_changed(): int {
		$requeued = 0;

		foreach ( $this->read_rows() as $row ) {
			$object_id   = (int) $row['object_id'];
			$modified_at = $this->object_modified_at( $object_id );
			if ( $object_id < 1 || $modified_at < 1 ) {
				continue;
			}

			$result = $this->reread_for_rewarm(
				(string) $row['object_type'],
				$object_id,
				(string) $row['url'],
				(string) $row['page_title'],
				$modified_at
			);
			if ( true === $result ) {
				$requeued++;
			}
		}

		return $requeued;
	}

	/** The object's last save as a Unix timestamp, 0 when unknown. */
	private function object_modified_at( int $object_id ): int {
		$modified_gmt = (string) get_post_field( 'post_modified_gmt', $object_id );
		if ( '' === $modified_gmt || 0 === strpos( $modified_gmt, '0000-00-00' ) ) {
			return 0;
		}

		$modified = strtotime( $modified_gmt . ' UTC' );

		return false !== $modified && $modified > 0 ? $modified : 0;
	}

	/**
	 * How the reading stands: pages read, pages still to read, pages
	 * that could not be read, and the segments found so far.
	 */
	public function read_counts(): array {
		$counts = [
			'pages'    => 0,
			'pending'  => 0,
			'failed'   => 0,
			'segments' => 0,
		];

		foreach ( $this->row_ids() as $post_id ) {
			if ( self::READ_LANGUAGE !== (string) $this->meta( $post_id, self::META_LANGUAGE ) ) {
				continue;
			}

			$status = $this->row_status( $post_id );
			if ( self::STATUS_DEAD === $status ) {
				$counts['failed']++;
			} elseif ( self::STATUS_DONE === $status ) {
				$counts['pages']++;
				$items              = $this->read_payload( $post_id );
				$counts['segments'] += is_array( $items ) ? count( $items ) : 0;
			} else {
				$counts['pending']++;
			}
		}

		return $counts;
	}

	/**
	 * The page-level progress of a running read: how many pages the read
	 * covers, how many are done, and the page being read right now (the first
	 * claimed read row; the newest finished row when nothing is claimed, so
	 * the line never names a stale page once the last claim completes).
	 */
	public function read_scan_progress(): array {
		$total = 0;
		$done  = 0;
		$claimed_row = null;
		$last_done   = null;

		foreach ( $this->row_ids() as $post_id ) {
			if ( self::READ_LANGUAGE !== (string) $this->meta( $post_id, self::META_LANGUAGE ) ) {
				continue;
			}

			$status = $this->row_status( $post_id );
			if ( self::STATUS_DEAD === $status || self::STATUS_DONE === $status ) {
				if ( self::STATUS_DONE === $status ) {
					$done++;
					if ( null === $last_done || $post_id > $last_done ) {
						$last_done = $post_id;
					}
				}
				continue;
			}

			$total++;
			if ( null === $claimed_row && self::STATUS_CLAIMED === $status ) {
				$claimed_row = $post_id;
			}
		}

		$current_id = $claimed_row ?? $last_done;
		$current    = null;
		if ( null !== $current_id ) {
			$title = $this->stored_title( $current_id );
			$path  = (string) wp_parse_url( TranslationUrl::rebase_to_home( (string) $this->meta( $current_id, self::META_URL ) ), PHP_URL_PATH );
			if ( '' === $title ) {
				$object_id = (int) $this->meta( $current_id, self::META_OBJECT_ID );
				if ( $object_id > 0 ) {
					$title = PlainText::title( $object_id );
				}
			}
			$current = [
				'title' => $title,
				'path'  => false !== $path ? (string) $path : '',
			];
		}

		return [
			'pages_total' => $total + $done,
			'pages_done'  => $done,
			'current_page' => $current,
		];
	}

	/**
	 * Whether a live push row (pending, claimed or finished) exists for the
	 * page and language.
	 */
	public function has_live_row( string $object_type, int $object_id, string $language ): bool {
		$existing_id = $this->find_row( $object_type, $object_id, $language );
		if ( null === $existing_id ) {
			return false;
		}

		return self::STATUS_DEAD !== $this->row_status( $existing_id );
	}

	/**
	 * Accumulate one extraction batch on a claimed row. A non-final batch is
	 * buffered on the row so a page with more items than a single submit-extract
	 * request allows can be sent in several batches; the final batch stores the
	 * whole payload and advances the row to the push stage. An empty final batch
	 * with nothing buffered completes the row as a finished, translation-free
	 * page.
	 */
	public function append_extraction( int $id, array $items, bool $is_final ): bool {
		if ( self::STATUS_CLAIMED !== $this->row_status( $id )
			|| self::STAGE_EXTRACT !== (string) get_post_meta( $id, self::META_STAGE, true ) ) {
			return false;
		}

		$buffered = json_decode( self::decode_payload( (string) get_post_field( 'post_content', $id ) ), true );
		$buffered = is_array( $buffered ) ? $buffered : [];
		$merged   = array_merge( $buffered, array_values( $items ) );

		if ( $is_final ) {
			if ( ! $merged ) {
				return $this->complete( $id );
			}

			return $this->store_payload( $id, (string) wp_json_encode( array_values( $merged ) ) );
		}

		$stored = wp_update_post(
			[
				'ID'           => $id,
				'post_content' => wp_slash( self::encode_payload( (string) wp_json_encode( array_values( $merged ) ) ) ),
			],
			true
		);
		if ( is_wp_error( $stored ) ) {
			return false;
		}

		// Keep the claim fresh so a multi-batch upload is not reclaimed as stale
		// between batches.
		update_post_meta( $id, self::META_CLAIMED_AT, $this->now() );

		return true;
	}

	public function complete( int $id ): bool {
		if ( self::STATUS_CLAIMED !== $this->row_status( $id ) ) {
			return false;
		}

		update_post_meta( $id, self::META_STATUS, self::STATUS_DONE );
		update_post_meta( $id, self::META_FAIL_REASON, '' );
		update_post_meta( $id, self::META_UPDATED_AT, $this->now() );
		delete_post_meta( $id, self::META_TRANSLATED_AT );
		update_post_meta( $id, self::META_LEXICON_VERSION, CacheVersions::lexicon_version() );
		update_post_meta( $id, self::META_LOCALIZER_VERSION, CacheVersions::localizer_version() );
		delete_post_meta( $id, self::META_RETRANSLATE );
		$this->forget_purpose( $id );
		delete_post_meta( $id, self::META_CLAIMED_AT );
		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => '',
			]
		);

		return true;
	}

	/**
	 * Finished rows translated under an older lexicon or localizer version than
	 * the site holds now, in the shape enqueue_retranslate() takes.
	 *
	 * @param string $group STALE_GROUP_LEXICON or STALE_GROUP_LOCALIZER.
	 */
	public function stale_rows( string $group, bool $with_archived = false ): array {
		$meta_key = self::STALE_GROUP_LOCALIZER === $group ? self::META_LOCALIZER_VERSION : self::META_LEXICON_VERSION;
		$current  = self::STALE_GROUP_LOCALIZER === $group ? CacheVersions::localizer_version() : CacheVersions::lexicon_version();
		$rows     = [];

		foreach ( $this->all_row_ids( $with_archived ) as $post_id ) {
			if ( self::STATUS_DONE !== $this->row_status( $post_id ) || ! $this->is_target_row( $post_id ) ) {
				continue;
			}
			if ( (int) get_post_meta( $post_id, $meta_key, true ) >= $current ) {
				continue;
			}

			$rows[] = [
				'object_type' => (string) get_post_meta( $post_id, self::META_OBJECT_TYPE, true ),
				'object_id'   => (int) get_post_meta( $post_id, self::META_OBJECT_ID, true ),
				'url'         => TranslationUrl::rebase_to_home( (string) get_post_meta( $post_id, self::META_URL, true ) ),
				'page_title'  => $this->stored_title( $post_id ),
				'language'    => (string) get_post_meta( $post_id, self::META_LANGUAGE, true ),
				'priority'    => 0,
			];
		}

		return $rows;
	}

	/**
	 * How many finished pages per language wait for a retranslation in each
	 * group: [ 'lexicon' => [ 'de' => 3 ], 'localizer' => [] ].
	 */
	public function stale_counts(): array {
		$counts = [
			self::STALE_GROUP_LEXICON   => [],
			self::STALE_GROUP_LOCALIZER => [],
		];

		foreach ( array_keys( $counts ) as $group ) {
			foreach ( $this->stale_rows( $group ) as $row ) {
				$language = $row['language'];
				$counts[ $group ][ $language ] = ( $counts[ $group ][ $language ] ?? 0 ) + 1;
			}
		}

		return $counts;
	}

	/**
	 * Return an unprocessed claimed row to the queue without charging an
	 * attempt (used when a drain runs out of its time budget).
	 */
	public function release( int $id ): bool {
		if ( self::STATUS_CLAIMED !== $this->row_status( $id ) ) {
			return false;
		}

		update_post_meta( $id, self::META_STATUS, self::STATUS_PENDING );
		delete_post_meta( $id, self::META_CLAIMED_AT );

		return true;
	}

	/**
	 * Record a failure: retry (back to pending) until the attempt cap, then
	 * dead-letter with the reason kept for the ops log.
	 */
	public function fail( int $id, string $reason ): bool {
		if ( self::STATUS_CLAIMED !== $this->row_status( $id ) ) {
			return false;
		}

		$attempts = (int) get_post_meta( $id, self::META_ATTEMPTS, true ) + 1;
		$dead     = $attempts >= self::MAX_ATTEMPTS;

		update_post_meta( $id, self::META_ATTEMPTS, $attempts );
		update_post_meta( $id, self::META_STATUS, $dead ? self::STATUS_DEAD : self::STATUS_PENDING );
		update_post_meta( $id, self::META_FAIL_REASON, substr( $reason, 0, 255 ) );
		update_post_meta( $id, self::META_UPDATED_AT, $this->now() );
		delete_post_meta( $id, self::META_CLAIMED_AT );
		// A push that failed is not tried again at once: the rows behind it go first, and a short outage does not spend every attempt.
		if ( ! $dead && self::STAGE_PUSH === (string) get_post_meta( $id, self::META_STAGE, true ) ) {
			update_post_meta( $id, self::META_HELD_UNTIL, $this->now() + self::retry_wait( $attempts ) );
			update_post_meta( $id, self::META_HOLD_REASON, self::RETRY_REASON );
		}

		return true;
	}

	/**
	 * Dead-lettered rows, optionally scoped to one language, each with the page
	 * url and the stored failure reason for the Indexing tab.
	 */
	/**
	 * Rows of the site's own language or of a language no longer in the
	 * list stay in the queue but are not worked on, listed or retried.
	 */
	private function is_target_row( int $post_id ): bool {
		return self::is_target_row_language( (string) $this->meta( $post_id, self::META_LANGUAGE ) );
	}

	public static function is_target_row_language( string $language ): bool {
		if ( self::READ_LANGUAGE === $language ) {
			return false;
		}
		// Until setup names the languages there is nothing to hide; once it has,
		// an empty list means no translation language at all.
		if ( ! TranslationProxySettings::active_lookup_languages() && 'done' !== (string) Options::get( 'setup.step', '' ) ) {
			return true;
		}
		return TranslationProxySettings::is_target_language( $language );
	}

	public function failed_items( ?string $language = null ): array {
		$items = [];

		foreach ( $this->row_ids() as $post_id ) {
			if ( self::STATUS_DEAD !== $this->row_status( $post_id ) || ! $this->is_target_row( $post_id ) ) {
				continue;
			}

			$row_language = (string) $this->meta( $post_id, self::META_LANGUAGE );
			if ( null !== $language && $row_language !== $language ) {
				continue;
			}

			$items[] = [
				'id'          => (int) $post_id,
				'language'    => $row_language,
				'url'         => TranslationUrl::rebase_to_home( (string) $this->meta( $post_id, self::META_URL ) ),
				'object_type' => (string) $this->meta( $post_id, self::META_OBJECT_TYPE ),
				'object_id'   => (int) $this->meta( $post_id, self::META_OBJECT_ID ),
				'reason'      => (string) $this->meta( $post_id, self::META_FAIL_REASON ),
				'attempts'    => (int) $this->meta( $post_id, self::META_ATTEMPTS ),
			];
		}

		return $items;
	}

	/**
	 * Re-queue dead rows with the attempt count and failure reason reset. A
	 * row that still holds its extracted payload goes back to the push stage
	 * with that payload, so the drain resends it; a row without a payload
	 * goes back to the extract stage. Returns how many were revived.
	 */
	public function retry_failed( ?string $language = null ): int {
		$revived = 0;

		foreach ( $this->all_row_ids() as $post_id ) {
			if ( self::STATUS_DEAD !== $this->row_status( $post_id ) || ! $this->is_target_row( $post_id ) ) {
				continue;
			}

			if ( null !== $language && (string) get_post_meta( $post_id, self::META_LANGUAGE, true ) !== $language ) {
				continue;
			}

			$this->revive_row( $post_id );
			if ( self::STAGE_EXTRACT === (string) get_post_meta( $post_id, self::META_STAGE, true ) ) {
				update_post_meta( $post_id, self::META_TRANSLATE_ON_READ, self::OPERATOR_READ );
			}
			$revived++;
		}

		return $revived;
	}

	/**
	 * Gives rows that died under 1.1.x after the warm-cache retries one fresh
	 * try, once per site, a batch per call: they wait for "Retry failed"
	 * otherwise. Returns how many were revived. The purpose is the one pages
	 * revived on their own carry (Indexer::automatic_purpose()).
	 */
	/**
	 * Gives rows that were saved with a translated address (a language folder
	 * in front of the page's path) the page's own address again, and reads such
	 * a page again. Walks the rows once, $limit at a time; returns how many it repaired.
	 */
	public function repair_translated_addresses( int $limit = 100, string $purpose = '' ): int {
		$cursor = get_option( self::SOURCE_ADDRESS_CURSOR_OPTION, 0 );
		$folders = LanguageUrl::folders();
		if ( 'done' === $cursor || ! $folders ) {
			return 0;
		}

		global $wpdb;
		$home   = trailingslashit( home_url() );
		$likes  = array_map( static fn ( string $folder ): string => $wpdb->esc_like( $home . $folder . '/' ) . '%', $folders );
		$where  = implode( ' OR ', array_fill( 0, count( $likes ), 'address.meta_value LIKE %s' ) );
		$wpdb->last_error = '';
		$ids              = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and one placeholder per folder.
					"SELECT address.post_id FROM {$wpdb->postmeta} address JOIN {$wpdb->posts} item ON item.ID = address.post_id AND item.post_type = %s WHERE address.meta_key = %s AND address.post_id > %d AND ( {$where} ) ORDER BY address.post_id ASC LIMIT %d",
					array_merge( [ self::POST_TYPE, self::META_URL, (int) $cursor ], $likes, [ $limit ] )
				)
			)
		);

		if ( '' !== $wpdb->last_error ) {
			return 0;
		}

		$repaired = 0;
		$walked   = (int) $cursor;
		foreach ( $ids as $id ) {
			$object_type = (string) get_post_meta( $id, self::META_OBJECT_TYPE, true );
			$object_id   = (int) get_post_meta( $id, self::META_OBJECT_ID, true );
			$address     = '' === $object_type || 'miss' === $object_type ? '' : Indexer::object_url( $object_id, $object_type );
			if ( is_string( $address ) && '' !== $address && get_post_meta( $id, self::META_URL, true ) !== $address ) {
				update_post_meta( $id, self::META_URL, $address );
				if ( get_post_meta( $id, self::META_URL, true ) !== $address ) {
					update_option( self::SOURCE_ADDRESS_CURSOR_OPTION, (string) $walked, false );

					return $repaired;
				}
				if ( self::READ_LANGUAGE === (string) get_post_meta( $id, self::META_LANGUAGE, true ) ) {
					$this->reread_for_rewarm( $object_type, $object_id, $address, (string) get_post_meta( $id, self::META_PAGE_TITLE, true ), 0, $purpose );
				}
				++$repaired;
			}
			$walked = $id;
		}

		update_option( self::SOURCE_ADDRESS_CURSOR_OPTION, count( $ids ) < $limit ? 'done' : (string) $walked, false );

		return $repaired;
	}

	public function revive_cold_exhausted( int $limit = 100, string $purpose = '' ): int {
		if ( 'pending' !== get_option( self::REVIVE_COLD_OPTION, '' ) ) {
			return 0;
		}
		$ids = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a once-per-site batch.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_DEAD,
					],
					[
						'key'   => self::META_COLD_EXHAUSTED,
						'value' => '1',
					],
				],
			]
		);
		foreach ( $ids as $id ) {
			$this->revive_row( (int) $id, $purpose );
		}
		if ( count( $ids ) < $limit ) {
			update_option( self::REVIVE_COLD_OPTION, 'done', false );
		}

		return count( $ids );
	}

	/**
	 * Puts a dead row back in line with its attempts and reason reset: to the
	 * push stage when it holds its extracted payload, else to the extract stage.
	 */
	private function revive_row( int $post_id, string $purpose = '' ): void {
		$payload     = self::decode_payload( (string) get_post_field( 'post_content', $post_id ) );
		$has_payload = '' !== trim( $payload );
		update_post_meta( $post_id, self::META_STAGE, $has_payload ? self::STAGE_PUSH : self::STAGE_EXTRACT );
		update_post_meta( $post_id, self::META_STATUS, self::STATUS_PENDING );
		update_post_meta( $post_id, self::META_ATTEMPTS, 0 );
		$this->clear_hold( $post_id );
		update_post_meta( $post_id, self::META_FAIL_REASON, '' );
		delete_post_meta( $post_id, self::META_CLAIMED_AT );
		delete_post_meta( $post_id, self::META_STARTED_AT );
		delete_post_meta( $post_id, self::META_DEAD_RETRIES );
		delete_post_meta( $post_id, self::META_COLD_RETRIES );
		delete_post_meta( $post_id, self::META_COLD_EXHAUSTED );
		$this->mark_purpose( $post_id, $purpose );
	}

	public function requeue_cold( array $rows, int $max_attempts, string $purpose = '' ): array {
		$requeued = 0;
		$failed   = 0;
		foreach ( $rows as $row ) {
			if ( ! $this->charge_cold_retry( (int) $row['id'], $max_attempts ) ) {
				++$failed;
				continue;
			}
			$requeued += $this->enqueue_retranslate(
                [
					[ 'purpose' => $purpose ] + $row + [
						'priority' => 100,
						'self_heal' => true,
					],
				]
            );
		}
		return [
			'requeued' => $requeued,
			'failed' => $failed,
		];
	}

	/**
	 * Count one automatic heal attempt for a cold row. Returns false, and leaves
	 * the row failed with its reason, once the attempts are used up.
	 */
	public function charge_cold_retry( int $id, int $max_attempts ): bool {
		$attempts = (int) get_post_meta( $id, self::META_COLD_RETRIES, true );
		if ( $attempts >= $max_attempts ) {
			update_post_meta( $id, self::META_STATUS, self::STATUS_DEAD );
			update_post_meta( $id, self::META_FAIL_REASON, 'Translation did not reach the warm cache after automatic retries.' );
			update_post_meta( $id, self::META_COLD_EXHAUSTED, 1 );
			update_post_meta( $id, self::META_UPDATED_AT, $this->now() );
			return false;
		}
		update_post_meta( $id, self::META_COLD_RETRIES, $attempts + 1 );
		return true;
	}

	/** A finished row no longer carries its purpose, so the job keeps it: work the service hands back goes back as what it was. */
	public function remember_job( int $id, string $job_id, string $purpose = '' ): void {
		delete_post_meta( $id, self::META_JOB_OUTCOME );
		update_post_meta( $id, self::META_JOB_ID, $job_id );
		update_post_meta( $id, self::META_JOB_PURPOSE, $purpose );
	}

	public function job_purpose( int $id ): string {
		return (string) get_post_meta( $id, self::META_JOB_PURPOSE, true );
	}

	public function job_id( int $id ): string {
		return (string) get_post_meta( $id, self::META_JOB_ID, true );
	}

	public function remembered_jobs(): array {
		$jobs = [];
		foreach ( $this->all_row_ids() as $id ) {
			$job_id = $this->job_id( $id );
			if ( '' !== $job_id ) {
				$jobs[ $job_id ][] = $id;
			}
		}
		return $jobs;
	}

	/**
	 * The rows still waiting on each of these jobs, in one query.
	 *
	 * @param string[] $job_ids The jobs.
	 * @return array<string, int[]> Job id => row ids; a job no row waits on is left out.
	 */
	public function rows_of_jobs( array $job_ids ): array {
		if ( ! $job_ids ) {
			return [];
		}
		$ids = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one query for a batch of jobs.
				'meta_query'     => [
					[
						'key'     => self::META_JOB_ID,
						'value'   => array_values( $job_ids ),
						'compare' => 'IN',
					],
				],
			]
		);
		$rows = [];
		foreach ( $ids as $id ) {
			$rows[ $this->job_id( (int) $id ) ][] = (int) $id;
		}

		return $rows;
	}

	/**
	 * Lets the job's rows go with its outcome: only a row that still waits on
	 * this job at that moment is changed, so a row since given to another job
	 * stays with it. Returns the rows it let go.
	 *
	 * @param string     $job_id  The job.
	 * @param string     $outcome What became of it.
	 * @param int[]|null $rows    The job's rows as last looked up, or null to look them up.
	 * @return int[]
	 */
	public function finish_job( string $job_id, string $outcome, ?array $rows = null ): array {
		global $wpdb;

		$finished = [];
		foreach ( $rows ?? ( $this->rows_of_jobs( [ $job_id ] )[ $job_id ] ?? [] ) as $id ) {
			// One statement keyed on this job: delete_post_meta() selects then deletes, and a row given to another job in between would lose that job.
			$released = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->postmeta,
				[
					'post_id'    => (int) $id,
					'meta_key'   => self::META_JOB_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $job_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				],
				[ '%d', '%s', '%s' ]
			);
			if ( 1 !== $released ) {
				continue;
			}
			wp_cache_delete( (int) $id, 'post_meta' );
			update_post_meta( (int) $id, self::META_JOB_OUTCOME, $outcome );
			$finished[] = (int) $id;
		}

		return $finished;
	}

	public function job_outcome( int $id ): string {
		$outcome = (string) get_post_meta( $id, self::META_JOB_OUTCOME, true );
		return '' !== $outcome ? $outcome : 'unknown';
	}

	public function reset_cold_retries( array $ids ): void {
		foreach ( $ids as $id ) {
			delete_post_meta( (int) $id, self::META_COLD_RETRIES );
			delete_post_meta( (int) $id, self::META_COLD_EXHAUSTED );
		}
	}

	public function retry_dead_automatically( int $max_attempts, int $backoff_seconds, int $now, string $purpose = '' ): int {
		$revived = 0;
		foreach ( $this->all_row_ids() as $post_id ) {
			if ( self::STATUS_DEAD !== $this->row_status( $post_id ) || ! $this->is_target_row( $post_id )
				|| 1 === (int) get_post_meta( $post_id, self::META_COLD_EXHAUSTED, true ) ) {
				continue;
			}
			$attempts = (int) get_post_meta( $post_id, self::META_DEAD_RETRIES, true );
			$updated  = (int) get_post_meta( $post_id, self::META_UPDATED_AT, true );
			if ( $max_attempts <= $attempts || $now - $backoff_seconds < $updated ) {
				continue;
			}
			update_post_meta( $post_id, self::META_DEAD_RETRIES, $attempts + 1 );
			$this->mark_purpose( $post_id, $purpose );
			$payload = self::decode_payload( (string) get_post_field( 'post_content', $post_id ) );
			update_post_meta( $post_id, self::META_STAGE, 0 < strlen( trim( $payload ) ) ? self::STAGE_PUSH : self::STAGE_EXTRACT );
			update_post_meta( $post_id, self::META_STATUS, self::STATUS_PENDING );
			update_post_meta( $post_id, self::META_ATTEMPTS, 0 );
			$this->clear_hold( $post_id );
			update_post_meta( $post_id, self::META_FAIL_REASON, '' );
			delete_post_meta( $post_id, self::META_CLAIMED_AT );
			delete_post_meta( $post_id, self::META_STARTED_AT );
			++$revived;
		}
		return $revived;
	}

	/**
	 * Revive one dead row and hand it back as a claimed extract row so the admin
	 * tab can retry just that page. Returns the claimed row shape, or null when
	 * the row is not dead.
	 */
	public function revive_failed_row( int $id ): ?array {
		if ( self::STATUS_DEAD !== $this->row_status( $id ) ) {
			return null;
		}

		update_post_meta( $id, self::META_STAGE, self::STAGE_EXTRACT );
		update_post_meta( $id, self::META_STATUS, self::STATUS_CLAIMED );
		update_post_meta( $id, self::META_ATTEMPTS, 0 );
		$this->clear_hold( $id );
		update_post_meta( $id, self::META_FAIL_REASON, '' );
		update_post_meta( $id, self::META_CLAIMED_AT, $this->now() );
		delete_post_meta( $id, self::META_STARTED_AT );
		$this->forget_purpose( $id );
		$this->mark_started( $id );
		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => '',
			]
		);

		return [
			'id'          => $id,
			'object_type' => (string) get_post_meta( $id, self::META_OBJECT_TYPE, true ),
			'object_id'   => (int) get_post_meta( $id, self::META_OBJECT_ID, true ),
			'url'         => (string) get_post_meta( $id, self::META_URL, true ),
			'language'    => (string) get_post_meta( $id, self::META_LANGUAGE, true ),
		];
	}

	/**
	 * Delete dead rows, optionally scoped to one language. Returns how many
	 * were removed.
	 */
	public function clear_failed( ?string $language = null ): int {
		$cleared = 0;

		foreach ( $this->all_row_ids() as $post_id ) {
			if ( self::STATUS_DEAD !== $this->row_status( $post_id ) ) {
				continue;
			}

			if ( null !== $language && (string) get_post_meta( $post_id, self::META_LANGUAGE, true ) !== $language ) {
				continue;
			}

			if ( wp_delete_post( (int) $post_id, true ) ) {
				$cleared++;
			}
		}

		return $cleared;
	}

	/**
	 * Re-apply manual pins to queued work: pinned objects get the pinned
	 * priority, every other still-pending row returns to the default.
	 */
	public function reprioritize( array $pinned_object_ids, int $pinned_priority, int $default_priority ): void {
		$pinned = array_map( 'intval', $pinned_object_ids );

		foreach ( $this->all_row_ids() as $post_id ) {
			if ( self::STATUS_PENDING !== $this->row_status( $post_id ) ) {
				continue;
			}

			$object_id = (int) get_post_meta( $post_id, self::META_OBJECT_ID, true );
			update_post_meta(
				$post_id,
				self::META_PRIORITY,
				in_array( $object_id, $pinned, true ) ? $pinned_priority : $default_priority
			);
		}
	}

	/**
	 * Per-language aggregate: [ language => [ total, done, dead, pending_extract, pending_push ] ].
	 */
	public function counts(): array {
		$counts  = [];
		$targets = [];
		$held    = $this->held_purposes();

		foreach ( $this->count_groups() as $group ) {
			[ $language, $status, $stage, $purpose, $translated, $retranslating, $cold, $retranslate, $row_held, $hold_reason, $rows ] = $group;
			$targets[ $language ] ??= self::is_target_row_language( $language );
			if ( ! $targets[ $language ] ) {
				continue;
			}
			$counts[ $language ] ??= [
				'total'           => 0,
				'done'            => 0,
				'dead'            => 0,
				'pending_extract' => 0,
				'pending_push'    => 0,
				'waiting_push'    => 0,
				'translated'      => 0,
				'confirming'      => 0,
				'repairing'       => 0,
				'retranslating'   => 0,
				'held_reasons'    => [],
			];

			$counts[ $language ]['total'] += $rows;

			if ( self::STATUS_DONE === $status ) {
				$counts[ $language ]['done'] += $rows;
				if ( $translated ) {
					$counts[ $language ]['translated'] += $rows;
				} elseif ( $retranslating ) {
					// Pushed again but not yet confirmed: still the retranslation.
					$counts[ $language ]['retranslating'] += $rows;
				} else {
					$counts[ $language ]['confirming'] += $rows;
				}
			} elseif ( self::STATUS_DEAD === $status ) {
				$counts[ $language ]['dead'] += $rows;
			} else {
				if ( self::STAGE_EXTRACT === $stage ) {
					$counts[ $language ]['pending_extract'] += $rows;
				} elseif ( $row_held || in_array( $purpose, $held, true ) ) {
					$counts[ $language ]['waiting_push'] += $rows;
					if ( $row_held && '' !== $hold_reason ) {
						$counts[ $language ]['held_reasons'][ $hold_reason ] = ( $counts[ $language ]['held_reasons'][ $hold_reason ] ?? 0 ) + $rows;
					}
				} else {
					$counts[ $language ]['pending_push'] += $rows;
				}
				if ( $cold ) {
					$counts[ $language ]['repairing'] += $rows;
				} elseif ( $retranslate ) {
					$counts[ $language ]['retranslating'] += $rows;
				}
			}
		}

		return $counts;
	}

	/**
	 * The queue grouped by what counts() reads of a row: language, status, stage
	 * and whether translated, retranslating, repairing and forced. Outside a
	 * snapshot the database does the grouping and no row is loaded; inside one,
	 * the rows it already holds are grouped.
	 *
	 * @return array<int, array{0:string,1:string,2:string,3:string,4:bool,5:bool,6:bool,7:bool,8:bool,9:string,10:int}>
	 */
	private function count_groups(): array {
		if ( null === $this->snapshot ) {
			$grouped = $this->count_groups_in_database();
			if ( null !== $grouped ) {
				return $grouped;
			}
		}

		$groups = [];
		foreach ( $this->row_ids() as $post_id ) {
			$tuple = [
				(string) $this->meta( $post_id, self::META_LANGUAGE ),
				$this->row_status( $post_id ),
				(string) $this->meta( $post_id, self::META_STAGE ),
				(string) $this->meta( $post_id, self::META_PURPOSE ),
				(int) $this->meta( $post_id, self::META_TRANSLATED_AT ) > 0,
				(int) $this->meta( $post_id, self::META_RETRANSLATING ) > 0,
				(int) $this->meta( $post_id, self::META_COLD_RETRIES ) > 0,
				(int) $this->meta( $post_id, self::META_RETRANSLATE ) > 0,
				(int) get_post_meta( $post_id, self::META_HELD_UNTIL, true ) > $this->now(),
				(string) get_post_meta( $post_id, self::META_HOLD_REASON, true ),
			];
			$key            = wp_json_encode( $tuple );
			$groups[ $key ] = isset( $groups[ $key ] ) ? [ ...$tuple, $groups[ $key ][10] + 1 ] : [ ...$tuple, 1 ];
		}

		return array_values( $groups );
	}

	/**
	 * A query that reduces each live queue row to the first stored value of each
	 * key, the one get_post_meta() returns, so a row with the same key stored
	 * twice reads as it does everywhere else. A number is true when it is above
	 * zero, as (int) $value > 0 is.
	 *
	 * @param array<string,string> $texts   Column name => meta key, kept as stored.
	 * @param array<string,string> $numbers Column name => meta key, true when above zero.
	 * @param array<string,int>    $floors  Column name => the number a column must be above instead of zero.
	 */
	private static function first_values_sql( array $texts, array $numbers, array $floors = [] ): string {
		global $wpdb;
		$keys    = array_merge( array_values( $texts ), array_values( $numbers ) );
		$in      = implode( ', ', array_map( static fn ( string $key ): string => $wpdb->prepare( '%s', $key ), $keys ) );
		$columns = [];
		foreach ( $texts as $alias => $key ) {
			$columns[] = $wpdb->prepare( "COALESCE(MAX(CASE WHEN x.meta_key = %s THEN x.meta_value END), '') AS {$alias}", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		foreach ( $numbers as $alias => $key ) {
			$columns[] = $wpdb->prepare( "(COALESCE(MAX(CASE WHEN x.meta_key = %s THEN CAST(COALESCE(NULLIF(x.meta_value, ''), '0') AS SIGNED) END), 0) > %d) AS {$alias}", $key, (int) ( $floors[ $alias ] ?? 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return 'SELECT p.ID, ' . implode( ', ', $columns )
			. " FROM {$wpdb->posts} p INNER JOIN ("  // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			. " SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN ("
			. " SELECT post_id, meta_key, MIN(meta_id) AS first_id FROM {$wpdb->postmeta} WHERE meta_key IN ({$in}) GROUP BY post_id, meta_key"
			. ' ) f ON f.first_id = m.meta_id'
			. ' ) x ON x.post_id = p.ID'
			. $wpdb->prepare( ' WHERE p.post_type = %s AND p.post_status = %s GROUP BY p.ID', self::POST_TYPE, 'private' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Null when the database cannot answer, so the caller walks the rows instead. */
	private function count_groups_in_database(): ?array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}

		$inner = self::first_values_sql(
			[
				'language' => self::META_LANGUAGE,
				'status'   => self::META_STATUS,
				'stage'    => self::META_STAGE,
				'purpose'  => self::META_PURPOSE,
				'reason'   => self::META_HOLD_REASON,
			],
			[
				'translated'    => self::META_TRANSLATED_AT,
				'retranslating' => self::META_RETRANSLATING,
				'cold'          => self::META_COLD_RETRIES,
				'forced'        => self::META_RETRANSLATE,
				'held'          => self::META_HELD_UNTIL,
			],
			[ 'held' => $this->now() ]
		);
		// Grouped by the exact bytes, as the PHP counts are: a differently cased or space-padded value is a group of its own.
		$sql = "SELECT BINARY language AS language, BINARY status AS status, BINARY stage AS stage, BINARY purpose AS purpose, translated, retranslating, cold, forced, held, BINARY reason AS reason, COUNT(*) AS total FROM ({$inner}) rows_ GROUP BY BINARY language, BINARY status, BINARY stage, BINARY purpose, translated, retranslating, cold, forced, held, BINARY reason"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- a read-only aggregate over the private queue, built from prepared parts.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static fn ( array $row ): array => [
				(string) $row['language'],
				(string) $row['status'],
				(string) $row['stage'],
				(string) $row['purpose'],
				(bool) (int) $row['translated'],
				(bool) (int) $row['retranslating'],
				(bool) (int) $row['cold'],
				(bool) (int) $row['forced'],
				(bool) (int) $row['held'],
				(string) $row['reason'],
				(int) $row['total'],
			],
			$rows
		);
	}

	/**
	 * Moves a row from pending to claimed only if its status is pending in the
	 * database at that moment, so two drains can never both own it whatever each
	 * has cached about it. True when this call took it.
	 */
	private function take_pending_row( int $post_id, ?string $stage = null ): bool {
		return $this->set_status_if( $post_id, self::STATUS_PENDING, self::STATUS_CLAIMED, $stage );
	}

	/**
	 * Changes a row's status from $from to $to in one conditional write that
	 * holds only while the row's first stored status (the one get_post_meta
	 * returns) is exactly $from, compared byte for byte.
	 */
	private function set_status_if( int $post_id, string $from, string $to, ?string $stage = null ): bool {
		global $wpdb;
		$stage_check = null === $stage ? '' : " AND BINARY (SELECT stage_value FROM (SELECT meta_value AS stage_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1) first_stage) = %s";
		$stage_args  = null === $stage ? [] : [ $post_id, self::META_STAGE, $stage ];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the status change must be a conditional write that no cached read can stand in for.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} s SET s.meta_value = %s WHERE s.post_id = %d AND s.meta_key = %s AND s.meta_value = BINARY %s AND s.meta_id = ( SELECT first_id FROM ( SELECT MIN(meta_id) AS first_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ) first_status ){$stage_check}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the optional SQL suffix is fixed; its values are bound below.
				$to,
				$post_id,
				self::META_STATUS,
				$from,
				$post_id,
				self::META_STATUS,
				...$stage_args
			)
		);
		wp_cache_delete( $post_id, 'post_meta' );

		return is_int( $changed ) && $changed > 0;
	}

	/**
	 * Puts a claimed row back to pending when its claim is older than the cutoff.
	 * The claim time is read from the database and deleted first, exactly as read:
	 * only one reclaimer can delete it, and once it is gone the row counts as
	 * freshly claimed to everyone else. Only that reclaimer then sets the status
	 * back, so the claim a later drain takes is never reset by a reclaimer that
	 * read the old time. A claim with no time yet is a claim just made.
	 */
	private function reclaim_if_stale( int $post_id, int $cutoff ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an uncached read of the claim time, the authority for the writes below.
		$stamp = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $post_id, self::META_CLAIMED_AT ) );
		if ( null === $stamp || (int) $stamp <= 0 || (int) $stamp > $cutoff ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- removes that claim time only, not a newer one; whoever removes it owns the reset.
		$removed = $wpdb->delete(
			$wpdb->postmeta,
			[
				'post_id'    => $post_id,
				'meta_key'   => self::META_CLAIMED_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => (string) $stamp, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		wp_cache_delete( $post_id, 'post_meta' );
		if ( ! is_int( $removed ) || $removed < 1 ) {
			return;
		}

		$this->set_status_if( $post_id, self::STATUS_CLAIMED, self::STATUS_PENDING );
	}

	public function reclaim_stale( string|array|null $extract_purpose = null ): void {
		$cutoff     = $this->now() - self::STALE_CLAIM_SECONDS;
		$meta_query = [
			[
				'key' => self::META_STATUS,
				'value' => self::STATUS_CLAIMED,
			],
			[
				'key' => self::META_CLAIMED_AT,
				'value' => $cutoff + 1,
				'compare' => '<',
				'type' => 'NUMERIC',
			],
		];
		if ( null !== $extract_purpose ) {
			$meta_query = array_merge( $meta_query, self::engine_extract_meta( $extract_purpose ) );
		}

		$claimed_ids = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => null === $extract_purpose ? -1 : 10,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only expired private-queue claims.
				'meta_query'     => $meta_query,
			]
		);

		foreach ( $claimed_ids as $post_id ) {
			$this->reclaim_if_stale( (int) $post_id, $cutoff );
		}
	}

	/** The name every queue row carries: one indexed value per page, language and kind of row. */
	public static function row_key( string $object_type, int $object_id, string $language ): string {
		return self::ROW_KEY_PREFIX . md5( $object_type . '|' . $object_id . '|' . $language );
	}

	private function find_row( string $object_type, int $object_id, string $language, bool $revive = false ): ?int {
		$key = self::row_key( $object_type, $object_id, $language );
		$ids = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => self::row_statuses( true ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'name'           => $key,
			]
		);

		// Rows made by an earlier version carry no name until the back-fill has named them all; until then a page without a named row is looked for by its meta.
		if ( ! $ids && ! self::row_keys_complete() ) {
			$ids = $this->find_row_by_meta( $object_type, $object_id, $language );
			if ( $ids ) {
				$this->name_row( (int) $ids[0], $key );
			}
		}

		if ( ! $ids ) {
			return null;
		}
		if ( $revive && self::POST_STATUS_ARCHIVED === get_post_field( 'post_status', (int) $ids[0] ) ) {
			wp_update_post(
				[
					'ID'          => (int) $ids[0],
					'post_status' => 'private',
				]
			);
		}

		return (int) $ids[0];
	}

	private function find_row_by_meta( string $object_type, int $object_id, string $language ): array {
		return get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => self::row_statuses( true ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only until the rows made by an earlier version are named.
				'meta_query'     => [
					[
						'key'   => self::META_OBJECT_TYPE,
						'value' => $object_type,
					],
					[
						'key'   => self::META_OBJECT_ID,
						'value' => $object_id,
					],
					[
						'key'   => self::META_LANGUAGE,
						'value' => $language,
					],
				],
			]
		);
	}

	private function name_row( int $post_id, string $key ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- sets the lookup name without the edit hooks of wp_update_post.
		if ( false === $wpdb->update( $wpdb->posts, [ 'post_name' => $key ], [ 'ID' => $post_id ] ) ) {
			return false;
		}
		clean_post_cache( $post_id );

		return true;
	}

	public static function row_keys_complete(): bool {
		return self::ROW_KEYS_DONE === (string) get_option( self::ROW_KEYS_OPTION, '' );
	}

	public function name_unnamed_rows( int $budget_seconds ): int {
		if ( self::row_keys_complete() ) {
			return 0;
		}

		global $wpdb;
		$deadline  = microtime( true ) + $budget_seconds;
		$named     = 0;
		$unmatched = self::ROW_KEY_PREFIX . 'unmatched-';

		do {
			$after = (int) get_option( self::ROW_KEYS_CURSOR, 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bounded batch of the private queue, posts table only.
			$ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d AND ( post_name NOT LIKE %s OR post_name LIKE %s ) ORDER BY ID LIMIT %d",
						self::POST_TYPE,
						$after,
						$wpdb->esc_like( self::ROW_KEY_PREFIX ) . '%',
						$wpdb->esc_like( $unmatched ) . '%',
						self::NAMING_BATCH_SIZE
					)
				)
			);
			// A failed read looks like an empty one: only a clean, empty answer proves no unnamed row is left.
			if ( '' !== (string) $wpdb->last_error ) {
				return $named;
			}
			if ( ! $ids ) {
				update_option( self::ROW_KEYS_OPTION, self::ROW_KEYS_DONE, true );
				delete_option( self::ROW_KEYS_CURSOR );

				return $named;
			}
			if ( function_exists( 'update_meta_cache' ) ) {
				update_meta_cache( 'post', $ids );
			}
			foreach ( $ids as $post_id ) {
				$type     = (string) get_post_meta( $post_id, self::META_OBJECT_TYPE, true );
				$language = (string) get_post_meta( $post_id, self::META_LANGUAGE, true );
				$key      = '' === $type || ! metadata_exists( 'post', $post_id, self::META_LANGUAGE )
					? $unmatched . $post_id
					: self::row_key( $type, (int) get_post_meta( $post_id, self::META_OBJECT_ID, true ), $language );
				// A row whose name could not be written is the next one walked, so it is named before naming can finish.
				if ( ! $this->name_row( $post_id, $key ) ) {
					update_option( self::ROW_KEYS_CURSOR, $after, false );

					return $named;
				}
				$after = $post_id;
				++$named;
			}
			update_option( self::ROW_KEYS_CURSOR, $after, false );
		} while ( microtime( true ) < $deadline );

		return $named;
	}

	/** Whether any row of a language the site translates waits to be pushed, without counting the queue. */
	public function has_pending_push(): bool {
		$language_clause = $this->target_language_clause();
		if ( null === $language_clause ) {
			return false;
		}

		return [] !== get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'post_status'    => self::row_statuses( false ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- stops at the first match.
				'meta_query'     => [
					[
						'key'   => self::META_STATUS,
						'value' => self::STATUS_PENDING,
					],
					[
						'key'   => self::META_STAGE,
						'value' => self::STAGE_PUSH,
					],
					$language_clause,
				],
			]
		);
	}

	/**
	 * The meta clause that keeps the rows is_target_row_language() accepts: any
	 * named language until setup names them, the configured translation
	 * languages after. Null when no language qualifies.
	 */
	private function target_language_clause(): ?array {
		if ( ! TranslationProxySettings::active_lookup_languages() && 'done' !== (string) Options::get( 'setup.step', '' ) ) {
			return [
				'key'     => self::META_LANGUAGE,
				'value'   => self::READ_LANGUAGE,
				'compare' => '!=',
			];
		}

		$languages = array_values( array_filter( TranslationProxySettings::active_lookup_languages(), static fn ( string $language ): bool => self::is_target_row_language( $language ) ) );

		return $languages ? [
			'key'     => self::META_LANGUAGE,
			'value'   => $languages,
			'compare' => 'IN',
		] : null;
	}

	public function archive_old_visitor_rows( int $budget_seconds ): int {
		$cutoff   = $this->now() - self::ARCHIVE_AFTER_DAYS * DAY_IN_SECONDS;
		$deadline = microtime( true ) + $budget_seconds;
		$archived = 0;

		do {
			$ids = array_map(
				'intval',
				get_posts(
					[
						'post_type'      => self::POST_TYPE,
						'post_status'    => 'private',
						'posts_per_page' => self::ARCHIVE_BATCH_SIZE,
						'fields'         => 'ids',
						'orderby'        => 'ID',
						'order'          => 'ASC',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one bounded batch per pass.
						'meta_query'     => [
							[
								'key'   => self::META_OBJECT_TYPE,
								'value' => 'miss',
							],
							[
								'key'   => self::META_STATUS,
								'value' => self::STATUS_DONE,
							],
							[
								'key'     => self::META_UPDATED_AT,
								'value'   => $cutoff,
								'compare' => '<',
								'type'    => 'NUMERIC',
							],
						],
					]
				)
			);
			if ( $ids && function_exists( 'update_meta_cache' ) ) {
				update_meta_cache( 'post', $ids );
			}

			$full  = count( $ids ) === self::ARCHIVE_BATCH_SIZE;
			$batch = 0;
			foreach ( $ids as $id ) {
				if ( $this->archive_row_if_idle( $id, $cutoff ) ) {
					$batch++;
				}
			}
			$archived += $batch;
		} while ( $batch > 0 && $full && microtime( true ) < $deadline );

		return $archived;
	}

	/**
	 * One statement checks the row is still live, done and untouched since the
	 * cutoff while it moves it, so a visit that arrives in between keeps it live.
	 */
	private function archive_row_if_idle( int $id, int $cutoff ): bool {
		global $wpdb;

		// The statement holds only placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} AS p SET p.post_status = %s WHERE p.ID = %d AND p.post_status = 'private'
				AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} AS s WHERE s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s )
				AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} AS u WHERE u.post_id = p.ID AND u.meta_key = %s AND CAST( u.meta_value AS UNSIGNED ) < %d )",
				self::POST_STATUS_ARCHIVED,
				$id,
				self::META_STATUS,
				self::STATUS_DONE,
				self::META_UPDATED_AT,
				$cutoff
			)
		);
		// phpcs:enable

		if ( $moved ) {
			self::forget_cached_post( $id );
		}

		return (bool) $moved;
	}

	/**
	 * Every writer that puts a finished row back to work ends here, so a row the
	 * archive pass moved just before its status changed is put back live.
	 */
	private function mark_pending( int $id ): void {
		update_post_meta( $id, self::META_STATUS, self::STATUS_PENDING );
		$this->keep_live( $id );
	}

	private function keep_live( int $id ): void {
		global $wpdb;

		// The statement holds only placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE ID = %d AND post_status = %s", $id, self::POST_STATUS_ARCHIVED ) );
		if ( $moved ) {
			self::forget_cached_post( $id );
		}
	}

	private static function forget_cached_rows( array $ids ): void {
		foreach ( $ids as $id ) {
			wp_cache_delete( (int) $id, 'posts' );
			wp_cache_delete( (int) $id, 'post_meta' );
		}
		if ( function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( 'post_meta' );
		}
	}

	/** Not clean_post_cache(): page-cache plugins hook it and purge pages, which a queue row is not. */
	private static function forget_cached_post( int $id ): void {
		wp_cache_delete( $id, 'posts' );
		if ( function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
	}

	private static function row_statuses( bool $with_archived ): array {
		return $with_archived ? [ 'private', self::POST_STATUS_ARCHIVED ] : [ 'private' ];
	}

	/**
	 * Runs a read-only pass over the queue against one load of its rows and
	 * the meta the admin reads, instead of priming every meta value of every
	 * row, which on a large queue costs more time and memory than the pass.
	 * Nothing inside may write a row except by deleting it. The snapshot reads
	 * the meta table directly, past get_post_metadata filters and the object cache.
	 */
	public function with_snapshot( callable $read ) {
		if ( null !== $this->snapshot ) {
			return $read();
		}

		$this->snapshot = $this->load_snapshot();
		try {
			return $read();
		} finally {
			$this->snapshot = null;
			$this->snapshot_payloads = [];
		}
	}

	private function load_snapshot(): array {
		global $wpdb;

		$ids      = $this->queue_post_ids();
		$snapshot = array_fill_keys( $ids, [] );
		$keys     = implode( ',', array_fill( 0, count( self::SNAPSHOT_META_KEYS ), '%s' ) );

		// The concatenated clauses hold only placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( array_chunk( $ids, self::SNAPSHOT_BATCH_SIZE ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$meta = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) AND meta_key IN ({$keys}) ORDER BY meta_id ASC",
					array_merge( $chunk, array_keys( self::SNAPSHOT_META_KEYS ) )
				),
				ARRAY_N
			);
			foreach ( $meta as [ $post_id, $key, $value ] ) {
				// get_post_meta() returns the first value stored under a key.
				if ( ! array_key_exists( $key, $snapshot[ (int) $post_id ] ) ) {
					$snapshot[ (int) $post_id ][ $key ] = maybe_unserialize( $value );
				}
			}
		}
		// phpcs:enable

		return $snapshot;
	}

	private function row_ids(): array {
		return null !== $this->snapshot ? array_keys( $this->snapshot ) : $this->all_row_ids();
	}

	/** One meta value of a row, as get_post_meta( $post_id, $key, true ) returns it. */
	private function meta( int $post_id, string $key ) {
		if ( null !== $this->snapshot && isset( $this->snapshot[ $post_id ], self::SNAPSHOT_META_KEYS[ $key ] ) ) {
			return $this->snapshot[ $post_id ][ $key ] ?? '';
		}

		return get_post_meta( $post_id, $key, true );
	}

	/** A row's stored payload decoded, once per snapshot. */
	private function read_payload( int $post_id ) {
		if ( null !== $this->snapshot && array_key_exists( $post_id, $this->snapshot_payloads ) ) {
			return $this->snapshot_payloads[ $post_id ];
		}

		$payload = json_decode( self::decode_payload( (string) get_post_field( 'post_content', $post_id ) ), true );
		if ( null !== $this->snapshot ) {
			$this->snapshot_payloads[ $post_id ] = $payload;
		}

		return $payload;
	}

	private function queue_post_ids( bool $with_archived = false ): array {
		return array_map(
			'intval',
			get_posts(
				[
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::row_statuses( $with_archived ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				]
			)
		);
	}

	private function all_row_ids( bool $with_archived = false ): array {
		$ids = $this->queue_post_ids( $with_archived );

		// One batched meta query instead of N+1 lookups on every scan.
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}

		return $ids;
	}

	private function row_status( int $post_id ): string {
		return (string) $this->meta( $post_id, self::META_STATUS );
	}
}
