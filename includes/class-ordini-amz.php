<?php
/**
 * Sezione "Ordini AMZ": gli ordini Amazon importati, separati dagli ordini del sito,
 * con filtri Diretti (spediti dal venditore) / FBA, periodo e ricerca, e totali.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Ordini_Amz {

	const SLUG = 'ssfa-ordini-amz';
	const PAG  = 50;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'init', array( __CLASS__, 'stato_annullato' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'stati' ) );
		add_action( 'admin_post_ssfa_riordino_csv', array( __CLASS__, 'csv_riordino' ) );
		add_action( 'wp_ajax_ssfa_ordini_righe', array( __CLASS__, 'ajax_righe' ) );
		// Un rimborso totale di un ordine Amazon non lo sposta tra i "Rimborsati" del sito.
		add_filter( 'woocommerce_order_fully_refunded_status', array( __CLASS__, 'rimborsato' ), 10, 2 );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'widget_oggi' ) );
		add_action( 'admin_notices', array( __CLASS__, 'oggi_in_ordini' ) );
		// La scheda "Ordini di oggi" resta sempre visibile (non si nasconde dalle Impostazioni schermata).
		add_filter( 'get_user_option_metaboxhidden_dashboard', fn( $h ) => is_array( $h ) ? array_values( array_diff( $h, array( 'ssfa_oggi' ) ) ) : $h );
		// Pagine del plugin più leggere: niente script di altri plugin (editor, media, palette comandi…).
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'alleggerisci' ), PHP_INT_MAX );
		add_action( 'admin_print_scripts', array( __CLASS__, 'alleggerisci' ), 1 );
		add_action( 'admin_print_footer_scripts', array( __CLASS__, 'alleggerisci' ), 1 );
	}

	/**
	 * Sulle pagine del plugin (Ordini, Costi, Riordino, Etichette, Fatture, Amazon Sync) WordPress e gli altri
	 * plugin caricano oltre 6 MB di script che qui non servono (editor a blocchi, media, palette comandi,
	 * banner): restano solo jQuery, gli script base dell'amministrazione e quelli del plugin.
	 */
	public static function alleggerisci() {
		$p = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore
		if ( ! in_array( $p, array( self::SLUG, 'ssfa-costi', 'ssfa-riordino', 'ssfa-etichette', 'ssfa-fatture', 'seller-sync-for-amazon' ), true ) ) {
			return;
		}
		$ok = array( 'jquery', 'jquery-core', 'jquery-migrate', 'common', 'admin-bar', 'utils', 'svg-painter', 'wp-auth-check', 'heartbeat', 'hoverIntent', 'hoverintent-js', 'delete-cache-button' );
		foreach ( wp_scripts()->queue as $h ) {
			if ( ! in_array( $h, $ok, true ) && 0 !== strpos( $h, 'ssfa' ) ) {
				wp_dequeue_script( $h );
			}
		}
		foreach ( wp_styles()->queue as $h ) {
			if ( preg_match( '/^(wp-components|wp-commands|wp-block-|wp-edit-blocks|wp-format-library|wp-reset-editor|media-views|imgareaselect|thickbox|editor-buttons|wp-mediaelement|mediaelement|wc-|woocommerce|jetpack)/', $h ) ) {
				wp_dequeue_style( $h );
			}
		}
	}

	/** Scheda discreta in Bacheca: ordini di oggi (Amazon e sito). */
	public static function widget_oggi() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'ssfa_oggi', '📦 Ordini di oggi e ieri', array( __CLASS__, 'mostra_oggi' ) );
		global $wp_meta_boxes; // in cima alla colonna
		$n = $wp_meta_boxes['dashboard']['normal']['core'] ?? array();
		if ( isset( $n['ssfa_oggi'] ) ) {
			$wp_meta_boxes['dashboard']['normal']['core'] = array( 'ssfa_oggi' => $n['ssfa_oggi'] ) + $n; // phpcs:ignore
		}
	}

	/** La stessa riga, piccola, in cima all'elenco ordini di WooCommerce. */
	public static function oggi_in_ordini() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $s || ! in_array( $s->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div style="margin:12px 0 4px;padding:6px 12px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;max-width:520px"><span style="color:#646970;font-size:12px">📦 Ordini di oggi e ieri</span>';
		self::mostra_oggi();
		echo '</div>';
	}

	/** Ordini Amazon e sito di un giorno (Y-m-d): array( amz => {n,t}, sit => {n,t} ). */
	private static function conta_giorno( $g ) {
		global $wpdb;
		$sql = "SELECT COALESCE(via.meta_value,'') via, COUNT(*) n, SUM(tot.meta_value) t FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} via ON via.post_id = p.ID AND via.meta_key = '_created_via'
			LEFT JOIN {$wpdb->postmeta} tot ON tot.post_id = p.ID AND tot.meta_key = '_order_total'
			WHERE p.post_type = 'shop_order' AND p.post_date >= %s AND p.post_date <= %s
			AND p.post_status NOT IN ('wc-cancelled','wc-amz-annullato','wc-failed','wc-refunded','wc-pending','trash','auto-draft','wc-checkout-draft')
			GROUP BY via.meta_value = 'amazon'";
		$c = array( 'amz' => array( 'n' => 0, 't' => 0.0 ), 'sit' => array( 'n' => 0, 't' => 0.0 ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( $sql, $g . ' 00:00:00', $g . ' 23:59:59' ) ) as $r ) { // phpcs:ignore
			$k             = 'amazon' === $r->via ? 'amz' : 'sit';
			$c[ $k ]['n'] += (int) $r->n;
			$c[ $k ]['t'] += (float) $r->t;
		}
		return $c;
	}

	/** Riga "oggi" grande e, sotto, la riga "ieri" più piccola. */
	public static function mostra_oggi() {
		$eur  = fn( $v ) => number_format_i18n( $v, 2 ) . ' €';
		$fmt  = '<div style="display:flex;gap:18px;align-items:baseline;flex-wrap:wrap;font-size:%1$s;%2$s"><span style="color:#888;min-width:34px">%3$s</span><a href="%4$s" style="text-decoration:none"><b style="font-size:%5$s">%6$d</b> Amazon <span style="color:#888">%7$s</span></a><a href="%8$s" style="text-decoration:none"><b style="font-size:%5$s">%9$d</b> sito <span style="color:#888">%10$s</span></a>%11$s<span style="color:#888;margin-left:auto">tot. %12$s</span></div>';
		$oggi = current_time( 'Y-m-d' );
		foreach ( array( 'oggi' => $oggi, 'ieri' => gmdate( 'Y-m-d', strtotime( $oggi ) - DAY_IN_SECONDS ) ) as $nome => $g ) {
			$c  = self::conta_giorno( $g );
			$io = 'oggi' === $nome;
			list( $pn, $pt ) = class_exists( 'SSFA_Vendite' ) ? SSFA_Vendite::in_attesa( $g, $g ) : array( 0, 0 );
			printf(
				$fmt, // phpcs:ignore
				$io ? '13px' : '12px',
				$io ? '' : 'margin-top:4px;padding-top:4px;border-top:1px dashed #e0e0e0;opacity:.85',
				esc_html( ucfirst( $nome ) ),
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&dal=' . $g . '&al=' . $g ) ),
				$io ? '20px' : '15px',
				(int) $c['amz']['n'],
				esc_html( $eur( $c['amz']['t'] ) ),
				esc_url( admin_url( 'edit.php?post_type=shop_order' ) ),
				(int) $c['sit']['n'],
				esc_html( $eur( $c['sit']['t'] ) ),
				$pn ? '<span style="color:#996800" title="Ordini Amazon fatti ma non ancora pagati: l\'app Amazon li conta già">⏳ +' . esc_html( $eur( $pt ) ) . ' in attesa (' . (int) $pn . ')</span>' : '',
				esc_html( $eur( $c['amz']['t'] + $c['sit']['t'] ) )
			);
		}
	}

	public static function stato_annullato() {
		register_post_status(
			'wc-amz-annullato',
			array(
				'label'                     => 'Amazon annullato',
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
				/* translators: %s: numero ordini */
				'label_count'               => _n_noop( 'Amazon annullato <span class="count">(%s)</span>', 'Amazon annullati <span class="count">(%s)</span>' ),
			)
		);
	}

	public static function stati( $s ) {
		$s['wc-amz-annullato'] = 'Amazon annullato';
		return $s;
	}

	public static function rimborsato( $stato, $order_id ) {
		$o = wc_get_order( $order_id );
		return $o && 'amazon' === $o->get_created_via() ? 'amazon' : $stato;
	}

	public static function menu() {
		// Pallino col lavoro da fare in Etichette (da creare + da stampare), anche sulla voce principale.
		$n    = class_exists( 'SSFA_Etichette' ) ? SSFA_Etichette::da_fare() : 0;
		$pall = $n ? ' <span class="awaiting-mod count-' . $n . '" style="background:#00a32a;color:#fff"><span class="pending-count">' . $n . '</span></span>' : '';
		add_menu_page( 'Ordini AMZ', 'Ordini AMZ' . $pall, 'manage_woocommerce', self::SLUG, array( __CLASS__, 'pagina' ), 'dashicons-amazon', 56 );
		add_submenu_page( self::SLUG, 'Ordini Amazon', '🛒 Ordini', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'pagina' ) );
		add_submenu_page( self::SLUG, 'Costi', '💶 Costi', 'manage_woocommerce', 'ssfa-costi', array( __CLASS__, 'pagina_costi' ) );
		add_submenu_page( self::SLUG, 'Riordino', '📦 Riordino', 'manage_woocommerce', 'ssfa-riordino', array( __CLASS__, 'pagina_riordino' ) );
		add_submenu_page( self::SLUG, 'Etichette', '🏷️ Etichette' . $pall, 'manage_woocommerce', 'ssfa-etichette', array( 'SSFA_Etichette', 'pagina' ) );
		add_submenu_page( self::SLUG, 'Fatture acquisto', '🧾 Fatture acquisto', 'manage_woocommerce', 'ssfa-fatture', array( 'SSFA_Fatture', 'pagina' ) );
	}

	/* ---------- Dati ---------- */

	/** Id degli ordini Amazon secondo i filtri (dal più recente). */
	private static function ids( $f ) {
		global $wpdb;
		$w    = array( "p.post_type = 'shop_order'", "p.post_status IN ('wc-amazon','wc-amz-annullato','wc-cancelled','wc-refunded')", "via.meta_value = 'amazon'" );
		$join = "JOIN {$wpdb->postmeta} via ON via.post_id = p.ID AND via.meta_key = '_created_via'";
		if ( $f['log'] ) {
			$join .= " LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = p.ID AND lg.meta_key = '_ssfa_logistica'";
			$w[]   = 'fba' === $f['log'] ? "lg.meta_value = 'FBA'" : "( lg.meta_value IS NULL OR lg.meta_value <> 'FBA' )";
		}
		if ( $f['dal'] ) {
			$w[] = $wpdb->prepare( 'p.post_date >= %s', $f['dal'] . ' 00:00:00' );
		}
		if ( $f['al'] ) {
			$w[] = $wpdb->prepare( 'p.post_date <= %s', strlen( $f['al'] ) > 10 ? $f['al'] : $f['al'] . ' 23:59:59' ); // anche data e ora (confronto fino alla stessa ora)
		}
		if ( $f['q'] ) {
			$like  = '%' . $wpdb->esc_like( $f['q'] ) . '%';
			$join .= " LEFT JOIN {$wpdb->postmeta} az ON az.post_id = p.ID AND az.meta_key = '_ssfa_amazon_id'";
			$w[]   = $wpdb->prepare( "( az.meta_value LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->prefix}woocommerce_order_items oi JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = 'SKU Amazon' WHERE oi.order_id = p.ID AND ( im.meta_value LIKE %s OR oi.order_item_name LIKE %s ) ) )", $like, $like, $like );
		}
		return array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p $join WHERE " . implode( ' AND ', $w ) . ' ORDER BY p.post_date DESC' ) ); // phpcs:ignore
	}

	/** Somme dei meta per un insieme di ordini. */
	private static function somme( $ids ) {
		global $wpdb;
		$out = array(
			'_order_total'      => 0.0,
			'_ssfa_incasso'     => 0.0,
			'_ssfa_commissioni' => 0.0,
			'_ssfa_comm_vendita'   => 0.0,
			'_ssfa_comm_logistica' => 0.0,
			'_ssfa_comm_altre'     => 0.0,
			'_ssfa_comm_iva'       => 0.0,
		);
		foreach ( array_chunk( $ids, 1000 ) as $pezzo ) {
			$in = implode( ',', array_map( 'intval', $pezzo ) );
			foreach ( $wpdb->get_results( "SELECT meta_key, SUM(meta_value) s FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('_order_total','_ssfa_incasso','_ssfa_commissioni','_ssfa_comm_vendita','_ssfa_comm_logistica','_ssfa_comm_altre','_ssfa_comm_iva') GROUP BY meta_key" ) as $r ) { // phpcs:ignore
				$out[ $r->meta_key ] += (float) $r->s;
			}
		}
		$u                   = self::utili( $ids );
		$out['utile']        = $u['utile'];
		$out['con_utile']    = $u['con_utile'];
		$out['senza_costo']  = $u['senza_costo'];
		$out['netto_venduto'] = $u['netto_venduto'];
		$out['stimati']       = $u['stimati'];
		return $out;
	}

	/**
	 * Utile senza IVA degli ordini con incasso Amazon:
	 * incasso − IVA dell'ordine − costo merce (costi caricati nei Controlli, anche composizioni) − spedizione/imballo (diretti) o invio FBA.
	 *
	 * @return array utile, con_utile (ordini calcolati), senza_costo (ordini con un costo mancante), per_ordine (id => utile|null), netto_venduto
	 */
	public static function utili( $ids ) {
		global $wpdb;
		$s     = ssfa_settings();
		$out   = array(
			'utile'         => 0.0,
			'con_utile'     => 0,
			'senza_costo'   => 0,
			'netto_venduto' => 0.0,
			'per_ordine'    => array(),
			'stimati'       => 0,
			'stima'         => array(),
			'mancanti'      => array(),
		);
		static $costi = array();
		// Commissioni stimate da Amazon per SKU (dipendono da categoria e prezzo), per gli ordini non ancora pagati.
		$stime = class_exists( 'SSFA_Monitor' ) ? (array) ( SSFA_Monitor::stato()['commissioni'] ?? array() ) : array();
		// Spedizione + imballo propri di alcuni prodotti (es. articoli grandi), al posto del valore medio.
		$sped_sku = (array) get_option( 'ssfa_sped_sku', array() );
		foreach ( array_chunk( $ids, 1000 ) as $pezzo ) {
			$in   = implode( ',', array_map( 'intval', $pezzo ) );
			$meta = array();
			foreach ( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('_ssfa_incasso','_order_tax','_order_total','_ssfa_logistica','_ssfa_comm_iva')" ) as $r ) { // phpcs:ignore
				$meta[ $r->post_id ][ $r->meta_key ] = $r->meta_value;
			}
			// Data dell'ordine: il costo degli articoli è quello valido in quel giorno (storico fatture).
			$date = $wpdb->get_results( "SELECT ID, DATE(post_date) d FROM {$wpdb->posts} WHERE ID IN ($in)", OBJECT_K ); // phpcs:ignore
			$righe = array();
			foreach ( $wpdb->get_results( "SELECT oi.order_id, sku.meta_value sku, q.meta_value q, oi.order_item_name nome FROM {$wpdb->prefix}woocommerce_order_items oi JOIN {$wpdb->prefix}woocommerce_order_itemmeta sku ON sku.order_item_id = oi.order_item_id AND sku.meta_key = 'SKU Amazon' JOIN {$wpdb->prefix}woocommerce_order_itemmeta q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty' WHERE oi.order_id IN ($in) AND oi.order_item_type = 'line_item'" ) as $r ) { // phpcs:ignore
				$righe[ $r->order_id ][] = array( $r->sku, (int) $r->q, (string) $r->nome );
			}
			foreach ( $pezzo as $id ) {
				$m = $meta[ $id ] ?? array();
				$out['netto_venduto'] += (float) ( $m['_order_total'] ?? 0 ) - (float) ( $m['_order_tax'] ?? 0 );
				$stimato = ! isset( $m['_ssfa_incasso'] ) || '' === $m['_ssfa_incasso'];
				$costo   = 0.0;
				$comm    = 0.0;
				$pezzi       = 0;
				$manca       = false;
				$senza_stima = false;
				$giorno = isset( $date[ $id ] ) ? $date[ $id ]->d : '';
				foreach ( $righe[ $id ] ?? array() as $r ) {
					$ck = $r[0] . '|' . $giorno;
					if ( ! array_key_exists( $ck, $costi ) ) {
						$costi[ $ck ] = class_exists( 'SSFA_Monitor' ) ? SSFA_Monitor::costo_di( $r[0], $giorno )[0] : null;
					}
					if ( $stimato ) {
						if ( ! isset( $stime[ $r[0] ] ) ) {
							$senza_stima = true;
						}
						$comm += (float) ( $stime[ $r[0] ] ?? 0 ) * $r[1];
					}
					if ( null === $costi[ $ck ] ) {
						$manca                         = true;
						$out['mancanti'][ $id ][] = $r[0];
					} else {
						$costo += $costi[ $ck ] * $r[1];
					}
					$pezzi += $r[1];
				}
				if ( $manca || ! $pezzi ) {
					++$out['senza_costo'];
					$out['per_ordine'][ $id ] = false;
					continue;
				}
				if ( $senza_stima ) {
					$out['per_ordine'][ $id ] = null; // né pagamento né stima delle commissioni: utile non calcolabile
					continue;
				}
				// Diretti: spedizione + imballo una volta per ordine (la più alta tra quelle dei prodotti, se un prodotto ne ha una sua).
				// FBA: invio al magazzino per ogni pezzo venduto.
				$log = (float) $s['sped_pacco'] + (float) $s['imb_pacco'];
				if ( 'FBA' === ( $m['_ssfa_logistica'] ?? '' ) ) {
					$log = 0.0;
					foreach ( $righe[ $id ] ?? array() as $r ) {
						$log += ssfa_invio_fba( $r[0], $r[2] ) * $r[1];
					}
				} else {
					$propria = array_filter( array_map( fn( $r ) => $sped_sku[ $r[0] ] ?? null, $righe[ $id ] ?? array() ), 'is_numeric' );
					if ( $propria ) {
						$log = (float) max( $propria );
					}
				}
				$incasso = $stimato ? (float) ( $m['_order_total'] ?? 0 ) - $comm : (float) $m['_ssfa_incasso'];
				// L'IVA sulle commissioni Amazon è a credito per chi la detrae: non è un costo.
				$iva_comm = 0.0;
				if ( ! empty( $s['iva_comm_detraibile'] ) ) {
					$iva_comm = $stimato ? $comm - $comm / ( 1 + (float) $s['iva_pct'] / 100 ) : (float) ( $m['_ssfa_comm_iva'] ?? 0 );
				}
				$utile = $incasso + $iva_comm - (float) ( $m['_order_tax'] ?? 0 ) - $costo - $log;
				$out['per_ordine'][ $id ] = $utile;
				if ( $stimato ) {
					$out['stima'][ $id ] = true;
					++$out['stimati'];
				}
				$out['utile']            += $utile;
				++$out['con_utile'];
			}
		}
		return $out;
	}

	/* ---------- Pagina ---------- */

	public static function pagina() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( 'costi' === ( $_GET['vista'] ?? '' ) ) { // phpcs:ignore
			self::pagina_costi( 'prodotti' );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtri di sola lettura.
		$f = array(
			'log' => in_array( $_GET['log'] ?? '', array( 'fba', 'diretto' ), true ) ? $_GET['log'] : '',
			'dal' => preg_match( '/^\d{4}-\d\d-\d\d$/', $_GET['dal'] ?? '' ) ? $_GET['dal'] : '',
			'al'  => preg_match( '/^\d{4}-\d\d-\d\d$/', $_GET['al'] ?? '' ) ? $_GET['al'] : '',
			'q'   => sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ),
		);
		$f['ut']  = in_array( $_GET['ut'] ?? '', array( 'perdita', 'costo', 'stima' ), true ) ? $_GET['ut'] : '';
		$f['st']  = in_array( $_GET['st'] ?? '', array( 'spedire', 'spedito', 'viaggio', 'consegnato', 'problemi', 'rimborsato', 'annullato', 'fba' ), true ) ? $_GET['st'] : '';
		$f['ord'] = in_array( $_GET['ord'] ?? '', array( 'data', 'ordine', 'prodotti', 'totale', 'comm', 'incasso', 'utile', 'log', 'dest', 'stato' ), true ) ? $_GET['ord'] : '';
		$f['dir'] = 'asc' === ( $_GET['dir'] ?? '' ) ? 'asc' : '';
		$pg   = max( 1, absint( $_GET['pg'] ?? 1 ) );
		// Senza periodo scelto si apre sul mese corrente (confrontato con lo stesso tratto del mese prima); "tutto" = nessun limite.
		$per_get = $_GET['per'] ?? ( empty( $_GET['dal'] ) && empty( $_GET['al'] ) && empty( $_GET['anno'] ) ? current_time( 'Y-m' ) : '' );
		$tutto   = 'tutto' === $per_get;
		$per     = preg_match( '/^\d{4}(-(S[12]|T[1-4]|\d\d))?$/', $per_get ) ? $per_get : '';
		$anno = (int) ( $per ? substr( $per, 0, 4 ) : ( absint( $_GET['anno'] ?? 0 ) ? absint( $_GET['anno'] ) : (int) current_time( 'Y' ) ) );
		// phpcs:enable
		if ( $per ) {
			list( $f['dal'], $f['al'] ) = self::intervallo( $per );
		}
		$base = $per ? array_merge( $f, array( 'dal' => '', 'al' => '', 'per' => $per ) ) : ( $tutto ? $f + array( 'per' => 'tutto' ) : $f );
		$url  = fn( $agg ) => esc_url( add_query_arg( array_filter( array_merge( array( 'page' => self::SLUG ), $base, $agg ), 'strlen' ), admin_url( 'admin.php' ) ) );
		$ids  = self::ids( $f );
		// Filtri di colonna (utile, stato) e ordinamento su tutti gli ordini, non solo sulla pagina.
		$info = self::info( $ids );
		$uall = self::utili( $ids );
		$sped = class_exists( 'SSFA_Spedizioni' ) ? SSFA_Spedizioni::dati()['pacchi'] : array();
		foreach ( $ids as $id ) {
			$info[ $id ]['utile'] = $uall['per_ordine'][ $id ] ?? null;
			$info[ $id ]['stima'] = isset( $uall['stima'][ $id ] );
			$info[ $id ]['stato'] = self::stato_ordine( $info[ $id ], $sped[ 'a:' . $info[ $id ]['az'] ] ?? null );
		}
		$conta = array( 'st' => array(), 'ut' => array( 'perdita' => 0, 'costo' => 0, 'stima' => 0 ) );
		foreach ( $ids as $id ) {
			$k                 = $info[ $id ]['stato'][2];
			$conta['st'][ $k ] = ( $conta['st'][ $k ] ?? 0 ) + 1;
			$u                 = $info[ $id ]['utile'];
			if ( false === $u ) {
				++$conta['ut']['costo'];
			} elseif ( is_float( $u ) && $u < 0 ) {
				++$conta['ut']['perdita'];
			}
			if ( $info[ $id ]['stima'] ) {
				++$conta['ut']['stima'];
			}
		}
		if ( $f['ut'] ) {
			$ids = array_values(
				array_filter(
					$ids,
					function ( $id ) use ( $info, $f ) {
						$u = $info[ $id ]['utile'];
						return 'costo' === $f['ut'] ? false === $u : ( 'stima' === $f['ut'] ? $info[ $id ]['stima'] : is_float( $u ) && $u < 0 );
					}
				)
			);
		}
		if ( $f['st'] ) {
			$ids = array_values( array_filter( $ids, fn( $id ) => $info[ $id ]['stato'][2] === $f['st'] ) );
		}
		if ( $f['ord'] ) {
			$chiave = function ( $id ) use ( $info, $f ) {
				$r = $info[ $id ];
				switch ( $f['ord'] ) {
					case 'utile':
						return is_float( $r['utile'] ) ? $r['utile'] : null;
					case 'stato':
						return $r['stato'][0];
					default:
						return $r[ $f['ord'] ];
				}
			};
			usort(
				$ids,
				function ( $a, $b ) use ( $chiave, $f ) {
					$x = $chiave( $a );
					$y = $chiave( $b );
					// Valori mancanti (senza costo, senza pagamento) sempre in fondo.
					$vx = null === $x || -INF === $x;
					$vy = null === $y || -INF === $y;
					if ( $vx || $vy ) {
						return $vx <=> $vy;
					}
					$c = is_string( $x ) ? strnatcasecmp( $x, $y ) : ( $x <=> $y );
					return 'asc' === $f['dir'] ? $c : -$c;
				}
			);
		}
		$sum  = self::somme( $ids );
		$cont = array(
			''        => count( self::ids( array_merge( $f, array( 'log' => '' ) ) ) ),
			'diretto' => count( self::ids( array_merge( $f, array( 'log' => 'diretto' ) ) ) ),
			'fba'     => count( self::ids( array_merge( $f, array( 'log' => 'fba' ) ) ) ),
		);
		$eur  = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';

		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">Ordini Amazon</h1><p class="ssfa-sotto">Separati dagli ordini del sito, ma conteggiati in WooCommerce → Analisi. Incasso e commissioni sono quelli veri delle finanze Amazon.</p>';
		echo '<div style="margin:0 0 10px;padding:6px 12px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;max-width:520px"><span style="color:#646970;font-size:12px">📦 Ordini di oggi e ieri</span>';
		self::mostra_oggi();
		echo '</div>';
		echo self::stile(); // phpcs:ignore
		$nomi = array(
			''        => 'Tutti',
			'diretto' => 'Diretti',
			'fba'     => 'FBA',
		);
		echo '<div class="ssfa-schede">';
		foreach ( $nomi as $k => $n ) {
			printf( '<a href="%s" class="%s">%s <span>%s</span></a>', $url( array( 'log' => $k, 'pg' => '' ) ), $k === $f['log'] ? 'attiva' : '', esc_html( $n ), esc_html( number_format_i18n( $cont[ $k ] ) ) ); // phpcs:ignore
		}
		printf( '<a href="%s" style="margin-left:auto">💶 Costi</a>', esc_url( admin_url( 'admin.php?page=ssfa-costi' ) ) );
		echo '</div>';
		// Periodi rapidi: anno, semestri, trimestri, mesi.
		$mesi  = array( 'Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic' );
		$chip  = function ( $cod, $nome ) use ( $url, $per ) {
			return sprintf( '<a href="%s" class="%s">%s</a>', $url( array( 'per' => $cod, 'dal' => '', 'al' => '', 'pg' => '' ) ), $cod === $per ? 'attiva' : '', esc_html( $nome ) );
		};
		echo '<div class="ssfa-periodi"><span class="lab">Anno</span>';
		foreach ( range( (int) current_time( 'Y' ), (int) current_time( 'Y' ) - 2 ) as $a ) {
			printf( '<a href="%s" class="%s">%d</a>', $url( array( 'anno' => $a, 'per' => (string) $a, 'dal' => '', 'al' => '', 'pg' => '' ) ), (string) $a === $per ? 'attiva' : ( $a === $anno ? 'scelto' : '' ), (int) $a ); // phpcs:ignore
		}
		echo '<span class="sep"></span><span class="lab">Semestri</span>' . $chip( "$anno-S1", '1° sem' ) . $chip( "$anno-S2", '2° sem' ); // phpcs:ignore
		echo '<span class="sep"></span><span class="lab">Trimestri</span>'; // phpcs:ignore
		for ( $t = 1; $t <= 4; $t++ ) {
			echo $chip( "$anno-T$t", "T$t" ); // phpcs:ignore
		}
		echo '<span class="sep"></span><span class="lab">Mesi</span>';
		foreach ( $mesi as $i => $m ) {
			echo $chip( sprintf( '%d-%02d', $anno, $i + 1 ), $m ); // phpcs:ignore
		}
		if ( $per || $f['dal'] || $f['al'] ) {
			printf( '<a href="%s" class="tutto">Tutto il periodo</a>', $url( array( 'per' => 'tutto', 'dal' => '', 'al' => '', 'pg' => '' ) ) ); // phpcs:ignore
		}
		echo '</div>';
		printf(
			'<form method="get" class="ssfa-barra"><input type="hidden" name="page" value="%s"><input type="hidden" name="log" value="%s"><input type="hidden" name="anno" value="%d"><label>Dal <input type="date" name="dal" value="%s"></label><label>al <input type="date" name="al" value="%s"></label><input type="search" name="q" value="%s" placeholder="Numero ordine, SKU o prodotto"><input type="hidden" name="st" value="%s"><input type="hidden" name="ut" value="%s"><input type="hidden" name="ord" value="%s"><input type="hidden" name="dir" value="%s"><button class="button button-primary">Filtra</button><a class="button" href="%s">Azzera</a></form>',
			esc_attr( self::SLUG ),
			esc_attr( $f['log'] ),
			(int) $anno,
			esc_attr( $f['dal'] ),
			esc_attr( $f['al'] ),
			esc_attr( $f['q'] ),
			esc_attr( $f['st'] ),
			esc_attr( $f['ut'] ),
			esc_attr( $f['ord'] ),
			esc_attr( $f['dir'] ),
			esc_url( admin_url( 'admin.php?page=' . self::SLUG . ( $f['log'] ? '&log=' . $f['log'] : '' ) ) )
		);
		// Confronti: periodo precedente e stesso periodo dell'anno prima.
		$conf  = array();
		$testa = '';
		if ( $f['dal'] && $f['al'] ) {
			list( $pd, $pa, $pnome ) = self::precedente( $per, $f['dal'], $f['al'] );
			$pnome = ucfirst( $pnome );
			// Periodo in corso: si confronta fino allo stesso momento (giorno e ora) dell'ultimo ordine importato.
			$adesso   = current_time( 'timestamp' );
			$letti    = get_option( SSFA_Vendite::OPZ, array() )['cur_ordini'] ?? '';
			$letti    = $letti ? strtotime( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $letti ) ) ) ) : $adesso;
			$fino_ts  = min( $adesso, $letti );
			$in_corso = strtotime( $f['dal'] ) <= $adesso && strtotime( $f['al'] . ' 23:59:59' ) > $adesso;
			$fino     = $in_corso ? gmdate( 'Y-m-d H:i:s', $fino_ts ) : $f['al'];
			if ( $in_corso ) {
				$pa = min( $pa . ' 23:59:59', gmdate( 'Y-m-d H:i:s', strtotime( $pd ) + ( $fino_ts - strtotime( $f['dal'] ) ) ) );
			}
			$conf[] = array( $pnome, self::somme_n( array_merge( $f, array( 'dal' => $pd, 'al' => $pa ) ) ), $pd, $pa );
			if ( 'Anno prima' !== $pnome ) {
				$conf[] = array( 'Anno prima', self::somme_n( array_merge( $f, array( 'dal' => self::anno_prima( $f['dal'] ), 'al' => self::anno_prima( $fino ) ) ) ), self::anno_prima( $f['dal'] ), self::anno_prima( $fino ) );
			}
			$giorno = fn( $d ) => wp_date( 'j M Y', strtotime( substr( $d, 0, 10 ) ), new DateTimeZone( 'UTC' ) );
			$testa  = '<div class="ssfa-testa"><strong>' . esc_html( $giorno( $f['dal'] ) . ' – ' . $giorno( $fino ) ) . '</strong>';
			if ( $in_corso ) {
				$testa .= ' <span class="ssfa-pill blu">in corso · dati fino al ' . esc_html( gmdate( 'd/m H:i', $fino_ts ) ) . '</span>';
			}
			$testa .= '<span class="conf">confrontato con: ';
			foreach ( $conf as $c ) {
				$testa .= '<span>' . esc_html( $c[0] ) . ' <b>' . esc_html( $giorno( $c[2] ) . ' – ' . $giorno( $c[3] ) ) . '</b>' . ( $in_corso ? ' (stessa ora)' : '' ) . '</span>';
			}
			$testa .= '</span></div>';
		}
		echo $testa; // phpcs:ignore
		$attuale = array( 'n' => count( $ids ) ) + $sum;
		$pc      = fn( $v ) => $sum['_order_total'] > 0 ? number_format_i18n( $v / $sum['_order_total'] * 100, 1 ) . '%' : '';
		$iva     = ! empty( ssfa_settings()['iva_comm_detraibile'] ) ? 'IVA sulle commissioni ' . $eur( $sum['_ssfa_comm_iva'] ) . ': è a credito, non conta nell\'utile.' : '';
		$parti   = $sum['_ssfa_comm_vendita'] + $sum['_ssfa_comm_logistica'] > 0
			? '<div class="det" title="' . esc_attr( $iva ) . '">Vendita ' . esc_html( $eur( $sum['_ssfa_comm_vendita'] ) ) . ' · FBA ' . esc_html( $eur( $sum['_ssfa_comm_logistica'] ) ) . ' · altre ' . esc_html( $eur( $sum['_ssfa_comm_altre'] ) ) . '</div>'
			: '';
		$margine = $sum['netto_venduto'] > 0 && $sum['con_utile'] ? 'margine ' . number_format_i18n( $sum['utile'] / $sum['netto_venduto'] * 100, 1 ) . '%' : '';
		$avviso  = array_filter( array( $sum['stimati'] ? number_format_i18n( $sum['stimati'] ) . ' ordini con commissioni stimate (non ancora pagati)' : '', $sum['senza_costo'] ? number_format_i18n( $sum['senza_costo'] ) . ' senza costo' : '' ) );
		echo '<div class="ssfa-kpi">';
		echo self::box( 'Ordini', number_format_i18n( count( $ids ) ), '', self::confronti( $conf, 'n', $attuale ) ); // phpcs:ignore
		list( $pn, $pt ) = class_exists( 'SSFA_Vendite' ) ? SSFA_Vendite::in_attesa( $f['dal'], $f['al'], $f['log'] ) : array( 0, 0 );
		$attesa          = $pn ? '<div class="det avv" title="Ordini fatti ma non ancora pagati: Amazon li conta già nelle vendite, qui entrano appena il pagamento è confermato (possono ancora essere annullati).">⏳ +' . esc_html( $eur( $pt ) ) . ' in attesa di pagamento (' . (int) $pn . ( 1 === $pn ? ' ordine' : ' ordini' ) . ') · con questi ' . esc_html( $eur( $sum['_order_total'] + $pt ) ) . '</div>' : '';
		echo self::box( 'Venduto', $eur( $sum['_order_total'] ), 'IVA inclusa', $attesa . self::confronti( $conf, '_order_total', $attuale ) ); // phpcs:ignore
		echo self::box( 'Commissioni Amazon', $eur( $sum['_ssfa_commissioni'] ), $pc( $sum['_ssfa_commissioni'] ) . ( $pc( $sum['_ssfa_commissioni'] ) ? ' del venduto · ' : '' ) . 'IVA inclusa', $parti . self::confronti( $conf, '_ssfa_commissioni', $attuale, true ) ); // phpcs:ignore
		echo self::box( 'Incasso netto', $eur( $sum['_ssfa_incasso'] ), 'accreditato da Amazon', ( $sum['stimati'] ? '<div class="det avv">⏳ ' . esc_html( number_format_i18n( $sum['stimati'] ) ) . ' ordini non ancora pagati da Amazon</div>' : '' ) . self::confronti( $conf, '_ssfa_incasso', $attuale ) ); // phpcs:ignore
		echo self::box( 'Utile netto', $eur( $sum['utile'] ), trim( 'senza IVA · ' . $margine, ' ·' ), ( $avviso ? '<div class="det avv">⚠ ' . esc_html( implode( ', ', $avviso ) ) . '</div>' : '' ) . self::confronti( $conf, 'utile', $attuale ), true ); // phpcs:ignore
		echo '</div>';
		$th = function ( $k, $nome, $num = false ) use ( $url, $f ) {
			$attivo = $k === $f['ord'] || ( 'data' === $k && ! $f['ord'] );
			$dir    = $attivo && 'asc' !== $f['dir'] ? 'asc' : '';
			$freccia = $attivo ? ( 'asc' === $f['dir'] ? ' ▲' : ' ▼' ) : '';
			return sprintf( '<th%s><a href="%s" class="ssfa-ordina%s">%s%s</a></th>', $num ? ' class="num"' : '', $url( array( 'ord' => 'data' === $k && ! $dir ? '' : $k, 'dir' => $dir, 'pg' => '' ) ), $attivo ? ' attivo' : '', esc_html( $nome ), $freccia );
		};
		// Intestazione con tendina: scelte (filtro) + ordinamento.
		$menu = function ( $k, $nome, $param, $voci, $num = false ) use ( $url, $f ) {
			$scelta = $f[ $param ] ?? '';
			$h      = '<div class="ssfa-menu">';
			foreach ( $voci as $v => $etichetta ) {
				$h .= sprintf( '<a href="%s" class="%s">%s</a>', $url( array( $param => $v, 'pg' => '' ) ), $v === $scelta ? 'sel' : '', $etichetta ); // phpcs:ignore
			}
			$h .= '<hr><a href="' . $url( array( 'ord' => $k, 'dir' => '', 'pg' => '' ) ) . '">Ordina ▼ (dal più alto)</a><a href="' . $url( array( 'ord' => $k, 'dir' => 'asc', 'pg' => '' ) ) . '">Ordina ▲ (dal più basso)</a></div>'; // phpcs:ignore
			$freccia = $k === $f['ord'] ? ( 'asc' === $f['dir'] ? ' ▲' : ' ▼' ) : '';
			return sprintf( '<th class="ssfa-thm%s"><a href="#" class="ssfa-menu-apri%s">%s%s%s ▾</a>%s</th>', $num ? ' num' : '', $scelta || $freccia ? ' attivo' : '', esc_html( $nome ), $freccia, $scelta ? ' <span class="ssfa-pill blu" style="font-size:11px">1</span>' : '', $h );
		};
		$n  = fn( $x ) => ' <small>(' . number_format_i18n( $x ) . ')</small>';
		$cs = $conta['st'];
		$th_stato = $menu(
			'stato',
			'Stato',
			'st',
			array(
				''           => 'Tutti',
				'spedire'    => 'Da spedire' . $n( $cs['spedire'] ?? 0 ),
				'spedito'    => 'Spedito' . $n( $cs['spedito'] ?? 0 ),
				'viaggio'    => 'In viaggio' . $n( $cs['viaggio'] ?? 0 ),
				'consegnato' => 'Consegnato' . $n( $cs['consegnato'] ?? 0 ),
				'problemi'   => 'Problemi (giacenza, point…)' . $n( $cs['problemi'] ?? 0 ),
				'rimborsato' => 'Rimborsati' . $n( $cs['rimborsato'] ?? 0 ),
				'annullato'  => 'Annullati' . $n( $cs['annullato'] ?? 0 ),
				'fba'        => 'Gestiti da Amazon' . $n( $cs['fba'] ?? 0 ),
			)
		);
		$th_utile = $menu(
			'utile',
			'Utile (senza IVA)',
			'ut',
			array(
				''        => 'Tutti',
				'perdita' => 'In perdita' . $n( $conta['ut']['perdita'] ),
				'costo'   => 'Senza costo' . $n( $conta['ut']['costo'] ),
				'stima'   => 'Commissioni stimate' . $n( $conta['ut']['stima'] ),
			),
			true
		);
		$th_log = $menu(
			'log',
			'Logistica',
			'log',
			array(
				''        => 'Tutti',
				'diretto' => 'Diretti' . $n( $cont['diretto'] ),
				'fba'     => 'FBA' . $n( $cont['fba'] ),
			)
		);
		echo '<table class="widefat striped ssfa-tab"><thead><tr>' . $th( 'data', 'Data' ) . $th( 'ordine', 'Ordine Amazon' ) . $th( 'prodotti', 'Prodotti' ) . $th( 'totale', 'Totale (IVA incl.)', true ) . $th( 'comm', 'Commissioni (IVA incl.)', true ) . $th( 'incasso', 'Incasso', true ) . $th_utile . $th_log . $th( 'dest', 'Destinazione' ) . '<th>Tracking</th>' . $th_stato . '</tr></thead><tbody>'; // phpcs:ignore
		if ( ! $ids ) {
			echo '<tr><td colspan="11"><em>Nessun ordine con questi filtri.</em></td></tr>';
		}
		// Ordini raggruppati (chiusi): mese → per giorno, anno/semestre/trimestre → per mese, tutto → per anno.
		if ( $tutto || ( ! $f['dal'] && ! $f['al'] ) ) {
			$lung = 4;
		} elseif ( $per ) {
			$lung = preg_match( '/^\d{4}-\d\d$/', $per ) ? 10 : 7;
		} else {
			$lung = $f['dal'] && $f['al'] && strtotime( $f['al'] ) - strtotime( $f['dal'] ) <= 62 * DAY_IN_SECONDS ? 10 : 7;
		}
		$gruppi = array();
		foreach ( $ids as $id ) {
			$gruppi[ substr( $info[ $id ]['data'], 0, $lung ) ][] = $id;
		}
		if ( 'asc' === $f['dir'] && ( ! $f['ord'] || 'data' === $f['ord'] ) ) {
			ksort( $gruppi );
		} else {
			krsort( $gruppi );
		}
		foreach ( $gruppi as $k => $gids ) {
			echo self::testata( $k, $lung, $gids, $info ); // phpcs:ignore
		}
		echo '</tbody></table>';
		printf(
			'<script>jQuery(function($){function chiudi($g){$(".ssfa-f-"+$g.data("g")).each(function(){var $r=$(this);if($r.hasClass("ssfa-grp")&&$r.hasClass("aperto")){chiudi($r);}$r.hide();});$g.removeClass("aperto").find(".fr").first().text("▸");}$(document).on("click",".ssfa-grp",function(e){if($(e.target).closest("a").length){return;}var $g=$(this),g=$g.data("g");if($g.data("ok")){if($g.hasClass("aperto")){chiudi($g);}else{$(".ssfa-f-"+g).show();$g.addClass("aperto").find(".fr").first().text("▾");}return;}if($g.data("car")){return;}$g.data("car",1).find(".fr").first().text("…");$.post(ajaxurl,{action:"ssfa_ordini_righe",_ajax_nonce:%s,ids:$g.attr("data-ids")},function(r){$g.data("ok",1).addClass("aperto").find(".fr").first().text("▾");var $n=$(r&&r.success?r.data:"<tr><td colspan=11>❌ errore nel caricamento</td></tr>").filter("tr");$n.addClass("ssfa-f-"+g).filter(".ssfa-grp").addClass("sotto");$g.after($n);}).fail(function(){$g.data("car",0).find(".fr").first().text("▸");alert("Errore di rete");});});if($(".ssfa-grp").length===1){$(".ssfa-grp").trigger("click");}});</script>',
			wp_json_encode( wp_create_nonce( 'ssfa_ordini_righe' ) )
		);
		self::finestra_prezzo();
		echo '<script>jQuery(function($){$(document).on("click",".ssfa-menu-apri",function(e){e.preventDefault();e.stopPropagation();var $m=$(this).next(".ssfa-menu");$(".ssfa-menu").not($m).hide();$m.toggle();});$(document).on("click",function(){$(".ssfa-menu").hide();});$(document).on("click",".ssfa-copia",function(){var $b=$(this);if(navigator.clipboard){navigator.clipboard.writeText($b.data("testo")).then(function(){$b.text("✅ Copiato: incolla nella chat");});}});});</script>';
		echo '</div>';
		self::finestra_costo();
	}

	/** Riga di testa di un gruppo (giorno, mese o anno) con i totali; le righe si caricano al clic. */
	private static function testata( $k, $lung, $gids, $info ) {
		$eur = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';
		$t = array( 'tot' => 0.0, 'comm' => 0.0, 'inc' => 0.0, 'ut' => 0.0, 'senza' => 0, 'stima' => false, 'fba' => 0 );
		foreach ( $gids as $id ) {
			$r           = $info[ $id ];
			$t['tot']   += $r['totale'];
			$t['comm']  += -INF === $r['comm'] ? 0 : $r['comm'];
			$t['inc']   += -INF === $r['incasso'] ? 0 : $r['incasso'];
			$t['fba']   += 'FBA' === $r['log'] ? 1 : 0;
			$t['stima']  = $t['stima'] || $r['stima'];
			if ( is_float( $r['utile'] ) ) {
				$t['ut'] += $r['utile'];
			} elseif ( false === $r['utile'] ) {
				++$t['senza'];
			}
		}
		$nome = 4 === $lung ? $k : ucfirst( wp_date( 10 === $lung ? 'l j F' : 'F Y', strtotime( 7 === $lung ? $k . '-01' : $k ), new DateTimeZone( 'UTC' ) ) );
		$nn   = count( $gids );
		return sprintf(
			'<tr class="ssfa-grp" data-g="%s" data-ids="%s"><td colspan="3"><span class="fr">▸</span> <b>%s</b> <span class="ssfa-pill grigio">%s</span></td><td class="num"><b>%s</b></td><td class="num">%s</td><td class="num"><b>%s</b></td><td class="num"><span style="color:%s;font-weight:600">%s%s</span>%s</td><td colspan="4" class="sub">%s</td></tr>',
			esc_attr( 'g' . $k ),
			esc_attr( implode( ',', $gids ) ),
			esc_html( $nome ),
			esc_html( number_format_i18n( $nn ) . ( 1 === $nn ? ' ordine' : ' ordini' ) ),
			esc_html( $eur( $t['tot'] ) ),
			esc_html( $eur( $t['comm'] ) ),
			esc_html( $eur( $t['inc'] ) ),
			$t['ut'] < 0 ? '#b32d2e' : '#00692a',
			$t['stima'] ? '≈ ' : '',
			esc_html( $eur( $t['ut'] ) ),
			$t['senza'] ? ' <small style="color:#8a6d00" title="Ordini senza costo di acquisto, non contati nell\'utile">(' . (int) $t['senza'] . ' senza costo)</small>' : '',
			esc_html( ( $nn - $t['fba'] ) . ' diretti' . ( $t['fba'] ? ' · ' . $t['fba'] . ' FBA' : '' ) )
		);
	}

	/** Una riga della tabella ordini (HTML). $ut = risultato di utili(). */
	private static function riga( $id, $info, $ut, $sped ) {
		$eur   = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';
		$utili = $ut['per_ordine'];
		$o = wc_get_order( $id );
		if ( ! $o ) {
			return '';
		}
		$az   = (string) $o->get_meta( '_ssfa_amazon_id' );
		$prod      = array();
		$skus_riga = array();
		foreach ( $o->get_items() as $it ) {
			$s_amz = (string) $it->get_meta( 'SKU Amazon' );
			$prod[] = $it->get_quantity() . '× ' . ( $s_amz ? $s_amz : $it->get_name() );
			if ( $s_amz ) {
				$skus_riga[] = $s_amz;
			}
		}
		$tr    = (string) $o->get_meta( '_ssfa_tracking' );
		$fba   = 'FBA' === $o->get_meta( '_ssfa_logistica' );
		$stato = $info[ $id ]['stato'];
		$numero = preg_replace( '/^\S+\s+/', '', $tr );
		return sprintf(
			'<tr><td>%s</td><td><a href="https://sellercentral.amazon.it/orders-v3/order/%s" target="_blank" class="ssfa-ord">%s</a> <a href="%s" title="Dettaglio ordine" class="dashicons dashicons-visibility"></a></td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num"><strong>%s</strong></td><td class="num">%s</td><td><span class="ssfa-pill %s">%s</span></td><td>%s</td><td>%s</td><td><span class="ssfa-pill %s">%s</span></td></tr>',
			esc_html( $o->get_date_created() ? $o->get_date_created()->date_i18n( 'd/m/Y H:i' ) : '' ),
			rawurlencode( $az ),
			esc_html( $az ),
			esc_url( $o->get_edit_order_url() ),
			esc_html( implode( ', ', $prod ) ),
			esc_html( $eur( $o->get_total() ) ) . ( $skus_riga ? sprintf( ' <a href="#" class="ssfa-prezzo-apri ssfa-matita" data-sku="%s" title="Cambia il prezzo di vendita su Amazon">✏️</a>', esc_attr( implode( ',', array_unique( $skus_riga ) ) ) ) : '' ), // phpcs:ignore
			'' === (string) $o->get_meta( '_ssfa_commissioni' ) ? '—' : esc_html( $eur( $o->get_meta( '_ssfa_commissioni' ) ) ) . ( '' !== (string) $o->get_meta( '_ssfa_comm_vendita' ) ? '<br><small style="color:#646970;white-space:nowrap">vend. ' . esc_html( number_format_i18n( (float) $o->get_meta( '_ssfa_comm_vendita' ), 2 ) ) . ( (float) $o->get_meta( '_ssfa_comm_logistica' ) ? ' · log. ' . esc_html( number_format_i18n( (float) $o->get_meta( '_ssfa_comm_logistica' ), 2 ) ) : '' ) . '</small>' : '' ), // phpcs:ignore
			'' === (string) $o->get_meta( '_ssfa_incasso' ) ? '—' : esc_html( $eur( $o->get_meta( '_ssfa_incasso' ) ) ),
			null === ( $utili[ $id ] ?? null ) ? '—' : ( false === $utili[ $id ] ? sprintf( '<a href="#" class="ssfa-costo-apri" data-sku="%s" title="Manca il costo di acquisto: clicca per inserirlo">costo?</a>', esc_attr( implode( ',', array_unique( $ut['mancanti'][ $id ] ?? array() ) ) ) ) : '<span style="color:' . ( $utili[ $id ] < 0 ? '#b32d2e' : '#00692a' ) . ';font-weight:600"' . ( isset( $ut['stima'][ $id ] ) ? ' title="Stima: commissioni Amazon previste per lo SKU, in attesa del pagamento"' : '' ) . '>' . ( isset( $ut['stima'][ $id ] ) ? '≈ ' : '' ) . esc_html( $eur( $utili[ $id ] ) ) . '</span>' . sprintf( ' <a href="#" class="ssfa-costo-apri ssfa-matita" data-sku="%s" title="Modifica il costo di acquisto">✏️</a>', esc_attr( str_replace( ', ', ',', $info[ $id ]['prodotti'] ) ) ) ), // phpcs:ignore
			$fba ? 'arancio' : 'blu',
			$fba ? 'FBA' : 'Diretto',
			esc_html( trim( ucwords( strtolower( $o->get_shipping_city() ) ) . ' ' . $o->get_shipping_state() ) ),
			$tr ? '<a href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni&cerca=' . rawurlencode( $numero ) ) ) . '">' . esc_html( $tr ) . '</a>' : '—', // phpcs:ignore
			esc_attr( $stato[1] ),
			esc_html( $stato[0] ) . ( 'problemi' === $stato[2] && isset( $sped[ 'a:' . $az ] ) ? '</span><br><span style="display:inline-block;margin-top:4px">' . SSFA_Spedizioni::bottone_cliente( $sped[ 'a:' . $az ] ) : '' ) // phpcs:ignore
		);
	}

	/** Righe di un gruppo (giorno, mese, anno), caricate al clic per non appesantire la pagina. */
	public static function ajax_righe() {
		check_ajax_referer( 'ssfa_ordini_righe' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error();
		}
		$ids  = array_slice( array_values( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) ) ) ) ), 0, 20000 );
		$info = $ids ? self::info( $ids ) : array();
		$ids  = array_values( array_filter( $ids, fn( $id ) => isset( $info[ $id ] ) && '' !== (string) $info[ $id ]['az'] ) );
		$sped = class_exists( 'SSFA_Spedizioni' ) ? SSFA_Spedizioni::dati()['pacchi'] : array();
		$ut   = self::utili( $ids );
		$h    = '';
		$mesi = array();
		foreach ( $ids as $id ) {
			$info[ $id ]['utile'] = $ut['per_ordine'][ $id ] ?? null;
			$info[ $id ]['stima'] = isset( $ut['stima'][ $id ] );
			$mesi[ substr( $info[ $id ]['data'], 0, 7 ) ][] = $id;
		}
		if ( count( $ids ) > 400 && count( $mesi ) > 1 ) { // un anno intero: prima i mesi, anche loro chiusi
			krsort( $mesi );
			foreach ( $mesi as $m => $mids ) {
				$h .= self::testata( $m, 7, $mids, $info );
			}
			wp_send_json_success( $h );
		}
		foreach ( $ids as $id ) {
			$info[ $id ]['stato'] = self::stato_ordine( $info[ $id ], $sped[ 'a:' . $info[ $id ]['az'] ] ?? null );
			$h                   .= self::riga( $id, $info, $ut, $sped );
		}
		wp_send_json_success( $h );
	}

	/**
	 * Finestra per inserire il costo di acquisto di uno SKU (senza IVA): un importo unico
	 * oppure la somma di articoli base (pezzi singoli, accessori, imballo) con le quantità.
	 */
	private static function finestra_costo() {
		$art = array();
		foreach ( SSFA_Monitor::articoli() as $cod => $a ) {
			$art[] = array(
				'c' => $cod,
				'n' => $a['nome'],
				'v' => $a['costo'],
			);
		}
		$dati = array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'ssfa_ajax' ),
			'articoli' => $art,
			'costi'    => SSFA_Monitor::costi(),
			'sped'     => (array) get_option( 'ssfa_sped_sku', array() ),
		);
		?>
