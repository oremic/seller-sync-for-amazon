<?php
/**
 * Etichette (SDA e, con SSFA_Gls, GLS) dall'area di preparazione di spedireonline (API con il token BSSI-TokenKey):
 * spedizioni in attesa da selezionare, generazione delle lettere di vettura, stampa delle etichette
 * (PDF unico o ZPL per stampante termica) e prenotazione del ritiro. Tutto parte solo dai pulsanti.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Etichette {

	const BASE   = 'https://web.spedireonline.cloud/globaltrs/api/v1/preparazione';
	const SLUG   = 'ssfa-etichette';
	const PRONTE = 'ssfa_so_pronte';
	const TEL    = 'ssfa_so_tel';

	public static function init() {
		add_action( 'wp_ajax_ssfa_etichette', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_ssfa_etichette_file', array( __CLASS__, 'file' ) );
		add_action( 'admin_post_ssfa_conferme', array( __CLASS__, 'conferme' ) );
	}

	/* ---------- Conferme d'ordine A4 (stampante da ufficio) ---------- */

	/** PDF A4 con una conferma d'ordine per pagina delle spedizioni scelte (id spedireonline o tracking GLS). */
	public static function conferme() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$ids = array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $_GET['ids'] ?? '' ) ) ) ) );
		$gls = class_exists( 'SSFA_Gls' ) ? (array) get_option( SSFA_Gls::OPZ, array() ) : array();
		$trk = array();
		foreach ( explode( ',', (string) ( $_GET['trk'] ?? '' ) ) as $t ) {
			$t = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $t ) );
			if ( isset( $gls[ $t ] ) ) {
				$trk[ (int) $gls[ $t ]['so'] ] = $t;
				$ids[]                         = (int) $gls[ $t ]['so'];
			}
		}
		$ids = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 200 );
		if ( ! $ids ) {
			wp_die( 'Seleziona almeno un ordine.' );
		}
		// Tracking GLS anche per gli ordini scelti da "Da generare" o da SDA.
		foreach ( $gls as $t => $x ) {
			if ( ! isset( $trk[ (int) ( $x['so'] ?? 0 ) ] ) ) {
				$trk[ (int) ( $x['so'] ?? 0 ) ] = $t;
			}
		}
		$att    = self::in_attesa();
		$att    = is_wp_error( $att ) ? array() : array_column( $att, null, 'id' );
		$pronte = (array) get_option( self::PRONTE, array() );
		$pagine = array();
		foreach ( $ids as $id ) {
			$s = $att[ $id ] ?? null;
			$g = isset( $trk[ $id ] ) ? $gls[ $trk[ $id ] ] : array();
			$p = $pronte[ $id ] ?? array();
			if ( ! $s && ! $g && ! $p ) {
				continue;
			}
			$d        = (array) ( $s['destinatario'] ?? array() );
			$pagine[] = array(
				'rif'   => (string) ( $s['riferimento'] ?? $g['rif'] ?? $p['rif'] ?? $id ),
				'data'  => (string) ( $s['inserita'] ?? $g['ora'] ?? $p['data'] ?? '' ),
				'nome'  => (string) ( $d['ragioneSociale'] ?? $g['nome'] ?? $p['nome'] ?? '' ),
				'ind'   => (string) ( $d['indirizzo'] ?? $g['ind'] ?? '' ),
				'loc'   => $d ? trim( ( $d['cap'] ?? '' ) . ' ' . ( $d['localita'] ?? '' ) . ( ! empty( $d['provincia'] ) ? ' (' . $d['provincia'] . ')' : '' ) ) : (string) ( $g['loc'] ?? $p['loc'] ?? '' ),
				'prod'  => (string) ( $s['prodotto'] ?? $s['contenuto'] ?? $g['prod'] ?? '' ),
				'colli' => (int) ( $s['colli'] ?? $g['colli'] ?? $p['colli'] ?? 1 ),
				'cod'   => (float) ( $s['contrassegno'] ?? 0 ),
				'sped'  => isset( $trk[ $id ] ) ? 'GLS ' . $trk[ $id ] : ( ! empty( $p['ldv'] ) ? trim( ( $p['corriere'] ?: 'SDA' ) . ' ' . $p['ldv'] ) : '' ),
			);
		}
		if ( ! $pagine ) {
			wp_die( 'Dati degli ordini non trovati.' );
		}
		if ( ! empty( $_GET['amz'] ) ) {
			// Distinta di imballaggio ufficiale di Seller Central (si apre già pronta per la stampa).
			$rif = array_values( array_unique( array_filter( array_column( $pagine, 'rif' ), fn( $r ) => preg_match( '/^\d{3}-\d{7}-\d{7}$/', $r ) ) ) );
			if ( ! $rif ) {
				wp_die( 'Nessun ordine Amazon tra quelli selezionati: per gli ordini del sito usa "Conferma A4 (sito)".' );
			}
			wp_redirect( 'https://sellercentral.amazon.it/orders/packing-slip?orderId=' . implode( ',', array_slice( $rif, 0, 50 ) ) ); // phpcs:ignore
			exit;
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="conferme-ordine-' . current_time( 'Y-m-d-His' ) . '.pdf"' );
		echo self::pdf_a4( $pagine ); // phpcs:ignore
		exit;
	}

	/** PDF A4 essenziale (Helvetica), una pagina per ordine. */
	private static function pdf_a4( $pagine ) {
		$enc  = fn( $t ) => str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), (string) mb_convert_encoding( (string) $t, 'Windows-1252', 'UTF-8' ) );
		$neg  = get_bloginfo( 'name' );
		$indn = trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_address_2', '' ) );
		$locn = trim( get_option( 'woocommerce_store_postcode', '' ) . ' ' . get_option( 'woocommerce_store_city', '' ) );
		$sito = preg_replace( '#^https?://#', '', home_url() );
		$flussi = array();
		foreach ( $pagine as $o ) {
			$cs = '';
			$y  = 800;
			$tx = function ( $t, $x, $size, $bold = false ) use ( &$cs, &$y, $enc ) {
				$cs .= sprintf( "BT /%s %.1F Tf %.1F %.1F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $enc( $t ) );
			};
			$tx( $neg, 50, 18, true );
			$y -= 16;
			$tx( trim( $indn . ( '' !== $locn ? ' - ' . $locn : '' ) . ' - ' . $sito, ' -' ), 50, 9 );
			$y = 800;
			$tx( 'CONFERMA D\'ORDINE', 380, 14, true );
			$y -= 18;
			$tx( 'Ordine ' . $o['rif'], 380, 10, true );
			$y -= 14;
			$tx( 'Data ' . ( '' !== $o['data'] ? wp_date( 'd/m/Y', strtotime( $o['data'] ) ) : wp_date( 'd/m/Y' ) ), 380, 10 );
			if ( preg_match( '/^\d{3}-\d{7}-\d{7}$/', $o['rif'] ) ) {
				$y -= 14;
				$tx( 'Canale: Amazon', 380, 10 );
			}
			$y   = 720;
			$cs .= "0.5 w 50 735 m 545 735 l S\n";
			$tx( 'Spedire a', 50, 9, true );
			$y -= 16;
			$tx( $o['nome'], 50, 12, true );
			foreach ( array( $o['ind'], $o['loc'] ) as $r ) {
				if ( '' !== trim( $r ) ) {
					$y -= 15;
					$tx( $r, 50, 11 );
				}
			}
			// Tabella articoli.
			$y  -= 34;
			$cs .= sprintf( "0.93 g 50 %.1F 495 20 re f 0 g\n", $y - 6 );
			$tx( 'Q.ta', 58, 10, true );
			$tx( 'Articolo', 110, 10, true );
			$y -= 8;
			$prodotti = array_filter( array_map( 'trim', explode( ';', $o['prod'] ) ) );
			foreach ( $prodotti ?: array( '(articoli non disponibili)' ) as $pr ) {
				$q = '1';
				if ( preg_match( '/^(\d+)\s*pz\s*\|\s*(.*)$/i', $pr, $m ) ) {
					$q  = $m[1];
					$pr = $m[2];
				}
				$y -= 18;
				$tx( $q, 62, 11, true );
				foreach ( explode( "\n", wordwrap( $pr, 82, "\n", true ) ) as $k => $r ) {
					if ( $k ) {
						$y -= 14;
					}
					$tx( $r, 110, 10.5 );
				}
				$y  -= 8;
				$cs .= sprintf( "0.3 w 50 %.1F m 545 %.1F l S\n", $y, $y );
				if ( $y < 160 ) {
					break;
				}
			}
			$y -= 30;
			$tx( 'Colli: ' . $o['colli'] . ( $o['cod'] > 0 ? '     Contrassegno: ' . number_format_i18n( $o['cod'], 2 ) . ' EUR' : '' ), 50, 10 );
			if ( '' !== $o['sped'] ) {
				$y -= 15;
				$tx( 'Spedizione: ' . $o['sped'], 50, 10 );
			}
			$y = 70;
			$cs .= "0.5 w 50 90 m 545 90 l S\n";
			$tx( 'Grazie per il tuo ordine! Per qualsiasi necessità contattaci indicando il numero d\'ordine.', 50, 9 );
			$flussi[] = $cs;
		}
		$n   = count( $flussi );
		$obj = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
		);
		$kids = array();
		foreach ( $flussi as $i => $cs ) {
			$pg         = 5 + $i * 2;
			$kids[]     = $pg . ' 0 R';
			$obj[ $pg ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ( $pg + 1 ) . ' 0 R >>';
			$obj[ $pg + 1 ] = '<< /Length ' . strlen( $cs ) . " >>\nstream\n" . $cs . 'endstream';
		}
		$obj[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $n . ' >>';
		ksort( $obj );
		$pdf = "%PDF-1.4\n";
		$off = array();
		foreach ( $obj as $k => $b ) {
			$off[ $k ] = strlen( $pdf );
			$pdf      .= $k . " 0 obj\n" . $b . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= "xref\n0 " . ( count( $obj ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $off as $o2 ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o2 );
		}
		return $pdf . "trailer\n<< /Size " . ( count( $obj ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%EOF\n";
	}

	public static function attivo() {
		return class_exists( 'SSFA_Spedireonline' ) && SSFA_Spedireonline::api_attiva();
	}

	/* ---------- API area di preparazione ---------- */

	/** Chiamata all'API: array decodificato, oppure array( raw, tipo, mancanti ) per i file; WP_Error se fallisce. */
	private static function api( $metodo, $percorso, $corpo = null, $timeout = 30, $file = false ) {
		$arg = array(
			'method'  => $metodo,
			'timeout' => $timeout,
			'headers' => array(
				'BSSI-TokenKey' => SSFA_Spedireonline::decifra( ssfa_settings()['so_token'] ),
				'Accept'        => $file ? '*/*' : 'application/json',
			),
		);
		if ( null !== $corpo ) {
			$arg['headers']['Content-Type'] = 'application/json';
			$arg['body']                    = wp_json_encode( $corpo );
		}
		$r = wp_remote_request( self::BASE . $percorso, $arg );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = wp_remote_retrieve_body( $r );
		$tipo = (string) wp_remote_retrieve_header( $r, 'content-type' );
		if ( $file && 200 === $code && false === stripos( $tipo, 'json' ) ) {
			return array(
				'raw'      => $body,
				'tipo'     => $tipo,
				'mancanti' => (string) wp_remote_retrieve_header( $r, 'x-etichette-mancanti' ),
			);
		}
		$b = json_decode( $body, true );
		if ( ! is_array( $b ) ) {
			return new WP_Error( 'ssfa_et', 'Risposta non valida da spedireonline (HTTP ' . $code . ').' );
		}
		if ( empty( $b['ok'] ) ) {
			return new WP_Error( 'ssfa_et', ( $b['codice'] ?? 'ERRORE' ) . ': ' . ( $b['message'] ?? 'errore' ) );
		}
		return $b;
	}

	/** Spedizioni in attesa (IN_PREPARAZIONE o ERRORE). */
	public static function in_attesa() {
		$tutte = array();
		for ( $p = 1; $p <= 5; $p++ ) {
			$b = self::api( 'GET', '/spedizioni?perPagina=200&pagina=' . $p );
			if ( is_wp_error( $b ) ) {
				return $b;
			}
			$tutte = array_merge( $tutte, (array) ( $b['spedizioni'] ?? array() ) );
			if ( count( $tutte ) >= (int) ( $b['totale'] ?? 0 ) || empty( $b['spedizioni'] ) ) {
				break;
			}
		}
		return $tutte;
	}

	const SIGLE = 'AG,AL,AN,AO,AP,AQ,AR,AT,AV,BA,BG,BI,BL,BN,BO,BR,BS,BT,BZ,CA,CB,CE,CH,CL,CN,CO,CR,CS,CT,CZ,EN,FC,FE,FG,FI,FM,FR,GE,GO,GR,IM,IS,KR,LC,LE,LI,LO,LT,LU,MB,MC,ME,MI,MN,MO,MS,MT,NA,NO,NU,OR,PA,PC,PD,PE,PG,PI,PN,PO,PR,PT,PU,PV,PZ,RA,RC,RE,RG,RI,RM,RN,RO,SA,SI,SO,SP,SR,SS,SU,SV,TA,TE,TN,TO,TP,TR,TS,TV,UD,VA,VB,VC,VE,VI,VR,VT,VV';

	/** La provincia è una sigla italiana valida? */
	public static function provincia_ok( $p ) {
		return in_array( strtoupper( trim( (string) $p ) ), explode( ',', self::SIGLE ), true );
	}

	/**
	 * Stato su Amazon degli ordini in attesa (per non spedire due volte quelli già partiti con un altro corriere):
	 * riferimento => array( st, corr, trk ). Una lettura della lista ordini, tenuta 10 minuti.
	 */
	public static function stato_amazon( $att ) {
		$rif = array();
		$da  = time();
		foreach ( (array) $att as $s ) {
			if ( preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) ( $s['riferimento'] ?? '' ) ) ) {
				$rif[ $s['riferimento'] ] = true;
				$da                       = min( $da, strtotime( (string) ( $s['inserita'] ?? 'now' ) ) ?: time() );
			}
		}
		if ( ! $rif || ! class_exists( 'SSFA_API' ) ) {
			return array();
		}
		$k   = 'ssfa_et_amz_' . md5( implode( ',', array_keys( $rif ) ) );
		$out = get_transient( $k );
		if ( is_array( $out ) ) {
			return $out;
		}
		$out   = array();
		$token = null;
		$giri  = 0;
		do {
			$q = array(
				'marketplaceIds'    => ssfa_settings()['marketplace_id'],
				'createdAfter'      => gmdate( 'Y-m-d\TH:i:s\Z', $da - 20 * DAY_IN_SECONDS ),
				'includedData'      => 'PACKAGES,FULFILLMENT',
				'maxResultsPerPage' => 100,
			);
			if ( $token ) {
				$q['paginationToken'] = $token;
			}
			$r = SSFA_API::request( 'GET', '/orders/2026-01-01/orders', $q );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				return array(); // senza dati Amazon la pagina funziona come prima
			}
			foreach ( (array) ( $r['body']['orders'] ?? array() ) as $o ) {
				if ( isset( $rif[ $o['orderId'] ?? '' ] ) ) {
					$pk                    = ( $o['packages'] ?? array() )[0] ?? array();
					$out[ $o['orderId'] ] = array(
						'st'   => (string) ( $o['fulfillment']['fulfillmentStatus'] ?? '' ),
						'corr' => (string) ( $pk['carrier'] ?? '' ),
						'trk'  => (string) ( $pk['trackingNumber'] ?? '' ),
					);
				}
			}
			$token = $r['body']['pagination']['nextToken'] ?? null;
			if ( $token ) {
				usleep( 600000 );
			}
		} while ( $token && ++$giri < 10 );
		set_transient( $k, $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** Già spedito (o annullato) su Amazon: motivo da mostrare, altrimenti ''. */
	public static function gia_spedito( $s, $amz ) {
		static $gls = null;
		if ( null === $gls ) {
			$gls = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::da_so() : array();
		}
		if ( isset( $gls[ (int) ( $s['id'] ?? 0 ) ] ) ) {
			return 'etichetta GLS creata ' . $gls[ (int) $s['id'] ];
		}
		$a = $amz[ $s['riferimento'] ?? '' ] ?? null;
		if ( ! $a ) {
			return '';
		}
		if ( 'CANCELLED' === $a['st'] ) {
			return 'ordine annullato su Amazon';
		}
		if ( in_array( $a['st'], array( 'SHIPPED', 'PARTIALLY_SHIPPED' ), true ) ) {
			return 'già spedito' . ( $a['corr'] ? ' con ' . $a['corr'] : '' ) . ( $a['trk'] ? ' ' . $a['trk'] : '' );
		}
		return '';
	}

	/** Spedizioni con LDV generata da qui (ultimi 14 giorni): id => dati. */
	public static function pronte() {
		$p = (array) get_option( self::PRONTE, array() );
		$p = array_filter( $p, fn( $x ) => ( $x['data'] ?? '' ) >= gmdate( 'Y-m-d', time() - 14 * DAY_IN_SECONDS ) );
		uasort( $p, fn( $a, $b ) => strcmp( $b['data'], $a['data'] ) );
		return $p;
	}

	/** Pagina "Affidate": SDA con ritiro prenotato e GLS con giornata chiusa, fuori dalla pagina di lavoro. */
	private static function affidate() {
		echo '<p class="ssfa-sotto" style="font-size:14px">Spedizioni consegnate al corriere: SDA con il ritiro prenotato, GLS con la giornata chiusa. Lo stato della consegna si segue nella pagina Spedizioni.</p>';
		$p = array_filter( self::pronte(), fn( $x ) => '' !== $x['ritiro'] );
		printf( '<h2 style="margin-top:24px">🔵 SDA <span class="ssfa-pill verde">%d</span> <small>(ultimi 14 giorni)</small></h2>', count( $p ) );
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Riferimento</th><th>Destinatario</th><th>LDV</th><th class="num">Colli</th><th>Generata</th><th>Ritiro</th></tr></thead><tbody>';
		foreach ( $p as $x ) {
			printf(
				'<tr><td><strong>%s</strong></td><td>%s <small>%s</small></td><td><a href="%s" target="_blank">%s</a></td><td class="num">%d</td><td>%s</td><td><span class="ssfa-pill verde">%s</span></td></tr>',
				esc_html( $x['rif'] ),
				esc_html( $x['nome'] ),
				esc_html( $x['loc'] ),
				esc_url( SSFA_Spedizioni::link( $x['ldv'], 'SDA' ) ),
				esc_html( $x['ldv'] ),
				(int) $x['colli'],
				esc_html( gmdate( 'd/m', strtotime( $x['data'] ) ) ),
				esc_html( preg_match( '/^\d{4}-/', $x['ritiro'] ) ? gmdate( 'd/m', strtotime( $x['ritiro'] ) ) : $x['ritiro'] )
			);
		}
		if ( ! $p ) {
			echo '<tr><td colspan="6">Nessun ritiro SDA prenotato.</td></tr>';
		}
		echo '</tbody></table>';
		if ( class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ) {
			SSFA_Gls::affidate();
		}
	}

	/** Telefono e nome del destinatario di una lettera di vettura generata da qui (per avvisare il cliente). */
	public static function telefono( $ldv ) {
		return ( (array) get_option( self::TEL, array() ) )[ $ldv ] ?? null;
	}

	/* ---------- Azioni (solo dai pulsanti, con conferma) ---------- */

	public static function ajax() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::attivo() ) {
			wp_send_json_error( 'Permesso negato o token API mancante.' );
		}
		$op  = sanitize_key( $_POST['op'] ?? '' );
		$ids = array_values( array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? array() ) ) ) );
		if ( 'scarica' === $op ) {
			$n = self::api( 'GET', '/negozi' );
			if ( is_wp_error( $n ) ) {
				wp_send_json_error( $n->get_error_message() );
			}
			$fatti = array();
			foreach ( (array) ( $n['negozi'] ?? array() ) as $neg ) {
				if ( ! empty( $neg['scaricabile'] ) ) {
					$r       = self::api( 'POST', '/negozi/' . (int) $neg['id'] . '/scarica-ordini', new stdClass() );
					$msg     = is_wp_error( $r ) ? $r->get_error_message() : '';
					$fatti[] = $neg['nome'] . ( '' === $msg ? ' ✅' : ( false !== strpos( $msg, 'DATI_NON_VALIDI' ) ? ' ❌ collegamento da sistemare nel portale (Ordini → negozio)' : ' ❌ ' . $msg ) );
				}
			}
			wp_send_json_success( $fatti ? 'Scarico avviato: ' . implode( ', ', $fatti ) . '. Gli ordini compaiono tra qualche minuto: ricarica la pagina.' : 'Nessun negozio collegato da scaricare.' );
		}
		if ( ! $ids ) {
			wp_send_json_error( 'Seleziona almeno una spedizione.' );
		}
		if ( 'genera' === $op ) {
			self::genera( $ids );
		}
		if ( 'ritiro' === $op ) {
			self::ritiro( $ids );
		}
		if ( 'stampate' === $op || 'dastampare' === $op ) {
			$pr = (array) get_option( self::PRONTE, array() );
			foreach ( $ids as $id ) {
				if ( isset( $pr[ $id ] ) ) {
					$pr[ $id ]['stampata'] = 'stampate' === $op ? current_time( 'Y-m-d H:i:s' ) : '';
				}
			}
			update_option( self::PRONTE, $pr, false );
			wp_send_json_success( 'stampate' === $op ? 'Spostate in "Stampate".' : 'Rimesse in "Da stampare".' );
		}
		wp_send_json_error( 'Operazione sconosciuta.' );
	}

	private static function genera( $ids ) {
		// Dati dell'elenco per ricordare destinatario e telefono delle spedizioni generate.
		$info = array();
		$att  = self::in_attesa();
		foreach ( is_wp_error( $att ) ? array() : $att as $s ) {
			$info[ (int) $s['id'] ] = $s;
		}
		$amz  = self::stato_amazon( $info );
		$tolti = array();
		foreach ( $ids as $i => $id ) {
			$g = isset( $info[ $id ] ) ? self::gia_spedito( $info[ $id ], $amz ) : '';
			if ( '' !== $g ) {
				$tolti[] = ( $info[ $id ]['riferimento'] ?? $id ) . ' (' . $g . ')';
				unset( $ids[ $i ] );
			}
		}
		if ( ! $ids ) {
			wp_send_json_error( 'Nessuna generata: ' . implode( ' · ', $tolti ) );
		}
		$pronte = (array) get_option( self::PRONTE, array() );
		$tel    = (array) get_option( self::TEL, array() );
		$ok     = 0;
		$err    = $tolti ? array( 'saltate perché ' . implode( ' · ', $tolti ) ) : array();
		foreach ( array_chunk( array_values( $ids ), 100 ) as $pezzo ) {
			$b = self::api( 'POST', '/spedizioni/genera-ldv', array( 'ids' => $pezzo, 'includiPdf' => false ), 180 );
			if ( is_wp_error( $b ) ) {
				$err[] = $b->get_error_message();
				break;
			}
			foreach ( (array) ( $b['esiti'] ?? array() ) as $e ) {
				$id = (int) $e['id'];
				if ( ! in_array( $e['esito'] ?? '', array( 'OK', 'GIA_STAMPATA' ), true ) ) {
					$err[] = ( $info[ $id ]['riferimento'] ?? $id ) . ': ' . ( $e['messaggio'] ?? $e['esito'] ?? 'errore' );
					continue;
				}
				$s             = $info[ $id ] ?? array();
				$d             = (array) ( $s['destinatario'] ?? array() );
				$ldv           = (string) ( $e['numeroLdv'] ?? '' );
				$pronte[ $id ] = array(
					'ldv'      => $ldv,
					'corriere' => (string) ( $e['corriere'] ?? '' ),
					'rif'      => (string) ( $s['riferimento'] ?? $id ),
					'nome'     => (string) ( $d['ragioneSociale'] ?? '' ),
					'loc'      => trim( ( $d['localita'] ?? '' ) . ' ' . ( ! empty( $d['provincia'] ) ? '(' . $d['provincia'] . ')' : '' ) ),
					'colli'    => (int) ( $s['colli'] ?? 1 ),
					'data'     => current_time( 'Y-m-d' ),
					'ritiro'   => $pronte[ $id ]['ritiro'] ?? '',
				);
				$t = preg_replace( '/[^\d+]/', '', (string) ( $d['cellulare'] ?? $d['telefono'] ?? '' ) );
				if ( '' !== $ldv && '' !== $t ) {
					// Indirizzo completo ed email (per Amazon la mail ponte): servono per resi e ritiri dal cliente.
					$tel[ $ldv ] = array(
						'tel'   => $t,
						'nome'  => (string) ( $d['ragioneSociale'] ?? '' ),
						'data'  => current_time( 'Y-m-d' ),
						'rif'   => (string) ( $s['riferimento'] ?? '' ),
						'ind'   => (string) ( $d['indirizzo'] ?? '' ),
						'cap'   => (string) ( $d['cap'] ?? '' ),
						'loc'   => (string) ( $d['localita'] ?? '' ),
						'prov'  => (string) ( $d['provincia'] ?? '' ),
						'email' => (string) ( $d['email'] ?? '' ),
					);
				}
				++$ok;
			}
		}
		// Telefoni tenuti 13 mesi, come l'archivio delle consegne.
		$limite = gmdate( 'Y-m-d', strtotime( '-13 months' ) );
		$tel    = array_filter( $tel, fn( $x ) => ( $x['data'] ?? '' ) >= $limite );
		update_option( self::PRONTE, $pronte, false );
		update_option( self::TEL, $tel, false );
		if ( $err ) {
			wp_send_json_error( sprintf( '%d etichette generate. Non generate: %s', $ok, implode( ' · ', $err ) ) );
		}
		wp_send_json_success( sprintf( '%d etichette generate.', $ok ) );
	}

	private static function ritiro( $ids ) {
		$corpo = array( 'ids' => $ids );
		$data  = sanitize_text_field( wp_unslash( $_POST['data'] ?? '' ) ); // phpcs:ignore
		if ( preg_match( '/^\d{4}-\d\d-\d\d$/', $data ) ) {
			$corpo['data'] = $data;
		}
		$note = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ); // phpcs:ignore
		if ( '' !== $note ) {
			$corpo['note'] = mb_substr( $note, 0, 200 );
		}
		$b = self::api( 'POST', '/ritiri', $corpo, 60 );
		if ( is_wp_error( $b ) ) {
			wp_send_json_error( $b->get_error_message() );
		}
		$quando = (string) ( $b['data'] ?? $b['ritiro']['data'] ?? $data );
		$pronte = (array) get_option( self::PRONTE, array() );
		foreach ( $ids as $id ) {
			if ( isset( $pronte[ $id ] ) ) {
				$pronte[ $id ]['ritiro'] = '' !== $quando ? $quando : 'prenotato';
			}
		}
		update_option( self::PRONTE, $pronte, false );
		$cod = $b['codice'] ?? $b['codiceRitiro'] ?? $b['ritiro']['codice'] ?? '';
		wp_send_json_success( 'Ritiro prenotato' . ( '' !== $quando ? ' per il ' . $quando : '' ) . ( $cod ? ' (codice ' . $cod . ')' : '' ) . '.' );
	}

	/** Etichette delle spedizioni scelte: un PDF unico, oppure ZPL per stampante termica. */
	public static function file() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) || ! self::attivo() ) {
			wp_die( 'Non autorizzato.' );
		}
		$ids     = array_slice( array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $_GET['ids'] ?? '' ) ) ) ) ), 0, 100 );
		$formato = 'zpl' === ( $_GET['formato'] ?? '' ) ? 'zpl' : 'pdf';
		update_user_meta( get_current_user_id(), 'ssfa_formato_etichette', $formato );
		if ( ! $ids ) {
			wp_die( 'Nessuna spedizione scelta.' );
		}
		// Aperte per la stampa: passano in "Stampate" (si possono ristampare da lì).
		$pr = (array) get_option( self::PRONTE, array() );
		foreach ( $ids as $id ) {
			if ( isset( $pr[ $id ] ) && empty( $pr[ $id ]['stampata'] ) ) {
				$pr[ $id ]['stampata'] = current_time( 'Y-m-d H:i:s' );
			}
		}
		update_option( self::PRONTE, $pr, false );
		if ( 'pdf' === $formato ) {
			$f = self::api( 'POST', '/etichette', array( 'ids' => $ids ), 90, true );
			if ( is_wp_error( $f ) ) {
				wp_die( esc_html( $f->get_error_message() ) );
			}
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: inline; filename="etichette-' . current_time( 'Y-m-d-His' ) . '.pdf"' );
			echo $f['raw']; // phpcs:ignore
			exit;
		}
		$zpl = '';
		foreach ( $ids as $id ) {
			$f = self::api( 'GET', '/spedizioni/' . $id . '/etichetta?formato=zpl', null, 60, true );
			if ( ! is_wp_error( $f ) && false === stripos( $f['tipo'], 'pdf' ) ) {
				$zpl .= $f['raw'] . "\n";
			}
		}
		if ( '' === $zpl ) {
			wp_die( 'Il corriere non fornisce l\'etichetta in ZPL per queste spedizioni: usa il PDF.' );
		}
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="etichette-' . current_time( 'Y-m-d-His' ) . '.zpl"' );
		echo $zpl; // phpcs:ignore
		exit;
	}

	/* ---------- Pagina ---------- */

	public static function pagina() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">🏷️ Etichette <small style="font-weight:400;font-size:14px">SDA · GLS</small></h1> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni' ) ) . '">Spedizioni</a>';
		$n_aff = count( array_filter( self::pronte(), fn( $p ) => '' !== $p['ritiro'] ) ) + ( class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ? count( array_filter( SSFA_Gls::elenco(), fn( $x ) => 'aperta' !== $x['stato'] ) ) : 0 );
		$vista = 'affidate' === ( $_GET['vista'] ?? '' ); // phpcs:ignore
		echo ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . ( $vista ? '' : '&vista=affidate' ) ) ) . '">' . ( $vista ? '🏷️ Torna alle etichette' : '📦 Affidate (' . (int) $n_aff . ')' ) . '</a>';
		echo SSFA_Ordini_Amz::stile(); // phpcs:ignore
		if ( $vista ) {
			self::affidate();
			echo '</div>';
			return;
		}
		if ( ! self::attivo() ) {
			echo '<p>Serve il <strong>token API</strong> di spedireonline: inseriscilo nelle impostazioni di Amazon Sync, alla voce spedireonline.net (SDA).</p></div>';
			return;
		}
		$formato = 'zpl' === get_user_meta( get_current_user_id(), 'ssfa_formato_etichette', true ) ? 'zpl' : 'pdf';
		$att     = self::in_attesa();
		$pronte  = self::pronte();
		$amz     = is_wp_error( $att ) ? array() : self::stato_amazon( $att );
		echo '<p class="ssfa-sotto" style="font-size:14px">Le spedizioni in attesa nell\'area di preparazione di spedireonline (ordini dei negozi collegati e spedizioni inserite nel portale). Seleziona quelle da spedire e scegli il corriere: <strong>SDA</strong> (genera LDV, stampa e prenota il ritiro) oppure <strong>GLS</strong> (crea l\'etichetta e chiudi la giornata più sotto). Colli, peso e indirizzo si correggono nel portale prima di generare.</p>';

		$n_att  = is_wp_error( $att ) ? 0 : count( $att );
		$n_gia  = is_wp_error( $att ) ? 0 : count( array_filter( $att, fn( $s ) => '' !== self::gia_spedito( $s, $amz ) ) );
		printf( '<h2>Da generare <span class="ssfa-pill blu">%d</span>%s</h2>', $n_att - $n_gia, $n_gia ? ' <small style="font-weight:400">(+ ' . (int) $n_gia . ' già lavorate, nascoste)</small>' : '' );
		if ( is_wp_error( $att ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $att->get_error_message() ) . '</p></div>';
			$att = array();
		}
		echo '<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-et-genera" disabled>🏷️ Genera LDV</button>' . ( class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ? '<button type="button" class="button" id="ssfa-et-gls" disabled style="background:#ffd100;border-color:#e0b800;color:#061ab1;font-weight:600">🟡 Genera GLS</button><label style="font-size:12px">kg per collo se manca <input type="text" id="ssfa-et-peso" value="' . esc_attr( (string) ( get_user_meta( get_current_user_id(), 'ssfa_gls_peso', true ) ?: 2 ) ) . '" style="width:44px"></label>' : '' ) . '<button type="button" class="button" id="ssfa-et-scarica">🔄 Scarica nuovi ordini dai negozi</button><button type="button" class="button ssfa-conf" data-amz="1" data-tab="#ssfa-et-att" title="Distinta di imballaggio ufficiale Amazon (Seller Central) degli ordini selezionati">🧾 Distinta Amazon</button><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-att" title="PDF A4 per gli ordini del sito (non Amazon)">📄 Conferma A4 (sito)</button><a class="button" href="https://web.spedireonline.cloud/globaltrs/WebFormShipments" target="_blank" rel="noopener" title="Nel portale: modifica indirizzo, colli e peso, elimina o archivia (prima di generare l\'LDV)">🌐 Modifica/elimina nel portale</a><span class="ssfa-et-esito" style="margin-left:auto"></span></div>';
		$gia = is_wp_error( $att ) ? array() : array_filter( $att, fn( $s ) => '' !== self::gia_spedito( $s, $amz ) );
		$pv  = is_wp_error( $att ) ? array() : array_filter( $att, fn( $s ) => ! self::provincia_ok( $s['destinatario']['provincia'] ?? '' ) );
		if ( $gia ) {
			printf( '<p class="ssfa-sotto">%d spedizioni già lavorate (etichetta creata o già spedite su Amazon) sono nascoste.</p>', count( $gia ) );
		}
		$nogls = array();
		if ( class_exists( 'SSFA_Gls' ) && ! is_wp_error( $att ) ) {
			foreach ( $att as $s ) {
				if ( '' === self::gia_spedito( $s, $amz ) ) {
					$sc = SSFA_Gls::sconsigliata( (array) ( $s['destinatario'] ?? array() ) );
					if ( '' !== $sc ) {
						$nogls[ (int) $s['id'] ] = $sc;
					}
				}
			}
		}
		if ( $nogls ) {
			printf( '<div class="notice notice-info inline"><p><strong>%d spedizioni vanno nelle isole minori</strong> 🏝️: fuori dal contratto GLS, spediscile con <strong>SDA</strong>. Il pulsante Genera GLS le salta.</p></div>', count( $nogls ) );
		}
		if ( $pv ) {
			printf( '<div class="notice notice-error inline"><p><strong>%d spedizioni con la provincia non valida</strong> (serve la sigla di 2 lettere, es. RM): correggila nel portale prima di generare, altrimenti SDA la rifiuta.</p></div>', count( $pv ) );
		}
		$fixgls = class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ? SSFA_Gls::da_sistemare() : array();
		echo '<table class="widefat striped ssfa-tab" id="ssfa-et-att"><thead><tr><td class="check-column"><input type="checkbox" class="ssfa-et-tutti"></td><th>Riferimento</th><th>Destinatario</th><th>Telefono</th><th>Prodotto</th><th class="num">Colli / kg</th><th class="num">Contrassegno</th><th>Servizio</th><th>Inserita</th><th>Stato</th></tr></thead><tbody>';
		foreach ( $att as $s ) {
			$d   = (array) ( $s['destinatario'] ?? array() );
			$err = 'ERRORE' === ( $s['stato'] ?? '' );
			$g   = self::gia_spedito( $s, $amz );
			if ( '' !== $g ) {
				continue; // già lavorata (etichetta creata o spedita su Amazon): non serve vederla qui
			}
			$pok = self::provincia_ok( $d['provincia'] ?? '' );
			printf(
				'<tr%s data-nogls="%s"><th class="check-column"><input type="checkbox" value="%d"%s></th><td><strong>%s</strong></td><td>%s<br><small>%s</small></td><td>%s</td><td><small>%s</small></td><td class="num">%s</td><td class="num">%s</td><td>%s</td><td><small>%s</small></td><td>%s</td></tr>',
				'' !== $g ? ' style="opacity:.45"' : ( $err || ! $pok ? ' style="background:#fcf0f1"' : ( isset( $nogls[ (int) $s['id'] ] ) ? ' style="background:#eef6fc"' : '' ) ),
				isset( $nogls[ (int) $s['id'] ] ) ? '1' : '',
				(int) $s['id'],
				'' !== $g ? ' disabled' : '',
				esc_html( (string) ( $s['riferimento'] ?? $s['id'] ) ),
				esc_html( (string) ( $d['ragioneSociale'] ?? '' ) ),
				esc_html( trim( ( $d['indirizzo'] ?? '' ) . ', ' . ( $d['cap'] ?? '' ) . ' ' . ( $d['localita'] ?? '' ) . ( ! empty( $d['provincia'] ) ? ' (' . $d['provincia'] . ')' : '' ), ', ' ) ) . ( $pok ? '' : ' <span class="ssfa-pill rosso">provincia?</span>' ) . ( isset( $nogls[ (int) $s['id'] ] ) ? ' <span class="ssfa-pill blu">🏝️ ' . esc_html( $nogls[ (int) $s['id'] ] ) . ' → SDA</span>' : '' ) . ( isset( $fixgls[ (int) $s['id'] ] ) ? ' <span class="ssfa-pill rosso">⚠️ indirizzo in "Da sistemare"</span>' : ( $fixgls !== null && class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ? ' <a href="#" class="ssfa-et-modifica" data-id="' . (int) $s['id'] . '" title="Correggi l\'indirizzo per l\'etichetta GLS" onclick="return false">✏️</a>' : '' ) ), // phpcs:ignore
				esc_html( (string) ( $d['cellulare'] ?? $d['telefono'] ?? '' ) ),
				esc_html( (string) ( $s['prodotto'] ?? $s['contenuto'] ?? '' ) ),
				esc_html( (int) ( $s['colli'] ?? 1 ) . ' / ' . number_format_i18n( (float) ( $s['peso'] ?? 0 ), 1 ) ),
				empty( $s['contrassegno'] ) ? '—' : esc_html( number_format_i18n( (float) $s['contrassegno'], 2 ) . ' €' ),
				esc_html( (string) ( $s['servizio'] ?? '' ) ),
				esc_html( ! empty( $s['inserita'] ) ? gmdate( 'd/m H:i', strtotime( $s['inserita'] ) ) : '' ),
				'' !== $g ? '<span class="ssfa-pill">' . esc_html( $g ) . '</span>' : ( $err ? '<span class="ssfa-pill rosso">errore</span><br><small>' . esc_html( (string) $s['errore'] ) . '</small>' : '<span class="ssfa-pill blu">da generare</span>' ) // phpcs:ignore
			);
		}
		if ( $n_att - $n_gia <= 0 ) {
			echo '<tr><td colspan="10">Nessuna spedizione da generare.</td></tr>';
		}
		echo '</tbody>';
		if ( $att ) {
			$colli = array_sum( array_map( fn( $s ) => '' === self::gia_spedito( $s, $amz ) ? (int) ( $s['colli'] ?? 1 ) : 0, $att ) );
			printf( '<tfoot><tr><td></td><td colspan="9"><strong>%d ordini da spedire</strong> · %d colli%s</td></tr></tfoot>', $n_att - $n_gia, $colli, $n_gia ? ' · ' . (int) $n_gia . ' già lavorati (nascosti)' : '' );
		}
		echo '</table>';

		$da_st = array_filter( $pronte, fn( $p ) => empty( $p['stampata'] ) && '' === $p['ritiro'] );
		$st    = array_filter( $pronte, fn( $p ) => ! empty( $p['stampata'] ) && '' === $p['ritiro'] );
		printf( '<h2 style="margin-top:28px">🔵 Etichette SDA</h2><h3>🖨️ Da stampare <span class="ssfa-pill giallo">%d</span></h3>', count( $da_st ) );
		printf(
			'<div class="ssfa-barra"><label>Formato <select id="ssfa-et-formato"><option value="pdf"%s>PDF – tutte in un file</option><option value="zpl"%s>ZPL – stampante termica</option></select></label><button type="button" class="button button-primary" id="ssfa-et-stampa" disabled>🖨️ Stampa etichette</button><button type="button" class="button ssfa-et-segna" data-op="stampate" data-tab="#ssfa-et-pronte">✔️ Segna come stampate</button><button type="button" class="button ssfa-conf" data-amz="1" data-tab="#ssfa-et-pronte" title="Distinta di imballaggio ufficiale Amazon (Seller Central) degli ordini selezionati">🧾 Distinta Amazon</button><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-pronte" title="PDF A4 per gli ordini del sito (non Amazon)">📄 Conferma A4 (sito)</button><a class="button" href="https://web.spedireonline.cloud/globaltrs/WebForm6" target="_blank" rel="noopener" title="Area riepilogo LDV del portale: cancella le LDV già generate, riepilogo di fine giornata, invio esito al marketplace">🌐 Annulla LDV nel portale</a><span class="ssfa-et-esito2" style="margin-left:auto"></span></div>',
			selected( $formato, 'pdf', false ),
			selected( $formato, 'zpl', false )
		);
		$testa = '<thead><tr><td class="check-column"><input type="checkbox" class="ssfa-et-tutti"></td><th>Riferimento</th><th>Destinatario</th><th>LDV</th><th class="num">Colli</th><th>Generata</th><th>Ritiro</th></tr></thead><tbody>';
		$riga  = function ( $id, $p, $sel ) {
			printf(
				'<tr><th class="check-column"><input type="checkbox" value="%d"%s></th><td><strong>%s</strong></td><td>%s <small>%s</small></td><td><a href="%s" target="_blank">%s</a> <small>%s</small></td><td class="num">%d</td><td>%s</td><td>%s</td></tr>',
				(int) $id,
				$sel ? ' checked' : '',
				esc_html( $p['rif'] ),
				esc_html( $p['nome'] ),
				esc_html( $p['loc'] ),
				esc_url( SSFA_Spedizioni::link( $p['ldv'], 'SDA' ) ),
				esc_html( $p['ldv'] ),
				esc_html( $p['corriere'] ),
				(int) $p['colli'],
				esc_html( gmdate( 'd/m', strtotime( $p['data'] ) ) ) . ( empty( $p['stampata'] ) ? '' : '<br><small>stampata ' . esc_html( gmdate( 'd/m H:i', strtotime( $p['stampata'] ) ) ) . '</small>' ), // phpcs:ignore
				'' === $p['ritiro'] ? '<span class="ssfa-pill giallo">da prenotare</span>' : '<span class="ssfa-pill verde">' . esc_html( preg_match( '/^\d{4}-/', $p['ritiro'] ) ? gmdate( 'd/m', strtotime( $p['ritiro'] ) ) : $p['ritiro'] ) . '</span>' // phpcs:ignore
			);
		};
		echo '<table class="widefat striped ssfa-tab" id="ssfa-et-pronte">' . $testa; // phpcs:ignore
		foreach ( $da_st as $id => $p ) {
			$riga( $id, $p, true );
		}
		if ( ! $da_st ) {
			echo '<tr><td colspan="7">Nessuna etichetta SDA da stampare.</td></tr>';
		}
		echo '</tbody></table>';
		printf( '<h3 style="margin-top:22px">✅ Stampate, ritiro da prenotare <span class="ssfa-pill verde">%d</span></h3>', count( $st ) );
		printf(
			'<div class="ssfa-barra"><button type="button" class="button" id="ssfa-et-ristampa" disabled>🖨️ Ristampa</button><button type="button" class="button ssfa-conf" data-amz="1" data-tab="#ssfa-et-stampate" title="Distinta di imballaggio ufficiale Amazon (Seller Central) degli ordini selezionati">🧾 Distinta Amazon</button><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-stampate" title="PDF A4 per gli ordini del sito (non Amazon)">📄 Conferma A4 (sito)</button><button type="button" class="button ssfa-et-segna" data-op="dastampare" data-tab="#ssfa-et-stampate">↺ Rimetti da stampare</button><span style="width:12px"></span><label>Ritiro il <input type="date" id="ssfa-et-data" min="%s"></label><input type="text" id="ssfa-et-note" maxlength="200" placeholder="Note per l\'autista (facoltative)" style="width:220px"><button type="button" class="button button-primary" id="ssfa-et-ritiro" disabled>🚚 Prenota ritiro</button></div>',
			esc_attr( current_time( 'Y-m-d' ) )
		);
		echo '<table class="widefat striped ssfa-tab" id="ssfa-et-stampate">' . $testa; // phpcs:ignore
		$oggi = current_time( 'Y-m-d' );
		foreach ( $st as $id => $p ) {
			$riga( $id, $p, '' === $p['ritiro'] && $p['data'] === $oggi );
		}
		if ( ! $st ) {
			echo '<tr><td colspan="7">Nessuna etichetta SDA stampata.</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="ssfa-sotto">Il PDF si apre in una nuova scheda pronto da stampare, con le etichette delle spedizioni scelte. Lo ZPL si scarica per le stampanti termiche, se il corriere lo fornisce. Il ritiro copre tutti i colli pronti a quell\'indirizzo: se ne prepari altri per lo stesso giorno non serve prenotarlo di nuovo. Telefono, indirizzo ed email del destinatario restano salvati con la lettera di vettura (13 mesi), per avvisare il cliente se il pacco ha un problema e per un eventuale reso.</p>';
		if ( class_exists( 'SSFA_Gls' ) ) {
			SSFA_Gls::sezione( $att );
		}
		SSFA_Resi::sezione( array_values( array_unique( array_filter( array_map( fn( $x ) => (string) ( $x['servizio'] ?? '' ), $att ) ) ) ) );
		echo '</div>';
		$nonce = wp_create_nonce( 'ssfa_etichette' );
		$file  = admin_url( 'admin-post.php?action=ssfa_etichette_file&_wpnonce=' . $nonce );
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $nonce ); ?>, file = <?php echo wp_json_encode( $file ); ?>;
	function scelti(t) { return $(t).find('tbody input:checked').map(function () { return this.value; }).get(); }
	function aggiorna() {
		var a = scelti('#ssfa-et-att').length, n = scelti('#ssfa-et-pronte').length, m = scelti('#ssfa-et-stampate').length;
		$('#ssfa-et-genera').prop('disabled', !a).text('🏷️ Genera LDV SDA (' + a + ')');
		$('#ssfa-et-gls').prop('disabled', !a).text('🟡 Genera GLS (' + a + ')');
		$('#ssfa-et-stampa').prop('disabled', !n).text('🖨️ Stampa etichette (' + n + ')');
		$('#ssfa-et-ristampa').prop('disabled', !m).text('🖨️ Ristampa (' + m + ')');
		$('#ssfa-et-ritiro').prop('disabled', !m).text('🚚 Prenota ritiro (' + m + ')');
		$('.ssfa-et-segna').each(function () { var k = scelti($(this).data('tab')).length; $(this).prop('disabled', !k).text(($(this).data('op') === 'stampate' ? '✔️ Segna come stampate' : '↺ Rimetti da stampare') + ' (' + k + ')'); });
	}
	$(document).on('change', '#ssfa-et-att input, #ssfa-et-pronte input, #ssfa-et-stampate input', function () {
		if ($(this).hasClass('ssfa-et-tutti')) { $(this).closest('table').find('tbody input:not(:disabled)').prop('checked', this.checked); }
		aggiorna();
	});
	aggiorna();
	function chiama(dati, $es, $b) {
		$b.prop('disabled', true); $es.text('Attendere…');
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 200000, data: $.extend({ action: 'ssfa_etichette', _ajax_nonce: nonce }, dati) }).done(function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
			if (r && r.success && dati.op !== 'scarica') { setTimeout(function () { location.reload(); }, 1800); } else { $b.prop('disabled', false); }
		}).fail(function () { $es.text('❌ errore di rete o tempo scaduto: ricarica la pagina per vedere cosa è stato fatto'); $b.prop('disabled', false); });
	}
	$('#ssfa-et-genera').on('click', function () {
		var ids = scelti('#ssfa-et-att');
		if (!confirm('Generare le lettere di vettura di ' + ids.length + ' spedizioni? Dopo non si possono più modificare né annullare via API.')) { return; }
		chiama({ op: 'genera', ids: ids }, $('.ssfa-et-esito'), $(this));
	});
	$('#ssfa-et-scarica').on('click', function () { chiama({ op: 'scarica' }, $('.ssfa-et-esito'), $(this)); });
	$('#ssfa-et-stampa').on('click', function () {
		window.open(file + '&formato=' + $('#ssfa-et-formato').val() + '&ids=' + scelti('#ssfa-et-pronte').join(','), '_blank');
		setTimeout(function () { location.reload(); }, 4000);
	});
	$('#ssfa-et-ristampa').on('click', function () {
		window.open(file + '&formato=' + $('#ssfa-et-formato').val() + '&ids=' + scelti('#ssfa-et-stampate').join(','), '_blank');
	});
	var conf = <?php echo wp_json_encode( admin_url( 'admin-post.php?action=ssfa_conferme&_wpnonce=' . $nonce ) ); ?>;
	$(document).on('click', '.ssfa-conf', function () {
		var tab = $(this).data('tab'), v = scelti(tab);
		if (!v.length) { alert('Seleziona almeno un ordine nella tabella.'); return; }
		window.open(conf + ($(this).data('amz') ? '&amz=1' : '') + ($(this).data('gls') ? '&trk=' : '&ids=') + v.join(','), '_blank');
	});
	$('.ssfa-et-segna').on('click', function () { chiama({ op: $(this).data('op'), ids: scelti($(this).data('tab')) }, $('.ssfa-et-esito2'), $(this)); });
	$('#ssfa-et-ritiro').on('click', function () {
		var ids = scelti('#ssfa-et-stampate'), d = $('#ssfa-et-data').val();
		if (!confirm('Prenotare il ritiro SDA di ' + ids.length + ' spedizioni ' + (d ? 'per il ' + d : 'alla prima data utile') + '?')) { return; }
		chiama({ op: 'ritiro', ids: ids, data: d, note: $('#ssfa-et-note').val() }, $('.ssfa-et-esito2'), $(this));
	});
});
</script>
		<?php
	}
}
