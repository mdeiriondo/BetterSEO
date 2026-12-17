<?php
/**
 * Plugin Name: BetterSEO by Gorilion
 * Plugin URI: https://www.gorilion.com/better-seo/
 * Description: Dynamically enable code for Rank Math or Yoast SEO, and update from GitHub.
 * Version: 2.4
 * Author: Gorilion
 * Author URI: https://www.gorilion.com
 * License: GPL2
 * Text Domain: gorilion-seo-switcher
 *
 * -----------------------------------------------------------------------
 * This plugin allows an admin to choose which SEO plugin (Rank Math or Yoast)
 * they use. Depending on that choice, it hooks specific functions into 'wp_head'
 * and optionally disables certain SEO plugin features.
 *
 * Additionally, it supports GitHub-based updates if the Plugin Update Checker
 * library is included in a "plugin-update-checker" subfolder.
 * -----------------------------------------------------------------------
 */

// Prevent direct file access.
if (!defined('ABSPATH')) {
	exit;
}

if (!defined('BETTERSEO_VERSION')) {
	$data = get_file_data(__FILE__, array('Version' => 'Version'), 'plugin');
	define('BETTERSEO_VERSION', isset($data['Version']) ? $data['Version'] : '');
}

// Set to true to enable debug logging via error_log().
if (!defined('BETTERSEO_DEBUG')) {
	define('BETTERSEO_DEBUG', false);
}

if (!defined('BETTERSEO_C7_APP_ID')) {
	define('BETTERSEO_C7_APP_ID', 'better-seo-by-gorilion');
}

function betterseo_c7_get_crypto_key() {
	return substr(hash('sha256', wp_salt('auth'), true), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function betterseo_c7_encrypt($plaintext) {
	if (empty($plaintext)) {
		return '';
	}
	$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	$ciphertext = sodium_crypto_secretbox($plaintext, $nonce, betterseo_c7_get_crypto_key());
	return base64_encode($nonce . $ciphertext);
}

function betterseo_c7_decrypt($encoded) {
	if (empty($encoded)) {
		return '';
	}
	$decoded = base64_decode($encoded, true);
	if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
		return '';
	}
	$nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	$ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	$plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, betterseo_c7_get_crypto_key());
	return $plaintext === false ? '' : $plaintext;
}

function betterseo_c7_get_app_key() {
	$key = betterseo_c7_decrypt(get_option('betterseo_c7_app_key_encrypted', ''));
	return empty($key) ? null : $key;
}

function betterseo_log($message) {
	if (BETTERSEO_DEBUG) {
		error_log($message);
	}
}

/**
 * ------------------------------------------------------------------
 * PLUGIN ACTIVATION HOOK
 * ------------------------------------------------------------------
 */
register_activation_hook(__FILE__, 'betterseo_activation');
function betterseo_activation() {
	if (!function_exists('sodium_crypto_secretbox')) {
		deactivate_plugins(plugin_basename(__FILE__));
		wp_die(__('BetterSEO requires PHP libsodium (PHP 7.2+).', 'gorilion-seo-switcher'));
	}

	// Don't make assumptions on first install - wait for user to configure settings
	// Only check if c7_product CPT already exists from another plugin
	if (post_type_exists('c7_product') && !get_option('betterseo_c7_product_owned')) {
		wp_die(__('BetterSEO by Gorilion cannot be activated because the post type "c7_product" already exists.', 'gorilion-seo-switcher'));
	}
	if (post_type_exists('ecellar_product') && !get_option('betterseo_ecellar_product_owned')) {
		wp_die(__('BetterSEO by Gorilion cannot be activated because the post type "ecellar_product" already exists.', 'gorilion-seo-switcher'));
	}

	// If eCellar was already configured, restore cron so sync keeps running
	if (
		get_option('betterseo_platform', 'commerce7') === 'ecellar' &&
		get_option('betterseo_ecellar_api_key', '') !== '' &&
		get_option('betterseo_ecellar_shop_path', '') !== ''
	) {
		wp_clear_scheduled_hook('betterseo_run_ecellar_sync');
		wp_clear_scheduled_hook('betterseo_daily_ecellar_sync');
		wp_schedule_single_event(time() + 5, 'betterseo_run_ecellar_sync');
		wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'betterseo_daily_ecellar_sync');
	}

	// Flush rewrite rules
	flush_rewrite_rules();
}

// Cron handlers for product sync.
add_action('betterseo_daily_product_sync',  'betterseo_sync_c7_products');
add_action('betterseo_run_product_sync',    'betterseo_sync_c7_products');
add_action('betterseo_daily_ecellar_sync',  'betterseo_sync_ecellar_products');
add_action('betterseo_run_ecellar_sync',    'betterseo_sync_ecellar_products');

function betterseo_schedule_product_sync($delay_seconds = 0, $spawn = false) {
	if (betterseo_get_mode() !== 'cpt') {
		return;
	}

	$platform = get_option('betterseo_platform', 'commerce7');
	if ($platform !== 'commerce7') {
		return;
	}

	if (!post_type_exists('c7_product')) {
		return;
	}

	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) {
		return;
	}
	
	$delay_seconds = max(1, (int) $delay_seconds);
	$timestamp = time() + $delay_seconds;
	if (!wp_next_scheduled('betterseo_run_product_sync')) {
		wp_schedule_single_event($timestamp, 'betterseo_run_product_sync');
		if ($spawn && function_exists('spawn_cron')) {
			spawn_cron();
		}
	}
}

/**
 * ------------------------------------------------------------------
 * PLUGIN DEACTIVATION HOOK
 * ------------------------------------------------------------------
 */
register_deactivation_hook(__FILE__, 'betterseo_deactivation');
function betterseo_deactivation() {
	// Clear scheduled cron jobs
	wp_clear_scheduled_hook('betterseo_daily_product_sync');
	wp_clear_scheduled_hook('betterseo_run_product_sync');
	wp_clear_scheduled_hook('betterseo_daily_ecellar_sync');
	wp_clear_scheduled_hook('betterseo_run_ecellar_sync');
	
	// Flush rewrite rules
	flush_rewrite_rules();
}

/**
 * Minimal schema piece class for injecting Product schema into Yoast's @graph.
 * Implements the two methods Yoast calls on every piece (duck-typed, no interface required).
 */
class BetterSEO_Product_Schema_Piece {
	private $schema;
	public function __construct( array $schema ) {
		$this->schema = $schema;
	}
	public function is_needed() { return true; }
	public function generate()  { return $this->schema; }
}

if ( ! function_exists( 'betterseo_graph_has_id' ) ) {
	/**
	 * Whether the @graph already contains a node with the given @id.
	 */
	function betterseo_graph_has_id( $data, $id ) {
		if ( ! is_array( $data ) ) {
			return false;
		}
		foreach ( $data as $node ) {
			if ( is_array( $node ) && isset( $node['@id'] ) && $node['@id'] === $id ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'betterseo_rankmath_get_local_seo' ) ) {
	/**
	 * Read a Rank Math Local SEO (Titles & Meta) setting, with a fallback.
	 * Every value comes from the site's own Rank Math config, never hardcoded,
	 * so the plugin stays generic across shops.
	 */
	function betterseo_rankmath_get_local_seo( $key, $fallback = '' ) {
		if ( class_exists( 'RankMath\\Helper' ) && method_exists( 'RankMath\\Helper', 'get_settings' ) ) {
			$value = RankMath\Helper::get_settings( 'titles.' . $key );
			if ( ! empty( $value ) ) {
				return $value;
			}
		}
		$options = get_option( 'rank-math-options-titles' );
		if ( is_array( $options ) && ! empty( $options[ $key ] ) ) {
			return $options[ $key ];
		}
		return $fallback;
	}
}

if ( ! function_exists( 'betterseo_rankmath_knowledge_graph_nodes' ) ) {
	/**
	 * Build WebSite + Organization/Person nodes from the site's Rank Math Local
	 * SEO settings, so CPT product pages carry the same sitewide @graph entities
	 * Rank Math emits on regular pages. All values are per-site.
	 */
	function betterseo_rankmath_knowledge_graph_nodes() {
		$home            = home_url( '/' );
		$organization_id = $home . '#organization';
		$website_id      = $home . '#website';

		$kg_type   = betterseo_rankmath_get_local_seo( 'knowledgegraph_type', 'company' );
		$kg_name   = betterseo_rankmath_get_local_seo( 'knowledgegraph_name', get_bloginfo( 'name' ) );
		$kg_logo   = betterseo_rankmath_get_local_seo( 'knowledgegraph_logo', '' );
		$biz_type  = betterseo_rankmath_get_local_seo( 'local_business_type', '' );
		$site_name = betterseo_rankmath_get_local_seo( 'website_name', get_bloginfo( 'name' ) );

		if ( $kg_type === 'person' ) {
			$entity = array(
				'@type' => 'Person',
				'@id'   => $organization_id,
				'name'  => $kg_name,
				'url'   => $home,
			);
		} else {
			$entity = array(
				'@type' => ( ! empty( $biz_type ) && $biz_type !== 'Organization' ) ? array( 'Organization', $biz_type ) : 'Organization',
				'@id'   => $organization_id,
				'name'  => $kg_name,
				'url'   => $home,
			);
		}

		if ( ! empty( $kg_logo ) ) {
			$entity['logo'] = array(
				'@type'      => 'ImageObject',
				'@id'        => $home . '#logo',
				'url'        => $kg_logo,
				'contentUrl' => $kg_logo,
			);
			$entity['image'] = array( '@id' => $home . '#logo' );
		}

		$website = array(
			'@type'     => 'WebSite',
			'@id'       => $website_id,
			'url'       => $home,
			'name'      => $site_name,
			'publisher' => array( '@id' => $organization_id ),
		);

		return array(
			'betterseo_organization' => $entity,
			'betterseo_website'      => $website,
		);
	}
}

if ( ! function_exists( 'betterseo_rankmath_add_knowledge_graph' ) ) {
	/**
	 * Merge the WebSite + Organization nodes into Rank Math's @graph, skipping any
	 * node whose @id is already present.
	 */
	function betterseo_rankmath_add_knowledge_graph( $data ) {
		foreach ( betterseo_rankmath_knowledge_graph_nodes() as $node_key => $node ) {
			if ( ! betterseo_graph_has_id( $data, $node['@id'] ) ) {
				$data[ $node_key ] = $node;
			}
		}
		return $data;
	}
}

/**
 * ------------------------------------------------------------------
 * 1) GITHUB PLUGIN UPDATE CONFIGURATION
 * ------------------------------------------------------------------
 */

$puc_path = plugin_dir_path(__FILE__) . 'plugin-update-checker/plugin-update-checker.php';
if (file_exists($puc_path)) {
	require_once $puc_path;
	$myUpdateChecker = Puc_v4_Factory::buildUpdateChecker(
		'https://github.com/mdeiriondo/BetterSEO',
		__FILE__,
		'BetterSEO by Gorilion'
	);
	$myUpdateChecker->setBranch('main');
}

// eCellar integration
require_once plugin_dir_path(__FILE__) . 'inc/ecellar.php';


/**
 * ------------------------------------------------------------------
 * 2) ADMIN SETTINGS PAGE
 * ------------------------------------------------------------------
 *
 * This adds a page under "Settings" that lets you choose Rank Math or Yoast,
 * and also configure the Tenant ID.
 */
add_action('admin_menu', 'gorilion_seo_switcher_admin_menu');

function gorilion_seo_switcher_admin_menu()
{
	add_options_page(
		'BetterSEO Configuration',  // Page title
		'BetterSEO',                // Menu title
		'manage_options',           // Capability required
		'gorilion_seo_switcher',    // Menu slug
		'gorilion_seo_switcher_options_page'  // Callback function
	);
}

// Register the settings where we store the user's choices.
add_action('admin_init', 'gorilion_seo_switcher_register_settings');
add_action('load-settings_page_gorilion_seo_switcher', 'betterseo_settings_page_setup_notices');
add_action('admin_notices', 'betterseo_settings_page_admin_notices');

function gorilion_seo_switcher_register_settings()
{
	// Register the SEO plugin choice setting.
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'gorilion_seo_switcher_choice'
	);
	// Register the Tenant ID setting.
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_tenant_id'
	);
	// Platform selector: commerce7 | ecellar
	register_setting(
		'gorilion_seo_switcher_settings_group', 
		'betterseo_platform'
	);
	// eCellar credentials
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_ecellar_api_key'
	);
	// eCellar shop path (e.g. product-detail, shop)
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_ecellar_shop_path'
	);
	// eCellar category path (e.g. category). Empty = categories live under the shop path.
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_ecellar_category_path'
	);
	// BetterSEO fields
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_user'
	);
	// Mode: 'cpt' (new) or 'page' (legacy)
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_mode'
	);
	register_setting(
		'gorilion_seo_switcher_settings_group',
		'betterseo_c7_app_key_encrypted',
		array('sanitize_callback' => 'betterseo_sanitize_c7_app_key')
	);
}