<div id="ssfa-mod" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;align-items:center;justify-content:center">
	<div style="background:#fff;border-radius:8px;width:min(640px,94vw);max-height:90vh;overflow:auto;padding:18px 20px;box-shadow:0 10px 40px rgba(0,0,0,.3)">
		<h2 style="margin:0 0 4px">Costo di acquisto <span id="ssfa-mod-sku" style="font-family:monospace"></span></h2>
		<p class="ssfa-sotto" style="margin:0 0 10px">Quanto paghi tu questo prodotto, <strong>senza IVA</strong>. Serve per calcolare l'utile vero di ogni vendita. Vale per tutte le vendite di questo SKU, passate e future.</p>
		<p id="ssfa-mod-scegli" style="display:none">Prodotto dell'ordine: <select id="ssfa-mod-sel"></select></p>
		<p><label><input type="radio" name="ssfa-mod-tipo" value="unico" checked> <strong>Un importo unico</strong></label> <input id="ssfa-mod-unico" type="text" inputmode="decimal" placeholder="es. 8,50" style="width:100px"> € <b>senza IVA</b></p>
		<p style="margin-bottom:4px"><label><input type="radio" name="ssfa-mod-tipo" value="comp"> <strong>Somma di articoli singoli</strong></label> <small class="ssfa-sotto">per confezioni e kit: es. 2 teglie + 1 accessorio. Il costo si aggiorna da solo se cambi il costo di un articolo.</small></p>
		<div id="ssfa-mod-comp" style="border:1px solid #dcdcde;border-radius:6px;padding:10px;opacity:.5">
			<table style="width:100%;border-collapse:collapse"><tbody id="ssfa-mod-righe"></tbody></table>
			<p style="margin:8px 0 0"><button type="button" class="button button-small" id="ssfa-mod-riga">+ Aggiungi articolo</button></p>
			<details style="margin-top:10px"><summary style="cursor:pointer">L'articolo non c'è? Crealo</summary>
				<p style="display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 0"><input id="ssfa-mod-ncod" placeholder="Codice (es. T40X30)" style="width:140px"><input id="ssfa-mod-nnome" placeholder="Descrizione" style="flex:1;min-width:160px"><input id="ssfa-mod-ncosto" placeholder="Costo € senza IVA" inputmode="decimal" style="width:130px"><button type="button" class="button" id="ssfa-mod-nuovo">Crea</button></p>
			</details>
		</div>
		<p style="font-size:16px;margin:14px 0">Costo totale <small>(senza IVA)</small>: <strong id="ssfa-mod-tot">—</strong></p>
		<p style="border-top:1px solid #dcdcde;padding-top:10px">Spedizione + imballo di questo prodotto <input id="ssfa-mod-sped" type="text" inputmode="decimal" placeholder="<?php echo esc_attr( number_format_i18n( (float) ssfa_settings()['sped_pacco'] + (float) ssfa_settings()['imb_pacco'], 2 ) ); ?>" style="width:80px"> € <b>senza IVA</b> <small class="ssfa-sotto">solo se diverso dal valore medio (es. articoli grandi o pesanti); vuoto = medio. Per gli ordini spediti da te.</small></p>
		<p style="display:flex;gap:8px;justify-content:flex-end;margin:0"><span id="ssfa-mod-esito" style="margin-right:auto;color:#b32d2e"></span><button type="button" class="button" id="ssfa-mod-chiudi">Annulla</button><button type="button" class="button button-primary" id="ssfa-mod-salva">Salva e ricalcola</button></p>
	</div>
