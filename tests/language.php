<?php
/**
 * Language, tested the same way against each translation plugin.
 *
 *     LANG_BACKEND=wpml     php tests/language.php
 *     LANG_BACKEND=polylang php tests/language.php
 *     LANG_BACKEND=none     php tests/language.php
 *
 * One backend per process, as on a real site. composer test runs all three.
 * The expectations are the same for WPML and Polylang: a plugin that asks
 * Language gets the same answers on either. Where a site with no plugin
 * answers differently, the check says so.
 */

use Lauzis\WpPackages\I18n\Language;
use Lauzis\WpPackages\Testing\LanguageFixture as F;

$backend = getenv( 'LANG_BACKEND' ) ?: 'none';

// ------------------------------------------------------- WordPress stubs --

$GLOBALS['filters']     = array();
$GLOBALS['locale']      = 'lv_LV';
$GLOBALS['site_locale'] = 'lv_LV';

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][] = array( $cb, $args );

	return true;
}

function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	return add_filter( $hook, $cb, $prio, $args );
}

function has_filter( $hook, $cb = false ) {
	return ! empty( $GLOBALS['filters'][ $hook ] );
}

function has_action( $hook, $cb = false ) {
	return has_filter( $hook, $cb );
}

function remove_all_filters( $hook ) {
	unset( $GLOBALS['filters'][ $hook ] );
}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as list( $cb, $count ) ) {
		$value = call_user_func_array( $cb, array_slice( array_merge( array( $value ), $args ), 0, $count ) );
	}

	return $value;
}

function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as list( $cb, $count ) ) {
		call_user_func_array( $cb, array_slice( $args, 0, $count ) );
	}
}

function determine_locale() { return $GLOBALS['locale']; }
function get_locale() { return $GLOBALS['site_locale']; }

require dirname( __DIR__ ) . '/src/I18n/Language.php';
require dirname( __DIR__ ) . '/testing/load.php';

Lauzis\WpPackages\Testing\load_language_backend( $backend );

require dirname( __DIR__ ) . '/testing/wp-functions.php';

/** The term_taxonomy table, from the fixture: all Language reads from wpdb. */
$GLOBALS['wpdb'] = new class() {
	public $term_taxonomy = 'wp_term_taxonomy';

	public function prepare( $query, ...$args ) {
		return vsprintf( $query, $args );
	}

	public function get_row( $query ) {
		if ( ! preg_match( '/term_id = (\d+)/', $query, $m ) || ! isset( F::$terms[ (int) $m[1] ] ) ) {
			return null;
		}

		return (object) array(
			'term_taxonomy_id' => (int) $m[1] + 1000,
			'taxonomy'         => F::$terms[ (int) $m[1] ]['taxonomy'],
		);
	}
};

// ------------------------------------------------------------------ runner --

$pass = 0;
$fail = 0;

function check( $label, $got, $want ) {
	global $pass, $fail, $backend;

	if ( $got === $want ) {
		$pass++;
		echo "  ok   $label\n";

		return;
	}

	$fail++;
	echo "  FAIL [$backend] $label\n";
	echo "         expected: " . var_export( $want, true ) . "\n";
	echo "         actual:   " . var_export( $got, true ) . "\n";
}

function section( $title ) {
	global $backend;
	echo "\n[$backend] $title\n";
}