function betterseo_settings_page_setup_notices() {
	remove_action('admin_notices', 'settings_errors');
	delete_transient('settings_errors');
	global $wp_settings_errors;
	$wp_settings_errors = array();
}

function betterseo_settings_page_admin_notices() {
	if (!function_exists('get_current_screen')) {
		return;
	}
	$screen = get_current_screen();
	if (!$screen || $screen->id !== 'settings_page_gorilion_seo_switcher') {
		return;
	}

	$user_id = get_current_user_id();
	if (!$user_id) {
		return;
	}

	$notice = get_transient('betterseo_c7_app_key_notice_' . $user_id);
	if (!is_array($notice) || empty($notice['message'])) {
		return;
	}

	delete_transient('betterseo_c7_app_key_notice_' . $user_id);

	$type = isset($notice['type']) ? $notice['type'] : 'error';
	if (!in_array($type, array('error', 'warning', 'success', 'info'), true)) {
		$type = 'error';
	}

	printf(
		'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
		esc_attr($type),
		esc_html($notice['message'])
	);
}

function betterseo_set_c7_app_key_admin_notice($message, $type = 'error') {
	static $added = false;
	if ($added) {
		return;
	}
	$added = true;

	$user_id = get_current_user_id();
	if (!$user_id) {
		return;
	}

	set_transient(
		'betterseo_c7_app_key_notice_' . $user_id,
		array(
			'message' => $message,
			'type'    => $type,
		),
		60
	);
}

function betterseo_sanitize_c7_app_key($value) {
	if (empty($_POST['betterseo_c7_app_key'])) {
		return get_option('betterseo_c7_app_key_encrypted', '');
	}
	$plaintext = sanitize_text_field(wp_unslash($_POST['betterseo_c7_app_key']));
	$tenant_id = '';
	if (!empty($_POST['betterseo_tenant_id'])) {
		$tenant_id = sanitize_text_field(wp_unslash($_POST['betterseo_tenant_id']));
	}
	if ($tenant_id === '') {
		$tenant_id = get_option('betterseo_tenant_id', '');
	}
	$status = betterseo_c7_validate_app_key($plaintext, $tenant_id);
	if ($status === 'invalid') {
		return get_option('betterseo_c7_app_key_encrypted', '');
	}
	return betterseo_c7_encrypt($plaintext);
}

/**
 * @return string 'valid'|'invalid'|'unverified'
 */
function betterseo_c7_validate_app_key($plaintext, $tenant_id = '') {
	if ($tenant_id === '') {
		$tenant_id = get_option('betterseo_tenant_id', '');
	}
	if (empty($tenant_id)) {
		betterseo_set_c7_app_key_admin_notice(
			__('Commerce7 App Key saved, but Tenant ID is missing — could not verify.', 'gorilion-seo-switcher'),
			'warning'
		);
		return 'unverified';
	}

	$url = 'https://api.commerce7.com/v1/product?page=1&limit=1';
	$curl = curl_init($url);
	curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($curl, CURLOPT_HTTPHEADER, array('tenant: ' . $tenant_id));
	curl_setopt($curl, CURLOPT_USERPWD, BETTERSEO_C7_APP_ID . ':' . $plaintext);
	curl_setopt($curl, CURLOPT_TIMEOUT, 15);

	curl_exec($curl);
	$code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	curl_close($curl);

	if ($code === 401) {
		betterseo_set_c7_app_key_admin_notice(
			__('App Key rejected — verify it was copy-pasted correctly or contact Gorilion. Key was not saved.', 'gorilion-seo-switcher'),
			'error'
		);
		return 'invalid';
	}
	if ($code === 403) {
		betterseo_set_c7_app_key_admin_notice(
			__('App Key rejected — verify it was copy-pasted correctly or contact Gorilion. Key was not saved.', 'gorilion-seo-switcher'),
			'error'
		);
		return 'invalid';
	}
	if ($code !== 200) {
		betterseo_set_c7_app_key_admin_notice(
			__('Couldn\'t reach Commerce7 — check tenant ID and network. Key was saved but not verified.', 'gorilion-seo-switcher'),
			'warning'
		);
		return 'unverified';
	}
	return 'valid';
}

/**
 * Trash /product page when settings are saved in CPT + Commerce7 mode
 */
add_action('update_option_betterseo_mode', 'betterseo_trash_product_page_on_save', 10, 3);
add_action('update_option_gorilion_seo_switcher_choice', 'betterseo_trash_product_page_on_save', 10, 3);
function betterseo_trash_product_page_on_save($old_value, $value, $option) {
    if (betterseo_get_mode() === 'cpt' && get_option('betterseo_platform', 'commerce7') === 'commerce7') {
        $product_page = get_page_by_path('product');
        if ($product_page instanceof WP_Post && $product_page->post_status !== 'trash') {
            wp_trash_post($product_page->ID);
        }
    }
}
 
add_action('update_option_betterseo_tenant_id', 'betterseo_on_tenant_change', 10, 3);

add_action('update_option_betterseo_tenant_id', 'betterseo_on_tenant_change', 10, 3);

function betterseo_on_tenant_change($old_value, $value, $option) {
	if (empty($value) || $value === $old_value) {
		return;
	}
	// Schedule sync to run asynchronously (non-blocking)
	betterseo_log('BetterSEO: Tenant ID changed, scheduling immediate async sync');
	
	// Clear any existing scheduled sync first
	wp_clear_scheduled_hook('betterseo_run_product_sync');
	
	// Schedule for immediate execution (1 second delay)
	wp_schedule_single_event(time() + 1, 'betterseo_run_product_sync');
	
	// Force WordPress to spawn the cron process immediately in the background
	if (function_exists('spawn_cron')) {
		spawn_cron();
	}
}

add_action('update_option_betterseo_c7_app_key_encrypted', 'betterseo_on_c7_app_key_change', 10, 3);

function betterseo_on_c7_app_key_change($old_value, $value, $option) {
	if ($value === $old_value) {
		return;
	}
	if (betterseo_c7_get_app_key() === null) {
		return;
	}
	if (betterseo_get_mode() !== 'cpt') {
		return;
	}
	if (get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}
	betterseo_schedule_product_sync(1, true);
}

add_action('update_option_betterseo_platform', 'betterseo_on_platform_change', 10, 3);
add_action('update_option_betterseo_ecellar_api_key', 'betterseo_on_ecellar_credentials_change', 10, 3);
add_action('update_option_betterseo_ecellar_shop_path', 'betterseo_on_ecellar_credentials_change', 10, 3);
add_action('added_option', 'betterseo_on_ecellar_option_added', 10, 2);

function betterseo_on_ecellar_option_added( $option, $value ) {
	if ( $option !== 'betterseo_ecellar_api_key' && $option !== 'betterseo_ecellar_shop_path' ) {
		return;
	}
	betterseo_maybe_schedule_ecellar_sync();
}

function betterseo_on_ecellar_credentials_change( $old_value, $value, $option ) {
	betterseo_maybe_schedule_ecellar_sync();
}

function betterseo_maybe_schedule_ecellar_sync() {
	if ( get_option('betterseo_platform', 'commerce7') !== 'ecellar' ) {
		return;
	}
	if ( get_option('betterseo_ecellar_api_key', '') === '' || get_option('betterseo_ecellar_shop_path', '') === '' ) {
		return;
	}
	flush_rewrite_rules();
	wp_clear_scheduled_hook('betterseo_run_ecellar_sync');
	wp_schedule_single_event(time() + 1, 'betterseo_run_ecellar_sync');
	if ( function_exists('spawn_cron') ) {
		spawn_cron();
	}
}

function betterseo_on_platform_change($old_value, $value, $option) {
	if ($value === 'ecellar') {
		// eCellar is always CPT mode
		update_option('betterseo_mode', 'cpt');
		flush_rewrite_rules();
		// Only schedule sync if credentials are already present
		if ( get_option('betterseo_ecellar_api_key', '') !== '' && get_option('betterseo_ecellar_shop_path', '') !== '' ) {
			wp_clear_scheduled_hook( 'betterseo_run_ecellar_sync' );
			wp_schedule_single_event( time() + 1, 'betterseo_run_ecellar_sync' );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}
	} elseif ($value === 'commerce7') {
		// Commerce7 defaults to CPT mode - trigger full setup
		update_option('betterseo_mode', 'cpt');
		betterseo_migrate_to_cpt_mode();
	}
}

