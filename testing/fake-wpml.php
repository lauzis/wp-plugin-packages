<?php
/**
 * A fake WPML (with String Translation) over LanguageFixture.
 *
 * Answers the hooks the way WPML 4.x does, including where it differs from
 * Polylang's copy of them:
 * - the current language is 'all' while every language is shown;
 * - wpml_active_languages has default_locale;
 * - a term is known by its term_taxonomy_id;
 * - a translation group's original is the post that was created first, not
 *   the one with the lowest id;
 * - wpml_object_id returns the id itself, translated or not, for a type it
 *   does not translate (here: anything not in the fixture).
 *
 * Load it through load.php, never together with the fake Polylang.
 */

namespace Lauzis\WpPackages\Testing\Wpml;

use Lauzis\WpPackages\Testing\LanguageFixture as F;

if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
	define( 'ICL_SITEPRESS_VERSION', '4.7.0-fake' );
}

/** The language a switch with no language goes back to. */
function original_language( $set = false, $value = null ) {
	static $original = false;

	if ( $set ) {
		$original = $value;
	}

	return $original;
}

function current_language() {
	return null === F::$current ? 'all' : F::$current;
}

function default_language() {
	return F::$default;
}

function active_languages( $empty = null, $args = array() ) {
	$languages = array();
	$id        = 0;

	foreach ( F::$languages as $code => $language ) {
		$languages[ $code ] = array(
			'code'            => $code,
			'id'              => ++$id,
			'native_name'     => $language['name'],
			'major'           => 1,
			'active'          => $code === F::$current ? 1 : 0,
			'default_locale'  => $language['locale'],
			'encode_url'      => 0,
			'tag'             => str_replace( '_', '-', strtolower( $language['locale'] ) ),
			'translated_name' => $language['name'],
			'language_code'   => $code,
			'missing'         => 0,
			'url'             => 'https://example.test/' . ( $code === F::$default ? '' : $code . '/' ),
		);
	}

	return $languages;
}

function post_language_details( $empty, $post_id ) {
	$post_id = (int) $post_id;

	if ( ! isset( F::$posts[ $post_id ] ) ) {
		// WPML answers a WP_Error here; callers must not take it for a language.
		return class_exists( 'WP_Error' ) ? new \WP_Error( 'invalid_post', 'Invalid post' ) : null;
	}

	$code = F::$posts[ $post_id ]['lang'];

	return array(
		'language_code'      => $code,
		'locale'             => F::$languages[ $code ]['locale'],
		'text_direction'     => false,
		'display_name'       => F::$languages[ $code ]['name'],
		'native_name'        => F::$languages[ $code ]['name'],
		'different_language' => $code !== F::$current,
	);
}

