<?php

namespace TranslateWP\Components;

/** The translated page addresses in their own table, one indexed lookup per request. */
class AddressTable implements AddressStore {

	private const COLUMNS = 'id, locale, object_type, object_id, slug, path_hash, path, status, origin';

	public static function name(): string {
		global $wpdb;

		return $wpdb->prefix . 'translatewp_slugs';
	}

	public function create(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return;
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
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY locale_path (locale,path_hash),
			KEY object_locale (object_type,object_id,locale)
		) " . $wpdb->get_charset_collate() . ';'
		);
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

	public function active_locales(): array {
		global $wpdb;

		$locales = $wpdb->get_col( 'SELECT DISTINCT locale FROM ' . self::name() . " WHERE status = 'active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $locales ) ? array_map( 'strval', $locales ) : [];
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
			'updated'     => $now,
		];

		if ( ! empty( $row['id'] ) ) {
			$wpdb->update( self::name(), $data, [ 'id' => (int) $row['id'] ] );

			return (int) $row['id'];
		}

		$wpdb->insert( self::name(), $data + [ 'created' => $now ] );

		return (int) $wpdb->insert_id;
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