function betterseo_get_mode() {
	$mode = get_option('betterseo_mode', 'cpt');
	return ($mode === 'page') ? 'page' : 'cpt';
}

/**
 * Migrate to legacy PAGE mode (rollback from CPT mode).
 */
function betterseo_migrate_to_page_mode() {
	// 1) Ensure /product page exists with required content.
	//    Do not run any manual SQL; just rely on core helpers and create if missing.
	$product_page = get_page_by_path('product');
	if ($product_page instanceof WP_Post) {
		wp_update_post(array(
			'ID'          => $product_page->ID,
			'post_status' => 'publish',
		));
	} else {
		$page_id = wp_insert_post(array(
			'post_title'   => 'Product',
			'post_name'    => 'product',
			'post_content' => '<div id="c7-content"></div>',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		));
		if ($page_id && !is_wp_error($page_id)) {
			$product_page = get_post($page_id);
		}
	}

	// 2) Re-enable Redirection rules for /product
	global $wpdb;
	$table_items = $wpdb->prefix . 'redirection_items';
	if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_items)) === $table_items) {
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_items} SET status = 'enabled' WHERE (url IN (%s, %s) OR match_url IN (%s, %s))",
				'/product',
				'/product/',
				'/product',
				'/product/'
			)
		);
	}

	// 3) Delete all c7_product posts only if they were created by this plugin
	if (get_option('betterseo_c7_product_owned')) {
		$cpt_posts = get_posts(array(
			'post_type'      => 'c7_product',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		));
		if (!empty($cpt_posts)) {
			foreach ($cpt_posts as $post_id) {
				wp_delete_post($post_id, true);
			}
		}
		delete_option('betterseo_c7_product_owned');
	}

	// 4) Unschedule Commerce7 sync cron
	$timestamp = wp_next_scheduled('betterseo_daily_product_sync');
	if ($timestamp) {
		wp_unschedule_event($timestamp, 'betterseo_daily_product_sync');
	}

	// 5) Switch mode flag
	update_option('betterseo_mode', 'page');
}

/**
 * Migrate to CPT mode (from legacy PAGE mode).
 */
function betterseo_migrate_to_cpt_mode() {
	// 1) Delete /product page to avoid conflicts
	$product_page = get_page_by_path('product');
	if ($product_page instanceof WP_Post) {
		// Move the page to trash instead of permanently deleting it, so any
		// custom layout (e.g. Elementor) can be restored when rolling back.
		wp_trash_post($product_page->ID);
	}

	// 2) Disable Redirection rules for /product
	global $wpdb;
	$table_items = $wpdb->prefix . 'redirection_items';
	if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_items)) === $table_items) {
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table_items} SET status = 'disabled' WHERE (url IN (%s, %s) OR match_url IN (%s, %s))",
				'/product',
				'/product/',
				'/product',
				'/product/'
			)
		);
	}

	// 3) Ensure cron is scheduled for Commerce7 sync (sync function itself guards by platform/mode)
	if (!wp_next_scheduled('betterseo_daily_product_sync')) {
		wp_schedule_event(time(), 'daily', 'betterseo_daily_product_sync');
	}

	// 4) Switch mode flag
	update_option('betterseo_mode', 'cpt');
	
	// 5) Flush rewrite rules so /product/slug URLs work immediately
	flush_rewrite_rules();
	
	// 6) Trigger initial sync
	betterseo_schedule_product_sync(1, true);
}

/**
 * ------------------------------------------------------------------
 * REGISTER CUSTOM POST TYPE FOR PRODUCTS
 * ------------------------------------------------------------------
 */
add_action('init', 'betterseo_register_product_cpt');
function betterseo_register_product_cpt() {
	if (betterseo_get_mode() === 'cpt' && get_option('betterseo_platform', 'commerce7') !== 'ecellar') {
		register_post_type('c7_product', array(
			'labels' => array(
				'name' => 'BetterSEO Products',
				'singular_name' => 'BetterSEO Product',
				'add_new' => 'Add New Product',
				'add_new_item' => 'Add New BetterSEO Product',
				'edit_item' => 'Edit BetterSEO Product'
			),
			'public' => true,
			'publicly_queryable' => true,
			'show_ui' => true,
			'has_archive' => true,
			'rewrite' => array(
				'slug'       => 'product',
				'with_front' => false,
			),
			'supports' => array('title', 'editor', 'elementor'),
			'show_in_rest' => true,
			'show_in_menu' => false,
			'menu_icon' => 'dashicons-products'
		));
	}
}

/**
 * ------------------------------------------------------------------
 * COLLECTION SLUG CAPTURE (no CPT)
 * ------------------------------------------------------------------
 *
 * Capture /collection/<slug> into a query var so the single `collection`
 * page can list only that collection's products. This REPLACES the
 * Redirection pass-through rule (/collection/.+ -> /collection/) that
 * stripped the sub-slug before PHP could read it. That Redirection rule
 * MUST be disabled, or it intercepts the request first.
 *
 * After deploying, re-save Settings > Permalinks once to flush the rules.
 */
add_action('init', 'betterseo_register_collection_rewrite');
function betterseo_register_collection_rewrite() {
	// Only intercept /collection/<something>; the bare /collection/ page keeps
	// resolving natively (the regex requires a non-empty sub-slug).
	add_rewrite_rule(
		'^collection/([^/]+)/?$',
		'index.php?pagename=collection&collection_slug=$matches[1]',
		'top'
	);
}

add_filter('query_vars', 'betterseo_register_collection_query_var');
function betterseo_register_collection_query_var($vars) {
	$vars[] = 'collection_slug';
	return $vars;
}

/**
 * Prevent WordPress from 301-ing /collection/<slug> back to /collection/.
 * Because the rule resolves to the `collection` page (whose canonical is
 * /collection/), redirect_canonical() would otherwise strip our sub-slug.
 */
add_filter('redirect_canonical', 'betterseo_keep_collection_sub_slug', 10, 2);
function betterseo_keep_collection_sub_slug($redirect_url, $requested_url) {
	$collection_slug = get_query_var('collection_slug');
	if (is_string($collection_slug) && $collection_slug !== '') {
		return false;
	}
	return $redirect_url;
}

/**
 * ------------------------------------------------------------------
 * COMMERCE7 API HELPERS
 * ------------------------------------------------------------------
 */
function betterseo_c7_build_url($type) {
	$admin = betterseo_c7_get_app_key() !== null;

	if ($type === 'list') {
		return $admin
			? 'https://api.commerce7.com/v1/product'
			: 'https://api.commerce7.com/v1/product/for-web';
	}

	return '';
}

function betterseo_c7_api_request($url, $timeout = 30, $use_app_auth = false) {
	$tenant_id = get_option('betterseo_tenant_id', '');
	$headers = array('tenant: ' . $tenant_id);

	$curl = curl_init($url);
	curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
	curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);

	if ($use_app_auth) {
		$app_key = betterseo_c7_get_app_key();
		if ($app_key !== null) {
			curl_setopt($curl, CURLOPT_USERPWD, BETTERSEO_C7_APP_ID . ':' . $app_key);
		}
	}

	$body = curl_exec($curl);
	$code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

	if ($body === false) {
		$error = curl_error($curl);
		curl_close($curl);
		return new WP_Error('betterseo_c7_curl', $error);
	}

	curl_close($curl);
	return array('code' => $code, 'body' => $body);
}

/**
 * Resolve the selling price and the strikethrough (regular) price of a Commerce7 variant.
 *
 * Commerce7 returns three amounts in cents:
 * - price:          base price
 * - comparePrice:   manual "was" price shown struck through (optional)
 * - addToCartPrice: base price after active public promotions (only on /for-web)
 *
 * @param array|object|null $variant
 * @return array Keys price (float|'') = what the customer pays,
 *               regular_price (float|'') = struck-through price, set only when on sale.
 */
function betterseo_c7_resolve_variant_pricing($variant) {
	$variant = (array) $variant;
	$result  = array('price' => '', 'regular_price' => '');

	if (!isset($variant['price']) || !is_numeric($variant['price'])) {
		return $result;
	}

	$base    = (float) $variant['price'] / 100.0;
	$selling = $base;
	if (isset($variant['addToCartPrice']) && is_numeric($variant['addToCartPrice'])) {
		$selling = (float) $variant['addToCartPrice'] / 100.0;
	}

	$regular = $base;
	if (isset($variant['comparePrice']) && is_numeric($variant['comparePrice'])) {
		$regular = max($regular, (float) $variant['comparePrice'] / 100.0);
	}

	$result['price'] = $selling;
	if ($regular > $selling) {
		$result['regular_price'] = $regular;
	}
	return $result;
}

/**
 * Google merchant listing strikethrough price node for an Offer.
 *
 * @param float|string $regular_price
 * @return array|null Null when there is no active sale.
 */
function betterseo_offer_strikethrough_spec($regular_price) {
	if ($regular_price === '' || $regular_price === null) {
		return null;
	}
	return array(
		'@type'         => 'UnitPriceSpecification',
		'priceType'     => 'https://schema.org/StrikethroughPrice',
		'price'         => $regular_price,
		'priceCurrency' => betterseo_c7_get_currency(),
	);
}

/**
 * Store currency (ISO 4217, e.g. "AUD") configured in Commerce7.
 *
 * Read from the public /setting/for-web endpoint and cached for 12 hours.
 * Falls back to USD when it cannot be read; the fallback is cached briefly so
 * an API outage does not add a request to every page view.
 *
 * @return string
 */
function betterseo_c7_get_currency() {
	static $memo = null;
	if ($memo !== null) {
		return $memo;
	}

	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) {
		$memo = 'USD';
		return $memo;
	}

	$cache_key = 'betterseo_c7_currency_' . md5($tenant_id);
	$cached    = get_transient($cache_key);
	if (is_string($cached) && $cached !== '') {
		$memo = $cached;
		return $memo;
	}

	$currency = '';
	$result   = betterseo_c7_api_request('https://api.commerce7.com/v1/setting/for-web', 10);
	if (!is_wp_error($result) && $result['code'] === 200) {
		$data = json_decode($result['body'], true);
		if (is_array($data) && isset($data['currency']) && preg_match('/^[A-Z]{3}$/', (string) $data['currency'])) {
			$currency = (string) $data['currency'];
		}
	}

	if ($currency === '') {
		$memo = 'USD';
		set_transient($cache_key, $memo, 15 * MINUTE_IN_SECONDS);
		return $memo;
	}

	$memo = $currency;
	set_transient($cache_key, $memo, 12 * HOUR_IN_SECONDS);
	return $memo;
}

