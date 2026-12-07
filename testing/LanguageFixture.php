<?php

namespace Lauzis\WpPackages\Testing;

/**
 * Languages, posts, terms and strings for tests, shared by the fake WPML and
 * the fake Polylang so the same test can run against either.
 *
 * A test sets the content up here once and then loads one backend per PHP
 * process (functions cannot be undefined, and a real site never has both):
 *
 *     require 'vendor/lauzis/wp-plugin-packages/testing/load.php';
 *     \Lauzis\WpPackages\Testing\load_language_backend( getenv( 'LANG_BACKEND' ) ?: 'none' );
 *
 *     LanguageFixture::reset( array( 'lv' => 'lv_LV', 'en' => 'en_US' ), 'lv' );
 *     LanguageFixture::post( 10, 'lv', 'post', 'group-a' );
 *     LanguageFixture::post( 11, 'en', 'post', 'group-a' );
 *
 * Terms get a term_taxonomy_id of term_id + 1000, so code that mixes the two
 * up (WPML wants the term_taxonomy_id) fails a test instead of passing by luck.
 */
class LanguageFixture {

	/** @var array<string, array{locale: string, name: string}> */
	public static $languages = array();

	/** @var string */
	public static $default = '';

	/** @var string|null The current language; null for "all languages". */
	public static $current = null;

	/** @var array<int, array{lang: string, type: string, group: string}> */
	public static $posts = array();

	/** @var array<int, array{lang: string, taxonomy: string, group: string}> */
	public static $terms = array();

	/** @var array<string, array{context: string, name: string, value: string}> Registered, keyed context|name. */
	public static $registered = array();

	/** @var array<string, array<string, string>> Translations by original value, then language. */
	public static $string_translations = array();

	/** @var array<int, string> Language each post was translated from, '' for an original; only where set. */
	public static $sources = array();

	/** @var array<int, array<string, mixed>> Post meta, for suites without WordPress (wp-functions.php). */
	public static $meta = array();

	/** Home page address in the default language; other languages add "/<code>/". */
	const HOME = 'https://example.test/';

	/**
	 * Start over with these languages.
	 *
	 * @param array<string, string|array{locale: string, name?: string}> $languages Locale, or locale and name, by code.
	 * @param string                                                    $default
	 */
	public static function reset( array $languages, $default ) {
		self::$languages = array();

		foreach ( $languages as $code => $language ) {
			$language = is_array( $language ) ? $language : array( 'locale' => $language );

			self::$languages[ $code ] = array(
				'locale' => $language['locale'],
				'name'   => isset( $language['name'] ) ? $language['name'] : strtoupper( $code ),
			);
		}

		self::$default             = $default;
		self::$current             = $default;
		self::$posts               = array();
		self::$terms               = array();
		self::$registered          = array();
		self::$string_translations = array();
		self::$sources             = array();
		self::$meta                = array();

		if ( function_exists( __NAMESPACE__ . '\\on_reset' ) ) {
			on_reset();
		}
	}

	/**
	 * A post in a language; posts sharing a group are each other's translations.
	 *
	 * @param int         $id
	 * @param string      $lang
	 * @param string      $type
	 * @param string|null $group Defaults to a group of its own.
	 */
	public static function post( $id, $lang, $type = 'post', $group = null ) {
		self::$posts[ (int) $id ] = array(
			'lang'  => $lang,
			'type'  => $type,
			'group' => null === $group ? 'post-' . $id : (string) $group,
		);
	}

	/**
	 * Which language a post was translated from ('' for the original), as WPML
	 * records it. Without one, the first post of a group is the original.
	 *
	 * @param int    $id
	 * @param string $source
	 */
	public static function source( $id, $source ) {
		self::$sources[ (int) $id ] = (string) $source;
	}

	/**
	 * The language a post was translated from: as recorded, else '' for the
	 * first post of its group and that post's language for the others.
	 *
	 * @param int $id
	 * @return string|null Null for a post the fixture does not know.
	 */
	public static function source_of( $id ) {
		$id = (int) $id;

		if ( ! isset( self::$posts[ $id ] ) ) {
			return null;
		}

		if ( isset( self::$sources[ $id ] ) ) {
			return self::$sources[ $id ];
		}

		$group = self::post_group( $id );
		$first = (int) reset( $group );

		return $first === $id ? '' : self::$posts[ $first ]['lang'];
	}

	/**
	 * The home address in a language, as both fakes build it.
	 *
	 * @param string|null $lang
	 * @return string
	 */
	public static function home( $lang ) {
		return self::HOME . ( null === $lang || $lang === self::$default ? '' : $lang . '/' );
	}

	/**
	 * A term in a language; terms sharing a group are each other's translations.
	 *
	 * @param int         $id
	 * @param string      $lang
	 * @param string      $taxonomy
	 * @param string|null $group
	 */
	public static function term( $id, $lang, $taxonomy = 'category', $group = null ) {
		self::$terms[ (int) $id ] = array(
			'lang'     => $lang,
			'taxonomy' => $taxonomy,
			'group'    => null === $group ? 'term-' . $id : (string) $group,
		);
	}

	/**
	 * A string's translations, as entered in the translation plugin.
	 *
	 * @param string                $value        In the default language.
	 * @param array<string, string> $translations By language code.
	 */
	public static function string_translation( $value, array $translations ) {
		self::$string_translations[ $value ] = $translations;
	}

	/**
	 * Post ids of a post's translation group, by language.
	 *
	 * @param int $id
	 * @return array<string, int>
	 */
	public static function post_group( $id ) {
		if ( ! isset( self::$posts[ $id ] ) ) {
			return array();
		}

		$found = array();

		foreach ( self::$posts as $other => $post ) {
			if ( $post['group'] === self::$posts[ $id ]['group'] ) {
				$found[ $post['lang'] ] = $other;
			}
		}

		return $found;
	}

	/**
	 * Term ids of a term's translation group, by language.
	 *
	 * @param int $id
	 * @return array<string, int>
	 */
	public static function term_group( $id ) {
		if ( ! isset( self::$terms[ $id ] ) ) {
			return array();
		}

		$found = array();

		foreach ( self::$terms as $other => $term ) {
			if ( $term['group'] === self::$terms[ $id ]['group'] ) {
				$found[ $term['lang'] ] = $other;
			}
		}

		return $found;
	}

	/**
	 * The term id for a term_taxonomy_id.
	 *
	 * @param int $tt_id
	 * @return int
	 */
	public static function term_from_tt( $tt_id ) {
		$id = (int) $tt_id - 1000;

		return isset( self::$terms[ $id ] ) ? $id : 0;
	}

	/**
	 * A string in a language, or the original if it has no translation.
	 *
	 * @param string      $value
	 * @param string|null $lang
	 * @return string
	 */
	public static function translate( $value, $lang ) {
		if ( null !== $lang && isset( self::$string_translations[ $value ][ $lang ] ) ) {
			return self::$string_translations[ $value ][ $lang ];
		}

		return $value;
	}
}