</div>
<script>
(function ($) {
	var D = <?php echo wp_json_encode( $dati ); ?>, sku = '';
	function num(v) { v = parseFloat(String(v || '').replace(',', '.')); return isNaN(v) ? null : v; }
	function eur(v) { return v.toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'; }
	function opzioni(sel) {
		return '<option value="">— scegli —</option>' + D.articoli.map(function (a) {
			return '<option value="' + a.c + '"' + (a.c === sel ? ' selected' : '') + '>' + a.c + (a.n ? ' – ' + a.n : '') + (a.v === null ? ' (senza costo)' : ' · ' + eur(a.v)) + '</option>';
		}).join('');
	}
	function riga(cod, q) {
		$('#ssfa-mod-righe').append('<tr><td style="padding:3px 4px 3px 0"><input type="number" min="1" value="' + (q || 1) + '" class="q" style="width:60px"> ×</td><td style="width:100%"><select class="a" style="width:100%">' + opzioni(cod) + '</select></td><td><button type="button" class="button-link del" title="Togli">✕</button></td></tr>');
	}
	function tipo() { return $('input[name="ssfa-mod-tipo"]:checked').val(); }
	function testo() {
		if (tipo() === 'unico') { var v = num($('#ssfa-mod-unico').val()); return v === null ? '' : String(v); }
		return $('#ssfa-mod-righe tr').map(function () { var c = $(this).find('.a').val(), q = parseInt($(this).find('.q').val(), 10) || 1; return c ? q + 'x ' + c : null; }).get().join(' + ');
	}
	function totale() {
		$('#ssfa-mod-comp').css('opacity', tipo() === 'comp' ? 1 : .5);
		var t = 0, ok = true;
		if (tipo() === 'unico') { t = num($('#ssfa-mod-unico').val()); ok = t !== null; }
		else {
			$('#ssfa-mod-righe tr').each(function () {
				var c = $(this).find('.a').val(), q = parseInt($(this).find('.q').val(), 10) || 1, a = D.articoli.filter(function (x) { return x.c === c; })[0];
				if (!c) { return; } if (!a || a.v === null) { ok = false; return; } t += a.v * q;
			});
			ok = ok && $('#ssfa-mod-righe .a').filter(function () { return this.value; }).length > 0;
		}
		$('#ssfa-mod-tot').text(ok ? eur(t) : '—');
	}
	function carica(s) {
		sku = s; $('#ssfa-mod-sku').text(s); $('#ssfa-mod-esito').text(''); $('#ssfa-mod-righe').empty(); $('#ssfa-mod-unico').val('');
		var c = D.costi[s] || '';
		$('#ssfa-mod-sped').val(D.sped[s] !== undefined ? String(D.sped[s]).replace('.', ',') : '');
		if (c && num(c) !== null && /^[\d.,\s]+$/.test(c)) { $('input[value="unico"]').prop('checked', true); $('#ssfa-mod-unico').val(c); }
		else if (c) { $('input[value="comp"]').prop('checked', true); c.split(/\s*[+,;]\s*/).forEach(function (p) { var m = p.match(/^(\d+)\s*[x×*]\s*(.+)$/i); riga(m ? m[2].toUpperCase() : p.toUpperCase(), m ? m[1] : 1); }); }
		else { $('input[value="unico"]').prop('checked', true); }
		if (!$('#ssfa-mod-righe tr').length) { riga('', 1); }
		totale();
	}
	$(document).on('click', '.ssfa-costo-apri', function (e) {
		e.preventDefault();
		var lista = String($(this).data('sku')).split(',').filter(Boolean);
		$('#ssfa-mod-scegli').toggle(lista.length > 1);
		$('#ssfa-mod-sel').html(lista.map(function (s) { return '<option>' + s + '</option>'; }).join(''));
		carica(lista[0]); $('#ssfa-mod').css('display', 'flex'); $('#ssfa-mod-unico').trigger('focus');
	});
	$('#ssfa-mod-sel').on('change', function () { carica(this.value); });
	$('#ssfa-mod').on('input change', 'input,select', totale);
	$('#ssfa-mod-riga').on('click', function () { riga('', 1); totale(); });
	$('#ssfa-mod').on('click', '.del', function () { $(this).closest('tr').remove(); totale(); });
	$('#ssfa-mod-chiudi').on('click', function () { $('#ssfa-mod').hide(); });
	$('#ssfa-mod').on('click', function (e) { if (e.target === this) { $(this).hide(); } });
	$('#ssfa-mod-nuovo').on('click', function () {
		var c = $('#ssfa-mod-ncod').val().toUpperCase().replace(/[^A-Z0-9_.\-]/g, ''), n = $('#ssfa-mod-nnome').val(), v = num($('#ssfa-mod-ncosto').val());
		if (!c || v === null) { $('#ssfa-mod-esito').text('Per il nuovo articolo servono codice e costo.'); return; }
		$.post(D.ajax, { action: 'ssfa_articolo_nuovo', _ajax_nonce: D.nonce, codice: c, nome: n, costo: v }, function (r) {
			if (!(r && r.success)) { $('#ssfa-mod-esito').text(r && r.data ? r.data : 'Errore'); return; }
			D.articoli = r.data; $('#ssfa-mod-righe .a').each(function () { var s = this.value; $(this).html(opzioni(s)); });
			$('input[value="comp"]').prop('checked', true); riga(c, 1); totale();
			$('#ssfa-mod-ncod,#ssfa-mod-nnome,#ssfa-mod-ncosto').val(''); $('#ssfa-mod-esito').text('');
		});
	});
	$('#ssfa-mod-salva').on('click', function () {
		var t = testo();
		if (!t) { $('#ssfa-mod-esito').text(tipo() === 'unico' ? 'Scrivi il costo.' : 'Scegli almeno un articolo.'); return; }
		$(this).prop('disabled', true).text('Salvo…');
		$.post(D.ajax, { action: 'ssfa_costo', _ajax_nonce: D.nonce, sku: sku, costo: t, sped: $('#ssfa-mod-sped').val() }, function (r) {
			if (r && r.success && /^manca/.test(r.data)) { $('#ssfa-mod-salva').prop('disabled', false).text('Salva e ricalcola'); $('#ssfa-mod-esito').text(r.data); return; }
			location.reload();
		}).fail(function () { $('#ssfa-mod-salva').prop('disabled', false).text('Salva e ricalcola'); $('#ssfa-mod-esito').text('Errore di rete'); });
	});
})(jQuery);
</script>
		<?php
	}

	/**
	 * Finestra "prezzo di vendita su Amazon" di uno SKU: prezzo attuale, nuovo prezzo (IVA incl.) o margine %,
	 * calcolo con le commissioni Amazon e invio. Usa gli stessi calcoli di Amazon Sync → Controlli.
	 */
	private static function finestra_prezzo() {
		$prezzi = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$prezzi[ $sku ] = array( (float) $l['price'], mb_strimwidth( (string) $l['title'], 0, 90, '…' ) );
		}
		?>
