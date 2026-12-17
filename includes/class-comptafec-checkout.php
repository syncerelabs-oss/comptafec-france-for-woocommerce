<?php
/**
 * French B2B SIRET / SIREN and EU VAT checkout fields (Classic & Blocks), HPOS storage & API gouv AJAX lookup.
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComptaFEC_Checkout {

	/**
	 * Register checkout, Blocks, AJAX, and order admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_ajax_comptafec_lookup_siret', array( __CLASS__, 'handle_ajax_lookup' ) );
		add_action( 'wp_ajax_nopriv_comptafec_lookup_siret', array( __CLASS__, 'handle_ajax_lookup' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'display_admin_order_meta' ), 20, 1 );

		$settings = comptafec_get_settings();
		if ( empty( $settings['enable_checkout_fields'] ) ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'register_classic_fields' ), 20 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_classic_fields' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_order_meta' ), 10, 2 );

		add_action( 'woocommerce_init', array( __CLASS__, 'register_blocks_fields' ) );
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'sync_blocks_field_to_order_meta' ), 10, 4 );
	}

	/**
	 * Enqueue checkout helper JS and CSS on the WooCommerce checkout page.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		$settings = comptafec_get_settings();

		wp_enqueue_style(
			'comptafec-checkout',
			COMPTAFEC_URL . 'assets/css/comptafec-checkout.css',
			array(),
			COMPTAFEC_VERSION
		);
		wp_enqueue_script(
			'comptafec-checkout',
			COMPTAFEC_URL . 'assets/js/comptafec-checkout.js',
			array(),
			COMPTAFEC_VERSION,
			true
		);
		wp_localize_script(
			'comptafec-checkout',
			'comptafecCheckout',
			array(
				'autofillEnabled' => ! empty( $settings['enable_siret_autofill'] ),
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( 'comptafec_lookup_siret' ),
				'i18n'            => array(
					'lookupBtn'    => __( 'Remplir via Annuaire officiel', 'comptafec-france-for-woocommerce' ),
					'invalidSiret' => __( 'Numero SIREN ou SIRET invalide (9 ou 14 chiffres).', 'comptafec-france-for-woocommerce' ),
					'validPrefix'  => __( 'Identifiant valide, TVA calculee : ', 'comptafec-france-for-woocommerce' ),
					'loading'      => __( 'Recherche Annuaire des Entreprises...', 'comptafec-france-for-woocommerce' ),
					'notFound'     => __( 'Entreprise introuvable dans l\'Annuaire officiel.', 'comptafec-france-for-woocommerce' ),
					'networkErr'   => __( 'Service Annuaire temporairement indisponible.', 'comptafec-france-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Add SIRET/SIREN and EU VAT fields to Classic WooCommerce checkout.
	 *
	 * @param array<string, mixed> $fields Existing checkout fields.
	 * @return array<string, mixed>
	 */
	public static function register_classic_fields( $fields ) {
		if ( ! isset( $fields['billing'] ) || ! is_array( $fields['billing'] ) ) {
			return $fields;
		}
		$fields['billing']['billing_comptafec_siret'] = array(
			'type'        => 'text',
			'label'       => __( 'SIRET ou SIREN (professionnels)', 'comptafec-france-for-woocommerce' ),
			'placeholder' => __( '9 ou 14 chiffres (SIREN ou SIRET)', 'comptafec-france-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 35,
			'maxlength'   => 20,
		);
		$fields['billing']['billing_comptafec_tva_intra'] = array(
			'type'        => 'text',
			'label'       => __( 'TVA intracommunautaire (optionnel)', 'comptafec-france-for-woocommerce' ),
			'placeholder' => __( 'Ex. FRXX123456789', 'comptafec-france-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 36,
			'maxlength'   => 20,
		);
		return $fields;
	}

	/**
	 * Validate Classic checkout SIRET/SIREN and EU VAT fields.
	 *
	 * @return void
	 */
	public static function validate_classic_fields() {
		$settings = comptafec_get_settings();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce core verifies checkout nonce before this hook.
		$raw_siret = isset( $_POST['billing_comptafec_siret'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_comptafec_siret'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_vat = isset( $_POST['billing_comptafec_tva_intra'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_comptafec_tva_intra'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$company = isset( $_POST['billing_company'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['billing_company'] ) ) ) : '';

		$digits = ComptaFEC_Validator::normalize_digits( $raw_siret );
		if ( ! empty( $settings['require_b2b_siret'] ) && '' !== $company && '' === $digits ) {
			wc_add_notice( __( 'Veuillez indiquer un numero SIREN ou SIRET valide pour une commande professionnelle.', 'comptafec-france-for-woocommerce' ), 'error' );
		}
		if ( '' !== $digits && ! self::is_valid_siren_or_siret( $digits ) ) {
			wc_add_notice( __( 'Le numero SIREN ou SIRET saisi est invalide (controle Luhn 9 ou 14 chiffres).', 'comptafec-france-for-woocommerce' ), 'error' );
		}
		$vat = ComptaFEC_Validator::normalize_vat( $raw_vat );
		if ( '' !== $vat && ! ComptaFEC_Validator::is_valid_eu_vat_format( $vat ) ) {
			wc_add_notice( __( 'Le format du numero de TVA intracommunautaire est invalide.', 'comptafec-france-for-woocommerce' ), 'error' );
		}
	}

	/**
	 * Save Classic checkout SIRET, SIREN, and VAT into HPOS-compatible order meta.
	 *
	 * @param WC_Order             $order WooCommerce order object.
	 * @param array<string, mixed> $data  Posted checkout data.
	 * @return void
	 */
	public static function save_classic_order_meta( $order, $data ) {
		$raw_siret = isset( $data['billing_comptafec_siret'] ) ? (string) $data['billing_comptafec_siret'] : '';
		$raw_vat   = isset( $data['billing_comptafec_tva_intra'] ) ? (string) $data['billing_comptafec_tva_intra'] : '';
		self::persist_b2b_meta( $order, $raw_siret, $raw_vat );
	}

	/**
	 * Register WooCommerce Checkout Blocks additional fields (WC 8.9+).
	 *
	 * @return void
	 */
	public static function register_blocks_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => 'comptafec/siret',
				'label'             => __( 'SIRET ou SIREN (professionnels)', 'comptafec-france-for-woocommerce' ),
				'optionalLabel'     => __( 'SIRET ou SIREN (optionnel)', 'comptafec-france-for-woocommerce' ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => false,
				'sanitize_callback' => array( 'ComptaFEC_Validator', 'normalize_digits' ),
				'validate_callback' => array( __CLASS__, 'validate_blocks_siret' ),
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => 'comptafec/tva_intra',
				'label'             => __( 'TVA intracommunautaire', 'comptafec-france-for-woocommerce' ),
				'optionalLabel'     => __( 'TVA intracommunautaire (optionnel)', 'comptafec-france-for-woocommerce' ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => false,
				'sanitize_callback' => array( 'ComptaFEC_Validator', 'normalize_vat' ),
				'validate_callback' => array( __CLASS__, 'validate_blocks_vat' ),
			)
		);
	}

	/**
	 * Validate Checkout Blocks SIRET/SIREN field.
	 *
	 * @param string $value Field value.
	 * @return true|WP_Error
	 */
	public static function validate_blocks_siret( $value ) {
		$digits = ComptaFEC_Validator::normalize_digits( $value );
		if ( '' === $digits ) {
			return true;
		}
		if ( ! self::is_valid_siren_or_siret( $digits ) ) {
			return new WP_Error( 'comptafec_invalid_siret', __( 'Numero SIREN ou SIRET invalide (9 ou 14 chiffres).', 'comptafec-france-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Validate Checkout Blocks EU VAT field.
	 *
	 * @param string $value Field value.
	 * @return true|WP_Error
	 */
	public static function validate_blocks_vat( $value ) {
		$vat = ComptaFEC_Validator::normalize_vat( $value );
		if ( '' === $vat ) {
			return true;
		}
		if ( ! ComptaFEC_Validator::is_valid_eu_vat_format( $vat ) ) {
			return new WP_Error( 'comptafec_invalid_vat', __( 'Numero de TVA intracommunautaire invalide.', 'comptafec-france-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Mirror Checkout Blocks additional field values into standard HPOS order meta.
	 *
	 * @param string $key       Field identifier.
	 * @param mixed  $value     Sanitized value.
	 * @param string $group     Field group.
	 * @param object $wc_object Order or customer object.
	 * @return void
	 */
	public static function sync_blocks_field_to_order_meta( $key, $value, $group, $wc_object ) {
		if ( ! is_object( $wc_object ) || ! method_exists( $wc_object, 'update_meta_data' ) ) {
			return;
		}
		if ( 'comptafec/siret' === $key ) {
			$existing_vat = method_exists( $wc_object, 'get_meta' ) ? (string) $wc_object->get_meta( '_billing_tva_intra', true ) : '';
			self::persist_b2b_meta( $wc_object, (string) $value, $existing_vat );
		} elseif ( 'comptafec/tva_intra' === $key ) {
			$vat = ComptaFEC_Validator::normalize_vat( (string) $value );
			if ( '' !== $vat && ComptaFEC_Validator::is_valid_eu_vat_format( $vat ) ) {
				$wc_object->update_meta_data( '_billing_tva_intra', $vat );
			}
		}
	}

	/**
	 * Persist normalized SIRET, SIREN, and VAT onto an order object.
	 *
	 * @param object $order     WC_Order object.
	 * @param string $raw_siret Raw SIRET/SIREN.
	 * @param string $raw_vat   Raw EU VAT.
	 * @return void
	 */
	public static function persist_b2b_meta( $order, $raw_siret, $raw_vat ) {
		$digits = ComptaFEC_Validator::normalize_digits( $raw_siret );
		$siren  = '';
		$siret  = '';
		if ( 14 === strlen( $digits ) && ComptaFEC_Validator::is_valid_siret( $digits ) ) {
			$siret = $digits;
			$siren = substr( $digits, 0, 9 );
		} elseif ( 9 === strlen( $digits ) && ComptaFEC_Validator::is_valid_siren( $digits ) ) {
			$siren = $digits;
		}

		$vat = ComptaFEC_Validator::normalize_vat( $raw_vat );
		if ( '' === $vat && '' !== $siren ) {
			$vat = ComptaFEC_Validator::compute_french_vat( $siren );
		}

		if ( '' !== $siret ) {
			$order->update_meta_data( '_billing_siret', $siret );
		}
		if ( '' !== $siren ) {
			$order->update_meta_data( '_billing_siren', $siren );
		}
		if ( '' !== $vat && ComptaFEC_Validator::is_valid_eu_vat_format( $vat ) ) {
			$order->update_meta_data( '_billing_tva_intra', $vat );
		}
	}

	/**
	 * AJAX handler querying official Annuaire des Entreprises API.
	 *
	 * @return void
	 */
	public static function handle_ajax_lookup() {
		check_ajax_referer( 'comptafec_lookup_siret', 'nonce' );

		$settings = comptafec_get_settings();
		if ( empty( $settings['enable_siret_autofill'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Auto-completion SIRET desactivee.', 'comptafec-france-for-woocommerce' ) ), 403 );
		}

		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'cli';
		$rate_key = 'comptafec_rl_' . md5( $ip );
		$hits     = (int) get_transient( $rate_key );
		if ( $hits >= 30 ) {
			wp_send_json_error( array( 'message' => __( 'Trop de requetes, reessayez dans une minute.', 'comptafec-france-for-woocommerce' ) ), 429 );
		}
		set_transient( $rate_key, $hits + 1, 60 );

		$query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
		$res   = ComptaFEC_Api_Gouv::lookup( $query );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Display SIRET, SIREN, and VAT on the WooCommerce admin order page (HPOS-safe).
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public static function display_admin_order_meta( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		$siret = (string) $order->get_meta( '_billing_siret', true );
		$siren = (string) $order->get_meta( '_billing_siren', true );
		$vat   = (string) $order->get_meta( '_billing_tva_intra', true );
		if ( '' === $siret && '' === $siren && '' === $vat ) {
			return;
		}
		echo '<div class="comptafec-order-b2b" style="margin-top:8px;">';
		if ( '' !== $siret ) {
			echo '<p><strong>' . esc_html__( 'SIRET :', 'comptafec-france-for-woocommerce' ) . '</strong> ' . esc_html( $siret ) . '</p>';
		} elseif ( '' !== $siren ) {
			echo '<p><strong>' . esc_html__( 'SIREN :', 'comptafec-france-for-woocommerce' ) . '</strong> ' . esc_html( $siren ) . '</p>';
		}
		if ( '' !== $vat ) {
			echo '<p><strong>' . esc_html__( 'TVA intracommunautaire :', 'comptafec-france-for-woocommerce' ) . '</strong> ' . esc_html( $vat ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Validate a 9-digit SIREN or 14-digit SIRET string.
	 *
	 * @param string $digits Normalized digit string.
	 * @return bool
	 */
	private static function is_valid_siren_or_siret( $digits ) {
		if ( 9 === strlen( $digits ) ) {
			return ComptaFEC_Validator::is_valid_siren( $digits );
		}
		if ( 14 === strlen( $digits ) ) {
			return ComptaFEC_Validator::is_valid_siret( $digits );
		}
		return false;
	}
}