/**
 * schema.org availability of a Commerce7 variant.
 *
 * Only a "Dont Sell" inventory policy can run out: it is OutOfStock when no
 * location has stock available for sale. Any other policy (back order, not
 * tracked) keeps selling, so it is InStock. Missing inventory data is treated
 * as InStock rather than guessing the product is unavailable.
 *
 * @param array|object|null $variant
 * @return string
 */
function betterseo_c7_variant_availability($variant) {
	$in_stock = 'https://schema.org/InStock';
	$variant  = (array) $variant;

	$policy = isset($variant['inventoryPolicy']) ? (string) $variant['inventoryPolicy'] : '';
	if ($policy !== 'Dont Sell' || !isset($variant['inventory'])) {
		return $in_stock;
	}

	$available = 0;
	foreach ((array) $variant['inventory'] as $location) {
		$location = (array) $location;
		if (isset($location['availableForSaleCount']) && is_numeric($location['availableForSaleCount'])) {
			$available += (int) $location['availableForSaleCount'];
		}
	}

	return $available > 0 ? $in_stock : 'https://schema.org/OutOfStock';
}

/**
 * Public URL of a product page, following the site's permalink trailing-slash
 * setting so it matches the URL WordPress actually serves (no redirect).
 *
 * @param string $path Product slug, or a site-relative path when $is_path is true.
 * @param bool   $is_path
 * @return string
 */
function betterseo_product_url($path, $is_path = false) {
	$path = $is_path ? '/' . trim((string) $path, '/') : '/product/' . rawurlencode((string) $path);
	return home_url(user_trailingslashit($path));
}

/**
 * Remove the duplicate meta description on Commerce7 pages.
 *
 * commerce7.js renders its pages through React Helmet, which injects its own
 * <meta name="description" data-react-helmet> client-side without removing the
 * one printed server-side, so the rendered DOM ends up with two. Once Helmet's
 * tag appears, ours is removed (Helmet owns its tag and would re-create it if we
 * removed that one instead). Ours stays in the server HTML for non-JS crawlers,
 * and is kept if Helmet never adds one.
 */
add_action('wp_head', 'betterseo_c7_dedupe_meta_description_script', 99);
function betterseo_c7_dedupe_meta_description_script() {
	global $post;
	if (!is_object($post) || get_option('betterseo_platform', 'commerce7') !== 'commerce7') {
		return;
	}
	$is_c7_page = $post->post_type === 'c7_product'
		|| in_array($post->post_name, array('product', 'collection'), true);
	if (!$is_c7_page) {
		return;
	}
	?>
<script>
(function () {
	var dedupe = function () {
		if (!document.querySelector('meta[name="description"][data-react-helmet]')) {
			return false;
		}
		document.querySelectorAll('meta[name="description"]:not([data-react-helmet])').forEach(function (m) {
			m.parentNode.removeChild(m);
		});
		return true;
	};
	if (dedupe() || !window.MutationObserver) {
		return;
	}
	var observer = new MutationObserver(function () {
		if (dedupe()) {
			observer.disconnect();
		}
	});
	observer.observe(document.head, { childList: true });
	setTimeout(function () { observer.disconnect(); }, 10000);
})();
</script>
	<?php
}

function betterseo_c7_parse_product_fields_from_api($data) {
	if (!is_array($data)) {
		return array(
			'title'         => '',
			'description'   => '',
			'image'         => '',
			'price'         => '',
			'regular_price' => '',
			'sku'           => '',
		);
	}
	if (isset($data['product']) && is_array($data['product'])) {
		$data = $data['product'];
	}

	$title = '';
	if (!empty($data['seo']['title'])) {
		$title = (string) $data['seo']['title'];
	} elseif (!empty($data['title'])) {
		$title = (string) $data['title'];
	}

	$description = '';
	if (!empty($data['seo']['description'])) {
		$description = (string) $data['seo']['description'];
	}

	$image = '';
	if (!empty($data['image'])) {
		$image = (string) $data['image'];
	} elseif (!empty($data['images'][0]['src'])) {
		$image = (string) $data['images'][0]['src'];
	}

	$pricing = betterseo_c7_resolve_variant_pricing(isset($data['variants'][0]) ? $data['variants'][0] : null);

	$sku = '';
	if (!empty($data['variants'][0]['sku'])) {
		$sku = (string) $data['variants'][0]['sku'];
	}

	return array(
		'title'         => $title,
		'description'   => $description,
		'image'         => $image,
		'price'         => $pricing['price'],
		'regular_price' => $pricing['regular_price'],
		'sku'           => $sku,
		'availability'  => betterseo_c7_variant_availability(isset($data['variants'][0]) ? $data['variants'][0] : null),
	);
}

/**
 * Fetch web-available Commerce7 products from the public for-web endpoint.
 *
 * Paginated and capped. When $slug is given, fetches only that collection's
 * products (collectionSlug); otherwise fetches the full catalog. With a slug,
 * the same response also carries the collection itself (title, content, seo),
 * which is captured from the first page at no extra request.
 *
 * @param string $slug Optional collection slug.
 * @return array { products: array, collection: array|null }
 */
function betterseo_c7_fetch_collection_data($slug = '') {
	$max_items  = 200;
	$products   = array();
	$collection = null;
	$page       = 1;

	$base = 'https://api.commerce7.com/v1/product/for-web?';
	if ($slug !== '') {
		$base .= 'collectionSlug=' . rawurlencode($slug) . '&';
	}

	while (count($products) < $max_items) {
		$url    = $base . 'page=' . $page;
		$result = betterseo_c7_api_request($url, 10, false);
		if (is_wp_error($result) || (int) $result['code'] !== 200) {
			break;
		}

		$data = json_decode($result['body'], true);
		if (!is_array($data)) {
			break;
		}
		if ($collection === null && isset($data['collection']) && is_array($data['collection'])) {
			$collection = $data['collection'];
		}
		if (empty($data['products']) || !is_array($data['products'])) {
			break;
		}

		$products = array_merge($products, $data['products']);

		$total = isset($data['total']) ? (int) $data['total'] : 0;
		if ($total > 0 && count($products) >= $total) {
			break;
		}
		$page++;
	}

	return array(
		'products'   => array_slice($products, 0, $max_items),
		'collection' => $collection,
	);
}

/**
 * Normalize a collection slug coming from the URL / query var.
 * The base page name "collection" is not a real collection slug.
 *
 * @param mixed $slug
 * @return string
 */
function betterseo_c7_normalize_collection_slug($slug) {
	$slug = is_string($slug) ? trim($slug) : '';
	return $slug === 'collection' ? '' : $slug;
}

/**
 * Cached collection data (products + collection object) for a slug.
 *
 * Caches only data, never request-specific output, so every URL builds its own
 * schema / meta from it. Memoized per request because the title, meta and schema
 * hooks all read it. The key prefix differs from the old product-only cache so
 * stale transients in the old format are never read as the new one.
 *
 * @param string $slug Collection slug ('' = full catalog).
 * @return array|null { products: array, collection: array|null }, or null when empty.
 */
function betterseo_c7_get_collection_data($slug = '') {
	static $memo = array();

	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) {
		return null;
	}

	$slug = betterseo_c7_normalize_collection_slug($slug);
	if (array_key_exists($slug, $memo)) {
		return $memo[$slug];
	}

	$cache_key = $slug !== ''
		? 'betterseo_c7_colldata_' . md5($tenant_id . '|' . $slug)
		: 'betterseo_c7_colldata_all_' . md5($tenant_id);

	$data = get_transient($cache_key);
	if (!is_array($data) || !isset($data['products'])) {
		$data = betterseo_c7_fetch_collection_data($slug);
		if (!empty($data['products'])) {
			set_transient($cache_key, $data, 2 * HOUR_IN_SECONDS);
		}
	}

	$memo[$slug] = empty($data['products']) ? null : $data;
	return $memo[$slug];
}

/**
 * Convert an HTML fragment to single-line plain text (drops <style>/<script>
 * blocks and comments, decodes entities, collapses whitespace).
 *
 * @param string $html
 * @return string
 */
function betterseo_html_to_plain_text($html) {
	$text = preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', ' ', (string) $html);
	$text = preg_replace('#<!--.*?-->#s', ' ', (string) $text);
	$text = wp_strip_all_tags((string) $text);
	$text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
	return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
}

/**
 * Whether a text looks like CSS rather than prose. Commerce7 auto-generates the
 * SEO description from the collection content, so a content that starts with a
 * <style> block yields a "description" made of CSS rules.
 *
 * @param string $text
 * @return bool
 */
function betterseo_text_looks_like_css($text) {
	return (bool) preg_match('/\{[^}]*:[^}]*;|--[a-z0-9-]+\s*:/i', (string) $text);
}

/**
 * Truncate text to $max characters on a word boundary, adding an ellipsis.
 *
 * @param string $text
 * @param int    $max
 * @return string
 */
function betterseo_truncate_text($text, $max = 160) {
	$text = (string) $text;
	if (mb_strlen($text) <= $max) {
		return $text;
	}
	$cut   = mb_substr($text, 0, $max);
	$space = mb_strrpos($cut, ' ');
	if ($space !== false && $space > $max * 0.6) {
		$cut = mb_substr($cut, 0, $space);
	}
	return rtrim($cut, " ,.;:-") . '…';
}

/**
 * SEO meta for a Commerce7 collection page, taken from the collection itself.
 *
 * - name:        collection Title.
 * - title:       collection SEO title; falls back to "{name} - {site name}" when
 *                it is empty or just equal to the name (Commerce7's default).
 * - description: collection SEO description; falls back to the collection
 *                content as plain text. CSS-looking values are discarded.
 * - url:         self canonical, /collection/{slug}/.
 *
 * Only for a real slug: the bare /collection/ page (and legacy sites without the
 * new routing) keep their current meta untouched.
 *
 * @param string $slug Collection slug.
 * @return array|null { name, title, description, url }, or null when unavailable.
 */
