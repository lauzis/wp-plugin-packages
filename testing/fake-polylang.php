<?php
/**
 * A fake Polylang (free, 3.x) over LanguageFixture.
 *
 * Defines Polylang's API functions and PLL(), and registers the WPML hooks
 * the way Polylang's WPML compatibility layer does, with its differences:
 * - the current language is false (not 'all') while every language is shown;
 * - wpml_active_languages has no default_locale;
 * - a translation group's original is guessed as the lowest id;
 * - wpml_object_id answers null for any id while no language is current.
 * So code that still calls WPML's hooks can be tested on a Polylang site too.
 *
 * Load it through load.php, never together with the fake WPML.
 */

namespace Lauzis\WpPackages\Testing\Polylang {

	use Lauzis\WpPackages\Testing\LanguageFixture as F;

	/** One of Polylang's PLL_Language objects, reduced to what callers read. */
	function language_object( $code ) {
		if ( null === $code || ! isset( F::$languages[ $code ] ) ) {
			return null;
		}

		$language = F::$languages[ $code ];

		return (object) array(
			'slug'    => $code,
			'locale'  => $language['locale'],
			'name'    => $language['name'],
			'term_id' => 1 + array_search( $code, array_keys( F::$languages ), true ),
			'is_rtl'  => 0,
		);
	}

	class Model {
		public function get_language( $code ) {
			if ( is_object( $code ) && isset( $code->slug ) ) {
				$code = $code->slug;
			}

			$language = language_object( is_string( $code ) ? $code : null );

			return $language ? $language : false;
		}
	}

	/** PLL(): curlang reads and writes the fixture's current language. */
	class Polylang {
		/** @var Model */
		public $model;

		public function __construct() {
			$this->model = new Model();
		}

		public function __get( $name ) {
			return 'curlang' === $name ? language_object( F::$current ) : null;
		}

		public function __set( $name, $value ) {
			if ( 'curlang' === $name ) {
				F::$current = is_object( $value ) && isset( $value->slug ) ? $value->slug : null;
			}
		}

		public function __isset( $name ) {
			return 'curlang' === $name && null !== F::$current;
		}
	}

	/** The language a switch with no language goes back to (an object or null). */
	function original_language( $set = false, $value = null ) {
		static $original = false;

		if ( $set ) {
			$original = $value;
		}

		return $original;
	}

	// ----------------------------------------------- Polylang's WPML layer --

	function wpml_active_languages( $empty = null, $args = array() ) {
		$languages = array();

		foreach ( F::$languages as $code => $language ) {
			$object = language_object( $code );

			$languages[ $code ] = array(
				'id'               => $object->term_id,
				'active'           => $code === F::$current ? 1 : 0,
				'native_name'      => $language['name'],
				'missing'          => 0,
				'translated_name'  => '',
				'language_code'    => $code,
				'country_flag_url' => '',
				'url'              => 'https://example.test/' . ( $code === F::$default ? '' : $code . '/' ),
			);
		}

		return $languages;
	}

	function wpml_post_language_details( $empty, $post_id ) {
		$code = \pll_get_post_language( (int) $post_id );

		if ( false === $code ) {
			return array();
		}

		return array(
			'language_code'      => $code,
			'locale'             => F::$languages[ $code ]['locale'],
			'text_direction'     => false,
			'display_name'       => F::$languages[ $code ]['name'],
			'native_name'        => F::$languages[ $code ]['name'],
			'different_language' => \pll_current_language() !== $code,
		);
	}

	function is_translated_taxonomy( $type ) {
		if ( in_array( $type, array( 'category', 'post_tag' ), true ) ) {
			return true;
		}

		foreach ( F::$terms as $term ) {
			if ( $term['taxonomy'] === $type ) {
				return true;
			}
		}

		return false;
	}

	function wpml_element_language_code( $empty, $args ) {
		$type = $args['element_type'];
		$id   = (int) $args['element_id'];

		if ( 'term' === $type || is_translated_taxonomy( $type ) ) {
			$term = F::term_from_tt( $id );
			$code = \pll_get_term_language( $term ? $term : $id );

			return is_string( $code ) ? $code : null;
		}

		$code = \pll_get_post_language( $id );

		return is_string( $code ) ? $code : null;
	}

	function icl_object_id( $id, $type = 'post', $return_original = false, $lang = null ) {
		if ( empty( $id ) ) {
			return null;
		}

		$id   = (int) $id;
		$lang = $lang ? $lang : \pll_current_language();

		if ( empty( $lang ) ) {
			return $return_original ? $id : null;
		}

		if ( is_translated_taxonomy( $type ) ) {
			$translation = \pll_get_term( $id, $lang );
		} else {
			$translation = \pll_get_post( $id, $lang );
		}

		if ( empty( $translation ) ) {
			return $return_original ? $id : null;
		}

		return (int) $translation;
	}

	function wpml_switch_language( $lang = null ) {
		if ( false === original_language() ) {
			original_language( true, language_object( F::$current ) );
		}

		if ( empty( $lang ) ) {
			\PLL()->curlang = original_language();
		} elseif ( 'all' === $lang ) {
			\PLL()->curlang = null;
		} elseif ( in_array( $lang, \pll_languages_list(), true ) ) {
			\PLL()->curlang = \PLL()->model->get_language( $lang );
		}
	}

