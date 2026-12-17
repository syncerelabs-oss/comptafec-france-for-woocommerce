<?php
/**
 * Official French Annuaire des Entreprises API client (recherche-entreprises.api.gouv.fr).
 *
 * Performs opt-in SIREN/SIRET lookups to autofill B2B company details and
 * calculate the corresponding French intra-EU VAT number.
 *
 * @package ComptaFEC_France_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Client for https://recherche-entreprises.api.gouv.fr/search (DINUM / Etalab).
 */
class ComptaFEC_Api_Gouv {

	/**
	 * Public French government enterprise search endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = 'https://recherche-entreprises.api.gouv.fr/search';

	/**
	 * Transient cache lifetime in seconds (24 hours).
	 *
	 * @var int
	 */
	const CACHE_TTL = 86400;

	/**
	 * Normalize a SIREN or SIRET input to digits only.
	 *
	 * @param string $raw Raw input string.
	 * @return string Digits-only string.
	 */
	public static function normalize_digits( $raw ) {
		return preg_replace( '/\D+/', '', (string) $raw );
	}

	/**
	 * Validate SIREN (9 digits) or SIRET (14 digits) checksum locally.
	 *
	 * Supports standard Luhn algorithm plus the official INSEE La Poste
	 * exception (SIREN 356000000, SIRET sum of digits divisible by 5).
	 *
	 * @param string $digits Normalized digits string.
	 * @return bool True if valid checksum.
	 */
	public static function is_valid_siren_or_siret( $digits ) {
		$digits = self::normalize_digits( $digits );
		$len    = strlen( $digits );

		if ( 9 !== $len && 14 !== $len ) {
			return false;
		}

		// Official La Poste exception for 14-digit SIRET.
		if ( 14 === $len && '356000000' === substr( $digits, 0, 9 ) && '00048' !== substr( $digits, 9, 5 ) ) {
			$sum = 0;
			for ( $i = 0; $i < 14; $i++ ) {
				$sum += (int) $digits[ $i ];
			}
			return ( 0 === $sum % 5 );
		}

		$sum = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$digit = (int) $digits[ $len - 1 - $i ];
			if ( 1 === $i % 2 ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum += $digit;
		}

		return ( 0 === $sum % 10 );
	}

	/**
	 * Compute the French intra-community VAT number from a 9-digit SIREN.
	 *
	 * Formula: FR + key + SIREN where key = (12 + 3 * (SIREN mod 97)) mod 97.
	 *
	 * @param string $siren 9-digit SIREN (or 14-digit SIRET).
	 * @return string French VAT number (e.g. FR40303265045) or empty string.
	 */
	public static function compute_fr_vat( $siren ) {
		$digits = self::normalize_digits( $siren );
		if ( strlen( $digits ) < 9 ) {
			return '';
		}
		$siren9 = substr( $digits, 0, 9 );
		if ( ! ctype_digit( $siren9 ) ) {
			return '';
		}

		// Compute modulo 97 digit-by-digit for 32-bit PHP safety.
		$mod = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$mod = ( $mod * 10 + (int) $siren9[ $i ] ) % 97;
		}
		$key = ( 12 + 3 * $mod ) % 97;