function betterseo_c7_get_collection_meta($slug) {
	$slug = betterseo_c7_normalize_collection_slug($slug);
	if ($slug === '') {
		return null;
	}

	$data = betterseo_c7_get_collection_data($slug);
	if (!is_array($data) || empty($data['collection']) || !is_array($data['collection'])) {
		return null;
	}
	$collection = $data['collection'];

	$name = isset($collection['title']) ? betterseo_html_to_plain_text($collection['title']) : '';
	if ($name === '') {
		return null;
	}
	$seo = isset($collection['seo']) && is_array($collection['seo']) ? $collection['seo'] : array();

	// Commerce7 defaults the SEO title to the collection title when none was set,
	// so an SEO title equal to the name is treated as "not set" and gets the site
	// name appended, like any other fallback.
	$title = isset($seo['title']) ? betterseo_html_to_plain_text($seo['title']) : '';
	if ($title === '' || $title === $name || betterseo_text_looks_like_css($title)) {
		$title = $name . ' - ' . get_bloginfo('name');
	}

	$description = isset($seo['description']) ? betterseo_html_to_plain_text($seo['description']) : '';
	if ($description === '' || betterseo_text_looks_like_css($description)) {
		$description = isset($collection['content']) ? betterseo_html_to_plain_text($collection['content']) : '';
	}
	if (betterseo_text_looks_like_css($description)) {
		$description = '';
	}

	return array(
		'name'        => $name,
		'title'       => $title,
		'description' => betterseo_truncate_text($description, 160),
		'url'         => home_url('/collection/' . rawurlencode($slug) . '/'),
	);
}

/**
 * Build a CollectionPage + ItemList schema array for a Commerce7 collection.
 *
 * Hybrid: when a real collection $slug reaches PHP, lists that collection's
 * products (precise). When it does not — e.g. the Redirection rule
 * (/collection/.+ -> /collection/, "pass") strips the sub-slug before PHP, so
 * every /collection/* URL renders the same /collection/ page — it falls back to
 * the full web-available catalog served identically on every collection URL.
 * Paginated, capped, and cached ~2h (per tenant+slug precise, per tenant for all).
 *
 * Returns the schema WITHOUT an @context key, so the Yoast graph can embed it
 * directly; the Rank Math path adds @context when echoing a standalone script.
 *
 * @param string $slug Optional collection slug from the URL.
 * @return array|null Schema array, or null when unavailable / empty.
 */
function betterseo_c7_build_collection_itemlist($slug = '') {
	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) {
		return null;
	}

	$slug = betterseo_c7_normalize_collection_slug($slug);

	// Data (not the schema) is cached per slug; the schema is rebuilt per request
	// because it embeds the request URL.
	//
	// No full-catalog fallback: a real slug that returns no products yields an empty
	// result (and thus no ItemList), instead of advertising the whole catalog on an
	// empty or non-existent collection. The full catalog is served only for the
	// empty slug ($slug === ''), i.e. the bare /collection/ page.
	$data = betterseo_c7_get_collection_data($slug);
	if (!is_array($data)) {
		return null;
	}
	$products = $data['products'];

	$elements = array();
	$position = 1;

	foreach ($products as $product) {
		if (!is_array($product) || empty($product['slug'])) {
			continue;
		}
		$fields = betterseo_c7_parse_product_fields_from_api($product);
		if ($fields['title'] === '') {
			continue;
		}

		$product_url = betterseo_product_url((string) $product['slug']);
		$item = array(
			'@type' => 'Product',
			'name'  => $fields['title'],
			'url'   => $product_url,
		);
		if ($fields['image'] !== '') {
			$item['image'] = $fields['image'];
		}
		if ($fields['sku'] !== '') {
			$item['sku'] = $fields['sku'];
		}
		if ($fields['price'] !== '') {
			$offer = array(
				'@type'         => 'Offer',
				'url'           => $product_url,
				'priceCurrency' => betterseo_c7_get_currency(),
				'price'         => (string) $fields['price'],
				'availability'  => $fields['availability'],
			);
			$strikethrough = betterseo_offer_strikethrough_spec($fields['regular_price']);
			if ($strikethrough !== null) {
				$offer['priceSpecification'] = $strikethrough;
			}
			$item['offers'] = $offer;
		}

		$elements[] = array(
			'@type'    => 'ListItem',
			'position' => $position++,
			'item'     => $item,
		);
	}

	if (empty($elements)) {
		return null;
	}

	// A real collection is named (and described) after itself; the full-catalog
	// list on the bare /collection/ page is named after the site.
	$meta            = betterseo_c7_get_collection_meta($slug);
	$collection_name = is_array($meta) ? $meta['name'] : get_bloginfo('name');

	$current_url = 'https://' . rtrim($_SERVER['HTTP_HOST'], '/') . strtok($_SERVER['REQUEST_URI'], '?');

	$schema = array(
		'@type'      => 'CollectionPage',
		'@id'        => $current_url . '#collection',
		'url'        => $current_url,
		'name'       => $collection_name,
		'mainEntity' => array(
			'@type'           => 'ItemList',
			'numberOfItems'   => count($elements),
			'itemListElement' => $elements,
		),
	);
	if (is_array($meta) && $meta['description'] !== '') {
		$schema['description'] = $meta['description'];
	}

	return $schema;
}

/**
 * Admin product fetch for club fallback (OG + Yoast schema). Cached 10 min per tenant + C7 product id.
 *
 * @param WP_Post $post
 * @return array|null Keys title, description, image, price, sku.
 */
function betterseo_get_c7_admin_product_data_for_post($post) {
	if (!($post instanceof WP_Post)) {
		return null;
	}

	if (betterseo_c7_get_app_key() === null) {
		return null;
	}

	$tenant_id = get_option('betterseo_tenant_id', '');
	$product_id = $post->post_type === 'c7_product'
		? (string) get_post_meta($post->ID, '_c7_product_id', true)
		: '';
	if (empty($tenant_id) || $product_id === '') {
		return null;
	}

	$cache_key = 'betterseo_c7_og_admin_' . md5($tenant_id . '|' . $product_id);
	$cached = get_transient($cache_key);
	if (is_array($cached)) {
		return $cached;
	}

	$url = 'https://api.commerce7.com/v1/product/' . rawurlencode($product_id);
	$result = betterseo_c7_api_request($url, 10, true);
	if (is_wp_error($result)) {
		betterseo_log('BetterSEO OG Admin: ' . $result->get_error_message() . ' (id: ' . $product_id . ')');
		return null;
	}
	if ((int) $result['code'] !== 200 || empty($result['body'])) {
		betterseo_log('BetterSEO OG Admin: HTTP ' . $result['code'] . ' (id: ' . $product_id . ')');
		return null;
	}

	$data = json_decode($result['body'], true);
	$parsed = betterseo_c7_parse_product_fields_from_api($data);
	if ($parsed['title'] === '' && $parsed['description'] === '' && $parsed['image'] === '') {
		return null;
	}

	set_transient($cache_key, $parsed, 10 * MINUTE_IN_SECONDS);
	return $parsed;
}

/**
 * OG fallback for club products: /for-web first (caller passes result); Admin GET /v1/product/{id} if still empty.
 *
 * @param WP_Post $post
 * @param array|null $for_web Keys title, description, image from /for-web.
 * @return array|null OG fields or null when for-web already sufficient or unavailable.
 */
function betterseo_get_c7_og_data_for_post($post, $for_web = null) {
	if (!($post instanceof WP_Post)) {
		return null;
	}

	$for_web = is_array($for_web) ? $for_web : array();
	$title = isset($for_web['title']) ? trim((string) $for_web['title']) : '';
	$description = isset($for_web['description']) ? trim((string) $for_web['description']) : '';
	$image = isset($for_web['image']) ? trim((string) $for_web['image']) : '';

	if ($title !== '' || $description !== '' || $image !== '') {
		return null;
	}

	$admin = betterseo_get_c7_admin_product_data_for_post($post);
	if (!is_array($admin)) {
		return null;
	}

	return array(
		'title'       => $admin['title'],
		'description' => $admin['description'],
		'image'       => $admin['image'],
	);
}

/**
 * SEO data for Yoast Product schema: /for-web first, then Admin product API.
 *
 * @param WP_Post $post
 * @return array|null Keys title, description, image, price, sku.
 */
function betterseo_get_c7_product_seo_data_for_post($post) {
	if (!($post instanceof WP_Post)) {
		return null;
	}
	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) {
		return null;
	}
	$slug = $post->post_name;
	if (empty($slug)) {
		return null;
	}

	$cache_key = 'betterseo_c7_seo_' . md5($tenant_id . '|' . $slug);
	$cached = get_transient($cache_key);
	if (is_array($cached)) {
		return $cached;
	}

	$url = 'https://api.commerce7.com/v1/product/slug/' . urlencode($slug) . '/for-web';
	$response = wp_remote_get($url, array(
		'timeout' => 10,
		'headers' => array('tenant' => $tenant_id),
	));
	if (is_wp_error($response)) {
		return null;
	}
	$code = wp_remote_retrieve_response_code($response);
	$body = wp_remote_retrieve_body($response);
	if ((int) $code !== 200 || empty($body)) {
		return null;
	}
	$data = json_decode($body, true);
	if (!is_array($data)) {
		return null;
	}

	$title = '';
	if (!empty($data['seo']['title'])) {
		$title = (string) $data['seo']['title'];
	} elseif (!empty($data['title'])) {
		$title = (string) $data['title'];
	}

	$desc = '';
	if (!empty($data['seo']['description'])) {
		$desc = (string) $data['seo']['description'];
	}

	$img = '';
	if (!empty($data['image'])) {
		$img = (string) $data['image'];
	} elseif (!empty($data['images'][0]['src'])) {
		$img = (string) $data['images'][0]['src'];
	} elseif (!empty($data['images'][0]['url'])) {
		$img = (string) $data['images'][0]['url'];
	}

	$pricing = betterseo_c7_resolve_variant_pricing(isset($data['variants'][0]) ? $data['variants'][0] : null);

	$sku = '';
	if (!empty($data['variants'][0]['sku'])) {
		$sku = (string) $data['variants'][0]['sku'];
	}

	$result = array(
		'title'         => $title,
		'description'   => $desc,
		'image'         => $img,
		'price'         => $pricing['price'],
		'regular_price' => $pricing['regular_price'],
		'sku'           => $sku,
		'availability'  => betterseo_c7_variant_availability(isset($data['variants'][0]) ? $data['variants'][0] : null),
	);
	set_transient($cache_key, $result, 10 * MINUTE_IN_SECONDS);
	return $result;
}