	/** Polylang's trid is the translation group term's id. */
	function trid_of( $group ) {
		return 1 + ( crc32( $group ) % 100000 );
	}

	function wpml_element_trid( $empty, $element_id, $element_type = 'post_post' ) {
		if ( 0 === strpos( $element_type, 'tax_' ) ) {
			$term = F::term_from_tt( $element_id );

			return $term ? trid_of( F::$terms[ $term ]['group'] ) : 0;
		}

		$id = (int) $element_id;

		return isset( F::$posts[ $id ] ) ? trid_of( F::$posts[ $id ]['group'] ) : 0;
	}

	function wpml_get_element_translations( $empty, $trid, $element_type = 'post_post' ) {
		$taxonomy = 0 === strpos( $element_type, 'tax_' );
		$items    = $taxonomy ? F::$terms : F::$posts;
		$group    = array();

		foreach ( $items as $id => $item ) {
			if ( trid_of( $item['group'] ) === (int) $trid ) {
				$group[ $item['lang'] ] = $id;
			}
		}

		if ( ! $group ) {
			return array();
		}

		// "We suppose that the original is the first post created."
		$original    = min( $group );
		$source_lang = array_search( $original, $group, true );
		$found       = array();

		foreach ( $group as $lang => $id ) {
			$found[ $lang ] = (object) array(
				'translation_id'       => $id,
				'language_code'        => $lang,
				'element_id'           => $taxonomy ? $id + 1000 : $id,
				'source_language_code' => $id === $original ? null : $source_lang,
				'element_type'         => $element_type,
				'original'             => $id === $original ? '1' : '0',
				'trid'                 => (int) $trid,
			);
		}

		return $found;
	}

	function wpml_permalink( $url, $lang = '' ) {
		$lang = $lang ? $lang : \pll_current_language();
		$path = 0 === strpos( (string) $url, F::HOME ) ? substr( (string) $url, strlen( F::HOME ) ) : null;

		if ( null === $path || ! $lang ) {
			return $url;
		}

		foreach ( array_keys( F::$languages ) as $code ) {
			if ( 0 === strpos( $path, $code . '/' ) ) {
				$path = substr( $path, strlen( $code ) + 1 );
				break;
			}
		}

		return F::home( $lang ) . $path;
	}

	/** Polylang builds a post's address in the post's own language. */
	function post_link( $url, $post_id = 0 ) {
		$lang = \pll_get_post_language( (int) $post_id );

		return $lang ? wpml_permalink( $url, $lang ) : $url;
	}

	function wpml_register_single_string( $context, $name, $value ) {
		\pll_register_string( $name, $value, $context );
	}

	function wpml_translate_single_string( $value, $context, $name, $lang = null ) {
		return $lang ? \pll_translate_string( $value, $lang ) : \pll__( $value );
	}

	function register_hooks() {
		$filters = array(
			'wpml_current_language'         => array( 'pll_current_language', 0 ),
			'wpml_default_language'         => array( 'pll_default_language', 0 ),
			'wpml_active_languages'         => array( __NAMESPACE__ . '\\wpml_active_languages', 2 ),
			'wpml_post_language_details'    => array( __NAMESPACE__ . '\\wpml_post_language_details', 2 ),
			'wpml_element_language_code'    => array( __NAMESPACE__ . '\\wpml_element_language_code', 2 ),
			'wpml_object_id'                => array( __NAMESPACE__ . '\\icl_object_id', 4 ),
			'wpml_element_trid'             => array( __NAMESPACE__ . '\\wpml_element_trid', 3 ),
			'wpml_get_element_translations' => array( __NAMESPACE__ . '\\wpml_get_element_translations', 3 ),
			'wpml_translate_single_string'  => array( __NAMESPACE__ . '\\wpml_translate_single_string', 4 ),
			'wpml_permalink'                => array( __NAMESPACE__ . '\\wpml_permalink', 2 ),
			'post_link'                     => array( __NAMESPACE__ . '\\post_link', 2 ),
		);

		foreach ( $filters as $hook => $callback ) {
			if ( ! has_filter( $hook ) ) {
				add_filter( $hook, $callback[0], 10, $callback[1] );
			}
		}

		$actions = array(
			'wpml_switch_language'        => array( __NAMESPACE__ . '\\wpml_switch_language', 1 ),
			'wpml_register_single_string' => array( __NAMESPACE__ . '\\wpml_register_single_string', 3 ),
		);

		foreach ( $actions as $hook => $callback ) {
			if ( ! has_filter( $hook ) ) {
				add_action( $hook, $callback[0], 10, $callback[1] );
			}
		}
	}
}

namespace Lauzis\WpPackages\Testing {

	/** Called by LanguageFixture::reset(): hooks again, in case the suite cleared them. */
	function on_reset() {
		Polylang\original_language( true, false );
		Polylang\register_hooks();
	}
}

namespace {

