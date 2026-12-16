<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * ------------------------------------------------------------------
 * SEOPRESS INTEGRATION
 * ------------------------------------------------------------------
 *
 * On BetterSEO-managed pages (Commerce7 / eCellar products and
 * collections) we suppress SEOPress's native title / description /
 * OpenGraph / JSON-LD output and emit our own via the shared renderers
 * in the main plugin, so the markup is identical regardless of which
 * SEO plugin the site runs. eCellar pages are left to inc/ecellar.php.
 *
 * Hooks used (verified against SEOPress docs):
 *   - seopress_titles_title   : meta title
 *   - seopress_titles_desc    : meta description
 *   - seopress_social_og_*    : OpenGraph tags (false disables)
 *   - seopress_json_ld_enable : SEOPress JSON-LD module toggle
 *
 * NOTE: the JSON-LD disable hook is the one SEOPress point without a
 * single clean switch like Rank Math's remove_all_actions('rank_math/head');
 * confirm seopress_json_ld_enable on the live install before release.
 * ------------------------------------------------------------------
 */

function betterseo_seo_seopress_init() {
	add_action('wp', 'betterseo_seopress_setup');
}

function betterseo_seopress_setup() {
	global $post;
	if (!is_object($post) || !betterseo_is_managed_seo_page($post)) {
		return;
	}

	// Suppress SEOPress native head output on this page.
	add_filter('seopress_titles_title', '__return_empty_string', PHP_INT_MAX);
	add_filter('seopress_titles_desc', '__return_empty_string', PHP_INT_MAX);
	add_filter('seopress_social_og_title', '__return_false', PHP_INT_MAX);
	add_filter('seopress_social_og_desc', '__return_false', PHP_INT_MAX);
	add_filter('seopress_social_og_thumb', '__return_false', PHP_INT_MAX);
	add_filter('seopress_json_ld_enable', '__return_false', PHP_INT_MAX);

	// Emit our own title filter + meta + schema for Commerce7 pages.
	betterseo_setup_c7_managed_head($post, 'SEOPRESS');
}
