<?php
/**
 * French statutory identifiers (SIREN, SIRET, TVA intracommunautaire) and DGFiP FEC validator.
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComptaFEC_Validator {

	/**
	 * Official 18 DGFiP FEC column headers (Article A.47 A-1 du Livre des procedures fiscales).
	 *
	 * @return array<int, string>
	 */
	public static function get_fec_headers() {
		return array(
			'JournalCode',
			'JournalLib',
			'EcritureNum',
			'EcritureDate',
			'CompteNum',
			'CompteLib',
			'CompAuxNum',
			'CompAuxLib',
			'PieceRef',
			'PieceDate',
			'EcritureLib',
			'Debit',
			'Credit',
			'EcritureLet',
			'DateLet',
			'ValidDate',
			'Montantdevise',
			'Idevise',
		);
	}

	/**
	 * Strip spaces, hyphens and dots from a SIREN/SIRET input.
	 *
	 * @param string $value Raw value.
	 * @return string Digits only.
	 */
	public static function normalize_digits( $value ) {
		return preg_replace( '/\D+/', '', (string) $value );
	}

	/**
	 * Normalize an EU/FR VAT number (uppercase alphanumeric).
	 *
	 * @param string $vat Raw VAT string.
	 * @return string
	 */
	public static function normalize_vat( $vat ) {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $vat ) );
	}

	/**
	 * Validate a 9-digit French SIREN using the INSEE Luhn checksum.
	 *
	 * @param string $siren Raw or normalized SIREN.
	 * @return bool
	 */
	public static function is_valid_siren( $siren ) {
		$clean = self::normalize_digits( $siren );
		if ( 9 !== strlen( $clean ) || '000000000' === $clean ) {
			return false;
		}
		return self::luhn_check( $clean );
	}

	/**
	 * Validate a 14-digit French SIRET using the INSEE Luhn algorithm
	 * plus the official La Poste exception (SIREN 356000000 -> digit sum mod 5 === 0).
	 *
	 * @param string $siret Raw or normalized SIRET.
	 * @return bool
	 */
	public static function is_valid_siret( $siret ) {
		$clean = self::normalize_digits( $siret );
		if ( 14 !== strlen( $clean ) || '0000000' . '0000000' === $clean ) {
			return false;
		}
		$siren = substr( $clean, 0, 9 );
		if ( ! self::is_valid_siren( $siren ) ) {
			return false;
		}
		// Official INSEE rule for La Poste establishments (SIREN 356000000):
		// historic siege/establishments satisfy Luhn; extended NICs satisfy digit sum mod 5 === 0.
		if ( '356000000' === $siren ) {
			if ( self::luhn_check( $clean ) ) {
				return true;
			}
			$sum = 0;
			for ( $i = 0; $i < 14; $i++ ) {
				$sum += (int) $clean[ $i ];
			}
			return ( 0 === $sum % 5 );
		}
		return self::luhn_check( $clean );
	}

	/**
	 * Compute the official French intra-community VAT number from a valid SIREN.
	 * Formula: key = (12 + 3 * (SIREN % 97)) % 97.
	 *
	 * @param string $siren Valid 9-digit SIREN (or 14-digit SIRET).
	 * @return string Empty string if invalid.
	 */
	public static function compute_french_vat( $siren ) {
		$clean = self::normalize_digits( $siren );
		if ( 14 === strlen( $clean ) ) {
			$clean = substr( $clean, 0, 9 );
		}
		if ( ! self::is_valid_siren( $clean ) ) {
			return '';
		}
		$key = ( 12 + 3 * ( (int) $clean % 97 ) ) % 97;
		return sprintf( 'FR%02d%s', $key, $clean );
	}

	/**
	 * Validate syntax (and French mathematical checksum when prefix is FR) of an EU VAT number.
	 *
	 * @param string $vat Raw VAT string.
	 * @return bool
	 */
	public static function is_valid_eu_vat_format( $vat ) {
		$clean = self::normalize_vat( $vat );
		if ( strlen( $clean ) < 4 || strlen( $clean ) > 16 ) {
			return false;
		}

		if ( 0 === strpos( $clean, 'FR' ) ) {
			if ( ! preg_match( '/^FR[0-9A-HJ-NP-Z]{2}[0-9]{9}$/', $clean ) ) {
				return false;
			}
			$key   = substr( $clean, 2, 2 );
			$siren = substr( $clean, 4, 9 );
			if ( ! self::is_valid_siren( $siren ) ) {
				return false;
			}
			if ( ctype_digit( $key ) ) {
				$expected = self::compute_french_vat( $siren );
				return ( $clean === $expected );
			}
			// Alphanumeric legacy French VAT keys are valid if SIREN is valid.
			return true;
		}

		$patterns = array(
			'AT' => '/^ATU[0-9]{8}$/',
			'BE' => '/^BE[01][0-9]{9}$/',
			'BG' => '/^BG[0-9]{9,10}$/',
			'CY' => '/^CY[0-9]{8}[A-Z]$/',
			'CZ' => '/^CZ[0-9]{8,10}$/',
			'DE' => '/^DE[0-9]{9}$/',
			'DK' => '/^DK[0-9]{8}$/',
			'EE' => '/^EE[0-9]{9}$/',
			'EL' => '/^EL[0-9]{9}$/',
			'ES' => '/^ES[A-Z0-9][0-9]{7}[A-Z0-9]$/',
			'FI' => '/^FI[0-9]{8}$/',
			'HR' => '/^HR[0-9]{11}$/',
			'HU' => '/^HU[0-9]{8}$/',
			'IE' => '/^IE([0-9]{7}[A-Z]{1,2}|[0-9][A-Z+*][0-9]{5}[A-Z])$/',
			'IT' => '/^IT[0-9]{11}$/',
			'LT' => '/^LT([0-9]{9}|[0-9]{12})$/',
			'LU' => '/^LU[0-9]{8}$/',
			'LV' => '/^LV[0-9]{11}$/',
			'MT' => '/^MT[0-9]{8}$/',
			'NL' => '/^NL[0-9]{9}B[0-9]{2}$/',
			'PL' => '/^PL[0-9]{10}$/',
			'PT' => '/^PT[0-9]{9}$/',
			'RO' => '/^RO[0-9]{2,10}$/',
			'SE' => '/^SE[0-9]{12}$/',
			'SI' => '/^SI[0-9]{8}$/',
			'SK' => '/^SK[0-9]{10}$/',
		);

		$prefix = substr( $clean, 0, 2 );
		if ( ! isset( $patterns[ $prefix ] ) ) {
			return false;
		}
		return (bool) preg_match( $patterns[ $prefix ], $clean );
	}

	/**
	 * Validate an array of FEC rows for DGFiP compliance: 18 columns, YYYYMMDD dates,
	 * exact cent-level Debit == Credit balance per EcritureNum, and mandatory fields.
	 *
	 * @param array<int, array<int, string>> $rows FEC data rows (excluding header).
	 * @return array<string, mixed>
	 */
	public static function validate_fec_rows( $rows ) {
		$errors         = array();
		$entry_balances = array();
		$total_debit    = 0;
		$total_credit   = 0;

		foreach ( $rows as $idx => $row ) {
			$line_no = $idx + 2;
			if ( ! is_array( $row ) || 18 !== count( $row ) ) {
				$errors[] = sprintf( 'Ligne %d : 18 colonnes requises.', $line_no );
				continue;
			}
			foreach ( array( 0, 1, 2, 3, 4, 5, 8, 9, 10 ) as $req_idx ) {
				if ( '' === trim( (string) $row[ $req_idx ] ) ) {
					$errors[] = sprintf( 'Ligne %d : colonne obligatoire #%d vide.', $line_no, $req_idx + 1 );
				}
			}
			foreach ( array( 3, 9, 15 ) as $date_idx ) {
				$d = (string) $row[ $date_idx ];
				if ( '' !== $d && ! preg_match( '/^[0-9]{8}$/', $d ) ) {
					$errors[] = sprintf( 'Ligne %d : date invalide (%s), format AAAAMMJJ attendu.', $line_no, $d );
				}
			}

			$debit_cents  = self::parse_french_amount_cents( $row[11] );
			$credit_cents = self::parse_french_amount_cents( $row[12] );
			if ( $debit_cents < 0 || $credit_cents < 0 ) {
				$errors[] = sprintf( 'Ligne %d : montant négatif interdit dans Debit/Credit.', $line_no );
			}
			if ( $debit_cents > 0 && $credit_cents > 0 ) {
				$errors[] = sprintf( 'Ligne %d : Debit et Credit renseignés simultanément.', $line_no );
			}

			$ecriture_num = (string) $row[2];
			if ( ! isset( $entry_balances[ $ecriture_num ] ) ) {
				$entry_balances[ $ecriture_num ] = array( 'debit' => 0, 'credit' => 0 );
			}
			$entry_balances[ $ecriture_num ]['debit']  += $debit_cents;
			$entry_balances[ $ecriture_num ]['credit'] += $credit_cents;
			$total_debit                             += $debit_cents;
			$total_credit                            += $credit_cents;
		}

		foreach ( $entry_balances as $ecriture_num => $bal ) {
			if ( $bal['debit'] !== $bal['credit'] ) {
				$diff     = ( $bal['debit'] - $bal['credit'] ) / 100;
				$errors[] = sprintf(
					'Écriture %s déséquilibrée (écart %.2f EUR).',
					$ecriture_num,
					$diff
				);
			}
		}

		return array(
			'valid'             => empty( $errors ),
			'errors'            => $errors,
			'row_count'         => count( $rows ),
			'entry_count'       => count( $entry_balances ),
			'total_debit_cents' => $total_debit,
			'total_credit_cents'=> $total_credit,
			'balance_diff_cents'=> $total_debit - $total_credit,
		);
	}

	/**
	 * Parse a French-formatted decimal amount ('123,45') into integer cents.
	 *
	 * @param string $amount Amount string.
	 * @return int
	 */
	public static function parse_french_amount_cents( $amount ) {
		$normalized = str_replace( array( ' ', ',' ), array( '', '.' ), trim( (string) $amount ) );
		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return 0;
		}
		return (int) round( (float) $normalized * 100 );
	}

	/**
	 * Standard right-to-left Luhn check.
	 *
	 * @param string $digits Numeric string.
	 * @return bool
	 */
	private static function luhn_check( $digits ) {
		$sum    = 0;
		$len    = strlen( $digits );
		$double = false;
		for ( $i = $len - 1; $i >= 0; $i-- ) {
			$n = (int) $digits[ $i ];
			if ( $double ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum   += $n;
			$double = ! $double;
		}
		return ( 0 === $sum % 10 );
	}
}
