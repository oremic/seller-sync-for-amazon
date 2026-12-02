<?php
/**
 * Fatture di acquisto elettroniche (XML FatturaPA, anche .p7m e .zip): prezzi pagati per articolo,
 * aumenti, pezzi acquistati contro venduti e confronto con i costi inseriti in Costi.
 * Tutto senza IVA, come nelle fatture. I dati restano nel database del sito.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Fatture {

	const OPZ   = 'ssfa_fatture';
	const MAPPA = 'ssfa_fatture_mappa';
	const SLUG  = 'ssfa-fatture';

	public static function init() {
		add_action( 'admin_post_ssfa_fatture_carica', array( __CLASS__, 'carica' ) );
		add_action( 'admin_post_ssfa_fatture_mappa', array( __CLASS__, 'salva_mappa' ) );
		add_action( 'admin_post_ssfa_fattura_elimina', array( __CLASS__, 'elimina' ) );
		add_action( 'wp_ajax_ssfa_fattura_costo', array( __CLASS__, 'ajax_costo' ) );
	}

	public static function tutte() {
		return (array) get_option( self::OPZ, array() );
	}

	/* ---------- Lettura XML ---------- */

	/** Testo XML da un file .xml o .p7m (firmato, anche in base64). */
	private static function xml_da( $dati ) {
		$dati = (string) $dati;
		if ( false === strpos( $dati, 'FatturaElettronica' ) ) {
			$b = base64_decode( preg_replace( '/\s+/', '', $dati ), true );
			if ( $b && false !== strpos( $b, 'FatturaElettronica' ) ) {
				$dati = $b;
			}
		}
		$i = strpos( $dati, '<?xml' );
		if ( false === $i && preg_match( '/<([\w]+:)?FatturaElettronica[\s>]/', $dati, $m, PREG_OFFSET_CAPTURE ) ) {
			$i = $m[0][1];
		}
		if ( false === $i || ! preg_match_all( '/<\/([\w]+:)?FatturaElettronica>/', $dati, $f, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$ult = end( $f[0] );
		$xml = substr( $dati, $i, $ult[1] + strlen( $ult[0] ) - $i );
		// Nei .p7m il testo può contenere byte della busta: si tolgono i caratteri non validi.
		return (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', mb_convert_encoding( $xml, 'UTF-8', 'UTF-8' ) );
	}

	/** Documenti di un file FatturaPA: array di fatture (una per corpo). */
	public static function leggi( $dati ) {
		$xml = self::xml_da( $dati );
		if ( '' === $xml ) {
			return new WP_Error( 'ssfa_fe', 'non è una fattura elettronica' );
		}
		$prev = libxml_use_internal_errors( true );
		$x    = simplexml_load_string( preg_replace( '/<(\/?)[\w]+:/', '<$1', $xml ), 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( ! $x ) {
			return new WP_Error( 'ssfa_fe', 'XML non leggibile' );
		}
		$ced  = $x->FatturaElettronicaHeader->CedentePrestatore->DatiAnagrafici;
		$forn = trim( (string) $ced->Anagrafica->Denominazione );
		$forn = '' !== $forn ? $forn : trim( $ced->Anagrafica->Nome . ' ' . $ced->Anagrafica->Cognome );
		$piva = (string) $ced->IdFiscaleIVA->IdCodice;
		$out  = array();
		foreach ( $x->FatturaElettronicaBody as $b ) {
			$g     = $b->DatiGenerali->DatiGeneraliDocumento;
			$tipo  = (string) $g->TipoDocumento;
			$segno = in_array( $tipo, array( 'TD04', 'TD08' ), true ) ? -1 : 1; // note di credito
			$righe = array();
			foreach ( $b->DatiBeniServizi->DettaglioLinee as $l ) {
				$cod = '';
				foreach ( $l->CodiceArticolo as $c ) {
					$cod = '' !== $cod ? $cod : trim( (string) $c->CodiceValore );
				}
				$q       = (float) $l->Quantita;
				$tot     = (float) $l->PrezzoTotale;
				$righe[] = array(
					'cod'  => $cod,
					'desc' => trim( preg_replace( '/\s+/', ' ', (string) $l->Descrizione ) ),
					'q'    => $segno * ( $q ? $q : 1 ),
					'um'   => (string) $l->UnitaMisura,
					'pz'   => $q ? round( $tot / $q, 4 ) : $tot, // prezzo netto a pezzo, dopo gli sconti di riga
					'tot'  => $segno * $tot,
				);
			}
			$imp = 0.0;
			foreach ( $b->DatiBeniServizi->DatiRiepilogo as $r ) {
				$imp += (float) $r->ImponibileImporto;
			}
			$data  = (string) $g->Data;
			$num   = (string) $g->Numero;
			$out[] = array(
				'id'         => md5( $piva . '|' . $tipo . '|' . $num . '|' . $data ),
				'fornitore'  => $forn,
				'piva'       => $piva,
				'tipo'       => $tipo,
				'numero'     => $num,
				'data'       => $data,
				'totale'     => $segno * (float) $g->ImportoTotaleDocumento,
				'imponibile' => $segno * $imp,
				'righe'      => $righe,
			);
		}
		return $out;
	}

	private static function torna( $msg, $tab = '' ) {
		wp_safe_redirect( add_query_arg( array( 'msg' => rawurlencode( $msg ), 'tab' => $tab ), admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	private static function controlla() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_fatture' ) ) {
			wp_die( 'Non autorizzato.' );
		}
	}

	/** Caricamento di uno o più file (.xml, .p7m, .zip). */
	public static function carica() {
		self::controlla();
		$file = array();
		$f    = $_FILES['fatture'] ?? array(); // phpcs:ignore
		foreach ( (array) ( $f['tmp_name'] ?? array() ) as $i => $tmp ) {
			if ( ! $tmp || ! is_uploaded_file( $tmp ) ) {
				continue;
			}
			$nome = (string) $f['name'][ $i ];
			if ( preg_match( '/\.zip$/i', $nome ) && class_exists( 'ZipArchive' ) ) {
				$z = new ZipArchive();
				if ( true === $z->open( $tmp ) ) {
					for ( $k = 0; $k < $z->numFiles; $k++ ) {
						$n = (string) $z->getNameIndex( $k );
						if ( preg_match( '/\.(xml|p7m)$/i', $n ) && false === strpos( $n, '__MACOSX' ) ) {
							$file[ basename( $n ) ] = $z->getFromIndex( $k );
						}
					}
					$z->close();
				}
			} else {
				$file[ $nome ] = file_get_contents( $tmp ); // phpcs:ignore
			}
		}
		$tutte = self::tutte();
		$nuove = 0;
		$gia   = 0;
		$err   = array();
		foreach ( $file as $nome => $dati ) {
			$docs = self::leggi( $dati );
			if ( is_wp_error( $docs ) ) {
				$err[] = $nome . ': ' . $docs->get_error_message();
				continue;
			}
			foreach ( $docs as $d ) {
				isset( $tutte[ $d['id'] ] ) ? ++$gia : ++$nuove;
				$tutte[ $d['id'] ] = $d;
			}
		}
		uasort( $tutte, fn( $a, $b ) => strcmp( $b['data'], $a['data'] ) );
		update_option( self::OPZ, $tutte, false );
		$cambi = self::aggiorna_costi();
		self::torna( sprintf( '%d fatture nuove, %d già presenti.', $nuove, $gia ) . ( $cambi ? ' Costi aggiornati: ' . implode( ', ', $cambi ) . '.' : '' ) . ( $err ? ' Non lette: ' . implode( '; ', array_slice( $err, 0, 5 ) ) : '' ) );
	}

	public static function elimina() {
		self::controlla();
		$t = self::tutte();
		unset( $t[ sanitize_key( $_GET['id'] ?? '' ) ] );
		update_option( self::OPZ, $t, false );
		self::aggiorna_costi();
		self::torna( 'Fattura tolta.', 'fatture' );
	}

	/* ---------- Abbinamento codice fornitore → articolo singolo ---------- */

	/** Righe che non sono merce: spese (imballo, cartone, banca, trasporto…) e righe descrittive a zero. */
	private static function spesa( $r ) {
		return abs( (float) $r['tot'] ) < 0.005 || preg_match( '/^(spes[ea]|trasport|imball|cartone|contribut|bollo)|spese bancarie|spese di trasporto/i', $r['desc'] );
	}

	private static function norm( $c ) {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $c ) );
	}

	/** Articolo singolo (codice di Costi) per una riga di fattura, "-" se da ignorare, '' se non abbinato. */
	public static function articolo( $r ) {
		static $m = null, $art = null, $cache = array();
		$k = strtoupper( '' !== $r['cod'] ? $r['cod'] : $r['desc'] );
		if ( isset( $cache[ $k ] ) ) {
			return $cache[ $k ];
		}
		$m   = $m ?? (array) get_option( self::MAPPA, array() );
		$art = $art ?? SSFA_Monitor::articoli();
		if ( isset( $m[ $k ] ) ) {
			return $cache[ $k ] = $m[ $k ];
		}
		// Regola del negozio (profilo privato): codice fornitore → articolo.
		$a = strtoupper( (string) apply_filters( 'ssfa_fattura_articolo', '', $r['cod'], $r['desc'] ) );
		if ( '' !== $a && isset( $art[ $a ] ) ) {
			return $cache[ $k ] = $a;
		}
		// Stesso codice dell'articolo, ignorando punti, trattini e spazi (es. "FTSM101." = FTSM101).
		foreach ( array_keys( $art ) as $c ) {
			if ( '' !== $r['cod'] && self::norm( $c ) === self::norm( $r['cod'] ) ) {
				return $cache[ $k ] = $c;
			}
		}
		return $cache[ $k ] = '';
	}

	public static function salva_mappa() {
		self::controlla();
		$m   = (array) get_option( self::MAPPA, array() );
		$art = SSFA_Monitor::articoli();
		foreach ( (array) ( $_POST['mappa'] ?? array() ) as $k => $v ) { // phpcs:ignore
			$k = strtoupper( sanitize_text_field( wp_unslash( $k ) ) );
			$v = strtoupper( sanitize_text_field( wp_unslash( $v ) ) );
			if ( '' === $v ) {
				continue;
			}
			if ( '+' === $v ) {
				// Nuovo articolo singolo con il codice e la descrizione del fornitore; il costo arriva dalla fattura.
				$v = strtoupper( preg_replace( '/[^A-Za-z0-9_.\-]/', '', str_replace( '/', '_', $k ) ) );
				$v = rtrim( $v, '.-_' );
				if ( '' === $v ) {
					continue;
				}
				if ( ! isset( $art[ $v ] ) ) {
					$art[ $v ] = array(
						'nome'  => mb_strimwidth( sanitize_text_field( wp_unslash( $_POST['desc'][ $k ] ?? $k ) ), 0, 60, '' ), // phpcs:ignore
						'costo' => null,
					);
					ksort( $art, SORT_NATURAL );
					update_option( 'ssfa_articoli', $art, false );
				}
			}
			if ( isset( $art[ $v ] ) || '-' === $v ) {
				$m[ $k ] = $v; // "-" = da ignorare
			}
		}
		update_option( self::MAPPA, $m, false );
		$cambi = self::aggiorna_costi();
		self::torna( 'Abbinamenti salvati.' . ( $cambi ? ' Costi aggiornati: ' . implode( ', ', $cambi ) . '.' : '' ) );
	}

	/**
	 * Storico dei costi degli articoli singoli dalle fatture: cod => [ [data, prezzo], … ] a ogni cambio di prezzo.
	 * Le vendite usano il prezzo valido nel loro giorno; il costo attuale in Costi diventa quello dell'ultima fattura.
	 * Restituisce i costi cambiati ("T40X30 4,80 → 5,00 €").
	 */
	public static function aggiorna_costi() {
		$acq = array();
		foreach ( self::tutte() as $f ) {
			foreach ( $f['righe'] as $r ) {
				$a = $r['q'] > 0 && ! self::spesa( $r ) ? self::articolo( $r ) : '';
				if ( '' !== $a && '-' !== $a ) {
					$acq[ $a ][ $f['data'] ] = $r['pz'];
				}
			}
		}
		$sto   = array();
		$art   = SSFA_Monitor::articoli();
		$cambi = array();
		$aum   = (array) get_option( 'ssfa_fatture_aumenti', array() );
		foreach ( $acq as $a => $date ) {
			ksort( $date );
			foreach ( $date as $d => $pz ) {
				$pz = round( $pz, 2 );
				if ( empty( $sto[ $a ] ) || end( $sto[ $a ] )[1] !== $pz ) {
					$sto[ $a ][] = array( $d, $pz );
				}
			}
			$h = $sto[ $a ];
			if ( count( $h ) > 1 && $h[ count( $h ) - 1 ][1] > $h[ count( $h ) - 2 ][1] ) {
				$aum[ $a ] = array( 'dal' => $h[ count( $h ) - 1 ][0], 'prima' => $h[ count( $h ) - 2 ][1], 'ora' => $h[ count( $h ) - 1 ][1] );
			} else {
				unset( $aum[ $a ] );
			}
			$ult = end( $h )[1];
			if ( isset( $art[ $a ] ) && ( null === $art[ $a ]['costo'] || abs( (float) $art[ $a ]['costo'] - $ult ) >= 0.005 ) ) {
				$cambi[]             = $a . ' ' . ( null === $art[ $a ]['costo'] ? '—' : number_format_i18n( $art[ $a ]['costo'], 2 ) ) . ' → ' . number_format_i18n( $ult, 2 ) . ' €';
				$art[ $a ]['costo'] = $ult;
			}
		}
		update_option( 'ssfa_articoli_storico', $sto, false );
		update_option( 'ssfa_fatture_aumenti', $aum, false );
		update_option( 'ssfa_articoli', $art, false );
		return $cambi;
	}

	/** Usa il prezzo dell'ultima fattura come costo dell'articolo singolo. */
	public static function ajax_costo() {
		check_ajax_referer( 'ssfa_fatture' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato' );
		}
		$cod = strtoupper( sanitize_text_field( wp_unslash( $_POST['cod'] ?? '' ) ) );
		$art = SSFA_Monitor::articoli();
		$v   = (float) str_replace( ',', '.', (string) wp_unslash( $_POST['costo'] ?? '' ) );
		if ( ! isset( $art[ $cod ] ) || $v <= 0 ) {
			wp_send_json_error( 'Articolo o prezzo non valido' );
		}
		$art[ $cod ]['costo'] = round( $v, 2 );
		update_option( 'ssfa_articoli', $art, false );
		wp_send_json_success( number_format_i18n( $v, 2 ) . ' €' );
	}

	/* ---------- Analisi ---------- */

	/**
	 * Per articolo: acquisti (data, q, prezzo), pezzi nel periodo, ultimo prezzo e prezzo diverso precedente,
	 * media ponderata. Più spese accessorie, spesa per mese e righe non abbinate.
	 */
	public static function analisi( $dal, $piva = '' ) {
		$per   = array();
		$non   = array();
		$spese = 0.0;
		$pz_p  = 0;
		$mesi  = array();
		foreach ( self::tutte() as $f ) {
			if ( '' !== $piva && $f['piva'] !== $piva ) {
				continue;
			}
			$nel = $f['data'] >= $dal;
			if ( $nel ) {
				$mesi[ substr( $f['data'], 0, 7 ) ] = ( $mesi[ substr( $f['data'], 0, 7 ) ] ?? 0 ) + $f['imponibile'];
			}
			foreach ( $f['righe'] as $r ) {
				if ( self::spesa( $r ) ) {
					$spese += $nel ? $r['tot'] : 0;
					continue;
				}
				$a = self::articolo( $r );
				if ( '-' === $a ) {
					continue;
				}
				if ( '' === $a ) {
					$k         = strtoupper( '' !== $r['cod'] ? $r['cod'] : $r['desc'] );
					$non[ $k ] = array(
						'desc' => $r['desc'],
						'q'    => ( $non[ $k ]['q'] ?? 0 ) + $r['q'],
					);
					continue;
				}
				if ( ! isset( $per[ $a ] ) ) {
					$per[ $a ] = array(
						'acq'     => array(),
						'q_per'   => 0,
						'q_tot'   => 0,
						'eur_tot' => 0.0,
						'cod'     => $r['cod'],
					);
				}
				$per[ $a ]['q_tot']   += $r['q'];
				$per[ $a ]['eur_tot'] += $r['tot'];
				if ( $nel ) {
					$per[ $a ]['q_per'] += $r['q'];
					$pz_p               += max( 0, $r['q'] );
				}
				if ( $r['q'] > 0 ) {
					$per[ $a ]['acq'][] = array(
						'data' => $f['data'],
						'q'    => $r['q'],
						'pz'   => $r['pz'],
					);
				}
			}
		}
		foreach ( $per as $a => $x ) {
			usort( $x['acq'], fn( $p, $q ) => strcmp( $q['data'], $p['data'] ) );
			$ult   = $x['acq'][0] ?? null;
			$prec  = null;
			$q_ult = 0;
			foreach ( $x['acq'] as $p ) {
				if ( $ult && $p['data'] === $ult['data'] ) {
					$q_ult += $p['q']; // ultimo ordine: tutte le righe dello stesso giorno
				}
				if ( ! $prec && $ult && abs( $p['pz'] - $ult['pz'] ) > 0.004 ) {
					$prec = $p; // ultimo prezzo diverso da quello attuale
				}
			}
			$per[ $a ] = $x + array(
				'ult'   => $ult,
				'prec'  => $prec,
				'q_ult' => $q_ult,
				'media' => $x['q_tot'] > 0 ? $x['eur_tot'] / $x['q_tot'] : null,
			);
		}
		ksort( $mesi );
		return array(
			'per'      => $per,
			'non'      => $non,
			'spese'    => $spese,
			'spese_pz' => $pz_p > 0 ? $spese / $pz_p : 0,
			'mesi'     => $mesi,
		);
	}

	/* ---------- Pagina ---------- */

	public static function pagina() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab   = 'fatture' === ( $_GET['tab'] ?? '' ) ? 'fatture' : 'analisi'; // phpcs:ignore
		$base  = admin_url( 'admin.php?page=' . self::SLUG );
		$tutte = self::tutte();
		echo '<div class="wrap ssfa-wrap"><h1 class="wp-heading-inline">🧾 Fatture acquisto</h1> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=ssfa-riordino' ) ) . '">Riordino</a> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=ssfa-costi' ) ) . '">Costi</a>';
		echo SSFA_Ordini_Amz::stile(); // phpcs:ignore
		if ( ! empty( $_GET['msg'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['msg'] ) ) ) . '</p></div>'; // phpcs:ignore
		}
		echo '<p class="ssfa-sotto" style="font-size:14px">Carica le fatture elettroniche dei fornitori (file <strong>.xml</strong>, <strong>.p7m</strong> o uno <strong>.zip</strong>, come le scarichi dal cassetto fiscale o dal commercialista). Gli importi sono <strong>senza IVA</strong>, come in fattura; le note di credito si sottraggono. Ricaricare la stessa fattura non crea doppioni.</p>';
		printf(
			'<form method="post" enctype="multipart/form-data" action="%s" class="ssfa-barra"><input type="hidden" name="action" value="ssfa_fatture_carica">%s<input type="file" name="fatture[]" multiple accept=".xml,.p7m,.zip"><button class="button button-primary">⬆️ Carica fatture</button><span style="margin-left:auto">%s</span></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'ssfa_fatture', '_wpnonce', true, false ), // phpcs:ignore
			esc_html( sprintf( '%d fatture caricate', count( $tutte ) ) )
		);
		printf(
			'<nav class="nav-tab-wrapper" style="margin-bottom:12px"><a href="%s" class="nav-tab %s">Analisi per articolo</a><a href="%s" class="nav-tab %s">Elenco fatture (%d)</a></nav>',
			esc_url( $base ),
			'analisi' === $tab ? 'nav-tab-active' : '',
			esc_url( $base . '&tab=fatture' ),
			'fatture' === $tab ? 'nav-tab-active' : '',
			count( $tutte )
		);
		if ( ! $tutte ) {
			echo '<p>Nessuna fattura caricata.</p></div>';
			return;
		}
		if ( 'fatture' === $tab ) {
			self::vista_fatture( $tutte );
		} else {
			self::vista_analisi();
		}
		echo '</div>';
	}

	private static function eur( $v, $dec = 2 ) {
		return null === $v ? '—' : number_format_i18n( $v, $dec ) . ' €';
	}

	private static function dmy( $ymd ) {
		return $ymd ? gmdate( 'd/m/y', strtotime( $ymd ) ) : '';
	}

	private static function bottone_costo( $cod, $pz ) {
		return sprintf( '<br><button type="button" class="button button-small ssfa-fe-costo" data-cod="%s" data-costo="%s">Usa %s</button>', esc_attr( $cod ), esc_attr( $pz ), esc_html( self::eur( $pz ) ) );
	}

	private static function vista_analisi() {
		$t     = strtotime( current_time( 'Y-m-01' ) );
		$dal   = gmdate( 'Y-m-d', strtotime( '-11 month', $t ) ); // stessi 12 mesi del Riordino
		$forn  = array();
		foreach ( self::tutte() as $f ) {
			$forn[ $f['piva'] ] = $f['fornitore'];
		}
		$piva = isset( $forn[ $_GET['forn'] ?? '' ] ) ? (string) $_GET['forn'] : ''; // phpcs:ignore
		if ( count( $forn ) > 1 ) {
			echo '<div class="ssfa-schede">';
			printf( '<a href="%s" class="%s">Tutti i fornitori</a>', esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ), '' === $piva ? 'attiva' : '' );
			foreach ( $forn as $pi => $n ) {
				printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&forn=' . rawurlencode( $pi ) ) ), $pi === $piva ? 'attiva' : '', esc_html( $n ) );
			}
			echo '</div>';
		}
		$a     = self::analisi( $dal, $piva );
		$vend  = SSFA_Ordini_Amz::riordino( 12 )['righe'];
		$art   = SSFA_Monitor::articoli();
		$aum   = array_filter( $a['per'], fn( $x ) => $x['prec'] && $x['ult']['pz'] > $x['prec']['pz'] && $x['ult']['data'] >= $dal );
		$speso = array_sum( $a['mesi'] );
		$pezzi = array_sum( array_column( $a['per'], 'q_per' ) );
		$v_tot = array_sum( array_map( fn( $c ) => $vend[ $c ]['tot'] ?? 0, array_keys( $a['per'] ) ) );

		echo '<div class="ssfa-kpi">';
		printf( '<div class="ssfa-box forte"><span class="t">Speso negli ultimi 12 mesi</span><span class="v">%s</span><span class="n">senza IVA, note di credito tolte</span></div>', esc_html( self::eur( $speso, 0 ) ) );
		printf( '<div class="ssfa-box"><span class="t">Pezzi acquistati (12 mesi)</span><span class="v">%s</span><span class="n">venduti degli stessi articoli: %s</span></div>', esc_html( number_format_i18n( $pezzi ) ), esc_html( number_format_i18n( $v_tot ) ) );
		printf( '<div class="ssfa-box"><span class="t">Spese imballo e trasporto</span><span class="v">%s</span><span class="n">%s a pezzo acquistato</span></div>', esc_html( self::eur( $a['spese'] ) ), esc_html( self::eur( $a['spese_pz'], 3 ) ) );
		printf(
			'<div class="ssfa-box"><span class="t">Aumenti di prezzo (12 mesi)</span><span class="v" style="color:%s">%d</span><span class="n">%s</span></div>',
			$aum ? '#b32d2e' : '#1d2327',
			count( $aum ),
			esc_html( implode( ', ', array_map( fn( $c, $x ) => $c . ' +' . number_format_i18n( ( $x['ult']['pz'] / $x['prec']['pz'] - 1 ) * 100, 0 ) . '%', array_keys( $aum ), $aum ) ) )
		);
		echo '</div>';

		if ( $a['non'] ) {
			$opz = '<option value="">— scegli —</option><option value="+">➕ nuovo articolo con questo codice</option><option value="-">ignora</option>';
			foreach ( $art as $c => $v ) {
				$opz .= '<option value="' . esc_attr( $c ) . '">' . esc_html( $c . ' – ' . $v['nome'] ) . '</option>';
			}
			printf( '<form method="post" action="%s" style="background:#fcf9e8;border:1px solid #dba617;padding:10px 14px;margin:0 0 16px"><input type="hidden" name="action" value="ssfa_fatture_mappa">%s<strong>Righe da abbinare a un articolo singolo</strong> (scegli l\'articolo di Costi, oppure «ignora»):<table class="widefat" style="margin-top:8px;max-width:900px"><tbody>', esc_url( admin_url( 'admin-post.php' ) ), wp_nonce_field( 'ssfa_fatture', '_wpnonce', true, false ) ); // phpcs:ignore
			foreach ( $a['non'] as $k => $x ) {
				printf( '<tr><td><code>%s</code></td><td>%s<input type="hidden" name="desc[%s]" value="%s"></td><td class="num">%s pz</td><td><select name="mappa[%s]">%s</select></td></tr>', esc_html( $k ), esc_html( $x['desc'] ), esc_attr( $k ), esc_attr( $x['desc'] ), esc_html( number_format_i18n( $x['q'] ) ), esc_attr( $k ), $opz ); // phpcs:ignore
			}
			echo '</tbody></table><p><button class="button button-primary">Salva abbinamenti</button></p></form>';
		}

		self::box_aumenti();
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Articolo</th><th class="num">Ultimo prezzo<br><small>senza IVA</small></th><th class="num">Prezzo prima</th><th class="num">Prezzo medio<br><small>tutte le fatture</small></th><th class="num">Costo in Costi</th><th class="num">Acquistati<br><small>12 mesi</small></th><th class="num">Venduti<br><small>12 mesi</small></th><th class="num">Ultimo ordine</th><th class="num">Mesi coperti<br><small>dall\'ultimo ordine</small></th></tr></thead><tbody>';
		uasort( $a['per'], fn( $x, $y ) => $y['q_per'] <=> $x['q_per'] );
		foreach ( $a['per'] as $c => $x ) {
			$u     = $x['ult'];
			$p     = $x['prec'];
			$costo = $art[ $c ]['costo'] ?? null;
			$v12   = $vend[ $c ]['tot'] ?? 0;
			$media = $v12 / 12;
			$var   = $p ? ( $u['pz'] / $p['pz'] - 1 ) * 100 : null;
			if ( null === $costo ) {
				$cella = '<span class="ssfa-pill giallo">manca</span>' . ( $u ? self::bottone_costo( $c, $u['pz'] ) : '' );
			} elseif ( $u && abs( $costo - $u['pz'] ) >= 0.01 ) {
				$cella = '<span style="color:#b32d2e" title="diverso dall\'ultima fattura">' . esc_html( self::eur( $costo ) ) . '</span>' . self::bottone_costo( $c, $u['pz'] );
			} else {
				$cella = esc_html( self::eur( $costo ) ) . ' ✅';
			}
			printf(
				'<tr><td><strong>%s</strong> %s<br><small style="color:#8c8f94">%s</small></td><td class="num"><strong>%s</strong><br><small>%s</small></td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td></tr>',
				esc_html( $c ),
				esc_html( $art[ $c ]['nome'] ?? '' ),
				esc_html( $x['cod'] ),
				esc_html( $u ? self::eur( $u['pz'] ) : '—' ),
				esc_html( $u ? self::dmy( $u['data'] ) : '' ),
				$p ? esc_html( self::eur( $p['pz'] ) . ' · ' . self::dmy( $p['data'] ) ) . '<br><span class="ssfa-pill ' . ( $var > 0 ? 'rosso' : 'verde' ) . '">' . esc_html( ( $var > 0 ? '+' : '' ) . number_format_i18n( $var, 1 ) . '%' ) . '</span>' : '<span style="color:#8c8f94">invariato</span>', // phpcs:ignore
				esc_html( self::eur( $x['media'] ) ),
				$cella, // phpcs:ignore
				esc_html( number_format_i18n( $x['q_per'] ) ),
				esc_html( number_format_i18n( $v12 ) ),
				esc_html( $u ? number_format_i18n( $x['q_ult'] ) . ' pz · ' . self::dmy( $u['data'] ) : '—' ),
				esc_html( $media > 0 && $u ? number_format_i18n( $x['q_ult'] / $media, 1 ) : '—' )
			);
		}
		echo '</tbody></table>';
		echo '<p class="ssfa-sotto">I costi si aggiornano da soli quando carichi una fattura. «Usa …» (se hai cambiato un costo a mano) rimette il prezzo dell\'ultima fattura come costo dell\'articolo singolo in Costi: l\'utile di Ordini AMZ e dei Controlli si ricalcola da solo. Le spese di imballo e trasporto del fornitore non sono nel prezzo a pezzo (sono nel riquadro sopra). «Mesi coperti» = pezzi dell\'ultimo ordine ÷ vendite medie al mese degli ultimi 12 mesi.</p>';

		if ( $a['mesi'] ) {
			echo '<h2>Spesa per mese <small>(senza IVA)</small></h2><table class="widefat striped ssfa-tab" style="max-width:560px"><tbody>';
			$max = max( array_map( 'abs', $a['mesi'] ) );
			$max = $max > 0 ? $max : 1;
			foreach ( $a['mesi'] as $m => $v ) {
				printf( '<tr><td style="width:90px">%s</td><td><div style="background:#2271b1;height:12px;border-radius:3px;width:%d%%"></div></td><td class="num" style="width:110px">%s</td></tr>', esc_html( $m ), max( 0, (int) round( $v / $max * 100 ) ), esc_html( self::eur( $v, 0 ) ) );
			}
			echo '</tbody></table>';
		}
		$nonce = wp_create_nonce( 'ssfa_fatture' );
		?>