function betterseo_resolve_c7_product_seo_for_schema($post) {
	if (!($post instanceof WP_Post)) {
		return null;
	}

	if (!function_exists('betterseo_get_c7_product_seo_data_for_post')) {
		return null;
	}

	$seo = betterseo_get_c7_product_seo_data_for_post($post);
	if (is_array($seo) && !empty($seo['title'])) {
		return $seo;
	}

	$admin = betterseo_get_c7_admin_product_data_for_post($post);
	if (is_array($admin) && !empty($admin['title'])) {
		return $admin;
	}

	return null;
}

/**
 * ------------------------------------------------------------------
 * COMMERCE7 PRODUCT SYNC FUNCTIONS
 * ------------------------------------------------------------------
 * Fetch all products from Commerce7 and create/update WordPress posts
 */
function betterseo_sync_c7_products() {
	// Validate prerequisites
	if (betterseo_get_mode() !== 'cpt') return;
	$platform = get_option('betterseo_platform', 'commerce7');
	if ($platform === 'ecellar') return;
	if (!post_type_exists('c7_product')) return;
	$tenant_id = get_option('betterseo_tenant_id', '');
	if (empty($tenant_id)) return;

	// Check for batch metadata (lightweight - only offset/counts)
	$batch_meta = get_option('betterseo_batch_meta');
	$is_continuation = (is_array($batch_meta) && isset($batch_meta['offset']));
	
	// Lock check only for new sync
	if (!$is_continuation) {
		$lock = get_option('betterseo_sync_lock');
		if ($lock && (time() - $lock) < 900) return;
		update_option('betterseo_sync_lock', time(), false);
	}

	set_time_limit(120);
	ini_set('memory_limit', '256M');
	
	// Fetch products (every batch re-fetches to avoid storing large arrays)
	$products = betterseo_fetch_c7_products($tenant_id);
	if (empty($products)) {
		delete_option('betterseo_batch_meta');
		delete_option('betterseo_sync_lock');
		return;
	}

	$available = array_values(array_filter($products, function($p) {
		return isset($p['webStatus']) && $p['webStatus'] === 'Available';
	}));
	
	$total = count($available);
	
	// Initialize or continue
	if (!$is_continuation) {
		$batch_meta = array('offset' => 0, 'total' => $total, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'start' => time());
		betterseo_log('BetterSEO: Sync started - ' . $total . ' products');
	}
	
	$batch_size = 50;
	$end = min($batch_meta['offset'] + $batch_size, $total);
	
	for ($i = $batch_meta['offset']; $i < $end; $i++) {
		try {
			$result = betterseo_create_or_update_product_post($available[$i]);
			if ($result === 'created') $batch_meta['created']++;
			elseif ($result === 'updated') $batch_meta['updated']++;
			elseif ($result === false) $batch_meta['skipped']++;
		} catch (Exception $e) {
			$batch_meta['errors']++;
		}
	}
	
	$batch_meta['offset'] = $end;
	
	if ($batch_meta['offset'] < $total) {
		update_option('betterseo_batch_meta', $batch_meta, false);
		betterseo_log('BetterSEO: Batch complete - ' . $batch_meta['offset'] . '/' . $total);
		wp_schedule_single_event(time() + 2, 'betterseo_run_product_sync');
		if (function_exists('spawn_cron')) spawn_cron();
	} else {
		betterseo_log('BetterSEO: Sync complete - Created: ' . $batch_meta['created'] . ', Updated: ' . $batch_meta['updated']);
		delete_option('betterseo_batch_meta');
		delete_option('betterseo_sync_lock');
		flush_rewrite_rules();
	}
}

function betterseo_fetch_c7_products($tenant_id) {
	// Log API fetch attempt to monitor sync frequency
	betterseo_log('BetterSEO: FETCHING products from Commerce7 API - Tenant: ' . $tenant_id . ' - Time: ' . date('Y-m-d H:i:s'));

	$base_url  = betterseo_c7_build_url('list');
	$all_items = array();
	$page      = 1;

	// Paginate through all product pages until an empty result set is returned.
	while (true) {
		$url = $base_url . '?page=' . $page;
		$retries = 0;
		$result = null;

		while (true) {
			$result = betterseo_c7_api_request($url, 30, betterseo_c7_get_app_key() !== null);
			if (is_wp_error($result)) {
				betterseo_log('BetterSEO: Commerce7 API error on page ' . $page . ' - ' . $result->get_error_message());
				break 2;
			}
			if ($result['code'] === 429 && $retries < 3) {
				sleep((int) pow(2, $retries + 1));
				$retries++;
				continue;
			}
			if ($result['code'] !== 200) {
				betterseo_log('BetterSEO: Commerce7 API error on page ' . $page . ' (HTTP ' . $result['code'] . ')');
				break 2;
			}
			break;
		}

		$data = json_decode($result['body'], true);
		if (!isset($data['products']) || !is_array($data['products'])) {
			betterseo_log('BetterSEO: Invalid Commerce7 API response format on page ' . $page);
			break;
		}

		$page_items = $data['products'];
		if (empty($page_items)) {
			break;
		}

		$all_items = array_merge($all_items, $page_items);
		$page++;
	}

	return $all_items;
}

function betterseo_validate_and_sync_for_tenant($tenant_id) {
	// Only validate and sync in CPT mode for Commerce7
	if (betterseo_get_mode() !== 'cpt') {
		return;
	}

	$platform = get_option('betterseo_platform', 'commerce7');
	if ($platform !== 'commerce7') {
		return;
	}

	$products = betterseo_fetch_c7_products($tenant_id);
	if (empty($products)) {
		wp_die(__('BetterSEO by Gorilion cannot validate Commerce7 products for the configured tenant. No products were returned from the API.', 'gorilion-seo-switcher'));
	}

	$slug = '';
	foreach ($products as $product) {
		if (!empty($product['slug'])) {
			$slug = $product['slug'];
			break;
		}
	}

	if (empty($slug)) {
		wp_die(__('BetterSEO by Gorilion cannot validate Commerce7 products because no product with a slug was found.', 'gorilion-seo-switcher'));
	}

	$url = home_url('/product/' . $slug . '/');
	$response = wp_remote_get($url, array('timeout' => 5));
	if (is_wp_error($response)) {
		wp_die(__('BetterSEO by Gorilion could not verify the /product route for Commerce7 products due to an HTTP error when requesting the product URL.', 'gorilion-seo-switcher'));
	}

	// If validation passes, perform a full sync using the current tenant
	betterseo_schedule_product_sync(1, true);
}

/**
 * Create or update a WordPress post for a Commerce7 product
 */
function betterseo_create_or_update_product_post($product) {
	if (empty($product['slug'])) {
		betterseo_log('BetterSEO: Product missing slug, skipping');
		return false;
	}

	$slug = $product['slug'];
	$title = isset($product['title']) ? $product['title'] : (isset($product['name']) ? $product['name'] : $slug);
	$c7_product_id = isset($product['id']) ? $product['id'] : '';

	$existing_posts = get_posts(array(
		'post_type' => 'c7_product',
		'name' => $slug,
		'posts_per_page' => 1,
		'post_status' => 'any'
	));

	$post_content = '<div id="c7-content"></div>';

	$post_data = array(
		'post_title' => $title,
		'post_name' => $slug,
		'post_content' => $post_content,
		'post_status' => 'publish',
		'post_type' => 'c7_product',
		'post_author' => 1
	);

	$available_to = isset($product['security']['availableTo']) ? $product['security']['availableTo'] : 'Public';

	if (!empty($existing_posts)) {
		$post_data['ID'] = $existing_posts[0]->ID;
		wp_update_post($post_data);

		$post_id = $existing_posts[0]->ID;
		update_post_meta($post_id, '_c7_product_id', $c7_product_id);
		update_post_meta($post_id, '_c7_slug', $slug);
		update_post_meta($post_id, '_c7_security_available_to', sanitize_text_field($available_to));

		betterseo_log("BetterSEO: Updated product post - Slug: $slug, ID: $post_id");
		return 'updated';
	} else {
		$post_id = wp_insert_post($post_data);

		if (is_wp_error($post_id)) {
			betterseo_log('BetterSEO: Error creating post for slug: ' . $slug . ' - ' . $post_id->get_error_message());
			return false;
		}

		update_post_meta($post_id, '_c7_product_id', $c7_product_id);
		update_post_meta($post_id, '_c7_slug', $slug);
		update_post_meta($post_id, '_c7_security_available_to', sanitize_text_field($available_to));

		update_post_meta($post_id, '_elementor_edit_mode', 'builder');

		betterseo_log("BetterSEO: Created product post - Slug: $slug, ID: $post_id");
		return 'created';
	}
}

/**
 * ------------------------------------------------------------------
 * 404 HANDLER - TRIGGER FULL PRODUCT SYNC
 * ------------------------------------------------------------------
 */
add_action('template_redirect', 'betterseo_handle_product_404');

function betterseo_handle_product_404() {
	// Only use the 404 sync handler in CPT mode
	if (betterseo_get_mode() !== 'cpt') {
		return;
	}

	$platform = get_option('betterseo_platform', 'commerce7');
	if ($platform !== 'commerce7' || !is_404()) {
		return;
	}

	$request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
	$request_uri = strtok($request_uri, '?');
	$request_uri = trim($request_uri, '/');

	if (!preg_match('#^product/([^/]+)$#', $request_uri, $matches)) {
		return;
	}

	$slug = $matches[1];

	betterseo_log("BetterSEO: 404 detected for product slug: $slug - Triggering full product sync");

	$last_sync = get_transient('betterseo_last_404_sync');
	if ($last_sync) {
		betterseo_log("BetterSEO: Sync already triggered recently, skipping");
		return;
	}

	// Set transient to prevent multiple syncs within 5 minutes
	set_transient('betterseo_last_404_sync', time(), 5 * MINUTE_IN_SECONDS);

	betterseo_schedule_product_sync(1, true);
	// Sync is now async via cron; do not attempt redirect within this request.
}

/**
 * ------------------------------------------------------------------
 * FRONTEND LAYOUT HELPERS FOR C7 PRODUCT PAGES
 * ------------------------------------------------------------------
 *
 * 1) Constrain the Commerce7 container width so it does not overflow
 *    on single c7_product pages.
 * 2) Hide the default theme .entry-title for c7_product singles to
 *    avoid duplicate titles when the layout/template already prints
 *    the product title.
 */