/** The same site for every section: four languages, Latvian the default. */
function site() {
	F::reset(
		array(
			'lv' => array( 'locale' => 'lv', 'name' => 'Latviešu' ),
			'en' => array( 'locale' => 'en_US', 'name' => 'English' ),
			'ru' => array( 'locale' => 'ru_RU', 'name' => 'Русский' ),
			'es' => array( 'locale' => 'es_ES', 'name' => 'Español' ),
		),
		'lv'
	);

	// A worksheet in three languages. The Latvian one has the highest id:
	// it was translated later than the English it now stands in for.
	F::post( 30, 'lv', 'post', 'worksheet' );
	F::post( 12, 'en', 'post', 'worksheet' );
	F::post( 20, 'ru', 'post', 'worksheet' );
	// A page only in Latvian.
	F::post( 40, 'lv', 'page' );
	// A category in two languages.
	F::term( 5, 'lv', 'category', 'animals' );
	F::term( 6, 'en', 'category', 'animals' );

	F::string_translation( 'Download', array( 'en' => 'Download', 'ru' => 'Скачать', 'lv' => 'Lejupielādēt' ) );
	F::string_translation( 'Lejupielādēt', array( 'en' => 'Download', 'ru' => 'Скачать', 'es' => 'Descargar' ) );
}

$multi = 'none' !== $backend;

// -------------------------------------------------------------- the tests --

section( 'which plugin answers' );
site();
check( 'source', Language::source(), $multi ? $backend : 'none' );

section( 'the site and the request' );
site();
check( 'current', Language::current(), 'lv' );
check( 'default', Language::default_language(), 'lv' );
check( 'available', Language::available(), $multi ? array( 'lv', 'en', 'ru', 'es' ) : array( 'lv' ) );
check( 'multilingual', Language::is_multilingual(), $multi );
check(
	'languages, with locale and name',
	Language::languages()['lv'] ?? null,
	array( 'code' => 'lv', 'locale' => $multi ? 'lv' : 'lv_LV', 'name' => $multi ? 'Latviešu' : 'lv' )
);
check( 'a code resolves to its locale', Language::locale_for( 'ru' ), $multi ? 'ru_RU' : 'ru' );
check( "the current language's locale", Language::locale_for( 'lv' ), $multi ? 'lv' : 'lv_LV' );
check( 'an unknown code is returned as given', Language::locale_for( 'xx' ), 'xx' );

section( 'posts' );
site();
check( 'a post in Russian', Language::for_post( 20 ), $multi ? 'ru' : 'lv' );
check( 'a page in Latvian', Language::for_post( 40 ), 'lv' );
check( 'a post the plugin does not know falls back to the request', Language::for_post( 999 ), 'lv' );
check( 'or to nothing, when asked not to', Language::for_post( 999, false ), '' );
check( 'without a plugin nothing knows a post', Language::for_post( 30, false ), $multi ? 'lv' : '' );
check(
	'translations, the post itself included',
	Language::translations( 12 ),
	$multi ? array( 'en' => 12, 'lv' => 30, 'ru' => 20 ) : array( 'lv' => 12 )
);
check( 'a page with no translations is its own', Language::translations( 40 ), array( 'lv' => 40 ) );
check( 'translation into Russian', Language::translated_post( 30, 'ru' ), $multi ? 20 : 0 );
check( 'no Spanish translation', Language::translated_post( 30, 'es' ), 0 );

section( 'terms' );
site();
check( 'a category in English', Language::for_term( 6 ), $multi ? 'en' : '' );
check( 'a term the plugin does not know', Language::for_term( 999 ), '' );
check( 'term translations', Language::term_translations( 5 ), $multi ? array( 'en' => 6, 'lv' => 5 ) : array() );
check( 'term translation into English', Language::translated_term( 5, 'en' ), $multi ? 6 : 0 );
F::$current = 'en';
// WPML answers get_term( 5 ) with the English term 6 while English is current.
check( 'asked from another language, a term keeps its own', Language::for_term( 5 ), $multi ? 'lv' : '' );
check( 'and its translations', Language::term_translations( 5 ), $multi ? array( 'en' => 6, 'lv' => 5 ) : array() );
$saved_wpdb = $GLOBALS['wpdb'];
unset( $GLOBALS['wpdb'] );
check( 'without a database, get_term() is all there is', Language::for_term( 6 ), $multi ? 'en' : '' );
$GLOBALS['wpdb'] = $saved_wpdb;
F::$current = 'lv';

