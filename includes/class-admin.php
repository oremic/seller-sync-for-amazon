<?php
/**
 * Pagine di amministrazione: WooCommerce → Amazon Sync.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Admin {

	const SLUG = 'seller-sync-for-amazon';
	const CAP  = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		foreach ( array( 'save_settings', 'test', 'import', 'link', 'unlink', 'apply', 'clear_log', 'create' ) as $a ) {
			add_action( 'admin_post_ssfa_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
		add_action( 'wp_ajax_ssfa_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_ssfa_poll', array( __CLASS__, 'ajax_poll' ) );
		add_action( 'wp_ajax_ssfa_aplus', array( __CLASS__, 'ajax_aplus' ) );
		add_action( 'wp_ajax_ssfa_controlli', array( __CLASS__, 'ajax_controlli' ) );
		add_action( 'wp_ajax_ssfa_titolo', array( __CLASS__, 'ajax_titolo' ) );
		add_action( 'wp_ajax_ssfa_ignora', array( __CLASS__, 'ajax_ignora' ) );
		add_action( 'wp_ajax_ssfa_costo', array( __CLASS__, 'ajax_costo' ) );
		add_action( 'wp_ajax_ssfa_qta', array( __CLASS__, 'ajax_qta' ) );
		add_action( 'wp_ajax_ssfa_eol', array( __CLASS__, 'ajax_eol' ) );
		add_action( 'wp_ajax_ssfa_articoli', array( __CLASS__, 'ajax_articoli' ) );
		add_action( 'wp_ajax_ssfa_proponi', array( __CLASS__, 'ajax_proponi' ) );
		add_action( 'wp_ajax_ssfa_logistica', array( __CLASS__, 'ajax_logistica' ) );
		add_action( 'wp_ajax_ssfa_prezzo', array( __CLASS__, 'ajax_prezzo' ) );
		add_action( 'wp_ajax_ssfa_spedizioni', array( __CLASS__, 'ajax_spedizioni' ) );
		add_action( 'wp_ajax_ssfa_vendite', array( __CLASS__, 'ajax_vendite' ) );
		add_action( 'wp_ajax_ssfa_so_prova', array( __CLASS__, 'ajax_so_prova' ) );
		add_action( 'wp_ajax_ssfa_gls_prova', array( __CLASS__, 'ajax_gls_prova' ) );
		add_action( 'wp_ajax_ssfa_articolo_nuovo', array( __CLASS__, 'ajax_articolo_nuovo' ) );
		add_action( 'wp_ajax_ssfa_ss_prova', array( __CLASS__, 'ajax_ss_prova' ) );
		add_action( 'wp_ajax_ssfa_storico', array( __CLASS__, 'ajax_storico' ) );
		add_action( 'wp_ajax_ssfa_gls', array( __CLASS__, 'ajax_gls' ) );
		add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'product_save' ) );
	}

	public static function menu() {
		// Dentro il menu "Ordini AMZ" dello stesso plugin (se manca, sotto WooCommerce come prima).
		$padre = class_exists( 'SSFA_Ordini_Amz' ) ? SSFA_Ordini_Amz::SLUG : 'woocommerce';
		$hook  = add_submenu_page( $padre, 'Amazon Sync', '⚙️ Amazon Sync', self::CAP, self::SLUG, array( __CLASS__, 'page' ) );
		add_action(
			'admin_print_scripts-' . $hook,
			function () {
				wp_enqueue_script( 'ssfa-admin', SSFA_URL . 'assets/admin.js', array( 'jquery' ), SSFA_VERSION, true );
				wp_localize_script(
					'ssfa-admin',
					'SSFA',
					array(
						'ajax'  => admin_url( 'admin-ajax.php' ),
						'nonce' => wp_create_nonce( 'ssfa_ajax' ),
					)
				);
			}
		);
	}

	/* ---------- Utilità ---------- */

	private static function url( $tab = 'prodotti' ) {
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab );
	}

	private static function notice( $msg, $type = 'success', $link = '' ) {
		set_transient( 'ssfa_notice_' . get_current_user_id(), array( $msg, $type, $link ), 120 );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Permesso negato.' );
		}
		check_admin_referer( $action );
	}

	/** Id HTML della riga di uno SKU, per tornare esattamente lì. */
	private static function row_id( $sku ) {
		return 'r-' . substr( md5( $sku ), 0, 10 );
	}

	private static function back( $tab, $sku = '' ) {
		// Torna alla pagina di prima (con i filtri) se era Amazon Sync, sulla riga del prodotto.
		$ref = wp_get_referer();
		$url = $ref && false !== strpos( $ref, 'page=' . self::SLUG ) ? strtok( $ref, '#' ) : self::url( $tab );
		wp_safe_redirect( $url . ( '' !== $sku ? '#' . self::row_id( $sku ) : '' ) );
		exit;
	}

	private static function money( $v ) {
		return null === $v || '' === $v ? '—' : number_format_i18n( (float) $v, 2 ) . ' €';
	}

	/** Tabella dei costi degli articoli singoli (senza IVA), modificabile; usata nella pagina Costi. */
	public static function tabella_articoli() {
		$art = SSFA_Monitor::articoli();
		$uso = array();
		foreach ( SSFA_Monitor::costi() as $sku => $tx ) {
			foreach ( array_keys( SSFA_Monitor::composizione( is_numeric( str_replace( ',', '.', $tx ) ) ? '' : $tx ) ) as $cod ) {
				$uso[ $cod ] = ( $uso[ $cod ] ?? 0 ) + 1;
			}
		}
		echo '<p class="ssfa-sotto">I pezzi singoli che compri dal fornitore, con il costo <strong>senza IVA</strong>. Scrivi il costo una volta qui: tutti i prodotti che li contengono (singoli, confezioni, kit) si aggiornano. «Proponi composizioni» compila da solo il costo dei prodotti che non ce l\'hanno, leggendo misure e pezzi dal titolo.</p>';
		echo '<p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="search" id="ssfa-art-cerca" placeholder="Cerca codice o descrizione" style="width:260px"> <button type="button" class="button" id="ssfa-art-riga">+ Nuovo articolo</button> <button type="button" class="button button-primary" id="ssfa-art-salva">Salva costi</button> <span id="ssfa-art-esito"></span> <button type="button" class="button" id="ssfa-proponi" style="margin-left:auto">Proponi composizioni</button> <span id="ssfa-proponi-esito"></span></p>';
		echo '<table class="widefat striped" id="ssfa-articoli-tab" style="max-width:1100px"><thead><tr><th style="width:170px">Codice</th><th>Descrizione</th><th style="width:150px">Costo € <small>(senza IVA)</small></th><th style="width:90px" title="Peso del pezzo senza imballo">Peso kg</th><th style="width:110px" title="Scatola di spedizione in cm (LxPxH). Vuoto per le teglie: si usa la scatola standard 40x20, 40x34 o 60x40">Scatola cm</th><th style="width:100px">Usato in</th></tr></thead><tbody>';
		foreach ( $art + array( '' => array( 'nome' => '', 'costo' => null ) ) as $cod => $a ) {
			printf(
				'<tr><td><input class="ssfa-art-cod" value="%s" style="width:150px" placeholder="es. T40X30"></td><td><input class="ssfa-art-nome" value="%s" style="width:100%%" placeholder="es. Teglia ferro blu 40x30"></td><td><input class="ssfa-art-costo" type="text" inputmode="decimal" value="%s" style="width:110px" placeholder="€ senza IVA"></td><td><input class="ssfa-art-peso" type="text" inputmode="decimal" value="%s" style="width:70px;%s" placeholder="kg"%s></td><td><input class="ssfa-art-box" value="%s" style="width:95px;font-family:monospace;font-size:12px" placeholder="%s"></td><td>%s</td></tr>',
				esc_attr( $cod ),
				esc_attr( $a['nome'] ),
				esc_attr( null === $a['costo'] ? '' : $a['costo'] ),
				esc_attr( isset( $a['peso'] ) && null !== $a['peso'] ? $a['peso'] : '' ),
				! empty( $a['stima'] ) ? 'background:#fcf9e8' : '',
				! empty( $a['stima'] ) ? ' title="Peso stimato: scrivi quello vero"' : '',
				esc_attr( $a['box'] ?? '' ),
				preg_match( '/^[TA]\d+X\d+$/', (string) $cod ) ? 'teglia: auto' : 'LxPxH',
				$cod && isset( $uso[ $cod ] ) ? (int) $uso[ $cod ] . ( 1 === $uso[ $cod ] ? ' prodotto' : ' prodotti' ) : ''
			);
		}
		echo '</tbody></table>';
		?>
<script>
(function ($) {
	var nonce = <?php echo wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) ); ?>, cambiato = false;
	$('#ssfa-articoli-tab').on('input', 'input', function () { cambiato = true; $(this).css('background', '#fff8e5'); $('#ssfa-art-esito').text('Modifiche non salvate'); });
	$('#ssfa-art-cerca').on('input', function () {
		var q = this.value.toLowerCase();
		$('#ssfa-articoli-tab tbody tr').each(function () {
			var t = ($(this).find('.ssfa-art-cod').val() + ' ' + $(this).find('.ssfa-art-nome').val()).toLowerCase();
			$(this).toggle(!q || t.indexOf(q) > -1 || !$(this).find('.ssfa-art-cod').val());
		});
	});
	$('#ssfa-art-riga').on('click', function () {
		var $r = $('#ssfa-articoli-tab tbody tr:last').clone();
		$r.find('input').val('').css('background', ''); $r.find('td:last').text('');
		$('#ssfa-articoli-tab tbody').append($r); $r.find('.ssfa-art-cod').focus();
	});
	$('#ssfa-art-salva').on('click', function () {
		var righe = $('#ssfa-articoli-tab tbody tr').map(function () {
			return { codice: $(this).find('.ssfa-art-cod').val(), nome: $(this).find('.ssfa-art-nome').val(), costo: $(this).find('.ssfa-art-costo').val(), peso: $(this).find('.ssfa-art-peso').val(), box: $(this).find('.ssfa-art-box').val() };
		}).get();
		$('#ssfa-art-esito').text('Salvataggio…');
		$.post(ajaxurl, { action: 'ssfa_articoli', _ajax_nonce: nonce, righe: JSON.stringify(righe) }, function (r) {
			$('#ssfa-art-esito').text(r && r.success ? r.data + ' Ricarico…' : 'Errore');
			if (r && r.success) { cambiato = false; location.reload(); }
		});
	});
	$('#ssfa-proponi').on('click', function () {
		$('#ssfa-proponi-esito').text('…');
		$.post(ajaxurl, { action: 'ssfa_proponi', _ajax_nonce: nonce }, function (r) {
			$('#ssfa-proponi-esito').text(r && r.success ? r.data + ' Ricarico…' : 'Errore');
			if (r && r.success) { location.reload(); }
		});
	});
	$(window).on('beforeunload', function () { if (cambiato) { return 'Costi non salvati'; } });
})(jQuery);
</script>
		<?php
	}

	/* ---------- Pagina ---------- */

	public static function page() {
		$tab  = sanitize_key( $_GET['tab'] ?? 'prodotti' );
		$tabs = array(
			'prodotti'     => 'Prodotti Amazon',
			'solo-sito'    => 'Solo sul sito (' . count( self::solo_sito_items() ) . ')',
			'spedizioni'   => 'Spedizioni' . ( ( $np = count( SSFA_Spedizioni::gruppi()['problemi'] ) + count( SSFA_Spedizioni::gruppi()['ritardo'] ) ) ? ' (' . $np . ')' : '' ),
			'aplus'        => 'A+ Amazon',
			'controlli'    => 'Controlli' . ( ( $na = count( SSFA_Monitor::stato()['avvisi'] ) ) ? ' (' . $na . ')' : '' ),
			'costi'        => '💶 Costi',
			'impostazioni' => 'Impostazioni',
			'registro'     => 'Registro',
		);
		echo '<div class="wrap"><h1>Amazon Sync</h1>';
		$n = get_transient( 'ssfa_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'ssfa_notice_' . get_current_user_id() );
			$link = empty( $n[2] ) ? '' : sprintf( ' <a href="%s" target="_blank">Apri il prodotto</a>', esc_url( $n[2] ) );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s%s</p></div>', esc_attr( $n[1] ), esc_html( $n[0] ), $link ); // phpcs:ignore
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			$attiva = $tab === $k || ( 'crea' === $tab && 'solo-sito' === $k );
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( 'costi' === $k ? admin_url( 'admin.php?page=ssfa-costi' ) : self::url( $k ) ), $attiva ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'crea' === $tab ) {
			self::tab_create();
		} elseif ( 'solo-sito' === $tab ) {
			self::solo_sito();
		} elseif ( 'spedizioni' === $tab ) {
			SSFA_Spedizioni::scheda();
		} elseif ( 'aplus' === $tab ) {
			self::tab_aplus();
		} elseif ( 'controlli' === $tab ) {
			self::tab_controlli();
		} elseif ( 'impostazioni' === $tab ) {
			self::tab_settings();
		} elseif ( 'registro' === $tab ) {
			self::tab_log();
		} else {
			self::tab_products();
		}
		echo '</div>';
	}

	private static function tab_products() {
		$st   = SSFA_Sync::state();
		$plan = SSFA_Sync::plan();
		$s    = ssfa_settings();
		echo '<p style="margin-top:16px">';
		echo '<button type="button" class="button button-secondary" id="ssfa-refresh">Aggiorna elenco da Amazon</button> ';
		printf( '<span id="ssfa-status">%s</span>', esc_html( $st['message'] ? $st['message'] . ( $st['finished'] ? ' (' . $st['finished'] . ')' : '' ) : 'Elenco mai scaricato.' ) );
		echo '</p>';

		if ( ! $plan ) {
			echo '<p>Nessuna offerta Amazon in memoria. Compila le Impostazioni, poi premi «Aggiorna elenco da Amazon» (Amazon impiega da 1 a 15 minuti a preparare l\'elenco).</p>';
			return;
		}

		$todo = array_filter( $plan, fn( $p ) => in_array( $p['action'], array( 'to_site', 'to_amazon' ), true ) );
		printf(
			'<p>Prezzo base: <strong>%s</strong> · Ricarico sito: <strong>%s%%</strong> · Aggiornamento automatico dei prezzi: <strong>%s</strong></p>',
			'amazon' === $s['default_mode'] ? 'comanda Amazon' : 'comanda il sito',
			esc_html( $s['markup'] ),
			$s['auto_sync'] ? 'attivo' : 'spento (solo anteprima)'
		);

		$free = self::products_without_sku();
		// Filtri: testo (SKU o nome), stato, disponibilità, collegamento.
		$f = array(
			'cerca' => sanitize_text_field( wp_unslash( $_GET['cerca'] ?? '' ) ),
			'stato' => sanitize_key( $_GET['stato'] ?? 'attive' ),
			'disp'  => sanitize_key( $_GET['disp'] ?? '' ),
			'coll'  => sanitize_key( $_GET['coll'] ?? '' ),
			'gest'  => sanitize_key( $_GET['gest'] ?? '' ),
		);
		$sel = function ( $name, $opts ) use ( $f ) {
			$h = '<select name="' . esc_attr( $name ) . '">';
			foreach ( $opts as $v => $label ) {
				$h .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( $v ), selected( $f[ $name ], $v, false ), esc_html( $label ) );
			}
			return $h . '</select> ';
		};
		echo '<form method="get" style="margin:8px 0;display:flex;flex-wrap:wrap;gap:6px;align-items:center">';
		printf( '<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="prodotti">', esc_attr( self::SLUG ) );
		printf( '<input type="search" name="cerca" value="%s" placeholder="SKU o nome (es. NEG_)" style="width:220px"> ', esc_attr( $f['cerca'] ) );
		echo $sel( 'stato', array( 'attive' => 'Solo attive', 'inattive' => 'Solo inattive', 'tutte' => 'Attive e inattive' ) ); // phpcs:ignore
		echo $sel( 'disp', array( '' => 'Qualsiasi disponibilità', 'si' => 'Disponibili (qtà > 0)', 'no' => 'Esaurite (qtà 0)', 'fba' => 'Gestite da Amazon (FBA)' ) ); // phpcs:ignore
		echo $sel( 'gest', array( '' => 'Venditore e Amazon', 'venditore' => 'Gestite dal venditore', 'amazon' => 'Gestite da Amazon (FBA)' ) ); // phpcs:ignore
		echo $sel( 'coll', array( '' => 'Collegate e non', 'si' => 'Solo collegate', 'no' => 'Solo non collegate' ) ); // phpcs:ignore
		echo self::per_page_select(); // phpcs:ignore
		printf( '<button class="button">Filtra</button> <a href="%s">Azzera</a></form>', esc_url( self::url() ) );

		$totale = count( $plan );
		foreach ( $plan as $k => $r ) {
			$l   = $r['listing'];
			$st  = strtolower( $l['status'] );
			$fba = 0 === stripos( (string) $l['channel'], 'AMAZON' );
			$qty = (int) $l['qty'];
			$via = ( '' !== $f['cerca'] && false === mb_stripos( $k, $f['cerca'] ) && false === mb_stripos( $l['title'], $f['cerca'] ) )
				|| ( 'attive' === $f['stato'] && 'active' !== $st )
				|| ( 'inattive' === $f['stato'] && 'active' === $st )
				|| ( 'si' === $f['disp'] && ( $fba || $qty <= 0 ) )
				|| ( 'no' === $f['disp'] && ( $fba || $qty > 0 ) )
				|| ( 'fba' === $f['disp'] && ! $fba )
				|| ( 'venditore' === $f['gest'] && $fba )
				|| ( 'amazon' === $f['gest'] && ! $fba )
				|| ( 'si' === $f['coll'] && ! $r['pid'] )
				|| ( 'no' === $f['coll'] && $r['pid'] );
			if ( $via ) {
				unset( $plan[ $k ] );
			}
		}
		printf( '<p>Trovate <strong>%d</strong> offerte su %d.</p>', count( $plan ), (int) $totale );
		list( $plan, $nav ) = self::paginate( $plan );
		echo $nav; // phpcs:ignore
		// Riga appena modificata: spazio per la barra in alto ed evidenziazione.
		echo '<style>.widefat tr[id]{scroll-margin-top:80px}.widefat tr:target td{background:#fff3b0;transition:background 2s}</style>';
		echo '<table class="widefat striped"><thead><tr><th>SKU Amazon</th><th>Prodotto Amazon</th><th>Prezzo Amazon <small>(IVA incl.)</small></th><th>Prodotto sito</th><th>Prezzo sito <small>(IVA incl.)</small></th><th>Comanda</th><th>Cosa succederà</th><th>Azioni</th></tr></thead><tbody>';
		foreach ( $plan as $sku => $r ) {
			$l = $r['listing'];
			printf( '<tr id="%s">', esc_attr( self::row_id( $sku ) ) );
			printf( '<td><code>%s</code><br><small>%s</small></td>', esc_html( $sku ), esc_html( $l['asin'] ) );
			printf( '<td>%s<br><small>%s · %s</small></td>', esc_html( $l['title'] ), esc_html( $l['status'] ), esc_html( 0 === stripos( (string) $l['channel'], 'AMAZON' ) ? 'FBA (gestito da Amazon)' : 'qtà ' . $l['qty'] ) );
			printf( '<td>%s</td>', esc_html( self::money( $l['price'] ) ) );
			if ( $r['pid'] ) {
				printf( '<td><a href="%s">%s</a></td>', esc_url( get_edit_post_link( $r['pid'] ) ), esc_html( get_the_title( $r['pid'] ) ) );
				printf( '<td>%s</td>', esc_html( self::money( $r['site'] ) ) );
				printf( '<td>%s</td>', esc_html( array( 'amazon' => 'Amazon', 'site' => 'Sito', 'off' => 'Nessuno' )[ $r['mode'] ] ?? '' ) );
			} else {
				echo '<td colspan="3"><em>Non collegato</em></td>';
			}
			echo '<td>' . esc_html( self::describe( $r ) ) . '</td><td>';
			if ( ! $r['pid'] ) {
				self::form_start( 'import' );
				printf( '<input type="hidden" name="sku" value="%s"><button class="button button-small">Crea sul sito</button></form>', esc_attr( $sku ) );
				if ( $free ) {
					self::form_start( 'link', 'margin-top:4px' );
					$best = self::best_match( $l['title'], $free );
					printf( '<input type="hidden" name="sku" value="%s"><select name="pid" style="width:320px;max-width:100%%"><option value="">Collega a…</option>', esc_attr( $sku ) );
					foreach ( $free as $id => $name ) {
						printf( '<option value="%d" %s>%s</option>', (int) $id, selected( $best, $id, false ), esc_html( $name ) );
					}
					echo '</select> <button class="button button-small">Collega</button></form>';
				}
			} else {
				self::form_start( 'unlink' );
				printf( '<input type="hidden" name="pid" value="%d"><button class="button button-small" onclick="return confirm(\'Scollegare questo prodotto da Amazon? (il suo SKU sul sito verrà svuotato)\')">Scollega</button></form>', (int) $r['pid'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo $nav; // phpcs:ignore

		$stock = SSFA_Sync::stock_plan();
		if ( $todo || $stock ) {
			self::form_start( 'apply', 'margin-top:16px' );
			$txt = sprintf( 'Applica ora: %d prezzi, %d quantità', count( $todo ), count( $stock ) );
			printf( '<button class="button button-primary" onclick="return confirm(\'%s?\')">%s</button></form>', esc_js( $txt ), esc_html( $txt ) );
			if ( $stock ) {
				echo '<details style="margin-top:8px"><summary>Quantità che cambieranno (' . count( $stock ) . ')</summary><ul style="list-style:disc;margin-left:20px">';
				foreach ( $stock as $sku => $c ) {
					printf( '<li><code>%s</code> %s: %s → %s</li>', esc_html( $sku ), esc_html( get_the_title( $c['pid'] ) ), esc_html( $c['prima'] ), esc_html( $c['dopo'] ) );
				}
				echo '</ul></details>';
			}
		} else {
			echo '<p style="margin-top:16px"><strong>Prezzi e quantità dei prodotti collegati sono allineati.</strong></p>';
		}
	}

	/* ---------- A+ ---------- */

	private static function tab_aplus() {
		$prod  = SSFA_Aplus::prodotti();
		$stato = SSFA_Aplus::stato();
		$esiti = get_option( 'ssfa_aplus_esiti', array() );
		$vedi  = sanitize_text_field( wp_unslash( $_GET['asin'] ?? '' ) );
		echo '<p style="margin-top:16px">Contenuti A+ generati per ogni prodotto con foto e testi del sito (personalizzabili dal profilo del negozio). ';
		echo '<strong>Verifica</strong> = Amazon controlla senza pubblicare. <strong>Invia</strong> = l\'A+ va in revisione da Amazon (di solito 1–7 giorni) e poi sostituisce quello attuale.</p>';
		if ( $vedi && isset( $prod[ $vedi ] ) ) {
			printf( '<h2>Anteprima: %s <a class="button" href="%s">Chiudi</a></h2>', esc_html( get_the_title( $prod[ $vedi ]['pid'] ) ), esc_url( self::url( 'aplus' ) ) );
			echo SSFA_Aplus::anteprima( $vedi ); // phpcs:ignore
			return;
		}
		$diff   = get_option( 'ssfa_aplus_diff', array() );
		$uguali = count( array_filter( array_intersect_key( $diff, $prod ), fn( $d ) => $d['uguale'] ) );
		$da_fare = count( array_filter( array_intersect_key( $diff, $prod ), fn( $d ) => ! $d['uguale'] ) );
		printf( '<p style="font-size:14px">Confronto con Amazon: <strong style="color:#007017">%d uguali al sito</strong> (niente da inviare), <strong style="color:%s">%d con differenze</strong>, %d non ancora confrontati.</p>', $uguali, $da_fare ? '#b32d2e' : '#007017', $da_fare, count( $prod ) - $uguali - $da_fare );
		echo '<p><button class="button button-primary" id="ssfa-aplus-confronta-tutti">Confronta tutti con Amazon</button> <button class="button" id="ssfa-aplus-verifica-tutti">Verifica quelli con differenze</button> <button class="button" id="ssfa-aplus-invia-tutti">Invia quelli con differenze e verificati</button> <span id="ssfa-aplus-stato"></span></p>';
		echo '<table class="widefat striped"><thead><tr><th>Prodotto</th><th>ASIN</th><th>A+ attuale su Amazon</th><th style="width:34%">Confronto con il sito</th><th>Ultima verifica / invio</th><th>Azioni</th></tr></thead><tbody>';
		foreach ( $prod as $asin => $x ) {
			$att = isset( $stato[ $asin ] ) ? implode( ', ', array_map( fn( $d ) => $d['nome'] . ' (' . $d['stato'] . ')', $stato[ $asin ] ) ) : '<em>nessuno</em>';
			$e   = $esiti[ $asin ] ?? null;
			$es  = $e ? ( ! empty( $e['inviato'] ) ? '📤 Inviato ' . esc_html( $e['tempo'] ) : ( $e['ok'] ? '✅ Verifica ok' : '❌ ' . esc_html( $e['msg'] ) ) ) : '';
			$d   = $diff[ $asin ] ?? null;
			printf(
				'<tr data-asin="%1$s" data-ok="%6$s" data-diverso="%8$s"><td>%2$s</td><td><code>%1$s</code></td><td>%3$s</td><td class="ssfa-diff">%7$s</td><td class="ssfa-esito">%4$s</td><td><a class="button button-small" href="%5$s">Anteprima</a> <button class="button button-small ssfa-aplus-op" data-op="confronta">Confronta</button> <button class="button button-small ssfa-aplus-op" data-op="verifica">Verifica</button> <button class="button button-small ssfa-aplus-op" data-op="invia"%9$s>Invia</button></td></tr>',
				esc_attr( $asin ),
				esc_html( get_the_title( $x['pid'] ) ),
				wp_kses_post( $att ),
				$es, // phpcs:ignore -- già sanificato sopra.
				esc_url( add_query_arg( 'asin', $asin, self::url( 'aplus' ) ) ),
				$e && $e['ok'] && empty( $e['inviato'] ) ? '1' : '0',
				self::diff_html( $d ), // phpcs:ignore -- sanificato in diff_html.
				$d && $d['uguale'] ? '0' : '1',
				$d && $d['uguale'] ? ' disabled title="Uguale a quello già su Amazon: niente da inviare"' : ''
			);
		}
		echo '</tbody></table>';
	}

	/** Cella «Confronto con il sito» della scheda A+. */
	public static function diff_html( $d ) {
		if ( ! $d ) {
			return '<em>non ancora confrontato</em>';
		}
		if ( $d['uguale'] ) {
			return '✅ Uguale a quello su Amazon, niente da inviare<br><small>' . esc_html( $d['tempo'] ) . '</small>';
		}
		$li = implode( '', array_map( fn( $x ) => '<li>' . esc_html( $x ) . '</li>', $d['differenze'] ) );
		return sprintf( '<details><summary>⚠️ %d differenz%s</summary><ul style="margin:4px 0 0 16px;list-style:disc;font-size:12px">%s</ul></details><small>%s</small>', count( $d['differenze'] ), 1 === count( $d['differenze'] ) ? 'a' : 'e', $li, esc_html( $d['tempo'] ) );
	}

	public static function ajax_aplus() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
		@set_time_limit( 180 );
		$asin  = sanitize_text_field( wp_unslash( $_POST['asin'] ?? '' ) );
		$op    = in_array( $_POST['op'] ?? '', array( 'invia', 'confronta' ), true ) ? $_POST['op'] : 'verifica'; // phpcs:ignore
		if ( 'confronta' === $op ) {
			$r = SSFA_Aplus::confronta( $asin );
			is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( array( 'html' => self::diff_html( $r ), 'uguale' => $r['uguale'] ) );
		}
		$esiti = get_option( 'ssfa_aplus_esiti', array() );
		if ( 'invia' === $op ) {
			$r = SSFA_Aplus::invia( $asin );
			if ( is_wp_error( $r ) ) {
				$esiti[ $asin ] = array( 'ok' => false, 'msg' => $r->get_error_message(), 'tempo' => current_time( 'mysql' ) );
			} else {
				$esiti[ $asin ] = array( 'ok' => true, 'msg' => 'Inviato', 'inviato' => $r, 'tempo' => current_time( 'mysql' ) );
			}
		} else {
			$r = SSFA_Aplus::verifica( $asin );
			if ( is_wp_error( $r ) ) {
				$esiti[ $asin ] = array( 'ok' => false, 'msg' => $r->get_error_message(), 'tempo' => current_time( 'mysql' ) );
			} else {
				$msg            = $r['ok'] ? 'Valido' : implode( ' | ', array_map( fn( $e ) => $e['message'] ?? '', $r['errori'] ) );
				$esiti[ $asin ] = array( 'ok' => $r['ok'], 'msg' => $msg, 'tempo' => current_time( 'mysql' ) );
			}
		}
		update_option( 'ssfa_aplus_esiti', $esiti, false );
		wp_send_json_success( $esiti[ $asin ] );
	}

	/* ---------- Paginazione ---------- */

	/** Prodotti per pagina scelti dall'utente (0 = tutti), ricordati per le prossime volte. */
	private static function per_page() {
		$ok = array( 10, 25, 50, 100, 0 );
		if ( isset( $_GET['n'] ) && in_array( (int) $_GET['n'], $ok, true ) ) {
			update_user_meta( get_current_user_id(), 'ssfa_per_page', (int) $_GET['n'] );
			return (int) $_GET['n'];
		}
		$v = get_user_meta( get_current_user_id(), 'ssfa_per_page', true );
		return '' === $v ? 25 : (int) $v;
	}

	private static function per_page_select() {
		$cur = self::per_page();
		$h   = '<label>Mostra <select name="n">';
		foreach ( array( 10, 25, 50, 100, 0 ) as $v ) {
			$h .= sprintf( '<option value="%d" %s>%s</option>', $v, selected( $cur, $v, false ), $v ? $v : 'tutti' );
		}
		return $h . '</select> per pagina</label> ';
	}

	/** Restituisce array( righe della pagina corrente, html navigazione ). */
	private static function paginate( $items ) {
		$per = self::per_page();
		$tot = count( $items );
		if ( ! $per || $tot <= $per ) {
			return array( $items, '' );
		}
		$pagine = (int) ceil( $tot / $per );
		$pg     = min( $pagine, max( 1, absint( $_GET['pg'] ?? 1 ) ) );
		$nav    = '<div class="tablenav"><div class="tablenav-pages" style="margin:8px 0">';
		$nav   .= sprintf( '<span class="displaying-num">Pagina %d di %d</span> ', $pg, $pagine );
		for ( $i = 1; $i <= $pagine; $i++ ) {
			$nav .= $i === $pg
				? sprintf( '<span class="button button-primary" style="margin:0 2px">%d</span>', $i )
				: sprintf( '<a class="button" style="margin:0 2px" href="%s">%d</a>', esc_url( add_query_arg( 'pg', $i ) ), $i );
		}
		$nav .= '</div></div>';
		return array( array_slice( $items, ( $pg - 1 ) * $per, $per, true ), $nav );
	}

	/** Prodotti pubblicati sul sito senza un'offerta Amazon collegata. */
	private static function solo_sito_items() {
		$listings = get_option( 'ssfa_listings', array() );
		$righe    = array();
		foreach ( wc_get_products( array( 'limit' => -1, 'status' => 'publish', 'type' => array( 'simple' ) ) ) as $p ) {
			$sku = $p->get_sku( 'edit' );
			if ( '' === $sku || ! isset( $listings[ $sku ] ) ) {
				$righe[] = $p;
			}
		}
		return $righe;
	}

	/** Scheda "Solo sul sito": prodotti da poter creare su Amazon. */
	private static function solo_sito() {
		$righe = self::solo_sito_items();
		echo '<p style="margin-top:16px">Prodotti pubblicati sul sito che non hanno un\'offerta Amazon collegata. Con <strong>Crea su Amazon</strong> prepari la scheda, la fai verificare ad Amazon e poi la pubblichi.</p>';
		if ( ! $righe ) {
			echo '<p><strong>Tutti i prodotti pubblicati sono collegati ad Amazon.</strong></p>';
			return;
		}
		printf( '<form method="get" style="margin:8px 0"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="solo-sito">%s<button class="button">Applica</button></form>', esc_attr( self::SLUG ), self::per_page_select() ); // phpcs:ignore
		list( $righe, $nav ) = self::paginate( $righe );
		echo $nav; // phpcs:ignore
		echo '<table class="widefat striped"><thead><tr><th>Prodotto sito</th><th>SKU sito</th><th>Prezzo <small>(IVA incl.)</small></th><th>Disponibilità</th><th></th></tr></thead><tbody>';
		foreach ( $righe as $p ) {
			printf(
				'<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td><a class="button button-small" href="%s">Crea su Amazon</a></td></tr>',
				esc_url( get_edit_post_link( $p->get_id() ) ),
				esc_html( $p->get_name() ),
				esc_html( $p->get_sku() ? $p->get_sku() : '—' ),
				esc_html( self::money( $p->get_regular_price() ) ),
				esc_html( $p->is_in_stock() ? 'disponibile' : 'esaurito' ),
				esc_url( add_query_arg( 'pid', $p->get_id(), self::url( 'crea' ) ) )
			);
		}
		echo '</tbody></table>';
		echo $nav; // phpcs:ignore
	}

	/** Modulo "Crea su Amazon". */
	private static function tab_create() {
		$pid = absint( $_GET['pid'] ?? 0 );
		$d   = SSFA_Creator::defaults( $pid );
		if ( ! $d ) {
			echo '<p>Prodotto non trovato.</p>';
			return;
		}
		$res = get_transient( 'ssfa_crea_' . get_current_user_id() );
		if ( $res && (int) $res['pid'] === $pid ) {
			delete_transient( 'ssfa_crea_' . get_current_user_id() );
			$d = array_merge( $d, $res['in'] );
		} else {
			$res = null;
		}
		printf( '<p style="margin-top:16px"><a href="%s">← Torna a «Solo sul sito»</a></p>', esc_url( self::url( 'solo-sito' ) ) );
		printf( '<h2>Crea su Amazon: %s</h2>', esc_html( get_the_title( $pid ) ) );

		if ( $res ) {
			$r = $res['r'];
			if ( is_wp_error( $r ) ) {
				printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $r->get_error_message() ) );
			} else {
				$cls = $r['ok'] ? 'notice-success' : 'notice-error';
				$msg = $res['preview']
					? ( $r['ok'] ? 'Verifica superata: Amazon accetterebbe la scheda. Ora puoi pubblicarla.' : 'Amazon ha trovato dei problemi: correggili e riprova la verifica.' )
					: ( $r['ok'] ? 'Inviato ad Amazon! La pubblicazione richiede da qualche minuto a qualche ora. Il prodotto del sito è già collegato.' : 'Amazon non ha accettato la scheda.' );
				printf( '<div class="notice %s inline"><p><strong>%s</strong><br>%s · stato Amazon: %s</p>', esc_attr( $cls ), esc_html( $msg ), esc_html( $r['modo'] ), esc_html( $r['stato'] ) );
				if ( $r['issues'] ) {
					echo '<ul style="list-style:disc;margin-left:20px">';
					foreach ( $r['issues'] as $is ) {
						$campi = isset( $is['attributeNames'] ) ? ' [' . implode( ', ', (array) $is['attributeNames'] ) . ']' : '';
						printf( '<li><strong>%s</strong> %s%s</li>', esc_html( $is['severity'] ?? '' ), esc_html( $is['message'] ?? '' ), esc_html( $campi ) );
					}
					echo '</ul>';
				}
				echo '</div>';
			}
		}

		$trovato = $d['ean'] ? SSFA_Creator::trova_ean( $d['ean'] ) : null;
		if ( $trovato ) {
			printf( '<div class="notice notice-info inline"><p>Questo EAN esiste già su Amazon: <strong>%s</strong> (ASIN %s). Verrà creata solo la <strong>tua offerta</strong> su quel prodotto.</p></div>', esc_html( $trovato['titolo'] ), esc_html( $trovato['asin'] ) );
		} else {
			echo '<div class="notice notice-info inline"><p>EAN non trovato su Amazon: verrà creato un <strong>nuovo prodotto</strong>. Marca, materiale, categoria e altri dati tecnici vengono copiati dalla scheda modello; titolo, descrizioni, foto, EAN, prezzo, pezzi e misure dal sito.</p></div>';
		}

		self::form_start( 'create' );
		printf( '<input type="hidden" name="pid" value="%d">', (int) $pid );
		echo '<table class="form-table">';
		self::row( 'SKU su Amazon', sprintf( '<input name="sku" class="regular-text" value="%s" required><p class="description">Codice che avrà l\'offerta su Amazon; diventa anche lo SKU del prodotto sul sito (collegamento).</p>', esc_attr( $d['sku'] ) ) );
		self::row( 'Titolo', sprintf( '<input name="titolo" class="large-text" value="%s" maxlength="200">', esc_attr( $d['titolo'] ) ) );
		self::row( 'EAN', sprintf( '<input name="ean" class="regular-text" value="%s"><p class="description">Senza EAN Amazon di solito rifiuta i prodotti nuovi (serve un\'esenzione GTIN).</p>', esc_attr( $d['ean'] ) ) );
		if ( ! $trovato ) {
			self::row( 'Marca', sprintf( '<input name="marca" class="regular-text" value="%s">', esc_attr( $d['marca'] ) ) );
			self::row( 'Produttore', sprintf( '<input name="produttore" class="regular-text" value="%s">', esc_attr( $d['produttore'] ) ) );
			self::row( 'Materiale', sprintf( '<input name="materiale" class="regular-text" value="%s"><p class="description">Es. Ferro, Alluminio, Acciaio inox.</p>', esc_attr( $d['materiale'] ) ) );
			self::row( 'Paese di origine', sprintf( '<input name="origine" value="%s" maxlength="2" style="width:60px"><p class="description">Codice a 2 lettere: IT Italia, CN Cina, DE Germania…</p>', esc_attr( $d['origine'] ) ) );
		}
		self::row( 'Numero di modello', sprintf( '<input name="modelnum" class="regular-text" value="%s" placeholder="se vuoto si usa lo SKU">', esc_attr( $d['modelnum'] ) ) );
		if ( ! $trovato ) {
			self::row( 'Punti elenco (uno per riga, max 5)', sprintf( '<textarea name="punti" rows="6" class="large-text">%s</textarea><p class="description">Proposti dalla descrizione breve del sito o in automatico: correggili se serve.</p>', esc_textarea( $d['punti'] ) ) );
		}
		self::row( 'Prezzo Amazon (IVA incl.)', sprintf( '<input name="prezzo" type="number" step="0.01" value="%s" style="width:110px"> €', esc_attr( $d['prezzo'] ) ) );
		self::row( 'Quantità disponibile', sprintf( '<input name="quantita" type="number" min="0" value="%d" style="width:90px">', (int) $d['quantita'] ) );
		self::row( 'Numero di pezzi', sprintf( '<input name="pezzi" type="number" min="1" value="%d" style="width:90px">', (int) $d['pezzi'] ) );
		self::row(
			'Misure singola teglia (cm)',
			sprintf(
				'<input name="lunghezza" value="%s" style="width:70px"> × <input name="larghezza" value="%s" style="width:70px"> × <input name="altezza" value="%s" style="width:70px">',
				esc_attr( $d['lunghezza'] ),
				esc_attr( $d['larghezza'] ),
				esc_attr( $d['altezza'] )
			)
		);
		$pr   = wc_get_product( $pid );
		$fx   = $pr ? array_values( array_unique( array_filter( array_merge( array( $pr->get_image_id() ), $pr->get_gallery_image_ids() ) ) ) ) : array();
		$foto = '';
		foreach ( $fx as $att ) {
			$foto .= sprintf( '<label style="display:inline-block;margin:0 8px 8px 0;text-align:center"><img src="%s" style="width:90px;height:90px;object-fit:contain;background:#fff;border:1px solid #ccc;display:block"><input type="radio" name="foto" value="%d" %s></label>', esc_url( wp_get_attachment_image_url( $att, 'thumbnail' ) ), (int) $att, checked( (int) $d['foto'], (int) $att, false ) );
		}
		if ( $foto ) {
			self::row( 'Foto principale Amazon', $foto . '<p class="description">Amazon la vuole su <strong>fondo bianco, senza scritte, loghi o grafiche</strong>, altrimenti nasconde il prodotto dalle ricerche. Le altre foto vanno come secondarie (lì scritte e loghi sono ammessi).</p>' );
		}
		self::row( 'Peso (kg)', sprintf( '<input name="peso" value="%s" style="width:90px"><p class="description">Lascia vuoto per usare quello della scheda modello.</p>', esc_attr( $d['peso'] ) ) );
		if ( ! $trovato ) {
			$sel = '<select name="modello" style="max-width:100%">';
			foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
				if ( 'active' === strtolower( $l['status'] ) ) {
					$sel .= sprintf( '<option value="%s" %s>%s — %s</option>', esc_attr( $sku ), selected( $d['modello'], $sku, false ), esc_html( $sku ), esc_html( mb_substr( $l['title'], 0, 90 ) ) );
				}
			}
			self::row( 'Scheda modello', $sel . '</select><p class="description">Una tua scheda Amazon simile (stesso materiale e tipo): da qui si copiano marca, categoria e dati tecnici.</p>' );
		}
		echo '</table>';
		echo '<p><button class="button button-secondary" name="invio" value="verifica">Verifica con Amazon (non pubblica)</button> ';
		echo '<button class="button button-primary" name="invio" value="pubblica" onclick="return confirm(\'Pubblicare davvero questo prodotto su Amazon?\')">Pubblica su Amazon</button></p></form>';
	}

	private static function describe( $r ) {
		switch ( $r['action'] ) {
			case 'to_site':
				return 'Sito: ' . self::money( $r['site'] ) . ' → ' . self::money( $r['target'] );
			case 'to_amazon':
				return 'Amazon: ' . self::money( $r['listing']['price'] ) . ' → ' . self::money( $r['target'] );
			case 'none':
				return 'Allineato ✓';
			case 'skip':
				return $r['note'];
			default:
				return 'Crea il prodotto o collegane uno esistente';
		}
	}

	private static function form_start( $action, $style = '' ) {
		printf( '<form method="post" action="%s" style="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $style ) );
		printf( '<input type="hidden" name="action" value="ssfa_%s">', esc_attr( $action ) );
		wp_nonce_field( 'ssfa_' . $action );
	}

	/** Prodotto del sito con il nome più simile al titolo Amazon (solo suggerimento). */
	private static function best_match( $title, $free ) {
		$t    = mb_strtolower( $title );
		$best = 0;
		$max  = 55; // somiglianza minima in %
		foreach ( $free as $id => $name ) {
			similar_text( $t, mb_strtolower( $name ), $pct );
			if ( $pct > $max ) {
				$max  = $pct;
				$best = $id;
			}
		}
		return $best;
	}

	private static function products_without_sku() {
		$out = array();
		$ids = wc_get_products(
			array(
				'limit'  => 200,
				'status' => array( 'publish', 'draft', 'private', 'pending' ),
				'type'   => array( 'simple', 'variable' ),
				'return' => 'objects',
			)
		);
		foreach ( $ids as $p ) {
			if ( '' === $p->get_sku( 'edit' ) ) {
				$out[ $p->get_id() ] = $p->get_name();
			}
		}
		return $out;
	}

	private static function tab_settings() {
		$s = ssfa_settings();
		self::form_start( 'save_settings' );
		echo '<table class="form-table">';
		self::row( 'Client ID (LWA)', sprintf( '<input name="client_id" class="regular-text" value="%s" autocomplete="off">', esc_attr( $s['client_id'] ) ) );
		self::row( 'Client Secret (LWA)', '<input name="client_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="' . ( $s['client_secret'] ? '•••••••• salvato — lascia vuoto per non cambiarlo' : '' ) . '">' );
		self::row( 'Refresh Token', '<input name="refresh_token" type="password" class="regular-text" autocomplete="new-password" placeholder="' . ( $s['refresh_token'] ? '•••••••• salvato — lascia vuoto per non cambiarlo' : '' ) . '">' );
		self::row( 'ID venditore (Merchant Token)', sprintf( '<input name="seller_id" class="regular-text" value="%s"><p class="description">Seller Central → Impostazioni → Informazioni account → Le tue informazioni sul venditore → «Token commerciante».</p>', esc_attr( $s['seller_id'] ) ) );
		self::row( 'ID marketplace', sprintf( '<input name="marketplace_id" class="regular-text" value="%s"><p class="description">amazon.it = APJ6JRA9NG5V4</p>', esc_attr( $s['marketplace_id'] ) ) );
		self::row(
			'Chi comanda il prezzo (predefinito)',
			sprintf(
				'<select name="default_mode"><option value="amazon" %s>Amazon → sito</option><option value="site" %s>Sito → Amazon</option></select><p class="description">Ogni prodotto può avere un\'impostazione diversa (scheda prodotto → Generale).</p>',
				selected( $s['default_mode'], 'amazon', false ),
				selected( $s['default_mode'], 'site', false )
			)
		);
		self::row( 'Ricarico sito rispetto ad Amazon (%)', sprintf( '<input name="markup" type="number" step="0.1" value="%s" style="width:90px"><p class="description">Es. -5 = sul sito costa il 5%% in meno che su Amazon. 0 = stesso prezzo.</p>', esc_attr( $s['markup'] ) ) );
		self::row(
			'Aggiornamento elenco da Amazon',
			sprintf(
				'<select name="interval"><option value="hourly" %s>Ogni ora</option><option value="twicedaily" %s>Due volte al giorno</option><option value="daily" %s>Una volta al giorno</option><option value="manual" %s>Solo manuale</option></select>',
				selected( $s['interval'], 'hourly', false ),
				selected( $s['interval'], 'twicedaily', false ),
				selected( $s['interval'], 'daily', false ),
				selected( $s['interval'], 'manual', false )
			)
		);
		self::row( 'Applica i prezzi in automatico', sprintf( '<label><input type="checkbox" name="auto_sync" value="1" %s> Sì, dopo ogni aggiornamento applica le modifiche</label><p class="description">Se spento, le modifiche restano in anteprima nella scheda Prodotti finché non premi «Applica».</p>', checked( $s['auto_sync'], 1, false ) ) );
		self::row( 'Quantità: Amazon comanda', sprintf( '<label><input type="checkbox" name="stock_sync" value="1" %s> Aggiorna in automatico le quantità del sito con quelle di Amazon</label><p class="description">Offerte spedite da te: quantità esatta (0 = esaurito). Offerte FBA o inattive: solo disponibile/esaurito, senza numeri.</p>', checked( $s['stock_sync'], 1, false ) ) );
		self::row( 'Ordini del sito → Amazon', sprintf( '<label><input type="checkbox" name="order_push" value="1" %s> Quando arriva un ordine sul sito, scala subito la stessa quantità su Amazon</label><p class="description">Solo offerte spedite da te (non FBA). Se l\'ordine viene annullato la quantità viene rimessa. Evita di vendere due volte l\'ultimo pezzo.</p>', checked( $s['order_push'], 1, false ) ) );
		self::row( 'Email di avviso', sprintf( '<label><input type="checkbox" name="alerts_on" value="1" %s> Invia un\'email quando i controlli giornalieri trovano novità</label><br><input name="alert_email" type="text" class="large-text" value="%s" placeholder="una o più email, separate da virgola"><p class="description">Destinatari degli avvisi dei controlli (scorte, Buy Box, errori: solo le novità) e del riepilogo spedizioni delle 7. Più indirizzi separati da virgola.</p>', checked( $s['alerts_on'], 1, false ), esc_attr( $s['alert_email'] ) ) );
		self::row( 'Controllo spedizioni', sprintf( '<label><input type="checkbox" name="sped_email" value="1" %s> Lo stato dei pacchi si aggiorna ogni 4 ore; ogni mattina alle 7 invia all\'indirizzo qui sopra il riepilogo: da spedire, giacenze e problemi, pacchi in ritardo, consegnati ieri</label>', checked( $s['sped_email'], 1, false ) ) );
		self::row( 'Vendite Amazon in WooCommerce', sprintf( '<label><input type="checkbox" name="vendite_on" value="1" %s> Importa gli ordini Amazon come ordini WooCommerce con stato «Amazon», dal</label> <input type="date" name="vendite_dal" value="%s"><p class="description">Per vedere in WooCommerce → Analisi sito e Amazon insieme. Niente email, niente fatture, scorte non toccate; numero ordine = numero Amazon; incasso, commissioni e rimborsi veri da Amazon. Aggiornamento ogni ora.</p>%s', checked( $s['vendite_on'], 1, false ), esc_attr( $s['vendite_dal'] ), SSFA_Vendite::stato_html() ) );
		self::row( 'Corrieri (GLS, SDA…)', '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri' ) ) . '">⚙️ Apri Etichette → Corrieri</a><p class="description">Accessi GLS (tracking, etichette, Sell&amp;Send), spedireonline (SDA), tariffe e automatismi sono nella scheda Corrieri della pagina Etichette, divisi per corriere.</p>' );
		self::row( 'Avviso scorta (giorni)', sprintf( '<input name="alert_days" type="number" min="1" max="120" value="%d" style="width:90px"><p class="description">Avvisa quando, al ritmo di vendita degli ultimi 30 giorni (sito + Amazon), la scorta finisce entro questi giorni.</p>', (int) $s['alert_days'] ) );
		self::row( 'IVA sulle commissioni Amazon', sprintf( '<label><input type="checkbox" name="iva_comm_detraibile" value="1" %s> È IVA a credito (la detraggo): nell\'utile non è un costo</label><p class="description">Amazon fattura le commissioni con l\'IVA. Per chi ha partita IVA e la detrae, l\'utile la esclude; togli la spunta se per te è un costo.</p>', checked( $s['iva_comm_detraibile'], 1, false ) ) );
		self::row( 'Costo pagamenti sito (%)', sprintf( '<input name="site_fee_pct" type="number" step="0.1" min="0" max="20" value="%s" style="width:90px"><p class="description">Commissione media di PayPal/Stripe/carte sul sito, per confrontare il guadagno netto con Amazon. Es. 2.</p>', esc_attr( $s['site_fee_pct'] ) ) );
		self::row( 'Aliquota IVA dei prezzi (%)', sprintf( '<input name="iva_pct" type="number" step="0.1" min="0" max="30" value="%s" style="width:90px"><p class="description">I prezzi di vendita sono IVA inclusa: l\'utile si calcola togliendo l\'IVA, con i costi di acquisto senza IVA.</p>', esc_attr( $s['iva_pct'] ) ) );
		self::row( 'Spedizione e imballaggio (senza IVA)', sprintf( 'Corriere per pacco <input name="sped_pacco" type="text" value="%s" style="width:70px"> €&nbsp;&nbsp; Imballaggio per pacco <input name="imb_pacco" type="text" value="%s" style="width:70px"> €&nbsp;&nbsp; Invio ai magazzini Amazon (FBA) per pezzo <input name="fba_invio" type="text" value="%s" style="width:70px"> €<p class="description">Valori medi, tolti dall\'utile: corriere + imballaggio per ogni vendita spedita da te (Amazon e sito); per le offerte FBA solo l\'invio al magazzino (spedizione al cliente e imballo li fa Amazon e sono già nelle commissioni). Per un prodotto diverso (es. pacco grande 60x40) aggiungi alla sua composizione un articolo che inizia con <code>SPED</code> o <code>IMB</code> (es. <code>2x T60X40 + 1x SPED-GRANDE</code>): per quel prodotto sostituisce il valore medio.</p>', esc_attr( $s['sped_pacco'] ), esc_attr( $s['imb_pacco'] ), esc_attr( $s['fba_invio'] ) ) );
		echo '</table>';
		submit_button( 'Salva impostazioni' );
		echo '</form>';

		self::form_start( 'test' );
		echo '<h2>Prova connessione</h2><p>Verifica che le credenziali funzionino e mostra i marketplace del tuo account.</p>';
		submit_button( 'Prova connessione ad Amazon', 'secondary' );
		echo '</form>';
	}

	/* ---------- Scheda Controlli ---------- */

	/** Filtri della scheda Controlli (canale e categoria). */
	private static function filtri_controlli() {
		return array(
			'canale' => in_array( $_GET['canale'] ?? '', array( 'venditore', 'fba' ), true ) ? $_GET['canale'] : '',
			'cat'    => sanitize_key( $_GET['cat'] ?? '' ),
		);
	}

	/** True se lo SKU passa i filtri. $fba = offerta gestita da Amazon. */
	private static function passa( $sku, $fba, $f ) {
		static $cache = array();
		if ( ( 'venditore' === $f['canale'] && $fba ) || ( 'fba' === $f['canale'] && ! $fba ) ) {
			return false;
		}
		if ( '' === $f['cat'] ) {
			return true;
		}
		if ( ! isset( $cache[ $sku ] ) ) {
			$pid           = wc_get_product_id_by_sku( $sku );
			$cache[ $sku ] = $pid ? wp_get_post_terms( $p = wc_get_product( $pid )->get_parent_id() ?: $pid, 'product_cat', array( 'fields' => 'ids' ) ) : null;
		}
		if ( 'amz' === $f['cat'] ) {
			return null === $cache[ $sku ];
		}
		return is_array( $cache[ $sku ] ) && in_array( (int) $f['cat'], $cache[ $sku ], true );
	}

	/** Celle iniziali ASIN | SKU. */
	private static function celle_id( $asin, $sku, $fba = false ) {
		return sprintf(
			'<td style="white-space:nowrap">%s</td><td style="white-space:nowrap"><code>%s</code>%s</td>',
			$asin ? sprintf( '<a href="https://www.amazon.it/dp/%1$s" target="_blank"><code>%1$s</code></a>', esc_attr( $asin ) ) : '—',
			esc_html( $sku ),
			$fba ? ' <small>FBA</small>' : ''
		);
	}

	/** Cella con la quantità modificabile (solo offerte spedite dal venditore). */
	private static function cella_qta( $sku, $qta, $fba ) {
		if ( $fba ) {
			return '<td>' . esc_html( null === $qta ? '—' : (string) $qta ) . ' <small title="La quantità FBA dipende dal magazzino Amazon">FBA</small></td>';
		}
		return sprintf( '<td style="white-space:nowrap"><input type="number" min="0" class="ssfa-qta" data-sku="%s" value="%s" style="width:70px"> <button type="button" class="button button-small ssfa-qta-ok">Aggiorna</button></td>', esc_attr( $sku ), esc_attr( null === $qta ? '' : (string) $qta ) );
	}

	private static function tab_controlli() {
		$st     = SSFA_Monitor::stato();
		$f      = self::filtri_controlli();
		$fba_di = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$fba_di[ $sku ]          = 0 === stripos( (string) $l['channel'], 'AMAZON' );
			$fba_di[ 'a:' . $l['asin'] ] = ( $fba_di[ 'a:' . $l['asin'] ] ?? true ) && $fba_di[ $sku ];
		}
		$num = fn( $v, $d = 0 ) => null === $v ? '—' : number_format_i18n( (float) $v, $d );
		echo '<p style="margin-top:16px"><button type="button" class="button button-primary" id="ssfa-controlli">Esegui i controlli ora</button> ';
		printf( '<span id="ssfa-controlli-stato">%s</span></p>', esc_html( $st['finished'] ? $st['message'] . ' (' . $st['finished'] . ')' : 'Controlli mai eseguiti: partono da soli ogni mattina alle 6:30, oppure premi il pulsante (1–10 minuti).' ) );

		// Filtri.
		echo '<form method="get" style="margin:8px 0 4px;padding:8px 10px;background:#fff;border:1px solid #dcdcde;display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
		printf( '<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="controlli"><strong>Filtra:</strong> ', esc_attr( self::SLUG ) );
		echo '<select name="canale"><option value="">Tutti i canali</option>';
		foreach ( array( 'venditore' => 'Spediti da te', 'fba' => 'Gestiti da Amazon (FBA)' ) as $k => $v ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $f['canale'], $k, false ), esc_html( $v ) );
		}
		echo '</select> <select name="cat"><option value="">Tutte le categorie</option>';
		printf( '<option value="amz" %s>Solo su Amazon (non sul sito)</option>', selected( $f['cat'], 'amz', false ) );
		foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true ) ) as $t ) {
			printf( '<option value="%d" %s>%s (%d)</option>', (int) $t->term_id, selected( $f['cat'], (string) $t->term_id, false ), esc_html( $t->name ), (int) $t->count );
		}
		echo '</select> <button class="button">Applica</button>';
		if ( $f['canale'] || $f['cat'] ) {
			printf( ' <a href="%s">Togli filtri</a>', esc_url( self::url( 'controlli' ) ) );
		}
		echo '</form>';
		echo '<nav style="position:sticky;top:32px;z-index:5;background:#f0f0f1;padding:6px 0;border-bottom:1px solid #dcdcde;display:flex;gap:6px;flex-wrap:wrap">';
		foreach ( array( 'avvisi' => 'Avvisi', 'scorte' => 'Scorte e quantità', 'guadagno' => 'Guadagno e utile', 'articoli' => 'Costi articoli', 'buybox' => 'Buy Box', 'errori' => 'Errori schede' ) as $id => $nome ) {
			printf( '<a class="button button-small" href="#ssfa-%s">%s</a>', esc_attr( $id ), esc_html( $nome ) );
		}
		echo '</nav><style>#wpbody-content [id^="ssfa-"]{scroll-margin-top:90px}table.ssfa-ord thead th{cursor:pointer;user-select:none}table.ssfa-ord thead th:hover{background:#f6f7f7}</style>';

		// Avvisi raggruppati per tipo.
		$gruppi = array(
			'esaurito'  => 'Esauriti che vendono',
			'scorta'    => 'Scorta in esaurimento',
			'perdita'   => 'In perdita su Amazon',
			'bb'        => 'Buy Box persa',
			'venditori' => 'Altri venditori sui tuoi prodotti',
			'err'       => 'Errori nelle schede',
		);
		$per = array();
		foreach ( SSFA_Monitor::avvisi() as $k => $av ) {
			$tipo = $av['tipo'];
			$fba  = in_array( $tipo, array( 'bb', 'venditori' ), true ) ? ( $fba_di[ 'a:' . $av['asin'] ] ?? false ) : ( $fba_di[ $av['sku'] ] ?? false );
			if ( ! self::passa( $av['sku'] ? $av['sku'] : '-', $fba, in_array( $tipo, array( 'bb', 'venditori' ), true ) && ! $av['sku'] ? array( 'canale' => $f['canale'], 'cat' => '' ) : $f ) ) {
				continue;
			}
			$per[ $tipo ][] = $av + array( 'fba_riga' => $fba );
		}
		echo '<h2 id="ssfa-avvisi">Avvisi</h2>';
		if ( ! $per ) {
			echo '<p>Nessun avviso. ✅</p>';
		}
		foreach ( $gruppi as $g => $nome ) {
			if ( empty( $per[ $g ] ) ) {
				continue;
			}
			$con_qta = in_array( $g, array( 'esaurito', 'scorta' ), true );
			printf( '<details %s style="margin:6px 0"><summary style="cursor:pointer;font-size:14px"><strong>%s</strong> (%d)</summary>', 'err' === $g || 'venditori' === $g ? '' : 'open', esc_html( $nome ), count( $per[ $g ] ) );
			echo '<table class="widefat striped ssfa-ord" style="margin-top:6px"><thead><tr><th style="width:110px">ASIN</th><th style="width:170px">SKU</th><th>Prodotto</th><th>Dettaglio</th>' . ( $con_qta ? '<th style="width:170px">Quantità su Amazon</th><th style="width:120px"></th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $per[ $g ] as $av ) {
				echo '<tr>' . self::celle_id( $av['asin'], $av['sku'], $av['fba_riga'] ); // phpcs:ignore
				printf( '<td>%s</td><td>%s</td>', esc_html( mb_strimwidth( $av['titolo'], 0, 80, '…' ) ), esc_html( $av['dettaglio'] ) );
				if ( $con_qta ) {
					echo self::cella_qta( $av['sku'], $av['scorta'] ?? null, $av['fba_riga'] ); // phpcs:ignore
					printf( '<td><button type="button" class="button button-small ssfa-eol" data-sku="%s" data-si="1" title="Non più reperibile: toglilo da esauriti e scorte">🚫 Fuori produzione</button></td>', esc_attr( $av['sku'] ) );
				}
				echo '</tr>';
			}
			echo '</tbody></table></details>';
		}

		// Scorte e vendite, divise per canale.
		$sc     = SSFA_Monitor::scorte();
		$eol    = SSFA_Monitor::eol();
		$giorni = (int) ssfa_settings()['alert_days'];
		$asin_di = array_column( array_values( get_option( 'ssfa_listings', array() ) ), 'asin', 'sku' );
		echo '<h2 id="ssfa-scorte">Scorte e vendite (ultimi 30 giorni)</h2><p class="description">Finisce tra = scorta attuale ÷ pezzi venduti al giorno (sito + Amazon). In alto i prodotti che finiscono prima; in rosso quelli sotto ' . (int) $giorni . ' giorni. Per i prodotti spediti da te puoi <strong>cambiare la quantità e premere «Aggiorna»</strong>: si aggiorna subito su Amazon (e sul sito).</p>';
		foreach ( array( false => 'Spediti da te', true => 'Gestiti da Amazon (FBA)' ) as $fba => $nome ) {
			if ( ( 'fba' === $f['canale'] && ! $fba ) || ( 'venditore' === $f['canale'] && $fba ) ) {
				continue;
			}
			$righe = array_filter( $sc, fn( $r ) => $r['fba'] === (bool) $fba && ! in_array( $r['sku'], $eol, true ) && self::passa( $r['sku'], $r['fba'], $f ) );
			printf( '<h3>%s (%d)</h3>', esc_html( $nome ), count( $righe ) );
			if ( ! $righe ) {
				echo '<p>Nessun prodotto.</p>';
				continue;
			}
			echo '<table class="widefat striped ssfa-ord"><thead><tr><th style="width:110px">ASIN</th><th style="width:170px">SKU</th><th>Prodotto</th><th>Venduti Amazon</th><th>Venduti sito</th><th>Al giorno</th><th>Finisce tra</th><th style="width:170px">Quantità</th></tr></thead><tbody>';
			foreach ( array_slice( $righe, 0, 120 ) as $r ) {
				$rosso = ( null !== $r['giorni'] && $r['giorni'] < $giorni ) || ( 0 === $r['scorta'] && $r['venduti'] );
				echo '<tr' . ( $rosso ? ' style="background:#fde8e8"' : '' ) . '>' . self::celle_id( $asin_di[ $r['sku'] ] ?? '', $r['sku'] ); // phpcs:ignore
				printf(
					'<td>%s</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td>',
					esc_html( mb_strimwidth( $r['titolo'], 0, 70, '…' ) ),
					$r['amz'],
					$r['sito'],
					esc_html( $num( $r['giorno'], 2 ) ),
					esc_html( null === $r['giorni'] ? ( $r['venduti'] ? '—' : 'nessuna vendita' ) : $r['giorni'] . ' giorni' )
				);
				echo self::cella_qta( $r['sku'], $r['scorta'], $r['fba'] ) . '</tr>'; // phpcs:ignore
			}
			echo '</tbody></table>';
		}
		if ( $eol ) {
			$tit = array_column( array_values( get_option( 'ssfa_listings', array() ) ), 'title', 'sku' );
			printf( '<details style="margin:10px 0"><summary style="cursor:pointer"><strong>🚫 Fuori produzione</strong> (%d) — esclusi da esauriti e scorte</summary><table class="widefat striped" style="margin-top:6px"><tbody>', count( $eol ) );
			foreach ( $eol as $k ) {
				printf( '<tr><td style="width:170px"><code>%s</code></td><td>%s</td><td style="width:140px"><button type="button" class="button button-small ssfa-eol" data-sku="%s" data-si="">↺ Torna a controllare</button></td></tr>', esc_html( $k ), esc_html( mb_strimwidth( (string) ( $tit[ $k ] ?? '' ), 0, 80, '…' ) ), esc_attr( $k ) );
			}
			echo '</tbody></table></details>';
		}
		$top = array_filter( $sc, fn( $r ) => $r['venduti'] > 0 && self::passa( $r['sku'], $r['fba'], $f ) );
		usort( $top, fn( $a, $b ) => $b['venduti'] <=> $a['venduti'] );
		if ( $top ) {
			echo '<h3>I più venduti</h3><ol>';
			foreach ( array_slice( $top, 0, 10 ) as $r ) {
				printf( '<li>%s <code>%s</code>%s: <strong>%d</strong> pezzi (Amazon %d, sito %d)</li>', esc_html( mb_strimwidth( $r['titolo'], 0, 70, '…' ) ), esc_html( $r['sku'] ), $r['fba'] ? ' <small>FBA</small>' : '', $r['venduti'], $r['amz'], $r['sito'] );
			}
			echo '</ol>';
		}

		// Guadagno e utile per canale.
		$g   = array_filter( SSFA_Monitor::guadagni(), fn( $r ) => self::passa( $r['sku'], $r['fba'], $f ) );
		$iva = (float) ssfa_settings()['iva_pct'];
		echo '<h2 id="ssfa-guadagno">Guadagno e utile</h2>';
		printf( '<p class="description">Tutto <strong>senza IVA</strong> (IVA %s%%): i prezzi di vendita sono IVA inclusa e l\'IVA si versa, quella sugli acquisti si recupera. Nella colonna <strong>Costo</strong> scrivi il costo di acquisto senza IVA (es. <code>8.50</code>) oppure la <strong>composizione</strong> con i codici degli articoli base (es. <code>2x T40X30 + 1x PINZA</code>): kit e confezioni usano così i costi dei singoli. Si salva da solo. Ricavo Amazon = prezzo senza IVA − commissioni. Utile = ricavo − costo − spedizione e imballaggio (valori medi in Impostazioni). «Prezzo sito a pari guadagno» (IVA inclusa) = il prezzo più basso a cui vendere sul sito ricavando come su Amazon.</p>', esc_html( number_format_i18n( $iva, 0 ) ) );
		$so = ssfa_settings();
		printf(
			'<div id="ssfa-logistica" style="background:#fff;border:1px solid #dcdcde;padding:8px 12px;margin:8px 0;display:flex;gap:14px;align-items:center;flex-wrap:wrap"><strong>Spedizione e imballaggio (senza IVA):</strong> <label>Corriere per pacco <input name="sped_pacco" value="%s" style="width:70px"> €</label> <label>Imballaggio per pacco <input name="imb_pacco" value="%s" style="width:70px"> €</label> <label>Invio FBA per pezzo <input name="fba_invio" value="%s" style="width:60px"> €</label> <label>leggero <input name="fba_invio_leggero" value="%s" style="width:60px"> €</label> <label>prodotti leggeri <input name="fba_leggeri" value="%s" style="width:140px" placeholder="es. shelly, cavo"></label> <button type="button" class="button button-primary">Salva e ricalcola</button> <span class="ssfa-esito"></span><br><small style="flex-basis:100%%">Corriere e imballo si tolgono da ogni vendita spedita da te (Amazon e sito); per FBA solo l\'invio al magazzino. Per un pacco diverso aggiungi alla composizione un articolo <code>SPED…</code> o <code>IMB…</code>. L\'invio FBA vale per ogni pezzo della confezione (es. «[2 PEZZI]» = 2 volte); «prodotti leggeri» = parole cercate in SKU e titolo, separate da virgola.</small></div>',
			esc_attr( $so['sped_pacco'] ),
			esc_attr( $so['imb_pacco'] ),
			esc_attr( $so['fba_invio'] ),
			esc_attr( $so['fba_invio_leggero'] ),
			esc_attr( $so['fba_leggeri'] )
		);
		if ( ! $g ) {
			echo '<p>Nessun dato ancora.</p>';
		} else {
			$tot = array_sum( array_filter( array_column( $g, 'utile_30' ), fn( $v ) => null !== $v ) );
			$con = count( array_filter( $g, fn( $r ) => null !== $r['costo'] ) );
			printf( '<p style="font-size:14px">Prodotti con costo: <strong>%d</strong> di %d. Utile stimato ultimi 30 giorni: <strong style="color:%s">%s</strong></p>', $con, count( $g ), $tot < 0 ? '#b32d2e' : '#007017', esc_html( self::money( $tot ) ) );
			echo '<table class="widefat striped ssfa-ord" id="ssfa-guadagni"><thead><tr><th style="width:110px">ASIN</th><th style="width:170px">SKU</th><th>Prodotto</th><th style="width:210px">Costo (senza IVA) o composizione</th><th>Sped. + imballo<br><small>senza IVA</small></th><th>Prezzo Amazon<br><small>IVA incl.</small></th><th>Commissioni<br><small>senza IVA</small></th><th>Ricavo Amazon<br><small>senza IVA</small></th><th>Utile Amazon<br><small>senza IVA</small></th><th>Margine Amazon %</th><th>Prezzo sito<br><small>IVA incl.</small></th><th>Utile sito<br><small>senza IVA</small></th><th>Utile 30 gg<br><small>senza IVA</small></th><th>Prezzo sito a pari guadagno<br><small>IVA incl.</small></th><th style="width:220px">Nuovo prezzo Amazon<br><small><b>IVA incl.</b> (46,90) o margine (45%)</small></th><th style="width:200px">Nuovo prezzo sito<br><small><b>IVA incl.</b> (49,90) o margine (45%)</small></th></tr></thead><tbody>';
			$col = fn( $v ) => null === $v ? '' : ( $v < 0 ? 'color:#b32d2e;font-weight:600' : 'color:#007017' );
			foreach ( $g as $r ) {
				$sotto = null !== $r['costo'] && ! is_numeric( str_replace( ',', '.', $r['costo_testo'] ) ) ? '= ' . self::money( $r['costo'] ) : '';
				if ( $r['mancanti'] ) {
					$sotto = '<span style="color:#b32d2e">manca il costo di: ' . esc_html( implode( ', ', $r['mancanti'] ) ) . '</span>';
				}
				echo '<tr data-sku="' . esc_attr( $r['sku'] ) . '">' . self::celle_id( $r['asin'], $r['sku'], $r['fba'] ); // phpcs:ignore
				printf(
					'<td>%s</td><td><input type="text" class="ssfa-costo" value="%s" placeholder="€ senza IVA o 2x T40X30" style="width:190px"><br><small>%s</small></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td style="%s">%s</td><td style="%s">%s</td><td>%s</td><td style="%s">%s</td><td style="%s">%s</td><td>%s</td><td class="ssfa-prezzo"><input type="text" placeholder="€ IVA incl. o 45%%" style="width:90px"> <button type="button" class="button button-small" data-op="calcola">Calcola</button><div class="ssfa-esito" style="font-size:12px;margin-top:4px"></div></td><td class="ssfa-prezzo" data-canale="sito">%s</td></tr>',
					esc_html( mb_strimwidth( $r['titolo'], 0, 55, '…' ) ),
					esc_attr( $r['costo_testo'] ),
					$sotto, // phpcs:ignore
					esc_html( $r['log_incluso'] ? 'nella composizione' : self::money( $r['log_amz'] ) . ( $r['log_sito'] !== $r['log_amz'] ? ' / sito ' . self::money( $r['log_sito'] ) : '' ) ),
					esc_html( self::money( $r['prezzo_amz'] ) ),
					esc_html( self::money( $r['commissioni'] ) ),
					esc_html( self::money( $r['netto_amz'] ) ),
					esc_attr( $col( $r['utile_amz'] ) ),
					esc_html( null === $r['utile_amz'] ? '—' : self::money( $r['utile_amz'] ) ),
					esc_attr( $col( $r['margine_amz'] ) ),
					esc_html( null === $r['margine_amz'] ? '—' : $num( $r['margine_amz'], 1 ) . '%' ),
					esc_html( self::money( $r['prezzo_sito'] ) ),
					esc_attr( $col( $r['utile_sito'] ) ),
					esc_html( null === $r['utile_sito'] ? '—' : self::money( $r['utile_sito'] ) ),
					esc_attr( $col( $r['utile_30'] ) ),
					esc_html( null === $r['utile_30'] ? '—' : self::money( $r['utile_30'] ) ),
					esc_html( self::money( $r['pari'] ) ),
					null === $r['prezzo_sito'] && ! wc_get_product_id_by_sku( $r['sku'] ) ? '—' : '<input type="text" placeholder="€ IVA incl. o 45%" style="width:90px"> <button type="button" class="button button-small" data-op="calcola">Calcola</button><div class="ssfa-esito" style="font-size:12px;margin-top:4px"></div>' // phpcs:ignore
				);
			}
			echo '</tbody></table><p class="description">Dopo aver scritto i costi, ricarica la pagina per vedere utili e totale aggiornati.</p>';
		}

		// I costi degli articoli singoli hanno una pagina dedicata.
		printf( '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;padding:10px 14px;margin:16px 0;font-size:14px">💶 I <strong>costi degli articoli singoli</strong> e dei prodotti (senza IVA) si inseriscono nella pagina dedicata: <a class="button button-primary" style="margin-left:8px" href="%s">Apri Costi</a></div>', esc_url( admin_url( 'admin.php?page=ssfa-costi' ) ) );

		// Buy Box.
		echo '<h2 id="ssfa-buybox">Buy Box e altri venditori</h2><p class="description">In alto (e nelle email) i prodotti che hai anche sul sito; sotto gli articoli che rivendi solo su Amazon, dove altri venditori sono normali.</p>';
		$off = array_filter( $st['offerte'], fn( $o, $asin ) => ! $f['canale'] || ( 'fba' === $f['canale'] ) === ( $fba_di[ 'a:' . $asin ] ?? false ), ARRAY_FILTER_USE_BOTH );
		if ( $f['cat'] ) {
			$asin_ok = array();
			foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
				if ( self::passa( $sku, $fba_di[ $sku ], array( 'canale' => '', 'cat' => $f['cat'] ) ) ) {
					$asin_ok[ $l['asin'] ] = true;
				}
			}
			$off = array_intersect_key( $off, $asin_ok );
		}
		if ( ! $off ) {
			echo '<p>Nessun dato.</p>';
		} else {
			$titoli = array_column( get_option( 'ssfa_listings', array() ), 'title', 'asin' );
			$cont   = array_count_values( array_column( $off, 'bb' ) );
			printf( '<p>Buy Box tua su <strong>%d</strong> prodotti, di altri su <strong>%d</strong>, assente su <strong>%d</strong> (di solito prezzo troppo alto o offerta poco competitiva).</p>', $cont['tua'] ?? 0, $cont['altro'] ?? 0, $cont['nessuna'] ?? 0 );
			echo '<table class="widefat striped ssfa-ord"><thead><tr><th style="width:110px">ASIN</th><th style="width:170px">SKU</th><th>Prodotto</th><th>Buy Box</th><th>Altri venditori</th><th>Prezzo più basso degli altri <small>(IVA incl.)</small></th></tr></thead><tbody>';
			$mon = SSFA_Monitor::monitorati();
			$ord = array( 'altro', 'nessuna', 'tua' );
			uksort(
				$off,
				fn( $a, $b ) => empty( $mon['asin'][ $a ] ) <=> empty( $mon['asin'][ $b ] )
					?: array_search( $off[ $a ]['bb'], $ord, true ) <=> array_search( $off[ $b ]['bb'], $ord, true )
					?: $off[ $b ]['altri'] <=> $off[ $a ]['altri']
			);
			$etich = array( 'tua' => '✅ tua', 'altro' => '❌ di un altro', 'nessuna' => '⚠️ nessuno' );
			foreach ( $off as $asin => $o ) {
				printf(
					'<tr%s>%s<td>%s</td><td>%s</td><td>%d</td><td>%s</td></tr>',
					( 'altro' === $o['bb'] || $o['altri'] ) && ! empty( $mon['asin'][ $asin ] ) ? ' style="background:#fde8e8"' : '',
					self::celle_id( $asin, (string) array_search( $asin, $asin_di, true ) ), // phpcs:ignore
					esc_html( mb_strimwidth( $titoli[ $asin ] ?? '', 0, 70, '…' ) ),
					esc_html( $etich[ $o['bb'] ] ?? $o['bb'] ),
					(int) $o['altri'],
					esc_html( null === $o['min_altri'] ? '—' : self::money( $o['min_altri'] ) )
				);
			}
			echo '</tbody></table>';
		}

		// Problemi schede, raggruppati per tipo di errore.
		echo '<h2 id="ssfa-errori">Problemi delle schede Amazon</h2>';
		$mon  = SSFA_Monitor::monitorati();
		$tipi = array();
		foreach ( $st['problemi'] as $sku => $pr ) {
			if ( ! self::passa( $sku, $fba_di[ $sku ] ?? false, $f ) ) {
				continue;
			}
			foreach ( $pr['codici'] ?? array() as $i => $c ) {
				$tipi[ $c ]['msg']     = $tipi[ $c ]['msg'] ?? $pr['errori'][ $i ];
				$tipi[ $c ]['sku'][]   = $sku;
			}
		}
		if ( ! $tipi ) {
			echo '<p>' . ( $st['finished'] ? 'Nessun errore segnalato da Amazon. ✅' : 'Nessun dato ancora.' ) . '</p>';
		}
		uasort( $tipi, fn( $a, $b ) => count( array_filter( $b['sku'], fn( $s ) => ! empty( $mon['sku'][ $s ] ) ) ) <=> count( array_filter( $a['sku'], fn( $s ) => ! empty( $mon['sku'][ $s ] ) ) ) ?: count( $b['sku'] ) <=> count( $a['sku'] ) );
		foreach ( $tipi as $c => $t ) {
			$suoi = count( array_filter( $t['sku'], fn( $s ) => ! empty( $mon['sku'][ $s ] ) ) );
			printf( '<details style="margin:8px 0;background:#fff;border:1px solid #dcdcde;padding:6px 10px" %s><summary style="cursor:pointer"><strong>%s</strong> — %d schede%s</summary>', $suoi ? 'open' : '', esc_html( mb_strimwidth( $t['msg'], 0, 120, '…' ) ), count( $t['sku'] ), $suoi ? ', di cui <strong>' . $suoi . ' sul sito</strong>' : '' );
			$sp = SSFA_Monitor::spiegazione( $c );
			if ( $sp ) {
				printf( '<p style="margin:6px 0;color:#1d2327">💡 %s</p>', esc_html( $sp ) );
			}
			printf( '<p style="margin:6px 0"><button type="button" class="button button-small ssfa-ignora" data-codice="%s">Ignora questo tipo di errore</button> <small>Codice Amazon %s</small></p>', esc_attr( $c ), esc_html( $c ) );
			echo '<table class="widefat striped ssfa-ord"><tbody>';
			usort( $t['sku'], fn( $a, $b ) => empty( $mon['sku'][ $a ] ) <=> empty( $mon['sku'][ $b ] ) );
			foreach ( $t['sku'] as $sku ) {
				$pr = $st['problemi'][ $sku ];
				echo '<tr' . ( empty( $mon['sku'][ $sku ] ) ? '' : ' style="background:#fde8e8"' ) . '>';
				echo self::celle_id( $asin_di[ $sku ] ?? '', $sku, $fba_di[ $sku ] ?? false ); // phpcs:ignore
				printf( '<td>%s', esc_html( $pr['titolo'] ) );
				if ( '100470' === (string) $c && ! empty( $pr['parole'] ) ) {
					printf(
						'<div class="ssfa-titolo" data-sku="%s" style="margin-top:6px"><textarea rows="2" class="large-text">%s</textarea><button type="button" class="button button-small" data-op="verifica">Verifica con Amazon</button> <button type="button" class="button button-small button-primary" data-op="applica">Correggi titolo su Amazon</button> <span class="ssfa-esito"></span></div>',
						esc_attr( $sku ),
						esc_textarea( SSFA_Monitor::titolo_proposto( $pr['titolo'], $pr['parole'] ) )
					);
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></details>';
		}
		$ign = SSFA_Monitor::ignorati();
		if ( $ign ) {
			echo '<p class="description">Tipi di errore ignorati: ';
			foreach ( $ign as $c ) {
				printf( '<code>%s</code> <a href="#" class="ssfa-ignora" data-codice="%s" data-si="0">mostra di nuovo</a> ', esc_html( $c ), esc_attr( $c ) );
			}
			echo '(vale dal prossimo controllo).</p>';
		}
	}

	private static function row( $label, $html ) {
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), $html ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML costruito qui sopra con escape.
	}

	private static function tab_log() {
		$log = get_option( 'ssfa_log', array() );
		echo '<table class="widefat striped" style="margin-top:16px"><thead><tr><th>Data</th><th>SKU</th><th>Operazione</th><th>Prima</th><th>Dopo</th><th>Esito</th></tr></thead><tbody>';
		if ( ! $log ) {
			echo '<tr><td colspan="6">Registro vuoto.</td></tr>';
		}
		foreach ( $log as $e ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $e['time'] ),
				esc_html( $e['sku'] ),
				esc_html( $e['dir'] ),
				esc_html( '' === $e['old'] ? '' : self::money( $e['old'] ) ),
				esc_html( '' === $e['new'] ? '' : self::money( $e['new'] ) ),
				esc_html( $e['result'] )
			);
		}
		echo '</tbody></table>';
		if ( $log ) {
			self::form_start( 'clear_log', 'margin-top:12px' );
			echo '<button class="button" onclick="return confirm(\'Svuotare il registro?\')">Svuota registro</button></form>';
		}
	}

	/* ---------- Azioni ---------- */

	/** Campi di accesso di un corriere ('gls', 'sellsend', 'sda'), mostrati nella scheda Etichette → Corrieri. */
	public static function campi_corriere( $k ) {
		$s = ssfa_settings();
		if ( 'sellsend' === $k ) {
			return sprintf( '<label>Email <input name="ss_email" type="email" value="%s" class="regular-text" autocomplete="off"></label> <label>Password <input name="ss_password" type="password" value="" placeholder="%s" autocomplete="new-password" style="width:180px"></label> <button type="button" class="button" id="ssfa-ss-prova">Salva e prova accesso</button> <span id="ssfa-ss-esito"></span><p class="description">Facoltativo, se spedisci con GLS Sell&amp;Send 2.0: per i soli pacchi con un problema di consegna (giacenza, GLS Point, mancata consegna) il plugin legge il telefono del destinatario, così puoi chiamarlo. La password è salvata cifrata; svuota l\'email per togliere l\'accesso.</p>', esc_attr( $s['ss_email'] ), $s['ss_password'] ? '•••••••• (salvata)' : '' );
		}
		if ( 'sda' === $k ) {
			return sprintf( '<label>Email <input name="so_email" type="email" value="%s" class="regular-text" autocomplete="off"></label> <label>Password <input name="so_password" type="password" value="" placeholder="%s" autocomplete="new-password" style="width:180px"></label> <br><label style="display:inline-block;margin-top:6px">Token API <input name="so_token" type="password" value="" placeholder="%s" autocomplete="new-password" style="width:260px"></label> <button type="button" class="button" id="ssfa-so-prova">Salva e prova</button> <span id="ssfa-so-esito"></span><br><label style="display:inline-block;margin-top:6px">Utente API <input name="so_api_user" type="text" value="%s" autocomplete="off" style="width:180px"></label> <label>Password API <input name="so_api_pass" type="password" value="" placeholder="%s" autocomplete="new-password" style="width:180px"></label> <button type="button" class="button" id="ssfa-so-api-prova">Salva e prova</button> <span id="ssfa-so-api-esito"></span><p class="description">Facoltativo, se spedisci SDA tramite spedireonline.net. <strong>Token API</strong> (consigliato): il tracking SDA si legge dalle API ufficiali, 50 pacchi per volta, con storico completo, giacenza, reso e data di consegna. <strong>Email e password del portale</strong>: riserva se le API non rispondono, e servono per il telefono del destinatario sui pacchi con problemi. Tutto è salvato cifrato; lascia i campi vuoti per non cambiarli, scrivi <code>-</code> nel token o svuota l\'email per toglierli. <strong>Utente e password API</strong> (forniti dal referente, diversi dal portale): servono solo per resi e ritiri all\'indirizzo di un cliente, nella pagina Etichette; svuota l\'utente per toglierli. Senza nulla si usa il tracking pubblico di Poste.</p>', esc_attr( $s['so_email'] ), $s['so_password'] ? '•••••••• (salvata)' : '', ! empty( $s['so_token'] ) ? '•••••••• (salvato)' : 'BSSI-TokenKey', esc_attr( $s['so_api_user'] ?? '' ), ! empty( $s['so_api_pass'] ) ? '•••••••• (salvata)' : '' );
		}
		return sprintf( '<label>Sigla sede <input name="gls_sede" value="%s" maxlength="2" style="width:50px;text-transform:uppercase"></label> <label>Codice cliente <input name="gls_cliente" value="%s" style="width:110px"></label> <label>Nome sul contratto <input name="gls_nome" value="%s" style="width:180px" placeholder="firma delle email a GLS"></label> <br><label>Email della sede: A <input name="gls_email" type="text" value="%s" class="regular-text" placeholder="una o più, separate da virgola"></label> <label>Cc <input name="gls_email_cc" type="text" value="%s" class="regular-text" placeholder="in copia (facoltativo)"></label><p class="description">Per leggere lo stato dei pacchi dal servizio ufficiale GLS Italia (consegna, giacenza, nome di chi ha firmato, telefono della sede). La <strong>sigla sede</strong> sono le 2 lettere con cui iniziano i tuoi numeri di spedizione (es. FW); il <strong>codice cliente</strong> per il tracking te lo dà la tua sede GLS (può essere diverso dal codice di accesso a WebLabeling). Vuoti = tracking pubblico GLS. I pacchi <strong>SDA / Poste</strong> si controllano senza codici.</p><p style="margin-top:10px"><strong>Etichette GLS (web service Label Service)</strong> — <label>Codice cliente <input name="gls_ws_cliente" value="%s" style="width:90px" autocomplete="off"></label> <label>Password <input name="gls_ws_pass" type="password" value="" placeholder="%s" autocomplete="new-password" style="width:150px"></label> <label>Codice contratto <input name="gls_ws_contratto" value="%s" style="width:70px"></label> <button type="button" class="button" id="ssfa-gls-prova">Salva e prova</button> <span id="ssfa-gls-esito"></span></p><p class="description">Dati del web service che ti dà la sede GLS: servono per creare le etichette GLS, chiudere la giornata e svincolare le giacenze. La prova legge solo l\'elenco delle spedizioni, non crea nulla. Svuota il codice cliente per toglierli.</p>', esc_attr( $s['gls_sede'] ), esc_attr( $s['gls_cliente'] ), esc_attr( $s['gls_nome'] ), esc_attr( $s['gls_email'] ), esc_attr( $s['gls_email_cc'] ), esc_attr( $s['gls_ws_cliente'] ?? '' ), ! empty( $s['gls_ws_pass'] ) ? '•••••••• (salvata)' : '', esc_attr( $s['gls_ws_contratto'] ?? '' ) );
	}

	/** Chiavi delle impostazioni dei corrieri (salvate dalla scheda Corrieri, non da Amazon Sync). */
	const CHIAVI_CORRIERI = array( 'ss_email', 'ss_password', 'so_email', 'so_password', 'so_token', 'so_api_user', 'so_api_pass', 'gls_email', 'gls_email_cc', 'gls_sede', 'gls_cliente', 'gls_nome', 'gls_ws_cliente', 'gls_ws_contratto', 'gls_ws_pass' );

	/** Impostazioni dei corrieri dai campi inviati (vuoto = non cambiare per password e token). */
	public static function corrieri_da_post( $old ) {
		return array(
			'ss_email'       => sanitize_email( wp_unslash( $_POST['ss_email'] ?? '' ) ),
			'ss_password'    => '' === sanitize_email( wp_unslash( $_POST['ss_email'] ?? '' ) ) ? '' : ( '' === (string) ( $_POST['ss_password'] ?? '' ) ? $old['ss_password'] : SSFA_Spedireonline::cifra( (string) wp_unslash( $_POST['ss_password'] ) ) ),
			'so_email'       => sanitize_email( wp_unslash( $_POST['so_email'] ?? '' ) ),
			'so_password'    => '' === sanitize_email( wp_unslash( $_POST['so_email'] ?? '' ) ) ? '' : ( '' === (string) ( $_POST['so_password'] ?? '' ) ? $old['so_password'] : SSFA_Spedireonline::cifra( (string) wp_unslash( $_POST['so_password'] ) ) ),
			'so_token'       => self::token_da_post( $old['so_token'] ?? '' ),
			'so_api_user'    => sanitize_text_field( wp_unslash( $_POST['so_api_user'] ?? '' ) ),
			'so_api_pass'    => '' === sanitize_text_field( wp_unslash( $_POST['so_api_user'] ?? '' ) ) ? '' : ( '' === (string) ( $_POST['so_api_pass'] ?? '' ) ? ( $old['so_api_pass'] ?? '' ) : SSFA_Spedireonline::cifra( (string) wp_unslash( $_POST['so_api_pass'] ) ) ),
			'gls_email'      => ssfa_email_lista( wp_unslash( $_POST['gls_email'] ?? '' ) ),
			'gls_email_cc'   => ssfa_email_lista( wp_unslash( $_POST['gls_email_cc'] ?? '' ) ),
			'gls_sede'       => strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['gls_sede'] ?? '' ) ), 0, 2 ) ),
			'gls_cliente'    => preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['gls_cliente'] ?? '' ) ),
			'gls_nome'       => sanitize_text_field( wp_unslash( $_POST['gls_nome'] ?? '' ) ),
			'gls_ws_cliente'   => preg_replace( '/\D/', '', (string) wp_unslash( $_POST['gls_ws_cliente'] ?? '' ) ),
			'gls_ws_contratto' => preg_replace( '/\D/', '', (string) wp_unslash( $_POST['gls_ws_contratto'] ?? '' ) ),
			'gls_ws_pass'      => '' === preg_replace( '/\D/', '', (string) wp_unslash( $_POST['gls_ws_cliente'] ?? '' ) ) ? '' : ( '' === (string) ( $_POST['gls_ws_pass'] ?? '' ) ? ( $old['gls_ws_pass'] ?? '' ) : SSFA_Spedireonline::cifra( trim( (string) wp_unslash( $_POST['gls_ws_pass'] ) ) ) ),
		);
	}

	public static function do_save_settings() {
		self::guard( 'ssfa_save_settings' );
		$old = ssfa_settings();
		$new = array(
			'client_id'      => sanitize_text_field( wp_unslash( $_POST['client_id'] ?? '' ) ),
			'client_secret'  => trim( wp_unslash( $_POST['client_secret'] ?? '' ) ),
			'refresh_token'  => trim( wp_unslash( $_POST['refresh_token'] ?? '' ) ),
			'seller_id'      => sanitize_text_field( wp_unslash( $_POST['seller_id'] ?? '' ) ),
			'marketplace_id' => sanitize_text_field( wp_unslash( $_POST['marketplace_id'] ?? '' ) ) ?: 'APJ6JRA9NG5V4',
			'endpoint'       => $old['endpoint'],
			'default_mode'   => 'site' === ( $_POST['default_mode'] ?? '' ) ? 'site' : 'amazon',
			'markup'         => max( -90, min( 300, (float) ( $_POST['markup'] ?? 0 ) ) ),
			'interval'       => in_array( $_POST['interval'] ?? '', array( 'hourly', 'twicedaily', 'daily', 'manual' ), true ) ? $_POST['interval'] : 'twicedaily',
			'auto_sync'      => empty( $_POST['auto_sync'] ) ? 0 : 1,
			'stock_sync'     => empty( $_POST['stock_sync'] ) ? 0 : 1,
			'order_push'     => empty( $_POST['order_push'] ) ? 0 : 1,
			'alerts_on'      => empty( $_POST['alerts_on'] ) ? 0 : 1,
			'alert_email'    => ssfa_email_lista( wp_unslash( $_POST['alert_email'] ?? '' ) ),
			'sped_email'     => empty( $_POST['sped_email'] ) ? 0 : 1,
			'vendite_on'     => empty( $_POST['vendite_on'] ) ? 0 : 1,
			'vendite_dal'    => preg_match( '/^\d{4}-\d\d-\d\d$/', $_POST['vendite_dal'] ?? '' ) ? $_POST['vendite_dal'] : $old['vendite_dal'],
			'alert_days'     => max( 1, min( 120, (int) ( $_POST['alert_days'] ?? 14 ) ) ),
			'site_fee_pct'   => max( 0, min( 20, (float) ( $_POST['site_fee_pct'] ?? 0 ) ) ),
			'iva_comm_detraibile' => empty( $_POST['iva_comm_detraibile'] ) ? 0 : 1,
			'iva_pct'        => max( 0, min( 30, (float) ( $_POST['iva_pct'] ?? 22 ) ) ),
			'sped_pacco'     => max( 0, (float) str_replace( ',', '.', $_POST['sped_pacco'] ?? 0 ) ),
			'imb_pacco'      => max( 0, (float) str_replace( ',', '.', $_POST['imb_pacco'] ?? 0 ) ),
			'fba_invio'      => max( 0, (float) str_replace( ',', '.', $_POST['fba_invio'] ?? 0 ) ),
			'fba_invio_leggero' => $old['fba_invio_leggero'],
			'fba_leggeri'    => $old['fba_leggeri'],
		);
		$new += array_intersect_key( $old, array_flip( self::CHIAVI_CORRIERI ) ); // corrieri: si salvano da Etichette → Corrieri
		// I segreti vuoti significano "non cambiare".
		foreach ( array( 'client_secret', 'refresh_token' ) as $k ) {
			if ( '' === $new[ $k ] ) {
				$new[ $k ] = $old[ $k ];
			}
		}
		$creds_changed = $new['client_id'] !== $old['client_id'] || $new['client_secret'] !== $old['client_secret'] || $new['refresh_token'] !== $old['refresh_token'];
		update_option( 'ssfa_settings', $new, false );
		if ( $creds_changed ) {
			delete_transient( 'ssfa_token' );
		}
		SSFA_Sync::reschedule();
		self::notice( 'Impostazioni salvate.' );
		self::back( 'impostazioni' );
	}

	public static function do_test() {
		self::guard( 'ssfa_test' );
		delete_transient( 'ssfa_token' );
		$res = SSFA_API::marketplaces();
		if ( is_wp_error( $res ) || 200 !== $res['code'] ) {
			self::notice( 'Connessione fallita: ' . SSFA_API::error_text( $res ), 'error' );
		} else {
			$names = array();
			foreach ( (array) ( $res['body']['payload'] ?? array() ) as $m ) {
				$names[] = ( $m['marketplace']['name'] ?? '' ) . ' (' . ( $m['marketplace']['id'] ?? '' ) . ')' . ( empty( $m['participation']['isParticipating'] ) ? ' [non attivo]' : '' );
			}
			self::notice( 'Connessione riuscita. Marketplace: ' . implode( ', ', $names ) );
		}
		self::back( 'impostazioni' );
	}

	public static function do_import() {
		self::guard( 'ssfa_import' );
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		$r   = SSFA_Importer::import( $sku );
		if ( is_wp_error( $r ) ) {
			self::notice( $r->get_error_message(), 'error' );
			self::back( 'prodotti', $sku );
		}
		self::notice( 'Prodotto «' . get_the_title( $r ) . '» creato in bozza (SKU ' . $sku . '): controllalo e pubblicalo.', 'success', get_edit_post_link( $r, 'url' ) );
		self::back( 'prodotti', $sku );
	}

	public static function do_link() {
		self::guard( 'ssfa_link' );
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		$p   = wc_get_product( absint( $_POST['pid'] ?? 0 ) );
		if ( ! $p || ! $sku ) {
			self::notice( 'Scegli un prodotto da collegare.', 'error' );
			self::back( 'prodotti', $sku );
		}
		try {
			$p->set_sku( $sku );
			$p->save();
			self::notice( 'Collegato: «' . $p->get_name() . '» ora ha SKU ' . $sku . '.' );
		} catch ( WC_Data_Exception $e ) {
			self::notice( 'Impossibile collegare: ' . $e->getMessage(), 'error' );
		}
		self::back( 'prodotti', $sku );
	}

	public static function do_unlink() {
		self::guard( 'ssfa_unlink' );
		$p   = wc_get_product( absint( $_POST['pid'] ?? 0 ) );
		$old = '';
		if ( $p ) {
			$old = $p->get_sku( 'edit' );
			$p->set_sku( '' );
			$p->save();
			self::notice( 'Scollegato: «' . $p->get_name() . '» non ha più SKU (prima: ' . $old . ').' );
		}
		self::back( 'prodotti', $old );
	}

	public static function do_create() {
		self::guard( 'ssfa_create' );
		@set_time_limit( 120 );
		$pid     = absint( $_POST['pid'] ?? 0 );
		$campi   = array( 'sku', 'titolo', 'ean', 'prezzo', 'quantita', 'pezzi', 'lunghezza', 'larghezza', 'altezza', 'peso', 'modello', 'modelnum', 'marca', 'produttore', 'materiale', 'origine' );
		$in      = array();
		foreach ( $campi as $c ) {
			$in[ $c ] = sanitize_text_field( wp_unslash( $_POST[ $c ] ?? '' ) );
		}
		$in['punti'] = sanitize_textarea_field( wp_unslash( $_POST['punti'] ?? '' ) );
		$in['foto']  = absint( $_POST['foto'] ?? 0 );
		$preview = 'pubblica' !== ( $_POST['invio'] ?? '' );
		$r       = SSFA_Creator::invia( $pid, $in, $preview );
		set_transient(
			'ssfa_crea_' . get_current_user_id(),
			array(
				'pid'     => $pid,
				'in'      => $in,
				'preview' => $preview,
				'r'       => $r,
			),
			300
		);
		wp_safe_redirect( add_query_arg( 'pid', $pid, self::url( 'crea' ) ) );
		exit;
	}

	public static function do_apply() {
		self::guard( 'ssfa_apply' );
		$done  = SSFA_Sync::apply( SSFA_Sync::plan() );
		$stock = SSFA_Sync::apply_stock();
		self::notice( 'Prezzi aggiornati: ' . $done . '. Quantità aggiornate: ' . $stock . '. Dettagli nel Registro.' );
		self::back( 'prodotti' );
	}

	public static function do_clear_log() {
		self::guard( 'ssfa_clear_log' );
		update_option( 'ssfa_log', array(), false );
		self::back( 'registro' );
	}

	/* ---------- AJAX: aggiornamento elenco ---------- */

	public static function ajax_start() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
		$r = SSFA_Sync::start_report();
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		wp_send_json_success( SSFA_Sync::state() );
	}

	/** Controlli: op=avvia oppure op=passo (un passo alla volta). */
	public static function ajax_controlli() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
		$st = 'avvia' === ( $_POST['op'] ?? '' ) ? SSFA_Monitor::avvia() : SSFA_Monitor::passo();
		wp_send_json_success(
			array(
				'status'  => $st['status'],
				'attesa'  => ! empty( $st['attesa'] ),
				'message' => $st['message'],
			)
		);
	}

	/** Segnalazione alla sede GLS: op anteprima (pagina HTML) o invia. */
	public static function ajax_gls() {
		self::ajax_guard();
		@set_time_limit( 120 ); // phpcs:ignore
		if ( 'invia' === ( $_REQUEST['op'] ?? '' ) ) {
			$r = SSFA_Spedizioni::invia_gls();
			is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success();
		}
		if ( 'invia_sedi' === ( $_REQUEST['op'] ?? '' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
			$r = SSFA_Spedizioni::invia_sedi();
			is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( $r );
		}
		if ( 'sede_salva' === ( $_REQUEST['op'] ?? '' ) ) {
			SSFA_Spedizioni::salva_sede( sanitize_text_field( wp_unslash( $_REQUEST['sede'] ?? '' ) ), sanitize_text_field( wp_unslash( $_REQUEST['email'] ?? '' ) ) );
			wp_safe_redirect( wp_nonce_url( admin_url( 'admin-ajax.php?action=ssfa_gls&op=anteprima_sedi' ), 'ssfa_ajax' ) );
			exit;
		}
		if ( 'nota_sede' === ( $_REQUEST['op'] ?? '' ) ) {
			SSFA_Spedizioni::salva_nota_sede( sanitize_text_field( wp_unslash( $_REQUEST['trk'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_REQUEST['nota'] ?? '' ) ) );
			wp_safe_redirect( wp_nonce_url( admin_url( 'admin-ajax.php?action=ssfa_gls&op=anteprima_sedi' ), 'ssfa_ajax' ) );
			exit;
		}
		if ( 'anteprima_sedi' === ( $_REQUEST['op'] ?? '' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
			$sedi = SSFA_Spedizioni::email_sedi( SSFA_Spedizioni::dati()['pacchi'] );
			$s    = ssfa_settings();
			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!doctype html><meta charset="utf-8"><title>Anteprima mail alle sedi GLS</title><body style="margin:20px;background:#fff;font:13px sans-serif">'; // phpcs:ignore
			if ( ! $sedi ) {
				echo 'Nessuna giacenza o problema da segnalare alle sedi (quelli segnalati negli ultimi 2 giorni non si rimandano).';
				exit;
			}
			echo '<h2 style="margin:0 0 6px">🏢 Mail alle sedi GLS di destinazione (' . count( $sedi ) . ')</h2><p style="color:#475467">Una mail per sede, Cc: ' . esc_html( implode( ', ', SSFA_Spedizioni::cc_sedi() ) ) . '. L\'email della sede è nomesede@gls-italy.com, verificata sul server di posta GLS; se manca o è sbagliata scrivila qui sotto.</p>';
			foreach ( $sedi as $sede => $x ) {
				$f = '<form method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" style="display:inline-flex;gap:4px;margin-left:8px"><input type="hidden" name="action" value="ssfa_gls"><input type="hidden" name="op" value="sede_salva"><input type="hidden" name="_ajax_nonce" value="' . esc_attr( wp_create_nonce( 'ssfa_ajax' ) ) . '"><input type="hidden" name="sede" value="' . esc_attr( $sede ) . '"><input type="text" name="email" value="' . esc_attr( $x['email'] ) . '" placeholder="email della sede (più indirizzi separati da virgola)" style="width:420px"><button>Salva</button></form>';
				echo '<div style="border:1px solid #dcdcde;border-left:4px solid ' . ( $x['email'] ? '#061ab1' : '#b42318' ) . ';padding:10px 12px;margin:14px 0"><p style="margin:0 0 4px"><b>' . esc_html( $sede ) . '</b> · A: ' . ( $x['email'] ? esc_html( $x['email'] ) : '<b style="color:#b42318">email non trovata: non verrà inviata</b>' ) . $f . '</p><p style="margin:0 0 8px;color:#475467">' . esc_html( $x['info'] ) . '<br>Oggetto: <b>' . esc_html( $x['oggetto'] ) . '</b></p>' . implode( '', array_map( fn( $p ) => '<form method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" style="display:flex;gap:4px;align-items:center;margin:2px 0"><input type="hidden" name="action" value="ssfa_gls"><input type="hidden" name="op" value="nota_sede"><input type="hidden" name="_ajax_nonce" value="' . esc_attr( wp_create_nonce( 'ssfa_ajax' ) ) . '"><input type="hidden" name="trk" value="' . esc_attr( $p['tracking'] ) . '"><small style="width:110px">' . esc_html( $p['tracking'] ) . '</small><input type="text" name="nota" value="' . esc_attr( ( (array) get_option( SSFA_Spedizioni::NOTE_SEDE, array() ) )[ $p['tracking'] ] ?? '' ) . '" placeholder="nota per la sede (facoltativa)" style="width:520px"><button>Salva nota</button></form>', $x['pacchi'] ) ) . '<hr>' . $x['html'] . '</div>'; // phpcs:ignore
			}
			exit;
		}
		$m = SSFA_Spedizioni::email_gls( SSFA_Spedizioni::dati()['pacchi'] );
		$s = ssfa_settings();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><meta charset="utf-8"><title>Anteprima email GLS</title><body style="margin:20px;background:#fff">'; // phpcs:ignore
		echo $m ? '<p style="font:13px sans-serif;color:#475467">A: ' . esc_html( $s['gls_email'] ) . ( $s['gls_email_cc'] ? ' · Cc: ' . esc_html( $s['gls_email_cc'] ) : '' ) . '<br>Oggetto: <b>' . esc_html( $m['oggetto'] ) . '</b></p><hr>' . $m['html'] : 'Niente da segnalare.'; // phpcs:ignore
		exit;
	}

	/** Aggiorna ora le spedizioni: op avvia (legge gli ordini) poi passo finché la coda non è vuota. */
	public static function ajax_spedizioni() {
		self::ajax_guard();
		@set_time_limit( 120 ); // phpcs:ignore
		$d = 'avvia' === ( $_POST['op'] ?? '' ) ? SSFA_Spedizioni::avvia( false ) : SSFA_Spedizioni::passo();
		if ( is_wp_error( $d ) ) {
			wp_send_json_error( $d->get_error_message() );
		}
		wp_clear_scheduled_hook( 'ssfa_cron_spedizioni_passo' ); // i passi li fa la pagina
		wp_send_json_success(
			array(
				'resta' => count( $d['coda'] ),
				'msg'   => $d['messaggio'],
			)
		);
	}

	/** Avvia l'importazione di un anno passato (prosegue da sola in background). */
	public static function ajax_storico() {
		self::ajax_guard();
		$anno = (int) ( $_POST['anno'] ?? 0 );
		if ( $anno < (int) current_time( 'Y' ) - 2 || $anno >= (int) current_time( 'Y' ) ) {
			wp_send_json_error( 'Anno non valido.' );
		}
		$d = SSFA_Vendite::storico_avvia( $anno );
		wp_send_json_success( $d['messaggio'] . ' Prosegue da solo: ricarica la pagina per vedere l\'avanzamento.' );
	}

	/** Importa ora le vendite Amazon, un passo alla volta. */
	public static function ajax_vendite() {
		self::ajax_guard();
		@set_time_limit( 120 ); // phpcs:ignore
		$d = SSFA_Vendite::passo();
		wp_clear_scheduled_hook( 'ssfa_cron_vendite_extra' ); // i passi li fa la pagina
		wp_send_json_success(
			array(
				'finito' => ! empty( $d['finito'] ) || empty( ssfa_settings()['vendite_on'] ),
				'msg'    => $d['messaggio'],
			)
		);
	}

	/** Salva l'accesso a Sell&Send, entra e legge il telefono dell'ultimo pacco GLS. */
	public static function ajax_ss_prova() {
		self::ajax_guard();
		$o     = get_option( 'ssfa_settings', array() );
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		if ( ! $email ) {
			wp_send_json_error( 'Scrivi l\'email di accesso a Sell&Send.' );
		}
		$o['ss_email'] = $email;
		if ( '' !== (string) ( $_POST['password'] ?? '' ) ) {
			$o['ss_password'] = SSFA_Spedireonline::cifra( (string) wp_unslash( $_POST['password'] ) );
		}
		if ( empty( $o['ss_password'] ) ) {
			wp_send_json_error( 'Scrivi la password di Sell&Send.' );
		}
		update_option( 'ssfa_settings', $o, false );
		delete_transient( 'ssfa_ss_cookie' );
		$c = SSFA_Sellsend::login();
		if ( is_wp_error( $c ) ) {
			wp_send_json_error( $c->get_error_message() );
		}
		$tr = '';
		foreach ( array_reverse( SSFA_Spedizioni::dati()['pacchi'] ) as $p ) {
			if ( $p['tracking'] && preg_match( '/gls/i', $p['corriere'] ) ) {
				$tr = $p['tracking'];
				break;
			}
		}
		if ( ! $tr ) {
			wp_send_json_success( 'Accesso riuscito.' );
		}
		$d = SSFA_Sellsend::destinatario( $tr );
		if ( is_wp_error( $d ) ) {
			wp_send_json_error( 'Accesso riuscito, ma la spedizione ' . $tr . ' non è leggibile: ' . $d->get_error_message() );
		}
		wp_send_json_success( 'Accesso riuscito. Spedizione ' . $tr . ': telefono ' . ( $d['tel'] ? 'letto' : 'non trovato' ) . ', destinatario ' . ( $d['nome'] ? 'letto' : 'non trovato' ) . '.' );
	}

	/** Salva e prova i dati del web service etichette GLS (legge solo l'elenco spedizioni). */
	public static function ajax_gls_prova() {
		self::ajax_guard();
		$o                     = get_option( 'ssfa_settings', array() );
		$o['gls_sede']         = strtoupper( substr( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['sede'] ?? ( $o['gls_sede'] ?? '' ) ) ), 0, 2 ) );
		$o['gls_ws_cliente']   = preg_replace( '/\D/', '', (string) wp_unslash( $_POST['cliente'] ?? '' ) );
		$o['gls_ws_contratto'] = preg_replace( '/\D/', '', (string) wp_unslash( $_POST['contratto'] ?? '' ) );
		$p                     = trim( (string) wp_unslash( $_POST['password'] ?? '' ) ); // phpcs:ignore
		$o['gls_ws_pass']      = '' === $o['gls_ws_cliente'] ? '' : ( '' === $p ? ( $o['gls_ws_pass'] ?? '' ) : SSFA_Spedireonline::cifra( $p ) );
		update_option( 'ssfa_settings', $o, false );
		if ( ! SSFA_Gls::attivo() ) {
			wp_send_json_error( 'Servono sigla sede, codice cliente, password e codice contratto.' );
		}
		$r = SSFA_Gls::prova();
		is_wp_error( $r ) ? wp_send_json_error( 'GLS: ' . $r->get_error_message() ) : wp_send_json_success( sprintf( 'Accesso GLS riuscito: %d spedizioni negli ultimi 40 giorni sul web service. Nessuna spedizione creata.', $r ) );
	}

	/** Token API spedireonline scritto nel campo: vuoto = tieni quello salvato, "-" = toglilo. */
	public static function token_da_post( $vecchio, $campo = 'so_token' ) {
		$t = trim( (string) wp_unslash( $_POST[ $campo ] ?? '' ) ); // phpcs:ignore
		if ( '' === $t ) {
			return (string) $vecchio;
		}
		return '-' === $t ? '' : SSFA_Spedireonline::cifra( preg_replace( '/\s+/', '', $t ) );
	}

	/** Prova il token API e/o l'accesso a spedireonline e legge l'ultimo pacco SDA. */
	public static function ajax_so_prova() {
		self::ajax_guard();
		$o             = get_option( 'ssfa_settings', array() );
		$o['so_token'] = self::token_da_post( $o['so_token'] ?? '', 'token' );
		update_option( 'ssfa_settings', $o, false );
		$ldv = '';
		foreach ( array_reverse( SSFA_Spedizioni::dati()['pacchi'] ) as $p ) {
			if ( $p['tracking'] && preg_match( '/sda|poste/i', $p['corriere'] ) ) {
				$ldv = $p['tracking'];
				break;
			}
		}
		$api = '';
		if ( ! empty( $o['so_token'] ) ) {
			delete_transient( 'ssfa_so_api' );
			$r   = $ldv ? SSFA_Spedireonline::api_eventi( $ldv, false ) : SSFA_Spedireonline::api_prova();
			$api = is_wp_error( $r ) ? '❌ API: ' . $r->get_error_message() : ( $ldv ? sprintf( '✅ API: spedizione %s, %d passaggi, ultimo «%s».', $ldv, count( $r['ev'] ), $r['ev'][0][2] ?? '-' ) : '✅ API: token valido.' );
		}
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		if ( ! $email && $api ) {
			wp_send_json_success( $api );
		}
		$o = get_option( 'ssfa_settings', array() );
		if ( ! $email ) {
			wp_send_json_error( 'Scrivi l\'email di accesso a spedireonline.' );
		}
		$o['so_email'] = $email;
		if ( '' !== (string) ( $_POST['password'] ?? '' ) ) {
			$o['so_password'] = SSFA_Spedireonline::cifra( (string) wp_unslash( $_POST['password'] ) );
		}
		if ( empty( $o['so_password'] ) ) {
			wp_send_json_error( 'Scrivi la password di spedireonline.' );
		}
		update_option( 'ssfa_settings', $o, false );
		delete_transient( 'ssfa_so_cookie' );
		$c = SSFA_Spedireonline::login();
		if ( is_wp_error( $c ) ) {
			wp_send_json_error( trim( $api . ' Portale: ' . $c->get_error_message() ) );
		}
		if ( ! $ldv ) {
			wp_send_json_success( trim( $api . ' Portale: accesso riuscito.' ) );
		}
		$r = SSFA_Spedireonline::eventi( $ldv );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( trim( $api . ' Portale: accesso riuscito, ma la spedizione ' . $ldv . ' non è leggibile: ' . $r->get_error_message() ) );
		}
		wp_send_json_success( trim( $api . sprintf( ' Portale: accesso riuscito, %d passaggi, destinatario %s.', count( $r['ev'] ), ! empty( $r['prova']['Destinatario'] ) ? 'letto' : 'non letto' ) ) );
	}

	private static function ajax_guard() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
	}

	/** Verifica o applica un nuovo titolo su Amazon. */
	public static function ajax_titolo() {
		self::ajax_guard();
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		$r   = SSFA_Monitor::correggi_titolo( $sku, sanitize_text_field( wp_unslash( $_POST['titolo'] ?? '' ) ), 'applica' !== ( $_POST['op'] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		wp_send_json_success( 'applica' === ( $_POST['op'] ?? '' ) ? '✅ Titolo inviato ad Amazon (visibile entro qualche ora).' : '✅ Amazon accetta questo titolo.' );
	}

	public static function ajax_ignora() {
		self::ajax_guard();
		SSFA_Monitor::ignora( sanitize_text_field( wp_unslash( $_POST['codice'] ?? '' ) ), '0' !== ( $_POST['si'] ?? '1' ) );
		wp_send_json_success();
	}

	/** Salva il prezzo di acquisto di uno SKU (vuoto = cancella). */
	public static function ajax_costo() {
		self::ajax_guard();
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		SSFA_Monitor::salva_costo( $sku, sanitize_text_field( wp_unslash( $_POST['costo'] ?? '' ) ) );
		// Spedizione + imballo propri del prodotto (vuoto = valore medio).
		if ( isset( $_POST['sped'] ) ) {
			$sp = (array) get_option( 'ssfa_sped_sku', array() );
			$v  = trim( str_replace( ',', '.', (string) wp_unslash( $_POST['sped'] ) ) );
			if ( '' === $v || ! is_numeric( $v ) ) {
				unset( $sp[ $sku ] );
			} else {
				$sp[ $sku ] = round( max( 0, (float) $v ), 2 );
			}
			update_option( 'ssfa_sped_sku', $sp, false );
		}
		list( $c, , $manca ) = SSFA_Monitor::costo_di( $sku );
		wp_send_json_success( $manca ? 'manca il costo di: ' . implode( ', ', $manca ) : ( null === $c ? '' : '= ' . number_format_i18n( $c, 2 ) . ' €' ) );
	}

	/** Quantità scritta a mano → Amazon (e sito). */
	/** Segna (o toglie) un prodotto come fuori produzione. */
	public static function ajax_eol() {
		self::ajax_guard();
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		if ( '' === $sku ) {
			wp_send_json_error( 'SKU mancante' );
		}
		SSFA_Monitor::segna_eol( $sku, ! empty( $_POST['si'] ) );
		wp_send_json_success( ! empty( $_POST['si'] ) ? 'Segnato fuori produzione' : 'Tornato tra i prodotti controllati' );
	}

	public static function ajax_qta() {
		self::ajax_guard();
		$r = SSFA_Stock::imposta( sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) ), (int) ( $_POST['qta'] ?? 0 ) );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		wp_send_json_success( 'Aggiornato su Amazon' );
	}

	/** Aggiunge (o aggiorna) un solo articolo base e restituisce l'elenco. */
	public static function ajax_articolo_nuovo() {
		self::ajax_guard();
		$righe = array();
		foreach ( SSFA_Monitor::articoli() as $cod => $a ) {
			$righe[] = array( 'codice' => $cod, 'nome' => $a['nome'], 'costo' => $a['costo'] );
		}
		$righe[] = array(
			'codice' => sanitize_text_field( wp_unslash( $_POST['codice'] ?? '' ) ),
			'nome'   => sanitize_text_field( wp_unslash( $_POST['nome'] ?? '' ) ),
			'costo'  => sanitize_text_field( wp_unslash( $_POST['costo'] ?? '' ) ),
		);
		SSFA_Monitor::salva_articoli( $righe );
		$out = array();
		foreach ( SSFA_Monitor::articoli() as $cod => $a ) {
			$out[] = array( 'c' => $cod, 'n' => $a['nome'], 'v' => $a['costo'] );
		}
		wp_send_json_success( $out );
	}

	public static function ajax_articoli() {
		self::ajax_guard();
		$righe = json_decode( wp_unslash( $_POST['righe'] ?? '[]' ), true );
		SSFA_Monitor::salva_articoli( is_array( $righe ) ? $righe : array() );
		wp_send_json_success( count( SSFA_Monitor::articoli() ) . ' articoli salvati.' );
	}

	/** Salva corriere, imballaggio e invio FBA dalla scheda Controlli. */
	public static function ajax_logistica() {
		self::ajax_guard();
		$s = get_option( 'ssfa_settings', array() );
		foreach ( array( 'sped_pacco', 'imb_pacco', 'fba_invio', 'fba_invio_leggero' ) as $k ) {
			$s[ $k ] = round( max( 0, (float) str_replace( ',', '.', wp_unslash( $_POST[ $k ] ?? 0 ) ) ), 2 );
		}
		$s['fba_leggeri'] = sanitize_text_field( wp_unslash( $_POST['fba_leggeri'] ?? '' ) );
		update_option( 'ssfa_settings', $s, false );
		wp_send_json_success( 'Salvato.' );
	}

	/** Nuovo prezzo Amazon: op=calcola (simulazione) oppure op=applica. */
	public static function ajax_prezzo() {
		self::ajax_guard();
		@set_time_limit( 60 ); // phpcs:ignore
		$sku = sanitize_text_field( wp_unslash( $_POST['sku'] ?? '' ) );
		$sito = 'sito' === ( $_POST['canale'] ?? '' );
		if ( 'applica' === ( $_POST['op'] ?? '' ) ) {
			$r = $sito ? SSFA_Monitor::applica_prezzo_sito( $sku, (float) ( $_POST['prezzo'] ?? 0 ) ) : SSFA_Monitor::applica_prezzo( $sku, (float) ( $_POST['prezzo'] ?? 0 ) );
			is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( array( 'msg' => $r ) );
		}
		$req = sanitize_text_field( wp_unslash( $_POST['richiesta'] ?? '' ) );
		$r   = $sito ? SSFA_Monitor::simula_prezzo_sito( $sku, $req ) : SSFA_Monitor::simula_prezzo( $sku, $req );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		$eur = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';
		wp_send_json_success(
			array(
				'prezzo' => $r['prezzo'],
				'msg'    => $eur( $r['prezzo'] ) . ( $sito ? '' : ' → commissioni ' . $eur( $r['commissioni'] ) ) . ( null === $r['utile'] ? '' : sprintf( ', utile %s (%s%%)', $eur( $r['utile'] ), number_format_i18n( $r['margine'], 1 ) ) ),
			)
		);
	}

	public static function ajax_proponi() {
		self::ajax_guard();
		wp_send_json_success( SSFA_Monitor::proponi_composizioni() . ' composizioni proposte.' );
	}

	public static function ajax_poll() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
		wp_send_json_success( SSFA_Sync::poll_report() );
	}

	/* ---------- Campo nella scheda prodotto ---------- */

	public static function product_field() {
		global $product_object;
		$asin = $product_object ? $product_object->get_meta( '_ssfa_asin' ) : '';
		woocommerce_wp_select(
			array(
				'id'          => '_ssfa_mode',
				'label'       => 'Prezzo Amazon',
				'value'       => $product_object ? $product_object->get_meta( '_ssfa_mode' ) : '',
				'options'     => array(
					''       => 'Predefinito (impostazioni Amazon Sync)',
					'amazon' => 'Comanda Amazon (Amazon → sito)',
					'site'   => 'Comanda il sito (sito → Amazon)',
					'off'    => 'Non sincronizzare',
				),
				'desc_tip'    => true,
				'description' => 'Collegamento tramite SKU uguale su sito e Amazon.' . ( $asin ? ' ASIN: ' . $asin : '' ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_ssfa_prezzo_fisso',
				'label'       => 'Prezzo sito fissato a mano',
				'value'       => $product_object && $product_object->get_meta( '_ssfa_prezzo_fisso' ) ? 'yes' : 'no',
				'description' => 'Anche se comanda Amazon, il prezzo del sito non viene cambiato (scorte e ordini restano collegati).',
			)
		);
	}

	public static function product_save( $product ) {
		if ( isset( $_POST['_ssfa_mode'] ) ) {
			$m = sanitize_key( wp_unslash( $_POST['_ssfa_mode'] ) );
			$product->update_meta_data( '_ssfa_mode', in_array( $m, array( 'amazon', 'site', 'off' ), true ) ? $m : '' );
			if ( empty( $_POST['_ssfa_prezzo_fisso'] ) ) {
				$product->delete_meta_data( '_ssfa_prezzo_fisso' );
			} else {
				$product->update_meta_data( '_ssfa_prezzo_fisso', 1 );
			}
		}
	}
}
