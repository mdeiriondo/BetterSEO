<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * ------------------------------------------------------------------
 * ALL IN ONE SEO (AIOSEO) INTEGRATION
 * ------------------------------------------------------------------
 *
 * On BetterSEO-managed pages (Commerce7 / eCellar products and
 * collections) we let AIOSEO disable its own output entirely and emit
 * our own meta + OpenGraph + JSON-LD via the shared renderers in the
 * main plugin. eCellar pages are left to inc/ecellar.php.
 *
 * AIOSEO offers the cleanest native kill switch of the four:
 *   - aioseo_disable : true stops ALL AIOSEO output (meta, OG, schema)
 *
 * Finer-grained alternatives, if ever needed instead of a full disable:
 *   aioseo_title, aioseo_description, aioseo_facebook_tags (OG array),
 *   aioseo_schema_output / aioseo_schema_disable.
 * ------------------------------------------------------------------
 */

function betterseo_seo_aioseo_init() {
	add_action('wp', 'betterseo_aioseo_setup');
}

function betterseo_aioseo_setup() {
	global $post;
	if (!is_object($post) || !betterseo_is_managed_seo_page($post)) {
		return;
	}

	// Disable AIOSEO native head output on this page.
	add_filter('aioseo_disable', '__return_true');

	// Emit our own title filter + meta + schema for Commerce7 pages.
	betterseo_setup_c7_managed_head($post, 'AIOSEO');
}