<div id="ssfa-pz" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;align-items:center;justify-content:center">
	<div style="background:#fff;border-radius:8px;width:min(520px,94vw);padding:18px 20px;box-shadow:0 10px 40px rgba(0,0,0,.3)">
		<h2 style="margin:0 0 4px">Prezzo di vendita su Amazon</h2>
		<p id="ssfa-pz-scegli" style="display:none;margin:6px 0">Prodotto dell'ordine: <select id="ssfa-pz-sel"></select></p>
		<p style="margin:4px 0"><code id="ssfa-pz-sku"></code> <span id="ssfa-pz-tit" class="ssfa-sotto"></span></p>
		<p style="font-size:15px;margin:10px 0">Prezzo attuale: <strong id="ssfa-pz-ora">—</strong> <small>(IVA incl.)</small></p>
		<p style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">Nuovo prezzo <input id="ssfa-pz-in" type="text" inputmode="decimal" placeholder="€ IVA incl. o 45%" style="width:150px"> <button type="button" class="button" id="ssfa-pz-calc">Calcola</button></p>
		<p class="ssfa-sotto" style="margin:0 0 8px">Scrivi il prezzo <strong>IVA inclusa</strong> (es. 39,90) oppure il margine che vuoi (es. 45%). Il calcolo usa le commissioni vere di Amazon e il costo di acquisto.</p>
		<div id="ssfa-pz-es" style="min-height:22px;font-size:14px"></div>
		<p style="display:flex;gap:8px;justify-content:flex-end;margin:12px 0 0"><button type="button" class="button" id="ssfa-pz-chiudi">Chiudi</button><button type="button" class="button button-primary" id="ssfa-pz-invia" disabled>Invia ad Amazon</button></p>
	</div>