add_action('wp_head', 'betterseo_c7_product_layout_css', 30);
function betterseo_c7_product_layout_css()
{
	if (!is_singular('c7_product')) {
		return;
	}

	echo '<style id="betterseo-c7-product-layout">'
		. '#c7-content{max-width:1200px;margin:0 auto;padding:0 20px;box-sizing:border-box;}'
		. '.single-c7_product .entry-title{display:none;}'
		. '</style>';
}

/**
 * Display the settings page form.
 */
function gorilion_seo_switcher_options_page()
{
    // Handle mode migration actions (rollback / switch to new CPT mode).
    if (!empty($_POST['betterseo_migrate_mode'])) {
        check_admin_referer('betterseo_migrate_mode_action');
        $action = sanitize_text_field(wp_unslash($_POST['betterseo_migrate_mode']));
        if ($action === 'to_page') {
            betterseo_migrate_to_page_mode();
        } elseif ($action === 'to_cpt') {
            betterseo_migrate_to_cpt_mode();
        }
    }

    $current_mode = betterseo_get_mode();
    ?>
    <div class="wrap">
        <h1>BetterSEO Configuration</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('gorilion_seo_switcher_settings_group');
            do_settings_sections('gorilion_seo_switcher_settings_group');

            // Current settings
            $choice              = get_option('gorilion_seo_switcher_choice', 'rankmath');
            $tenant_id           = get_option('betterseo_tenant_id', '');
            $betterseo_platform  = get_option('betterseo_platform', 'commerce7');
            $ecellar_api_key     = get_option('betterseo_ecellar_api_key', '');
            $betterseo_user      = get_option('betterseo_user', '');

            // Build Commerce7 Admin URL only when platform is commerce7 and tenant is present
            $commerce7_admin_url = '';
            if ($betterseo_platform === 'commerce7' && !empty($tenant_id)) {
                // Sanitize tenant for subdomain usage
                $tenant_clean = strtolower(preg_replace('/[^a-z0-9\-]/i', '', $tenant_id));
                $commerce7_admin_url = sprintf('https://%s.admin.platform.commerce7.com/login', $tenant_clean);
            }
            ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Which SEO plugin do you use?</th>
                    <td>
                        <label>
                            <input type="radio" name="gorilion_seo_switcher_choice" value="rankmath" <?php checked($choice, 'rankmath'); ?>>
                            Rank Math
                        </label>
                        <br/>
                        <label>
                            <input type="radio" name="gorilion_seo_switcher_choice" value="yoast" <?php checked($choice, 'yoast'); ?>>
                            Yoast SEO
                        </label>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">Platform</th>
                    <td>
                        <label><input type="radio" name="betterseo_platform" value="commerce7" <?php checked($betterseo_platform, 'commerce7'); ?>> Commerce7</label><br/>
                        <label><input type="radio" name="betterseo_platform" value="ecellar" <?php checked($betterseo_platform, 'ecellar'); ?>> eCellar</label>
                    </td>
                </tr>
                <tr valign="top" class="field-commerce7">
                    <th scope="row">Tenant ID for Warehouse</th>
                    <td>
                        <input type="text" name="betterseo_tenant_id" value="<?php echo esc_attr($tenant_id); ?>" />
                    </td>
                </tr>
                <tr valign="top" class="field-commerce7">
                    <th scope="row">Commerce7 App Key</th>
                    <td>
                        <input type="hidden" name="betterseo_c7_app_key_encrypted" value="" />
                        <input type="password" name="betterseo_c7_app_key" value="" autocomplete="off" placeholder="<?php echo get_option('betterseo_c7_app_key_encrypted') ? esc_attr__('••••••••••• (saved)', 'gorilion-seo-switcher') : esc_attr__('Paste your Commerce7 App Secret Key', 'gorilion-seo-switcher'); ?>" />
                        <?php if (betterseo_c7_get_app_key()) : ?>
                            <p style="color:green;">&#10003; <?php esc_html_e('Admin API active', 'gorilion-seo-switcher'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr valign="top" class="field-ecellar">
                    <th scope="row">eCellar API Key</th>
                    <td><input type="text" name="betterseo_ecellar_api_key" value="<?php echo esc_attr($ecellar_api_key); ?>" /></td>
                </tr>
                <tr valign="top" class="field-ecellar">
                    <th scope="row">eCellar Shop Path</th>
                    <td>
                        <input type="text" name="betterseo_ecellar_shop_path" value="<?php echo esc_attr(get_option('betterseo_ecellar_shop_path', '')); ?>" />
                        <p class="description">Slug of the products page (e.g. <code>product-detail</code> or <code>shop</code>). Used as the URL prefix for products and to reuse the Elementor template of that page.</p>
                    </td>
                </tr>
                <tr valign="top" class="field-ecellar">
                    <th scope="row">eCellar Category Path</th>
                    <td>
                        <input type="text" name="betterseo_ecellar_category_path" value="<?php echo esc_attr(get_option('betterseo_ecellar_category_path', '')); ?>" />
                        <p class="description">Slug of the page that lists eCellar categories (e.g. <code>category</code> for <code>/category/products/red-wines/</code>). Leave empty if categories live under the Shop Path.</p>
                    </td>
                </tr>
                <?php if ( $current_mode !== 'cpt' || $betterseo_platform !== 'commerce7' ) : ?>
                <tr valign="top">
                    <th scope="row">BetterSEO Username</th>
                    <td><input type="text" name="betterseo_user" value="<?php echo esc_attr($betterseo_user); ?>" /></td>
                </tr>
                <?php endif; ?>
            </table>

            <?php submit_button(); ?>
        </form>
        <div class="betterseo-links">
            <p>
                <a href="https://www.gorilion.com/better-seo/" target="_blank" rel="noopener">BetterSEO by Gorilion</a>
                <?php if (!empty($commerce7_admin_url)) : ?>
                    &nbsp;-&nbsp;
                    <a href="<?php echo esc_url($commerce7_admin_url); ?>" target="_blank" rel="noopener">
                        Commerce7 Admin
                    </a>
                <?php endif; ?>
            </p>
        </div>

        <details style="margin:16px 0;border:1px solid #c3c4c7;border-radius:4px;padding:12px 16px;background:#f6f7f7;">
            <summary style="cursor:pointer;font-weight:600;font-size:14px;color:#1d2327;"><i style="font-style:italic;color:#2271b1;font-weight:700;">i</i> Instructions &amp; Common Issues</summary>
            <ul style="margin:12px 0 0 16px;font-size:13px;line-height:1.8;">
                <li><strong>Rank Math sitemap returning 404:</strong> Go to Rank Math &rarr; Sitemap Settings, change Links per Sitemap (e.g. 200 &rarr; 201) and save. Then go to Settings &rarr; Permalinks and click Save Changes. <a href="https://rankmath.com/kb/sitemap-404-error/" target="_blank" rel="noopener">Learn more</a>.</li>
                <li><strong>Commerce7 plugin routes</strong> (only if the Commerce7 plugin is installed): Go to Commerce7 Settings &rarr; Override Frontend Routes, set to Yes and save. Then change the product route to &ldquo;products&rdquo; and save.</li>
                <li><strong>Products not showing:</strong> Create a file named <code>single-c7_product.php</code> in your theme folder with this content:<br><pre style="background:#fff;border:1px solid #ddd;padding:8px;margin:6px 0;font-size:11px;line-height:1.6;">&lt;?php
get_header();
if ( have_posts() ) {
  while ( have_posts() ) {
    the_post();
    the_content();
  }
}
get_footer();</pre></li>
                <li><strong>Elementor (CPT mode, if using Elementor):</strong> Go to Theme Builder &rarr; Single Post and create a template matching your old product page or create a custom one.</li>
                <li><strong>Changes not reflected:</strong> Go to Settings &rarr; Permalinks and click Save Changes, then clear your caching plugin cache.</li>
            </ul>
        </details>

        <?php if ($betterseo_platform === 'commerce7') : ?>
        <h2>Mode &amp; Rollback</h2>
        <p>Current mode: <strong><?php echo esc_html($current_mode === 'cpt' ? 'New CPT mode' : 'Legacy PAGE mode'); ?></strong></p>
        <form method="post">
            <?php wp_nonce_field('betterseo_migrate_mode_action'); ?>
            <?php if ($current_mode === 'cpt') : ?>
                <p>
                    <input type="hidden" name="betterseo_migrate_mode" value="to_page" />
                    <?php submit_button('Rollback to legacy PAGE mode', 'secondary', 'submit', false); ?>
                </p>
            <?php else : ?>
                <p>
                    <input type="hidden" name="betterseo_migrate_mode" value="to_cpt" />
                    <?php submit_button('Switch to new CPT mode', 'secondary', 'submit', false); ?>
                </p>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </div>

    <script>
    jQuery(document).ready(function($){
        // Toggle visibility of platform-specific rows
        function togglePlatformFields() {
            var platform = $('input[name="betterseo_platform"]:checked').val();
            if (platform === 'commerce7') {
                $('.field-commerce7').show();
                $('.field-ecellar').hide();
            } else if (platform === 'ecellar') {
                $('.field-ecellar').show();
                $('.field-commerce7').hide();
            }
        }
        togglePlatformFields();
        $('input[name="betterseo_platform"]').on('change', togglePlatformFields);
    });
    </script>
    <?php
}

/**
 * ADMIN: Display an admin notice if REQUEST_URI or REDIRECT_URL is missing.
 */
function betterseo_missing_request_notice()
{
	echo '<div class="notice notice-error">
            <p>Your server needs to have REQUEST_URI or REDIRECT_URL for BetterSEO to function correctly.</p>
          </div>';
}

/**
 * ------------------------------------------------------------------
 * 3) CODE INJECTION BASED ON SELECTED SEO PLUGIN
 * ------------------------------------------------------------------
 */
add_action('plugins_loaded', 'gorilion_seo_switcher_inject_functions');

