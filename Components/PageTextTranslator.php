<?php

namespace TranslateWP\Components;

/**
 * Translates the text of a rendered page from a source -> translation map
 * and counts the text it had no translation for. It reads the markup as a
 * stream of tags and text, never as a tree, so the page comes back byte for
 * byte except for the text it replaced.
 *
 * It leaves alone what the browser runtime leaves alone: scripts, styles,
 * code, comments, and any element that opts out of translation.
 *
 * Text inside an element hidden in the markup itself (the `hidden` attribute,
 * an inline `display:none`, `aria-hidden="true"`, a template) is translated
 * where a translation is known but never counted: it is not part of the page a
 * reader sees. Hiding by a CSS class is not visible to a reader of the markup
 * and is counted as shown.
 */
class PageTextTranslator {

	// Elements whose content is not text to translate.
	private const SKIPPED_ELEMENTS = [ 'script', 'style', 'noscript', 'template', 'code', 'kbd', 'samp', 'var', 'svg', 'math', 'textarea' ];

	// Elements that never have content, so they never open a nesting level.
	private const VOID_ELEMENTS = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' ];

	private const NO_TRANSLATE_CLASS = 'translatewp-no-translate';

	// Attributes whose value is shown or read out to the visitor.
	public const TRANSLATED_ATTRIBUTES = [ 'alt', 'title', 'placeholder', 'aria-label' ];

	// Head tags whose content a search result or a shared link shows. Like the
	// <title>, a missing translation here never counts as missing text.
	public const TRANSLATED_META = [ 'description', 'og:title', 'og:description', 'twitter:title', 'twitter:description' ];

	// A comment, a doctype or declaration, or a tag; attribute values may hold ">".
	private const TOKEN = '/(<!--.*?-->|<![^>]*>|<\/?[a-zA-Z][^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>)/s';

	/**
	 * Translates the text of the page and reports what it covered.
	 *
	 * @param string $html       The rendered page.
	 * @param array  $map        Source text => translated text.
	 * @param array  $attributes The attributes to translate; alt text is left out on a site that is not entitled to it.
	 * @param array  $meta       The head meta tags, by name or property, whose content is translated.
	 * @return array{html: string, translated: int, missing: int, missing_texts: string[], characters: int, missing_characters: int, heading_missing: bool}
	 */
	public static function translate( string $html, array $map, array $attributes = self::TRANSLATED_ATTRIBUTES, array $meta = self::TRANSLATED_META ): array {
		$walk = self::walk( $html, self::normalize( $map ), $attributes, $meta );

		return [ 'html' => $walk['html'] ] + self::coverage( $walk['profile'], $map );
	}

	/**
	 * The text of a page as the counts read it, without the text itself: one entry
	 * per counted text in page order, a key, its length and whether it is in the
	 * main heading; the <title> keeps its text, which is looked up in parts.
	 *
	 * @return array<int,array{k?:string,l?:int,h?:bool,t?:string}>
	 */
	public static function profile( string $html ): array {
		return array_map( static fn ( array $entry ): array => array_diff_key( $entry, [ 'x' => true ] ), self::walk( $html, null, [], [] )['profile'] );
	}

	/**
	 * What a page's text covers with a map, counted from its profile exactly as
	 * translate() counts it.
	 *
	 * @param array $profile The page's profile; an entry may also carry its text as `x`.
	 * @param array $map     Source text => translated text.
	 * @return array{translated: int, missing: int, missing_texts: string[], characters: int, missing_characters: int, heading_missing: bool}
	 */
	public static function coverage( array $profile, array $map ): array {
		$normalized = self::normalize( $map );
		$known      = [];
		foreach ( array_keys( $normalized ) as $source ) {
			$known[ md5( (string) $source ) ] = true;
		}
		self::$site_name = PlainText::site_name();
		$translated      = 0;
		$missing         = 0;
		$unknown         = [];
		$characters      = 0;
		$gap_chars       = 0;
		$heading         = false;

		foreach ( $profile as $entry ) {
			if ( isset( $entry['t'] ) ) {
				$translated += null === self::title_translation( (string) $entry['t'], $normalized ) ? 0 : 1;
				continue;
			}
			$length      = (int) ( $entry['l'] ?? 0 );
			$characters += $length;
			if ( isset( $known[ (string) ( $entry['k'] ?? '' ) ] ) ) {
				++$translated;
				continue;
			}
			++$missing;
			$gap_chars += $length;
			$heading    = $heading || ! empty( $entry['h'] );
			if ( isset( $entry['x'] ) ) {
				$unknown[] = (string) $entry['x'];
			}
		}

		return [
			'translated'         => $translated,
			'missing'            => $missing,
			// The texts with no translation, for a site owner asking why a
			// crawler was not served the translation.
			'missing_texts'      => array_values( array_unique( $unknown ) ),
			// The text of the page in characters, what part of it has no
			// translation, and whether the main heading is among it.
			'characters'         => $characters,
			'missing_characters' => $gap_chars,
			'heading_missing'    => $heading,
		];
	}

