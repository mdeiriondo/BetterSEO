<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * ------------------------------------------------------------------
 * YOAST SEO INTEGRATION
 * ------------------------------------------------------------------
 *
 * Uses Yoast's native filters (wpseo_*) and schema graph pieces to
 * override title / description / OpenGraph and inject the Product and
 * CollectionPage schema directly into Yoast's @graph. This is the most
 * native of the four integrations, so it overrides rather than suppress.
 * ------------------------------------------------------------------
 */

function betterseo_seo_yoast_init() {
	add_action('wp', 'betterseo_setup_yoast_product_overrides');
	add_action('wp', 'betterseo_setup_yoast_collection_schema');
}

function betterseo_setup_yoast_collection_schema() {
	global $post;
	if (!is_object($post) || $post->post_name !== 'collection') {
		return;
	}
	if (get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}

	// Hard gate: drive the per-collection list ONLY from the `collection_slug`
	// query var (set only by the new rewrite rule). No query var -> empty slug
	// -> full catalog, preserving legacy behavior on sites still using the
	// Redirection pass-through rule.
	$slug = get_query_var('collection_slug');
	if (!is_string($slug)) {
		$slug = '';
	}

	// Per-collection title / description / self canonical, taken from the
	// Commerce7 collection. Only for a real slug: the bare /collection/ page
	// keeps Yoast's own meta.
	$meta = betterseo_c7_get_collection_meta($slug);
	if (is_array($meta)) {
		$title       = $meta['title'];
		$description = $meta['description'];
		$url         = $meta['url'];

		add_filter('wpseo_title', function () use ($title) { return $title; }, 99);
		add_filter('wpseo_opengraph_title', function () use ($title) { return $title; }, 99);
		add_filter('wpseo_canonical', function () use ($url) { return $url; }, 99);
		add_filter('wpseo_opengraph_url', function () use ($url) { return $url; }, 99);
		add_filter('wpseo_opengraph_type', function () { return 'website'; }, 99);
		if ($description !== '') {
			add_filter('wpseo_metadesc', function () use ($description) { return $description; }, 99);
			add_filter('wpseo_opengraph_desc', function () use ($description) { return $description; }, 99);
		}
	}

	add_filter('wpseo_schema_graph_pieces', function( $pieces, $context ) use ( $slug ) {
		$schema = betterseo_c7_build_collection_itemlist($slug);
		if ( is_array($schema) ) {
			$pieces[] = new BetterSEO_Product_Schema_Piece($schema);
		}
		return $pieces;
	}, 99, 2);
}