		return sprintf( 'FR%02d%s', $key, $siren9 );
	}

	/**
	 * Look up a French company by 9-digit SIREN or 14-digit SIRET.
	 *
	 * Only the digits of the SIREN/SIRET are sent to recherche-entreprises.api.gouv.fr.
	 *
	 * @param string $raw_query Raw SIREN or SIRET input.
	 * @return array|WP_Error Normalized company data array or WP_Error.
	 */
	public static function lookup( $raw_query ) {
		$digits = self::normalize_digits( $raw_query );
		$len    = strlen( $digits );

		if ( 9 !== $len && 14 !== $len ) {
			return new WP_Error(
				'comptafec_invalid_length',
				__( 'Please enter a valid 9-digit SIREN or 14-digit SIRET number.', 'comptafec-france-for-woocommerce' )
			);
		}

		if ( ! self::is_valid_siren_or_siret( $digits ) ) {
			return new WP_Error(
				'comptafec_invalid_checksum',
				__( 'The SIREN/SIRET checksum is invalid. Please check the digits entered.', 'comptafec-france-for-woocommerce' )
			);
		}

		$cache_key = 'comptafec_gouv_' . $digits;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached['siren'] ) ) {
			return $cached;
		}

		$url = add_query_arg(
			array(
				'q'        => $digits,
				'page'     => 1,
				'per_page' => 1,
			),
			self::ENDPOINT
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 2,
				'headers'     => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'ComptaFEC-France-WooCommerce/1.0.0 (+https://comptafec-france.pages.dev)',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'comptafec_api_unreachable',
				__( 'Unable to reach the French Annuaire des Entreprises service. Please enter details manually.', 'comptafec-france-for-woocommerce' )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $code ) {
			return new WP_Error(
				'comptafec_api_rate_limited',
				__( 'Lookup rate limit reached. Please wait a few seconds and try again.', 'comptafec-france-for-woocommerce' )
			);
		}

		if ( 200 !== $code ) {
			return new WP_Error(
				'comptafec_api_error',
				__( 'The Annuaire des Entreprises API returned an unexpected response.', 'comptafec-france-for-woocommerce' )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || empty( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return new WP_Error(
				'comptafec_company_not_found',
				__( 'No French company was found for this SIREN/SIRET.', 'comptafec-france-for-woocommerce' )
			);
		}

		$parsed = self::parse_api_result( $data['results'][0], $digits );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		set_transient( $cache_key, $parsed, self::CACHE_TTL );

		return $parsed;
	}

	/**
	 * Parse a single Annuaire des Entreprises API result into normalized fields.
	 *
	 * @param array  $entry  Single result object decoded as associative array.
	 * @param string $digits Original normalized 9- or 14-digit query.
	 * @return array|WP_Error Normalized company data or WP_Error.
	 */
	public static function parse_api_result( $entry, $digits ) {
		if ( ! is_array( $entry ) || empty( $entry['siren'] ) ) {
			return new WP_Error(
				'comptafec_invalid_payload',
				__( 'Unexpected data returned by the Annuaire des Entreprises API.', 'comptafec-france-for-woocommerce' )
			);
		}

		$siren = self::normalize_digits( $entry['siren'] );
		$estab = array();

		if ( 14 === strlen( $digits ) && ! empty( $entry['matching_etablissements'] ) && is_array( $entry['matching_etablissements'] ) ) {
			foreach ( $entry['matching_etablissements'] as $candidate ) {
				if ( isset( $candidate['siret'] ) && self::normalize_digits( $candidate['siret'] ) === $digits ) {
					$estab = $candidate;
					break;
				}
			}
		}

		if ( empty( $estab ) && ! empty( $entry['siege'] ) && is_array( $entry['siege'] ) ) {
			$estab = $entry['siege'];
		}

		$siret = ! empty( $estab['siret'] ) ? self::normalize_digits( $estab['siret'] ) : ( 14 === strlen( $digits ) ? $digits : '' );

		// Ensure returned company actually matches queried SIREN.
		if ( substr( $digits, 0, 9 ) !== $siren ) {
			return new WP_Error(
				'comptafec_company_not_found',
				__( 'No exact match found for this SIREN/SIRET.', 'comptafec-france-for-woocommerce' )
			);
		}

		$company_name = '';
		if ( ! empty( $entry['nom_raison_sociale'] ) ) {
			$company_name = sanitize_text_field( (string) $entry['nom_raison_sociale'] );
		} elseif ( ! empty( $entry['nom_complet'] ) ) {
			$company_name = sanitize_text_field( (string) $entry['nom_complet'] );
		}

		$postcode = isset( $estab['code_postal'] ) ? sanitize_text_field( (string) $estab['code_postal'] ) : '';
		$city     = isset( $estab['libelle_commune'] ) ? sanitize_text_field( (string) $estab['libelle_commune'] ) : '';

		$street_parts = array();
		foreach ( array( 'numero_voie', 'indice_repetition', 'type_voie', 'libelle_voie' ) as $part_key ) {
			if ( ! empty( $estab[ $part_key ] ) ) {
				$street_parts[] = trim( (string) $estab[ $part_key ] );
			}
		}
		$address_1 = sanitize_text_field( implode( ' ', $street_parts ) );

		if ( '' === $address_1 && ! empty( $estab['adresse'] ) ) {
			$raw_addr = sanitize_text_field( (string) $estab['adresse'] );
			// Trim trailing postcode + city if repeated inside full address string.
			if ( '' !== $postcode ) {
				$pos = strpos( $raw_addr, $postcode );
				if ( false !== $pos && $pos > 0 ) {
					$raw_addr = trim( substr( $raw_addr, 0, $pos ) );
				}
			}
			$address_1 = $raw_addr;
		}

		$naf    = isset( $entry['activite_principale'] ) ? sanitize_text_field( (string) $entry['activite_principale'] ) : '';
		$status = isset( $entry['etat_administratif'] ) ? sanitize_text_field( (string) $entry['etat_administratif'] ) : '';

		return array(
			'siren'        => $siren,
			'siret'        => $siret,
			'company_name' => $company_name,
			'address_1'    => $address_1,
			'postcode'     => $postcode,
			'city'         => $city,
			'country'      => 'FR',
			'naf'          => $naf,
			'active'       => ( 'A' === strtoupper( $status ) ),
			'vat_number'   => self::compute_fr_vat( $siren ),
		);
	}
}
