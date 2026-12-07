<?php

namespace Lauzis\WpPackages\I18n;

/**
 * Which language a site, a request, a post or a term is in, and the
 * translations between them.
 *
 * WordPress has no answer to this. A multilingual site has whichever plugin it
 * has, each with its own API, and a site with none still has a language. Every
 * plugin that needs to know ends up writing the same cascade, so it lives here
 * once, and a plugin that asks only this class works the same on a site with
 * WPML, with Polylang, or with neither.
 *
 * Polylang is asked first. It also answers most of WPML's hooks through its
 * compatibility layer, so a site with Polylang looks like a WPML site to code
 * that checks for those hooks; WPML never defines Polylang's functions, so the
 * other order cannot be confused. Asking Polylang through its own API also
 * avoids the places where its WPML layer guesses.
 *
 * Anything else (TranslatePress, WeGlot, a bespoke setup) answers through the
 * filters rather than by being added here: the list of translation plugins is
 * not something this package can keep up with, and a site always knows better
 * than a guess.
 *
 * Codes are returned the way the active plugin reports them, which is a bare
 * language code such as "lv". With no plugin at all the locale's language part
 * is used, so "lv_LV" answers as "lv" and codes stay comparable either way.
 * Ask locale() or locale_for() when the region matters.
 */
class Language {

	/** Returned when nothing can be determined at all. */
	const UNKNOWN = '';

	/** Pass to switch_to() for "no language": every language at once. */
	const ALL = 'all';

	/** Post meta holding the language a post was translated from, where the plugin does not record it. */
	const SOURCE_META = '_wp_packages_source_language';

	/**
	 * What switch_to() replaced, newest last, for restore().
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	private static $switched = array();

	/**
	 * Language of the current request.
	 *
	 * @return string A language code, or '' if nothing could be determined.
	 */
	public static function current() {
		$code = self::from_polylang_current();

		if ( self::UNKNOWN === $code ) {
			$code = self::from_wpml_current();
		}

		if ( self::UNKNOWN === $code ) {
			$code = self::normalize( self::locale() );
		}

		/**
		 * Filters the detected language of the current request.
		 *
		 * The extension point for any translation plugin not handled directly.
		 *
		 * @param string $code Detected code, possibly ''.
		 */
		return (string) apply_filters( 'wp_packages_current_language', $code );
	}

	/**
	 * Language a particular post is in.
	 *
	 * Asked of the post rather than the request wherever a plugin can answer:
	 * the two agree on an ordinary page view, but a post looked up in the
	 * background (a cron job, a REST call, a sync) has a language while the
	 * request has nothing meaningful to say.
	 *
	 * @param int  $post_id
	 * @param bool $fallback Answer with the request's language when no plugin
	 *                       knows the post. Pass false to get '' instead, for a
	 *                       caller with a fallback of its own.
	 * @return string A language code, or '' if nothing could be determined.
	 */
	public static function for_post( $post_id, $fallback = true ) {
		$post_id = (int) $post_id;
		$code    = self::UNKNOWN;

		if ( $post_id > 0 ) {
			$code = self::from_polylang_post( $post_id );

			if ( self::UNKNOWN === $code ) {
				$code = self::from_wpml_post( $post_id );
			}
		}

		if ( self::UNKNOWN === $code && $fallback ) {
			$code = self::current();
		}

		/**
		 * Filters the detected language of a post.
		 *
		 * @param string $code    Detected code, possibly ''.
		 * @param int    $post_id
		 */
		return (string) apply_filters( 'wp_packages_post_language', $code, $post_id );
	}

