<?php
/**
 * get_term() and get_post_type() backed by LanguageFixture, for suites that
 * run without WordPress. Each is defined only if the suite has none of its own.
 * Require it after load.php.
 */

use Lauzis\WpPackages\Testing\LanguageFixture as F;

if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term_id = (int) $term_id;

		if ( ! isset( F::$terms[ $term_id ] ) ) {
			return null;
		}

		return (object) array(
			'term_id'          => $term_id,
			'term_taxonomy_id' => $term_id + 1000,
			'taxonomy'         => F::$terms[ $term_id ]['taxonomy'],
		);
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post_id = null ) {
		$post_id = (int) $post_id;

		return isset( F::$posts[ $post_id ] ) ? F::$posts[ $post_id ]['type'] : false;
	}
}