section( 'switching' );
site();
check( 'switching to Russian is taken', Language::switch_to( 'ru' ), $multi );
check( 'current follows', Language::current(), $multi ? 'ru' : 'lv' );
Language::switch_to( 'en' );
check( 'nested switch', Language::current(), $multi ? 'en' : 'lv' );
Language::restore();
check( 'restore goes back one step', Language::current(), $multi ? 'ru' : 'lv' );
Language::restore();
check( 'and to where it started', Language::current(), 'lv' );
check( 'nothing more to restore', Language::restore(), false );

Language::switch_to( Language::ALL );
check( 'all languages: no current language, the locale answers', Language::current(), 'lv' );
Language::restore();
check( 'restored from all languages', Language::current(), 'lv' );

if ( 'polylang' === $backend ) {
	check( 'an unknown language is refused', Language::switch_to( 'xx' ), false );
	check( 'and nothing was pushed', Language::restore(), false );
}

section( 'strings' );
site();
Language::register_string( 'lonsda', 'button', 'Lejupielādēt' );
check(
	'registered with the plugin',
	F::$registered['lonsda|button'] ?? null,
	$multi ? array( 'context' => 'lonsda', 'name' => 'button', 'value' => 'Lejupielādēt' ) : null
);
check( 'in the current language', Language::translate_string( 'Lejupielādēt', 'lonsda', 'button' ), 'Lejupielādēt' );
check( 'in a language asked for', Language::translate_string( 'Lejupielādēt', 'lonsda', 'button', 'es' ), $multi ? 'Descargar' : 'Lejupielādēt' );
Language::switch_to( 'ru' );
check( 'follows a switch', Language::translate_string( 'Lejupielādēt', 'lonsda', 'button' ), $multi ? 'Скачать' : 'Lejupielādēt' );
Language::restore();
check( 'no translation: the original', Language::translate_string( 'Lejupielādēt', 'lonsda', 'button', 'xx' ), 'Lejupielādēt' );

section( 'addresses' );
site();
check( 'home in the default language', Language::home_url( 'lv' ), 'https://example.test/' );
check( 'home in another', Language::home_url( 'ru' ), $multi ? 'https://example.test/ru/' : 'https://example.test/' );
check( 'home with no language', Language::home_url( '' ), 'https://example.test/' );
F::$current = 'en';
check(
	"a post's address is in its own language, asked from another",
	Language::permalink( 20 ),
	$multi ? 'https://example.test/ru/?p=20' : 'https://example.test/?p=20'
);
check( 'and the language being viewed is left as it was', Language::current(), $multi ? 'en' : 'lv' );

section( 'writing languages' );
site();
F::post( 50, 'lv' );
F::post( 51, 'lv' );
F::post( 52, 'lv' );
check( 'a post put in a language', Language::set_post_language( 51, 'ru' ), $multi );
check( 'is in it', Language::for_post( 51, false ), $multi ? 'ru' : '' );
check( 'posts linked as translations', Language::link_translations( array( 'lv' => 50, 'ru' => 51, 'en' => 52 ) ), $multi );
check( 'are translations of each other', Language::translations( 52 ), $multi ? array( 'en' => 52, 'lv' => 50, 'ru' => 51 ) : array( 'lv' => 52 ) );
check( 'the first listed is the original', Language::source_language( 50 ), $multi ? '' : null );
check( 'the others say where they came from', Language::source_language( 52 ), $multi ? 'lv' : null );
F::term( 7, 'lv', 'category' );
F::term( 8, 'lv', 'category' );
check( 'terms linked as translations', Language::link_term_translations( array( 'lv' => 7, 'en' => 8 ) ), $multi );
check( 'are translations of each other', Language::term_translations( 7 ), $multi ? array( 'en' => 8, 'lv' => 7 ) : array() );

