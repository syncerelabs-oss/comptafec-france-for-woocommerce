<?php
/**
 * Uninstall handler for ComptaFEC & SIRET France for WooCommerce.
 *
 * Removes plugin configuration options and cached API lookup transients.
 * Preserves historical WooCommerce order metadata (_billing_siret, _billing_siren,
 * _billing_vat_number) for French statutory accounting retention.
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'comptafec_settings' );

global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) ) {
	$like_transient = $wpdb->esc_like( '_transient_comptafec_gouv_' ) . '%';
	$like_timeout   = $wpdb->esc_like( '_transient_timeout_comptafec_gouv_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like_transient,
			$like_timeout
		)
	);
}
