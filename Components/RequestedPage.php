<?php

namespace TranslateWP\Components;

/**
 * What the current front-end request shows when it is a list of posts rather
 * than one page: a category, tag, taxonomy, post type (shop), author or date
 * archive, or a later page of the blog home.
 */
class RequestedPage {

	public static function is_listing(): bool {
		return is_archive() || ( is_home() && is_paged() );
	}

	/**
	 * The default-language address of the listing being served, later page
	 * included, query arguments left out. WordPress resolved the request after
	 * the language folder came off it, so the request is already the source path.
	 */
	public static function source_url(): string {
		global $wp;

		$request = isset( $wp->request ) ? trim( (string) $wp->request, '/' ) : '';
		if ( '' !== $request ) {
			return home_url( user_trailingslashit( $request ) );
		}

		// Plain permalinks name the listing by query variables.
		$query = isset( $wp->query_string ) ? (string) $wp->query_string : '';

		return home_url( '/' ) . ( '' !== $query ? '?' . $query : '' );
	}
}