</div>
<script>
(function ($) {
	var P = <?php echo wp_json_encode( $prezzi ); ?>, nonce = <?php echo wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) ); ?>, sku = '', nuovo = null;
	var eur = function (v) { return Number(v).toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'; };
	function mostra(s) {
		sku = s; nuovo = null;
		$('#ssfa-pz-sku').text(s); $('#ssfa-pz-tit').text(P[s] ? P[s][1] : '(SKU non trovato tra le offerte Amazon)');
		$('#ssfa-pz-ora').text(P[s] && P[s][0] ? eur(P[s][0]) : '—');
		$('#ssfa-pz-in').val(''); $('#ssfa-pz-es').text(''); $('#ssfa-pz-invia').prop('disabled', true);
	}
	$(document).on('click', '.ssfa-prezzo-apri', function (e) {
		e.preventDefault();
		var lista = String($(this).data('sku')).split(',').filter(Boolean);
		$('#ssfa-pz-sel').html($.map(lista, function (s) { return $('<option>').val(s).text(s)[0].outerHTML; }).join(''));
		$('#ssfa-pz-scegli').toggle(lista.length > 1);
		mostra(lista[0]); $('#ssfa-pz').css('display', 'flex'); $('#ssfa-pz-in').focus();
	});
	$('#ssfa-pz-sel').on('change', function () { mostra(this.value); });
	$('#ssfa-pz-chiudi').on('click', function () { $('#ssfa-pz').hide(); });
	$('#ssfa-pz').on('click', function (e) { if (e.target === this) { $(this).hide(); } });
	$('#ssfa-pz-in').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('#ssfa-pz-calc').click(); } });
	$('#ssfa-pz-calc').on('click', function () {
		var v = $('#ssfa-pz-in').val(); if (!v) { $('#ssfa-pz-es').text('Scrivi un prezzo o un margine %.'); return; }
		$('#ssfa-pz-es').text('Calcolo con le commissioni di Amazon…'); $('#ssfa-pz-invia').prop('disabled', true);
		$.post(ajaxurl, { action: 'ssfa_prezzo', _ajax_nonce: nonce, sku: sku, op: 'calcola', canale: 'amazon', richiesta: v }, function (r) {
			if (!(r && r.success)) { $('#ssfa-pz-es').text('❌ ' + (r && r.data ? r.data : 'errore')); return; }
			nuovo = r.data.prezzo; $('#ssfa-pz-es').html('').text(r.data.msg); $('#ssfa-pz-invia').prop('disabled', false).text('Invia ad Amazon: ' + eur(nuovo));
		}).fail(function () { $('#ssfa-pz-es').text('❌ errore di rete'); });
	});
	$('#ssfa-pz-invia').on('click', function () {
		if (nuovo === null || !confirm('Mettere su Amazon il prezzo ' + eur(nuovo) + ' per ' + sku + '?')) { return; }
		var $b = $(this).prop('disabled', true).text('Invio ad Amazon…');
		$.post(ajaxurl, { action: 'ssfa_prezzo', _ajax_nonce: nonce, sku: sku, op: 'applica', canale: 'amazon', prezzo: nuovo }, function (r) {
			if (!(r && r.success)) { $b.prop('disabled', false).text('Invia ad Amazon'); $('#ssfa-pz-es').text('❌ ' + (r && r.data ? r.data : 'errore')); return; }
			if (P[sku]) { P[sku][0] = nuovo; } $('#ssfa-pz-ora').text(eur(nuovo));
			$('#ssfa-pz-es').text('✅ ' + r.data.msg); $b.text('Inviato');
		}).fail(function () { $b.prop('disabled', false).text('Invia ad Amazon'); $('#ssfa-pz-es').text('❌ errore di rete'); });
	});
})(jQuery);
</script>
		<?php
	}

	/**
	 * Pagina dedicata ai costi (senza IVA), raggiungibile da Ordini AMZ e da Amazon Sync:
	 * scheda "Articoli singoli" (costi del fornitore) e scheda "Costi per prodotto" (SKU venduti).
	 */
	public static function pagina_costi( $tab = '' ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab  = $tab ? $tab : ( 'prodotti' === ( $_GET['tab'] ?? '' ) ? 'prodotti' : 'articoli' ); // phpcs:ignore
		$base = admin_url( 'admin.php?page=ssfa-costi' );
		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">💶 Costi</h1> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Ordini AMZ</a> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=controlli#ssfa-guadagno' ) ) . '">Guadagni (Amazon Sync)</a>';
		echo self::stile(); // phpcs:ignore
		echo '<p class="ssfa-sotto" style="font-size:14px">Tutti i costi qui si scrivono <strong>senza IVA</strong>, come nella fattura del fornitore. Servono per l\'utile in Ordini AMZ e in Amazon Sync → Controlli.</p>';
		printf(
			'<nav class="nav-tab-wrapper" style="margin-bottom:12px"><a href="%s" class="nav-tab %s">Articoli singoli (%d)</a><a href="%s" class="nav-tab %s">Costi per prodotto</a></nav>',
			esc_url( $base ),
			'articoli' === $tab ? 'nav-tab-active' : '',
			count( SSFA_Monitor::articoli() ),
			esc_url( $base . '&tab=prodotti' ),
			'prodotti' === $tab ? 'nav-tab-active' : ''
		);
		if ( 'prodotti' === $tab ) {
			self::vista_costi();
		} else {
			SSFA_Admin::tabella_articoli();
		}
		echo '</div>';
	}

	/**
	 * Pezzi venduti per mese di ogni articolo singolo (kit e confezioni scomposti con la composizione dei Costi),
	 * dagli ordini Amazon (FBA e diretti) e del sito. Serve per l'ordine al fornitore.
	 *
	 * @return array mesi (Y-m), righe: codice => nome, mesi (Y-m => pezzi), tot, da (SKU => pezzi), senza (true se SKU senza composizione)
	 */
	public static function riordino( $n_mesi, $canale = '' ) {
		global $wpdb;
		$mesi = array();
		$t    = strtotime( current_time( 'Y-m-01' ) );
		for ( $i = $n_mesi - 1; $i >= 0; $i-- ) {
			$mesi[] = gmdate( 'Y-m', strtotime( "-$i month", $t ) );
		}
		$dal  = $mesi[0] . '-01 00:00:00';
		$oi   = $wpdb->prefix . 'woocommerce_order_items';
		$im   = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$sql  = array();
		if ( 'sito' !== $canale ) {
			// Ordini Amazon importati (gli annullati hanno lo stato wc-amz-annullato e restano fuori).
			$sql[] = $wpdb->prepare( "SELECT DATE_FORMAT(p.post_date,'%%Y-%%m') m, s.meta_value sku, SUM(q.meta_value) n, MAX(oi.order_item_name) nome FROM $oi oi JOIN {$wpdb->posts} p ON p.ID = oi.order_id AND p.post_status = 'wc-amazon' AND p.post_date >= %s JOIN $im s ON s.order_item_id = oi.order_item_id AND s.meta_key = 'SKU Amazon' JOIN $im q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty' GROUP BY 1, 2", $dal );
		}
		if ( 'amazon' !== $canale ) {
			// Ordini del sito: SKU del prodotto WooCommerce (variazione se c'è).
			$sql[] = $wpdb->prepare( "SELECT DATE_FORMAT(p.post_date,'%%Y-%%m') m, COALESCE(NULLIF(sv.meta_value,''), sp.meta_value) sku, SUM(q.meta_value) n, MAX(oi.order_item_name) nome FROM $oi oi JOIN {$wpdb->posts} p ON p.ID = oi.order_id AND p.post_type = 'shop_order' AND p.post_status IN ('wc-completed','wc-processing','wc-on-hold') AND p.post_date >= %s LEFT JOIN {$wpdb->postmeta} via ON via.post_id = p.ID AND via.meta_key = '_created_via' JOIN $im q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty' JOIN $im pr ON pr.order_item_id = oi.order_item_id AND pr.meta_key = '_product_id' LEFT JOIN $im va ON va.order_item_id = oi.order_item_id AND va.meta_key = '_variation_id' LEFT JOIN {$wpdb->postmeta} sp ON sp.post_id = pr.meta_value AND sp.meta_key = '_sku' LEFT JOIN {$wpdb->postmeta} sv ON sv.post_id = va.meta_value AND sv.meta_key = '_sku' WHERE oi.order_item_type = 'line_item' AND COALESCE(via.meta_value,'') <> 'amazon' GROUP BY 1, 2", $dal );
		}
		$art   = SSFA_Monitor::articoli();
		$righe = array();
		foreach ( $sql as $q ) {
			foreach ( $wpdb->get_results( $q ) as $r ) { // phpcs:ignore
				$sku = (string) $r->sku;
				list( , $testo ) = SSFA_Monitor::costo_di( $sku );
				$comp  = ( '' !== $testo && ! is_numeric( str_replace( ',', '.', $testo ) ) ) ? SSFA_Monitor::composizione( $testo ) : array();
				$senza = ! $comp;
				if ( $senza ) {
					$comp = array( '' !== $sku ? $sku : '(senza SKU)' => 1 );
				}
				foreach ( $comp as $cod => $qta ) {
					if ( 0 === strpos( $cod, 'SPED' ) || 0 === strpos( $cod, 'IMB' ) ) {
						continue; // spedizione e imballo non si ordinano al fornitore delle merci
					}
					if ( ! isset( $righe[ $cod ] ) ) {
						$righe[ $cod ] = array(
							'nome'  => $senza ? (string) $r->nome : (string) ( $art[ $cod ]['nome'] ?? $cod ),
							'mesi'  => array_fill_keys( $mesi, 0 ),
							'tot'   => 0,
							'da'    => array(),
							'senza' => $senza,
						);
					}
					$pezzi                        = (int) $r->n * $qta;
					$righe[ $cod ]['mesi'][ $r->m ] += $pezzi;
					$righe[ $cod ]['tot']         += $pezzi;
					$righe[ $cod ]['da'][ $sku ]   = ( $righe[ $cod ]['da'][ $sku ] ?? 0 ) + $pezzi;
				}
			}
		}
		// Prima gli articoli singoli, poi gli SKU senza composizione; dal più venduto.
		uasort( $righe, fn( $a, $b ) => $a['senza'] <=> $b['senza'] ?: $b['tot'] <=> $a['tot'] );
		return array(
			'mesi'  => $mesi,
			'righe' => $righe,
		);
	}

	/** Pagina "Riordino": pezzi venduti per mese di ogni articolo singolo, con media e file CSV per il fornitore. */
	public static function pagina_riordino() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$n      = (int) ( $_GET['mesi'] ?? 6 ); // phpcs:ignore
		$n      = in_array( $n, array( 3, 6, 12 ), true ) ? $n : 6;
		$canale = in_array( $_GET['canale'] ?? '', array( 'amazon', 'sito' ), true ) ? $_GET['canale'] : ''; // phpcs:ignore
		$q      = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ); // phpcs:ignore
		$d      = self::riordino( $n, $canale );
		$cur    = end( $d['mesi'] );
		$chiusi = count( $d['mesi'] ) - 1; // mesi completi (il corrente è in corso)
		$nomi   = array( '', 'gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic' );
		$etich  = fn( $m ) => $nomi[ (int) substr( $m, 5 ) ] . ' ' . substr( $m, 2, 2 );
		$righe  = array_filter( $d['righe'], fn( $r, $c ) => ! $q || false !== stripos( $c . ' ' . $r['nome'], $q ), ARRAY_FILTER_USE_BOTH );
		$base   = admin_url( 'admin.php?page=ssfa-riordino' );
		$link   = fn( $agg ) => esc_url( add_query_arg( array_merge( array( 'mesi' => $n, 'canale' => $canale, 'q' => $q ), $agg ), $base ) );

		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">📦 Riordino</h1> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Ordini AMZ</a> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=ssfa-costi' ) ) . '">Costi</a> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=ssfa-fatture' ) ) . '">Fatture acquisto</a>';
		echo self::stile(); // phpcs:ignore
		echo '<p class="ssfa-sotto" style="font-size:14px">Pezzi venduti ogni mese di ogni <strong>articolo singolo</strong>: kit e confezioni sono scomposti con la composizione scritta in Costi (es. «2x T40X30» conta 2 teglie 40x30). Contano gli ordini Amazon (FBA e spediti da te) e del sito, senza gli annullati. <strong>Media/mese</strong> e <strong>Per ' . esc_html( $n ) . ' mesi</strong> usano solo i mesi completi.</p>';
		echo '<div class="ssfa-schede">';
		foreach ( array( 3, 6, 12 ) as $m ) {
			printf( '<a href="%s" class="%s">Ultimi %d mesi</a>', $link( array( 'mesi' => $m ) ), $m === $n ? 'attiva' : '', $m ); // phpcs:ignore
		}
		echo '<span style="width:16px"></span>';
		foreach ( array( '' => 'Amazon + sito', 'amazon' => 'Solo Amazon', 'sito' => 'Solo sito' ) as $k => $nome ) {
			printf( '<a href="%s" class="%s">%s</a>', $link( array( 'canale' => $k ) ), $k === $canale ? 'attiva' : '', esc_html( $nome ) ); // phpcs:ignore
		}
		echo '</div>';
		printf(
			'<form method="get" class="ssfa-barra"><input type="hidden" name="page" value="ssfa-riordino"><input type="hidden" name="mesi" value="%d"><input type="hidden" name="canale" value="%s"><input type="search" name="q" value="%s" placeholder="Cerca codice o articolo (es. T40)"><button class="button button-primary">Cerca</button><a class="button" href="%s" style="margin-left:auto">⬇️ Scarica CSV (Excel)</a></form>',
			(int) $n,
			esc_attr( $canale ),
			esc_attr( $q ),
			esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssfa_riordino_csv', 'mesi' => $n, 'canale' => $canale, 'q' => $q ), admin_url( 'admin-post.php' ) ), 'ssfa_riordino' ) )
		);
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Codice</th><th>Articolo</th>';
		foreach ( $d['mesi'] as $m ) {
			printf( '<th class="num">%s%s</th>', esc_html( $etich( $m ) ), $m === $cur ? '<br><small>in corso</small>' : '' ); // phpcs:ignore
		}
		printf( '<th class="num">Totale</th><th class="num">Media/mese</th><th class="num" style="background:#f0f6fc">Per %d mesi</th></tr></thead><tbody>', (int) $n );
		$separato = false;
		foreach ( $righe as $cod => $r ) {
			if ( $r['senza'] && ! $separato ) {
				$separato = true;
				printf( '<tr><td colspan="%d" style="background:#fcf9e8"><strong>Prodotti senza composizione</strong> — scrivi in <a href="%s">Costi → Costi per prodotto</a> di quali articoli sono fatti (es. <code>2x T40X30</code>) per contarli sopra.</td></tr>', count( $d['mesi'] ) + 5, esc_url( admin_url( 'admin.php?page=ssfa-costi&tab=prodotti' ) ) );
			}
			$chiusi_tot = $r['tot'] - $r['mesi'][ $cur ];
			$media      = $chiusi ? $chiusi_tot / $chiusi : 0;
			arsort( $r['da'] );
			$da = implode( "\n", array_map( fn( $s, $p ) => "$s: $p", array_keys( $r['da'] ), $r['da'] ) );
			printf( '<tr><td><code title="%s">%s</code></td><td>%s</td>', esc_attr( "Venduti come:\n" . $da ), esc_html( $cod ), esc_html( mb_strimwidth( $r['nome'], 0, 60, '…' ) ) );
			foreach ( $d['mesi'] as $m ) {
				printf( '<td class="num"%s>%s</td>', $m === $cur ? ' style="color:#646970"' : '', $r['mesi'][ $m ] ? esc_html( number_format_i18n( $r['mesi'][ $m ] ) ) : '<span style="color:#c3c4c7">0</span>' ); // phpcs:ignore
			}
			printf( '<td class="num"><strong>%s</strong></td><td class="num">%s</td><td class="num" style="background:#f0f6fc"><strong>%s</strong></td></tr>', esc_html( number_format_i18n( $r['tot'] ) ), esc_html( number_format_i18n( $media, 1 ) ), esc_html( number_format_i18n( ceil( $media * $n ) ) ) );
		}
		if ( ! $righe ) {
			printf( '<tr><td colspan="%d">Nessuna vendita nel periodo.</td></tr>', count( $d['mesi'] ) + 5 );
		}
		echo '</tbody></table><p class="ssfa-sotto">Passa il mouse sul codice per vedere con quali prodotti è stato venduto. «Per ' . esc_html( $n ) . ' mesi» = media mensile × ' . esc_html( $n ) . ': quanti pezzi servono per coprire lo stesso periodo, da confrontare con la merce che hai in magazzino e da Amazon.</p></div>';
	}

	/** File CSV del riordino (si apre con Excel / Numbers), da mandare o incollare per il fornitore. */
	public static function csv_riordino() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_riordino' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$n      = (int) ( $_GET['mesi'] ?? 6 ); // phpcs:ignore
		$n      = in_array( $n, array( 3, 6, 12 ), true ) ? $n : 6;
		$canale = in_array( $_GET['canale'] ?? '', array( 'amazon', 'sito' ), true ) ? $_GET['canale'] : '';
		$q      = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
		$d      = self::riordino( $n, $canale );
		$cur    = end( $d['mesi'] );
		$chiusi = count( $d['mesi'] ) - 1;
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="riordino-' . current_time( 'Y-m-d' ) . '.csv"' );
		$f = fopen( 'php://output', 'w' );
		fwrite( $f, "\xEF\xBB\xBF" ); // BOM: Excel legge gli accenti
		fputcsv( $f, array_merge( array( 'Codice', 'Articolo' ), array_map( fn( $m ) => $m === $cur ? "$m (in corso)" : $m, $d['mesi'] ), array( 'Totale', 'Media/mese', "Per $n mesi" ) ), ';' );
		foreach ( $d['righe'] as $cod => $r ) {
			if ( $q && false === stripos( $cod . ' ' . $r['nome'], $q ) ) {
				continue;
			}
			$media = $chiusi ? ( $r['tot'] - $r['mesi'][ $cur ] ) / $chiusi : 0;
			fputcsv( $f, array_merge( array( $cod, $r['nome'] . ( $r['senza'] ? ' (senza composizione)' : '' ) ), array_values( $r['mesi'] ), array( $r['tot'], number_format( $media, 1, ',', '' ), ceil( $media * $n ) ) ), ';' );
		}
		fclose( $f );
		exit;
	}

	/** Scheda "Costi per prodotto": tutti gli SKU venduti su Amazon con il loro costo, modificabile. */
	private static function vista_costi() {
		global $wpdb;
		$q    = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ); // phpcs:ignore
		$righe = array();
		$sql  = "SELECT sku.meta_value sku, MAX(oi.order_item_name) nome, SUM(qt.meta_value) pezzi, COUNT(DISTINCT oi.order_id) ordini
			FROM {$wpdb->prefix}woocommerce_order_items oi
			JOIN {$wpdb->prefix}woocommerce_order_itemmeta sku ON sku.order_item_id = oi.order_item_id AND sku.meta_key = 'SKU Amazon'
			JOIN {$wpdb->prefix}woocommerce_order_itemmeta qt ON qt.order_item_id = oi.order_item_id AND qt.meta_key = '_qty'
			JOIN {$wpdb->posts} p ON p.ID = oi.order_id AND p.post_status IN ('wc-amazon','wc-amz-annullato')
			GROUP BY sku.meta_value";
		foreach ( $wpdb->get_results( $sql ) as $r ) { // phpcs:ignore
			$righe[ $r->sku ] = array( 'nome' => $r->nome, 'pezzi' => (int) $r->pezzi, 'ordini' => (int) $r->ordini );
		}
		foreach ( SSFA_Monitor::costi() as $sku => $t ) {
			if ( ! isset( $righe[ $sku ] ) ) {
				$righe[ $sku ] = array( 'nome' => '', 'pezzi' => 0, 'ordini' => 0 );
			}
		}
		foreach ( $righe as $sku => $r ) {
			list( $c, $testo, $manca ) = SSFA_Monitor::costo_di( $sku );
			$righe[ $sku ] += array( 'costo' => $c, 'testo' => $testo, 'manca' => $manca );
			if ( $q && false === stripos( $sku . ' ' . $r['nome'], $q ) ) {
				unset( $righe[ $sku ] );
			}
		}
		uasort( $righe, fn( $a, $b ) => ( null !== $a['costo'] ) <=> ( null !== $b['costo'] ) ?: $b['pezzi'] <=> $a['pezzi'] );
		$senza = count( array_filter( $righe, fn( $r ) => null === $r['costo'] ) );
		echo '<p class="ssfa-sotto">Il costo di acquisto di ogni prodotto venduto, <strong>senza IVA</strong>: un importo oppure la somma di articoli singoli (es. 2 teglie + 1 accessorio). Serve per l\'utile in Ordini Amazon e in Controlli. Modificarlo ricalcola tutte le vendite di quel prodotto. In alto i prodotti senza costo, dal più venduto.</p>';
		printf( '<form method="get" class="ssfa-barra"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="prodotti"><input type="search" name="q" value="%s" placeholder="Cerca SKU o prodotto"><button class="button button-primary">Cerca</button><span style="margin-left:auto">%s</span></form>', 'ssfa-costi', esc_attr( $q ), esc_html( sprintf( '%d prodotti, %d senza costo', count( $righe ), $senza ) ) );
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>SKU</th><th>Prodotto</th><th class="num">Pezzi venduti</th><th class="num">Ordini</th><th>Costo (composizione)</th><th class="num">Costo unitario <small>(senza IVA)</small></th><th class="num">Spedizione propria</th><th></th></tr></thead><tbody>';
		$sped_sku = (array) get_option( 'ssfa_sped_sku', array() );
		foreach ( $righe as $sku => $r ) {
			printf(
				'<tr><td><code>%s</code></td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td><a href="#" class="button button-small ssfa-costo-apri" data-sku="%s">%s</a></td></tr>',
				esc_html( $sku ),
				esc_html( mb_strimwidth( (string) $r['nome'], 0, 70, '…' ) ),
				esc_html( number_format_i18n( $r['pezzi'] ) ),
				esc_html( number_format_i18n( $r['ordini'] ) ),
				$r['testo'] ? esc_html( $r['testo'] ) . ( $r['manca'] ? ' <span style="color:#b32d2e">(manca il costo di: ' . esc_html( implode( ', ', $r['manca'] ) ) . ')</span>' : '' ) : '<span class="ssfa-pill giallo">senza costo</span>', // phpcs:ignore
				null === $r['costo'] ? '—' : '<strong>' . esc_html( number_format_i18n( $r['costo'], 2 ) . ' €' ) . '</strong>', // phpcs:ignore
				isset( $sped_sku[ $sku ] ) ? esc_html( number_format_i18n( $sped_sku[ $sku ], 2 ) . ' €' ) : '<span style="color:#8c8f94">media</span>', // phpcs:ignore
				esc_attr( $sku ),
				null === $r['costo'] ? 'Inserisci' : 'Modifica'
			);
		}
		echo '</tbody></table>';
		self::finestra_costo();
	}

	/** Dati per ordinare e filtrare tutti gli ordini, letti in blocco. */
	private static function info( $ids ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $ids, 1000 ) as $pezzo ) {
			$in = implode( ',', array_map( 'intval', $pezzo ) );
			foreach ( $wpdb->get_results( "SELECT ID, post_date, post_status FROM {$wpdb->posts} WHERE ID IN ($in)" ) as $r ) { // phpcs:ignore
				$out[ $r->ID ] = array(
					'data'     => $r->post_date,
					'status'   => $r->post_status,
					'az'       => '',
					'ordine'   => '',
					'totale'   => 0.0,
					'comm'     => null,
					'incasso'  => null,
					'log'      => 'Diretto',
					'dest'     => '',
					'tracking' => '',
					'rimb'     => 0.0,
					'prodotti' => '',
					'consegna' => '',
				);
			}
			$mappa = array( '_ssfa_amazon_id' => 'az', '_order_total' => 'totale', '_ssfa_commissioni' => 'comm', '_ssfa_incasso' => 'incasso', '_ssfa_logistica' => 'log', '_shipping_city' => 'dest', '_ssfa_tracking' => 'tracking', '_ssfa_consegna' => 'consegna' );
			foreach ( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('" . implode( "','", array_keys( $mappa ) ) . "')" ) as $r ) { // phpcs:ignore
				$k                       = $mappa[ $r->meta_key ];
				$out[ $r->post_id ][ $k ] = in_array( $k, array( 'totale', 'comm', 'incasso' ), true ) ? (float) $r->meta_value : $r->meta_value;
			}
			foreach ( $wpdb->get_results( "SELECT p.post_parent id, SUM(m.meta_value) s FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_refund_amount' WHERE p.post_type = 'shop_order_refund' AND p.post_parent IN ($in) GROUP BY p.post_parent" ) as $r ) { // phpcs:ignore
				$out[ $r->id ]['rimb'] = (float) $r->s;
			}
			foreach ( $wpdb->get_results( "SELECT oi.order_id id, GROUP_CONCAT(im.meta_value ORDER BY oi.order_item_id SEPARATOR ', ') s FROM {$wpdb->prefix}woocommerce_order_items oi JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id AND im.meta_key = 'SKU Amazon' WHERE oi.order_id IN ($in) GROUP BY oi.order_id" ) as $r ) { // phpcs:ignore
				$out[ $r->id ]['prodotti'] = (string) $r->s;
			}
		}
		foreach ( $out as $id => $r ) {
			$out[ $id ]['ordine'] = $r['az'];
			$out[ $id ]['log']    = 'FBA' === $r['log'] ? 'FBA' : 'Diretto';
			$out[ $id ]['comm']   = null === $r['comm'] ? -INF : $r['comm'];
			$out[ $id ]['incasso'] = null === $r['incasso'] ? -INF : $r['incasso'];
		}
		return $out;
	}

	/** Stato mostrato: array( etichetta, colore, chiave filtro ). */
	private static function stato_ordine( $r, $pacco ) {
		if ( in_array( $r['status'], array( 'wc-amz-annullato', 'wc-cancelled' ), true ) ) {
			return array( 'Annullato', 'grigio', 'annullato' );
		}
		if ( $r['rimb'] > 0 ) {
			return array( 'Rimborsato ' . number_format_i18n( $r['rimb'], 2 ) . ' €', 'rosso', 'rimborsato' );
		}
		// Stato del corriere: dal controllo degli ultimi giorni, altrimenti quello salvato sull'ordine.
		if ( 0 === strpos( (string) $r['consegna'], 'non tracciabile' ) ) {
			return array( 'Spedito (non più tracciabile)', 'grigio', 'spedito' );
		}
		if ( 0 === strpos( (string) $r['consegna'], 'non controllato' ) ) {
			return array( 'Spedito (' . strtok( (string) $r['tracking'], ' ' ) . ', non controllato)', 'grigio', 'spedito' );
		}
		if ( ! ( $pacco && ! empty( $pacco['stato'] ) ) && $r['consegna'] ) {
			$pacco = array( 'stato' => strtok( $r['consegna'], '|' ) );
		}
		if ( $pacco && ! empty( $pacco['stato'] ) ) {
			if ( 'consegnato' === $pacco['stato'] ) {
				return array( 'Consegnato', 'verde', 'consegnato' );
			}
			if ( in_array( $pacco['stato'], array( 'giacenza', 'problema', 'da ritirare al point', 'non trovato' ), true ) ) {
				return array( ucfirst( $pacco['stato'] ), 'rosso', 'problemi' );
			}
			return array( ucfirst( $pacco['stato'] ), 'blu', 'viaggio' );
		}
		if ( $r['tracking'] ) {
			return array( 'Spedito', 'blu', 'spedito' );
		}
		return 'FBA' === $r['log'] ? array( 'Gestito da Amazon', 'grigio', 'fba' ) : array( 'Da spedire', 'giallo', 'spedire' );
	}

	private static function opzioni( $voci, $scelta ) {
		$h = '';
		foreach ( $voci as $v => $n ) {
			$h .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $scelta, $v, false ), esc_html( $n ) );
		}
		return $h;
	}

	private static function box( $titolo, $valore, $nota, $extra = '', $forte = false ) {
		return sprintf( '<div class="ssfa-box%s"><div class="t">%s</div><div class="v">%s</div><div class="n">%s</div>%s</div>', $forte ? ' forte' : '', esc_html( $titolo ), esc_html( $valore ), esc_html( $nota ), $extra );
	}

	/** Date di inizio e fine di un periodo: 2026, 2026-S1, 2026-T3, 2026-07. */
	private static function intervallo( $per ) {
		$a = (int) substr( $per, 0, 4 );
		if ( 4 === strlen( $per ) ) {
			return array( "$a-01-01", "$a-12-31" );
		}
		$x = substr( $per, 5 );
		if ( 'S' === $x[0] ) {
			return '1' === $x[1] ? array( "$a-01-01", "$a-06-30" ) : array( "$a-07-01", "$a-12-31" );
		}
		if ( 'T' === $x[0] ) {
			$m = ( (int) $x[1] - 1 ) * 3 + 1;
			return array( sprintf( '%d-%02d-01', $a, $m ), gmdate( 'Y-m-t', strtotime( sprintf( '%d-%02d-01', $a, $m + 2 ) ) ) );
		}
		return array( "$a-$x-01", gmdate( 'Y-m-t', strtotime( "$a-$x-01" ) ) );
	}

	/** Periodo precedente dello stesso tipo (mese, trimestre, semestre, anno) o di uguale durata. */
	private static function precedente( $per, $dal, $al ) {
		$tipo = $per ? ( 4 === strlen( $per ) ? 12 : ( 'S' === $per[5] ? 6 : ( 'T' === $per[5] ? 3 : 1 ) ) ) : 0;
		if ( $tipo ) {
			$d = gmdate( 'Y-m-01', strtotime( "$dal -$tipo months" ) );
			$nomi = array( 1 => 'mese prima', 3 => 'trimestre prima', 6 => 'semestre prima', 12 => 'anno prima' );
			return array( $d, gmdate( 'Y-m-t', strtotime( $d . ' +' . ( $tipo - 1 ) . ' months' ) ), 12 === $tipo ? 'anno prima' : $nomi[ $tipo ] );
		}
		$giorni = ( strtotime( $al ) - strtotime( $dal ) ) / DAY_IN_SECONDS + 1;
		return array( gmdate( 'Y-m-d', strtotime( $dal ) - $giorni * DAY_IN_SECONDS ), gmdate( 'Y-m-d', strtotime( $dal ) - DAY_IN_SECONDS ), 'periodo prima' );
	}

	private static function anno_prima( $ymd ) {
		return ( (int) substr( $ymd, 0, 4 ) - 1 ) . substr( $ymd, 4 );
	}

	private static function somme_n( $f ) {
		$ids = self::ids( $f );
		return array( 'n' => count( $ids ) ) + self::somme( $ids );
	}

	/** Confronti in tabellina: periodo, valore di allora, variazione %. $costo = una crescita è negativa. */
	private static function confronti( $conf, $k, $attuale, $costo = false ) {
		if ( ! $conf ) {
			return '';
		}
		$h = '<div class="cmp-box">';
		foreach ( $conf as $c ) {
			$prima = (float) $c[1][ $k ];
			$val   = 'n' === $k ? number_format_i18n( $prima ) : number_format_i18n( $prima, 0 ) . ' €';
			if ( $prima <= 0 ) {
				$h .= '<div class="cmp"><span>' . esc_html( $c[0] ) . '</span><span class="p">—</span><span class="chip nd">n.d.</span></div>';
				continue;
			}
			$var   = ( (float) $attuale[ $k ] - $prima ) / $prima * 100;
			$buono = $costo ? $var <= 0 : $var >= 0;
			$h    .= sprintf( '<div class="cmp"><span>%s</span><span class="p">%s</span><span class="chip %s">%s%s%%</span></div>', esc_html( $c[0] ), esc_html( $val ), $buono ? 'su' : 'giu', $var >= 0 ? '+' : '−', esc_html( number_format_i18n( abs( $var ), 1 ) ) );
		}
		return $h . '</div>';
	}

	/** Stile condiviso dalle pagine del plugin (schede, riquadri numerici, etichette colorate). */
	public static function stile() {
		return '<style>
.ssfa-sotto{color:#646970;margin:4px 0 14px;max-width:900px}
.ssfa-schede{display:flex;gap:6px;margin:6px 0 12px;flex-wrap:wrap}
.ssfa-schede a{padding:7px 14px;border:1px solid #c3c4c7;border-radius:20px;background:#fff;text-decoration:none;color:#1d2327;font-weight:500}
.ssfa-schede a span{background:#f0f0f1;border-radius:10px;padding:1px 8px;margin-left:4px;font-size:12px;color:#50575e}
.ssfa-schede a.attiva{background:#2271b1;border-color:#2271b1;color:#fff}.ssfa-schede a.attiva span{background:rgba(255,255,255,.25);color:#fff}
.ssfa-barra{display:flex;gap:8px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dcdcde;padding:10px 12px;margin:0 0 14px}
.ssfa-barra input[type=search]{min-width:240px}
.ssfa-kpi{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:0 0 16px}
.ssfa-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px 16px;display:flex;flex-direction:column}
.ssfa-box.forte{border-color:#2271b1;box-shadow:inset 0 3px 0 #2271b1}
.ssfa-box .t{color:#50575e;font-size:13px;font-weight:600}
.ssfa-box .v{font-size:26px;font-weight:700;margin:6px 0 2px;color:#1d2327;line-height:1.1;white-space:nowrap}
.ssfa-box .n{color:#8c8f94;font-size:12px;min-height:16px}
.ssfa-box .det{font-size:12px;color:#50575e;margin-top:6px}.ssfa-box .det.avv{color:#8a6d00}
.ssfa-box .cmp-box{margin-top:auto;padding-top:8px;border-top:1px solid #f0f0f1}.ssfa-box .n+.cmp-box,.ssfa-box .det+.cmp-box{margin-top:auto}
.ssfa-box .cmp{display:grid;grid-template-columns:1fr auto auto;gap:8px;align-items:center;font-size:12px;color:#646970;padding:2px 0}
.ssfa-box .cmp span:first-child{white-space:nowrap}.ssfa-box .cmp .p{text-align:right;color:#8c8f94;white-space:nowrap}
.ssfa-box .chip{min-width:62px;text-align:center;border-radius:10px;padding:2px 7px;font-weight:600;white-space:nowrap}
.ssfa-box .chip.su{background:#e7f5ea;color:#00692a}.ssfa-box .chip.giu{background:#fcf0f1;color:#b32d2e}.ssfa-box .chip.nd{background:#f0f0f1;color:#8c8f94}
.ssfa-testa{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:0 0 10px;font-size:14px}
.ssfa-testa .conf{color:#646970;font-size:13px;display:flex;gap:4px 14px;flex-wrap:wrap}.ssfa-testa .conf b{font-weight:500;color:#1d2327}
.ssfa-tab td,.ssfa-tab th{vertical-align:middle}.ssfa-tab .num{text-align:right;white-space:nowrap}
.ssfa-tab .dashicons{font-size:16px;text-decoration:none;color:#8c8f94}
.ssfa-pill{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:500;white-space:nowrap;background:#f0f0f1;color:#50575e}
.ssfa-pill.verde{background:#e7f5ea;color:#00692a}.ssfa-pill.rosso{background:#fcf0f1;color:#b32d2e}.ssfa-pill.blu{background:#e9f2fa;color:#135e96}
.ssfa-pill.giallo{background:#fcf9e8;color:#8a6d00}.ssfa-pill.arancio{background:#fff1e6;color:#a34b00}.ssfa-pill.grigio{background:#f0f0f1;color:#646970}
.ssfa-pagine{display:flex;gap:10px;align-items:center;margin-top:12px}
.ssfa-tab tr.ssfa-grp td{background:#f6f7f7;border-top:1px solid #dcdcde;cursor:pointer}.ssfa-tab tr.ssfa-grp:hover td{background:#eef4fa}.ssfa-tab tr.ssfa-grp.aperto td{background:#e9f2fa}
.ssfa-tab tr.ssfa-grp.sotto td:first-child{padding-left:28px}.ssfa-tab tr.ssfa-grp.sotto td{background:#fafafa}
.ssfa-tab tr.ssfa-grp .fr{display:inline-block;width:14px;color:#2271b1}.ssfa-tab tr.ssfa-grp .sub{color:#8c8f94;font-size:12px}
.ssfa-thm{position:relative}.ssfa-thm .ssfa-menu-apri{color:#1d2327;text-decoration:none;white-space:nowrap}.ssfa-thm .ssfa-menu-apri.attivo{color:#2271b1;font-weight:600}
.ssfa-menu{display:none;position:absolute;top:100%;left:0;z-index:50;background:#fff;border:1px solid #c3c4c7;border-radius:6px;box-shadow:0 6px 20px rgba(0,0,0,.15);min-width:230px;padding:4px 0;text-align:left;font-weight:400}
.ssfa-thm.num .ssfa-menu{left:auto;right:0}
.ssfa-menu a{display:block;padding:6px 12px;color:#1d2327;text-decoration:none;white-space:nowrap}.ssfa-menu a:hover{background:#f0f6fc}.ssfa-menu a.sel{background:#2271b1;color:#fff}.ssfa-menu a.sel small{color:#fff}
.ssfa-menu hr{margin:4px 0;border:0;border-top:1px solid #dcdcde}
.ssfa-matita{text-decoration:none;font-size:12px;opacity:.35}.ssfa-tab tr:hover .ssfa-matita{opacity:1}
.ssfa-tab th a.ssfa-ordina{color:#1d2327;text-decoration:none;white-space:nowrap}.ssfa-tab th a.ssfa-ordina:hover{color:#2271b1}.ssfa-tab th a.attivo{color:#2271b1;font-weight:600}
.ssfa-periodi{display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin:0 0 10px}
.ssfa-periodi a{padding:4px 10px;border:1px solid #dcdcde;border-radius:4px;background:#fff;text-decoration:none;color:#1d2327;font-size:13px}
.ssfa-periodi a.attiva{background:#2271b1;border-color:#2271b1;color:#fff}.ssfa-periodi a.scelto{border-color:#2271b1;color:#2271b1;font-weight:600}
.ssfa-periodi a.tutto{border:0;background:none;color:#2271b1;text-decoration:underline}
.ssfa-periodi .lab{color:#646970;font-size:12px;margin:0 4px 0 2px}.ssfa-periodi .sep{width:1px;height:20px;background:#dcdcde;margin:0 6px}
</style>';
	}
}