	/**
	 * Language a term (a category, a tag) is in.
	 *
	 * Unlike for_post() this does not fall back to the request: a term with no
	 * language is reported as having none, which is what a caller deciding
	 * whether to show it in a language menu needs to know.
	 *
	 * @param int $term_id
	 * @return string A language code, or '' if the term has none.
	 */
	public static function for_term( $term_id ) {
		$term_id = (int) $term_id;
		$code    = self::UNKNOWN;

		if ( $term_id > 0 ) {
			if ( self::has_polylang() ) {
				$code = function_exists( 'pll_get_term_language' )
					? self::clean( pll_get_term_language( $term_id ) )
					: self::UNKNOWN;
			} elseif ( self::has_filter( 'wpml_element_language_code' ) ) {
				// WPML knows a term by its term_taxonomy_id, not its term_id.
				$term = self::term_taxonomy( $term_id );

				if ( $term ) {
					$code = self::clean(
						apply_filters(
							'wpml_element_language_code',
							null,
							array(
								'element_id'   => (int) $term->term_taxonomy_id,
								'element_type' => $term->taxonomy,
							)
						)
					);
				}
			}
		}

		/**
		 * Filters the detected language of a term.
		 *
		 * @param string $code    Detected code, possibly ''.
		 * @param int    $term_id
		 */
		return (string) apply_filters( 'wp_packages_term_language', $code, $term_id );
	}

	/** The site's default language, as opposed to the one being viewed. */
	public static function default_language() {
		$code = self::UNKNOWN;

		if ( function_exists( 'pll_default_language' ) ) {
			$code = self::clean( pll_default_language() );
		}

		if ( self::UNKNOWN === $code && self::has_filter( 'wpml_default_language' ) ) {
			$code = self::clean( apply_filters( 'wpml_default_language', null ) );
		}

		if ( self::UNKNOWN === $code ) {
			$code = self::normalize( self::site_locale() );
		}

		return (string) apply_filters( 'wp_packages_default_language', $code );
	}

	/**
	 * Every language the site publishes in, with its locale and name.
	 *
	 * A single-language site answers with its own one language rather than an
	 * empty list, so a caller can loop without special-casing.
	 *
	 * @return array<string, array{code: string, locale: string, name: string}> Keyed by code.
	 */
	public static function languages() {
		$languages = array();

		if ( self::has_polylang() && function_exists( 'pll_languages_list' ) ) {
			$codes   = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
			$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
			$names   = array_values( (array) pll_languages_list( array( 'fields' => 'name' ) ) );

			foreach ( $codes as $i => $code ) {
				$code = self::clean( $code );

				if ( self::UNKNOWN !== $code ) {
					$languages[ $code ] = self::language_entry(
						$code,
						isset( $locales[ $i ] ) ? $locales[ $i ] : '',
						isset( $names[ $i ] ) ? $names[ $i ] : ''
					);
				}
			}
		}

		if ( ! $languages && self::has_filter( 'wpml_active_languages' ) ) {
			$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );

			if ( is_array( $active ) ) {
				foreach ( $active as $key => $language ) {
					$code = is_array( $language ) && isset( $language['language_code'] )
						? $language['language_code']
						: $key;
					$code = self::clean( $code );

					if ( self::UNKNOWN === $code ) {
						continue;
					}

					$language = is_array( $language ) ? $language : array();

					$languages[ $code ] = self::language_entry(
						$code,
						isset( $language['default_locale'] ) ? $language['default_locale'] : '',
						isset( $language['native_name'] ) ? $language['native_name'] : ''
					);
				}
			}
		}

		if ( ! $languages ) {
			$current = self::current();

			if ( self::UNKNOWN !== $current ) {
				$locale                = self::normalize( self::locale() ) === $current ? self::locale() : '';
				$languages[ $current ] = self::language_entry( $current, $locale, '' );
			}
		}

