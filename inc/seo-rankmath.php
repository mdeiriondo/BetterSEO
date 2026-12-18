<?php
if (!defined('ABSPATH')) {
	exit;
}

/**
 * ------------------------------------------------------------------
 * RANK MATH SEO INTEGRATION
 * ------------------------------------------------------------------
 *
 * CPT products (Commerce7 c7_product / eCellar ecellar_product) integrate
 * into Rank Math's native head and sitewide @graph via filters: Rank Math
 * keeps emitting WebSite / WebPage / Organization / BreadcrumbList and we
 * only add the Product node on top (see
 * betterseo_setup_rankmath_product_overrides here and
 * betterseo_setup_rankmath_ecellar_product_overrides in inc/ecellar.php).
 *
 * Every other BetterSEO-managed page (legacy PAGE-mode product, collection,
 * eCellar shop path) suppresses Rank Math's head output and emits our own
 * meta + OpenGraph + JSON-LD. Legacy product output goes through the shared
 * renderer in the main plugin; collection title/meta and schema are handled
 * here because Rank Math needs its own title filters.
 * ------------------------------------------------------------------
 */

function betterseo_seo_rankmath_init() {
	add_action('wp_head', 'rankmath_disable_features', 1);

	// Per-collection title / description / self canonical for Commerce7
	// collection pages. Rank Math's head output is removed on the `collection`
	// page (see rankmath_disable_features), so the title goes through the
	// document-title filters and the meta tags are printed here. Only for a
	// real slug: the bare /collection/ page is left untouched.
	add_action('wp', 'betterseo_setup_rankmath_collection_meta');

	// Commerce7 CPT products: integrate the product into Rank Math's native
	// head and sitewide @graph instead of replacing the whole head.
	add_action('wp', 'betterseo_setup_rankmath_product_overrides');

	// Custom sitemap provider: only needed in legacy PAGE mode or non-Commerce7 platforms.
	// In CPT + Commerce7 mode, Rank Math indexes c7_product posts natively.
	if ( betterseo_get_mode() !== 'cpt' || get_option('betterseo_platform', 'commerce7') !== 'commerce7' ) {

		// Load the Custom provider class only if Rank Math's interface exists.
		add_action('init', function () {
			if (interface_exists('\RankMath\Sitemap\Providers\Provider')) {
				$provider_file = plugin_dir_path(__FILE__) . 'rankmath-custom-sitemap.php';
				if (file_exists($provider_file)) {
					require_once $provider_file;
				}
			}
		}, 1);

		// Register the provider; fall back silently if anything fails.
		add_filter('rank_math/sitemap/providers', function ($providers) {
			if (class_exists('\RankMath\Sitemap\Providers\Custom')) {
				try {
					$providers['custom'] = new \RankMath\Sitemap\Providers\Custom();
				} catch (\Throwable $e) {
					// Keep Rank Math defaults if instantiation fails.
				}
			}
			return $providers;
		}, 50);

		// Disable sitemap caching during testing to force a fresh index build.
		add_filter('rank_math/sitemap/enable_caching', '__return_false');
	}

	add_action('wp_head', 'gorilion_opengraph_rankmath');
}

function rankmath_disable_features() {
	global $post;
	// Safety check: $post might be null on some pages.
	if (!is_object($post)) {
		return;
	}

	// CPT products (Commerce7 or eCellar) are NOT disabled here: they integrate
	// with Rank Math's native head/@graph via filters (see
	// betterseo_setup_rankmath_product_overrides), so Rank Math keeps emitting
	// the sitewide graph and we only add the Product node on top.
	$betterseo_platform = get_option('betterseo_platform', 'commerce7');
	$is_cpt_product =
		($post->post_type === 'c7_product'      && $betterseo_platform === 'commerce7')
		|| ($post->post_type === 'ecellar_product' && $betterseo_platform === 'ecellar');
	if ($is_cpt_product) {
		return;
	}

	if (betterseo_is_managed_seo_page($post)) {
		remove_all_actions('rank_math/head');
	}
}

/**
 * Commerce7 CPT products: override the fields we own through Rank Math filters
 * and add our Product node to Rank Math's @graph. Mirrors
 * betterseo_setup_yoast_product_overrides. Only CPT + commerce7 is integrated;
 * legacy PAGE mode ('product') keeps the shared renderer.
 */