<script>
jQuery(function ($) {
	$(document).on('click', '.ssfa-fe-costo', function () {
		var $b = $(this);
		if (!confirm('Usare ' + $b.text().replace('Usa ', '') + ' (senza IVA) come costo di ' + $b.data('cod') + '?')) { return; }
		$b.prop('disabled', true);
		$.post(ajaxurl, { action: 'ssfa_fattura_costo', _ajax_nonce: <?php echo wp_json_encode( $nonce ); ?>, cod: $b.data('cod'), costo: $b.data('costo') }, function (r) {
			$b.closest('td').html(r && r.success ? r.data + ' ✅' : '❌ ' + (r && r.data ? r.data : 'errore'));
		}).fail(function () { $b.prop('disabled', false).text('❌ errore di rete'); });
	});
});
</script>
		<?php
	}

	/** Aumenti dell'ultima fattura e prodotti venduti che ora costano di più (per rivedere i prezzi di vendita). */
	private static function box_aumenti() {
		$aum = (array) get_option( 'ssfa_fatture_aumenti', array() );
		if ( ! $aum ) {
			return;
		}
		$prod = array();
		foreach ( SSFA_Monitor::costi() as $sku => $t ) {
			$comp = is_numeric( str_replace( ',', '.', $t ) ) ? array() : SSFA_Monitor::composizione( $t );
			$tocc = array_intersect_key( $aum, $comp );
			if ( ! $tocc ) {
				continue;
			}
			$prima = SSFA_Monitor::costo_di( $sku, gmdate( 'Y-m-d', strtotime( min( array_column( $tocc, 'dal' ) ) ) - DAY_IN_SECONDS ) )[0];
			$ora   = SSFA_Monitor::costo_di( $sku )[0];
			if ( null !== $prima && null !== $ora && $ora > $prima ) {
				$prod[ $sku ] = array( $prima, $ora, $t );
			}
		}
		uasort( $prod, fn( $a, $b ) => ( $b[1] - $b[0] ) <=> ( $a[1] - $a[0] ) );
		echo '<div style="background:#fcf0f1;border:1px solid #d63638;border-left-width:4px;padding:10px 14px;margin:0 0 16px"><strong>📈 Aumenti di prezzo del fornitore</strong> — già applicati ai costi: le vendite fino al giorno prima usano il prezzo vecchio, quelle dal giorno della fattura il prezzo nuovo.<br>';
		echo esc_html( implode( ' · ', array_map( fn( $c, $x ) => sprintf( '%s %s → %s € (+%s%%, dal %s)', $c, number_format_i18n( $x['prima'], 2 ), number_format_i18n( $x['ora'], 2 ), number_format_i18n( ( $x['ora'] / $x['prima'] - 1 ) * 100, 1 ), self::dmy( $x['dal'] ) ), array_keys( $aum ), $aum ) ) );
		if ( $prod ) {
			echo '<details style="margin-top:6px"><summary><strong>' . esc_html( count( $prod ) ) . ' prodotti in vendita costano di più</strong> — controlla se alzare il prezzo</summary><table class="widefat striped" style="margin-top:6px;max-width:760px"><thead><tr><th>SKU</th><th>Composizione</th><th class="num">Costo prima</th><th class="num">Costo ora</th><th class="num">Differenza</th></tr></thead><tbody>';
			foreach ( $prod as $sku => $x ) {
				printf( '<tr><td><code>%s</code></td><td>%s</td><td class="num">%s</td><td class="num"><strong>%s</strong></td><td class="num" style="color:#b32d2e">+%s</td></tr>', esc_html( $sku ), esc_html( $x[2] ), esc_html( self::eur( $x[0] ) ), esc_html( self::eur( $x[1] ) ), esc_html( self::eur( $x[1] - $x[0] ) ) );
			}
			printf( '</tbody></table><p>Guadagno e prezzo consigliato per ogni prodotto: <a href="%s">Amazon Sync → Controlli → Guadagno</a>; il prezzo Amazon si cambia con la ✏️ in Ordini AMZ.</p></details>', esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=controlli#ssfa-guadagno' ) ) );
		}
		echo '</div>';
	}

	private static function vista_fatture( $tutte ) {
		$tipi = array(
			'TD01' => 'Fattura',
			'TD04' => 'Nota di credito',
			'TD08' => 'Nota di credito',
			'TD24' => 'Fattura differita',
		);
		echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Data</th><th>Numero</th><th>Tipo</th><th>Fornitore</th><th>Righe</th><th class="num">Imponibile</th><th class="num">Totale <small>IVA incl.</small></th><th></th></tr></thead><tbody>';
		foreach ( $tutte as $f ) {
			$det = implode( '<br>', array_map( fn( $r ) => esc_html( ( $r['cod'] ? $r['cod'] . ' · ' : '' ) . number_format_i18n( $r['q'] ) . ' × ' . number_format_i18n( $r['pz'], 2 ) . ' € · ' . mb_strimwidth( $r['desc'], 0, 60, '…' ) ), $f['righe'] ) );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><details><summary>%d righe</summary><small>%s</small></details></td><td class="num">%s</td><td class="num">%s</td><td><a href="%s" onclick="return confirm(\'Togliere questa fattura?\')" title="Togli" class="dashicons dashicons-trash"></a></td></tr>',
				esc_html( self::dmy( $f['data'] ) ),
				esc_html( $f['numero'] ),
				esc_html( $tipi[ $f['tipo'] ] ?? $f['tipo'] ),
				esc_html( $f['fornitore'] ),
				count( $f['righe'] ),
				$det, // phpcs:ignore
				esc_html( self::eur( $f['imponibile'] ) ),
				esc_html( self::eur( $f['totale'] ) ),
				esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssfa_fattura_elimina', 'id' => $f['id'] ), admin_url( 'admin-post.php' ) ), 'ssfa_fatture' ) )
			);
		}
		echo '</tbody></table>';
	}
}
