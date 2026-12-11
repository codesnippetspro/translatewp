<?php

namespace TranslateWP\Functionality;

use TranslateWP\Components\LexiconRefresh;
use TranslateWP\Entities\CPTs\Lexicon;

/**
 * Proposes a Lexicon refresh for every term change, once per request at its
 * end, when the term's languages are final.
 */
class LexiconRefreshTrigger {

	/**
	 * Changed terms by post id: the term texts involved and the languages
	 * the term applied to before the change ([] = every language, false =
	 * the term did not exist).
	 *
	 * @var array<int,array{terms:array<string,string>,before:array|false}>
	 */
	private static array $changed = [];

	public function __construct( $plugin_name, $plugin_version ) {
		unset( $plugin_name, $plugin_version );

		add_action( 'post_updated', [ self::class, 'on_updated' ], 10, 3 );
		add_action( 'wp_insert_post', [ self::class, 'on_inserted' ], 10, 3 );
		add_action( 'before_delete_post', [ self::class, 'on_deleting' ], 10, 1 );
		add_action( 'update_postmeta', [ self::class, 'on_languages_changing' ], 10, 3 );
		add_action( 'added_post_meta', [ self::class, 'on_languages_changing' ], 10, 3 );
		add_action( 'shutdown', [ self::class, 'flush' ] );
	}

	public static function on_updated( $post_id, $after, $before ): void {
		if ( ! self::is_term( $after ) || ! is_object( $before ) ) {
			return;
		}
		if ( $after->post_title === $before->post_title && $after->post_content === $before->post_content && $after->post_status === $before->post_status ) {
			return;
		}

		self::note( (int) $post_id, [ (string) $before->post_title, (string) $after->post_title ] );
	}

	public static function on_inserted( $post_id, $post, $update ): void {
		if ( $update || ! self::is_term( $post ) ) {
			return;
		}

		self::note( (int) $post_id, [ (string) $post->post_title ], false );
	}

	public static function on_deleting( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! self::is_term( $post ) ) {
			return;
		}

		self::note( (int) $post_id, [ (string) $post->post_title ] );
	}

	public static function on_languages_changing( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		if ( Lexicon::LANGUAGES_META_KEY !== $meta_key ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! self::is_term( $post ) ) {
			return;
		}

		self::note( (int) $post_id, [ (string) $post->post_title ] );
	}

	/** Records a change; the languages before it are read the first time the request touches the term. */
	private static function note( int $post_id, array $terms, array|false|null $before = null ): void {
		if ( ! isset( self::$changed[ $post_id ] ) ) {
			self::$changed[ $post_id ] = [
				'terms'  => [],
				'before' => $before ?? self::languages( $post_id ),
			];
		}
		foreach ( $terms as $term ) {
			if ( '' !== trim( $term ) ) {
				self::$changed[ $post_id ]['terms'][ $term ] = $term;
			}
		}
	}

	private static function is_term( $post ): bool {
		return is_object( $post ) && Lexicon::POST_TYPE === ( $post->post_type ?? '' );
	}

	/** The languages a term applies to: [] when it applies to every language. */
	private static function languages( int $post_id ): array {
		$languages = get_post_meta( $post_id, Lexicon::LANGUAGES_META_KEY, true );

		return is_array( $languages ) ? array_values( array_filter( array_map( 'strval', $languages ) ) ) : [];
	}

	/** Proposes one refresh for everything this request changed. */
	public static function flush(): void {
		$changed      = self::$changed;
		self::$changed = [];
		if ( ! $changed ) {
			return;
		}

		$terms     = [];
		$languages = [];
		$all       = false;
		foreach ( $changed as $post_id => $change ) {
			$terms = array_merge( $terms, array_values( $change['terms'] ) );
			$after = self::is_term( get_post( $post_id ) ) ? self::languages( $post_id ) : false;
			if ( [] === $change['before'] || [] === $after ) {
				$all = true;
				continue;
			}
			$languages = array_merge( $languages, false === $change['before'] ? [] : $change['before'], false === $after ? [] : $after );
		}

		LexiconRefresh::begin( $terms, $all ? [] : array_values( array_unique( $languages ) ) );
	}
}
