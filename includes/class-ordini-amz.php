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
		// Un rimborso totale di un ordine Amazon non lo sposta tra i "Rimborsati" del sito.
		add_filter( 'woocommerce_order_fully_refunded_status', array( __CLASS__, 'rimborsato' ), 10, 2 );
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
		add_menu_page( 'Ordini AMZ', 'Ordini AMZ', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'pagina' ), 'dashicons-amazon', 56 );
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
			$w[] = $wpdb->prepare( 'p.post_date <= %s', $f['al'] . ' 23:59:59' );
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
		);
		foreach ( array_chunk( $ids, 1000 ) as $pezzo ) {
			$in = implode( ',', array_map( 'intval', $pezzo ) );
			foreach ( $wpdb->get_results( "SELECT meta_key, SUM(meta_value) s FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('_order_total','_ssfa_incasso','_ssfa_commissioni') GROUP BY meta_key" ) as $r ) { // phpcs:ignore
				$out[ $r->meta_key ] += (float) $r->s;
			}
		}
		return $out;
	}

	/* ---------- Pagina ---------- */

	public static function pagina() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filtri di sola lettura.
		$f = array(
			'log' => in_array( $_GET['log'] ?? '', array( 'fba', 'diretto' ), true ) ? $_GET['log'] : '',
			'dal' => preg_match( '/^\d{4}-\d\d-\d\d$/', $_GET['dal'] ?? '' ) ? $_GET['dal'] : '',
			'al'  => preg_match( '/^\d{4}-\d\d-\d\d$/', $_GET['al'] ?? '' ) ? $_GET['al'] : '',
			'q'   => sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ),
		);
		$pg = max( 1, absint( $_GET['pg'] ?? 1 ) );
		// phpcs:enable
		$url  = fn( $agg ) => esc_url( add_query_arg( array_filter( array_merge( array( 'page' => self::SLUG ), $f, $agg ), 'strlen' ), admin_url( 'admin.php' ) ) );
		$ids  = self::ids( $f );
		$sum  = self::somme( $ids );
		$cont = array(
			''        => count( self::ids( array_merge( $f, array( 'log' => '' ) ) ) ),
			'diretto' => count( self::ids( array_merge( $f, array( 'log' => 'diretto' ) ) ) ),
			'fba'     => count( self::ids( array_merge( $f, array( 'log' => 'fba' ) ) ) ),
		);
		$eur  = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';

		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">Ordini Amazon</h1><p class="ssfa-sotto">Separati dagli ordini del sito, ma conteggiati in WooCommerce → Analisi. Incasso e commissioni sono quelli veri delle finanze Amazon.</p>';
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
		echo '</div>';
		printf(
			'<form method="get" class="ssfa-barra"><input type="hidden" name="page" value="%s"><input type="hidden" name="log" value="%s"><label>Dal <input type="date" name="dal" value="%s"></label><label>al <input type="date" name="al" value="%s"></label><input type="search" name="q" value="%s" placeholder="Numero ordine, SKU o prodotto"><button class="button button-primary">Filtra</button><a class="button" href="%s">Azzera</a></form>',
			esc_attr( self::SLUG ),
			esc_attr( $f['log'] ),
			esc_attr( $f['dal'] ),
			esc_attr( $f['al'] ),
			esc_attr( $f['q'] ),
			esc_url( admin_url( 'admin.php?page=' . self::SLUG . ( $f['log'] ? '&log=' . $f['log'] : '' ) ) )
		);
		echo '<div class="ssfa-kpi">';
		echo self::box( 'Ordini', number_format_i18n( count( $ids ) ), '' ); // phpcs:ignore
		echo self::box( 'Venduto (IVA incl.)', $eur( $sum['_order_total'] ), '' ); // phpcs:ignore
		echo self::box( 'Commissioni Amazon', $eur( $sum['_ssfa_commissioni'] ), $sum['_order_total'] > 0 ? number_format_i18n( $sum['_ssfa_commissioni'] / $sum['_order_total'] * 100, 1 ) . '% del venduto' : '' ); // phpcs:ignore
		echo self::box( 'Incasso netto', $eur( $sum['_ssfa_incasso'] ), 'accreditato da Amazon' ); // phpcs:ignore
		echo '</div>';
		$tot    = count( $ids );
		$pagine = max( 1, (int) ceil( $tot / self::PAG ) );
		$pg     = min( $pg, $pagine );
		$sped   = class_exists( 'SSFA_Spedizioni' ) ? SSFA_Spedizioni::dati()['pacchi'] : array();
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Data</th><th>Ordine Amazon</th><th>Prodotti</th><th class="num">Totale</th><th class="num">Commissioni</th><th class="num">Incasso</th><th>Logistica</th><th>Destinazione</th><th>Tracking</th><th>Stato</th></tr></thead><tbody>';
		if ( ! $ids ) {
			echo '<tr><td colspan="10"><em>Nessun ordine con questi filtri.</em></td></tr>';
		}
		foreach ( array_slice( $ids, ( $pg - 1 ) * self::PAG, self::PAG ) as $id ) {
			$o = wc_get_order( $id );
			if ( ! $o ) {
				continue;
			}
			$az   = (string) $o->get_meta( '_ssfa_amazon_id' );
			$prod = array();
			foreach ( $o->get_items() as $it ) {
				$prod[] = $it->get_quantity() . '× ' . ( $it->get_meta( 'SKU Amazon' ) ? $it->get_meta( 'SKU Amazon' ) : $it->get_name() );
			}
			$tr    = (string) $o->get_meta( '_ssfa_tracking' );
			$fba   = 'FBA' === $o->get_meta( '_ssfa_logistica' );
			$pacco = $sped[ 'a:' . $az ] ?? null;
			if ( in_array( $o->get_status(), array( 'amz-annullato', 'cancelled' ), true ) ) {
				$stato = array( 'Annullato', 'grigio' );
			} elseif ( $o->get_total_refunded() > 0 ) {
				$stato = array( 'Rimborsato ' . $eur( $o->get_total_refunded() ), 'rosso' );
			} elseif ( $pacco && ! empty( $pacco['stato'] ) ) {
				$stato = array( ucfirst( $pacco['stato'] ), 'consegnato' === $pacco['stato'] ? 'verde' : ( in_array( $pacco['stato'], array( 'giacenza', 'problema', 'da ritirare al point', 'non trovato' ), true ) ? 'rosso' : 'blu' ) );
			} else {
				$stato = $tr ? array( 'Spedito', 'blu' ) : ( $fba ? array( 'Gestito da Amazon', 'grigio' ) : array( 'Da spedire', 'giallo' ) );
			}
			$numero = preg_replace( '/^\S+\s+/', '', $tr );
			printf(
				'<tr><td>%s</td><td><a href="https://sellercentral.amazon.it/orders-v3/order/%s" target="_blank" class="ssfa-ord">%s</a> <a href="%s" title="Dettaglio ordine" class="dashicons dashicons-visibility"></a></td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num"><strong>%s</strong></td><td><span class="ssfa-pill %s">%s</span></td><td>%s</td><td>%s</td><td><span class="ssfa-pill %s">%s</span></td></tr>',
				esc_html( $o->get_date_created() ? $o->get_date_created()->date_i18n( 'd/m/Y H:i' ) : '' ),
				rawurlencode( $az ),
				esc_html( $az ),
				esc_url( $o->get_edit_order_url() ),
				esc_html( implode( ', ', $prod ) ),
				esc_html( $eur( $o->get_total() ) ),
				'' === (string) $o->get_meta( '_ssfa_commissioni' ) ? '—' : esc_html( $eur( $o->get_meta( '_ssfa_commissioni' ) ) ),
				'' === (string) $o->get_meta( '_ssfa_incasso' ) ? '—' : esc_html( $eur( $o->get_meta( '_ssfa_incasso' ) ) ),
				$fba ? 'arancio' : 'blu',
				$fba ? 'FBA' : 'Diretto',
				esc_html( trim( ucwords( strtolower( $o->get_shipping_city() ) ) . ' ' . $o->get_shipping_state() ) ),
				$tr ? '<a href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni&cerca=' . rawurlencode( $numero ) ) ) . '">' . esc_html( $tr ) . '</a>' : '—', // phpcs:ignore
				esc_attr( $stato[1] ),
				esc_html( $stato[0] )
			);
		}
		echo '</tbody></table>';
		if ( $pagine > 1 ) {
			echo '<div class="ssfa-pagine">';
			if ( $pg > 1 ) {
				printf( '<a class="button" href="%s">‹ Precedenti</a>', $url( array( 'pg' => $pg - 1 ) ) ); // phpcs:ignore
			}
			printf( '<span>Pagina %d di %d · %s ordini</span>', (int) $pg, (int) $pagine, esc_html( number_format_i18n( $tot ) ) );
			if ( $pg < $pagine ) {
				printf( '<a class="button" href="%s">Successivi ›</a>', $url( array( 'pg' => $pg + 1 ) ) ); // phpcs:ignore
			}
			echo '</div>';
		}
		echo '</div>';
	}

	private static function box( $titolo, $valore, $nota ) {
		return sprintf( '<div class="ssfa-box"><div class="t">%s</div><div class="v">%s</div><div class="n">%s</div></div>', esc_html( $titolo ), esc_html( $valore ), esc_html( $nota ) );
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
.ssfa-kpi{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px;margin:0 0 14px}
.ssfa-box{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:12px 14px}
.ssfa-box .t{color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:.03em}
.ssfa-box .v{font-size:22px;font-weight:600;margin-top:4px;color:#1d2327}
.ssfa-box .n{color:#8c8f94;font-size:12px;min-height:16px}
.ssfa-tab td,.ssfa-tab th{vertical-align:middle}.ssfa-tab .num{text-align:right;white-space:nowrap}
.ssfa-tab .dashicons{font-size:16px;text-decoration:none;color:#8c8f94}
.ssfa-pill{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:500;white-space:nowrap;background:#f0f0f1;color:#50575e}
.ssfa-pill.verde{background:#e7f5ea;color:#00692a}.ssfa-pill.rosso{background:#fcf0f1;color:#b32d2e}.ssfa-pill.blu{background:#e9f2fa;color:#135e96}
.ssfa-pill.giallo{background:#fcf9e8;color:#8a6d00}.ssfa-pill.arancio{background:#fff1e6;color:#a34b00}.ssfa-pill.grigio{background:#f0f0f1;color:#646970}
.ssfa-pagine{display:flex;gap:10px;align-items:center;margin-top:12px}
</style>';
	}
}
