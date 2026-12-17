<?php
/**
 * Plugin Name:       ComptaFEC & SIRET France for WooCommerce
 * Plugin URI:        https://comptafec-france.pages.dev
 * Description:       Export FEC 18 colonnes conforme DGFiP (article A.47 A-1 du LPF) pour WooCommerce (commandes et avoirs, HPOS) et saisie SIRET / TVA intracommunautaire au paiement avec auto-completion Annuaire officiel.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            SyncereLabs LLC
 * Author URI:        https://comptafec-france.pages.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       comptafec-france-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   9.8
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'COMPTAFEC_VERSION', '1.0.0' );
define( 'COMPTAFEC_FILE', __FILE__ );
define( 'COMPTAFEC_DIR', plugin_dir_path( __FILE__ ) );
define( 'COMPTAFEC_URL', plugin_dir_url( __FILE__ ) );
define( 'COMPTAFEC_OPTION_KEY', 'comptafec_settings' );

require_once COMPTAFEC_DIR . 'includes/class-comptafec-validator.php';
require_once COMPTAFEC_DIR . 'includes/class-comptafec-api-gouv.php';
require_once COMPTAFEC_DIR . 'includes/class-comptafec-fec-exporter.php';
require_once COMPTAFEC_DIR . 'includes/class-comptafec-checkout.php';
require_once COMPTAFEC_DIR . 'includes/class-comptafec-admin.php';

/**
 * Default plugin settings for French PCG accounting and checkout SIRET fields.
 *
 * @return array<string, mixed>
 */
function comptafec_get_default_settings() {
	return array(
		'company_siren'          => '',
		'journal_code'           => 'VE',
		'journal_lib'            => 'Ventes WooCommerce',
		'account_customer'       => '411000',
		'account_customer_lib'   => 'Clients WooCommerce',
		'account_sales'          => '707000',
		'account_sales_lib'      => 'Ventes de marchandises',
		'account_shipping'       => '708500',
		'account_shipping_lib'   => 'Ports et frais accessoires factures',
		'account_vat'            => '445710',
		'account_vat_lib'        => 'TVA collectee',
		'piece_prefix'           => 'WC-',
		'fec_separator'          => 'tab',
		'order_statuses'         => array( 'wc-completed', 'wc-processing', 'wc-refunded' ),
		'include_refunds'        => 1,
		'enable_checkout_fields' => 1,
		'enable_siret_autofill'  => 1,
		'require_b2b_siret'      => 0,
	);
}

/**
 * Return saved settings merged with French PCG defaults.
 *
 * @return array<string, mixed>
 */
function comptafec_get_settings() {
	$saved = get_option( COMPTAFEC_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, comptafec_get_default_settings() );
}

/**
 * Declare WooCommerce HPOS and Cart/Checkout Blocks compatibility.
 *
 * @return void
 */
function comptafec_declare_wc_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', COMPTAFEC_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', COMPTAFEC_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'comptafec_declare_wc_compatibility' );

/**
 * Show admin notice if WooCommerce is inactive.
 *
 * @return void
 */
function comptafec_missing_wc_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html__( 'ComptaFEC & SIRET France necessite WooCommerce actif pour fonctionner.', 'comptafec-france-for-woocommerce' );
	echo '</p></div>';
}

/**
 * Boot plugin modules after plugins_loaded (priority 20, before Pro at 25).
 *
 * @return void
 */
function comptafec_boot_plugin() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'comptafec_missing_wc_notice' );
		return;
	}
	ComptaFEC_Checkout::init();
	ComptaFEC_Admin::init();
}
add_action( 'plugins_loaded', 'comptafec_boot_plugin', 20 );