function betterseo_setup_yoast_product_overrides() {
	global $post;
	if (!is_singular('c7_product')) {
		return;
	}
	if (get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}

	add_filter('wpseo_title', 'betterseo_yoast_product_title', 99);
	add_filter('wpseo_metadesc', 'betterseo_yoast_product_metadesc', 99);
	add_filter('wpseo_opengraph_title', 'betterseo_yoast_product_og_title', 99);
	add_filter('wpseo_opengraph_desc', 'betterseo_yoast_product_og_desc', 99);
	add_filter('wpseo_opengraph_image', 'betterseo_yoast_product_og_image', 99);
	add_filter('wpseo_twitter_image', 'betterseo_yoast_product_og_image', 99);
	add_filter('wpseo_opengraph_image_width', 'betterseo_yoast_product_og_image_width', 99);
	add_filter('wpseo_opengraph_image_height', 'betterseo_yoast_product_og_image_height', 99);
	add_action('wpseo_add_opengraph_images', 'betterseo_yoast_product_add_og_image');
	add_filter('wpseo_robots', 'betterseo_yoast_product_robots', 99);
	add_filter('wpseo_opengraph_type', function () { return 'product'; }, 99);

	// Meta/Facebook catalog tags (product:*), same output as Rank Math.
	$catalog_seo = betterseo_resolve_c7_product_seo_for_schema($post);
	if (is_array($catalog_seo) && !empty($catalog_seo['title'])) {
		add_action('wp_head', function () use ($catalog_seo) {
			betterseo_print_c7_product_catalog_tags($catalog_seo);
		}, 20);
	}

	$captured_post = $post;
	add_filter('wpseo_schema_graph_pieces', function( $pieces, $context ) use ( $captured_post ) {
		$seo = betterseo_resolve_c7_product_seo_for_schema( $captured_post );
		if ( ! is_array( $seo ) || empty( $seo['title'] ) ) {
			return $pieces;
		}

		$permalink = get_permalink( $captured_post );
		$schema    = array(
			'@type'            => 'Product',
			'@id'              => $permalink . '#product',
			'name'             => $seo['title'],
			'url'              => $permalink,
			'mainEntityOfPage' => $permalink,
			'brand'            => array(
				'@type' => 'Brand',
				'name'  => get_bloginfo( 'name' ),
			),
		);

		if ( ! empty( $seo['description'] ) ) {
			$schema['description'] = html_entity_decode( $seo['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( ! empty( $seo['image'] ) ) {
			$schema['image'] = $seo['image'];
		}
		if ( ! empty( $seo['sku'] ) ) {
			$schema['sku'] = $seo['sku'];
		}
		if ( $seo['price'] !== '' ) {
			$schema['offers'] = array(
				'@type'         => 'Offer',
				'@id'           => $permalink . '#offer',
				'url'           => $permalink,
				'priceCurrency' => betterseo_c7_get_currency(),
				'price'         => (string) $seo['price'],
				'availability'  => !empty($seo['availability']) ? $seo['availability'] : 'https://schema.org/InStock',
			);
			$strikethrough = betterseo_offer_strikethrough_spec(isset($seo['regular_price']) ? $seo['regular_price'] : '');
			if ($strikethrough !== null) {
				$schema['offers']['priceSpecification'] = $strikethrough;
			}
		}

		$pieces[] = new BetterSEO_Product_Schema_Piece( $schema );
		return $pieces;
	}, 99, 2 );
}

function betterseo_yoast_product_title($current) {
	global $post;
	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	if (is_array($seo) && !empty($seo['title'])) {
		return $seo['title'];
	}
	return $current;
}

function betterseo_yoast_product_metadesc($current) {
	global $post;
	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	if (is_array($seo) && !empty($seo['description'])) {
		return $seo['description'];
	}
	return $current;
}

function betterseo_yoast_product_for_web_og_context($post) {
	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	if (!is_array($seo)) {
		return array('title' => '', 'description' => '', 'image' => '');
	}
	return array(
		'title'       => isset($seo['title']) ? $seo['title'] : '',
		'description' => isset($seo['description']) ? $seo['description'] : '',
		'image'       => isset($seo['image']) ? $seo['image'] : '',
	);
}

function betterseo_yoast_product_og_title($current) {
	global $post;
	$for_web = betterseo_yoast_product_for_web_og_context($post);
	$og = betterseo_get_c7_og_data_for_post($post, $for_web);
	if (is_array($og) && !empty($og['title'])) {
		return $og['title'];
	}
	if (!empty($for_web['title'])) {
		return $for_web['title'];
	}
	return $current;
}

function betterseo_yoast_product_og_desc($current) {
	global $post;
	$for_web = betterseo_yoast_product_for_web_og_context($post);
	$og = betterseo_get_c7_og_data_for_post($post, $for_web);
	if (is_array($og) && !empty($og['description'])) {
		return $og['description'];
	}
	if (!empty($for_web['description'])) {
		return $for_web['description'];
	}
	return $current;
}

function betterseo_yoast_product_og_image($current) {
	global $post;
	$for_web = betterseo_yoast_product_for_web_og_context($post);
	$og = betterseo_get_c7_og_data_for_post($post, $for_web);
	if (is_array($og) && !empty($og['image'])) {
		return $og['image'];
	}
	if (!empty($for_web['image'])) {
		return $for_web['image'];
	}
	return $current;
}

// Yoast only knows the size of media-library images; ours come from Commerce7,
// whose API already reports the size of the variant we print.
function betterseo_yoast_product_og_image_width($current) {
	global $post;
	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	return !empty($seo['image_width']) ? $seo['image_width'] : $current;
}

function betterseo_yoast_product_og_image_height($current) {
	global $post;
	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	return !empty($seo['image_height']) ? $seo['image_height'] : $current;
}

// Yoast only runs wpseo_opengraph_image on images it already found, so
// products without a featured image need the image added explicitly.
function betterseo_yoast_product_add_og_image($image_container) {
	if (!is_object($image_container) || !method_exists($image_container, 'add_image_by_url')) {
		return;
	}
	if (method_exists($image_container, 'has_images') && $image_container->has_images()) {
		return;
	}
	$url = betterseo_yoast_product_og_image('');
	if (empty($url)) {
		return;
	}
	$image_container->add_image_by_url($url);
}

function betterseo_yoast_product_robots($robots) {
	global $post;
	if (!($post instanceof WP_Post) || $post->post_type !== 'c7_product') {
		return $robots;
	}
	$available_to = get_post_meta($post->ID, '_c7_security_available_to', true);
	if ($available_to && $available_to !== 'Public') {
		return 'noindex,follow';
	}
	return $robots;
}
