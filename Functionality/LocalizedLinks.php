<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\LinkLocalizer;

/**
 * The links WordPress builds on a translated page (menus, widgets, post lists,
 * pagination, shop product and category links) carry the language folder of
 * the request. The head of the page is left as it is built: hreflang,
 * canonical and the discovery links name their own addresses.
 */
class LocalizedLinks {

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		add_filter( 'post_link', [ $this, 'post_link' ], 20, 2 );
		add_filter( 'post_type_link', [ $this, 'post_link' ], 20, 2 );
		add_filter( 'page_link', [ $this, 'page_link' ], 20, 3 );
		add_filter( 'term_link', [ $this, 'archive_link' ], 20 );
		add_filter( 'get_pagenum_link', [ $this, 'archive_link' ], 20 );
		add_filter( 'nav_menu_link_attributes', [ $this, 'menu_link' ], 20, 2 );
		add_filter( 'get_custom_logo', [ $this, 'logo' ], 20 );
		add_action( 'wp_head', [ LinkLocalizer::class, 'suspend' ], -9999 );
		add_action( 'wp_head', [ LinkLocalizer::class, 'resume' ], 9999 );
	}

	/**
	 * The address of a post or a custom post type entry.
	 *
	 * @param mixed $link The address.
	 * @param mixed $post The post it leads to.
	 */
	public function post_link( $link, $post ) {
		return is_string( $link ) && is_object( $post ) ? LinkLocalizer::localize( $link, (int) ( $post->ID ?? 0 ) ) : $link;
	}

	/**
	 * The address of a page.
	 *
	 * @param mixed $link    The address.
	 * @param mixed $post_id The page it leads to.
	 * @param mixed $sample  Whether it is a sample permalink of the editor.
	 */
	public function page_link( $link, $post_id, $sample = false ) {
		return is_string( $link ) && ! $sample ? LinkLocalizer::localize( $link, (int) $post_id ) : $link;
	}

	/**
	 * An address of a category, a tag, another archive or a page of a list: no page is left out of translation by it.
	 *
	 * @param mixed $link The address.
	 */
	public function archive_link( $link ) {
		return is_string( $link ) ? LinkLocalizer::localize( $link, 0, false ) : $link;
	}

	/**
	 * A menu link. A page or post entry knows its page; an archive entry needs no check; a custom one is checked by its address.
	 *
	 * @param mixed $attributes The attributes of a menu link.
	 * @param mixed $item       The menu entry.
	 */
	public function menu_link( $attributes, $item = null ) {
		if ( ! is_array( $attributes ) || ! isset( $attributes['href'] ) || ! is_string( $attributes['href'] ) ) {
			return $attributes;
		}

		$type = is_object( $item ) ? (string) ( $item->type ?? '' ) : '';
		if ( 'post_type' === $type ) {
			$attributes['href'] = LinkLocalizer::localize( $attributes['href'], (int) ( $item->object_id ?? 0 ) );
		} elseif ( in_array( $type, [ 'taxonomy', 'post_type_archive' ], true ) ) {
			$attributes['href'] = LinkLocalizer::localize( $attributes['href'], 0, false );
		} else {
			$attributes['href'] = LinkLocalizer::localize( $attributes['href'] );
		}

		return $attributes;
	}

	/**
	 * The home link of the site logo.
	 *
	 * @param mixed $html The logo markup.
	 */
	public function logo( $html ) {
		if ( ! is_string( $html ) || ! LinkLocalizer::applies() ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'/(<a\b[^>]*\bhref=)(["\'])(.*?)\2/is',
			static fn ( array $match ): string => $match[1] . $match[2] . esc_url( LinkLocalizer::localize( html_entity_decode( $match[3] ) ) ) . $match[2],
			$html,
			1
		);
	}
}
