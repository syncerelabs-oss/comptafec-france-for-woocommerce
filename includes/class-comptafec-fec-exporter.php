<?php
/**
 * DGFiP 18-column FEC (Fichier des Ecritures Comptables) exporter for WooCommerce orders & refunds.
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComptaFEC_FEC_Exporter {

	/**
	 * Build balanced 18-column FEC rows from normalized order/refund records.
	 * Works with both WC_Order objects (HPOS-ready) and plain associative arrays (unit tests).
	 *
	 * @param array<int, mixed>    $orders   List of WC_Order/WC_Order_Refund or normalized arrays.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array<string, mixed>
	 */
	public static function build_fec_dataset( $orders, $settings ) {
		$rows             = array();
		$sequence         = 1;
		$total_ht_cents   = 0;
		$total_vat_cents  = 0;
		$total_ttc_cents  = 0;
		$vat_breakdown    = array();
		$skipped_zero     = 0;

		$journal_code     = self::clean_field( isset( $settings['journal_code'] ) ? $settings['journal_code'] : 'VE', 10 );
		$journal_lib      = self::clean_field( isset( $settings['journal_lib'] ) ? $settings['journal_lib'] : 'Ventes WooCommerce', 60 );
		$acc_sales        = self::clean_field( isset( $settings['account_sales'] ) ? $settings['account_sales'] : '707000', 20 );
		$acc_sales_lib    = self::clean_field( isset( $settings['account_sales_lib'] ) ? $settings['account_sales_lib'] : 'Ventes de marchandises', 60 );
		$acc_ship         = self::clean_field( isset( $settings['account_shipping'] ) ? $settings['account_shipping'] : '708500', 20 );
		$acc_ship_lib     = self::clean_field( isset( $settings['account_shipping_lib'] ) ? $settings['account_shipping_lib'] : 'Ports et frais accessoires factures', 60 );
		$acc_vat          = self::clean_field( isset( $settings['account_vat'] ) ? $settings['account_vat'] : '445710', 20 );
		$acc_vat_lib      = self::clean_field( isset( $settings['account_vat_lib'] ) ? $settings['account_vat_lib'] : 'TVA collectee', 60 );
		$acc_cust         = self::clean_field( isset( $settings['account_customer'] ) ? $settings['account_customer'] : '411000', 20 );
		$acc_cust_lib     = self::clean_field( isset( $settings['account_customer_lib'] ) ? $settings['account_customer_lib'] : 'Clients WooCommerce', 60 );
		$piece_prefix     = self::clean_field( isset( $settings['piece_prefix'] ) ? $settings['piece_prefix'] : 'WC-', 16 );

		foreach ( $orders as $order ) {
			$rec = is_array( $order ) ? $order : self::normalize_wc_order( $order );
			if ( empty( $rec ) ) {
				continue;
			}

			$is_refund      = ! empty( $rec['is_refund'] );
			$ttc_cents      = abs( (int) $rec['total_ttc_cents'] );
			$shipping_cents = abs( (int) $rec['shipping_ht_cents'] );
			$tax_lines      = isset( $rec['tax_lines'] ) && is_array( $rec['tax_lines'] ) ? $rec['tax_lines'] : array();

			if ( 0 === $ttc_cents ) {
				$skipped_zero++;
				continue;
			}

			$vat_sum_cents = 0;
			foreach ( $tax_lines as $tl ) {
				$vat_sum_cents += abs( (int) $tl['amount_cents'] );
			}

			// Compute net product HT so Debit == Credit is exact to the cent.
			$goods_ht_cents = $ttc_cents - $vat_sum_cents - $shipping_cents;
			if ( $goods_ht_cents < 0 ) {
				// Fallback when shipping/discount rounding exceeds goods net.
				$shipping_cents = max( 0, $shipping_cents + $goods_ht_cents );
				$goods_ht_cents = max( 0, $ttc_cents - $vat_sum_cents - $shipping_cents );
			}

			$date_ymd     = preg_match( '/^[0-9]{8}$/', (string) $rec['date_ymd'] ) ? (string) $rec['date_ymd'] : gmdate( 'Ymd' );
			$ecriture_num = sprintf( '%s%s%06d', $journal_code, substr( $date_ymd, 0, 4 ), $sequence );
			$sequence++;

			$piece_ref    = self::clean_field( ( $is_refund ? 'AV-' : $piece_prefix ) . $rec['number'], 40 );
			$cust_label   = self::clean_field( $rec['customer_label'], 50 );
			$aux_num      = self::clean_field( $rec['customer_aux_num'], 20 );
			$aux_lib      = self::clean_field( $rec['customer_aux_lib'], 50 );
			$currency     = self::clean_field( ! empty( $rec['currency'] ) ? $rec['currency'] : 'EUR', 5 );
			$entry_label  = self::clean_field(
				( $is_refund ? 'Avoir ' : 'Facture ' ) . $piece_ref . ( '' !== $cust_label ? ' - ' . $cust_label : '' ),
				90
			);

			$order_rows = array();

			// 1. Customer receivable line (411xxx): Debit on sale, Credit on refund.
			$order_rows[] = self::make_row(
				$journal_code, $journal_lib, $ecriture_num, $date_ymd,
				$acc_cust, $acc_cust_lib, $aux_num, $aux_lib,
				$piece_ref, $date_ymd, $entry_label,
				$is_refund ? 0 : $ttc_cents,
				$is_refund ? $ttc_cents : 0,
				$date_ymd, $currency
			);

			// 2. Goods HT line (707xxx): Credit on sale, Debit on refund.
			if ( $goods_ht_cents > 0 ) {
				$order_rows[] = self::make_row(
					$journal_code, $journal_lib, $ecriture_num, $date_ymd,
					$acc_sales, $acc_sales_lib, '', '',
					$piece_ref, $date_ymd, $entry_label . ' (HT)',
					$is_refund ? $goods_ht_cents : 0,
					$is_refund ? 0 : $goods_ht_cents,
					$date_ymd, $currency
				);
			}

			// 3. Shipping HT line (708500): Credit on sale, Debit on refund.
			if ( $shipping_cents > 0 ) {
				$order_rows[] = self::make_row(
					$journal_code, $journal_lib, $ecriture_num, $date_ymd,
					$acc_ship, $acc_ship_lib, '', '',
					$piece_ref, $date_ymd, $entry_label . ' (Port HT)',
					$is_refund ? $shipping_cents : 0,
					$is_refund ? 0 : $shipping_cents,
					$date_ymd, $currency
				);
			}

			// 4. VAT lines split per tax rate (445710): Credit on sale, Debit on refund.
			foreach ( $tax_lines as $tl ) {
				$amt = abs( (int) $tl['amount_cents'] );
				if ( 0 === $amt ) {
					continue;
				}
				$rate_key = isset( $tl['rate_label'] ) && '' !== $tl['rate_label'] ? $tl['rate_label'] : 'TVA';
				$vat_acc  = isset( $tl['account'] ) && '' !== $tl['account'] ? self::clean_field( $tl['account'], 20 ) : $acc_vat;
				$vat_lib  = self::clean_field( $acc_vat_lib . ' ' . $rate_key, 60 );

				$order_rows[] = self::make_row(
					$journal_code, $journal_lib, $ecriture_num, $date_ymd,
					$vat_acc, $vat_lib, '', '',
					$piece_ref, $date_ymd, $entry_label . ' (' . self::clean_field( $rate_key, 24 ) . ')',
					$is_refund ? $amt : 0,
					$is_refund ? 0 : $amt,
					$date_ymd, $currency
				);

				if ( ! isset( $vat_breakdown[ $rate_key ] ) ) {
					$vat_breakdown[ $rate_key ] = 0;
				}
				$vat_breakdown[ $rate_key ] += $is_refund ? -$amt : $amt;
			}

			/**
			 * Filter FEC rows generated for a single WooCommerce order/refund (used by Pro presets & clearing journals).
			 */
			if ( function_exists( 'apply_filters' ) ) {
				$order_rows = apply_filters( 'comptafec_order_fec_rows', $order_rows, $rec, $settings, $ecriture_num );
			}

			foreach ( $order_rows as $r ) {
				$rows[] = $r;
			}

			$sign             = $is_refund ? -1 : 1;
			$total_ht_cents  += $sign * ( $goods_ht_cents + $shipping_cents );
			$total_vat_cents += $sign * $vat_sum_cents;
			$total_ttc_cents += $sign * $ttc_cents;
		}

		$validation = ComptaFEC_Validator::validate_fec_rows( $rows );

		return array(
			'headers'         => ComptaFEC_Validator::get_fec_headers(),
			'rows'            => $rows,
			'validation'      => $validation,
			'summary'         => array(
				'total_ht_cents'  => $total_ht_cents,
				'total_vat_cents' => $total_vat_cents,
				'total_ttc_cents' => $total_ttc_cents,
				'vat_breakdown'   => $vat_breakdown,
				'skipped_zero'    => $skipped_zero,
			),
		);
	}

	/**
	 * Serialize FEC dataset to UTF-8 text (tab or pipe separated, CRLF/LF clean).
	 *
	 * @param array<string, mixed> $dataset   Output from build_fec_dataset().
	 * @param string               $separator 'tab' or 'pipe'.
	 * @return string
	 */
	public static function render_fec_text( $dataset, $separator = 'tab' ) {
		$sep   = ( 'pipe' === $separator ) ? '|' : "\t";
		$lines = array( implode( $sep, $dataset['headers'] ) );

		foreach ( $dataset['rows'] as $row ) {
			$sanitized = array();
			foreach ( $row as $cell ) {
				$sanitized[] = str_replace( array( "\t", '|', "\r", "\n" ), ' ', (string) $cell );
			}
			$lines[] = implode( $sep, $sanitized );
		}

		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Build the DGFiP-compliant filename: {SIREN}FEC{YYYYMMDD}.txt
	 *
	 * @param string $siren    Company 9-digit SIREN.
	 * @param string $end_date End date (YYYY-MM-DD or YYYYMMDD).
	 * @return string
	 */
	public static function build_filename( $siren, $end_date ) {
		$clean_siren = ComptaFEC_Validator::normalize_digits( $siren );
		if ( 9 !== strlen( $clean_siren ) ) {
			$clean_siren = '000000000';
		}
		$clean_date = ComptaFEC_Validator::normalize_digits( $end_date );
		if ( 8 !== strlen( $clean_date ) ) {
			$clean_date = gmdate( 'Ymd' );
		}
		return $clean_siren . 'FEC' . $clean_date . '.txt';
	}

	/**
	 * Convert a WC_Order or WC_Order_Refund into a normalized array.
	 *
	 * @param object $order WooCommerce order or refund object.
	 * @return array<string, mixed>
	 */
	public static function normalize_wc_order( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return array();
		}

		$is_refund = method_exists( $order, 'get_type' ) && 'shop_order_refund' === $order->get_type();
		$parent    = $is_refund && method_exists( $order, 'get_parent_id' ) && function_exists( 'wc_get_order' )
			? wc_get_order( $order->get_parent_id() )
			: null;

		$source  = $parent ? $parent : $order;
		$created = $order->get_date_created();
		$ymd     = $created ? $created->date_i18n( 'Ymd' ) : gmdate( 'Ymd' );

		$company   = method_exists( $source, 'get_billing_company' ) ? trim( (string) $source->get_billing_company() ) : '';
		$full_name = method_exists( $source, 'get_formatted_billing_full_name' ) ? trim( (string) $source->get_formatted_billing_full_name() ) : '';
		$siren     = method_exists( $source, 'get_meta' ) ? (string) $source->get_meta( '_billing_siren', true ) : '';
		$siret     = method_exists( $source, 'get_meta' ) ? (string) $source->get_meta( '_billing_siret', true ) : '';
		if ( '' === $siren && 14 === strlen( ComptaFEC_Validator::normalize_digits( $siret ) ) ) {
			$siren = substr( ComptaFEC_Validator::normalize_digits( $siret ), 0, 9 );
		}

		$tax_lines = array();
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items( 'tax' ) as $tax_item ) {
				$tax_total = (float) $tax_item->get_tax_total() + (float) $tax_item->get_shipping_tax_total();
				$cents     = (int) round( abs( $tax_total ) * 100 );
				if ( 0 === $cents ) {
					continue;
				}
				$rate_pct   = method_exists( $tax_item, 'get_rate_percent' ) ? (float) $tax_item->get_rate_percent() : 0.0;
				$rate_label = $rate_pct > 0 ? sprintf( 'TVA %s%%', rtrim( rtrim( number_format( $rate_pct, 2, ',', '' ), '0' ), ',' ) ) : (string) $tax_item->get_label();
				$tax_lines[] = array(
					'rate_percent' => $rate_pct,
					'rate_label'   => $rate_label,
					'amount_cents' => $cents,
					'account'      => '',
				);
			}
		}

		$cust_id = method_exists( $source, 'get_customer_id' ) ? (int) $source->get_customer_id() : 0;
		$aux_num = '' !== $siren ? 'C' . $siren : ( $cust_id > 0 ? 'C' . $cust_id : 'WC' . $source->get_id() );
		$aux_lib = '' !== $company ? $company : ( '' !== $full_name ? $full_name : 'Client WooCommerce' );

		return array(
			'id'                => (int) $order->get_id(),
			'number'            => method_exists( $order, 'get_order_number' ) ? (string) $order->get_order_number() : (string) $order->get_id(),
			'is_refund'         => $is_refund,
			'date_ymd'          => $ymd,
			'currency'          => method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : 'EUR',
			'payment_method'    => method_exists( $source, 'get_payment_method' ) ? (string) $source->get_payment_method() : '',
			'total_ttc_cents'   => (int) round( abs( (float) $order->get_total() ) * 100 ),
			'shipping_ht_cents' => (int) round( abs( (float) $order->get_shipping_total() ) * 100 ),
			'tax_lines'         => $tax_lines,
			'customer_label'    => $aux_lib,
			'customer_aux_num'  => $aux_num,
			'customer_aux_lib'  => $aux_lib,
			'siren'             => $siren,
			'siret'             => $siret,
			'tva_intra'         => method_exists( $source, 'get_meta' ) ? (string) $source->get_meta( '_billing_tva_intra', true ) : '',
		);
	}

	/**
	 * Format integer cents to French decimal comma format ('123,45').
	 *
	 * @param int $cents Non-negative integer cents.
	 * @return string
	 */
	public static function format_cents( $cents ) {
		return number_format( abs( (int) $cents ) / 100, 2, ',', '' );
	}

	/**
	 * Build a single 18-column FEC row.
	 */
	private static function make_row(
		$jcode, $jlib, $enum, $edate,
		$cnum, $clib, $aux_num, $aux_lib,
		$pref, $pdate, $elib,
		$debit_cents, $credit_cents, $vdate, $currency
	) {
		$is_eur = ( 'EUR' === strtoupper( $currency ) );
		return array(
			$jcode,
			$jlib,
			$enum,
			$edate,
			$cnum,
			$clib,
			$aux_num,
			$aux_lib,
			$pref,
			$pdate,
			$elib,
			self::format_cents( $debit_cents ),
			self::format_cents( $credit_cents ),
			'',
			'',
			$vdate,
			$is_eur ? '' : self::format_cents( max( $debit_cents, $credit_cents ) ),
			$is_eur ? '' : strtoupper( $currency ),
		);
	}

	/**
	 * Clean control characters and trim length for FEC cells.
	 *
	 * @param string $value  Raw value.
	 * @param int    $max_len Maximum character length.
	 * @return string
	 */
	public static function clean_field( $value, $max_len = 80 ) {
		$clean = trim( preg_replace( '/[\t|\r\n]+/', ' ', (string) $value ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $clean, 0, $max_len, 'UTF-8' );
		}
		return substr( $clean, 0, $max_len );
	}
}