	/** Source text => translation, keyed as the page text is looked up. */
	private static function normalize( array $map ): array {
		$normalized = [];
		foreach ( $map as $source => $translation ) {
			if ( PlainText::has_letters( (string) $source ) ) {
				$normalized[ PlainText::collapse( (string) $source ) ] = trim( (string) $translation );
			}
		}

		return $normalized;
	}

	/**
	 * Reads the page once: with a map it swaps in the translations it knows; with
	 * none it leaves the page as it is. Either way it lists the counted text.
	 *
	 * @return array{html: string, profile: array<int,array<string,mixed>>}
	 */
	private static function walk( string $html, ?array $normalized, array $attributes, array $meta ): array {
		self::$site_name = PlainText::site_name();
		$tokens    = preg_split( self::TOKEN, $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$tokens    = is_array( $tokens ) ? $tokens : [ $html ];
		$output    = '';
		$profile   = [];
		$open      = [];
		$skip_from = null;
		$hide_from = null;
		$in_title  = false;

		foreach ( $tokens as $index => $token ) {
			// Odd positions are the captured tags and comments.
			if ( 1 === $index % 2 ) {
				$opted_out = null !== $skip_from;
				self::track( $token, $open, $skip_from, $hide_from, $in_title );
				// An element that opts out covers its own attributes too.
				$output .= ( null === $normalized || $opted_out || ( null !== $skip_from && self::opts_out( $token ) ) )
					? $token
					: self::translate_meta_content( self::translate_attributes( $token, $normalized, $attributes ), $normalized, $meta );
				continue;
			}

			if ( null !== $skip_from || ! PlainText::has_letters( PlainText::decode( $token ) ) || self::needs_no_translation( $token ) ) {
				$output .= $token;
				continue;
			}

			$replacement = null === $normalized ? null : ( $in_title ? self::translate_title( $token, $normalized ) : self::translate_text( $token, $normalized ) );
			$output     .= $replacement ?? $token;
			if ( null !== $hide_from ) {
				continue;
			}

			$decoded = html_entity_decode( $token, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $in_title ) {
				$profile[] = [ 't' => $decoded ];
				continue;
			}
			$key       = PlainText::collapse( $decoded );
			$profile[] = [
				'k' => md5( $key ),
				'l' => mb_strlen( $key ),
				'h' => in_array( 'h1', $open, true ),
				'x' => PlainText::collapse( $token ),
			];
		}

		return [
			'html'    => $output,
			'profile' => $profile,
		];
	}

	/** The tag with the attributes a reader sees or hears translated, where a translation is known. */
	private static function translate_attributes( string $tag, array $normalized, array $attributes ): string {
		if ( ! $normalized || ! $attributes || '<' !== ( $tag[0] ?? '' ) || in_array( $tag[1] ?? '', [ '/', '!' ], true ) ) {
			return $tag;
		}

		$replaced = preg_replace_callback(
			'/(\s(?:' . implode( '|', array_map( 'preg_quote', $attributes ) ) . ')\s*=\s*)(["\'])(.*?)\2/is',
			static function ( array $match ) use ( $normalized ): string {
				$key = PlainText::collapse( html_entity_decode( $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( ! isset( $normalized[ $key ] ) ) {
					return $match[0];
				}

				return $match[1] . $match[2] . self::with_source_edges( $match[3], htmlspecialchars( $normalized[ $key ], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . $match[2];
			},
			$tag
		);

		return is_string( $replaced ) ? $replaced : $tag;
	}

	/** A listed head meta tag with its content translated, where a translation is known. */
	private static function translate_meta_content( string $tag, array $normalized, array $meta ): string {
		if ( ! $meta || 1 !== preg_match( '/^<meta\s/i', $tag ) || 1 !== preg_match( '/\s(?:name|property)\s*=\s*(["\'])(.*?)\1/is', $tag, $name ) ) {
			return $tag;
		}

		$property = strtolower( trim( $name[2] ) );
		if ( ! in_array( $property, $meta, true ) ) {
			return $tag;
		}
		if ( ! in_array( $property, [ 'og:title', 'twitter:title' ], true ) ) {
			return self::translate_attributes( $tag, $normalized, [ 'content' ] );
		}

		$replaced = preg_replace_callback(
			'/(\scontent\s*=\s*)(["\'])(.*?)\2/is',
			static function ( array $match ) use ( $normalized ): string {
				$title = self::title_translation( html_entity_decode( $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $normalized );

				return null === $title ? $match[0] : $match[1] . $match[2] . htmlspecialchars( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . $match[2];
			},
			$tag
		);

		return is_string( $replaced ) ? $replaced : $tag;
	}

	/** The <title> text translated the way the browser translates the tab title; the text with its edge spaces kept, null when none is known. */
	private static function translate_title( string $text, array $normalized ): ?string {
		$title = self::title_translation( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $normalized );
		if ( null === $title ) {
			return null;
		}

		preg_match( '/^(\s*).*?(\s*)$/su', $text, $edges );

		return ( $edges[1] ?? '' ) . htmlspecialchars( $title, ENT_NOQUOTES | ENT_HTML5, 'UTF-8' ) . ( $edges[2] ?? '' );
	}

	/**
	 * A page title ending or starting with the site name, joined by a spaced
	 * separator, is translated as the page title and the site name, as the
	 * browser does; any other title, or one with no translated piece, is
	 * looked up whole.
	 */
	private static function title_translation( string $title, array $normalized ): ?string {
		$title = PlainText::collapse( $title );
		$site  = PlainText::collapse( self::$site_name );
		if ( '' !== $site && $title !== $site ) {
			$page = '';
			$join = null;
			if ( substr( $title, -strlen( $site ) ) === $site && 1 === preg_match( '/^(.*?)(\s+[^\p{L}\p{N}\s]{1,3}\s+)$/su', substr( $title, 0, -strlen( $site ) ), $end ) && PlainText::has_letters( $end[1] ) ) {
				$page = $end[1];
				$join = static fn ( string $page_text, string $site_text ): string => $page_text . $end[2] . $site_text;
			} elseif ( 0 === strpos( $title, $site ) && 1 === preg_match( '/^(\s+[^\p{L}\p{N}\s]{1,3}\s+)(.*)$/su', substr( $title, strlen( $site ) ), $start ) && PlainText::has_letters( $start[2] ) ) {
				$page = $start[2];
				$join = static fn ( string $page_text, string $site_text ): string => $site_text . $start[1] . $page_text;
			}
			if ( null !== $join ) {
				$page_text = $normalized[ PlainText::collapse( $page ) ] ?? null;
				$site_text = $normalized[ $site ] ?? null;
				$whole     = $normalized[ $title ] ?? null;
				if ( null !== $whole ) {
					// A stored whole title wins, unless it still carries the
					// site name as written while the site name has a translation.
					if ( null === $site_text || $site_text === $site || false === strpos( $whole, $site ) ) {
						return $whole;
					}

					return null !== $page_text ? $join( $page_text, $site_text ) : str_replace( $site, $site_text, $whole );
				}
				if ( null !== $page_text ) {
					return $join( $page_text, $site_text ?? $site );
				}

				return null !== $site_text ? $join( $page, $site_text ) : null;
			}
		}

		return $normalized[ $title ] ?? null;
	}

	/** The text with its translation swapped in and its own edge spaces kept, null when none is known. */
	private static function translate_text( string $text, array $normalized ): ?string {
		$decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$key     = PlainText::collapse( $decoded );
		if ( ! isset( $normalized[ $key ] ) ) {
			return null;
		}

		return self::with_source_edges( $text, htmlspecialchars( $normalized[ $key ], ENT_NOQUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	private static function with_source_edges( string $source, string $translation ): string {
		preg_match( '/^(\s*).*?(\s*)$/su', $source, $edges );
		$core = preg_replace( '/^\s+|\s+$/u', '', $translation );

		return ( $edges[1] ?? '' ) . ( is_string( $core ) ? $core : $translation ) . ( $edges[2] ?? '' );
	}

	/**
	 * Follows the open elements so text inside a skipped or opted-out element
	 * is left alone until that element closes.
	 */
	private static function track( string $tag, array &$open, ?int &$skip_from, ?int &$hide_from, bool &$in_title ): void {
		if ( ! preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)/', $tag, $parts ) ) {
			return;
		}

		$name = strtolower( $parts[2] );
		if ( 'title' === $name ) {
			$in_title = '' === $parts[1];
		}

		if ( '/' === $parts[1] ) {
			$position = array_search( $name, array_reverse( $open, true ), true );
			if ( false === $position ) {
				return;
			}
			$open = array_slice( $open, 0, (int) $position );
			if ( null !== $skip_from && count( $open ) <= $skip_from ) {
				$skip_from = null;
			}
			if ( null !== $hide_from && count( $open ) <= $hide_from ) {
				$hide_from = null;
			}
			return;
		}

		if ( in_array( $name, self::VOID_ELEMENTS, true ) || '/>' === substr( $tag, -2 ) ) {
			return;
		}

		if ( null === $skip_from && ( in_array( $name, self::SKIPPED_ELEMENTS, true ) || self::opts_out( $tag ) ) ) {
			$skip_from = count( $open );
		}
		if ( null === $hide_from && self::is_hidden( $tag ) ) {
			$hide_from = count( $open );
		}
		$open[] = $name;
	}

	/** An element hidden by its own attributes: `hidden`, an inline `display:none`, or `aria-hidden="true"`. */
	private static function is_hidden( string $tag ): bool {
		if ( ! preg_match_all( '/([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $tag, $attributes, PREG_SET_ORDER, 1 ) ) {
			return false;
		}

		foreach ( $attributes as $attribute ) {
			$name  = strtolower( $attribute[1] );
			$raw   = '';
			foreach ( [ 2, 3, 4 ] as $group ) {
				if ( isset( $attribute[ $group ] ) && '' !== $attribute[ $group ] ) {
					$raw = $attribute[ $group ];
					break;
				}
			}
			$value = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( 'hidden' === $name
				|| ( 'aria-hidden' === $name && 'true' === strtolower( $value ) )
				|| ( 'style' === $name && self::style_hides( $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** Only a single, plain `display:none` (optionally `!important`) hides; repeated display declarations or anything else count as shown. */
	private static function style_hides( string $style ): bool {
		$style = (string) preg_replace( '~/\*.*?\*/~s', '', $style );
		if ( 1 !== preg_match_all( '/(?:^|;)\s*display\s*:\s*([^;]*)/i', $style, $declarations ) ) {
			return false;
		}

		return 1 === preg_match( '/^none(?:\s*!\s*important)?$/i', trim( $declarations[1][0] ) );
	}

	private static function opts_out( string $tag ): bool {
		if ( preg_match( '/\stranslate\s*=\s*["\']?no["\'\s>]/i', $tag ) || preg_match( '/\sdata-no-translate[\s=>\/]/i', $tag ) ) {
			return true;
		}

		return 1 === preg_match( '/\sclass\s*=\s*["\'][^"\']*\b' . preg_quote( self::NO_TRANSLATE_CLASS, '/' ) . '\b/i', $tag );
	}

	/** An email address or a web address reads the same in every language. */
	private static function needs_no_translation( string $text ): bool {
		$text = trim( $text );

		return 1 === preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $text )
			|| 1 === preg_match( '#^(https?://|www\.)\S+$#i', $text );
	}

	private static string $site_name = '';
}
