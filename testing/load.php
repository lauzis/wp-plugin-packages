<?php
/**
 * Test support: a fake WPML or a fake Polylang, over the same LanguageFixture.
 *
 * Not loaded by the library. A plugin's test bootstrap requires this file and
 * calls load_language_backend() once, with 'wpml', 'polylang' or 'none', and
 * runs its suite once per backend:
 *
 *     LANG_BACKEND=wpml     vendor/bin/phpunit
 *     LANG_BACKEND=polylang vendor/bin/phpunit
 *     LANG_BACKEND=none     vendor/bin/phpunit
 *
 * The fakes register WordPress hooks, so add_filter(), add_action(),
 * apply_filters() and do_action() must exist (WordPress itself, or the suite's
 * stubs). The fake WPML also calls get_term() and get_post_type() when the
 * Language class asks for them; wp-functions.php has fixture-backed versions
 * for suites without WordPress.
 */

namespace Lauzis\WpPackages\Testing;

require_once __DIR__ . '/LanguageFixture.php';

/**
 * @param string $backend 'wpml', 'polylang' or 'none'.
 * @return string The backend loaded.
 */
function load_language_backend( $backend ) {
	static $loaded = null;

	if ( null !== $loaded ) {
		if ( $loaded !== $backend ) {
			throw new \LogicException( "Language backend '$loaded' is already loaded; run '$backend' in its own process." );
		}

		return $loaded;
	}

	switch ( $backend ) {
		case 'wpml':
			require_once __DIR__ . '/fake-wpml.php';
			break;
		case 'polylang':
			require_once __DIR__ . '/fake-polylang.php';
			break;
		case 'none':
			break;
		default:
			throw new \InvalidArgumentException( "Unknown language backend '$backend': use wpml, polylang or none." );
	}

	$loaded = $backend;

	return $loaded;
}