function betterseo_setup_rankmath_product_overrides() {
	global $post;
	if (!is_singular('c7_product')) {
		return;
	}
	if (get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}

	$seo = betterseo_resolve_c7_product_seo_for_schema($post);
	if (!is_array($seo) || empty($seo['title'])) {
		return;
	}

	// get_permalink() already follows the permalink trailing-slash setting.
	$permalink = get_permalink($post);
	$title     = $seo['title'];
	$desc      = isset($seo['description']) ? $seo['description'] : '';
	$image     = isset($seo['image']) ? $seo['image'] : '';

	// Override the fields we own; Rank Math still renders everything else
	// (sitewide graph included). og:title / og:description are left to Rank
	// Math, which derives them from the title/description filtered here.
	add_filter('rank_math/frontend/title', function () use ($title) { return $title; }, 99);
	add_filter('rank_math/frontend/canonical', function () use ($permalink) { return $permalink; }, 99);
	add_filter('rank_math/opengraph/type', function () { return 'product'; }, 99);
	add_filter('rank_math/opengraph/url', function () use ($permalink) { return $permalink; }, 99);
	if ($desc !== '') {
		add_filter('rank_math/frontend/description', function () use ($desc) { return $desc; }, 99);
	}
	if ($image !== '') {
		add_filter('rank_math/opengraph/facebook/image', function () use ($image) { return $image; }, 99);
		add_filter('rank_math/opengraph/twitter/image', function () use ($image) { return $image; }, 99);
	}

	// Non-public products stay out of the index.
	$available_to = get_post_meta($post->ID, '_c7_security_available_to', true);
	if ($available_to && $available_to !== 'Public') {
		add_filter('rank_math/frontend/robots', function ($robots) {
			$robots = is_array($robots) ? $robots : array();
			$robots['index'] = 'noindex';
			return $robots;
		}, 99);
	}

	// Add our Product node to Rank Math's @graph (same shape as the Yoast piece).
	add_filter('rank_math/json_ld', function ($data, $jsonld) use ($seo, $permalink) {
		$product = array(
			'@type'            => 'Product',
			'@id'              => $permalink . '#product',
			'name'             => $seo['title'],
			'url'              => $permalink,
			'mainEntityOfPage' => $permalink,
			'brand'            => array(
				'@type' => 'Brand',
				'name'  => get_bloginfo('name'),
			),
		);
		if (!empty($seo['description'])) {
			$product['description'] = html_entity_decode($seo['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		if (!empty($seo['image'])) {
			$product['image'] = $seo['image'];
		}
		if (!empty($seo['sku'])) {
			$product['sku'] = $seo['sku'];
		}
		if ($seo['price'] !== '') {
			$offer = array(
				'@type'         => 'Offer',
				'@id'           => $permalink . '#offer',
				'url'           => $permalink,
				'priceCurrency' => betterseo_c7_get_currency(),
				'price'         => (string) $seo['price'],
				'availability'  => !empty($seo['availability']) ? $seo['availability'] : 'https://schema.org/InStock',
				'seller'        => array('@id' => home_url('/') . '#organization'),
			);
			$strikethrough = betterseo_offer_strikethrough_spec(isset($seo['regular_price']) ? $seo['regular_price'] : '');
			if ($strikethrough !== null) {
				$offer['priceSpecification'] = $strikethrough;
			}
			$product['offers'] = $offer;
		}
		$data['betterseo_product'] = $product;
		return betterseo_rankmath_add_knowledge_graph($data);
	}, 99, 2);

	// Meta/Facebook catalog tags (product:*). Rank Math does not emit these,
	// so printing them here adds no duplicates.
	add_action('wp_head', function () use ($seo) {
		$currency = betterseo_c7_get_currency();
		$sku      = isset($seo['sku']) ? (string) $seo['sku'] : '';
		if ($sku !== '') {
			echo '<meta property="product:retailer_item_id" content="' . esc_attr($sku) . "\" />\n";
		}
		if ($seo['price'] === '') {
			return;
		}
		$regular = isset($seo['regular_price']) ? $seo['regular_price'] : '';
		$full    = $regular !== '' ? $regular : $seo['price'];
		echo '<meta property="product:price:amount" content="' . esc_attr(number_format((float) $full, 2, '.', '')) . "\" />\n";
		echo '<meta property="product:price:currency" content="' . esc_attr($currency) . "\" />\n";
		if ($regular !== '') {
			echo '<meta property="product:sale_price:amount" content="' . esc_attr(number_format((float) $seo['price'], 2, '.', '')) . "\" />\n";
			echo '<meta property="product:sale_price:currency" content="' . esc_attr($currency) . "\" />\n";
		}
	}, 20);
}

function betterseo_setup_rankmath_collection_meta() {
	global $post;
	if (!is_object($post) || $post->post_name !== 'collection') {
		return;
	}
	if (get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}

	// Rank Math prints <title> inside `rank_math/head`, which is removed on
	// this page, so the title must be printed here. Skip it when WordPress
	// core still renders its own title tag, to avoid a duplicate.
	add_action('wp_head', 'betterseo_print_rankmath_collection_title', 2);

	$meta = betterseo_c7_get_collection_meta(get_query_var('collection_slug'));
	if (!is_array($meta)) {
		return;
	}

	$title = $meta['title'];
	add_filter('rank_math/frontend/title', function () use ($title) { return $title; }, PHP_INT_MAX);
	add_filter('pre_get_document_title', function () use ($title) { return $title; }, PHP_INT_MAX);

	// Avoid a second canonical from WordPress core.
	remove_action('wp_head', 'rel_canonical');

	add_action('wp_head', function () use ($meta) {
		echo "\n<!-- BetterSEO collection meta :: VERSION " . BETTERSEO_VERSION . " :: RANKMATH -->\n";
		if ($meta['description'] !== '') {
			echo '<meta name="description" content="' . esc_attr($meta['description']) . "\" />\n";
		}
		echo '<link rel="canonical" href="' . esc_url($meta['url']) . "\" />\n";
		echo "<meta property=\"og:type\" content=\"website\" />\n";
		echo '<meta property="og:title" content="' . esc_attr($meta['title']) . "\" />\n";
		if ($meta['description'] !== '') {
			echo '<meta property="og:description" content="' . esc_attr($meta['description']) . "\" />\n";
		}
		echo '<meta property="og:url" content="' . esc_url($meta['url']) . "\" />\n";
		echo '<meta property="og:site_name" content="' . esc_attr(get_bloginfo('name')) . "\" />\n";
	}, 2);
}

function betterseo_print_rankmath_collection_title() {
	if (has_action('wp_head', '_wp_render_title_tag')) {
		return;
	}
	// wp_get_document_title() already escapes its output.
	echo '<title>' . wp_get_document_title() . "</title>\n";
}

function gorilion_opengraph_rankmath() {
	global $post;
	if (!is_object($post)) {
		return;
	}

	if ($post->post_name === 'product' || $post->post_name === 'shop' || $post->post_type === 'c7_product') {
		add_filter('wpseo_canonical', '__return_false');
	}

	$context     = betterseo_resolve_head_slug_context($post);
	$result      = $context['result'];
	$request_url = $context['request_url'];

	// Platform check (only run Commerce7 blocks if platform is commerce7)
	$betterseo_platform = get_option('betterseo_platform');

	// If it's a "collection" page (Commerce7 only).
	if ($betterseo_platform === 'commerce7' && $post->post_name === 'collection') {
		// Hard gate: the per-collection list is driven ONLY by the
		// `collection_slug` query var, which exists only when the new rewrite
		// rule resolved the URL (i.e. the new routing is installed). No query
		// var -> empty slug -> the builder serves the full catalog, preserving
		// the legacy behavior on sites that kept their Redirection rule.
		$collection_slug = get_query_var('collection_slug');
		if (!is_string($collection_slug)) {
			$collection_slug = '';
		}
		$collection_schema = betterseo_c7_build_collection_itemlist($collection_slug);
		if (is_array($collection_schema)) {
			$collection_schema = array_merge(array('@context' => 'https://schema.org'), $collection_schema);
			echo '<script type="application/ld+json">' . wp_json_encode($collection_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>\n";
		}
	}

	// If it's a product page (Commerce7, legacy PAGE mode only).
	// CPT products (c7_product) are handled by
	// betterseo_setup_rankmath_product_overrides via Rank Math filters, so
	// they are excluded here to avoid printing a second, duplicate head.
	if ($betterseo_platform === 'commerce7' && $post->post_name === 'product' && $post->post_type !== 'c7_product') {
		betterseo_render_c7_product_head($post, $result, $request_url, 'RANKMATH');
	}
}