		/**
		 * Filters the site's languages.
		 *
		 * @param array<string, array{code: string, locale: string, name: string}> $languages
		 */
		return (array) apply_filters( 'wp_packages_languages', $languages );
	}

	/**
	 * Codes of every language the site publishes in.
	 *
	 * @return string[]
	 */
	public static function available() {
		$codes = array_keys( self::languages() );

		return array_values( array_unique( apply_filters( 'wp_packages_available_languages', $codes ) ) );
	}

	/** Whether more than one language is in play. */
	public static function is_multilingual() {
		return count( self::available() ) > 1;
	}

	/**
	 * Which system answered, for logging and for a settings screen to report.
	 *
	 * @return string 'polylang', 'wpml', 'filter' or 'none'.
	 */
	public static function source() {
		if ( self::has_polylang() ) {
			return 'polylang';
		}

		if ( self::has_filter( 'wpml_current_language' ) ) {
			return 'wpml';
		}

		if ( self::has_filter( 'wp_packages_current_language' ) ) {
			return 'filter';
		}

		return 'none';
	}

	/**
	 * The full locale a language code corresponds to, e.g. "lv" => "lv_LV".
	 *
	 * A translation plugin reports a bare code but also knows the locale behind
	 * it, and the two answer different questions: the code groups content, the
	 * locale is what WordPress serves and what names a translation file. Asking
	 * for one and reading the other off the current request is how a post in
	 * Latvian ends up labelled en_US on an admin screen.
	 *
	 * @param string $code
	 * @return string The locale, or the code itself if nothing knows better.
	 */
	public static function locale_for( $code ) {
		$code = self::clean( $code );

		if ( self::UNKNOWN === $code ) {
			return self::locale();
		}

		$languages = self::languages();

		if ( isset( $languages[ $code ] ) && '' !== $languages[ $code ]['locale'] ) {
			return $languages[ $code ]['locale'];
		}

		// No plugin to ask. The request's locale is the answer when it is the
		// same language, and otherwise the code is the best that can be said.
		return self::normalize( self::locale() ) === $code ? self::locale() : $code;
	}

	/**
	 * The post's translations, its own id included.
	 *
	 * @param int $post_id
	 * @return array<string, int> Post id by language code; just the post itself
	 *                            on a site with no translation plugin.
	 */
	public static function translations( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return array();
		}

		$translations = array();

		if ( self::has_polylang() && function_exists( 'pll_get_post_translations' ) ) {
			$translations = (array) pll_get_post_translations( $post_id );
		} elseif ( self::has_filter( 'wpml_object_id' ) ) {
			$type = function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : 'post';
			$own  = self::for_post( $post_id );

			foreach ( self::available() as $code ) {
				$id = (int) apply_filters( 'wpml_object_id', $post_id, $type, false, $code );

				// For a post type it does not translate, WPML answers every
				// language with the post itself.
				if ( $id && ( $id !== $post_id || $code === $own ) ) {
					$translations[ $code ] = $id;
				}
			}
		}

		if ( ! $translations ) {
			$code         = self::for_post( $post_id );
			$translations = self::UNKNOWN === $code ? array() : array( $code => $post_id );
		}

		$translations = array_map( 'intval', $translations );
		ksort( $translations );

		return (array) apply_filters( 'wp_packages_post_translations', $translations, $post_id );
	}

	/**
	 * The term's translations, its own id included.
	 *
	 * @param int $term_id
	 * @return array<string, int> Term id by language code.
	 */
	public static function term_translations( $term_id ) {
		$term_id = (int) $term_id;

		if ( $term_id <= 0 ) {
			return array();
		}

		$translations = array();

		if ( self::has_polylang() && function_exists( 'pll_get_term_translations' ) ) {
			$translations = (array) pll_get_term_translations( $term_id );
		} elseif ( self::has_filter( 'wpml_object_id' ) ) {
			$term = self::term_taxonomy( $term_id );

			if ( $term ) {
				$own = self::for_term( $term_id );

				foreach ( self::available() as $code ) {
					$id = (int) apply_filters( 'wpml_object_id', $term_id, $term->taxonomy, false, $code );

					if ( $id && ( $id !== $term_id || $code === $own ) ) {
						$translations[ $code ] = $id;
					}
				}
			}
		}

		$translations = array_map( 'intval', $translations );
		ksort( $translations );

		return (array) apply_filters( 'wp_packages_term_translations', $translations, $term_id );
	}

	/**
	 * The post's translation into a language.
	 *
	 * @param int    $post_id
	 * @param string $code
	 * @return int The translation's id, or 0 if there is none.
	 */
	public static function translated_post( $post_id, $code ) {
		$translations = self::translations( $post_id );

		return isset( $translations[ $code ] ) ? $translations[ $code ] : 0;
	}

	/**
	 * The term's translation into a language.
	 *
	 * @param int    $term_id
	 * @param string $code
	 * @return int The translation's id, or 0 if there is none.
	 */
	public static function translated_term( $term_id, $code ) {
		$translations = self::term_translations( $term_id );

		return isset( $translations[ $code ] ) ? $translations[ $code ] : 0;
	}

	/**
	 * The home page's address in a language, e.g. "https://example.com/en/".
	 *
	 * @param string $code
	 * @return string
	 */
	public static function home_url( $code ) {
		$code = self::clean( $code );
		$home = function_exists( 'home_url' ) ? home_url( '/' ) : '/';

		if ( self::UNKNOWN === $code ) {
			return $home;
		}

		if ( self::has_polylang() && function_exists( 'pll_home_url' ) ) {
			$url = pll_home_url( $code );
		} elseif ( self::has_filter( 'wpml_permalink' ) ) {
			$url = apply_filters( 'wpml_permalink', $home, $code );
		} else {
			$url = $home;
		}

		return is_string( $url ) && '' !== $url ? $url : $home;
	}

	/**
	 * A post's address in its own language.
	 *
	 * WPML builds a permalink in the current language, so a post asked for
	 * from a page in another language gets an address that is not its own;
	 * Polylang uses the post's. Taken here with the post's language switched
	 * in, which gives the same answer from both.
	 *
	 * @param int $post_id
	 * @return string
	 */
	public static function permalink( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 || ! function_exists( 'get_permalink' ) ) {
			return '';
		}

		$code     = self::for_post( $post_id, false );
		$switched = self::UNKNOWN !== $code && self::switch_to( $code );

		try {
			$url = get_permalink( $post_id );
		} finally {
			if ( $switched ) {
				self::restore();
			}
		}

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Put a post in a language, on its own (no translations yet).
	 *
	 * @param int    $post_id
	 * @param string $code
	 * @return bool Whether a translation plugin took it.
	 */
	public static function set_post_language( $post_id, $code ) {
		$post_id = (int) $post_id;
		$code    = self::clean( $code );

		if ( $post_id <= 0 || self::UNKNOWN === $code ) {
			return false;
		}

		if ( self::has_polylang() ) {
			if ( ! function_exists( 'pll_set_post_language' ) ) {
				return false;
			}

			pll_set_post_language( $post_id, $code );

			return true;
		}

		if ( self::has_filter( 'wpml_set_element_language_details' ) || self::has_action( 'wpml_set_element_language_details' ) ) {
			$type = function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : 'post';

			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'           => $post_id,
					'element_type'         => 'post_' . $type,
					'trid'                 => false,
					'language_code'        => $code,
					'source_language_code' => null,
				)
			);

			return true;
		}

		return false;
	}

	/**
	 * Make posts translations of each other: language code => post id.
	 *
	 * Each post is put in its language too. The first one listed is the
	 * original (see source_language()).
	 *
	 * @param array<string, int> $translations
	 * @return bool Whether a translation plugin took it.
	 */
	public static function link_translations( array $translations ) {
		$translations = array_filter( array_map( 'intval', $translations ) );

		if ( ! $translations ) {
			return false;
		}

		$codes  = array_keys( $translations );
		$source = $codes[0];

		if ( self::has_polylang() ) {
			if ( ! function_exists( 'pll_set_post_language' ) || ! function_exists( 'pll_save_post_translations' ) ) {
				return false;
			}

			foreach ( $translations as $code => $id ) {
				pll_set_post_language( $id, $code );
				self::set_source_language( $id, $code === $source ? '' : $source );
			}

			pll_save_post_translations( $translations );

			return true;
		}

		if ( ! self::has_filter( 'wpml_set_element_language_details' ) && ! self::has_action( 'wpml_set_element_language_details' ) ) {
			return false;
		}

		$type = function_exists( 'get_post_type' ) ? (string) get_post_type( $translations[ $source ] ) : 'post';
		$type = 'post_' . ( '' === $type ? 'post' : $type );
		$trid = false;

		foreach ( $translations as $code => $id ) {
			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'           => $id,
					'element_type'         => $type,
					'trid'                 => $trid,
					'language_code'        => $code,
					'source_language_code' => $code === $source ? null : $source,
				)
			);

			if ( false === $trid ) {
				$trid = apply_filters( 'wpml_element_trid', null, $translations[ $source ], $type );
			}
		}

		return true;
	}

	/**
	 * Put a term in a language, on its own.
	 *
	 * @param int    $term_id
	 * @param string $code
	 * @return bool
	 */
	public static function set_term_language( $term_id, $code ) {
		return self::link_term_translations( array( self::clean( $code ) => (int) $term_id ) );
	}

	/**
	 * Make terms translations of each other: language code => term id.
	 *
	 * @param array<string, int> $translations
	 * @return bool Whether a translation plugin took it.
	 */
	public static function link_term_translations( array $translations ) {
		$translations = array_filter( array_map( 'intval', $translations ) );
		unset( $translations[ self::UNKNOWN ] );

		if ( ! $translations ) {
			return false;
		}

		if ( self::has_polylang() ) {
			if ( ! function_exists( 'pll_set_term_language' ) ) {
				return false;
			}

			foreach ( $translations as $code => $id ) {
				pll_set_term_language( $id, $code );
			}

			if ( count( $translations ) > 1 && function_exists( 'pll_save_term_translations' ) ) {
				pll_save_term_translations( $translations );
			}

			return true;
		}

		if ( ! self::has_filter( 'wpml_set_element_language_details' ) && ! self::has_action( 'wpml_set_element_language_details' ) ) {
			return false;
		}

		$codes  = array_keys( $translations );
		$source = $codes[0];
		$trid   = false;

		foreach ( $translations as $code => $id ) {
			$term = self::term_taxonomy( $id );

			if ( ! $term ) {
				continue;
			}

			$type = 'tax_' . $term->taxonomy;

			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'           => (int) $term->term_taxonomy_id,
					'element_type'         => $type,
					'trid'                 => $trid,
					'language_code'        => $code,
					'source_language_code' => $code === $source ? null : $source,
				)
			);

			if ( false === $trid ) {
				$trid = apply_filters( 'wpml_element_trid', null, (int) $term->term_taxonomy_id, $type );
			}
		}

		return true;
	}

	/**
	 * Which language a post was translated from: '' for an original, a code
	 * for a translation, null when nothing knows.
	 *
	 * WPML records it. Polylang does not (its WPML layer guesses the lowest id
	 * is the original), so on Polylang it is read from post meta, which
	 * link_translations() and set_source_language() write; a site moving from
	 * WPML copies WPML's answer there before switching.
	 *
	 * @param int $post_id
	 * @return string|null
	 */
	public static function source_language( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return null;
		}

		if ( ! self::has_polylang() && self::has_filter( 'wpml_element_language_details' ) ) {
			$type    = function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : 'post';
			$details = apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => $post_id,
					'element_type' => '' === $type ? 'post' : $type,
				)
			);

			if ( ! is_object( $details ) || empty( $details->language_code ) ) {
				return null;
			}

			return self::clean( isset( $details->source_language_code ) ? (string) $details->source_language_code : '' );
		}

		if ( ! function_exists( 'metadata_exists' ) || ! function_exists( 'get_post_meta' ) || ! metadata_exists( 'post', $post_id, self::SOURCE_META ) ) {
			return null;
		}

		return self::clean( (string) get_post_meta( $post_id, self::SOURCE_META, true ) );
	}

	/**
	 * Record which language a post was translated from ('' for an original),
	 * where the translation plugin does not (Polylang).
	 *
	 * @param int    $post_id
	 * @param string $code
	 */
	public static function set_source_language( $post_id, $code ) {
		if ( (int) $post_id > 0 && function_exists( 'update_post_meta' ) ) {
			update_post_meta( (int) $post_id, self::SOURCE_META, self::clean( $code ) );
		}
	}

	/**
	 * Make a language the current one until restore() is called.
	 *
	 * Queries, links and translated strings follow the switched language.
	 * Calls nest: each restore() undoes the latest switch_to(). The locale
	 * WordPress loads its translation files for is not changed; use
	 * switch_to_locale( Language::locale_for( $code ) ) for that.
	 *
	 * @param string $code A language code, or Language::ALL for no language.
	 * @return bool Whether a translation plugin took the switch.
	 */
	public static function switch_to( $code ) {
		$code = self::clean( $code );

		if ( self::UNKNOWN === $code ) {
			return false;
		}

		if ( self::has_polylang() && function_exists( 'PLL' ) ) {
			$polylang = PLL();

			if ( ! is_object( $polylang ) || ! isset( $polylang->model ) ) {
				return false;
			}

			$language = self::ALL === $code ? null : $polylang->model->get_language( $code );

			if ( self::ALL !== $code && ! $language ) {
				return false;
			}

			self::$switched[]  = array( 'polylang', isset( $polylang->curlang ) ? $polylang->curlang : null );
			$polylang->curlang = $language;

			return true;
		}

		if ( self::has_filter( 'wpml_current_language' ) ) {
			self::$switched[] = array( 'wpml', apply_filters( 'wpml_current_language', null ) );
			do_action( 'wpml_switch_language', $code );

			return true;
		}

		return false;
	}

	/**
	 * Undo the latest switch_to().
	 *
	 * @return bool Whether there was a switch to undo.
	 */
	public static function restore() {
		if ( ! self::$switched ) {
			return false;
		}

		list( $system, $previous ) = array_pop( self::$switched );

		if ( 'polylang' === $system && function_exists( 'PLL' ) ) {
			PLL()->curlang = $previous;
		} elseif ( 'wpml' === $system ) {
			do_action( 'wpml_switch_language', $previous );
		}

		return true;
	}

	/**
	 * Register a string so it can be translated in the translation plugin's
	 * screens.
	 *
	 * Polylang lists only strings registered during the request that shows its
	 * Strings screen, so register on every admin request, not once.
	 *
	 * @param string $context Group the string is listed under, e.g. the plugin's name.
	 * @param string $name    The string's key within the group.
	 * @param string $value   The string in the default language.
	 */
	public static function register_string( $context, $name, $value ) {
		if ( self::has_polylang() ) {
			if ( function_exists( 'pll_register_string' ) ) {
				pll_register_string( $name, $value, $context );
			}

			return;
		}

		if ( self::has_filter( 'wpml_register_single_string' ) || self::has_action( 'wpml_register_single_string' ) ) {
			do_action( 'wpml_register_single_string', $context, $name, $value );
		}
	}

	/**
	 * A registered string in the current language, or in the one given.
	 *
	 * @param string      $value   The string in the default language.
	 * @param string      $context As registered.
	 * @param string      $name    As registered.
	 * @param string|null $code    Language code; the current language if null.
	 * @return string The translation, or $value if there is none.
	 */
	public static function translate_string( $value, $context, $name, $code = null ) {
		$translated = $value;

		if ( self::has_polylang() ) {
			if ( null !== $code && function_exists( 'pll_translate_string' ) ) {
				$translated = pll_translate_string( $value, $code );
			} elseif ( null === $code && function_exists( 'pll__' ) ) {
				$translated = pll__( $value );
			}
		} elseif ( self::has_filter( 'wpml_translate_single_string' ) ) {
			$translated = apply_filters( 'wpml_translate_single_string', $value, $context, $name, $code );
		}

		return is_string( $translated ) && '' !== $translated ? $translated : (string) $value;
	}

	/** The full locale of the current request, e.g. "lv_LV". */
	public static function locale() {
		if ( function_exists( 'determine_locale' ) ) {
			return (string) determine_locale();
		}

		return function_exists( 'get_locale' ) ? (string) get_locale() : '';
	}

	/**
	 * A locale reduced to its language part: "lv_LV" becomes "lv".
	 *
	 * @param string $locale
	 * @return string
	 */
	public static function normalize( $locale ) {
		$locale = self::clean( $locale );

		if ( self::UNKNOWN === $locale ) {
			return self::UNKNOWN;
		}

		$parts = preg_split( '/[_-]/', $locale );

		return strtolower( $parts[0] );
	}

	/**
	 * Whether Polylang is the translation plugin.
	 *
	 * Checked by its own functions, which WPML never defines; the reverse
	 * check (WPML's hooks) also passes on a Polylang site.
	 */
	private static function has_polylang() {
		return function_exists( 'pll_current_language' );
	}

	/** @return string */
	private static function from_wpml_current() {
		if ( ! self::has_filter( 'wpml_current_language' ) ) {
			return self::UNKNOWN;
		}

		$code = self::clean( apply_filters( 'wpml_current_language', null ) );

		// WPML's answer while every language is shown at once.
		return self::ALL === $code ? self::UNKNOWN : $code;
	}

	/** @return string */
	private static function from_polylang_current() {
		if ( ! self::has_polylang() ) {
			return self::UNKNOWN;
		}

		return self::clean( pll_current_language() );
	}

	/**
	 * @param int $post_id
	 * @return string
	 */
	private static function from_wpml_post( $post_id ) {
		if ( ! self::has_filter( 'wpml_post_language_details' ) ) {
			return self::UNKNOWN;
		}

		$details = apply_filters( 'wpml_post_language_details', null, $post_id );

		// WPML answers with a WP_Error for a post type it does not translate.
		if ( ! is_array( $details ) || empty( $details['language_code'] ) ) {
			return self::UNKNOWN;
		}

		return self::clean( $details['language_code'] );
	}

	/**
	 * @param int $post_id
	 * @return string
	 */
	private static function from_polylang_post( $post_id ) {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return self::UNKNOWN;
		}

		return self::clean( pll_get_post_language( $post_id ) );
	}

	/**
	 * A term's term_taxonomy_id and taxonomy, read from the table.
	 *
	 * Not through get_term(): WPML filters it to answer with the current
	 * language's translation, so a term asked about from another language
	 * would report the wrong language and the wrong translations. Without a
	 * database (tests), get_term() is the best there is.
	 *
	 * @param int $term_id
	 * @return object|null With term_taxonomy_id and taxonomy.
	 */
	private static function term_taxonomy( $term_id ) {
		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->term_taxonomy ) && method_exists( $wpdb, 'get_row' ) ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_id = %d LIMIT 1",
					(int) $term_id
				)
			);
		} elseif ( function_exists( 'get_term' ) ) {
			$row = get_term( (int) $term_id );
		} else {
			$row = null;
		}

		if ( ! is_object( $row ) || ! isset( $row->term_taxonomy_id, $row->taxonomy ) ) {
			return null;
		}

		return (object) array(
			'term_taxonomy_id' => (int) $row->term_taxonomy_id,
			'taxonomy'         => (string) $row->taxonomy,
		);
	}

	/** The locale configured for the site, ignoring the current request. */
	private static function site_locale() {
		if ( function_exists( 'get_locale' ) ) {
			return (string) get_locale();
		}

		return '';
	}

	/**
	 * @param string $code
	 * @param mixed  $locale
	 * @param mixed  $name
	 * @return array{code: string, locale: string, name: string}
	 */
	private static function language_entry( $code, $locale, $name ) {
		return array(
			'code'   => $code,
			'locale' => is_string( $locale ) ? $locale : '',
			'name'   => is_string( $name ) && '' !== $name ? $name : $code,
		);
	}

	/**
	 * Whether anything is listening, so an absent plugin is not mistaken for a
	 * plugin that answered with nothing.
	 *
	 * @param string $hook
	 * @return bool
	 */
	private static function has_filter( $hook ) {
		return function_exists( 'has_filter' ) && has_filter( $hook );
	}

	/**
	 * @param string $hook
	 * @return bool
	 */
	private static function has_action( $hook ) {
		return function_exists( 'has_action' ) && has_action( $hook );
	}

	/**
	 * @param mixed $value
	 * @return string
	 */
	private static function clean( $value ) {
		if ( ! is_string( $value ) ) {
			return self::UNKNOWN;
		}

		return trim( $value );
	}
}