	use Lauzis\WpPackages\Testing\LanguageFixture as F;

	if ( ! defined( 'POLYLANG_VERSION' ) ) {
		define( 'POLYLANG_VERSION', '3.9.2-fake' );
	}

	function PLL() {
		static $polylang = null;

		if ( null === $polylang ) {
			$polylang = new Lauzis\WpPackages\Testing\Polylang\Polylang();
		}

		return $polylang;
	}

	function pll_current_language( $field = 'slug' ) {
		$language = Lauzis\WpPackages\Testing\Polylang\language_object( F::$current );

		if ( ! $language ) {
			return false;
		}

		return 'OBJECT' === $field ? $language : ( isset( $language->$field ) ? $language->$field : false );
	}

	function pll_default_language( $field = 'slug' ) {
		$language = Lauzis\WpPackages\Testing\Polylang\language_object( F::$default );

		if ( ! $language ) {
			return false;
		}

		return 'OBJECT' === $field ? $language : ( isset( $language->$field ) ? $language->$field : false );
	}

	function pll_languages_list( $args = array() ) {
		$field = isset( $args['fields'] ) ? $args['fields'] : 'slug';
		$list  = array();

		foreach ( array_keys( F::$languages ) as $code ) {
			$language = Lauzis\WpPackages\Testing\Polylang\language_object( $code );
			$list[]   = '' === $field ? $language : $language->$field;
		}

		return $list;
	}

	function pll_get_post_language( $post_id, $field = 'slug' ) {
		$post_id = (int) $post_id;

		if ( ! isset( F::$posts[ $post_id ] ) ) {
			return false;
		}

		$language = Lauzis\WpPackages\Testing\Polylang\language_object( F::$posts[ $post_id ]['lang'] );

		return $language->$field;
	}

	function pll_get_term_language( $term_id, $field = 'slug' ) {
		$term_id = (int) $term_id;

		if ( ! isset( F::$terms[ $term_id ] ) ) {
			return false;
		}

		$language = Lauzis\WpPackages\Testing\Polylang\language_object( F::$terms[ $term_id ]['lang'] );

		return $language->$field;
	}

	function pll_get_post_translations( $post_id ) {
		return F::post_group( (int) $post_id );
	}

	function pll_get_term_translations( $term_id ) {
		return F::term_group( (int) $term_id );
	}

	function pll_get_post( $post_id, $lang = '' ) {
		$lang  = $lang ? $lang : pll_current_language();
		$group = F::post_group( (int) $post_id );

		if ( ! $lang ) {
			return false;
		}

		return isset( $group[ $lang ] ) ? $group[ $lang ] : 0;
	}

	function pll_get_term( $term_id, $lang = '' ) {
		$lang  = $lang ? $lang : pll_current_language();
		$group = F::term_group( (int) $term_id );

		if ( ! $lang ) {
			return false;
		}

		return isset( $group[ $lang ] ) ? $group[ $lang ] : 0;
	}

	function pll_set_post_language( $post_id, $lang ) {
		$post_id = (int) $post_id;
		$type    = isset( F::$posts[ $post_id ] ) ? F::$posts[ $post_id ]['type'] : 'post';

		F::post( $post_id, $lang, $type );
	}

	function pll_set_term_language( $term_id, $lang ) {
		$term_id  = (int) $term_id;
		$taxonomy = isset( F::$terms[ $term_id ] ) ? F::$terms[ $term_id ]['taxonomy'] : 'category';

		F::term( $term_id, $lang, $taxonomy );
	}

	function pll_save_post_translations( $translations ) {
		$group = 'post-' . min( $translations );

		foreach ( $translations as $lang => $id ) {
			$type = isset( F::$posts[ $id ] ) ? F::$posts[ $id ]['type'] : 'post';
			F::post( $id, $lang, $type, $group );
		}

		return $translations;
	}

	function pll_save_term_translations( $translations ) {
		$group = 'term-' . min( $translations );

		foreach ( $translations as $lang => $id ) {
			$taxonomy = isset( F::$terms[ $id ] ) ? F::$terms[ $id ]['taxonomy'] : 'category';
			F::term( $id, $lang, $taxonomy, $group );
		}

		return $translations;
	}

	function pll_home_url( $lang = '' ) {
		$lang = $lang ? $lang : pll_current_language();

		return F::home( $lang ? $lang : null );
	}

	function pll_is_translated_post_type( $post_type ) {
		return true;
	}

	function pll_is_translated_taxonomy( $taxonomy ) {
		return Lauzis\WpPackages\Testing\Polylang\is_translated_taxonomy( $taxonomy );
	}

	function pll_register_string( $name, $string, $context = 'Polylang', $multiline = false ) {
		F::$registered[ $context . '|' . $name ] = array(
			'context' => $context,
			'name'    => $name,
			'value'   => $string,
		);
	}

	function pll__( $string ) {
		return F::translate( $string, pll_current_language() ?: null );
	}

	function pll_translate_string( $string, $lang ) {
		return F::translate( $string, $lang );
	}

	Lauzis\WpPackages\Testing\Polylang\register_hooks();
}
