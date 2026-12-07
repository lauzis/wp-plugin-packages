<?php
/**
 * WordPress functions backed by LanguageFixture, for suites that run without
 * WordPress: get_term(), get_post_type(), home_url(), get_permalink() (which
 * applies post_link, as WordPress does, so each fake can put its language in)
 * and post meta. Each is defined only if the suite has none of its own.
 * Require it after load.php.
 */

use Lauzis\WpPackages\Testing\LanguageFixture as F;

if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term_id = (int) $term_id;

		if ( ! isset( F::$terms[ $term_id ] ) ) {
			return null;
		}

		// Filtered as WordPress filters it: the fake WPML answers with the
		// current language's translation, as the real one does.
		return apply_filters(
			'get_term',
			(object) array(
				'term_id'          => $term_id,
				'term_taxonomy_id' => $term_id + 1000,
				'taxonomy'         => F::$terms[ $term_id ]['taxonomy'],
			),
			F::$terms[ $term_id ]['taxonomy']
		);
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post_id = null ) {
		$post_id = (int) $post_id;

		return isset( F::$posts[ $post_id ] ) ? F::$posts[ $post_id ]['type'] : false;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return F::HOME . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		$post_id = is_object( $post ) ? (int) $post->ID : (int) $post;

		return apply_filters( 'post_link', F::HOME . '?p=' . $post_id, $post_id );
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		$value = F::$meta[ (int) $post_id ][ $key ] ?? null;

		return null === $value ? ( $single ? '' : array() ) : ( $single ? $value : array( $value ) );
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value ) {
		F::$meta[ (int) $post_id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	function metadata_exists( $type, $object_id, $key ) {
		return 'post' === $type && array_key_exists( $key, F::$meta[ (int) $object_id ] ?? array() );
	}
}
