<?php
/**
 * WordPress admin pages for DGFiP 18-column FEC export and French PCG / SIRET settings.
 *
 * @package ComptaFEC_France
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComptaFEC_Admin {

	/**
	 * Register admin menu, action handlers, and plugin links.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ), 10 );
		add_action( 'admin_post_comptafec_export_fec', array( __CLASS__, 'handle_fec_export' ) );
		add_action( 'admin_post_comptafec_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( COMPTAFEC_FILE ), array( __CLASS__, 'plugin_action_links' ) );
	}

	/**
	 * Add quick links on the Plugins screen.
	 *
	 * @param array<int, string> $links Existing links.
	 * @return array<int, string>
	 */
	public static function plugin_action_links( $links ) {
		$custom = array(
			'<a href="' . esc_url( admin_url( 'admin.php?page=comptafec-france' ) ) . '">' . esc_html__( 'Export FEC', 'comptafec-france-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=comptafec-settings' ) ) . '">' . esc_html__( 'Reglages', 'comptafec-france-for-woocommerce' ) . '</a>',
		);
		return array_merge( $custom, $links );
	}

	/**
	 * Register top-level ComptaFEC menu (parent slug 'comptafec-france' used by Pro companion).
	 *
	 * @return void
	 */
	public static function register_menus() {
		add_menu_page(
			__( 'ComptaFEC France', 'comptafec-france-for-woocommerce' ),
			__( 'ComptaFEC France', 'comptafec-france-for-woocommerce' ),
			'manage_woocommerce',
			'comptafec-france',
			array( __CLASS__, 'render_export_page' ),
			'dashicons-media-spreadsheet',
			56
		);
		add_submenu_page(
			'comptafec-france',
			__( 'Export FEC DGFiP', 'comptafec-france-for-woocommerce' ),
			__( 'Export FEC', 'comptafec-france-for-woocommerce' ),
			'manage_woocommerce',
			'comptafec-france',
			array( __CLASS__, 'render_export_page' )
		);
		add_submenu_page(
			'comptafec-france',
			__( 'Reglages PCG & SIRET', 'comptafec-france-for-woocommerce' ),
			__( 'Reglages PCG & SIRET', 'comptafec-france-for-woocommerce' ),
			'manage_woocommerce',
			'comptafec-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Store a short-lived admin notice for the current user.
	 *
	 * @param string $type    Notice type (success|error|warning).
	 * @param string $message Plain text message.
	 * @return void
	 */
	private static function set_notice( $type, $message ) {
		set_transient(
			'comptafec_notice_' . get_current_user_id(),
			array( 'type' => $type, 'message' => (string) $message ),
			60
		);
	}

	/**
	 * Collect normalized orders and refunds for a date range (HPOS-safe).
	 *
	 * @param string               $start    Start date YYYY-MM-DD.
	 * @param string               $end      End date YYYY-MM-DD.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array<int, array<string, mixed>>
	 */
	public static function collect_records( $start, $end, $settings ) {
		$statuses = isset( $settings['order_statuses'] ) && is_array( $settings['order_statuses'] ) && ! empty( $settings['order_statuses'] )
			? $settings['order_statuses']
			: array( 'wc-completed', 'wc-processing', 'wc-refunded' );

		$orders = wc_get_orders(
			array(
				'limit'        => -1,
				'type'         => 'shop_order',
				'status'       => $statuses,
				'date_created' => $start . '...' . $end,
				'orderby'      => 'date',
				'order'        => 'ASC',
			)
		);

		$records = array();
		foreach ( $orders as $order ) {
			$rec = ComptaFEC_FEC_Exporter::normalize_wc_order( $order );
			if ( ! empty( $rec ) ) {
				$records[] = $rec;
			}
			if ( ! empty( $settings['include_refunds'] ) && method_exists( $order, 'get_refunds' ) ) {
				foreach ( $order->get_refunds() as $refund ) {
					$ref_rec = ComptaFEC_FEC_Exporter::normalize_wc_order( $refund );
					if ( ! empty( $ref_rec ) ) {
						$records[] = $ref_rec;
					}
				}
			}
		}
		return $records;
	}

	/**
	 * Handle FEC preview or direct UTF-8 file download.
	 *
	 * @return void
	 */
	public static function handle_fec_export() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permissions insuffisantes.', 'comptafec-france-for-woocommerce' ) );
		}
		check_admin_referer( 'comptafec_export_fec' );

		$start = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : gmdate( 'Y-m-01' );
		$end   = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : gmdate( 'Y-m-d' );
		$mode  = isset( $_POST['export_mode'] ) ? sanitize_key( wp_unslash( $_POST['export_mode'] ) ) : 'download';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) || $start > $end ) {
			self::set_notice( 'error', __( 'Periode invalide : utilisez le format AAAA-MM-JJ avec date debut <= date fin.', 'comptafec-france-for-woocommerce' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=comptafec-france' ) );
			exit;
		}

		$settings  = comptafec_get_settings();
		$separator = isset( $_POST['fec_separator'] ) ? sanitize_key( wp_unslash( $_POST['fec_separator'] ) ) : $settings['fec_separator'];
		if ( 'pipe' !== $separator ) {
			$separator = 'tab';
		}

		$records = self::collect_records( $start, $end, $settings );
		$dataset = ComptaFEC_FEC_Exporter::build_fec_dataset( $records, $settings );

		if ( 'preview' === $mode ) {
			set_transient(
				'comptafec_preview_' . get_current_user_id(),
				array(
					'start'      => $start,
					'end'        => $end,
					'filename'   => ComptaFEC_FEC_Exporter::build_filename( $settings['company_siren'], $end ),
					'separator'  => $separator,
					'row_count'  => count( $dataset['rows'] ),
					'validation' => $dataset['validation'],
					'summary'    => $dataset['summary'],
					'sample'     => array_slice( $dataset['rows'], 0, 25 ),
				),
				300
			);
			wp_safe_redirect( admin_url( 'admin.php?page=comptafec-france' ) );
			exit;
		}

		$filename = ComptaFEC_FEC_Exporter::build_filename( $settings['company_siren'], $end );
		$content  = ComptaFEC_FEC_Exporter::render_fec_text( $dataset, $separator );

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text DGFiP FEC download.
		exit;
	}

	/**
	 * Sanitize and save PCG accounting and checkout SIRET settings.
	 *
	 * @return void
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permissions insuffisantes.', 'comptafec-france-for-woocommerce' ) );
		}
		check_admin_referer( 'comptafec_save_settings' );

		$defaults = comptafec_get_default_settings();
		$siren    = isset( $_POST['company_siren'] ) ? ComptaFEC_Validator::normalize_digits( sanitize_text_field( wp_unslash( $_POST['company_siren'] ) ) ) : '';
		if ( 14 === strlen( $siren ) ) {
			$siren = substr( $siren, 0, 9 );
		}

		$clean_code = function ( $key, $fallback, $max ) {
			$raw = isset( $_POST[ $key ] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
			return '' !== $raw ? substr( $raw, 0, $max ) : $fallback;
		};
		$clean_label = function ( $key, $fallback ) {
			$raw = isset( $_POST[ $key ] ) ? ComptaFEC_FEC_Exporter::clean_field( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ), 60 ) : '';
			return '' !== $raw ? $raw : $fallback;
		};

		$valid_statuses = function_exists( 'wc_get_order_statuses' ) ? array_keys( wc_get_order_statuses() ) : $defaults['order_statuses'];
		$raw_statuses   = isset( $_POST['order_statuses'] ) && is_array( $_POST['order_statuses'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['order_statuses'] ) ) : array();
		$statuses       = array_values( array_intersect( $raw_statuses, $valid_statuses ) );
		if ( empty( $statuses ) ) {
			$statuses = $defaults['order_statuses'];
		}

		$sep = isset( $_POST['fec_separator'] ) ? sanitize_key( wp_unslash( $_POST['fec_separator'] ) ) : 'tab';
		$new = array(
			'company_siren'          => $siren,
			'journal_code'           => strtoupper( $clean_code( 'journal_code', $defaults['journal_code'], 10 ) ),
			'journal_lib'            => $clean_label( 'journal_lib', $defaults['journal_lib'] ),
			'account_customer'       => $clean_code( 'account_customer', $defaults['account_customer'], 20 ),
			'account_customer_lib'   => $clean_label( 'account_customer_lib', $defaults['account_customer_lib'] ),
			'account_sales'          => $clean_code( 'account_sales', $defaults['account_sales'], 20 ),
			'account_sales_lib'      => $clean_label( 'account_sales_lib', $defaults['account_sales_lib'] ),
			'account_shipping'       => $clean_code( 'account_shipping', $defaults['account_shipping'], 20 ),
			'account_shipping_lib'   => $clean_label( 'account_shipping_lib', $defaults['account_shipping_lib'] ),
			'account_vat'            => $clean_code( 'account_vat', $defaults['account_vat'], 20 ),
			'account_vat_lib'        => $clean_label( 'account_vat_lib', $defaults['account_vat_lib'] ),
			'piece_prefix'           => $clean_code( 'piece_prefix', $defaults['piece_prefix'], 16 ),
			'fec_separator'          => 'pipe' === $sep ? 'pipe' : 'tab',
			'order_statuses'         => $statuses,
			'include_refunds'        => ! empty( $_POST['include_refunds'] ) ? 1 : 0,
			'enable_checkout_fields' => ! empty( $_POST['enable_checkout_fields'] ) ? 1 : 0,
			'enable_siret_autofill'  => ! empty( $_POST['enable_siret_autofill'] ) ? 1 : 0,
			'require_b2b_siret'      => ! empty( $_POST['require_b2b_siret'] ) ? 1 : 0,
		);

		update_option( COMPTAFEC_OPTION_KEY, $new );
		if ( '' !== $siren && ! ComptaFEC_Validator::is_valid_siren( $siren ) ) {
			self::set_notice( 'warning', __( 'Reglages enregistres, mais le SIREN saisi ne passe pas la cle Luhn (9 chiffres attendus).', 'comptafec-france-for-woocommerce' ) );
		} else {
			self::set_notice( 'success', __( 'Reglages ComptaFEC enregistres.', 'comptafec-france-for-woocommerce' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=comptafec-settings' ) );
		exit;
	}

	/**
	 * Render Export FEC admin page.
	 *
	 * @return void
	 */
	public static function render_export_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings = comptafec_get_settings();
		$notice   = get_transient( 'comptafec_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'comptafec_notice_' . get_current_user_id() );
		}
		$preview = get_transient( 'comptafec_preview_' . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'ComptaFEC France : Export FEC DGFiP', 'comptafec-france-for-woocommerce' ); ?></h1>
			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<div class="card" style="max-width:860px;padding:16px 20px;margin-top:16px;">
				<h2><?php echo esc_html__( 'Generer un fichier FEC 18 colonnes (UTF-8)', 'comptafec-france-for-woocommerce' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="comptafec_export_fec" />
					<?php wp_nonce_field( 'comptafec_export_fec' ); ?>
					<table class="form-table"><tbody>
						<tr>
							<th scope="row"><label for="cfec-start"><?php echo esc_html__( 'Periode', 'comptafec-france-for-woocommerce' ); ?></label></th>
							<td>
								<input id="cfec-start" type="date" name="start_date" value="<?php echo esc_attr( gmdate( 'Y-m-01' ) ); ?>" required />
								<span> <?php echo esc_html__( 'au', 'comptafec-france-for-woocommerce' ); ?> </span>
								<input id="cfec-end" type="date" name="end_date" value="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" required />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="cfec-sep"><?php echo esc_html__( 'Separateur FEC', 'comptafec-france-for-woocommerce' ); ?></label></th>
							<td>
								<select id="cfec-sep" name="fec_separator">
									<option value="tab" <?php selected( $settings['fec_separator'], 'tab' ); ?>><?php echo esc_html__( 'Tabulation (standard DGFiP / Pennylane)', 'comptafec-france-for-woocommerce' ); ?></option>
									<option value="pipe" <?php selected( $settings['fec_separator'], 'pipe' ); ?>><?php echo esc_html__( 'Pipe | (Sage / Cegid / EBP)', 'comptafec-france-for-woocommerce' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody></table>
					<p>
						<button type="submit" name="export_mode" value="preview" class="button"><?php echo esc_html__( 'Controler et previsualiser', 'comptafec-france-for-woocommerce' ); ?></button>
						<button type="submit" name="export_mode" value="download" class="button button-primary" style="margin-left:8px;"><?php echo esc_html__( 'Telecharger le fichier FEC (.txt)', 'comptafec-france-for-woocommerce' ); ?></button>
					</p>
				</form>
			</div>
			<?php if ( is_array( $preview ) ) : ?>
				<div class="card" style="max-width:1100px;padding:16px 20px;margin-top:16px;">
					<h2><?php echo esc_html( 'Controle pre-export : ' . $preview['filename'] ); ?></h2>
					<p>
						<strong><?php echo esc_html__( 'Equilibre DGFiP :', 'comptafec-france-for-woocommerce' ); ?></strong>
						<?php echo ! empty( $preview['validation']['valid'] ) ? esc_html__( 'Valide (Debit = Credit)', 'comptafec-france-for-woocommerce' ) : esc_html__( 'Anomalie detectee', 'comptafec-france-for-woocommerce' ); ?>
						| <?php echo esc_html( (int) $preview['row_count'] . ' lignes' ); ?>
						| <?php echo esc_html( 'Total Debit : ' . ComptaFEC_FEC_Exporter::format_cents( $preview['validation']['total_debit_cents'] ) . ' EUR' ); ?>
						| <?php echo esc_html( 'Total Credit : ' . ComptaFEC_FEC_Exporter::format_cents( $preview['validation']['total_credit_cents'] ) . ' EUR' ); ?>
					</p>
					<?php if ( ! empty( $preview['sample'] ) ) : ?>
						<table class="widefat striped"><thead><tr><th>Journal</th><th>EcritureNum</th><th>Date</th><th>CompteNum</th><th>CompAuxNum</th><th>PieceRef</th><th>Libelle</th><th>Debit</th><th>Credit</th></tr></thead><tbody>
						<?php foreach ( $preview['sample'] as $r ) : ?>
							<tr><td><?php echo esc_html( $r[0] ); ?></td><td><?php echo esc_html( $r[2] ); ?></td><td><?php echo esc_html( $r[3] ); ?></td><td><?php echo esc_html( $r[4] ); ?></td><td><?php echo esc_html( $r[6] ); ?></td><td><?php echo esc_html( $r[8] ); ?></td><td><?php echo esc_html( $r[10] ); ?></td><td><?php echo esc_html( $r[11] ); ?></td><td><?php echo esc_html( $r[12] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render PCG and Checkout SIRET settings page.
	 *
	 * @return void
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s      = comptafec_get_settings();
		$notice = get_transient( 'comptafec_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'comptafec_notice_' . get_current_user_id() );
		}
		$all_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array(
			'wc-completed'  => 'Terminee',
			'wc-processing' => 'En cours',
			'wc-refunded'   => 'Remboursee',
		);
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'ComptaFEC France : Reglages PCG et SIRET', 'comptafec-france-for-woocommerce' ); ?></h1>
			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="comptafec_save_settings" />
				<?php wp_nonce_field( 'comptafec_save_settings' ); ?>
				<table class="form-table"><tbody>
					<tr><th scope="row"><label for="cfec-siren"><?php echo esc_html__( 'SIREN entreprise (9 chiffres)', 'comptafec-france-for-woocommerce' ); ?></label></th><td><input id="cfec-siren" type="text" name="company_siren" value="<?php echo esc_attr( $s['company_siren'] ); ?>" maxlength="14" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Journal ventes', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="journal_code" value="<?php echo esc_attr( $s['journal_code'] ); ?>" style="width:80px;" /> <input type="text" name="journal_lib" value="<?php echo esc_attr( $s['journal_lib'] ); ?>" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Compte Clients (411)', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="account_customer" value="<?php echo esc_attr( $s['account_customer'] ); ?>" style="width:110px;" /> <input type="text" name="account_customer_lib" value="<?php echo esc_attr( $s['account_customer_lib'] ); ?>" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Compte Ventes HT (707)', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="account_sales" value="<?php echo esc_attr( $s['account_sales'] ); ?>" style="width:110px;" /> <input type="text" name="account_sales_lib" value="<?php echo esc_attr( $s['account_sales_lib'] ); ?>" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Compte Port HT (7085)', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="account_shipping" value="<?php echo esc_attr( $s['account_shipping'] ); ?>" style="width:110px;" /> <input type="text" name="account_shipping_lib" value="<?php echo esc_attr( $s['account_shipping_lib'] ); ?>" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Compte TVA collectee (4457)', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="account_vat" value="<?php echo esc_attr( $s['account_vat'] ); ?>" style="width:110px;" /> <input type="text" name="account_vat_lib" value="<?php echo esc_attr( $s['account_vat_lib'] ); ?>" class="regular-text" /></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Prefixe piece & separateur', 'comptafec-france-for-woocommerce' ); ?></th><td><input type="text" name="piece_prefix" value="<?php echo esc_attr( $s['piece_prefix'] ); ?>" style="width:110px;" /> <select name="fec_separator"><option value="tab" <?php selected( $s['fec_separator'], 'tab' ); ?>>TAB</option><option value="pipe" <?php selected( $s['fec_separator'], 'pipe' ); ?>>Pipe |</option></select></td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Statuts inclus dans le FEC', 'comptafec-france-for-woocommerce' ); ?></th><td>
						<?php foreach ( $all_statuses as $st_key => $st_label ) : ?>
							<label style="display:inline-block;margin-right:14px;"><input type="checkbox" name="order_statuses[]" value="<?php echo esc_attr( $st_key ); ?>" <?php checked( in_array( $st_key, (array) $s['order_statuses'], true ) ); ?> /> <?php echo esc_html( $st_label ); ?></label>
						<?php endforeach; ?>
						<label style="display:block;margin-top:8px;"><input type="checkbox" name="include_refunds" value="1" <?php checked( ! empty( $s['include_refunds'] ) ); ?> /> <?php echo esc_html__( 'Inclure automatiquement les avoirs et remboursements WooCommerce', 'comptafec-france-for-woocommerce' ); ?></label>
					</td></tr>
					<tr><th scope="row"><?php echo esc_html__( 'Paiement B2B SIRET / TVA', 'comptafec-france-for-woocommerce' ); ?></th><td>
						<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="enable_checkout_fields" value="1" <?php checked( ! empty( $s['enable_checkout_fields'] ) ); ?> /> <?php echo esc_html__( 'Afficher les champs SIRET / SIREN et TVA intracommunautaire (Classic et Checkout Blocks)', 'comptafec-france-for-woocommerce' ); ?></label>
						<label style="display:block;margin-bottom:6px;"><input type="checkbox" name="enable_siret_autofill" value="1" <?php checked( ! empty( $s['enable_siret_autofill'] ) ); ?> /> <?php echo esc_html__( 'Activer le bouton de remplissage via l\'Annuaire officiel des Entreprises (api.gouv.fr)', 'comptafec-france-for-woocommerce' ); ?></label>
						<label style="display:block;"><input type="checkbox" name="require_b2b_siret" value="1" <?php checked( ! empty( $s['require_b2b_siret'] ) ); ?> /> <?php echo esc_html__( 'Rendre le SIRET obligatoire si le champ Entreprise est renseigne', 'comptafec-france-for-woocommerce' ); ?></label>
					</td></tr>
				</tbody></table>
				<?php submit_button( __( 'Enregistrer les reglages', 'comptafec-france-for-woocommerce' ) ); ?>
			</form>
		</div>
		<?php
	}
}
