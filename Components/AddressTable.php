<?php

namespace TranslateWP\Components;

/** The translated page addresses in their own table, one indexed lookup per request. */
class AddressTable implements AddressStore {

	private const COLUMNS = 'id, locale, object_type, object_id, slug, path_hash, path, status, origin, suggestion, updated';

	public static function name(): string {
		global $wpdb;

		return $wpdb->prefix . 'translatewp_slugs';
	}

	public function create(): bool {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		dbDelta(
			'CREATE TABLE ' . self::name() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			locale varchar(20) NOT NULL,
			object_type varchar(20) NOT NULL DEFAULT 'post',
			object_id bigint(20) unsigned NOT NULL,
			slug varchar(190) NOT NULL,
			path_hash char(32) NOT NULL,
			path varchar(400) NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'active',
			origin varchar(10) NOT NULL DEFAULT 'manual',
			suggestion varchar(190) NOT NULL DEFAULT '',
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY locale_path (locale,path_hash),
			KEY object_locale (object_type,object_id,locale)
		) " . $wpdb->get_charset_collate() . ';'
		);

		return self::name() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::name() ) ) );
	}

	public function drop(): void {
		global $wpdb;

		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is the site prefix and a constant.
	}

	public function find( string $locale, string $path_hash ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . self::name() . ' WHERE locale = %s AND path_hash = %s', $locale, $path_hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $row ) ? $row : null;
	}

	public function for_object( int $object_id, string $locale ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . self::name() . " WHERE object_type = 'post' AND object_id = %d AND locale = %s ORDER BY id", $object_id, $locale ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : [];
	}

	public function active_for_object( int $object_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . self::name() . " WHERE object_type = 'post' AND object_id = %d AND status = 'active'", $object_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : [];
	}

	public function active_for_objects( array $object_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( [] === $ids ) {
			return [];
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . self::name() . " WHERE object_type = 'post' AND status = 'active' AND object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return is_array( $rows ) ? $rows : [];
	}

	public function find_many( string $locale, array $path_hashes ): array {
		global $wpdb;

		$hashes = array_values( array_unique( array_map( 'strval', $path_hashes ) ) );
		if ( [] === $hashes ) {
			return [];
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . self::name() . ' WHERE locale = %s AND path_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')', array_merge( [ $locale ], $hashes ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$found = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$found[ (string) $row['path_hash'] ] = $row;
		}

		return $found;
	}

	public function active_locales(): array {
		global $wpdb;

		$locales = $wpdb->get_col( 'SELECT DISTINCT locale FROM ' . self::name() . " WHERE status = 'active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $locales ) ? array_map( 'strval', $locales ) : [];
	}

	public function activate_if_absent( array $row ): ?int {
		global $wpdb;

		$now    = gmdate( 'Y-m-d H:i:s' );
		$object = (int) $row['object_id'];
		$locale = (string) $row['locale'];

		// The check and the write are one statement, so a competing writer cannot slip an address in between.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! empty( $row['id'] ) ) {
			$written = $wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . self::name() . " SET slug = %s, path = %s, status = 'active', origin = %s, suggestion = '', updated = %s WHERE id = %d AND status <> 'active' AND NOT EXISTS ( SELECT 1 FROM ( SELECT id FROM " . self::name() . " WHERE object_type = 'post' AND object_id = %d AND locale = %s AND status = 'active' LIMIT 1 ) AS taken )",
					(string) $row['slug'],
					(string) $row['path'],
					(string) $row['origin'],
					$now,
					(int) $row['id'],
					$object,
					$locale
				)
			);

			return false === $written ? 0 : ( 1 === (int) $written ? (int) $row['id'] : null );
		}

		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::name() . " ( locale, object_type, object_id, slug, path_hash, path, status, origin, suggestion, created, updated ) SELECT %s, 'post', %d, %s, %s, %s, 'active', %s, '', %s, %s FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM " . self::name() . " WHERE object_type = 'post' AND object_id = %d AND locale = %s AND status = 'active' )",
				$locale,
				$object,
				(string) $row['slug'],
				(string) $row['path_hash'],
				(string) $row['path'],
				(string) $row['origin'],
				$now,
				$now,
				$object,
				$locale
			)
		);
		// phpcs:enable

		return false === $written ? 0 : ( 1 === (int) $written ? (int) $wpdb->insert_id : null );
	}

	public function swap_suggestion( int $id, string $from, string $to ): bool {
		global $wpdb;

		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::name() . ' SET suggestion = %s, updated = %s WHERE id = %d AND suggestion = %s', $to, gmdate( 'Y-m-d H:i:s' ), $id, $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return 1 === (int) $changed;
	}

	public function retire_active(): ?int {
		global $wpdb;

		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::name() . " SET status = 'redirect', suggestion = '', updated = %s WHERE status = 'active'", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return false === $changed ? null : (int) $changed;
	}

	public function crowded( int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, locale FROM ' . self::name() . " WHERE object_type = 'post' AND status = 'redirect' GROUP BY object_id, locale HAVING COUNT(*) > %d", $limit ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array_map( static fn ( array $row ): array => [ (int) $row[0], (string) $row[1] ], is_array( $rows ) ? $rows : [] );
	}

	public function save( array $row ): int {
		global $wpdb;

		$now  = gmdate( 'Y-m-d H:i:s' );
		$data = [
			'locale'      => (string) $row['locale'],
			'object_type' => 'post',
			'object_id'   => (int) $row['object_id'],
			'slug'        => (string) $row['slug'],
			'path_hash'   => (string) $row['path_hash'],
			'path'        => (string) $row['path'],
			'status'      => (string) $row['status'],
			'origin'      => (string) $row['origin'],
			'suggestion'  => (string) ( $row['suggestion'] ?? '' ),
			'updated'     => $now,
		];

		if ( ! empty( $row['id'] ) ) {
			return false === $wpdb->update( self::name(), $data, [ 'id' => (int) $row['id'] ] ) ? 0 : (int) $row['id'];
		}

		return false === $wpdb->insert( self::name(), $data + [ 'created' => $now ] ) ? 0 : (int) $wpdb->insert_id;
	}

	public function delete( int $id ): void {
		global $wpdb;

		$wpdb->delete( self::name(), [ 'id' => $id ] );
	}

	public function delete_object( int $object_id ): void {
		global $wpdb;

		$wpdb->delete(
			self::name(),
			[
				'object_type' => 'post',
				'object_id'   => $object_id,
			]
		);
	}
}