function gorilion_seo_switcher_inject_functions()
{
	$choice = get_option('gorilion_seo_switcher_choice', 'rankmath');
	$platform = get_option('betterseo_platform', 'commerce7');

	if ($choice === 'rankmath') {
		// --------------------------------------------------
		// RANK MATH CODE BLOCK
		// --------------------------------------------------

		add_action('wp_head', 'rankmath_disable_features', 1);

		function rankmath_disable_features()
		{
			global $post;
			// Safety check: $post might be null on some pages.
			if (!is_object($post)) {
				return;
			}

			// CPT products (Commerce7 or eCellar) are NOT disabled here: they integrate with
			// Rank Math's native head/@graph via filters (see
			// betterseo_setup_rankmath_product_overrides), so Rank Math keeps
			// emitting the sitewide graph (WebSite, WebPage, Organization,
			// BreadcrumbList) and we only add the Product node on top.
			$ecellar_shop_path = get_option('betterseo_ecellar_shop_path', '');
			$betterseo_platform = get_option('betterseo_platform', 'commerce7');
				$is_cpt_product =
					($post->post_type === 'c7_product'      && $betterseo_platform === 'commerce7')
					|| ($post->post_type === 'ecellar_product' && $betterseo_platform === 'ecellar');
			if (
				(
					$post->post_type === 'c7_product' ||
					$post->post_type === 'ecellar_product' ||
					$post->post_name === 'product' ||
					$post->post_name === 'collection' ||
					( ! empty($ecellar_shop_path) && $post->post_name === $ecellar_shop_path )
				) && ! $is_cpt_product
			) {
				remove_all_actions('rank_math/head');
			}
		}

		// Per-collection title / description / self canonical for Commerce7
		// collection pages. Rank Math's head output is removed on the `collection`
		// page (see rankmath_disable_features), so the title goes through the
		// document-title filters and the meta tags are printed here. Only for a
		// real slug: the bare /collection/ page is left untouched.
		add_action('wp', 'betterseo_setup_rankmath_collection_meta');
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

		// Commerce7 CPT products: integrate the product into Rank Math's native
		// head and sitewide @graph instead of replacing the whole head. Mirrors
		// betterseo_setup_yoast_product_overrides. Only this path (CPT + commerce7)
		// is integrated; legacy PAGE mode ('product') keeps the old behavior.
		add_action('wp', 'betterseo_setup_rankmath_product_overrides');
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
					);
					$strikethrough = betterseo_offer_strikethrough_spec(isset($seo['regular_price']) ? $seo['regular_price'] : '');
					if ($strikethrough !== null) {
						$offer['priceSpecification'] = $strikethrough;
					}
					$product['offers'] = $offer;
				}
				if ( isset( $product['offers'] ) ) {
					$product['offers']['seller'] = array( '@id' => home_url( '/' ) . '#organization' );
				}
				$data['betterseo_product'] = $product;
				$data = betterseo_rankmath_add_knowledge_graph( $data );
				return $data;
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

		// Custom sitemap provider: only needed in legacy PAGE mode or non-Commerce7 platforms.
		// In CPT + Commerce7 mode, RankMath indexes c7_product posts natively.
		if ( betterseo_get_mode() !== 'cpt' || get_option('betterseo_platform', 'commerce7') !== 'commerce7' ) {

			// Load the Custom provider class only if Rank Math's interface exists.
			add_action('init', function () {
				if (interface_exists('\RankMath\Sitemap\Providers\Provider')) {
					$provider_file = plugin_dir_path(__FILE__) . 'inc/rankmath-custom-sitemap.php';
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

		function gorilion_opengraph_rankmath()
		{
			global $post;
			if (!is_object($post)) {
				return;
			}

			$mode = betterseo_get_mode();
	
			if ($post->post_name === 'product' || $post->post_name === 'shop' || $post->post_type === 'c7_product') {
				add_filter('wpseo_canonical', '__return_false');
			}

			// Get the request URL to determine slug. The query string is dropped so
			// ?utm_source / ?fbclid / ?gclid links don't end up inside the slug
			// (which made the Commerce7 lookup fail and printed empty meta).
			$request_url = filter_var($_SERVER['REQUEST_URI'], FILTER_SANITIZE_URL);
			$request_url = trim((string) strtok($request_url, '?'), '/');
			$parts = explode('/', $request_url);
			$result = end($parts);

			if (!$result || $result === '' || $result === 'product' || $post->post_name == "product-detail" || $post->post_name == "shop") {
				$redirect_url = isset($_SERVER['REDIRECT_URL']) ? $_SERVER['REDIRECT_URL'] : '';
				$redirect_url = trim($redirect_url, '/');
				$parts2 = explode('/', $redirect_url);
				$result = end($parts2);
			}
			if (!$result || $result === '' || $result === 'product' || $post->post_name == "product-detail" || $post->post_name == "shop") {
				if (is_admin()) {
					add_action('admin_notices', 'betterseo_missing_request_notice');
				}
			}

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
				$tenant_id = get_option('betterseo_tenant_id', 'default-tenant-id');
				$url = 'https://api.commerce7.com/v1/product/slug/' . $result . '/for-web';
				$headers = array('tenant: ' . $tenant_id);

				$curl = curl_init($url);
				curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
				curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

				$responseData = curl_exec($curl);
				if ($responseData === false || empty($responseData)) {
					$error = curl_error($curl);
					echo 'Error from curl: ' . esc_html($error);
				} else {
					curl_close($curl);
					$response = json_decode($responseData);
				}

				// Avoid warnings if data doesn't exist.
				$pricing = betterseo_c7_resolve_variant_pricing(isset($response->variants[0]) ? $response->variants[0] : null);
				$price = $pricing['price'];
				$description = isset($response->seo->description) ? $response->seo->description : '';
				$wine = isset($response->wine) ? $response->wine : array();
				$title = isset($response->seo->title) ? $response->seo->title : '';
				$sku = isset($response->variants[0]->sku) ? $response->variants[0]->sku : '';
				$img = isset($response->image) ? $response->image : '';

				$keywords = implode(',', array($title, $sku, implode(',', (array) $wine)));
				// Self canonical without the query string, with the trailing slash
				// the permalink settings require (the URL WordPress serves directly).
				$full_url = betterseo_product_url(strtok($request_url, '?'), true);
				$site_title = get_bloginfo('name');
				$currency   = betterseo_c7_get_currency();

				echo '<!-- BetterSEO meta :: VERSION ' . BETTERSEO_VERSION . ' :: RANKMATH -->';
				echo '<title>' . $title . "</title>\n";
				echo '<meta name="description" content="' . $description . "\"/>\n";
				echo '<meta name="keywords" content="' . $keywords . "\">\n";
				echo '<link rel="canonical" href="' . esc_url($full_url) . "\"/>\n";
				if ($post->post_type === 'c7_product') {
					$available_to = get_post_meta($post->ID, '_c7_security_available_to', true);
					if ($available_to && $available_to !== 'Public') {
						echo '<meta name="robots" content="noindex,follow"/>' . "\n";
					}
				}
				$og = betterseo_get_c7_og_data_for_post($post, array(
					'title'       => $title,
					'description' => $description,
					'image'       => $img,
				));
				if (is_array($og)) {
					if (!empty($og['title'])) {
						$title = $og['title'];
					}
					if (!empty($og['description'])) {
						$description = $og['description'];
					}
					if (!empty($og['image'])) {
						$img = $og['image'];
					}
				}
				echo "<meta property=\"og:type\" content=\"product\" />\n";
				echo '<meta property="og:title" content="' . $title . "\"/>\n";
				echo '<meta property="og:description" content="' . $description . "\"/>\n";
				echo '<meta property="og:image" content="' . esc_url($img) . "\"/>\n";
				echo '<meta property="og:url" content="' . esc_url($full_url) . "\"/>\n";
				echo '<meta property="og:site_name" content="' . esc_attr($site_title) . "\" />\n";
				echo "<meta name=\"twitter:card\" content=\"summary_large_image\" />\n";

				// Meta catalog requires a unique item id: SKU, falling back to the Commerce7 product id.
				$item_id = $sku !== '' ? (string) $sku : (isset($response->id) ? (string) $response->id : '');
				if ($item_id !== '') {
					echo '<meta property="product:retailer_item_id" content="' . esc_attr($item_id) . "\" />\n";
				}

				// Meta catalog (OpenGraph): price = full price, sale_price = discounted price.
				if ($price !== '') {
					$og_full_price = $pricing['regular_price'] !== '' ? $pricing['regular_price'] : $price;
					echo '<meta property="product:price:amount" content="' . esc_attr(number_format((float) $og_full_price, 2, '.', '')) . "\" />\n";
					echo '<meta property="product:price:currency" content="' . esc_attr($currency) . "\" />\n";
					if ($pricing['regular_price'] !== '') {
						echo '<meta property="product:sale_price:amount" content="' . esc_attr(number_format((float) $price, 2, '.', '')) . "\" />\n";
						echo '<meta property="product:sale_price:currency" content="' . esc_attr($currency) . "\" />\n";
					}
				}

				// Google merchant listing: price = what the customer pays, strikethrough = regular price.
				$offer = [
					'@type'         => 'Offer',
					'url'           => $full_url,
					'priceCurrency' => $currency,
					'price'         => $price,
					'availability'  => betterseo_c7_variant_availability(isset($response->variants[0]) ? $response->variants[0] : null),
				];
				$strikethrough = betterseo_offer_strikethrough_spec($pricing['regular_price']);
				if ($strikethrough !== null) {
					$offer['priceSpecification'] = $strikethrough;
				}

				echo '<script type="application/ld+json">' . wp_json_encode( [
								'@context'    => 'http://schema.org',
								'@type'       => 'Product',
								'productID'   => $item_id,
								'sku'         => (string) $sku,
								'name'        => $title,
								'image'       => esc_url( $img ),
								'description' => $description,
								'brand'       => [
									'@type' => 'Brand',
									'name'  => $site_title,
									'logo'  => esc_url( wp_get_attachment_image_src( get_theme_mod( 'custom_logo' ), 'full' )[0] ),
								],
								'offers'      => $offer,
							], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>';
			}
		}
	} else {
		// --------------------------------------------------
		// YOAST SEO CODE BLOCK
		// --------------------------------------------------
		add_action('wp', 'betterseo_setup_yoast_product_overrides');

		add_action('wp', 'betterseo_setup_yoast_collection_schema');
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
			add_action('wpseo_add_opengraph_images', 'betterseo_yoast_product_add_og_image');
			add_filter('wpseo_robots', 'betterseo_yoast_product_robots', 99);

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

	}
};




/**
 * Ensure Elementor Theme Builder considers c7_product for header/footer locations.
 * This mirrors the user-provided snippet and lives inside the plugin so no
 * theme-level changes are required.
 */
add_action('elementor/theme/register_locations', function ($locations_manager) {
	// This ensures Elementor knows to look for locations on this CPT.
	// Returning true here does not change Elementor's behavior, but having
	// the hook attached guarantees the CPT is evaluated during location
	// registration for setups that rely on this pattern.
	if (is_singular('c7_product')) {
		return true;
	}
});

