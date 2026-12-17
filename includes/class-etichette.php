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
		add_action( 'wp_ajax_ssfa_et_ordine', array( __CLASS__, 'ajax_ordine' ) );
		add_action( 'admin_post_ssfa_etichette_file', array( __CLASS__, 'file' ) );
		add_action( 'admin_post_ssfa_sda_ristampa', array( __CLASS__, 'ristampa_sda' ) );
		add_action( 'admin_post_ssfa_conferme', array( __CLASS__, 'conferme' ) );
		add_action( 'admin_post_ssfa_corrieri', array( __CLASS__, 'salva_corrieri' ) );
		add_action( 'admin_post_ssfa_distinta', array( __CLASS__, 'distinta' ) );
		add_action( 'ssfa_cron_scarica', array( __CLASS__, 'giro_scarica' ) );
		add_action( 'ssfa_cron_gls_sera', array( __CLASS__, 'giro_sda_sera' ) );
		add_action( 'ssfa_cron_ritardi', array( __CLASS__, 'giro_ritardi' ) );
		add_action( 'ssfa_cron_blocchi', array( 'SSFA_Gls', 'aggiorna_bloccati' ) );
		add_action( 'admin_init', array( __CLASS__, 'pianifica' ) );
		add_action( 'wp_ajax_ssfa_et_rinfresca', array( __CLASS__, 'ajax_rinfresca' ) );
		add_action( 'wp_ajax_ssfa_et_firma', array( __CLASS__, 'ajax_firma' ) );
	}

	/**
	 * Mentre si disegna la pagina Etichette le letture Amazon non fanno aspettare: se sono più vecchie
	 * di 10 minuti si usa l'ultima copia e la pagina, appena aperta, le fa rileggere in background.
	 */
	private static $in_pagina    = false;
	private static $da_rinfresca = false;

	const CACHE_DASPED = 'ssfa_amz_dasped_c'; // array( 't' => ora locale, 'v' => ordini da spedire )
	const CACHE_STATO  = 'ssfa_et_amz_stato'; // array( 't' => ora locale, 'v' => stato degli ordini recenti )

	/** Copia salvata: fresca se ha meno di 10 minuti. Se è vecchia e non si deve aspettare, la rilegge la pagina dopo. */
	private static function copia( $k, $attendi ) {
		$c = get_option( $k );
		if ( ! is_array( $c ) || ! isset( $c['t'], $c['v'] ) ) {
			return null;
		}
		if ( strtotime( current_time( 'mysql' ) ) - (int) $c['t'] < 10 * MINUTE_IN_SECONDS ) {
			return $c['v'];
		}
		if ( $attendi ) {
			return null;
		}
		self::$da_rinfresca = true;
		return $c['v'];
	}

	/** Rilettura in background delle due liste Amazon, chiesta dalla pagina appena aperta (una alla volta). */
	public static function ajax_rinfresca() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) || get_transient( 'ssfa_et_rinfresca' ) ) {
			wp_send_json_success();
		}
		set_transient( 'ssfa_et_rinfresca', 1, 2 * MINUTE_IN_SECONDS );
		self::leggi_amazon();
		delete_transient( 'ssfa_et_rinfresca' );
		wp_send_json_success();
	}

	/** Ora (locale) dell'ultima lettura della lista "da spedire" di Amazon. */
	private static function ora_dasped() {
		return (int) ( ( (array) get_option( self::CACHE_DASPED, array() ) )['t'] ?? 0 );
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
				'id'    => $id,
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
		// Ordini Amazon: sempre la distinta di imballaggio ufficiale di Seller Central (50 ordini per pagina).
		// Ordini del sito: il PDF A4 del plugin. Se sono scelti tutti e due i tipi, una pagina con i due pulsanti.
		$is_amz = fn( $pg ) => (bool) preg_match( '/^\d{3}-\d{7}-\d{7}$/', $pg['rif'] );
		$rif    = array_values( array_unique( array_column( array_filter( $pagine, $is_amz ), 'rif' ) ) );
		$altre  = array_values( array_filter( $pagine, fn( $pg ) => ! $is_amz( $pg ) ) );
		$sc     = array_map( fn( $r ) => 'https://sellercentral.amazon.it/orders/packing-slip?orderId=' . implode( ',', $r ), array_chunk( $rif, 50 ) );
		// Stampa diretta: sempre un PDF (o niente) e le distinte Amazon nell'intestazione X-Ssfa-Apri.
		if ( ! empty( $_GET['diretta'] ) ) { // phpcs:ignore
			$a4     = class_exists( 'SSFA_Stampa' ) && SSFA_Stampa::amz_a4();
			$stampa = $a4 ? $pagine : $altre;
			if ( ! $a4 && $sc ) {
				header( 'X-Ssfa-Apri: ' . implode( ' ', $sc ) );
			}
			if ( ! $stampa ) {
				header( 'Content-Type: text/plain; charset=utf-8' );
				exit;
			}
			header( 'Content-Type: application/pdf' );
			echo self::pdf_a4( $stampa ); // phpcs:ignore
			exit;
		}
		if ( 1 === count( $sc ) && ! $altre ) {
			wp_redirect( $sc[0] ); // phpcs:ignore
			exit;
		}
		if ( $rif ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>Conferme d\'ordine</title><style>body{font:15px Arial,sans-serif;margin:24px}a.b{display:inline-block;margin:6px 0;padding:12px 18px;color:#fff;border-radius:6px;text-decoration:none;font-weight:600}a.b:visited{opacity:.7}</style></head><body><h2>🧾 Conferme d’ordine</h2><p>Apri e stampa ogni gruppo (diventa più chiaro dopo il clic).</p>';
			foreach ( $sc as $n => $u ) {
				printf( '<div><a class="b" style="background:#ff9900" href="%s" target="_blank">📦 Amazon: distinta di Seller Central%s (%d ordini)</a></div>', esc_url( $u ), count( $sc ) > 1 ? ' ' . ( $n + 1 ) . '/' . count( $sc ) : '', count( array_slice( $rif, $n * 50, 50 ) ) );
			}
			if ( $altre ) {
				printf( '<div><a class="b" style="background:#0073aa" href="%s" target="_blank">🧾 Ordini del sito: PDF (%d ordini)</a></div>', esc_url( admin_url( 'admin-post.php?action=ssfa_conferme&ids=' . implode( ',', array_column( $altre, 'id' ) ) . '&_wpnonce=' . wp_create_nonce( 'ssfa_etichette' ) ) ), count( $altre ) );
			}
			echo '</body></html>';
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

	/** LDV SDA con l'API Basic (utente e password API salvati): si può indicare il servizio. */
	public static function basic() {
		return class_exists( 'SSFA_Resi' ) && SSFA_Resi::attivo();
	}

	/** Codice servizio SDA delle LDV create con l'API Basic. */
	/** Nome del servizio SDA da mostrare (S09 → EXTRALARGE). */
	public static function servizio_nome() {
		return array( 'S09' => 'EXTRALARGE', 'S15' => 'CONTRASSEGNO', 'S06' => 'ANDATA&RITORNO' )[ self::servizio() ] ?? self::servizio();
	}

	/** Codice servizio SDA per l'API Basic: è il codice del portale (S09 = EXTRALARGE), non il nome. */
	public static function servizio() {
		$v = strtoupper( trim( (string) get_option( 'ssfa_sda_servizio', 'S09' ) ) );
		return array( 'EXTRALARGE' => 'S09', 'CONTRASSEGNO' => 'S15', 'ANDATA&RITORNO' => 'S06' )[ $v ] ?? $v;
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
			foreach ( (array) ( $b['spedizioni'] ?? array() ) as $s ) {
				// Provincia dal comune + CAP (stradario GLS); se non si trova, dal nome scritto dal cliente ("Padova" → PD).
				$pv = (string) ( $s['destinatario']['provincia'] ?? '' );
				$sg = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::provincia_da_comune( $s['destinatario']['localita'] ?? '', $s['destinatario']['cap'] ?? '' ) : '';
				if ( ! $sg && ! self::provincia_ok( $pv ) ) {
					$sg = self::sigla_provincia( $pv );
				}
				if ( $sg && strtoupper( trim( $pv ) ) !== $sg ) {
					$s['destinatario']['provincia']      = $sg;
					$s['destinatario']['provincia_orig'] = '' === trim( $pv ) ? '(vuota)' : $pv;
				}
				$tutte[] = $s;
			}
			if ( count( $tutte ) >= (int) ( $b['totale'] ?? 0 ) || empty( $b['spedizioni'] ) ) {
				break;
			}
		}
		// LDV create con l'API Basic: la riga resta su spedireonline, qui non va più lavorata.
		$basic = array_filter( (array) get_option( self::PRONTE, array() ), fn( $x ) => ! empty( $x['basic'] ) );
		$tutte = array_values( array_filter( $tutte, fn( $s ) => ! isset( $basic[ (int) $s['id'] ] ) ) );
		$tutte = array_merge( $tutte, self::ordini_sito( $tutte ) );
		$tutte = array_merge( $tutte, self::ordini_annullati( $tutte ) );
		$tutte = array_merge( $tutte, self::ordini_sellsend( $tutte ) );
		return array_merge( $tutte, self::ordini_amazon( $tutte ) );
	}

	const AMZ = 600000000; // id delle righe "solo Amazon" (ordine certo, ma nome e via non ancora arrivati)

	/**
	 * Fase 1 dello scarico: gli ordini Amazon ancora da spedire (spediti da noi), letti dall'API Amazon,
	 * che è la fonte certa. Amazon non dà nome e via (manca il permesso PII): solo CAP, città e provincia.
	 * riferimento => dati. Tenuti 10 minuti; $fresco = rilegge subito.
	 */
	public static function amazon_da_spedire( $fresco = false ) {
		if ( ! $fresco ) {
			$c = self::copia( self::CACHE_DASPED, ! self::$in_pagina );
			if ( is_array( $c ) ) {
				return $c;
			}
		}
		$r = self::leggi_amazon();
		return is_wp_error( $r ) ? $r : $r[0];
	}

	/**
	 * Una sola lettura (per la quota di Amazon) degli ordini spediti da noi negli ultimi 30 giorni:
	 * array( da spedire, stato di tutti ). Le salva entrambe con la stessa ora.
	 */
	private static function leggi_amazon() {
		if ( ! class_exists( 'SSFA_API' ) ) {
			return array( array(), array() );
		}
		if ( get_transient( 'ssfa_amz_pausa' ) ) {
			// Quota Amazon esaurita da poco: niente nuovi tentativi (si usa l'ultima copia).
			return new WP_Error( 'ssfa_amz', 'Amazon: troppe richieste, nuova lettura tra qualche minuto.' );
		}
		$dasp  = array();
		$stato = array();
		$token = null;
		$giri  = 0;
		$dal   = gmdate( 'Y-m-d\TH:i:s\Z', time() - 30 * DAY_IN_SECONDS ); // fisso: le pagine successive devono avere gli stessi parametri
		do {
			$q = array(
				'marketplaceIds'    => ssfa_settings()['marketplace_id'],
				'createdAfter'      => $dal,
				'fulfilledBy'       => 'MERCHANT',
				'includedData'      => 'RECIPIENT,PACKAGES,FULFILLMENT',
				'maxResultsPerPage' => 100,
			);
			if ( $token ) {
				$q['paginationToken'] = $token;
			}
			$r = SSFA_API::request( 'GET', '/orders/2026-01-01/orders', $q );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				if ( ! is_wp_error( $r ) && 429 === $r['code'] ) {
					set_transient( 'ssfa_amz_pausa', 1, 10 * MINUTE_IN_SECONDS );
				}
				return new WP_Error( 'ssfa_amz', 'Amazon non ha risposto: ' . SSFA_API::error_text( $r ) );
			}
			foreach ( (array) ( $r['body']['orders'] ?? array() ) as $o ) {
				if ( empty( $o['orderId'] ) ) {
					continue;
				}
				$sku = array();
				foreach ( (array) ( $o['orderItems'] ?? array() ) as $it ) {
					$sku[] = (int) ( $it['quantityOrdered'] ?? 1 ) . '× ' . ( $it['product']['sellerSku'] ?? '' );
				}
				$st                     = (string) ( $o['fulfillment']['fulfillmentStatus'] ?? '' );
				$pk                     = ( $o['packages'] ?? array() )[0] ?? array();
				$stato[ $o['orderId'] ] = array(
					'st'   => $st,
					'corr' => (string) ( $pk['carrier'] ?? '' ),
					'trk'  => (string) ( $pk['trackingNumber'] ?? '' ),
					'sku'  => implode( ', ', $sku ),
				);
				if ( ! in_array( $st, array( 'UNSHIPPED', 'PARTIALLY_SHIPPED' ), true ) ) {
					continue;
				}
				$a                     = (array) ( $o['recipient']['deliveryAddress'] ?? array() );
				$pv                    = (string) ( $a['stateOrRegion'] ?? '' );
				$dasp[ $o['orderId'] ] = array(
					'data'  => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( (string) ( $o['createdTime'] ?? 'now' ) ) ), 'Y-m-d\TH:i:s' ),
					'entro' => (string) ( $o['fulfillment']['shipByWindow']['latestDateTime'] ?? '' ),
					'sku'   => implode( ', ', $sku ),
					'cap'   => (string) ( $a['postalCode'] ?? '' ),
					'loc'   => (string) ( $a['city'] ?? '' ),
					'prov'  => self::provincia_ok( $pv ) ? strtoupper( trim( $pv ) ) : ( self::sigla_provincia( $pv ) ?: $pv ),
					'naz'   => (string) ( $a['countryCode'] ?? 'IT' ),
				);
			}
			$token = $r['body']['pagination']['nextToken'] ?? null;
			if ( $token ) {
				usleep( 600000 );
			}
		} while ( $token && ++$giri < 10 );
		$t = strtotime( current_time( 'mysql' ) );
		update_option( self::CACHE_DASPED, array( 't' => $t, 'v' => $dasp ), false );
		update_option( self::CACHE_STATO, array( 't' => $t, 'v' => $stato ), false );
		return array( $dasp, $stato );
	}

	/**
	 * Fase 2: gli ordini Amazon da spedire che né spedireonline né Sell&Send hanno ancora completato
	 * (e senza etichetta): compaiono in Crea come "dati in arrivo", non selezionabili.
	 */
	public static function ordini_amazon( $gia ) {
		$amz = self::amazon_da_spedire();
		if ( is_wp_error( $amz ) || ! $amz ) {
			return array();
		}
		$rif = array();
		foreach ( (array) $gia as $s ) {
			$rif[ (string) ( $s['riferimento'] ?? '' ) ]     = true;
			$rif[ (string) ( $s['idOrdineNegozio'] ?? '' ) ] = true;
		}
		if ( class_exists( 'SSFA_Gls' ) ) {
			foreach ( SSFA_Gls::elenco() as $x ) {
				$rif[ (string) $x['rif'] ] = true;
				foreach ( (array) ( $x['extra'] ?? array() ) as $ex ) {
					$rif[ (string) $ex['rif'] ] = true;
				}
			}
		}
		foreach ( (array) get_option( self::PRONTE, array() ) as $x ) {
			$rif[ (string) ( $x['rif'] ?? '' ) ] = true;
		}
		$out = array();
		foreach ( $amz as $r => $o ) {
			if ( isset( $rif[ (string) $r ] ) ) {
				continue;
			}
			$out[] = array(
				'id'           => self::AMZ + crc32( (string) $r ) % 90000000,
				'solo_amz'     => 1,
				'entro'        => $o['entro'],
				'stato'        => 'IN_PREPARAZIONE',
				'inserita'     => $o['data'],
				'riferimento'  => (string) $r,
				'colli'        => 1,
				'peso'         => 0,
				'contrassegno' => 0,
				'prodotto'     => $o['sku'],
				'sku'          => $o['sku'],
				'destinatario' => array(
					'ragioneSociale' => '',
					'indirizzo'      => '',
					'cap'            => $o['cap'],
					'localita'       => $o['loc'],
					'provincia'      => $o['prov'],
					'nazione'        => $o['naz'],
				),
			);
		}
		return $out;
	}

	const SS = 700000000; // id delle righe lette da GLS Sell&Send = SS + numero (non sono su spedireonline)

	/**
	 * Ordini che GLS Sell&Send ha scaricato (con l'indirizzo completo) ma che spedireonline non ha:
	 * compaiono in Crea come gli altri. Saltati se già in elenco o già con un'etichetta GLS o SDA.
	 */
	public static function ordini_sellsend( $gia ) {
		if ( ! class_exists( 'SSFA_Sellsend' ) || ! SSFA_Sellsend::attivo() ) {
			return array();
		}
		$ss = SSFA_Sellsend::ordini();
		if ( is_wp_error( $ss ) || ! $ss ) {
			return array();
		}
		$rif = array();
		foreach ( (array) $gia as $s ) {
			$rif[ (string) ( $s['riferimento'] ?? '' ) ]     = true;
			$rif[ (string) ( $s['idOrdineNegozio'] ?? '' ) ] = true;
		}
		if ( class_exists( 'SSFA_Gls' ) ) {
			foreach ( SSFA_Gls::elenco() as $x ) {
				$rif[ (string) $x['rif'] ] = true;
				foreach ( (array) ( $x['extra'] ?? array() ) as $ex ) {
					$rif[ (string) $ex['rif'] ] = true;
				}
			}
		}
		foreach ( (array) get_option( self::PRONTE, array() ) as $x ) {
			$rif[ (string) ( $x['rif'] ?? '' ) ] = true;
		}
		$out = array();
		foreach ( $ss as $o ) {
			$r = (string) $o['ordine'];
			if ( '' === $r || isset( $rif[ $r ] ) ) {
				continue;
			}
			$rif[ $r ] = true;
			$sku = '';
			$num = 0;
			if ( preg_match( '/^\d{3}-\d{7}-\d{7}$/', $r ) && function_exists( 'wc_get_orders' ) ) {
				$os = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => '_ssfa_amazon_id', 'meta_value' => $r ) ); // phpcs:ignore
				if ( $os ) {
					$s2 = array();
					foreach ( $os[0]->get_items() as $it ) {
						$s2[] = $it->get_quantity() . '× ' . ( (string) $it->get_meta( 'SKU Amazon' ) ?: $it->get_name() );
					}
					$sku = implode( ', ', $s2 );
					$num = $os[0]->get_id();
				}
			}
			$out[] = array(
				'id'           => self::SS + ( $num ?: crc32( $r ) % 90000000 ),
				'sellsend'     => 1,
				'stato'        => 'IN_PREPARAZIONE',
				'inserita'     => $o['data'] ? $o['data'] . 'T00:00:00' : '',
				'riferimento'  => $r,
				'colli'        => max( 1, (int) $o['colli'] ),
				'peso'         => 0,
				'contrassegno' => 0,
				'prodotto'     => $sku,
				'sku'          => $sku,
				'destinatario' => array(
					'ragioneSociale' => $o['nome'],
					'indirizzo'      => $o['ind'],
					'cap'            => $o['cap'],
					'localita'       => $o['loc'],
					'provincia'      => $o['prov'],
					'nazione'        => $o['naz'],
					'telefono'       => $o['tel'],
					'cellulare'      => $o['tel'],
					'email'          => $o['email'],
				),
			);
		}
		return $out;
	}

	const ANN  = 'ssfa_gls_annullate'; // rif => dati delle etichette GLS annullate, per rimetterle in Crea
	const RIPR = 800000000; // id delle righe "etichetta annullata" non più su spedireonline
	const SITO = 900000000; // id delle righe "ordine del sito" = SITO + id ordine WooCommerce (non sono su spedireonline)

	/**
	 * Ordini con etichetta GLS annullata che spedireonline non elenca più: tornano in Crea
	 * con l'indirizzo salvato all'etichetta (solo GLS: su spedireonline non ci sono).
	 */
	public static function ordini_annullati( $gia ) {
		$ann = (array) get_option( self::ANN, array() );
		if ( ! $ann ) {
			return array();
		}
		$limite = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$rif    = array();
		foreach ( (array) $gia as $s ) {
			$rif[ (string) ( $s['riferimento'] ?? '' ) ]     = true;
			$rif[ (string) ( $s['idOrdineNegozio'] ?? '' ) ] = true;
		}
		// Già rifatte con SDA (LDV generate da qui, anche dall'area di preparazione).
		foreach ( (array) get_option( self::PRONTE, array() ) as $x ) {
			$rif[ (string) ( $x['rif'] ?? '' ) ] = true;
		}
		// Già rifatte con GLS (anche unite a un altro ordine).
		if ( class_exists( 'SSFA_Gls' ) ) {
			foreach ( SSFA_Gls::elenco() as $x ) {
				$rif[ (string) $x['rif'] ] = true;
				foreach ( (array) ( $x['extra'] ?? array() ) as $ex ) {
					$rif[ (string) $ex['rif'] ] = true;
				}
			}
		}
		$out   = array();
		$tieni = array();
		foreach ( $ann as $r => $a ) {
			if ( ( $a['data'] ?? '' ) < $limite ) {
				continue;
			}
			$tieni[ $r ] = $a;
			if ( isset( $rif[ (string) $r ] ) ) {
				continue;
			}
			$wc  = (int) ( $a['wc'] ?? 0 );
			$num = $wc;
			$sku = (string) ( $a['sku'] ?? '' );
			if ( ! $wc && preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $r ) && function_exists( 'wc_get_orders' ) ) {
				$os = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => '_ssfa_amazon_id', 'meta_value' => (string) $r ) ); // phpcs:ignore
				if ( $os ) {
					$s2 = array();
					foreach ( $os[0]->get_items() as $it ) {
						$s2[] = $it->get_quantity() . '× ' . ( (string) $it->get_meta( 'SKU Amazon' ) ?: $it->get_name() );
					}
					$sku = $sku ?: implode( ', ', $s2 );
					$num = $os[0]->get_id();
				}
			}
			$out[] = array(
				'id'           => self::RIPR + ( $num ?: crc32( (string) $r ) % 100000000 ),
				'sito'         => (int) ( $a['sito'] ?? 0 ),
				'annullata'    => 1,
				'stato'        => 'IN_PREPARAZIONE',
				'inserita'     => (string) ( $a['ora'] ?? '' ),
				'riferimento'  => (string) $r,
				'colli'        => max( 1, (int) ( $a['colli'] ?? 1 ) ),
				'peso'         => (float) ( $a['peso'] ?? 0 ),
				'contrassegno' => (float) ( $a['cod'] ?? 0 ),
				'prodotto'     => (string) ( $a['prod'] ?? '' ),
				'sku'          => $sku,
				'destinatario' => array(
					'ragioneSociale' => (string) ( $a['nome'] ?? '' ),
					'indirizzo'      => (string) ( $a['ind'] ?? '' ),
					'cap'            => (string) ( $a['cap'] ?? '' ),
					'localita'       => (string) ( $a['loc'] ?? '' ),
					'provincia'      => (string) ( $a['prov'] ?? '' ),
					'nazione'        => 'IT',
					'telefono'       => (string) ( $a['tel'] ?? '' ),
					'cellulare'      => (string) ( $a['tel'] ?? '' ),
					'email'          => (string) ( $a['email'] ?? '' ),
				),
			);
		}
		if ( count( $tieni ) !== count( $ann ) ) {
			update_option( self::ANN, $tieni, false );
		}
		return $out;
	}

	/**
	 * Ordini del sito "In lavorazione" non ancora su spedireonline, nello stesso formato delle spedizioni
	 * in attesa: così compaiono in Crea pronti per l'etichetta GLS (creata direttamente con il servizio GLS).
	 */
	public static function ordini_sito( $gia ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$rif = array();
		foreach ( (array) $gia as $s ) {
			$rif[ (string) ( $s['riferimento'] ?? '' ) ]     = true;
			$rif[ (string) ( $s['idOrdineNegozio'] ?? '' ) ] = true;
		}
		$out = array();
		foreach ( wc_get_orders( array( 'status' => 'processing', 'limit' => 100, 'orderby' => 'date', 'order' => 'ASC' ) ) as $o ) {
			if ( ! $o instanceof WC_Order || isset( $rif[ (string) $o->get_order_number() ] ) || isset( $rif[ (string) $o->get_id() ] ) ) {
				continue;
			}
			$sp   = $o->has_shipping_address();
			$g    = fn( $c ) => (string) ( $sp ? $o->{'get_shipping_' . $c}() : $o->{'get_billing_' . $c}() );
			$nome = trim( $g( 'company' ) ) ?: trim( $g( 'first_name' ) . ' ' . $g( 'last_name' ) );
			$peso = 0.0;
			$prod = array();
			$sku  = array();
			foreach ( $o->get_items() as $it ) {
				$p      = $it->get_product();
				$q      = (int) $it->get_quantity();
				$prod[] = $q . ' pz | ' . $it->get_name();
				$sku[]  = $q . '× ' . ( $p && $p->get_sku() ? $p->get_sku() : $it->get_name() );
				$peso  += $p ? (float) $p->get_weight() * $q : 0;
			}
			$ps = class_exists( 'SSFA_Pesi' ) ? SSFA_Pesi::di_sku( implode( ', ', $sku ) ) : null;
			if ( $ps ) {
				$peso = $ps['reale'];
			}
			$out[] = array(
				'id'           => self::SITO + $o->get_id(),
				'sito'         => $o->get_id(),
				'stato'        => 'IN_PREPARAZIONE',
				'inserita'     => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d\TH:i:s' ) : '',
				'riferimento'  => (string) $o->get_order_number(),
				'colli'        => 1,
				'peso'         => round( $peso, 1 ),
				'contrassegno' => 'cod' === $o->get_payment_method() ? (float) $o->get_total() : 0,
				'prodotto'     => implode( ' · ', $prod ),
				'sku'          => implode( ', ', $sku ),
				'destinatario' => array(
					'ragioneSociale' => $nome,
					'referente'      => trim( $g( 'first_name' ) . ' ' . $g( 'last_name' ) ),
					'indirizzo'      => trim( $g( 'address_1' ) . ' ' . $g( 'address_2' ) ),
					'cap'            => $g( 'postcode' ),
					'localita'       => $g( 'city' ),
					'provincia'      => strtoupper( $g( 'state' ) ),
					'nazione'        => $g( 'country' ),
					'telefono'       => (string) ( $sp && $o->get_shipping_phone() ? $o->get_shipping_phone() : $o->get_billing_phone() ),
					'email'          => (string) $o->get_billing_email(),
				),
			);
		}
		return $out;
	}

	const SIGLE = 'AG,AL,AN,AO,AP,AQ,AR,AT,AV,BA,BG,BI,BL,BN,BO,BR,BS,BT,BZ,CA,CB,CE,CH,CL,CN,CO,CR,CS,CT,CZ,EN,FC,FE,FG,FI,FM,FR,GE,GO,GR,IM,IS,KR,LC,LE,LI,LO,LT,LU,MB,MC,ME,MI,MN,MO,MS,MT,NA,NO,NU,OR,PA,PC,PD,PE,PG,PI,PN,PO,PR,PT,PU,PV,PZ,RA,RC,RE,RG,RI,RM,RN,RO,SA,SI,SO,SP,SR,SS,SU,SV,TA,TE,TN,TO,TP,TR,TS,TV,UD,VA,VB,VC,VE,VI,VR,VT,VV';

	/**
	 * Sigla della provincia da come l'ha scritta il cliente: "Padova" → PD, "monza brianza" → MB,
	 * "Forli Cesena" → FC, "pd." → PD. Nomi dall'elenco province italiane di WooCommerce. '' se non si capisce.
	 */
	public static function sigla_provincia( $p ) {
		$p = trim( (string) $p );
		if ( '' === $p ) {
			return '';
		}
		$up = strtoupper( preg_replace( '/[^a-z]/i', '', $p ) );
		if ( self::provincia_ok( $up ) ) {
			return $up; // "pd." / "(PD)" / "P.D."
		}
		$pulisci = function ( $t ) {
			$t = strtolower( remove_accents( (string) $t ) );
			$t = preg_replace( '/\b(provincia|prov|citta|metropolitana|di|del|della|dell|e|ed|the|province|of)\b/', ' ', preg_replace( '/[^a-z]+/', ' ', $t ) );
			return preg_replace( '/\s+/', '', $t );
		};
		$x     = $pulisci( $p );
		$nomi  = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'IT' ) : array();
		$alias = array( 'monza' => 'MB', 'brianza' => 'MB', 'bozen' => 'BZ', 'altoadige' => 'BZ', 'sudtirol' => 'BZ', 'sudtirolo' => 'BZ', 'forli' => 'FC', 'cesena' => 'FC', 'pesaro' => 'PU', 'urbino' => 'PU', 'massa' => 'MS', 'carrara' => 'MS', 'barletta' => 'BT', 'andria' => 'BT', 'trani' => 'BT', 'valledaosta' => 'AO', 'vallee' => 'AO', 'verbania' => 'VB', 'verbano' => 'VB', 'ossola' => 'VB', 'carbonia' => 'SU', 'iglesias' => 'SU', 'medio campidano' => 'SU', 'laquila' => 'AQ', 'aquila' => 'AQ', 'spezia' => 'SP', 'reggiodicalabria' => 'RC', 'reggionellemilia' => 'RE', 'rome' => 'RM', 'milan' => 'MI', 'naples' => 'NA', 'turin' => 'TO', 'florence' => 'FI', 'venice' => 'VE', 'genoa' => 'GE' );
		if ( '' === $x ) {
			return '';
		}
		foreach ( $nomi as $sg => $n ) {
			if ( $pulisci( $n ) === $x ) {
				return $sg; // nome esatto
			}
		}
		if ( isset( $alias[ $x ] ) ) {
			return $alias[ $x ];
		}
		foreach ( $alias as $a => $sg ) {
			if ( strlen( $a ) >= 5 && false !== strpos( $x, $a ) ) {
				return $sg; // "monzaebrianza", "provinciadiforlicesena"
			}
		}
		$best = '';
		$top  = 0;
		foreach ( $nomi as $sg => $n ) {
			$nn = $pulisci( $n );
			if ( strlen( $x ) >= 4 && ( false !== strpos( $x, $nn ) || false !== strpos( $nn, $x ) ) ) {
				return $sg; // "padovapd", "reggioemiliare"
			}
			similar_text( $x, $nn, $pc );
			if ( $pc > $top ) {
				$top  = $pc;
				$best = $sg;
			}
		}
		return $top >= 80 ? $best : ''; // refusi: "Padva", "Trevso"
	}

	/** La provincia è una sigla italiana valida? */
	public static function provincia_ok( $p ) {
		return in_array( strtoupper( trim( (string) $p ) ), explode( ',', self::SIGLE ), true );
	}

	/**
	 * Stato su Amazon degli ordini in attesa (per non spedire due volte quelli già partiti con un altro corriere):
	 * riferimento => array( st, corr, trk ). Una lettura degli ordini spediti da noi negli ultimi 30 giorni, tenuta 10 minuti.
	 * $fresco = rilegge subito.
	 */
	public static function stato_amazon( $att, $fresco = false ) {
		$rif = array();
		foreach ( (array) $att as $s ) {
			if ( preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) ( $s['riferimento'] ?? '' ) ) ) {
				$rif[ $s['riferimento'] ] = true;
			}
		}
		if ( ! $rif ) {
			return array();
		}
		$tutti = $fresco ? null : self::copia( self::CACHE_STATO, ! self::$in_pagina );
		if ( ! is_array( $tutti ) ) {
			$r = self::leggi_amazon();
			// Amazon non risponde: l'ultima copia, se c'è (senza dati Amazon la pagina funziona come prima).
			$tutti = is_wp_error( $r ) ? (array) ( ( (array) get_option( self::CACHE_STATO, array() ) )['v'] ?? array() ) : $r[1];
		}
		return array_intersect_key( $tutti, $rif );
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
		// Fonte certa: un ordine Amazon che Amazon non elenca più tra quelli da spedire è già partito (o annullato).
		static $da = null;
		if ( null === $da ) {
			$da = self::amazon_da_spedire();
		}
		$rif = (string) ( $s['riferimento'] ?? '' );
		// La lista conta solo per gli ordini già arrivati quando è stata letta (può essere una copia di qualche minuto fa).
		$ins = strtotime( (string) ( $s['inserita'] ?? '' ) );
		if ( is_array( $da ) && empty( $s['solo_amz'] ) && preg_match( '/^\d{3}-\d{7}-\d{7}$/', $rif ) && ! isset( $da[ $rif ] ) && ( ! $ins || $ins < self::ora_dasped() ) ) {
			$a = $amz[ $rif ] ?? null;
			return $a && 'CANCELLED' === $a['st'] ? 'ordine annullato su Amazon' : 'non più da spedire su Amazon' . ( $a && $a['trk'] ? ' (' . trim( $a['corr'] . ' ' . $a['trk'] ) . ')' : '' );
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

	/** Giorno del ritiro SDA (data prenotata, o data di generazione). */
	public static function giorno_ritiro( $x ) {
		return preg_match( '/^\d{4}-\d\d-\d\d/', (string) $x['ritiro'] ) ? substr( $x['ritiro'], 0, 10 ) : substr( (string) $x['data'], 0, 10 );
	}

	/** Distinta di affidamento di un giorno (GLS o SDA), da stampare e far firmare al corriere che ritira. */
	public static function distinta() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$cor = 'sda' === ( $_GET['corriere'] ?? '' ) ? 'sda' : 'gls'; // phpcs:ignore
		$g   = preg_match( '/^\d{4}-\d\d-\d\d$/', (string) ( $_GET['giorno'] ?? '' ) ) ? $_GET['giorno'] : current_time( 'Y-m-d' ); // phpcs:ignore
		$righe = array();
		// Elenco di verifica prima della trasmissione: le etichette GLS stampate e ancora aperte (o quelle scelte).
		$prima = 'gls' === $cor && ! empty( $_GET['prima'] ); // phpcs:ignore
		$sel   = array_filter( array_map( fn( $t ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $t ) ), explode( ',', (string) ( $_GET['trk'] ?? '' ) ) ) ); // phpcs:ignore
		if ( 'gls' === $cor && class_exists( 'SSFA_Gls' ) ) {
			foreach ( array_reverse( SSFA_Gls::elenco(), true ) as $t => $x ) {
				$ok = $prima ? ( 'aperta' === $x['stato'] && ( $sel ? in_array( (string) $t, $sel, true ) : ! empty( $x['stampata'] ) ) ) : ( 'aperta' !== $x['stato'] && SSFA_Gls::giorno_affido( $x ) === $g );
				if ( $ok ) {
					$rif = (string) $x['rif'] . ( ! empty( $x['extra'] ) ? ' + ' . implode( ' + ', array_column( (array) $x['extra'], 'rif' ) ) : '' );
					$righe[] = array( $t, $rif, $x['nome'], $x['loc'], (int) $x['colli'], (float) $x['peso'] );
				}
			}
		} else {
			foreach ( self::pronte() as $x ) {
				if ( '' !== $x['ritiro'] && self::giorno_ritiro( $x ) === $g ) {
					$righe[] = array( $x['ldv'], $x['rif'], $x['nome'], $x['loc'], (int) $x['colli'], null );
				}
			}
		}
		if ( $prima ) {
			$g = current_time( 'Y-m-d' );
		}
		$s     = ssfa_settings();
		$neg   = get_bloginfo( 'name' );
		$ind   = trim( get_option( 'woocommerce_store_address', '' ) . ', ' . get_option( 'woocommerce_store_postcode', '' ) . ' ' . get_option( 'woocommerce_store_city', '' ), ', ' );
		$cod   = 'gls' === $cor && ! empty( $s['gls_cliente'] ) ? 'Cliente GLS ' . $s['gls_cliente'] . ( ! empty( $s['gls_sede'] ) ? ' – sede ' . $s['gls_sede'] : '' ) : '';
		$colli = array_sum( array_column( $righe, 4 ) );
		$kg    = array_sum( array_filter( array_column( $righe, 5 ) ) );
		$gls   = 'gls' === $cor;
		$tit   = ( $prima ? 'Elenco spedizioni da trasmettere' : 'Distinta di affidamento' ) . ' ' . ( $gls ? 'GLS' : 'SDA' );
		// Una pagina A4 finché ci sta (carattere più piccolo con più righe); oltre, più pagine, ognuna da firmare.
		$max   = 58;
		$pag   = $righe ? array_chunk( $righe, $max, true ) : array( array() );
		$np    = count( $pag );
		$n1    = count( $pag[0] );
		$fs    = $np > 1 || $n1 > 45 ? 9 : ( $n1 > 30 ? 10.5 : 12 );
		$pad   = $fs < 10 ? 2 : ( $fs < 12 ? 3 : 5 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>' . esc_html( $tit . ' ' . wp_date( 'd-m-Y', strtotime( $g . ' 12:00' ) ) ) . '</title><style>@page{size:A4;margin:8mm}body{font:' . $fs . 'px Arial,sans-serif;margin:14px;color:#111}h1{font-size:16px;margin:0 0 2px}.pg{page-break-after:always;break-after:page}.pg:last-child{page-break-after:auto;break-after:auto}table{width:100%;border-collapse:collapse;margin-top:6px}th,td{border:1px solid #999;padding:' . $pad . 'px 5px;text-align:left;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:220px}th{background:#eee}td.n,th.n{text-align:right}td.v{width:22px}tr{page-break-inside:avoid}.firme{display:flex;gap:24px;margin-top:16px}.firme div{flex:1;border-top:1px solid #000;padding-top:3px}.testa{display:flex;justify-content:space-between;gap:10px}.ver{background:#fff3cd;border:1px solid #e0b100;padding:6px 8px;margin-top:6px}@media print{button{display:none}body{margin:0}}</style></head><body>';
		$cum = 0;
		foreach ( $pag as $i => $pp ) {
			$pc = array_sum( array_column( $pp, 4 ) );
			echo '<div class="pg">';
			printf( '<div class="testa"><div><h1>%s</h1><div><strong>%s</strong> · %s%s</div></div><div style="text-align:right"><div style="font-size:14px"><strong>%s</strong></div><div>%d spedizioni · <strong>%d colli</strong>%s%s</div>%s</div></div>', esc_html( $tit ), esc_html( $neg ), esc_html( $ind ), $cod ? ' · ' . esc_html( $cod ) : '', esc_html( ucfirst( wp_date( 'l d/m/Y', strtotime( $g . ' 12:00' ) ) ) ), count( $righe ), $colli, $kg ? ' · ' . esc_html( number_format_i18n( $kg, 1 ) ) . ' kg' : '', $np > 1 ? ' · <strong>pagina ' . ( $i + 1 ) . ' di ' . $np . '</strong>' : '', 0 === $i ? '<button onclick="window.print()" style="margin-top:4px;padding:5px 12px">🖨️ Stampa</button>' : '' );
			if ( $prima && 0 === $i ) {
				echo '<div class="ver">Da controllare <strong>prima</strong> di premere 📤 Trasmetti: spunta ogni pacco caricato sul furgone. Se il corriere ne conta meno, la riga senza spunta è quella mancante (attenzione alle spedizioni con più colli).</div>';
			}
			echo '<table><thead><tr><th>#</th>' . ( $prima ? '<th>✓</th>' : '' ) . '<th>Spedizione</th><th>Rif. ordine</th><th>Destinatario</th><th>Località</th><th class="n">Colli</th>' . ( $gls ? '<th class="n">Peso kg</th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $pp as $k => $r ) {
				printf( '<tr><td>%d</td>%s<td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td class="n">%s</td>%s</tr>', $k + 1, $prima ? '<td class="v">☐</td>' : '', esc_html( $r[0] ), esc_html( $r[1] ), esc_html( $r[2] ), esc_html( $r[3] ), $r[4] > 1 ? '<strong>' . (int) $r[4] . '</strong>' : (int) $r[4], $gls ? '<td class="n">' . esc_html( number_format_i18n( (float) $r[5], 1 ) ) . '</td>' : '' );
			}
			if ( ! $pp ) {
				echo '<tr><td colspan="8">' . ( $prima ? 'Nessuna etichetta da trasmettere.' : 'Nessuna spedizione affidata in questo giorno.' ) . '</td></tr>';
			}
			$cum += $pc;
			printf( '<tr><th colspan="%d" style="text-align:right">%s</th><th class="n">%d</th>%s</tr></tbody></table>', $prima ? 6 : 5, $np > 1 ? 'Colli in questa pagina (fin qui ' . $cum . ' di ' . $colli . ')' : 'Totale', $pc, $gls ? '<th class="n">' . esc_html( number_format_i18n( array_sum( array_filter( array_column( $pp, 5 ) ) ), 1 ) ) . '</th>' : '' );
			if ( ! $prima ) {
				echo '<p style="margin:8px 0 0">Il corriere dichiara di aver ritirato i colli elencati in questa pagina, in numero di <strong>' . (int) $pc . '</strong>' . ( $np > 1 ? ' (totale distinta ' . (int) $colli . ' colli, ' . $np . ' pagine)' : '' ) . ', integri.</p>';
			}
			echo '<div class="firme"><div>Data e ora del ritiro</div><div>Nome e firma del corriere</div><div>Firma del mittente</div></div></div>';
		}
		echo '</body></html>';
		exit;
	}

	/** Pagina "Affidate": SDA con ritiro prenotato e GLS con giornata chiusa, fuori dalla pagina di lavoro. */
	private static function affidate() {
		echo '<p class="ssfa-sotto" style="font-size:14px">Spedizioni consegnate al corriere: SDA consegnate al corriere, GLS con la giornata chiusa. Lo stato della consegna si segue nella pagina Spedizioni.</p>';
		$p = array_filter( self::pronte(), fn( $x ) => '' !== $x['ritiro'] );
		printf( '<h2 style="margin-top:24px">🔵 SDA <span class="ssfa-pill verde">%d</span> <small>(ultimi 14 giorni)</small></h2>', count( $p ) );
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Riferimento</th><th>Destinatario</th><th>LDV</th><th class="num">Colli</th><th>Generata</th><th>Ritiro</th><th>Stato</th></tr></thead><tbody>';
		$per = array();
		foreach ( $p as $id => $x ) {
			$per[ self::giorno_ritiro( $x ) ][ $id ] = $x;
		}
		krsort( $per );
		$non = wp_create_nonce( 'ssfa_etichette' );
		foreach ( $per as $g => $gruppo ) {
			printf( '<tr class="ssfa-giorno" data-g="sda-' . esc_attr( $g ) . '" style="background:#eef6fc;cursor:pointer"><td colspan="7"><strong style="font-size:14px"><span class="ssfa-fr">▸</span> 📅 %s</strong> — %d spedizioni · %d colli <a class="button button-small" style="margin-left:10px" href="%s" target="_blank">🖨️ Distinta da far firmare</a></td></tr>', esc_html( ucfirst( wp_date( 'l d/m/Y', strtotime( $g . ' 12:00' ) ) ) ), count( $gruppo ), array_sum( array_map( fn( $x ) => (int) $x['colli'], $gruppo ) ), esc_url( admin_url( 'admin-post.php?action=ssfa_distinta&corriere=sda&giorno=' . $g . '&_wpnonce=' . $non ) ) );
		foreach ( $gruppo as $id => $x ) {
			printf(
				'<tr class="ssfa-gr" data-g="sda-' . esc_attr( $g ) . '" style="display:none"><td><strong>%s</strong></td><td>%s <small>%s</small></td><td><a href="%s" target="_blank">%s</a>%s</td><td class="num">%d</td><td>%s</td><td><span class="ssfa-pill verde">%s</span></td><td>%s</td></tr>',
				self::link_ordine( $x['rif'] ), // phpcs:ignore
				esc_html( $x['nome'] ),
				esc_html( $x['loc'] ),
				esc_url( SSFA_Spedizioni::link( $x['ldv'], 'SDA' ) ),
				esc_html( $x['ldv'] ),
				self::link_ristampa( $id ), // phpcs:ignore
				(int) $x['colli'],
				esc_html( gmdate( 'd/m', strtotime( $x['data'] ) ) ),
				esc_html( preg_match( '/^\d{4}-/', $x['ritiro'] ) ? gmdate( 'd/m', strtotime( $x['ritiro'] ) ) : $x['ritiro'] ),
				SSFA_Spedizioni::pill_tracking( $x['ldv'] ) ?: '<small style="color:#8c8f94">—</small>' // phpcs:ignore
			);
		}
		}
		if ( ! $p ) {
			echo '<tr><td colspan="7">Nessun ritiro SDA prenotato.</td></tr>';
		}
		echo '</tbody></table>';
		if ( class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ) {
			SSFA_Gls::affidate();
		}
		// Giorni chiusi di default: clic sulla riga del giorno per aprirlo (il pulsante della distinta non chiude).
		echo '<script>jQuery(function($){$(document).on("click","tr.ssfa-giorno",function(e){if($(e.target).closest("a,button,input").length)return;var g=$(this).data("g"),$r=$("tr.ssfa-gr").filter(function(){return $(this).data("g")===g;}),ap=!$r.first().is(":visible");$r.toggle(ap);$(this).find(".ssfa-fr").text(ap?"▾":"▸");});var a=new URLSearchParams(location.search).get("aperto");if(a){var $h=$("tr.ssfa-giorno").filter(function(){return $(this).data("g")===a;});$h.trigger("click");if($h.length){$("html,body").animate({scrollTop:$h.offset().top-80},200);}}});</script>';
	}

	/** Telefono e nome del destinatario di una lettera di vettura generata da qui (per avvisare il cliente). */
	public static function telefono( $ldv ) {
		return ( (array) get_option( self::TEL, array() ) )[ $ldv ] ?? null;
	}

	/** Avvia su spedireonline lo scarico dei nuovi ordini dai negozi collegati (pulsante e ogni 5 minuti). */
	public static function scarica() {
		$n = self::api( 'GET', '/negozi' );
		if ( is_wp_error( $n ) ) {
			return $n;
		}
		$fatti = array();
		foreach ( (array) ( $n['negozi'] ?? array() ) as $neg ) {
			if ( ! empty( $neg['scaricabile'] ) ) {
				$r       = self::api( 'POST', '/negozi/' . (int) $neg['id'] . '/scarica-ordini', new stdClass() );
				$msg     = is_wp_error( $r ) ? $r->get_error_message() : '';
				if ( '' === $msg ) {
					$fatti[] = $neg['nome'];
				}
			}
		}
		$t = $fatti ? 'spedireonline: scarico avviato (' . implode( ', ', $fatti ) . ').' : 'spedireonline: nessun negozio attivo da scaricare.';
		update_option( 'ssfa_scarica_ultimo', array( 'data' => current_time( 'mysql' ), 'msg' => $t ), false );
		return $t;
	}

	/** Ogni 5 minuti: nuovi ordini dai negozi in spedireonline (così compaiono in "Crea" senza premere). */
	public static function giro_scarica() {
		if ( self::attivo() ) {
			self::scarica();
			// Di notte solo lo scarico (2 chiamate leggere): niente letture Amazon né conteggi.
			$ora = (int) current_time( 'G' );
			if ( $ora < 7 || $ora >= 22 ) {
				return;
			}
			// Ordini Amazon riletti solo se la copia ha più di 10 minuti (quota Amazon: al massimo una lettura ogni 10 minuti).
			if ( null === self::copia( self::CACHE_DASPED, true ) ) {
				self::leggi_amazon();
			}
			// Numero nel menu, aggiornato anche senza aprire la pagina; ma Sell&Send (7 pagine web) non si rilegge da qui:
			// il conteggio si aggiorna solo finché la sua copia, fatta aprendo la pagina, è valida.
			if ( class_exists( 'SSFA_Sellsend' ) && SSFA_Sellsend::attivo() && false === get_transient( 'ssfa_ss_ordini' ) ) {
				return;
			}
			self::$in_pagina = true;
			$att             = self::in_attesa();
			if ( ! is_wp_error( $att ) ) {
				self::salva_da_creare( $att );
			}
		}
	}

	const DAFARE = 'ssfa_et_dafare'; // spedizioni ancora senza etichetta (per il numero nel menu)

	/** Conta le spedizioni ancora da creare (non già spedite, non nel cestino) e lo salva per il menu. */
	private static function salva_da_creare( $att ) {
		$amz = self::stato_amazon( $att );
		$ces = self::cestino();
		$n   = count( array_filter( $att, fn( $s ) => '' === self::gia_spedito( $s, $amz ) && ! isset( $ces[ (int) $s['id'] ] ) ) );
		if ( (int) get_option( self::DAFARE, -1 ) !== $n ) {
			update_option( self::DAFARE, $n, true );
		}
		// Diviso per scheda: GLS tutto quello che GLS serve, SDA isole minori e comuni bloccati (o tutto, se GLS è spento).
		$gls = class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo();
		$d   = array( 'gls' => 0, 'sda' => 0 );
		foreach ( $att as $s ) {
			if ( '' !== self::gia_spedito( $s, $amz ) || isset( $ces[ (int) $s['id'] ] ) ) {
				continue;
			}
			$no_gls = $gls ? '' !== SSFA_Gls::sconsigliata( (array) ( $s['destinatario'] ?? array() ) ) : true;
			if ( $gls && ! $no_gls ) {
				++$d['gls'];
			} elseif ( empty( $s['sito'] ) && empty( $s['annullata'] ) ) {
				++$d['sda'];
			}
		}
		if ( get_option( self::DAFARE2 ) !== $d ) {
			update_option( self::DAFARE2, $d, true );
		}
	}

	const DAFARE2 = 'ssfa_et_dafare2'; // array( 'gls' => n, 'sda' => n ) etichette ancora da fare, per le schede

	/**
	 * «Impronta» di quello che c'è da spedire, solo da dati salvati (nessuna chiamata esterna): ordini Amazon
	 * da spedire (riletti dal controllo ogni 5 minuti), ordini del sito in lavorazione, etichette aperte e pronte.
	 * Se cambia, la pagina ferma si ricarica da sola.
	 */
	public static function firma() {
		$c   = get_option( self::CACHE_DASPED );
		$amz = is_array( $c ) && is_array( $c['v'] ?? null ) ? array_keys( $c['v'] ) : array();
		sort( $amz );
		$sito = function_exists( 'wc_get_orders' ) ? wc_get_orders( array( 'status' => 'processing', 'limit' => 100, 'return' => 'ids' ) ) : array();
		sort( $sito );
		$gls = class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ? SSFA_Gls::conteggi() : array();
		$pr  = array_filter( self::pronte(), fn( $p ) => '' === $p['ritiro'] );
		return md5( wp_json_encode( array( $amz, $sito, $gls, count( $pr ), get_option( self::DAFARE2 ) ) ) );
	}

	public static function ajax_firma() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::firma() );
	}

	/** Numero per il menu: spedizioni da creare + etichette GLS e SDA da stampare. Solo dati salvati (nessuna chiamata). */
	public static function da_fare() {
		$n = max( 0, (int) get_option( self::DAFARE, 0 ) );
		if ( class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ) {
			$n += SSFA_Gls::conteggi()['da'];
		}
		return $n + count( array_filter( self::pronte(), fn( $p ) => empty( $p['stampata'] ) && '' === $p['ritiro'] ) );
	}

	public static function pianifica() {
		if ( ! wp_next_scheduled( 'ssfa_cron_blocchi' ) ) {
			wp_schedule_event( ( new DateTime( 'today 07:00', wp_timezone() ) )->getTimestamp() + DAY_IN_SECONDS, 'twicedaily', 'ssfa_cron_blocchi' );
		}
		if ( ! wp_next_scheduled( 'ssfa_cron_ritardi' ) ) {
			$t = ( new DateTime( 'today 19:15', wp_timezone() ) )->getTimestamp();
			wp_schedule_event( $t < time() ? $t + DAY_IN_SECONDS : $t, 'daily', 'ssfa_cron_ritardi' );
		}
		$ev = wp_get_scheduled_event( 'ssfa_cron_scarica' );
		if ( ! $ev || 'ssfa_5min' !== $ev->schedule ) {
			wp_clear_scheduled_hook( 'ssfa_cron_scarica' );
			wp_schedule_event( time() + 120, 'ssfa_5min', 'ssfa_cron_scarica' );
		}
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
			// 1) Amazon: l'elenco certo degli ordini da spedire. 2) Nome e via da Sell&Send e spedireonline.
			$am = self::amazon_da_spedire( true );
			$bi = (array) get_option( SSFA_Gls::BLOCCATI . '_info', array() );
			if ( strtotime( (string) ( $bi['data'] ?? '2000-01-01' ) ) < current_time( 'timestamp' ) - 3 * HOUR_IN_SECONDS ) {
				SSFA_Gls::aggiorna_bloccati(); // avviso GLS dei comuni bloccati, al massimo ogni 3 ore
			}
			$ss = class_exists( 'SSFA_Sellsend' ) ? SSFA_Sellsend::ordini( true ) : array();
			$sp = self::scarica();
			if ( is_wp_error( $am ) ) {
				$t = '1) ❌ ' . $am->get_error_message() . ' 2) ';
			} else {
				$att  = self::in_attesa();
				$solo = is_wp_error( $att ) ? array() : array_filter( $att, fn( $s ) => ! empty( $s['solo_amz'] ) );
				$t    = sprintf( '1) Amazon: %d ordini da spedire. 2) ', count( $am ) );
				$t   .= $solo
					? sprintf( '%d completati o già con etichetta; ⚠️ %d senza nome e via (%s): non ancora arrivati su Sell&Send, riprova tra qualche minuto. ', count( $am ) - count( $solo ), count( $solo ), implode( ', ', wp_list_pluck( $solo, 'riferimento' ) ) )
					: 'tutti completati con nome e via (o già con etichetta). ';
			}
			$t .= is_wp_error( $ss ) ? 'Sell&Send ❌ ' . $ss->get_error_message() . '. ' : 'Sell&Send: ' . count( (array) $ss ) . ' ordini letti. ';
			$t .= is_wp_error( $sp ) ? 'spedireonline ❌ ' . $sp->get_error_message() : $sp;
			set_transient( 'ssfa_scarica_msg_' . get_current_user_id(), $t, 120 );
			wp_send_json_success( $t );
		}
		if ( ! $ids ) {
			wp_send_json_error( 'Seleziona almeno una spedizione.' );
		}
		if ( 'cestino' === $op || 'ripristina' === $op ) {
			$c = self::cestino();
			foreach ( $ids as $id ) {
				if ( 'cestino' === $op ) {
					$c[ $id ] = current_time( 'Y-m-d' );
				} else {
					unset( $c[ $id ] );
				}
			}
			update_option( self::CESTINO, $c, false );
			wp_send_json_success( 'cestino' === $op ? 'Spostate nel cestino (recuperabili dal filtro 🗑️ Cestino).' : 'Ripristinate tra quelle da lavorare.' );
		}
		if ( 'genera' === $op ) {
			self::genera( $ids );
		}
		if ( 'ritiro' === $op ) {
			self::ritiro( $ids );
		}
		if ( 'affida' === $op ) {
			// Ritiro fisso SDA: nessuna prenotazione, le spedizioni passano in Affidate con la data di oggi.
			$pr  = (array) get_option( self::PRONTE, array() );
			$g   = current_time( 'Y-m-d' );
			$n   = 0;
			$amz  = array();
			$sito = 0;
			foreach ( $ids as $i => $id ) {
				if ( ! isset( $pr[ $id ] ) || '' !== $pr[ $id ]['ritiro'] ) {
					continue;
				}
				$pr[ $id ]['ritiro'] = $g;
				++$n;
				if ( class_exists( 'SSFA_Gls' ) && preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $pr[ $id ]['rif'] ) ) {
					$i && usleep( 500000 );
					$pr[ $id ]['amz'] = SSFA_Gls::conferma_sda( $pr[ $id ]['rif'], $pr[ $id ]['ldv'] );
					$amz[]            = $pr[ $id ]['rif'] . ': ' . $pr[ $id ]['amz'];
				} elseif ( ! preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $pr[ $id ]['rif'] ) && function_exists( 'wc_get_orders' ) && ( $w = self::trova_ordine( (string) $pr[ $id ]['rif'] ) ) instanceof WC_Order ) { // phpcs:ignore
					// Ordine del sito: tracking SDA nell'ordine, nota al cliente col link e Completato (come per GLS).
					class_exists( 'SSFA_Gls' ) && SSFA_Gls::tracking_ordine( $w, $pr[ $id ]['ldv'], 'sda' );
					if ( $w->has_status( array( 'processing', 'on-hold' ) ) ) {
						$w->add_order_note( 'Spedito con SDA, tracking ' . $pr[ $id ]['ldv'] . ': ' . SSFA_Spedizioni::link( $pr[ $id ]['ldv'], 'SDA' ), 1 );
						$w->update_status( 'completed', 'Affidato a SDA (' . $pr[ $id ]['ldv'] . ').' );
						++$sito;
					}
				}
				update_option( self::PRONTE, $pr, false );
			}
			wp_send_json_success( $n . ' spedizioni SDA consegnate al corriere oggi.' . ( $amz ? ' Amazon: ' . implode( ' · ', $amz ) . '.' : '' ) . ( $sito ? ' ' . $sito . ' ordini del sito segnati Completati con il tracking.' : '' ) );
		}
		if ( 'annulla' === $op ) {
			// Annulla la LDV su spedireonline (finché non è ritirata) e rimette la spedizione in "Genera LDV".
			$pr   = (array) get_option( self::PRONTE, array() );
			$tel  = (array) get_option( self::TEL, array() );
			$fat  = array();
			$err  = array();
			foreach ( $ids as $id ) {
				$x = $pr[ $id ] ?? null;
				if ( ! $x ) {
					continue;
				}
				if ( empty( $x['basic'] ) ) {
					$err[] = $x['ldv'] . ': generata dall\'area di preparazione, annullala nel portale e poi usa ↩️ Rimetti';
					continue;
				}
				$sid = self::id_sped( $x );
				$r   = $sid ? SSFA_Resi::annulla_ldv( $sid, 'Annullata dal sito (' . $x['rif'] . ')' ) : new WP_Error( 'ssfa', 'spedizione non trovata su spedireonline' );
				if ( is_wp_error( $r ) ) {
					$err[] = $x['ldv'] . ': ' . $r->get_error_message();
					continue;
				}
				if ( ! empty( $x['pdf'] ) ) {
					wp_delete_file( SSFA_Resi::cartella() . '/' . basename( $x['pdf'] ) );
				}
				unset( $pr[ $id ], $tel[ $x['ldv'] ] );
				$fat[] = $x['ldv'];
				update_option( self::PRONTE, $pr, false );
			}
			update_option( self::TEL, $tel, false );
			$t = $fat ? count( $fat ) . ' LDV annullate (' . implode( ', ', $fat ) . ') e rimesse in "Genera LDV". Non consegnare quei pacchi al corriere.' : '';
			if ( $err ) {
				wp_send_json_error( trim( $t . ' Non annullate: ' . implode( ' · ', $err ) ) );
			}
			wp_send_json_success( $t );
		}
		if ( 'rimetti' === $op ) {
			// LDV annullata nel portale (anche quelle generate dall'area di preparazione): la spedizione torna in "Genera LDV".
			$pr  = (array) get_option( self::PRONTE, array() );
			$tel = (array) get_option( self::TEL, array() );
			$n   = 0;
			foreach ( $ids as $id ) {
				if ( isset( $pr[ $id ] ) && '' === $pr[ $id ]['ritiro'] ) {
					if ( ! empty( $pr[ $id ]['pdf'] ) ) {
						wp_delete_file( SSFA_Resi::cartella() . '/' . basename( $pr[ $id ]['pdf'] ) );
					}
					unset( $tel[ $pr[ $id ]['ldv'] ?? '' ], $pr[ $id ] );
					++$n;
				}
			}
			update_option( self::PRONTE, $pr, false );
			update_option( self::TEL, $tel, false );
			wp_send_json_success( $n . ' rimesse in "Genera LDV".' );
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
			$g = isset( $info[ $id ] ) ? ( empty( $info[ $id ]['solo_amz'] ) ? self::gia_spedito( $info[ $id ], $amz ) : 'mancano nome e via: aspetta Sell&Send' ) : '';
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
		$fatte  = array(); // id delle spedizioni con LDV generata ora
		$err    = $tolti ? array( 'saltate perché ' . implode( ' · ', $tolti ) ) : array();
		if ( self::basic() ) {
			// API Basic: si indica il servizio (l'area di preparazione lo lascia vuoto e SDA rifiuta la LDV).
			$noi = SSFA_Resi::noi();
			if ( '' === (string) $noi['tel'] || 5 !== strlen( (string) $noi['cap'] ) || 2 !== strlen( (string) $noi['prov'] ) ) {
				wp_send_json_error( 'Manca il tuo indirizzo completo di telefono (mittente SDA): compilalo una volta nel passo 3 → Resi → "Il tuo indirizzo" e premi 💾 Salva.' );
			}
			$serv  = self::servizio();
			$peso_d = (float) ( get_user_meta( get_current_user_id(), 'ssfa_gls_peso', true ) ?: 2 );
			$area   = array(); // riferimento già presente su spedireonline: LDV dalla riga dell'area di preparazione
			foreach ( array_values( $ids ) as $n => $id ) {
				$s = $info[ $id ] ?? null;
				if ( ! $s ) {
					$err[] = $id . ': non più tra le spedizioni in attesa';
					continue;
				}
				$rif = (string) ( $s['riferimento'] ?? $id );
				if ( ! empty( $s['contrassegno'] ) ) {
					$err[] = $rif . ': ha il contrassegno, generala dal portale';
					continue;
				}
				$d     = (array) ( $s['destinatario'] ?? array() );
				$t     = preg_replace( '/[^\d+]/', '', (string) ( $d['cellulare'] ?? $d['telefono'] ?? '' ) );
				$colli = max( 1, (int) ( $s['colli'] ?? 1 ) );
				$ps    = class_exists( 'SSFA_Pesi' ) ? SSFA_Pesi::di( $s, $amz ) : null;
				$peso  = (float) ( $s['peso'] ?? 0 ) ?: ( $ps ? (float) $ps['reale'] : 0 ) ?: $peso_d * $colli;
				$dest  = array(
					'nome'  => (string) ( $d['ragioneSociale'] ?? '' ),
					'ind'   => (string) ( $d['indirizzo'] ?? '' ),
					'cap'   => (string) ( $d['cap'] ?? '' ),
					'loc'   => (string) ( $d['localita'] ?? '' ),
					'prov'  => (string) ( $d['provincia'] ?? '' ),
					'tel'   => $t,
					'email' => (string) ( $d['email'] ?? '' ),
				);
				$n && usleep( 300000 );
				$r = SSFA_Resi::crea_ldv( $dest, $colli, $peso, $rif, (string) ( $s['prodotto'] ?? $s['contenuto'] ?? '' ), $serv, ! empty( $ps['dim'] ) ? $ps['dim'] : array( 40, 30, 10 ) );
				if ( is_wp_error( $r ) ) {
					if ( 0 === strpos( $r->get_error_message(), 'ERR001' ) && ! empty( $s['servizio'] ) ) {
						// La spedizione del negozio esiste già con il servizio: si genera quella, senza doppioni.
						$area[] = $id;
						continue;
					}
					$err[] = $rif . ': ' . $r->get_error_message();
					continue;
				}
				$pdf = '';
				if ( '' !== $r['pdf'] ) {
					$pdf = 'sda-' . preg_replace( '/\W/', '', $r['ldv'] ) . '-' . wp_generate_password( 12, false ) . '.pdf';
					file_put_contents( SSFA_Resi::cartella() . '/' . $pdf, $r['pdf'] ); // phpcs:ignore
				}
				$pronte[ $id ] = array(
					'ldv'      => $r['ldv'],
					'corriere' => 'SDA ' . self::servizio_nome(),
					'rif'      => $rif,
					'nome'     => $dest['nome'],
					'loc'      => trim( $dest['loc'] . ' ' . ( '' !== $dest['prov'] ? '(' . $dest['prov'] . ')' : '' ) ),
					'colli'    => $colli,
					'peso'     => $peso,
					'data'     => current_time( 'Y-m-d' ),
					'ritiro'   => '',
					'basic'    => 1,
					'idsped'   => (int) $r['id'],
					'pdf'      => $pdf,
				);
				// Salvate subito: se la richiesta dopo va in errore questa LDV non si rifà.
				update_option( self::PRONTE, $pronte, false );
				if ( '' !== $t ) {
					$tel[ $r['ldv'] ] = array( 'tel' => $t, 'data' => current_time( 'Y-m-d' ), 'rif' => $rif ) + $dest;
				}
				$fatte[] = $id;
				++$ok;
			}
			$ids = $area;
		}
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
				$fatte[] = $id;
				++$ok;
			}
		}
		// Telefoni tenuti 13 mesi, come l'archivio delle consegne.
		$limite = gmdate( 'Y-m-d', strtotime( '-13 months' ) );
		$tel    = array_filter( $tel, fn( $x ) => ( $x['data'] ?? '' ) >= $limite );
		if ( ! empty( $_POST['stampa'] ) && $fatte ) {
			// "Genera e stampa": il PDF unico si apre subito, quindi passano diritte al passo 3.
			foreach ( $fatte as $id ) {
				$pronte[ $id ]['stampata'] = current_time( 'Y-m-d H:i:s' );
			}
			update_option( self::PRONTE, $pronte, false );
			update_option( self::TEL, $tel, false );
			wp_send_json_success( array( 'msg' => sprintf( '%d etichette generate e mandate in stampa.', $ok ) . ( $err ? ' Non generate: ' . implode( ' · ', $err ) : '' ), 'ids' => $fatte ) );
		}
		update_option( self::PRONTE, $pronte, false );
		update_option( self::TEL, $tel, false );
		if ( $err ) {
			wp_send_json_error( sprintf( '%d etichette generate. Non generate: %s', $ok, implode( ' · ', $err ) ) );
		}
		wp_send_json_success( sprintf( '%d etichette generate.', $ok ) );
	}

	private static function ritiro( $ids ) {
		$r = self::prenota_ritiro( $ids, sanitize_text_field( wp_unslash( $_POST['data'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ) ); // phpcs:ignore
		is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( $r );
	}

	/** Prenota il ritiro SDA delle spedizioni indicate (pulsante e giro serale). Testo dell'esito o WP_Error. */
	public static function prenota_ritiro( $ids, $data = '', $note = '' ) {
		$pronte = (array) get_option( self::PRONTE, array() );
		$bas    = array_values( array_filter( array_map( 'intval', $ids ), fn( $id ) => ! empty( $pronte[ $id ]['basic'] ) ) );
		$ids    = array_values( array_diff( array_map( 'intval', $ids ), $bas ) );
		$testi  = array();
		if ( $bas ) {
			$r = self::ritiro_basic( $bas, $data, $note );
			if ( is_wp_error( $r ) && ! $ids ) {
				return $r;
			}
			$testi[] = is_wp_error( $r ) ? '❌ ' . $r->get_error_message() : $r;
		}
		if ( ! $ids ) {
			return implode( ' ', $testi );
		}
		$r = self::prenota_ritiro_prep( $ids, $data, $note );
		if ( is_wp_error( $r ) && ! $testi ) {
			return $r;
		}
		$testi[] = is_wp_error( $r ) ? '❌ ' . $r->get_error_message() : $r;
		return implode( ' ', $testi );
	}

	/** Ritiro delle LDV create con l'API Basic (al nostro indirizzo) e conferma degli ordini su Amazon. */
	private static function ritiro_basic( $ids, $data, $note ) {
		$pronte = (array) get_option( self::PRONTE, array() );
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d$/', $data ) ) {
			// Senza data (giro della sera): il prossimo giorno feriale.
			$g = strtotime( current_time( 'Y-m-d' ) . ' 12:00 +1 day' );
			while ( (int) gmdate( 'N', $g ) > 5 ) {
				$g += DAY_IN_SECONDS;
			}
			$data = gmdate( 'Y-m-d', $g );
		}
		$colli = 0;
		$peso  = 0;
		foreach ( $ids as $id ) {
			$colli += (int) $pronte[ $id ]['colli'];
			$peso  += (float) ( $pronte[ $id ]['peso'] ?? 0 ) ?: 2 * (int) $pronte[ $id ]['colli'];
		}
		$cod = SSFA_Resi::ritiro_noi( $colli, $peso, $data, $note );
		if ( is_wp_error( $cod ) ) {
			return $cod;
		}
		$amz = array();
		foreach ( $ids as $n => $id ) {
			$pronte[ $id ]['ritiro'] = $data;
			if ( class_exists( 'SSFA_Gls' ) && preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $pronte[ $id ]['rif'] ) ) {
				$n && usleep( 500000 );
				$pronte[ $id ]['amz'] = SSFA_Gls::conferma_sda( $pronte[ $id ]['rif'], $pronte[ $id ]['ldv'] );
				$amz[]                = $pronte[ $id ]['rif'] . ': ' . $pronte[ $id ]['amz'];
			}
		}
		update_option( self::PRONTE, $pronte, false );
		return 'Ritiro SDA prenotato per il ' . gmdate( 'd/m', strtotime( $data ) ) . ( '' !== $cod ? ' (codice ' . $cod . ')' : '' ) . ', ' . $colli . ' colli.' . ( $amz ? ' Amazon: ' . implode( ' · ', $amz ) . '.' : '' );
	}

	/** Ritiro delle LDV dell'area di preparazione. */
	private static function prenota_ritiro_prep( $ids, $data = '', $note = '' ) {
		$corpo = array( 'ids' => array_values( array_map( 'intval', $ids ) ) );
		if ( preg_match( '/^\d{4}-\d\d-\d\d$/', $data ) ) {
			$corpo['data'] = $data;
		}
		if ( '' !== $note ) {
			$corpo['note'] = mb_substr( $note, 0, 200 );
		}
		$b = self::api( 'POST', '/ritiri', $corpo, 60 );
		if ( is_wp_error( $b ) ) {
			return $b;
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
		return 'Ritiro SDA prenotato' . ( '' !== $quando ? ' per il ' . $quando : '' ) . ( $cod ? ' (codice ' . $cod . ')' : '' ) . '.';
	}

	/** Giro serale (stessa ora dell'invio GLS): prenota il ritiro SDA delle etichette stampate senza ritiro. */
	public static function giro_sda_sera() {
		$a = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::auto() : array();
		if ( empty( $a['sda_sera'] ) || ! self::attivo() ) {
			return;
		}
		$pr  = array_filter( self::pronte(), fn( $p ) => '' === $p['ritiro'] && ! empty( $p['stampata'] ) );
		$non = count( array_filter( self::pronte(), fn( $p ) => '' === $p['ritiro'] && empty( $p['stampata'] ) ) );
		if ( ! $pr && ! $non ) {
			return;
		}
		$r   = $pr ? self::prenota_ritiro( array_keys( $pr ) ) : 'Nessuna etichetta SDA stampata in attesa di ritiro.';
		$msg = is_wp_error( $r ) ? '❌ Ritiro SDA non prenotato: ' . $r->get_error_message() : $r . ' Spedizioni: ' . count( $pr ) . '.';
		if ( $non ) {
			$msg .= "\n\nAttenzione: " . $non . ' LDV SDA generate ma non stampate sono rimaste senza ritiro.';
		}
		update_option( 'ssfa_auto_sda_ultimo', array( 'data' => current_time( 'mysql' ), 'msg' => $msg ), false );
		$to = (string) ( ssfa_settings()['alert_email'] ?? '' );
		if ( '' !== trim( $to ) ) {
			wp_mail( $to, '[' . get_bloginfo( 'name' ) . '] Ritiro SDA automatico della sera', $msg . "\n\n" . self::url( array( 'vista' => 'affidate' ) ) );
		}
	}


	/** Id spedireonline di una LDV generata da qui (salvato, altrimenti cercato col tracking). */
	private static function id_sped( $x ) {
		return (int) ( $x['idsped'] ?? 0 ) ?: SSFA_Spedireonline::id_spedizione( $x['ldv'] );
	}

	/** PDF salvato di una LDV generata da qui; se manca lo riscarica da spedireonline e lo salva. Percorso o ''. */
	private static function pdf_basic( $id, &$pr ) {
		$x    = $pr[ $id ];
		$file = empty( $x['pdf'] ) ? '' : SSFA_Resi::cartella() . '/' . basename( (string) $x['pdf'] );
		if ( $file && file_exists( $file ) ) {
			return $file;
		}
		$sid = self::id_sped( $x );
		$f   = $sid ? self::api( 'GET', '/spedizioni/' . $sid . '/etichetta', null, 60, true ) : null;
		if ( ! $f || is_wp_error( $f ) || false === stripos( (string) $f['tipo'], 'pdf' ) ) {
			return '';
		}
		$nome = 'sda-' . preg_replace( '/\W/', '', $x['ldv'] ) . '-' . wp_generate_password( 12, false ) . '.pdf';
		file_put_contents( SSFA_Resi::cartella() . '/' . $nome, $f['raw'] ); // phpcs:ignore
		$pr[ $id ]['pdf']    = $nome;
		$pr[ $id ]['idsped'] = $sid;
		update_option( self::PRONTE, $pr, false );
		return SSFA_Resi::cartella() . '/' . $nome;
	}

	/** Ristampa l'etichetta di qualunque LDV SDA del conto spedireonline (pagina Tracking). */
	public static function ristampa_sda() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) || ! self::attivo() ) {
			wp_die( 'Non autorizzato o token API spedireonline mancante.' );
		}
		$ldv = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_GET['ldv'] ?? '' ) ) ); // phpcs:ignore
		$pr  = (array) get_option( self::PRONTE, array() );
		foreach ( $pr as $id => $x ) {
			if ( strtoupper( (string) $x['ldv'] ) === $ldv ) {
				$file = self::pdf_basic( $id, $pr );
				if ( '' !== $file ) {
					header( 'Content-Type: application/pdf' );
					header( 'Content-Disposition: inline; filename="sda-' . $ldv . '.pdf"' );
					readfile( $file ); // phpcs:ignore
					exit;
				}
			}
		}
		$sid = '' !== $ldv ? SSFA_Spedireonline::id_spedizione( $ldv ) : 0;
		$f   = $sid ? self::api( 'GET', '/spedizioni/' . $sid . '/etichetta', null, 60, true ) : null;
		if ( ! $f || is_wp_error( $f ) || false === stripos( (string) $f['tipo'], 'pdf' ) ) {
			wp_die( 'Etichetta non disponibile su spedireonline per la LDV ' . esc_html( $ldv ) . ' (forse annullata o di un altro conto).' );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="sda-' . $ldv . '.pdf"' );
		echo $f['raw']; // phpcs:ignore
		exit;
	}

	/** Link per ristampare l'etichetta di una spedizione generata da qui. */
	private static function link_ristampa( $id ) {
		return sprintf( ' <a href="%s" target="_blank" title="Ristampa l\'etichetta" style="text-decoration:none">🖨️</a>', esc_url( admin_url( 'admin-post.php?action=ssfa_etichette_file&formato=pdf&ids=' . (int) $id . '&_wpnonce=' . wp_create_nonce( 'ssfa_etichette' ) ) ) );
	}

	/** Unisce più PDF in uno solo con Ghostscript ('' se non è possibile). */
	private static function unisci_pdf( $files ) {
		if ( ! $files ) {
			return '';
		}
		if ( 1 === count( $files ) ) {
			return (string) file_get_contents( $files[0] ); // phpcs:ignore
		}
		if ( ! function_exists( 'exec' ) ) {
			return '';
		}
		$gs = array();
		exec( 'command -v gs 2>/dev/null', $gs ); // phpcs:ignore
		$gs = preg_match( '#^/[\w./-]+$#', (string) ( $gs[0] ?? '' ) ) ? $gs[0] : '';
		if ( '' === $gs ) {
			return '';
		}
		$out = tempnam( get_temp_dir(), 'sdaU' );
		exec( escapeshellarg( $gs ) . ' -q -dBATCH -dNOPAUSE -dSAFER -sDEVICE=pdfwrite -sOutputFile=' . escapeshellarg( $out ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $files ) ) . ' 2>&1', $log, $rc ); // phpcs:ignore
		$pdf = 0 === $rc && file_exists( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore
		wp_delete_file( $out );
		return 0 === strpos( $pdf, '%PDF' ) ? $pdf : '';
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
		// Tutte le LDV generate da qui si stampano una per una dal PDF salvato o riscaricato con l'id
		// della spedizione: dopo la generazione la riga dell'area di preparazione può non esistere più.
		$bas = array_values( array_filter( $ids, fn( $id ) => isset( $pr[ $id ] ) ) );
		if ( $bas ) {
			$ids = array_values( array_diff( $ids, $bas ) );
			if ( 1 === count( $bas ) && ! $ids ) {
				$file = self::pdf_basic( $bas[0], $pr );
				if ( '' === $file ) {
					wp_die( 'Etichetta non disponibile su spedireonline (LDV ' . esc_html( $pr[ $bas[0] ]['ldv'] ) . '): forse è stata annullata. Controlla nel portale.' );
				}
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: inline; filename="sda-' . esc_attr( $pr[ $bas[0] ]['ldv'] ) . '.pdf"' );
				readfile( $file ); // phpcs:ignore
				exit;
			}
			// Più etichette: un solo PDF da spedireonline con gli id delle spedizioni (anche quelle create con
			// l'API Basic). Id salvati, altrimenti presi dal tracking in un colpo solo.
			$manca = array();
			foreach ( $bas as $id ) {
				if ( empty( $pr[ $id ]['idsped'] ) ) {
					$manca[] = $pr[ $id ]['ldv'];
				}
			}
			if ( $manca ) {
				$m = SSFA_Spedireonline::id_spedizioni( $manca );
				foreach ( $bas as $id ) {
					if ( empty( $pr[ $id ]['idsped'] ) && ! empty( $m[ strtoupper( (string) $pr[ $id ]['ldv'] ) ] ) ) {
						$pr[ $id ]['idsped'] = $m[ strtoupper( (string) $pr[ $id ]['ldv'] ) ];
					}
				}
				update_option( self::PRONTE, $pr, false );
			}
			$sids = array_filter( array_map( fn( $id ) => (int) ( $pr[ $id ]['idsped'] ?? 0 ), $bas ) );
			if ( count( $sids ) === count( $bas ) ) {
				$f = self::api( 'POST', '/etichette', array( 'ids' => array_values( array_merge( $sids, $ids ) ) ), 120, true );
				if ( ! is_wp_error( $f ) && false !== stripos( (string) $f['tipo'], 'pdf' ) ) {
					header( 'Content-Type: application/pdf' );
					header( 'Content-Disposition: inline; filename="etichette-sda-' . current_time( 'Y-m-d-His' ) . '.pdf"' );
					echo $f['raw']; // phpcs:ignore
					exit;
				}
			}
			// spedireonline non dà il PDF unico: si uniscono qui i PDF delle singole etichette.
			$files = array();
			$tmp   = array();
			foreach ( $bas as $id ) {
				$f1 = self::pdf_basic( $id, $pr );
				if ( '' !== $f1 ) {
					$files[] = $f1;
				}
			}
			if ( $ids ) {
				$f2 = self::api( 'POST', '/etichette', array( 'ids' => $ids ), 90, true );
				if ( ! is_wp_error( $f2 ) && false !== stripos( (string) $f2['tipo'], 'pdf' ) ) {
					$t = tempnam( get_temp_dir(), 'sda' );
					file_put_contents( $t, $f2['raw'] ); // phpcs:ignore
					$files[] = $t;
					$tmp[]   = $t;
				}
			}
			$uno = count( $files ) === count( $bas ) + ( $ids ? 1 : 0 ) ? self::unisci_pdf( $files ) : '';
			foreach ( $tmp as $t ) {
				wp_delete_file( $t );
			}
			if ( '' !== $uno ) {
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: inline; filename="etichette-sda-' . current_time( 'Y-m-d-His' ) . '.pdf"' );
				echo $uno; // phpcs:ignore
				exit;
			}
			// Riserva (manca Ghostscript o un'etichetta): una pagina con un PDF per spedizione.
			$non = wp_create_nonce( 'ssfa_etichette' );
			$u   = fn( $l ) => admin_url( 'admin-post.php?action=ssfa_etichette_file&formato=pdf&ids=' . implode( ',', (array) $l ) . '&_wpnonce=' . $non );
			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>Etichette SDA</title><style>body{font:15px Arial,sans-serif;margin:24px}a.b{display:inline-block;margin:6px 0;padding:10px 16px;background:#0073aa;color:#fff;border-radius:6px;text-decoration:none}a.b:visited{background:#5a8fb0}</style></head><body><h2>🖨️ Etichette SDA</h2><p>Apri e stampa ogni etichetta (diventa più chiara dopo il clic).</p>';
			foreach ( $bas as $id ) {
				printf( '<div><a class="b" href="%s" target="_blank">%s · %s · %s</a></div>', esc_url( $u( $id ) ), esc_html( $pr[ $id ]['ldv'] ), esc_html( $pr[ $id ]['rif'] ), esc_html( $pr[ $id ]['nome'] ) );
			}
			if ( $ids ) {
				printf( '<div><a class="b" href="%s" target="_blank">Altre %d etichette (PDF unico)</a></div>', esc_url( $u( $ids ) ), count( $ids ) );
			}
			echo '</body></html>';
			exit;
		}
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

	/* ---------- Tariffe dei corrieri (scheda ⚙️ Corrieri) ---------- */

	const CORRIERI = 'ssfa_corrieri';

	/** Quando si applica un supplemento. */
	public static function quando() {
		return array(
			'sempre' => 'sempre',
			'ztl'    => 'ZTL',
			'dis'    => 'località disagiata',
			'isola'  => 'isola minore',
			'arrivi' => 'CAP addizionale arrivi',
			'cod'    => 'contrassegno',
			'mano'   => 'a mano (solo promemoria)',
		);
	}

	/** Tariffe salvate nel database (mai nel codice): corriere => fasce, oltre_kg, supplementi. */
	public static function corrieri() {
		$c = (array) get_option( self::CORRIERI, array() );
		if ( ! isset( $c['gls'] ) ) {
			// Prima versione: tariffa GLS semplice salvata altrove.
			$t        = (array) get_option( 'ssfa_gls_tariffa', array() );
			$c['gls'] = array(
				'fasce'    => ! empty( $t['f3'] ) ? array( array( 3, (float) $t['f3'] ), array( 5, (float) ( $t['f5'] ?: $t['f3'] ) ) ) : array(),
				'oltre_kg' => (float) ( $t['kg'] ?? 0 ),
				'supp'     => array_values(
					array_filter(
						array(
							! empty( $t['carb'] ) ? array( 'nome' => 'Carburante', 'valore' => (float) $t['carb'], 'tipo' => 'perc', 'quando' => 'sempre' ) : null,
							! empty( $t['ztl'] ) ? array( 'nome' => 'ZTL', 'valore' => (float) $t['ztl'], 'tipo' => 'eur', 'quando' => 'ztl' ) : null,
						)
					)
				),
			);
		}
		$c += array( 'sda' => array( 'fasce' => array(), 'oltre_kg' => 0, 'supp' => array() ) );
		return $c;
	}

	/** Supplemento fisso della fascia (es. SCS di SDA) per un collo di quel peso. */
	public static function extra_fascia( $corriere, $peso ) {
		$peso = round( (float) $peso, 1 ); // come il corriere: 2,04 kg vale "fino a 2 kg"
		$f    = (array) ( self::corrieri()[ $corriere ]['fasce'] ?? array() );
		usort( $f, fn( $a, $b ) => $a[0] <=> $b[0] );
		foreach ( $f as $x ) {
			if ( (float) $peso <= (float) $x[0] + 0.0001 ) {
				return (float) ( $x[2] ?? 0 );
			}
		}
		$u = end( $f );
		return $u ? (float) ( $u[2] ?? 0 ) + (float) ( self::corrieri()[ $corriere ]['oltre_extra'] ?? 0 ) * ceil( (float) $peso - (float) $u[0] ) : 0;
	}

	/** Nolo di un collo secondo le fasce di peso; null se il corriere non ha tariffa. */
	public static function nolo( $corriere, $peso ) {
		$peso = round( (float) $peso, 1 ); // come il corriere: 2,04 kg vale "fino a 2 kg"
		$t    = self::corrieri()[ $corriere ] ?? array();
		$f = (array) ( $t['fasce'] ?? array() );
		if ( ! $f ) {
			return null;
		}
		usort( $f, fn( $a, $b ) => $a[0] <=> $b[0] );
		foreach ( $f as $x ) {
			if ( (float) $peso <= (float) $x[0] + 0.0001 ) {
				return (float) $x[1];
			}
		}
		$ultima = end( $f );
		return round( (float) $ultima[1] + (float) ( $t['oltre_kg'] ?? 0 ) * ceil( (float) $peso - (float) $ultima[0] ), 2 );
	}

	/**
	 * Costo stimato: noli dei colli + supplementi che si applicano. $casi: ztl, dis, isola, cod (true/false).
	 * I supplementi in % si calcolano sui noli; "a mano" non entra nella stima.
	 */
	const SDA_DIS    = 'ssfa_sda_disagiati'; // CAP delle località disagiate SDA (elenco Poste + aggiunte a mano)
	const GLS_ARRIVI = 'ssfa_gls_arrivi';    // CAP con l'addizionale arrivi GLS (visti nei bordero + aggiunte a mano)

	/** Località disagiate comprese nel contratto del corriere (nessun supplemento)? Opzione in Corrieri. */
	public static function dis_compresa( $corriere ) {
		return ! empty( self::corrieri()[ $corriere ]['dis_compresa'] );
	}

	/** Il CAP ha l'addizionale arrivi GLS? (elenco nella scheda Corrieri) */
	public static function gls_arrivi( $cap ) {
		static $l = null;
		if ( null === $l ) {
			$l = array_flip( (array) get_option( self::GLS_ARRIVI, array() ) );
		}
		return isset( $l[ trim( (string) $cap ) ] );
	}

	/** Il CAP è una località disagiata per SDA? (elenco nella scheda Corrieri) */
	public static function sda_dis( $cap ) {
		static $l = null;
		if ( null === $l ) {
			$l = array_flip( (array) get_option( self::SDA_DIS, array() ) );
		}
		return isset( $l[ trim( (string) $cap ) ] );
	}

	/** CAP di Sardegna (07-09), Calabria (87-89) e Sicilia (90-98): zone del supplemento SCS di SDA. */
	public static function is_scs( $cap ) {
		return (bool) preg_match( '/^(0[789]|8[789]|9[0-8])\d{3}$/', trim( (string) $cap ) );
	}

	public static function costo( $corriere, $peso_collo, $colli = 1, $casi = array() ) {
		$n = self::nolo( $corriere, $peso_collo );
		if ( null === $n ) {
			return null;
		}
		$noli = $n * max( 1, (int) $colli );
		$tot  = $noli;
		foreach ( (array) ( self::corrieri()[ $corriere ]['supp'] ?? array() ) as $s ) {
			$q = $s['quando'] ?? 'mano';
			if ( 'mano' === $q || ( 'sempre' !== $q && empty( $casi[ $q ] ) ) || ( 'dis' === $q && self::dis_compresa( $corriere ) ) ) {
				continue;
			}
			$tot += 'perc' === ( $s['tipo'] ?? 'eur' ) ? $noli * (float) $s['valore'] / 100 : (float) $s['valore'];
		}
		// SDA: l'extra per fascia è il supplemento SCS (Sicilia, Calabria, Sardegna): solo lì (casi['scs']).
		// Senza l'informazione (es. esempi della scheda Corrieri) si conta, per prudenza.
		if ( 'sda' !== $corriere || ! isset( $casi['scs'] ) || $casi['scs'] ) {
			$tot += self::extra_fascia( $corriere, $peso_collo ) * max( 1, (int) $colli );
		}
		return round( $tot, 2 );
	}

	public static function salva_corrieri() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_corrieri' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$num = fn( $v ) => round( max( 0, (float) str_replace( ',', '.', (string) $v ) ), 2 );
		$c   = self::corrieri();
		foreach ( array( 'gls', 'sda' ) as $k ) {
			$in = (array) wp_unslash( $_POST['c'][ $k ] ?? array() ); // phpcs:ignore
			if ( ! $in ) {
				continue;
			}
			$f = array();
			foreach ( (array) ( $in['fino'] ?? array() ) as $i => $kg ) {
				if ( '' !== trim( (string) $kg ) && '' !== trim( (string) ( $in['prezzo'][ $i ] ?? '' ) ) ) {
					$f[] = array( $num( $kg ), $num( $in['prezzo'][ $i ] ), $num( $in['extra'][ $i ] ?? 0 ) );
				}
			}
			usort( $f, fn( $a, $b ) => $a[0] <=> $b[0] );
			$s = array();
			foreach ( (array) ( $in['snome'] ?? array() ) as $i => $nome ) {
				$nome = sanitize_text_field( (string) $nome );
				if ( '' !== $nome && '' !== trim( (string) ( $in['svalore'][ $i ] ?? '' ) ) ) {
					$q   = sanitize_key( (string) ( $in['squando'][ $i ] ?? 'mano' ) );
					$s[] = array(
						'nome'   => $nome,
						'valore' => $num( $in['svalore'][ $i ] ),
						'tipo'   => 'perc' === ( $in['stipo'][ $i ] ?? '' ) ? 'perc' : 'eur',
						'quando' => isset( self::quando()[ $q ] ) ? $q : 'mano',
					);
				}
			}
			$c[ $k ] = array( 'fasce' => $f, 'oltre_kg' => $num( $in['oltre_kg'] ?? 0 ), 'oltre_extra' => $num( $in['oltre_extra'] ?? 0 ), 'supp' => $s, 'dis_compresa' => ! empty( $in['dis_compresa'] ) );
		}
		update_option( self::CORRIERI, $c, false );
		if ( isset( $_POST['gls_arrivi'] ) ) {
			preg_match_all( '/\b\d{5}\b/', sanitize_textarea_field( wp_unslash( $_POST['gls_arrivi'] ) ), $m ); // phpcs:ignore
			$l = array_values( array_unique( $m[0] ) );
			sort( $l );
			update_option( self::GLS_ARRIVI, $l, false );
		}
		if ( isset( $_POST['sda_dis'] ) ) {
			preg_match_all( '/\b\d{5}\b/', sanitize_textarea_field( wp_unslash( $_POST['sda_dis'] ) ), $m ); // phpcs:ignore
			$l = array_values( array_unique( $m[0] ) );
			sort( $l );
			update_option( self::SDA_DIS, $l, false );
		}
		if ( isset( $_POST['gls_sede'], $_POST['so_email'], $_POST['ss_email'] ) && class_exists( 'SSFA_Admin' ) ) {
			$old = (array) get_option( 'ssfa_settings', array() );
			update_option( 'ssfa_settings', array_merge( $old, SSFA_Admin::corrieri_da_post( ssfa_settings() ) ), false );
		}
		if ( class_exists( 'SSFA_Gls' ) && isset( $_POST['gls_bloccati'] ) ) {
			update_option( SSFA_Gls::BLOCCATI, sanitize_textarea_field( wp_unslash( $_POST['gls_bloccati'] ) ), false );
		}
		if ( class_exists( 'SSFA_Gls' ) ) {
			$au  = (array) wp_unslash( $_POST['auto'] ?? array() ); // phpcs:ignore
			$ora = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) ( $au['ora'] ?? '' ) ) ? $au['ora'] : '19:00';
			update_option( SSFA_Gls::AUTO, array( 'gls_sera' => empty( $au['gls_sera'] ) ? 0 : 1, 'sda_sera' => empty( $au['sda_sera'] ) ? 0 : 1, 'ora' => $ora, 'anche_non_stampate' => empty( $au['anche_non_stampate'] ) ? 0 : 1 ), false );
			SSFA_Gls::pianifica_sera();
		}
		$sub = in_array( $_POST['c_sub'] ?? '', array( 'gls', 'sda', 'pesi', 'altri' ), true ) ? $_POST['c_sub'] : 'gls'; // phpcs:ignore
		wp_safe_redirect( self::url( array( 'vista' => 'corrieri', 'c' => $sub, 'salvato' => 1 ) ) );
		exit;
	}

	/** Scheda ⚙️ Corrieri: fasce di peso e supplementi di GLS e SDA. */
	private static function sezione_corrieri() {
		$c   = self::corrieri();
		$q   = self::quando();
		$s   = ssfa_settings();
		$sub = in_array( $_GET['c'] ?? '', array( 'gls', 'sda', 'pesi', 'altri', 'stampa' ), true ) ? $_GET['c'] : 'gls'; // phpcs:ignore
		echo self::CSS_PROD; // phpcs:ignore
		// I pulsanti "Salva e prova" degli accessi sono in admin.js (come in Amazon Sync).
		wp_enqueue_script( 'ssfa-admin', SSFA_URL . 'assets/admin.js', array( 'jquery' ), SSFA_VERSION, true );
		wp_localize_script( 'ssfa-admin', 'SSFA', array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ssfa_ajax' ) ) );
		echo '<style>.ssfa-det{background:#fff;border:1px solid #dcdcde;border-radius:8px;margin:0 0 12px}.ssfa-det>summary{cursor:pointer;padding:10px 14px;font-weight:600;font-size:14px;list-style:none;display:flex;gap:8px;align-items:center}.ssfa-det>summary::-webkit-details-marker{display:none}.ssfa-det>summary:before{content:"▸";color:#787c82}.ssfa-det[open]>summary:before{content:"▾"}.ssfa-det>summary small{font-weight:400;color:#646970;margin-left:auto}.ssfa-det>.in{padding:0 14px 14px}.ssfa-det .form-table th{width:170px}.ssfa-cp{display:none}.ssfa-cp.on{display:block}</style>';
		echo '<div style="padding:4px 16px 0">';
		if ( ! empty( $_GET['salvato'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success inline"><p>Impostazioni dei corrieri salvate.</p></div>';
		}
		echo '<div class="ssfa-barra" style="margin:0 0 12px">';
		foreach ( array( 'gls' => '🟡 GLS', 'sda' => '🔵 SDA · spedireonline', 'pesi' => '📦 Pesi e volumi', 'altri' => '➕ Altri corrieri', 'stampa' => '🖨️ Stampa' ) as $k => $n ) {
			printf( '<a href="#" class="ssfa-chip ssfa-csub%s" data-c="%s">%s</a>', $sub === $k ? ' on' : '', esc_attr( $k ), esc_html( $n ) );
		}
		echo '</div>';
		$det = function ( $id, $titolo, $nota, $html ) {
			printf( '<details class="ssfa-det" data-k="%s"><summary>%s<small>%s</small></summary><div class="in">%s</div></details>', esc_attr( $id ), esc_html( $titolo ), esc_html( $nota ), $html ); // phpcs:ignore
		};
		$riga = fn( $t, $h ) => '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html( $t ) . '</th><td>' . $h . '</td></tr></table>';
		$tariffe = function ( $k, $info ) use ( $c, $q ) {
			$t     = $c[ $k ];
			$fasce = array_pad( (array) $t['fasce'], max( 6, count( (array) $t['fasce'] ) + 2 ), array( '', '', '' ) );
			$supp  = array_pad( (array) $t['supp'], max( 6, count( (array) $t['supp'] ) + 2 ), array( 'nome' => '', 'valore' => '', 'tipo' => 'eur', 'quando' => 'sempre' ) );
			$v     = fn( $x, $dec = 2 ) => '' === $x ? '' : number_format( (float) $x, $dec, ',', '' );
			printf( '<div class="ssfa-box" style="border-top:4px solid %s;margin:0"><span style="display:none">%s</span><table class="widefat striped" style="margin-bottom:10px"><thead><tr><th>Fino a (kg per collo)</th><th>Prezzo nolo (€)</th><th>Suppl. fascia (€) <small>' . ( 'sda' === $k ? 'SCS: solo Sicilia, Calabria, Sardegna' : 'es. SCS' ) . '</small></th></tr></thead><tbody>', esc_attr( $info[1] ), esc_html( $info[0] ) );
			foreach ( $fasce as $f ) {
				printf( '<tr><td><input name="c[%1$s][fino][]" value="%2$s" style="width:90px" placeholder="es. 3"></td><td><input name="c[%1$s][prezzo][]" value="%3$s" style="width:90px" placeholder="es. 4,00"></td><td><input name="c[%1$s][extra][]" value="%4$s" style="width:80px"></td></tr>', esc_attr( $k ), esc_attr( $v( $f[0], 1 ) ), esc_attr( $v( $f[1] ) ), esc_attr( '' === ( $f[2] ?? '' ) || ! (float) ( $f[2] ?? 0 ) ? '' : $v( $f[2] ) ) );
			}
			printf( '</tbody></table><p>Oltre l\'ultima fascia: <input name="c[%1$s][oltre_kg]" value="%2$s" style="width:80px"> € per ogni kg in più, supplemento <input name="c[%1$s][oltre_extra]" value="%3$s" style="width:70px"> € per kg</p>', esc_attr( $k ), esc_attr( $v( (float) $t['oltre_kg'] ) ), esc_attr( $v( (float) ( $t['oltre_extra'] ?? 0 ) ) ) );
			printf( '<p style="margin-top:10px"><label><input type="checkbox" name="c[%1$s][dis_compresa]" value="1"%2$s> <strong>Località disagiate comprese nel contratto</strong> (nessun supplemento): se attiva, il supplemento «località disagiata» non entra nei costi e la riga non si colora.</label></p>', esc_attr( $k ), checked( self::dis_compresa( $k ), true, false ) );
			if ( 'gls' === $k ) {
				$al = (array) get_option( self::GLS_ARRIVI, array() );
				printf( '<p style="margin-top:10px"><label><strong>CAP con addizionale arrivi GLS</strong> (%d) — quelli visti nei bordero più quelli indicati dalla sede; separati da spazio o virgola. Si applica il supplemento «Addizionale arrivi» qui sotto.<textarea name="gls_arrivi" rows="2" style="display:block;width:100%%;margin-top:4px;font-family:monospace;font-size:12px">%s</textarea></label></p>', count( $al ), esc_textarea( implode( ' ', $al ) ) );
			}
			if ( 'sda' === $k ) {
				$dl = (array) get_option( self::SDA_DIS, array() );
				printf( '<p style="margin-top:10px"><label><strong>CAP disagiati SDA</strong> (%d) — elenco Poste «Località disagiate» più quelli visti in fattura; separati da spazio o virgola.<textarea name="sda_dis" rows="3" style="display:block;width:100%%;margin-top:4px;font-family:monospace;font-size:12px">%s</textarea></label><small>Aggiornalo quando Poste pubblica un nuovo elenco (business.poste.it, «Elenco CAP Località Disagiate»).</small></p>', count( $dl ), esc_textarea( implode( ' ', $dl ) ) );
			}
			echo '<table class="widefat striped"><thead><tr><th>Supplemento</th><th>Importo</th><th>€ / %</th><th>Si applica</th></tr></thead><tbody>';
			foreach ( $supp as $s ) {
				$opt = '';
				foreach ( $q as $qk => $qn ) {
					$opt .= '<option value="' . esc_attr( $qk ) . '"' . selected( $s['quando'], $qk, false ) . '>' . esc_html( $qn ) . '</option>';
				}
				printf(
					'<tr><td><input name="c[%1$s][snome][]" value="%2$s" style="width:100%%" placeholder="es. ZTL, carburante, isole…"></td><td><input name="c[%1$s][svalore][]" value="%3$s" style="width:70px"></td><td><select name="c[%1$s][stipo][]"><option value="eur"%4$s>€</option><option value="perc"%5$s>%%</option></select></td><td><select name="c[%1$s][squando][]">%6$s</select></td></tr>',
					esc_attr( $k ),
					esc_attr( $s['nome'] ),
					esc_attr( '' === $s['valore'] ? '' : $v( $s['valore'] ) ),
					selected( $s['tipo'], 'eur', false ),
					selected( $s['tipo'], 'perc', false ),
					$opt // phpcs:ignore
				);
			}
			$es = self::costo( $k, 2, 1 );
			printf( '</tbody></table><p class="ssfa-sotto" style="margin:8px 0 0">Esempio: 1 collo da 2 kg = %s</p></div>', null === $es ? 'tariffa non impostata' : esc_html( number_format_i18n( $es, 2 ) . ' €' . ( ( $z = self::costo( $k, 2, 1, array( 'ztl' => true ) ) ) !== $es ? ' (con ZTL ' . number_format_i18n( $z, 2 ) . ' €)' : '' ) ) );
		};
		$buf = function ( $f ) {
			ob_start();
			$f();
			return ob_get_clean();
		};
		$es  = fn( $k ) => self::costo( $k, 2, 1 );
		$au  = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::auto() : array();
		$ult = get_option( 'ssfa_auto_ultimo' );
		$pro = wp_next_scheduled( 'ssfa_cron_gls_sera' );
		$sca = get_option( 'ssfa_scarica_ultimo' );
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="ssfa_corrieri"><input type="hidden" name="c_sub" value="%s" id="ssfa-c-sub">%s', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $sub ), wp_nonce_field( 'ssfa_corrieri', '_wpnonce', true, false ) ); // phpcs:ignore

		// ---- GLS ----
		echo '<div class="ssfa-cp" data-c="gls">';
		$det( 'gls-acc', '🔑 Accesso GLS Italia', ! empty( $s['gls_ws_cliente'] ) ? '✅ etichette collegate (' . $s['gls_sede'] . ' ' . $s['gls_ws_cliente'] . ')' : 'etichette non collegate', $riga( 'GLS Italia', SSFA_Admin::campi_corriere( 'gls' ) ) );
		$det( 'gls-ss', '🔗 GLS Sell&Send', '' !== (string) $s['ss_email'] ? '✅ accesso salvato' : 'non collegato', $riga( 'GLS Sell&Send', SSFA_Admin::campi_corriere( 'sellsend' ) ) );
		$nb = count( SSFA_Gls::bloccati() );
		$bi = (array) get_option( SSFA_Gls::BLOCCATI . '_info', array() );
		$det( 'gls-blocco', '⛔ Comuni bloccati da GLS', $nb ? $nb . ' comuni → SDA' : 'nessun blocco', '<p class="ssfa-sotto">Comuni dove GLS oggi <strong>non accetta spedizioni</strong> (avviso «comunicazioni» di Sell&amp;Send: blocco della sede di Sestu). Valgono solo per CAP sardi (09…): questi ordini in Crea sono marcati <strong>⛔ → SDA</strong> e non si possono creare con GLS. L\'elenco si <strong>aggiorna da solo</strong> due volte al giorno (e con 🔄 Scarica nuovi ordini) leggendo l\'avviso GLS: quando GLS toglie il blocco si svuota.' . ( $bi ? ' Ultimo controllo: ' . esc_html( mysql2date( 'd/m H:i', $bi['data'] ) . ' – ' . $bi['esito'] ) . '.' : '' ) . '</p><textarea name="gls_bloccati" rows="6" style="width:100%;font-size:12px">' . esc_textarea( SSFA_Gls::bloccati_testo() ) . '</textarea>' );
		$det( 'gls-tar', '💶 Tariffe GLS', null === $es( 'gls' ) ? 'da impostare' : '1 collo 2 kg ≈ ' . number_format_i18n( $es( 'gls' ), 2 ) . ' €', '<p class="ssfa-sotto">Servono per il <strong>costo stimato</strong> nel passo Crea e per il <strong>controllo del bordero</strong>. Fasce per collo (fino a … kg); oltre l\'ultima si aggiunge il prezzo per kg. Supplementi in % sui noli (es. carburante); quelli “a mano” sono solo promemoria.</p>' . $buf( fn() => $tariffe( 'gls', array( '🟡 GLS', '#061ab1' ) ) ) );
		if ( $au ) {
			$det( 'gls-auto', '⏱️ Automatismi GLS', ! empty( $au['gls_sera'] ) ? '✅ invio serale alle ' . $au['ora'] : 'invio serale spento', sprintf( '<p><label><input type="checkbox" name="auto[gls_sera]" value="1"%s> <strong>Invio automatico GLS ogni sera</strong> alle <input type="time" name="auto[ora]" value="%s" style="width:100px"></label> — se ti dimentichi di premere 📤 Trasmetti, il sito chiude da solo la giornata GLS, conferma gli ordini su Amazon e completa quelli del sito. Ti arriva un\'email con l\'esito.</p><p style="margin-left:24px"><label><input type="checkbox" name="auto[anche_non_stampate]" value="1"%s> trasmetti anche le etichette create ma <em>non ancora stampate</em> (di solito no: senza etichetta sul pacco il corriere non lo ritira)</label></p><p class="ssfa-sotto" style="margin:4px 0 0">%s%s</p>', checked( ! empty( $au['gls_sera'] ), true, false ), esc_attr( $au['ora'] ), checked( ! empty( $au['anche_non_stampate'] ), true, false ), $pro ? 'Prossimo invio: ' . esc_html( wp_date( 'd/m H:i', $pro ) ) . '. ' : 'Invio automatico spento. ', is_array( $ult ) ? 'Ultimo: ' . esc_html( wp_date( 'd/m H:i', strtotime( $ult['data'] ) ) . ' – ' . strtok( $ult['msg'], "\n" ) ) : '' ) );
		}
		echo '</div>';

		// ---- SDA ----
		echo '<div class="ssfa-cp" data-c="sda">';
		$det( 'sda-acc', '🔑 Accesso spedireonline (SDA)', ! empty( $s['so_token'] ) ? '✅ token API salvato' . ( ! empty( $s['so_api_user'] ) ? ' · utente API salvato' : '' ) : 'token API mancante', $riga( 'spedireonline.net', SSFA_Admin::campi_corriere( 'sda' ) ) );
		$det( 'sda-tar', '💶 Tariffe SDA', null === $es( 'sda' ) ? 'da impostare' : '1 collo 2 kg ≈ ' . number_format_i18n( $es( 'sda' ), 2 ) . ' €', $buf( fn() => $tariffe( 'sda', array( '🔵 SDA', '#0b5fa5' ) ) ) );
		if ( $au ) {
			$det( 'sda-auto', '⏱️ Automatismi SDA', ! empty( $au['sda_sera'] ) ? '✅ ritiro serale' : 'ritiro serale spento', sprintf( '<p><label><input type="checkbox" name="auto[sda_sera]" value="1"%s> <strong>Ritiro SDA automatico ogni sera</strong></label> alla stessa ora dell\'invio GLS (%s) — prenota il ritiro SDA (prima data utile) delle LDV stampate e non ancora affidate. Gli ordini Amazon con LDV SDA li conferma spedireonline.</p><p class="ssfa-sotto" style="margin:8px 0 0">Ogni 5 minuti il sito scarica da solo i nuovi ordini dei negozi in spedireonline (passo Crea).%s Funziona anche a computer spento: lo fa il server.</p>', checked( ! empty( $au['sda_sera'] ), true, false ), esc_html( $au['ora'] ), is_array( $sca ) ? ' Ultimo scarico: ' . esc_html( wp_date( 'd/m H:i', strtotime( $sca['data'] ) ) ) . '.' : '' ) );
		}
		echo '</div>';

		// ---- Altri ----
		echo '<div class="ssfa-cp" data-c="altri"><div class="ssfa-box" style="margin:0 0 12px"><h3 style="margin:0 0 6px">➕ Altri corrieri (BRT, TNT, Poste…)</h3><p>Non ancora collegati. Quando hai un contratto, chiedi al corriere i dati del <strong>web service etichette</strong> (codice cliente, utente/password o chiave API, codice contratto): li aggiungo qui come sotto-scheda, con accesso, tariffe e automatismi come per GLS e SDA.</p></div></div>';

		echo '<p class="ssfa-csalva"><button class="button button-primary">💾 Salva</button></p></form>';
		echo '<div class="ssfa-cp" data-c="stampa">';
		if ( class_exists( 'SSFA_Stampa' ) ) {
			SSFA_Stampa::sezione();
		}
		echo '</div>';
		echo '<div class="ssfa-cp" data-c="pesi">';
		if ( class_exists( 'SSFA_Pesi' ) ) {
			SSFA_Pesi::sezione();
		}
		echo '</div>';
		// Sedi GLS (moduli propri, fuori dal modulo dei corrieri).
		echo '<div class="ssfa-cp" data-c="gls">';
		if ( class_exists( 'SSFA_Spedizioni' ) ) {
			SSFA_Spedizioni::sezione_sedi();
		}
		echo '</div></div>';
		echo '<script>jQuery(function($){function vai(c){$(".ssfa-cp").removeClass("on").filter("[data-c="+c+"]").addClass("on");$(".ssfa-csub").removeClass("on").filter("[data-c="+c+"]").addClass("on");$("#ssfa-c-sub").val(c);$(".ssfa-csalva").toggle(c!=="pesi"&&c!=="stampa");try{localStorage.setItem("ssfaCorrSub",c)}catch(e){}var u=new URL(location.href);u.searchParams.set("c",c);history.replaceState(null,"",u);}$(document).on("click",".ssfa-csub",function(e){e.preventDefault();vai($(this).data("c"));});var c=new URLSearchParams(location.search).get("c");try{c=c||localStorage.getItem("ssfaCorrSub")}catch(e){}vai(c||"gls");$("details.ssfa-det").each(function(){var k="ssfaDet_"+$(this).data("k");try{if(localStorage.getItem(k)==="1")this.open=true;}catch(e){}$(this).on("toggle",function(){try{localStorage.setItem(k,this.open?"1":"0")}catch(e){}});});});</script>';
	}

	/* ---------- Pagina: schede GLS · SDA · Tracking · Affidate (stile Sell&Send) ---------- */

	const CESTINO = 'ssfa_et_cestino';

	/** Spedizioni tolte da "Crea" (nascoste qui, recuperabili): id => data. */
	public static function cestino() {
		return (array) get_option( self::CESTINO, array() );
	}

	private static function url( $args = array() ) {
		return admin_url( 'admin.php?page=' . self::SLUG . ( $args ? '&' . http_build_query( $args ) : '' ) );
	}

	private static function css() {
		return '<style>
.ssfa-tabs{display:flex;gap:4px;border-bottom:1px solid #c3c4c7;margin:12px 0 0}.ssfa-tabs a{padding:9px 16px;background:#e5e5e5;border:1px solid #c3c4c7;border-bottom:0;border-radius:6px 6px 0 0;text-decoration:none;color:#50575e;font-weight:600}
.ssfa-tabs a.on{background:#fff;color:#1d2327;position:relative;top:1px}.ssfa-tabs .n{background:#061ab1;color:#fff;border-radius:10px;padding:0 7px;font-size:11px;margin-left:6px}.ssfa-tabs .n.r{background:#d63638}.ssfa-tabs .n.f{background:#dba617;color:#1d2327}
.ssfa-pan{background:#fff;border:1px solid #c3c4c7;border-top:0;padding:0 0 14px;overflow-x:auto}
.ssfa-testa{display:flex;align-items:center;gap:16px;padding:12px 16px;border-bottom:4px solid #061ab1;flex-wrap:wrap}.ssfa-testa.sda{border-bottom-color:#0b5fa5}
.ssfa-logo{width:58px;height:58px;border-radius:6px;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:17px;color:#fff;background:#061ab1}.ssfa-logo b{color:#ffd100}.ssfa-logo.sda{background:#0b5fa5}
.ssfa-passi{display:flex;margin-left:auto}.ssfa-passi a{display:flex;flex-direction:column;align-items:center;width:112px;position:relative;text-decoration:none}
.ssfa-passi .c{width:44px;height:44px;border-radius:50%;background:#dfe6f7;color:#8a97c4;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:16px;z-index:1}
.ssfa-passi a.on .c{background:#061ab1;color:#fff}.ssfa-passi span{margin-top:3px;font-weight:600;color:#8a97c4;font-size:12px}.ssfa-passi a.on span{color:#061ab1}
.ssfa-passi a:not(:last-child):after{content:"";position:absolute;top:22px;left:78px;width:68px;height:2px;background:#dfe6f7}
.ssfa-grande{padding:14px 20px!important;font-size:15px!important;font-weight:700!important;min-width:180px;height:auto!important;border-radius:4px!important}
.ssfa-grande.gls{background:#ffd100!important;border-color:#e0b800!important;color:#061ab1!important}.ssfa-grande.sda{background:#0b5fa5!important;border-color:#0b5fa5!important;color:#fff!important}
.ssfa-grande:disabled{opacity:.45}
.ssfa-pan .ssfa-barra{border-left:0;border-right:0;margin:0 0 10px}.ssfa-pan table.ssfa-tab{margin:0 12px;width:calc(100% - 24px)}.ssfa-pan .ssfa-sotto,.ssfa-pan h3{margin-left:14px;margin-right:14px}
.ssfa-dot{display:inline-block;width:12px;height:12px;border-radius:50%;margin:0 5px 0 0;vertical-align:-1px;cursor:help}.ssfa-dot.dis{background:#d63638}.ssfa-dot.dis-sda{background:#0b5fa5}.ssfa-dot.ztl{background:#f59e0b}
.ssfa-chip{padding:4px 10px;border-radius:14px;border:1px solid #c3c4c7;background:#f6f7f7;text-decoration:none;color:#1d2327;font-size:12px}.ssfa-chip.on{background:#061ab1;border-color:#061ab1;color:#fff}
</style>';
	}

	public static function pagina() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::$in_pagina = true;
		$gls_on = class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo();
		$vista  = sanitize_key( $_GET['vista'] ?? '' ); // phpcs:ignore
		if ( ! in_array( $vista, array( 'gls', 'sda', 'tracking', 'affidate', 'corrieri' ), true ) ) {
			$vista = $gls_on ? 'gls' : 'sda';
		}
		$passo = max( 1, min( 3, (int) ( $_GET['passo'] ?? 1 ) ) ); // phpcs:ignore
		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">🏷️ Etichette e spedizioni</h1>';
		echo SSFA_Ordini_Amz::stile() . self::css(); // phpcs:ignore

		// Nelle schede GLS e SDA si leggono subito le spedizioni, così i numeri delle schede sono quelli veri.
		$att = null;
		if ( in_array( $vista, array( 'gls', 'sda' ), true ) && self::attivo() ) {
			$att = self::in_attesa();
			if ( ! is_wp_error( $att ) ) {
				self::salva_da_creare( $att );
			}
		}
		// Conteggi per le schede.
		$d2     = wp_parse_args( (array) get_option( self::DAFARE2, array() ), array( 'gls' => 0, 'sda' => 0 ) );
		$pronte = self::pronte();
		$el     = $gls_on ? SSFA_Gls::elenco() : array();
		$n_gls  = count( array_filter( $el, fn( $x ) => 'aperta' === $x['stato'] ) );
		$n_sda  = count( array_filter( $pronte, fn( $p ) => '' === $p['ritiro'] ) );
		$g      = class_exists( 'SSFA_Spedizioni' ) ? SSFA_Spedizioni::gruppi() : array();
		$n_prob = count( $g['problemi'] ?? array() );
		$n_aff  = count( array_filter( $pronte, fn( $p ) => '' !== $p['ritiro'] ) ) + count( $el ) - $n_gls;
		echo '<nav class="ssfa-tabs">';
		foreach ( array(
			'gls'      => array( '🟡 GLS', $n_gls, false, (int) $d2['gls'] ),
			'sda'      => array( '🔵 SDA', $n_sda, false, (int) $d2['sda'] ),
			'tracking' => array( '📍 Tracking', $n_prob, true ),
			'affidate' => array( '📦 Affidate', $n_aff, false ),
			'corrieri' => array( '⚙️ Corrieri', 0, false ),
		) as $k => $t ) {
			if ( 'gls' === $k && ! $gls_on ) {
				continue;
			}
			$fare = empty( $t[3] ) ? '' : '<span class="n f" title="Etichette ancora da fare">' . (int) $t[3] . '</span>';
			$tit  = isset( $t[3] ) ? ' title="' . ( 'gls' === $k ? 'Etichette create, da stampare o trasmettere' : 'LDV generate, da stampare o consegnare al corriere' ) . '"' : '';
			printf( '<a href="%s" class="%s">%s%s%s</a>', esc_url( self::url( array( 'vista' => $k ) ) ), $vista === $k ? 'on' : '', esc_html( $t[0] ), $fare, $t[1] ? '<span class="n' . ( $t[2] ? ' r' : '' ) . '"' . $tit . '>' . (int) $t[1] . '</span>' : '' ); // phpcs:ignore
		}
		echo '</nav><div class="ssfa-pan">';
		// Pagina ferma: ogni minuto un controllo leggero; se arrivano ordini nuovi (o cambiano le etichette) si ricarica,
		// ma solo se non stai facendo niente (nessuna spunta, nessun campo aperto, nessuna operazione in corso).
		printf(
			'<script>jQuery(function($){var f=%s,n=%s,mosso=Date.now();$(document).on("mousedown keydown input","*",function(){mosso=Date.now();});function libero(){return !$(".ssfa-pan input[type=checkbox]:checked").length&&!$("input:focus,textarea:focus,select:focus").length&&!$("#ssfa-ordp:visible,#ssfa-mod:visible,#ssfa-pz:visible,.ssfa-pan tbody input[type=text]:visible").length&&!$.active&&Date.now()-mosso>45000;}function guarda(){if(document.hidden&&Date.now()-mosso<45000){return;}$.post(ajaxurl,{action:"ssfa_et_firma",_ajax_nonce:n}).done(function(r){if(!r||!r.success||r.data===f){return;}if(libero()){location.reload();return;}if(!$("#ssfa-novita").length){$(".ssfa-tabs").before(\'<div id="ssfa-novita" class="notice notice-info inline" style="margin:10px 0 0"><p>🔔 Ci sono novità negli ordini da spedire. <a href="#" onclick="location.reload();return false">🔄 Aggiorna la pagina</a></p></div>\');}});}setInterval(guarda,60000);});</script>',
			wp_json_encode( self::firma() ),
			wp_json_encode( wp_create_nonce( 'ssfa_etichette' ) )
		);

		if ( 'tracking' === $vista ) {
			self::anteprima_js();
			SSFA_Spedizioni::tracking();
			echo '</div></div>';
			return;
		}
		if ( 'corrieri' === $vista ) {
			self::sezione_corrieri();
			echo '</div></div>';
			return;
		}
		if ( 'affidate' === $vista ) {
			self::anteprima_js();
			echo '<div style="padding:4px 14px">';
			self::affidate();
			if ( $gls_on ) {
				SSFA_Gls::bordero_sezione();
			}
			echo '</div></div></div>';
			return;
		}
		if ( ! self::attivo() ) {
			echo '<p style="padding:14px">Serve il <strong>token API</strong> di spedireonline: inseriscilo nelle impostazioni di Amazon Sync, alla voce spedireonline.net (SDA).</p></div></div>';
			return;
		}
		$att = null === $att ? self::in_attesa() : $att;
		$err = is_wp_error( $att ) ? $att->get_error_message() : '';
		$att = is_wp_error( $att ) ? array() : $att;
		$amz = self::stato_amazon( $att );
		// Banner: ordini Amazon con scadenza oggi o già passata e ancora senza etichetta trasmessa.
		$rit = self::ritardi( false );
		$rit = is_wp_error( $rit ) ? array() : array_filter( $rit, fn( $x ) => false === strpos( $x['dove'], 'trasmessa (' ) && false === strpos( $x['dove'], 'con ritiro' ) );
		// Solo un triangolo nella testata: al clic si apre l'elenco diviso per cosa manca da fare.
		$tri = '';
		$pan = '';
		if ( $rit ) {
			$sc = count( array_filter( $rit, fn( $x ) => $x['scad'] ) );
			$gr = array(
				'tras' => array( '📤 Etichetta GLS fatta: manca solo <strong>Trasmetti</strong>', self::url( array( 'vista' => 'gls', 'passo' => 3 ) ), 'Vai a Trasmetti' ),
				'crea' => array( '🟡 Etichetta ancora <strong>da creare</strong>', self::url( array( 'vista' => 'gls', 'passo' => 1 ) ), 'Vai a Crea' ),
				'sda'  => array( '🔵 SDA: da <strong>consegnare al corriere</strong>', self::url( array( 'vista' => 'sda', 'passo' => 3 ) ), 'Vai a SDA' ),
				'alt'  => array( 'Altro', '', '' ),
			);
			$per = array();
			foreach ( $rit as $x ) {
				$d = (string) $x['dove'];
				$k = false !== strpos( $d, 'NON trasmessa' ) ? 'tras' : ( false !== strpos( $d, 'ancora in Crea' ) ? 'crea' : ( 0 === strpos( $d, 'LDV SDA' ) && false !== strpos( $d, 'da consegnare' ) ? 'sda' : 'alt' ) );
				$per[ $k ][] = $x;
			}
			$pan = '<div id="ssfa-rit" style="display:none;margin:8px 16px;padding:12px 16px;background:#fff;border:1px solid #d63638;border-left-width:4px;border-radius:4px"><div style="font-size:14px;margin-bottom:6px"><strong>' . count( $rit ) . ' ordini Amazon da spedire entro oggi</strong>' . ( $sc ? ' · <span style="color:#d63638;font-weight:700">' . $sc . ' già in ritardo</span>' : '' ) . ' <span class="ssfa-sotto" style="margin:0">(Amazon conta i ritardi)</span></div>';
			foreach ( $gr as $k => $g ) {
				if ( empty( $per[ $k ] ) ) {
					continue;
				}
				$pan .= '<div style="margin-top:10px;display:flex;align-items:center;gap:10px"><span style="font-size:14px">' . $g[0] . ' (' . count( $per[ $k ] ) . ')</span>' . ( $g[1] ? '<a class="button button-small" href="' . esc_url( $g[1] ) . '">' . esc_html( $g[2] ) . ' →</a>' : '' ) . '</div><table class="widefat striped" style="margin-top:4px;max-width:900px"><tbody>';
				foreach ( $per[ $k ] as $x ) {
					$trk  = preg_match( '/\b([A-Z]{2}\d{6,}|\d{9,})\b/', (string) $x['dove'], $m ) ? $m[1] : '';
					$nota = 'alt' === $k ? (string) $x['dove'] : ( false !== strpos( (string) $x['dove'], '→ SDA' ) ? 'isola: va con SDA' : '' );
					$pan .= '<tr><td style="width:190px">' . esc_html( $x['rif'] ) . '</td><td>' . esc_html( $x['loc'] ) . '</td><td style="width:140px">' . esc_html( $trk ) . '</td><td style="width:150px">' . ( $x['scad'] ? '<span style="color:#d63638;font-weight:700">in ritardo</span>' : 'entro ' . esc_html( $x['entro'] ) ) . '</td>' . ( '' !== $nota ? '<td>' . esc_html( $nota ) . '</td>' : '' ) . '</tr>';
				}
				$pan .= '</tbody></table>';
			}
			$pan .= '</div>';
			$tri  = ' <button type="button" id="ssfa-rit-b" title="Ordini Amazon da spedire oggi: clicca per vedere quali e cosa manca" style="margin-left:8px;padding:2px 10px;border:1px solid #d63638;border-radius:12px;background:' . ( $sc ? '#d63638;color:#fff' : '#fcf0f1;color:#8a1f11' ) . ';font-size:13px;font-weight:700;cursor:pointer;vertical-align:middle" onclick="var p=document.getElementById(\'ssfa-rit\');p.style.display=p.style.display===\'none\'?\'block\':\'none\'">⚠️ ' . count( $rit ) . '</button>';
		}
		$ces = self::cestino();
		$lav = array_filter( $att, fn( $s ) => '' === self::gia_spedito( $s, $amz ) && ! isset( $ces[ (int) $s['id'] ] ) && ( 'sda' !== $vista || ( empty( $s['sito'] ) && empty( $s['annullata'] ) ) ) );
		$sda_ok = 'sda' === $vista;
		if ( ! $sda_ok ) {
			$lav_gls = array_filter( $lav, fn( $s ) => '' === SSFA_Gls::sconsigliata( (array) ( $s['destinatario'] ?? array() ) ) );
			$cont    = SSFA_Gls::conteggi();
			$n       = array( 1 => count( $lav_gls ), 2 => $cont['da'], 3 => $cont['st'] );
			$nomi    = array( 1 => 'Crea', 2 => 'Stampa', 3 => 'Trasmetti' );
		} else {
			$n    = array(
				1 => count( $lav ),
				2 => count( array_filter( $pronte, fn( $p ) => empty( $p['stampata'] ) && '' === $p['ritiro'] ) ),
				3 => count( array_filter( $pronte, fn( $p ) => ! empty( $p['stampata'] ) && '' === $p['ritiro'] ) ),
			);
			$nomi = array( 1 => 'Genera LDV', 2 => 'Stampa', 3 => 'Ritiro' );
		}
		// Testata: logo, i tre passi, pulsante grande del passo.
		printf( '<div class="ssfa-testa%s"><div class="ssfa-logo%s">%s</div><div><div style="font-size:17px;font-weight:700">%s%s</div><div class="ssfa-sotto" style="margin:0">%s</div></div><div class="ssfa-passi">', $sda_ok ? ' sda' : '', $sda_ok ? ' sda' : '', $sda_ok ? 'SDA' : 'GLS<b>.</b>', $sda_ok ? 'SDA · spedireonline' . ( self::basic() ? ' · API, servizio ' . self::servizio_nome() : '' ) : 'GLS Italia', $tri, $sda_ok ? 'isole minori e ordini che GLS non serve' : 'etichetta, foglio d\'ordine, chiusura giornata e conferma Amazon' );
		foreach ( $nomi as $i => $nm ) {
			printf( '<a href="%s" class="%s"><div class="c">%d</div><span>%s</span></a>', esc_url( self::url( array( 'vista' => $vista, 'passo' => $i ) ) ), $passo === $i ? 'on' : '', (int) $n[ $i ], esc_html( $nm ) );
		}
		echo '</div>';
		if ( $sda_ok ) {
			$big = array( 1 => '<span style="display:flex;gap:8px;flex-wrap:wrap"><button type="button" class="button ssfa-grande sda" id="ssfa-et-genera" disabled>🏷️ Genera LDV</button><button type="button" class="button ssfa-grande sda" id="ssfa-et-genera-stampa" disabled title="Genera le LDV, apre subito un PDF unico da stampare e le porta diritte al passo 3 – Ritiro">⚡ Genera e stampa</button></span>', 2 => '<button type="button" class="button ssfa-grande sda" id="ssfa-et-stampa" disabled>🖨️ Stampa etichette</button>', 3 => '<button type="button" class="button ssfa-grande sda" id="ssfa-et-affida" disabled>📦 Consegnate al corriere</button>' );
		} else {
			$big = array( 1 => '<span style="display:flex;gap:8px;flex-wrap:wrap"><button type="button" class="button ssfa-grande gls" id="ssfa-et-gls" disabled>🟡 Crea spedizioni</button><button type="button" class="button ssfa-grande gls" id="ssfa-et-gls-stampa" disabled title="Crea le etichette, apre subito il PDF da stampare e le porta diritte al passo 3 – Trasmetti">⚡ Crea e stampa</button></span>', 2 => '<span class="ssfa-barra" style="background:none;border:0;padding:0;margin:0" data-tab="#ssfa-gls-tab"><button type="button" class="button ssfa-grande gls ssfa-gls-b" data-op="pdf">🖨️ Stampa etichette</button></span>', 3 => '<span class="ssfa-barra" style="background:none;border:0;padding:0;margin:0" data-tab="#ssfa-gls-tab2"><button type="button" class="button ssfa-grande gls ssfa-gls-b" data-op="chiudi">📤 Trasmetti a GLS</button></span>' );
		}
		echo $big[ $passo ] . '</div>' . $pan; // phpcs:ignore
		// Cerca nelle righe del passo: ordine, nome, città, spedizione, prodotto.
		echo '<div style="display:flex;gap:8px;align-items:center;margin:8px 14px 0"><input type="search" id="ssfa-et-cerca" placeholder="🔍 Cerca ordine, nome e cognome, città, spedizione o prodotto…" style="width:420px;max-width:100%"><span id="ssfa-et-cerca-n" class="ssfa-sotto" style="margin:0"></span></div>';
		echo '<script>jQuery(function($){var $q=$("#ssfa-et-cerca"),$n=$("#ssfa-et-cerca-n");function righe(){return $(".ssfa-pan table.ssfa-tab tbody tr").filter(function(){return $(this).find("td").length>1;});}function filtra(){var p=$.trim($q.val()).toLowerCase().split(/\\s+/).filter(Boolean),tot=0,vis=0;righe().each(function(){var $r=$(this),t=($r.text()+" "+$r.find("[data-rif]").map(function(){return $(this).data("rif");}).get().join(" ")).toLowerCase(),ok=p.every(function(w){return t.indexOf(w)>=0;});tot++;if(ok){vis++;}$r.toggle(ok);if(!ok){$r.find("input[type=checkbox]:checked").prop("checked",false).trigger("change");}});$n.text(p.length?vis+" su "+tot+(vis<tot?" · le righe nascoste sono state deselezionate":""):"");}$q.on("input",filtra).on("keydown",function(e){if(e.key==="Enter"){e.preventDefault();}});try{var s=sessionStorage.getItem("ssfaEtCerca");if(s){$q.val(s);filtra();}}catch(e){}$q.on("input",function(){try{sessionStorage.setItem("ssfaEtCerca",$q.val());}catch(e){}});});</script>';
		if ( '' !== $err ) {
			echo '<div class="notice notice-error inline" style="margin:10px 14px"><p>' . esc_html( $err ) . '</p></div>';
		}

		if ( 1 === $passo ) {
			if ( ! $sda_ok ) {
				SSFA_Gls::sezione( $att, 1 );
			}
			self::tabella_attesa( $att, $amz, $sda_ok ? 'sda' : 'gls' );
			if ( ! $sda_ok ) {
				SSFA_Gls::manuale_form( $att, $amz );
			}
		} elseif ( $sda_ok ) {
			self::sda_passo( $pronte, $passo );
		} else {
			SSFA_Gls::sezione( $att, $passo );
		}
		if ( $sda_ok && 3 === $passo ) {
			echo '<div style="padding:0 14px">';
			SSFA_Resi::sezione( array_values( array_unique( array_filter( array_map( fn( $x ) => (string) ( $x['servizio'] ?? '' ), $att ) ) ) ) );
			echo '</div>';
		}
		echo '</div></div>';
		self::script();
		self::anteprima_js();
		if ( self::$da_rinfresca ) {
			echo '<script>jQuery(function($){$.post(ajaxurl,{action:"ssfa_et_rinfresca",_ajax_nonce:' . wp_json_encode( wp_create_nonce( 'ssfa_etichette' ) ) . '});});</script>';
		}
	}

	/** Passo 1 (GLS e SDA): spedizioni in attesa da spedireonline, con pallini GLS, costo stimato e cestino. */
	/** Prodotto in breve: solo SKU (e quantità); al passaggio del mouse il nome completo. */
	private static function cella_prodotto( $s, $amz ) {
		$tutto = (string) ( $s['prodotto'] ?? $s['contenuto'] ?? '' );
		$sku   = (string) ( $s['sku'] ?? ( $amz[ $s['riferimento'] ?? '' ]['sku'] ?? '' ) );
		if ( '' === trim( $sku, ' ,×0123456789' ) ) {
			$sku = mb_strimwidth( $tutto, 0, 28, '…' );
		}
		static $css = false;
		$st = '';
		if ( ! $css ) {
			$css = true;
			$st  = self::CSS_PROD;
		}
		return $st . '<span class="ssfa-prod">' . esc_html( $sku ) . '<span class="ssfa-prod-tip">' . esc_html( $tutto ) . '</span></span>';
	}

	const CSS_PROD = '<style>.ssfa-prod{position:relative;display:inline-block;cursor:help;font-family:monospace;font-size:12px;background:#f0f0f1;border-radius:4px;padding:2px 6px;white-space:nowrap}.ssfa-prod .ssfa-prod-tip{display:none;position:absolute;z-index:50;left:0;top:100%;margin-top:4px;width:360px;white-space:normal;font-family:inherit;font-size:12px;background:#fff;border:1px solid #c3c4c7;border-radius:6px;box-shadow:0 4px 14px rgba(0,0,0,.15);padding:8px 10px;color:#1d2327}.ssfa-prod:hover .ssfa-prod-tip{display:block}</style>';

	private static function tabella_attesa( $att, $amz, $modo ) {
		$gls_on  = class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo();
		$ces     = self::cestino();
		$vedi_c  = ! empty( $_GET['cestino'] ); // phpcs:ignore
		$fixgls  = $gls_on ? SSFA_Gls::da_sistemare() : array();
		$peso_d  = (float) ( get_user_meta( get_current_user_id(), 'ssfa_gls_peso', true ) ?: 2 );
		$entro   = self::amazon_da_spedire();
		$entro   = is_wp_error( $entro ) ? array() : $entro;
		$righe   = array();
		$n_gia   = 0;
		$n_isole = 0;
		foreach ( $att as $s ) {
			$id = (int) $s['id'];
			if ( '' !== self::gia_spedito( $s, $amz ) ) {
				++$n_gia;
				continue;
			}
			if ( $vedi_c !== isset( $ces[ $id ] ) || ( 'gls' !== $modo && ( ! empty( $s['sito'] ) || ! empty( $s['annullata'] ) ) ) ) {
				continue; // gli ordini del sito non sono su spedireonline: solo etichetta GLS
			}
			$righe[] = $s;
		}
		// Ordini dello stesso cliente (nome + località): da unire in una sola spedizione.
		$doppi = array();
		foreach ( $righe as $s ) {
			$d = (array) ( $s['destinatario'] ?? array() );
			$doppi[ self::chiave_cliente( $d['ragioneSociale'] ?? '', $d['localita'] ?? '' ) ][] = $s;
		}
		$aperte = array();
		if ( $gls_on && ! $vedi_c ) {
			foreach ( SSFA_Gls::elenco() as $t => $x ) {
				if ( 'aperta' === $x['stato'] ) {
					$aperte[ self::chiave_cliente( $x['nome'] ?? '', preg_replace( '/\s*\(.*$/', '', (string) ( $x['loc'] ?? '' ) ) ) ][] = array( 'trk' => $t ) + $x;
				}
			}
		}
		$url = self::url( array( 'vista' => $modo, 'passo' => 1 ) );
		// Nel conteggio del cestino solo le spedizioni ancora da fare (non quelle sparite o già spedite).
		$n_ces = 0;
		foreach ( $att as $s ) {
			if ( isset( $ces[ (int) $s['id'] ] ) && '' === self::gia_spedito( $s, $amz ) && ( 'gls' === $modo || ( empty( $s['sito'] ) && empty( $s['annullata'] ) ) ) ) {
				++$n_ces;
			}
		}
		echo '<div class="ssfa-barra">';
		printf( '<a class="ssfa-chip%s" href="%s">Da lavorare</a><a class="ssfa-chip%s" href="%s">🗑️ Cestino (%d)</a>', $vedi_c ? '' : ' on', esc_url( $url ), $vedi_c ? ' on' : '', esc_url( $url . '&cestino=1' ), $n_ces );
		if ( 'gls' === $modo ) {
			echo '<label style="font-size:12px">kg per collo se manca <input type="text" id="ssfa-et-peso" value="' . esc_attr( (string) $peso_d ) . '" style="width:44px"></label>';
		}
		echo '<button type="button" class="button" id="ssfa-et-scarica">🔄 Scarica nuovi ordini</button><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-att">🧾 Stampa conferme d’ordine</button><button type="button" class="button" id="ssfa-et-cestina" disabled>' . ( $vedi_c ? '♻️ Ripristina' : '🗑️ Nel cestino' ) . '</button><a class="button" href="https://web.spedireonline.cloud/globaltrs/WebFormShipments" target="_blank" rel="noopener">🌐 Portale</a><span class="ssfa-et-esito" style="margin-left:auto"></span></div>';
		$msg = get_transient( 'ssfa_scarica_msg_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'ssfa_scarica_msg_' . get_current_user_id() );
			echo '<p class="ssfa-sotto" style="background:#f0f6fc;padding:6px 10px;border-left:3px solid #2271b1">🔄 ' . esc_html( $msg ) . '</p>';
		}
		if ( $vedi_c ) {
			echo '<p class="ssfa-sotto">Spedizioni tolte da qui: nel portale spedireonline restano. Selezionale e premi <strong>♻️ Ripristina</strong> per riportarle tra quelle da lavorare.</p>';
		}
		echo '<style>#ssfa-et-att{--ssfa-loc:clamp(180px,20vw,560px)}#ssfa-et-att .ssfa-loc{max-width:var(--ssfa-loc);display:flex;flex-wrap:wrap;align-items:center;gap:2px 4px}#ssfa-et-att .ssfa-ind{flex:1 1 0;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}#ssfa-et-att .ssfa-th-res{resize:horizontal;overflow:hidden;width:var(--ssfa-loc);min-width:120px;max-width:70vw}</style><script>jQuery(function($){var t=document.getElementById("ssfa-et-att"),h=t&&t.querySelector(".ssfa-th-res");if(!h)return;try{var w=localStorage.getItem("ssfaLocW");if(w)t.style.setProperty("--ssfa-loc",w+"px");}catch(e){}if(window.ResizeObserver){var p=0;new ResizeObserver(function(){var w=Math.round(h.getBoundingClientRect().width);if(!p){p=w;return;}if(Math.abs(w-p)<2)return;p=w;t.style.setProperty("--ssfa-loc",w+"px");try{localStorage.setItem("ssfaLocW",w)}catch(e){}}).observe(h);}$(h).on("dblclick",function(){t.style.removeProperty("--ssfa-loc");try{localStorage.removeItem("ssfaLocW")}catch(e){}});});</script>';
		echo '<table class="widefat striped ssfa-tab" id="ssfa-et-att" data-cestino="' . ( $vedi_c ? '1' : '' ) . '"><thead><tr><td class="check-column"><input type="checkbox" class="ssfa-et-tutti"></td><th>Ordine</th><th>Cliente</th><th class="ssfa-th-loc"><div class="ssfa-th-res" title="Trascina il bordo destro per allargare o stringere">Località</div></th><th>Prodotto</th><th class="num">Colli / kg</th><th class="num" title="Costo stimato con tariffe, supplementi e peso tassabile di ciascun corriere">GLS / SDA</th><th class="num">Contrassegno</th><th title="Data dell\'ordine e scadenza di spedizione Amazon: dopo, l\'ordine conta come spedito in ritardo">Data<br><small>spedire entro</small></th><th>Stato</th></tr></thead><tbody>';
		foreach ( $righe as $s ) {
			$id    = (int) $s['id'];
			$d     = (array) ( $s['destinatario'] ?? array() );
			// Indirizzo corretto e provato su GLS (riquadro Da sistemare): è quello che va sull'etichetta.
			$corr  = 'gls' === $modo && $gls_on ? array_intersect_key( SSFA_Gls::corretto( $id ), array_flip( array( 'indirizzo', 'localita', 'cap', 'provincia' ) ) ) : array();
			$d     = array_merge( $d, $corr );
			$pok   = self::provincia_ok( $d['provincia'] ?? '' );
			$isola = $gls_on ? SSFA_Gls::sconsigliata( $d ) : '';
			$isola && ++$n_isole;
			$err   = 'ERRORE' === ( $s['stato'] ?? '' );
			$v     = $gls_on && 'gls' === $modo ? SSFA_Gls::verifica( $d ) : array();
			$dis_sda = self::sda_dis( $d['cap'] ?? '' );
			$dots    = ( ! empty( $v['dis'] ) ? '<span class="ssfa-dot dis" title="Località disagiata GLS' . ( self::dis_compresa( 'gls' ) ? ': compresa nel contratto, nessun supplemento' : ': supplemento GLS' ) . '"></span>' : '' ) . ( $dis_sda ? '<span class="ssfa-dot dis-sda" title="Località disagiata SDA (CAP nell\'elenco Poste)' . ( self::dis_compresa( 'sda' ) ? ': compresa nel contratto, nessun supplemento' : ': supplemento SDA' ) . '"></span>' : '' ) . ( ! empty( $v['ztl'] ) ? '<span class="ssfa-dot ztl" title="ZTL: supplemento GLS"></span>' : '' );
			$dis_qui = ( 'sda' === $modo ? $dis_sda : ! empty( $v['dis'] ) ) && ! self::dis_compresa( 'sda' === $modo ? 'sda' : 'gls' ); // colore della riga: solo se il supplemento si paga
			$colli = max( 1, (int) ( $s['colli'] ?? 1 ) );
			$ps    = class_exists( 'SSFA_Pesi' ) ? SSFA_Pesi::di( $s, $amz ) : null;
			$reale = (float) ( $s['peso'] ?? 0 ) ?: ( $ps ? $ps['reale'] : 0 );
			$peso  = $ps ? max( $reale, $ps[ 'gls' === $modo ? 'gls' : 'sda' ] ) : ( $reale ?: $peso_d * $colli ); // tassabile per il costo
			$kg    = $ps || $reale ? '<span title="' . esc_attr( 'Peso reale ' . number_format_i18n( $reale, 2 ) . ' kg' . ( $ps ? ' · volume ' . number_format_i18n( $ps[ 'gls' === $modo ? 'vgls' : 'vsda' ], 2 ) . ' kg · tassabile ' . number_format_i18n( $peso, 2 ) . ' kg' : '' ) ) . '">' . esc_html( $colli . ' / ' . number_format_i18n( $peso, 1 ) ) . ( $ps && $peso > $reale ? ' <small style="color:#996800">vol</small>' : '' ) . '</span>' : '<span style="color:#8c8f94" title="Peso non noto: si usa quello scritto in alto (kg per collo se manca)">' . esc_html( $colli . ' / ≈' . number_format_i18n( $peso, 1 ) ) . '</span>';
			// Confronto GLS / SDA: ognuno col suo peso tassabile (volume ÷3333 GLS, ÷5000 SDA).
			$casi  = array( 'ztl' => ! empty( $v['ztl'] ), 'dis' => ! empty( $v['dis'] ), 'isola' => '' !== $isola, 'cod' => ! empty( $s['contrassegno'] ), 'scs' => self::is_scs( $d['cap'] ?? '' ), 'arrivi' => self::gls_arrivi( $d['cap'] ?? '' ) );
			$prezzi = array();
			foreach ( array( 'gls', 'sda' ) as $cr ) {
				if ( ( 'gls' === $cr && ( ! $gls_on || '' !== $isola ) ) || ( 'sda' === $cr && ( ! empty( $s['sito'] ) || ! empty( $s['annullata'] ) ) ) ) {
					continue; // isole minori: solo SDA · ordini del sito: solo GLS
				}
				$pc = $ps ? max( $reale, $ps[ $cr ] ) : ( $reale ?: $peso_d * $colli );
				$pr = self::costo( $cr, $pc / $colli, $colli, 'sda' === $cr ? array( 'dis' => $dis_sda ) + $casi : $casi );
				if ( null !== $pr ) {
					$prezzi[ $cr ] = $pr;
				}
			}
			$cella = self::cella_confronto( $prezzi, $modo );
			$no    = 'gls' === $modo && '' !== $isola;
			$solo  = ! empty( $s['solo_amz'] );
			printf(
				'<tr%s data-nogls="%s" data-altro="%s"><th class="check-column"><input type="checkbox" value="%d"%s></th><td style="white-space:nowrap"><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td style="white-space:nowrap"><small>%s</small><br>%s</td><td>%s</td></tr>',
				$solo ? ' style="background:#fcf9e8"' : ( $err || ! $pok || isset( $fixgls[ $id ] ) ? ' style="background:#fcf0f1"' : ( '' !== $isola ? ' style="background:#eef6fc"' : ( $dis_qui ? ' style="background:#fff1e0" title="Località disagiata: supplemento del corriere"' : '' ) ) ),
				'' !== $isola ? '1' : '',
				// Adatta all'altro corriere: "seleziona tutti" la salta (si può sempre spuntare a mano).
				// GLS: salta quelle dove SDA costa meno. SDA: prende solo isole minori e quelle dove SDA costa meno di GLS.
				( 'sda' === $modo
					? ! empty( $s['sito'] ) || ! empty( $s['annullata'] ) || ( $gls_on && '' === $isola && ! ( isset( $prezzi['sda'], $prezzi['gls'] ) && $prezzi['sda'] < $prezzi['gls'] - 0.009 ) )
					: count( $prezzi ) > 1 && isset( $prezzi[ $modo ] ) && $prezzi[ $modo ] > min( $prezzi ) + 0.009 ) ? '1' : '',
				$id,
				$no || $solo ? ' disabled' : '',
				self::link_ordine( (string) ( $s['riferimento'] ?? $id ), (int) ( $s['sito'] ?? 0 ) ) . ( empty( $s['sito'] ) ? '' : ' <a class="ssfa-pill verde" href="' . esc_url( admin_url( 'post.php?post=' . (int) $s['sito'] . '&action=edit' ) ) . '" title="Ordine del sito In lavorazione: etichetta GLS diretta, alla trasmissione diventa Completato con il tracking">sito</a>' ) . ( empty( $s['annullata'] ) ? '' : ' <span class="ssfa-pill giallo" title="Etichetta GLS annullata: rimessa qui con l\'indirizzo dell\'etichetta (solo GLS)">annullata</span>' ),
				$solo ? '<span class="ssfa-pill giallo" title="Amazon non dà nome e via: arrivano da Sell&Send (o spedireonline)">⏳ nome e via in arrivo</span>' : '<span style="white-space:nowrap">' . $dots . ( '' !== $isola ? '<span title="' . esc_attr( ucfirst( $isola ) ) . '" style="margin-right:3px">' . ( false !== strpos( $isola, 'blocc' ) ? '⛔' : '🏝️' ) . '</span>' : '' ) . esc_html( (string) ( $d['ragioneSociale'] ?? '' ) ) . '</span>' . self::cella_doppi( $s, $doppi, $aperte, 'gls' === $modo && $gls_on && '' === $isola ), // phpcs:ignore
				'<div class="ssfa-loc">' . ( 'gls' === $modo && $gls_on && ! $solo ? ( isset( $fixgls[ $id ] ) ? '<span class="ssfa-pill rosso">⚠️ da sistemare</span> ' : ( $corr ? '<span class="ssfa-pill verde" title="Indirizzo corretto e provato su GLS: l\'etichetta userà questo">✅ corretto</span> ' : '' ) . '<a href="#" class="ssfa-et-modifica" data-id="' . $id . '" title="Modifica i dati della spedizione (indirizzo, telefono, colli, peso…) e crea l\'etichetta GLS" onclick="return false" style="text-decoration:none;margin-right:4px">✏️</a>' ) : '' ) . '<span class="ssfa-ind" title="' . esc_attr( $ind = trim( ( $d['indirizzo'] ?? '' ) . ', ' . ( $d['cap'] ?? '' ) . ' ' . ( $d['localita'] ?? '' ) . ( ! empty( $d['provincia'] ) ? ' (' . $d['provincia'] . ')' : '' ), ', ' ) ) . '">' . esc_html( $ind ) . '</span>' . ( $pok ? '' : ' <span class="ssfa-pill rosso">provincia?</span>' ) . ( ! empty( $d['provincia_orig'] ) ? ' <span class="ssfa-pill verde" title="Il cliente aveva scritto «' . esc_attr( $d['provincia_orig'] ) . '»: corretta in automatico' . ( 'gls' === $modo ? '' : '. Per SDA conta il dato su spedireonline: se la LDV va in errore correggila lì' ) . '">✔ provincia corretta (era ' . esc_html( $d['provincia_orig'] ) . ')</span>' : '' ) . ( '' !== $isola ? ' <span class="ssfa-pill ' . ( false !== strpos( $isola, 'blocc' ) ? 'rosso' : 'blu' ) . '">' . ( false !== strpos( $isola, 'blocc' ) ? '⛔ ' : '🏝️ ' ) . esc_html( $isola ) . ' → SDA</span>' : '' ) . '</div>', // phpcs:ignore
				self::cella_prodotto( $s, $amz ),
				$kg, // phpcs:ignore
				'' === $cella ? '<a href="' . esc_url( self::url( array( 'vista' => 'corrieri' ) ) ) . '" title="Imposta le tariffe">—</a>' : $cella, // phpcs:ignore
				empty( $s['contrassegno'] ) ? '—' : esc_html( number_format_i18n( (float) $s['contrassegno'], 2 ) . ' €' ),
				esc_html( ( $ora = ! empty( $entro[ (string) ( $s['riferimento'] ?? '' ) ]['data'] ) ? $entro[ (string) $s['riferimento'] ]['data'] : (string) ( $s['inserita'] ?? '' ) ) ? gmdate( 'd/m H:i', strtotime( $ora ) ) : '' ), // ordini Amazon: ora vera dell'ordine
				self::cella_entro( $entro[ (string) ( $s['riferimento'] ?? '' ) ]['entro'] ?? '' ), // phpcs:ignore
				$solo ? '<span class="ssfa-pill giallo">solo Amazon</span><br><small>' . esc_html( 'premi 🔄 Scarica nuovi ordini tra qualche minuto' ) . '</small>' : ( $err ? '<span class="ssfa-pill rosso">errore</span><br><small>' . esc_html( (string) $s['errore'] ) . '</small>' : ( $vedi_c ? '<span class="ssfa-pill">nel cestino</span>' : '<span class="ssfa-pill blu">' . ( 'gls' === $modo ? 'da creare' : 'da generare' ) . '</span>' ) ) // phpcs:ignore
			);
		}
		if ( ! $righe ) {
			echo '<tr><td colspan="10">' . ( $vedi_c ? 'Il cestino è vuoto.' : 'Nessuna spedizione da lavorare.' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$note = array();
		if ( $n_gia ) {
			$note[] = (int) $n_gia . ' già lavorate (etichetta creata o già spedite su Amazon) sono nascoste';
		}
		if ( 'gls' === $modo && $n_isole ) {
			$note[] = (int) $n_isole . ' nelle isole minori o in comuni bloccati da GLS: non selezionabili qui, falle dalla scheda 🔵 SDA';
		}
		if ( 'gls' === $modo ) {
			$note[] = 'pallino rosso = località disagiata, arancione = ZTL (supplemento GLS)';
		}
		$note[] = 'GLS / SDA = costo stimato di ciascun corriere (tariffe, supplementi e peso tassabile della scheda ⚙️ Corrieri): 👉 il più conveniente';
		echo $note ? '<p class="ssfa-sotto">' . esc_html( ucfirst( implode( ' · ', $note ) ) ) . '.</p>' : ''; // phpcs:ignore
	}

	/** Cella "Spedire entro" (scadenza Amazon, ora UTC): rossa se scaduta o in scadenza oggi, arancione domani. */
	public static function cella_entro( $iso ) {
		if ( '' === (string) $iso ) {
			return '<span style="color:#8c8f94">—</span>';
		}
		$ts   = strtotime( $iso );
		$g    = wp_date( 'Y-m-d', $ts );
		$oggi = current_time( 'Y-m-d' );
		if ( $ts < time() ) {
			return '<span class="ssfa-pill rosso" title="Scaduta il ' . esc_attr( wp_date( 'd/m H:i', $ts ) ) . ': per Amazon è già in ritardo">⛔ in ritardo (' . esc_html( wp_date( 'd/m', $ts ) ) . ')</span>';
		}
		if ( $g === $oggi ) {
			return '<span class="ssfa-pill rosso" title="Entro le ' . esc_attr( wp_date( 'H:i', $ts ) ) . ' di oggi">🔴 OGGI</span>';
		}
		if ( $g === wp_date( 'Y-m-d', strtotime( $oggi . ' +1 day' ) ) ) {
			return '<span class="ssfa-pill giallo">domani</span>';
		}
		return esc_html( wp_date( 'd/m', $ts ) );
	}

	/**
	 * Ordini Amazon da spedire con scadenza entro oggi (o già scaduta): array di array( rif, entro, loc, sku, dove ).
	 * "dove" = a che punto è nel plugin (in Crea, etichetta creata non trasmessa, LDV SDA senza ritiro…).
	 */
	public static function ritardi( $fresco = true ) {
		$amz = self::amazon_da_spedire( $fresco );
		if ( is_wp_error( $amz ) ) {
			return $amz;
		}
		$fine = ( new DateTime( 'tomorrow', wp_timezone() ) )->getTimestamp();
		$gls  = array();
		if ( class_exists( 'SSFA_Gls' ) ) {
			foreach ( SSFA_Gls::elenco() as $t => $x ) {
				$gls[ (string) $x['rif'] ] = $t . ( 'aperta' === $x['stato'] ? ' creata ma NON trasmessa' : ' trasmessa (Amazon non ancora aggiornato)' );
				foreach ( (array) ( $x['extra'] ?? array() ) as $e ) {
					$gls[ (string) $e['rif'] ] = $t . ' (unita)';
				}
			}
		}
		$sda = array();
		foreach ( (array) get_option( self::PRONTE, array() ) as $x ) {
			$sda[ (string) ( $x['rif'] ?? '' ) ] = 'LDV SDA ' . ( $x['ldv'] ?? '' ) . ( '' === (string) ( $x['ritiro'] ?? '' ) ? ' da consegnare al corriere' : ' consegnata al corriere' );
		}
		$out = array();
		foreach ( $amz as $r => $o ) {
			$ts = strtotime( (string) $o['entro'] );
			if ( ! $ts || $ts >= $fine ) {
				continue;
			}
			$isola = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::sconsigliata( array( 'cap' => $o['cap'], 'localita' => $o['loc'] ) ) : '';
			$out[] = array(
				'rif'   => (string) $r,
				'entro' => wp_date( 'd/m H:i', $ts ),
				'scad'  => $ts < time(),
				'loc'   => trim( $o['loc'] . ' (' . $o['prov'] . ')' ),
				'sku'   => $o['sku'],
				'dove'  => isset( $gls[ $r ] ) ? 'GLS ' . $gls[ $r ] : ( isset( $sda[ $r ] ) ? $sda[ $r ] : 'nessuna etichetta: è ancora in Crea' . ( '' !== $isola ? ' (' . $isola . ' → SDA)' : '' ) ),
			);
		}
		return $out;
	}

	/** Ogni sera alle 19:15: email se ci sono ordini Amazon non spediti entro la scadenza (Amazon penalizza i ritardi). */
	public static function giro_ritardi() {
		$r = self::ritardi();
		if ( is_wp_error( $r ) || ! $r ) {
			update_option( 'ssfa_ritardi_ultimo', array( 'data' => current_time( 'mysql' ), 'n' => is_wp_error( $r ) ? -1 : 0 ), false );
			return;
		}
		$righe = array();
		foreach ( $r as $x ) {
			$righe[] = '• ' . $x['rif'] . ' – ' . $x['loc'] . ' – ' . $x['sku'] . "\n   scadenza " . $x['entro'] . ( $x['scad'] ? ' (GIÀ SCADUTA)' : '' ) . ' · ' . $x['dove'];
		}
		$msg = count( $r ) . " ordini Amazon NON risultano spediti e la scadenza di spedizione è oggi o è già passata.\nAmazon conta ogni ordine spedito tardi (tasso di spedizioni in ritardo): spediscili e trasmetti/conferma subito.\n\n" . implode( "\n\n", $righe ) . "\n\n" . admin_url( 'admin.php?page=ssfa-etichette&vista=gls' );
		update_option( 'ssfa_ritardi_ultimo', array( 'data' => current_time( 'mysql' ), 'n' => count( $r ) ), false );
		$to = (string) ( ssfa_settings()['alert_email'] ?? '' );
		if ( '' !== trim( $to ) ) {
			wp_mail( array_map( 'trim', explode( ',', ssfa_email_lista( $to ) ) ), '⚠️ [' . get_bloginfo( 'name' ) . '] ' . count( $r ) . ' ordini Amazon non spediti entro la scadenza', $msg );
		}
	}

	/** Chiave per riconoscere lo stesso cliente: parole del nome in ordine alfabetico + località. */
	public static function chiave_cliente( $nome, $loc ) {
		$p = preg_split( '/[^a-z0-9]+/', strtolower( remove_accents( (string) $nome ) ), -1, PREG_SPLIT_NO_EMPTY );
		sort( $p );
		return implode( ' ', $p ) . '|' . preg_replace( '/[^a-z0-9]/', '', strtolower( remove_accents( (string) $loc ) ) );
	}

	/** Avviso "stesso cliente" sotto il nome, con il pulsante per farne una spedizione sola (GLS). */
	private static function cella_doppi( $s, $doppi, $aperte, $unisci ) {
		$d    = (array) ( $s['destinatario'] ?? array() );
		$k    = self::chiave_cliente( $d['ragioneSociale'] ?? '', $d['localita'] ?? '' );
		$altri = array_values( array_filter( $doppi[ $k ] ?? array(), fn( $x ) => (int) $x['id'] !== (int) $s['id'] ) );
		$etich = $aperte[ $k ] ?? array();
		if ( ! $altri && ! $etich ) {
			return '';
		}
		$h = '<div style="margin-top:3px;white-space:normal"><span class="ssfa-pill arancio" title="Stesso nome e stessa località: puoi spedire tutto in un solo pacco">👥 stesso cliente';
		foreach ( $altri as $x ) {
			$h .= ' · ' . esc_html( (string) ( $x['riferimento'] ?? $x['id'] ) );
		}
		foreach ( $etich as $x ) {
			$h .= ' · etichetta ' . esc_html( $x['trk'] ) . ' (' . esc_html( (string) $x['rif'] ) . ')';
		}
		$h .= '</span>';
		// Il pulsante solo sulla prima riga del gruppo, per non unire due volte.
		$primo = $doppi[ $k ][0] ?? $s;
		if ( $unisci && (int) $primo['id'] === (int) $s['id'] ) {
			$ids = array_map( fn( $x ) => (int) $x['id'], $doppi[ $k ] );
			$trk = array_map( fn( $x ) => (string) $x['trk'], $etich );
			$so  = array_map( fn( $x ) => (int) $x['so'], $etich );
			$n   = count( $ids ) + count( $trk );
			$h  .= sprintf(
				' <button type="button" class="button button-small ssfa-unisci" data-ids="%s" data-trk="%s" data-so="%s" title="%s">🔗 Unisci in 1 spedizione GLS (%d ordini)</button>',
				esc_attr( implode( ',', $ids ) ),
				esc_attr( implode( ',', $trk ) ),
				esc_attr( implode( ',', $so ) ),
				esc_attr( ( $trk ? 'Annulla l\'etichetta già fatta (' . implode( ', ', $trk ) . ') e ' : '' ) . 'crea una sola etichetta GLS con il peso di tutti gli ordini; alla trasmissione tutti gli ordini Amazon vengono confermati con lo stesso tracking' ),
				$n
			);
		}
		return $h . '</div>';
	}

	/** Cella "GLS / SDA": i due prezzi stimati, il più conveniente in verde con 👉. */
	private static function cella_confronto( $prezzi, $modo ) {
		if ( ! $prezzi ) {
			return '';
		}
		$min = min( $prezzi );
		$h   = array();
		foreach ( $prezzi as $cr => $pr ) {
			$best = count( $prezzi ) > 1 && $pr <= $min + 0.001;
			$h[]  = sprintf( '<span style="white-space:nowrap;%s">%s%s %s €</span>', $best ? 'color:#00692a;font-weight:700' : 'color:#8c8f94', $best ? '👉 ' : '', strtoupper( $cr ), esc_html( number_format_i18n( $pr, 2 ) ) );
		}
		$dif = count( $prezzi ) > 1 ? max( $prezzi ) - $min : 0;
		$pill = '';
		if ( count( $prezzi ) > 1 && isset( $prezzi[ $modo ] ) && $prezzi[ $modo ] > $min + 0.009 ) {
			$meglio = array_search( $min, $prezzi, true );
			$pill   = '<br><span class="ssfa-pill ' . ( 'sda' === $meglio ? 'blu' : 'giallo' ) . '" title="Con ' . strtoupper( $meglio ) . ' risparmi ' . esc_attr( number_format_i18n( $dif, 2 ) ) . ' €">conviene ' . strtoupper( $meglio ) . ' −' . esc_html( number_format_i18n( $dif, 2 ) ) . ' €</span>';
		}
		return implode( '<br>', $h ) . $pill;
	}

	/** Numero d'ordine cliccabile: apre l'anteprima dell'ordine. $wc = id ordine del sito, se noto. */
	public static function link_ordine( $rif, $wc = 0 ) {
		return sprintf( '<a href="#" class="ssfa-ord-prev" data-rif="%s" data-wc="%d" title="Anteprima ordine">%s</a>', esc_attr( $rif ), (int) $wc, esc_html( $rif ) );
	}

	/** Ordine WooCommerce da numero Amazon, numero ordine del sito o id. */
	private static function trova_ordine( $rif, $wc = 0 ) {
		if ( $wc && ( $o = wc_get_order( $wc ) ) instanceof WC_Order ) { // phpcs:ignore
			return $o;
		}
		if ( preg_match( '/^\d{3}-\d{7}-\d{7}$/', $rif ) ) {
			$os = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => '_ssfa_amazon_id', 'meta_value' => $rif ) ); // phpcs:ignore
			return $os[0] ?? null;
		}
		$os = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => '_order_number', 'meta_value' => $rif ) ); // phpcs:ignore
		if ( $os ) {
			return $os[0];
		}
		$o = ctype_digit( $rif ) ? wc_get_order( (int) $rif ) : null;
		return $o instanceof WC_Order ? $o : null;
	}

	/** Anteprima ordine (HTML) per la finestra delle Etichette. */
	public static function ajax_ordine() {
		check_ajax_referer( 'ssfa_et_ordine' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$rif = sanitize_text_field( wp_unslash( $_POST['rif'] ?? '' ) );
		$o   = self::trova_ordine( $rif, absint( $_POST['wc'] ?? 0 ) );
		$amz = preg_match( '/^\d{3}-\d{7}-\d{7}$/', $rif );
		$sc  = $amz ? '<a class="button" href="https://sellercentral.amazon.it/orders-v3/order/' . rawurlencode( $rif ) . '" target="_blank">Apri su Seller Central</a> <a class="button" href="https://sellercentral.amazon.it/messaging/inbox-v3?fi=search&amp;ss=' . rawurlencode( $rif ) . '" target="_blank" rel="noopener" title="Messaggi con l\'acquirente di questo ordine">✉️ Messaggi</a>' : '';
		if ( ! $o ) {
			wp_send_json_success( '<h2>Ordine ' . esc_html( $rif ) . '</h2><p>Non è ancora tra gli ordini del sito' . ( $amz ? ' (si importa dopo il pagamento Amazon).' : '.' ) . '</p><p>' . $sc . '</p>' );
		}
		$eur  = fn( $v ) => number_format_i18n( (float) $v, 2 ) . ' €';
		$sp   = $o->get_address( 'shipping' );
		$fa   = $o->get_address( 'billing' );
		$ind  = array_filter( ! empty( $sp['address_1'] ) ? $sp : $fa );
		$nome = trim( ( $ind['first_name'] ?? '' ) . ' ' . ( $ind['last_name'] ?? '' ) );
		$riga = trim( ( $ind['address_1'] ?? '' ) . ' ' . ( $ind['address_2'] ?? '' ) );
		$loc  = trim( ( $ind['postcode'] ?? '' ) . ' ' . ( $ind['city'] ?? '' ) . ( ! empty( $ind['state'] ) ? ' (' . $ind['state'] . ')' : '' ) );
		$tel  = $o->get_shipping_phone() ?: $o->get_billing_phone();
		// Ordini Amazon importati senza indirizzo: si usano i dati salvati con l'etichetta (GLS/SDA).
		if ( '' === $riga || false !== stripos( $nome, 'cliente amazon' ) ) {
			foreach ( (array) get_option( self::TEL, array() ) as $x ) {
				if ( (string) ( $x['rif'] ?? '' ) === $rif ) {
					$nome = (string) ( $x['nome'] ?? $nome );
					$riga = (string) ( $x['ind'] ?? $riga );
					$loc  = trim( ( $x['cap'] ?? '' ) . ' ' . ( $x['loc'] ?? '' ) . ( ! empty( $x['prov'] ) ? ' (' . $x['prov'] . ')' : '' ) ) ?: $loc;
					$tel  = (string) ( $x['tel'] ?? '' ) ?: $tel;
				}
			}
		}
		$h    = '<h2 style="margin:0 0 4px">Ordine ' . esc_html( $amz ? $rif : $o->get_order_number() ) . ' <span class="ssfa-pill ' . ( $amz ? 'arancio">Amazon' : 'verde">sito' ) . '</span>' . ( 'Amazon' !== wc_get_order_status_name( $o->get_status() ) ? ' <span class="ssfa-pill">' . esc_html( wc_get_order_status_name( $o->get_status() ) ) . '</span>' : '' ) . '</h2>';
		$h   .= '<p class="ssfa-sotto" style="margin:0 0 10px">' . esc_html( $o->get_date_created() ? $o->get_date_created()->date_i18n( 'd/m/Y H:i' ) : '' ) . ( $o->get_payment_method_title() ? ' · ' . esc_html( $o->get_payment_method_title() ) : '' ) . '</p>';
		$h   .= '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:10px"><div><strong>Spedire a</strong><br>' . esc_html( $nome ) . ( ! empty( $ind['company'] ) ? '<br>' . esc_html( $ind['company'] ) : '' ) . '<br>' . esc_html( $riga ) . '<br>' . esc_html( $loc ) . '</div><div><strong>Contatti</strong><br>' . ( $tel ? '📞 <a href="tel:' . esc_attr( $tel ) . '">' . esc_html( $tel ) . '</a><br>' : '' ) . ( $o->get_billing_email() && ! $amz ? '✉️ ' . esc_html( $o->get_billing_email() ) : '' ) . '</div></div>';
		$h   .= '<table class="widefat striped" style="margin-bottom:8px"><thead><tr><th class="num">Q.tà</th><th>Prodotto</th><th>SKU</th><th class="num">Totale</th></tr></thead><tbody>';
		foreach ( $o->get_items() as $it ) {
			$p    = $it->get_product();
			$sku  = (string) $it->get_meta( 'SKU Amazon' ) ?: ( $p ? $p->get_sku() : '' );
			$h   .= '<tr><td class="num">' . (int) $it->get_quantity() . '</td><td>' . esc_html( $it->get_name() ) . '</td><td><code>' . esc_html( $sku ) . '</code></td><td class="num">' . esc_html( $eur( $it->get_total() + $it->get_total_tax() ) ) . '</td></tr>';
		}
		$h .= '</tbody></table><p style="text-align:right;margin:0 0 8px">' . ( (float) $o->get_shipping_total() ? 'Spedizione ' . esc_html( $eur( (float) $o->get_shipping_total() + (float) $o->get_shipping_tax() ) ) . ' · ' : '' ) . '<strong>Totale ' . esc_html( $eur( $o->get_total() ) ) . '</strong></p>';
		if ( $o->get_customer_note() ) {
			$h .= '<p style="background:#fcf9e8;padding:6px 10px;border-left:3px solid #dba617">📝 ' . esc_html( $o->get_customer_note() ) . '</p>';
		}
		$h .= '<p style="display:flex;gap:8px;margin:10px 0 0"><a class="button button-primary" href="' . esc_url( $o->get_edit_order_url() ) . '" target="_blank">Apri ordine</a>' . $sc . ( class_exists( 'SSFA_Spedizioni' ) ? SSFA_Spedizioni::ristampa_ordine( $amz ? $rif : $o->get_order_number() ) : '' ) . '</p>';
		wp_send_json_success( $h );
	}

	/** Finestra dell'anteprima ordine (una volta per pagina). */
	private static function anteprima_js() {
		static $fatto = false;
		if ( $fatto ) {
			return;
		}
		$fatto = true;
		printf(
			'<style>#ssfa-ordp{display:none;position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.45)}#ssfa-ordp .box{background:#fff;max-width:640px;margin:7vh auto;border-radius:8px;padding:18px 20px;max-height:84vh;overflow:auto;position:relative;box-shadow:0 10px 40px rgba(0,0,0,.3)}#ssfa-ordp .x{position:absolute;top:8px;right:10px;border:0;background:none;font-size:22px;cursor:pointer;color:#646970}a.ssfa-ord-prev{text-decoration:none;border-bottom:1px dashed currentColor}</style><div id="ssfa-ordp"><div class="box"><button type="button" class="x" title="Chiudi">×</button><div class="c"></div></div></div><script>jQuery(function($){var n=%s,$f=$("#ssfa-ordp");$(document).on("click","a.ssfa-ord-prev",function(e){e.preventDefault();e.stopPropagation();$f.find(".c").html("<p>Carico l\'ordine…</p>");$f.show();$.post(ajaxurl,{action:"ssfa_et_ordine",_ajax_nonce:n,rif:$(this).data("rif"),wc:$(this).data("wc")||0},function(r){$f.find(".c").html(r&&r.success?r.data:"<p>❌ "+$("<span>").text(r&&r.data?r.data:"errore").html()+"</p>");}).fail(function(){$f.find(".c").html("<p>❌ errore di rete</p>");});});$f.on("click",function(e){if(e.target===this||$(e.target).hasClass("x")){$f.hide();}});$(document).on("keydown",function(e){if(e.key==="Escape"){$f.hide();}});});</script>',
			wp_json_encode( wp_create_nonce( 'ssfa_et_ordine' ) )
		);
	}

	/** SDA passo 2 (stampa, con filtro Stampate) e passo 3 (ritiro). */
	private static function sda_passo( $pronte, $passo ) {
		$formato = 'zpl' === get_user_meta( get_current_user_id(), 'ssfa_formato_etichette', true ) ? 'zpl' : 'pdf';
		$filtro  = 'stampate' === ( $_GET['filtro'] ?? '' ); // phpcs:ignore
		$testa   = '<thead><tr><td class="check-column"><input type="checkbox" class="ssfa-et-tutti"></td><th>Riferimento</th><th>Destinatario</th><th>LDV</th><th class="num">Colli</th><th>Generata</th><th>Ritiro</th></tr></thead><tbody>';
		$riga    = function ( $id, $p, $sel ) {
			printf(
				'<tr><th class="check-column"><input type="checkbox" value="%d"%s></th><td><strong>%s</strong></td><td>%s <small>%s</small></td><td><a href="%s" target="_blank">%s</a>%s <small>%s</small></td><td class="num">%d</td><td>%s</td><td>%s</td></tr>',
				(int) $id,
				$sel ? ' checked' : '',
				self::link_ordine( $p['rif'] ), // phpcs:ignore
				esc_html( $p['nome'] ),
				esc_html( $p['loc'] ),
				esc_url( SSFA_Spedizioni::link( $p['ldv'], 'SDA' ) ),
				esc_html( $p['ldv'] ),
				self::link_ristampa( $id ), // phpcs:ignore
				esc_html( $p['corriere'] ),
				(int) $p['colli'],
				esc_html( gmdate( 'd/m', strtotime( $p['data'] ) ) ) . ( empty( $p['stampata'] ) ? '' : '<br><small>stampata ' . esc_html( gmdate( 'd/m H:i', strtotime( $p['stampata'] ) ) ) . '</small>' ), // phpcs:ignore
				'' === $p['ritiro'] ? '<span class="ssfa-pill giallo">da consegnare</span>' : '<span class="ssfa-pill verde">' . esc_html( preg_match( '/^\d{4}-/', $p['ritiro'] ) ? gmdate( 'd/m', strtotime( $p['ritiro'] ) ) : $p['ritiro'] ) . '</span>' // phpcs:ignore
			);
		};
		if ( 2 === $passo ) {
			$url   = self::url( array( 'vista' => 'sda', 'passo' => 2 ) );
			$lista = array_filter( $pronte, fn( $p ) => '' === $p['ritiro'] && ( $filtro ? ! empty( $p['stampata'] ) : empty( $p['stampata'] ) ) );
			printf(
				'<div class="ssfa-barra"><select onchange="location.href=this.value"><option value="%s"%s>🖨️ Da stampare</option><option value="%s"%s>✅ Stampate (per ristampare)</option></select><label>Formato <select id="ssfa-et-formato"><option value="pdf"%s>PDF unico</option><option value="zpl"%s>ZPL</option></select></label><button type="button" class="button ssfa-et-segna" data-op="%s" data-tab="#ssfa-et-pronte">%s</button><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-pronte">🧾 Stampa conferme d’ordine</button><button type="button" class="button ssfa-et-segna" data-op="annulla" data-tab="#ssfa-et-pronte" title="Annulla la LDV su spedireonline e rimette la spedizione in Genera LDV">❌ Annulla LDV</button><button type="button" class="button ssfa-et-segna" data-op="rimetti" data-tab="#ssfa-et-pronte" title="Solo per le LDV già annullate nel portale spedireonline">↩️ Rimetti in Genera LDV</button><span class="ssfa-et-esito2" style="margin-left:auto"></span></div>',
				esc_attr( $url ),
				selected( $filtro, false, false ),
				esc_attr( $url . '&filtro=stampate' ),
				selected( $filtro, true, false ),
				selected( $formato, 'pdf', false ),
				selected( $formato, 'zpl', false ),
				$filtro ? 'dastampare' : 'stampate',
				$filtro ? '↺ Rimetti da stampare' : '✔️ Segna come stampate'
			);
			echo '<table class="widefat striped ssfa-tab" id="ssfa-et-pronte">' . $testa; // phpcs:ignore
			foreach ( $lista as $id => $p ) {
				$riga( $id, $p, ! $filtro );
			}
			if ( ! $lista ) {
				echo '<tr><td colspan="7">' . ( $filtro ? 'Nessuna etichetta SDA stampata.' : 'Nessuna etichetta SDA da stampare.' ) . '</td></tr>';
			}
			echo '</tbody></table><p class="ssfa-sotto">Dopo la stampa le etichette passano al passo 3 (ritiro). Ogni etichetta si ristampa con 🖨️ accanto alla LDV, anche dopo il ritiro (in 📦 Affidate).</p>';
			return;
		}
		$lista = array_filter( $pronte, fn( $p ) => ! empty( $p['stampata'] ) && '' === $p['ritiro'] );
		printf(
			'<div class="ssfa-barra"><button type="button" class="button" id="ssfa-et-ristampa" disabled>🖨️ Ristampa</button><input type="hidden" id="ssfa-et-formato" value="pdf"><button type="button" class="button ssfa-conf" data-tab="#ssfa-et-stampate">🧾 Stampa conferme d’ordine</button><button type="button" class="button ssfa-et-segna" data-op="dastampare" data-tab="#ssfa-et-stampate">↺ Rimetti da stampare</button><button type="button" class="button ssfa-et-segna" data-op="annulla" data-tab="#ssfa-et-stampate" title="Annulla la LDV su spedireonline e rimette la spedizione in Genera LDV">❌ Annulla LDV</button><button type="button" class="button ssfa-et-segna" data-op="rimetti" data-tab="#ssfa-et-stampate" title="Solo per le LDV già annullate nel portale spedireonline">↩️ Rimetti in Genera LDV</button><span class="ssfa-et-esito2" style="margin-left:auto"></span></div>'
		);
		echo '<table class="widefat striped ssfa-tab" id="ssfa-et-stampate">' . $testa; // phpcs:ignore
		foreach ( $lista as $id => $p ) {
			$riga( $id, $p, true );
		}
		if ( ! $lista ) {
			echo '<tr><td colspan="7">Nessuna etichetta SDA da consegnare al corriere.</td></tr>';
		}
		echo '</tbody></table><p class="ssfa-sotto">Il corriere SDA passa ogni giorno (ritiro fisso, niente da prenotare). Quando gli consegni i pacchi premi 📦 Consegnate al corriere: passano in 📦 Affidate con la distinta da far firmare, gli ordini Amazon vengono confermati con la LDV e si seguono in 📍 Tracking.</p>';
	}

	private static function script() {
		if ( class_exists( 'SSFA_Stampa' ) ) {
			SSFA_Stampa::js();
		}
		$nonce = wp_create_nonce( 'ssfa_etichette' );
		$file  = admin_url( 'admin-post.php?action=ssfa_etichette_file&_wpnonce=' . $nonce );
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $nonce ); ?>, file = <?php echo wp_json_encode( $file ); ?>;
	var sda = <?php echo wp_json_encode( self::url( array( 'vista' => 'sda' ) ) ); ?>, aff = <?php echo wp_json_encode( self::url( array( 'vista' => 'affidate' ) ) ); ?>, oggi = <?php echo wp_json_encode( current_time( 'Y-m-d' ) ); ?>;
	var dist = <?php echo wp_json_encode( admin_url( 'admin-post.php?action=ssfa_distinta&corriere=sda&_wpnonce=' . $nonce ) ); ?>;
	function scelti(t) { return $(t).find('tbody input:checked').map(function () { return this.value; }).get(); }
	function aggiorna() {
		var a = scelti('#ssfa-et-att').length, n = scelti('#ssfa-et-pronte').length, m = scelti('#ssfa-et-stampate').length;
		$('#ssfa-et-genera').prop('disabled', !a).text('🏷️ Genera LDV (' + a + ')');
		$('#ssfa-et-genera-stampa').prop('disabled', !a).text('⚡ Genera e stampa (' + a + ')');
		$('#ssfa-et-gls').prop('disabled', !a).text('🟡 Crea spedizioni (' + a + ')');
		$('#ssfa-et-gls-stampa').prop('disabled', !a).text('⚡ Crea e stampa (' + a + ')');
		$('#ssfa-et-cestina').prop('disabled', !a).text(($('#ssfa-et-att').data('cestino') ? '♻️ Ripristina' : '🗑️ Nel cestino') + ' (' + a + ')');
		$('#ssfa-et-stampa').prop('disabled', !n).text('🖨️ Stampa etichette (' + n + ')');
		$('#ssfa-et-ristampa').prop('disabled', !m).text('🖨️ Ristampa (' + m + ')');
		$('#ssfa-et-ritiro').prop('disabled', !m).text('🚚 Prenota ritiro (' + m + ')');
		$('#ssfa-et-affida').prop('disabled', !m).text('📦 Consegnate al corriere (' + m + ')');
		$('.ssfa-et-segna').each(function () { var k = scelti($(this).data('tab')).length; $(this).prop('disabled', !k).text(({ stampate: '✔️ Segna come stampate', dastampare: '↺ Rimetti da stampare', rimetti: '↩️ Rimetti in Genera LDV', annulla: '❌ Annulla LDV' }[$(this).data('op')] + ' (' + k + ')')); });
	}
	$(document).on('change', '#ssfa-et-att input, #ssfa-et-pronte input, #ssfa-et-stampate input', function () {
		if ($(this).hasClass('ssfa-et-tutti')) { var $tb = $(this).closest('table').find('tbody'); $tb.find('input').prop('checked', false); if (this.checked) { $tb.find('tr:not([data-altro="1"]) input:not(:disabled)').prop('checked', true); } }
		aggiorna();
	});
	aggiorna();
	function chiama(dati, $es, $b, dopo, male) {
		$b.prop('disabled', true); $es.text('Attendere…');
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 200000, data: $.extend({ action: 'ssfa_etichette', _ajax_nonce: nonce }, dati) }).done(function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? (r.data.msg || r.data) : 'errore'));
			if (r && r.success && dopo) { setTimeout(function () { dopo(r); }, 1500); return; }
			if (!(r && r.success) && male) { male(); }
			if (r && r.success && dati.op !== 'scarica') { setTimeout(function () { location.reload(); }, 1800); } else { $b.prop('disabled', false); }
		}).fail(function () { if (male) { male(); } $es.text('❌ errore di rete o tempo scaduto: ricarica la pagina per vedere cosa è stato fatto'); $b.prop('disabled', false); });
	}
	$('#ssfa-et-genera').on('click', function () {
		var ids = scelti('#ssfa-et-att');
		if (!confirm('Generare le lettere di vettura SDA di ' + ids.length + ' spedizioni? Si possono annullare da qui finché non sono ritirate.')) { return; }
		chiama({ op: 'genera', ids: ids }, $('.ssfa-et-esito'), $(this), function () { location.href = sda + '&passo=2'; });
	});
	$('#ssfa-et-genera-stampa').on('click', function () {
		var ids = scelti('#ssfa-et-att');
		if (!confirm('Generare le lettere di vettura SDA di ' + ids.length + ' spedizioni e stamparle subito?\nSi apre un PDF unico e le spedizioni passano diritte al passo 3 – Ritiro.')) { return; }
		// La finestra del PDF si apre al clic, così il browser non la blocca; poi si riempie.
		var dir = window.ssfaDir && ssfaDir.on, w = dir ? null : window.open('', 'ssfa-sda-pdf');
		if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Genero le LDV SDA e preparo il PDF…</p>'); }
		chiama({ op: 'genera', stampa: 1, ids: ids }, $('.ssfa-et-esito'), $(this), function (r) {
			var u = file + '&formato=pdf&ids=' + ((r.data && r.data.ids) || []).join(',');
			// Stampa diretta: si passa al passo 3 solo se il PDF è andato in coda (altrimenti resta il link).
			if (dir) { ssfaStampa(u, 'et').done(function (ok) { if (ok) { setTimeout(function () { location.href = sda + '&passo=3'; }, /Non generate/.test(r.data.msg || '') ? 6000 : 1000); } }); return; }
			if (w) { w.location = u; } else { window.open(u, '_blank'); }
			setTimeout(function () { location.href = sda + '&passo=3'; }, /Non generate/.test(r.data.msg || '') ? 6000 : 0);
		}, function () { if (w) { w.close(); } });
	});
	$('#ssfa-et-cestina').on('click', function () { chiama({ op: $('#ssfa-et-att').data('cestino') ? 'ripristina' : 'cestino', ids: scelti('#ssfa-et-att') }, $('.ssfa-et-esito'), $(this)); });
	$('#ssfa-et-scarica').on('click', function () { chiama({ op: 'scarica' }, $('.ssfa-et-esito'), $(this), function () { location.reload(); }); });
	$('#ssfa-et-stampa').on('click', function () {
		var f = $('#ssfa-et-formato').val(), u = file + '&formato=' + f + '&ids=' + scelti('#ssfa-et-pronte').join(',');
		if (f === 'pdf') { ssfaStampa(u, 'et').done(function (ok) { if (ok || !ssfaDir.on) { setTimeout(function () { location.href = sda + '&passo=3'; }, ok ? 1000 : 3000); } }); return; }
		window.open(u, '_blank');
		setTimeout(function () { location.href = sda + '&passo=3'; }, 3000);
	});
	$('#ssfa-et-ristampa').on('click', function () {
		var f = $('#ssfa-et-formato').val(), u = file + '&formato=' + f + '&ids=' + scelti('#ssfa-et-stampate').join(',');
		if (f === 'pdf') { ssfaStampa(u, 'et'); } else { window.open(u, '_blank'); }
	});
	var conf = <?php echo wp_json_encode( admin_url( 'admin-post.php?action=ssfa_conferme&_wpnonce=' . $nonce ) ); ?>;
	$(document).on('click', '.ssfa-conf', function () {
		var tab = $(this).data('tab'), v = scelti(tab);
		if (!v.length) { alert('Seleziona almeno un ordine nella tabella.'); return; }
		ssfaStampa(conf + ($(this).data('amz') ? '&amz=1' : '') + ($(this).data('gls') ? '&trk=' : '&ids=') + v.join(','), 'conf');
	});
	$('.ssfa-et-segna').on('click', function () { var k = scelti($(this).data('tab')).length; if ($(this).data('op') === 'annulla' && !confirm('Annullare ' + k + ' LDV SDA su spedireonline? Le spedizioni tornano in "Genera LDV". Quei pacchi NON vanno consegnati al corriere (se viaggiano lo stesso vengono fatturati).')) { return; } if ($(this).data('op') === 'rimetti' && !confirm('Rimettere in "Genera LDV" le spedizioni scelte? Fallo solo dopo aver annullato la LDV nel portale spedireonline, altrimenti ne crei una doppia.')) { return; } chiama({ op: $(this).data('op'), ids: scelti($(this).data('tab')) }, $('.ssfa-et-esito2'), $(this)); });
	$('#ssfa-et-affida').on('click', function () {
		var ids = scelti('#ssfa-et-stampate');
		if (!confirm('Segnare ' + ids.length + ' spedizioni SDA come consegnate al corriere oggi? Gli ordini Amazon vengono confermati con la LDV.')) { return; }
		var w = window.open('', 'ssfa-distinta');
		if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Preparo la distinta…</p>'); }
		chiama({ op: 'affida', ids: ids }, $('.ssfa-et-esito2'), $(this), function () { if (w) { w.location = dist + '&giorno=' + oggi; } location.href = aff + '&aperto=sda-' + oggi; }, function () { if (w) { w.close(); } });
	});
	$('#ssfa-et-ritiro').on('click', function () {
		var ids = scelti('#ssfa-et-stampate'), d = $('#ssfa-et-data').val();
		if (!confirm('Prenotare il ritiro SDA di ' + ids.length + ' spedizioni ' + (d ? 'per il ' + d : 'alla prima data utile') + '?')) { return; }
		var g = d || oggi, w = window.open('', 'ssfa-distinta');
		if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Prenoto il ritiro e preparo la distinta…</p>'); }
		chiama({ op: 'ritiro', ids: ids, data: d, note: $('#ssfa-et-note').val() }, $('.ssfa-et-esito2'), $(this), function () { if (w) { w.location = dist + '&giorno=' + g; } location.href = aff + '&aperto=sda-' + g; }, function () { if (w) { w.close(); } });
	});
});
</script>
		<?php
	}
}
