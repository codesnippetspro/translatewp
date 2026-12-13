<?php

namespace TranslateWP\Components;

/**
 * Whether a page in a language is served translated, judged by the crawler's
 * own rule from the text the engine last read of the page.
 */
class Serveability {

	public const PROFILE_META     = '_twp_coverage_profile';
	public const PROFILE_VERSION  = 1;

	/** Keeps the profile of a page the engine read, on the page's read row. */
	public static function record_profile( int $post_id, string $html ): void {
		$row = ( new IndexQueue() )->read_row_id( (string) get_post_type( $post_id ), $post_id );
		if ( null === $row ) {
			return;
		}
		update_post_meta(
			$row,
			self::PROFILE_META,
			[
				'v'        => self::PROFILE_VERSION,
				'read_at'  => time(),
				'modified' => (string) get_post_field( 'post_modified_gmt', $post_id ),
				'entries'  => PageTextTranslator::profile( $html ),
			]
		);
	}

	/** Drops the profile of a page read elsewhere, so an older reading never judges it. */
	public static function forget_profile( int $read_row_id ): void {
		delete_post_meta( $read_row_id, self::PROFILE_META );
	}

	/** The stored profile of a read row; null when there is none of this version. */
	public static function profile( int $read_row_id ): ?array {
		$profile = get_post_meta( $read_row_id, self::PROFILE_META, true );

		return is_array( $profile ) && self::PROFILE_VERSION === ( $profile['v'] ?? null ) && is_array( $profile['entries'] ?? null ) ? $profile : null;
	}
}