section( 'where a translation came from' );
site();
// The worksheet: Latvian is the original although its id is the highest.
F::source( 30, '' );
F::source( 12, 'lv' );
F::source( 20, 'lv' );
if ( 'polylang' === $backend ) {
	// Polylang records nothing; the site copies WPML's answer into meta.
	check( 'unknown until recorded', Language::source_language( 12 ), null );
	Language::set_source_language( 30, '' );
	Language::set_source_language( 12, 'lv' );
}
check( 'the original', Language::source_language( 30 ), $multi ? '' : null );
check( 'a translation', Language::source_language( 12 ), $multi ? 'lv' : null );
check( 'a post nothing knows', Language::source_language( 999 ), null );

section( "WPML's hooks, which Polylang answers too" );
site();
// Code not yet moved to Language still calls these. On a Polylang site
// they are answered by its compatibility layer, so they are checked here for
// both, including where the answers differ.
if ( $multi ) {
	check( 'wpml_current_language', apply_filters( 'wpml_current_language', null ), 'lv' );
	check( 'wpml_post_language_details locale', apply_filters( 'wpml_post_language_details', null, 20 )['locale'], 'ru_RU' );
	check( 'wpml_object_id', apply_filters( 'wpml_object_id', 30, 'post', false, 'en' ), 12 );
	check(
		'wpml_active_languages has default_locale only on WPML',
		isset( apply_filters( 'wpml_active_languages', null )['ru']['default_locale'] ),
		'wpml' === $backend
	);

	$trid     = apply_filters( 'wpml_element_trid', null, 30, 'post_post' );
	$elements = apply_filters( 'wpml_get_element_translations', null, $trid, 'post_post' );
	$original = array_keys( array_filter( $elements, function ( $e ) { return '1' === $e->original; } ) );
	check(
		'the original of a translation group: WPML knows, Polylang guesses the lowest id',
		$original,
		'wpml' === $backend ? array( 'lv' ) : array( 'en' )
	);

	do_action( 'wpml_switch_language', 'all' );
	check(
		"while every language is shown, WPML says 'all', Polylang false",
		apply_filters( 'wpml_current_language', null ),
		'wpml' === $backend ? 'all' : false
	);
	check( 'and Language says neither', Language::current(), 'lv' );
	do_action( 'wpml_switch_language', null );
	check( 'a switch to null goes back', apply_filters( 'wpml_current_language', null ), 'lv' );
} else {
	check( 'no WPML hooks without a plugin', has_filter( 'wpml_current_language' ), false );
}

section( 'a plugin registered but not yet answering' );
site();
if ( 'polylang' === $backend ) {
	// Before Polylang has picked the request's language.
	F::$current = null;
	$GLOBALS['locale'] = 'es_ES';
	check( 'falls through to the locale', Language::current(), 'es' );
	$GLOBALS['locale'] = 'lv_LV';
} elseif ( 'wpml' === $backend ) {
	$saved = $GLOBALS['filters']['wpml_current_language'];
	$GLOBALS['filters']['wpml_current_language'] = array( array( function () { return null; }, 0 ) );
	$GLOBALS['locale'] = 'es_ES';
	check( 'falls through to the locale', Language::current(), 'es' );
	$GLOBALS['filters']['wpml_current_language'] = $saved;
	$GLOBALS['locale'] = 'lv_LV';
} else {
	check( 'nothing to wait for', Language::current(), 'lv' );
}

section( 'anything else answers through the filters' );
site();
add_filter( 'wp_packages_current_language', function () { return 'sv'; } );
check( 'the filter decides', Language::current(), 'sv' );
check( 'source names the plugin when there is one', Language::source(), $multi ? $backend : 'filter' );
remove_all_filters( 'wp_packages_current_language' );
add_filter( 'wp_packages_post_language', function ( $c, $id ) { return 'no'; }, 10, 2 );
check( 'a post can be overridden', Language::for_post( 30 ), 'no' );
remove_all_filters( 'wp_packages_post_language' );

echo "\n[$backend] $pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