/** Whether a WPML element type names a taxonomy. */
function is_taxonomy_type( $type ) {
	if ( 0 === strpos( (string) $type, 'tax_' ) ) {
		return true;
	}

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

function element_language_code( $empty, $args ) {
	$id   = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
	$type = isset( $args['element_type'] ) ? (string) $args['element_type'] : 'post';

	if ( is_taxonomy_type( $type ) ) {
		$term = F::term_from_tt( $id );

		return $term ? F::$terms[ $term ]['lang'] : null;
	}

	return isset( F::$posts[ $id ] ) ? F::$posts[ $id ]['lang'] : null;
}

function object_id( $id, $type = 'post', $return_original = false, $lang = null ) {
	$id   = (int) $id;
	$lang = $lang ? $lang : F::$current;

	if ( is_taxonomy_type( $type ) ) {
		if ( ! isset( F::$terms[ $id ] ) ) {
			return $id;
		}

		$group = F::term_group( $id );
	} else {
		if ( ! isset( F::$posts[ $id ] ) ) {
			return $id;
		}

		$group = F::post_group( $id );
	}

	if ( null !== $lang && isset( $group[ $lang ] ) ) {
		return $group[ $lang ];
	}

	return $return_original ? $id : null;
}

function switch_language( $lang = null ) {
	if ( false === original_language() ) {
		original_language( true, F::$current );
	}

	if ( empty( $lang ) ) {
		F::$current = original_language();
	} elseif ( 'all' === $lang ) {
		F::$current = null;
	} elseif ( isset( F::$languages[ $lang ] ) ) {
		F::$current = $lang;
	}
}

/** A translation group's id: WPML's "trid". */
function trid_of( $group ) {
	return 1 + ( crc32( $group ) % 100000 );
}

function element_trid( $empty, $element_id, $element_type = 'post_post' ) {
	if ( 0 === strpos( $element_type, 'tax_' ) ) {
		$term = F::term_from_tt( $element_id );

		return $term ? trid_of( F::$terms[ $term ]['group'] ) : null;
	}

	$id = (int) $element_id;

	return isset( F::$posts[ $id ] ) ? trid_of( F::$posts[ $id ]['group'] ) : null;
}

function element_translations( $empty, $trid, $element_type = 'post_post' ) {
	$taxonomy = 0 === strpos( $element_type, 'tax_' );
	$items    = $taxonomy ? F::$terms : F::$posts;
	$found    = array();

	// As recorded, else insertion order: the first of the group is the original.
	foreach ( $items as $id => $item ) {
		if ( trid_of( $item['group'] ) !== (int) $trid ) {
			continue;
		}

		if ( $taxonomy ) {
			$original = ! $found;
			$source   = $original ? null : reset( $found )->language_code;
		} else {
			$source   = F::source_of( $id );
			$original = '' === $source;
			$source   = $original ? null : $source;
		}

		$found[ $item['lang'] ] = (object) array(
			'translation_id'       => count( $found ) + 1,
			'language_code'        => $item['lang'],
			'element_id'           => $taxonomy ? $id + 1000 : $id,
			'source_language_code' => $source,
			'element_type'         => $element_type,
			'original'             => $original ? '1' : '0',
			'trid'                 => (int) $trid,
		);
	}

	return $found;
}

/**
 * WPML answers get_term() with the current language's translation of the term
 * ("adjust IDs"), so code that reads a term's language through get_term()
 * gets the wrong one. Reproduced here.
 */
function adjust_term( $term ) {
	if ( ! is_object( $term ) || ! isset( $term->term_id ) || null === F::$current ) {
		return $term;
	}

	$group = F::term_group( (int) $term->term_id );

	if ( ! isset( $group[ F::$current ] ) || $group[ F::$current ] === (int) $term->term_id ) {
		return $term;
	}

	$id = $group[ F::$current ];

	return (object) array(
		'term_id'          => $id,
		'term_taxonomy_id' => $id + 1000,
		'taxonomy'         => F::$terms[ $id ]['taxonomy'],
	);
}

/** The object WPML answers wpml_element_language_details with. */
function element_language_details( $empty, $args ) {
	$id   = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
	$type = isset( $args['element_type'] ) ? (string) $args['element_type'] : 'post';

	if ( is_taxonomy_type( $type ) || ! isset( F::$posts[ $id ] ) ) {
		return null;
	}

	$source = F::source_of( $id );

	return (object) array(
		'element_id'           => $id,
		'trid'                 => trid_of( F::$posts[ $id ]['group'] ),
		'language_code'        => F::$posts[ $id ]['lang'],
		'source_language_code' => '' === $source ? null : $source,
	);
}

/** Moves an address of this site into a language, as wpml_permalink does. */
function permalink( $url, $lang = null ) {
	$lang = $lang ? $lang : F::$current;
	$path = 0 === strpos( (string) $url, F::HOME ) ? substr( (string) $url, strlen( F::HOME ) ) : null;

	if ( null === $path ) {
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

/**
 * WPML builds a post's address in the current language, not the post's: the
 * quirk Language::permalink() works around.
 */
function post_link( $url, $post_id = 0 ) {
	return permalink( $url, F::$current );
}

function set_element_language_details( $args ) {
	$id   = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
	$type = isset( $args['element_type'] ) ? (string) $args['element_type'] : 'post_post';
	$lang = isset( $args['language_code'] ) ? (string) $args['language_code'] : F::$default;
	$trid = isset( $args['trid'] ) ? (int) $args['trid'] : 0;

	$source = isset( $args['source_language_code'] ) && $args['source_language_code'] ? (string) $args['source_language_code'] : '';

	if ( 0 === strpos( $type, 'tax_' ) ) {
		$term  = F::term_from_tt( $id );
		$term  = $term ? $term : $id - 1000;
		$group = 'term-' . $term;

		foreach ( F::$terms as $item ) {
			if ( $trid && trid_of( $item['group'] ) === $trid ) {
				$group = $item['group'];
			}
		}

		F::term( $term, $lang, substr( $type, 4 ), $group );

		return;
	}

	$group = 'post-' . $id;

	foreach ( F::$posts as $item ) {
		if ( $trid && trid_of( $item['group'] ) === $trid ) {
			$group = $item['group'];
		}
	}

	F::post( $id, $lang, substr( $type, 5 ), $group );
	F::source( $id, $source );
}

function register_single_string( $context, $name, $value ) {
	F::$registered[ $context . '|' . $name ] = array(
		'context' => $context,
		'name'    => $name,
		'value'   => $value,
	);
}

function translate_single_string( $value, $context, $name, $lang = null ) {
	return F::translate( $value, $lang ? $lang : F::$current );
}

function register_hooks() {
	$hooks = array(
		'wpml_current_language'             => array( __NAMESPACE__ . '\\current_language', 0 ),
		'wpml_default_language'             => array( __NAMESPACE__ . '\\default_language', 0 ),
		'wpml_active_languages'             => array( __NAMESPACE__ . '\\active_languages', 2 ),
		'wpml_post_language_details'        => array( __NAMESPACE__ . '\\post_language_details', 2 ),
		'wpml_element_language_code'        => array( __NAMESPACE__ . '\\element_language_code', 2 ),
		'wpml_object_id'                    => array( __NAMESPACE__ . '\\object_id', 4 ),
		'wpml_element_trid'                 => array( __NAMESPACE__ . '\\element_trid', 3 ),
		'wpml_get_element_translations'     => array( __NAMESPACE__ . '\\element_translations', 3 ),
		'wpml_translate_single_string'      => array( __NAMESPACE__ . '\\translate_single_string', 4 ),
		'wpml_element_language_details'     => array( __NAMESPACE__ . '\\element_language_details', 2 ),
		'wpml_permalink'                    => array( __NAMESPACE__ . '\\permalink', 2 ),
		'post_link'                         => array( __NAMESPACE__ . '\\post_link', 2 ),
		'get_term'                          => array( __NAMESPACE__ . '\\adjust_term', 1 ),
	);

	foreach ( $hooks as $hook => $callback ) {
		if ( ! has_filter( $hook ) ) {
			add_filter( $hook, $callback[0], 10, $callback[1] );
		}
	}

	$actions = array(
		'wpml_switch_language'              => array( __NAMESPACE__ . '\\switch_language', 1 ),
		'wpml_set_element_language_details' => array( __NAMESPACE__ . '\\set_element_language_details', 1 ),
		'wpml_register_single_string'       => array( __NAMESPACE__ . '\\register_single_string', 3 ),
	);

	foreach ( $actions as $hook => $callback ) {
		if ( ! has_filter( $hook ) ) {
			add_action( $hook, $callback[0], 10, $callback[1] );
		}
	}
}

namespace Lauzis\WpPackages\Testing;

/** Called by LanguageFixture::reset(): hooks again, in case the suite cleared them. */
function on_reset() {
	Wpml\original_language( true, false );
	Wpml\register_hooks();
}

Wpml\register_hooks();
