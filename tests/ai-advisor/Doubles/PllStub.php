<?php
/**
 * Polylang function stubs for mapping tests (dev only). Inert unless $GLOBALS['dpwap_test_pll'] is set:
 * array( 'languages' => string[], 'post_lang' => id => slug, 'translations' => id => array( slug => id ) ).
 */

if ( ! function_exists( 'pll_languages_list' ) ) {
	function pll_languages_list( $args = array() ) {
		return empty( $GLOBALS['dpwap_test_pll'] ) ? array() : $GLOBALS['dpwap_test_pll']['languages'];
	}
}
if ( ! function_exists( 'pll_get_post_language' ) ) {
	function pll_get_post_language( $id ) {
		return empty( $GLOBALS['dpwap_test_pll'] ) ? false : ( $GLOBALS['dpwap_test_pll']['post_lang'][ (int) $id ] ?? false );
	}
}
if ( ! function_exists( 'pll_get_post_translations' ) ) {
	function pll_get_post_translations( $id ) {
		return empty( $GLOBALS['dpwap_test_pll'] ) ? array() : ( $GLOBALS['dpwap_test_pll']['translations'][ (int) $id ] ?? array() );
	}
}
