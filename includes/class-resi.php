<?php
/**
 * Resi e ritiri fuori sede con le API spedireonline "Gestione Spedizioni" e "Gestione Ritiri"
 * (utente e password API dedicati, Basic Auth): etichetta di reso con mittente il cliente,
 * ritiro all'indirizzo del cliente, invio dell'etichetta al cliente (anche alla mail ponte Amazon).
 * Tutto parte solo dai pulsanti, con conferma.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Resi {

	const SPED   = 'https://web.spedireonline.cloud/globaltrs/SPEDIZIONE-WS-WEB/rest/spedizioneService';
	const RITIRO = 'https://web.spedireonline.cloud/globaltrs/WS-RITIRI-WEB/rest/inserisciRitiroActionService';
	const OPZ    = 'ssfa_resi';
	const NOI    = 'ssfa_reso_noi';

	public static function init() {
		add_action( 'wp_ajax_ssfa_resi', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_ssfa_reso_pdf', array( __CLASS__, 'pdf' ) );
		add_action( 'wp_ajax_ssfa_so_api_prova', array( __CLASS__, 'prova' ) );
	}

	/**
	 * Salva utente e password API scritti nelle impostazioni e li prova con richieste vuote:
	 * SDA risponde "credenziali non valide" oppure "dati mancanti". Non crea nulla.
	 */
	public static function prova() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$o           = get_option( 'ssfa_settings', array() );
		$u           = sanitize_text_field( wp_unslash( $_POST['utente'] ?? '' ) );
		$p           = (string) wp_unslash( $_POST['password'] ?? '' ); // phpcs:ignore
		$o['so_api_user'] = $u;
		$o['so_api_pass'] = '' === $u ? '' : ( '' === $p ? ( $o['so_api_pass'] ?? '' ) : SSFA_Spedireonline::cifra( $p ) );
		update_option( 'ssfa_settings', $o, false );
		if ( '' === $u || '' === $o['so_api_pass'] ) {
			wp_send_json_error( 'Scrivi utente e password API.' );
		}
		$out = array();
		$a   = self::api( self::SPED, new stdClass() );
		if ( is_wp_error( $a ) ) {
			wp_send_json_error( 'Spedizioni: ' . $a->get_error_message() );
		}
		$out[] = 'Spedizioni ✅ (risposta: ' . trim( ( $a['messages']['messages'][0]['code'] ?? '' ) . ' ' . ( $a['outcome'] ?? '' ) ) . ')';
		$b     = self::api( self::RITIRO, new stdClass() );
		$out[] = is_wp_error( $b ) ? 'Ritiri ❌ ' . $b->get_error_message() : 'Ritiri ✅ (risposta: ' . trim( ( $b['response']['code'] ?? '' ) . ' ' . ( $b['response']['result'] ?? '' ) ) . ')';
		wp_send_json_success( 'Credenziali API valide, nessuna spedizione creata. ' . implode( ' · ', $out ) );
	}

	public static function attivo() {
		$s = ssfa_settings();
		return '' !== (string) ( $s['so_api_user'] ?? '' ) && '' !== (string) ( $s['so_api_pass'] ?? '' );
	}

	/** Chiamata Basic Auth: array decodificato o WP_Error. */
	private static function api( $url, $corpo ) {
		$s = ssfa_settings();
		$r = wp_remote_post(
			$url,
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $s['so_api_user'] . ':' . SSFA_Spedireonline::decifra( $s['so_api_pass'] ) ),
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $corpo ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'ssfa_resi', 'Utente o password API non validi (servono quelli API dedicati, non quelli del portale).' );
		}
		$b = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $b ) ? $b : new WP_Error( 'ssfa_resi', 'Risposta non valida da spedireonline (HTTP ' . $code . ').' );
	}

	/**
	 * LDV SDA di una spedizione nostra (mittente noi) con il servizio indicato: l'area di preparazione
	 * non permette di sceglierlo. array( ldv, pdf ) oppure WP_Error. Il riferimento è unico: se la
	 * spedizione esiste già SDA la rifiuta, così non si creano doppioni.
	 */
	public static function crea_ldv( $dest, $colli, $peso, $rif, $contenuto, $serv, $dim = array() ) {
		$colli = max( 1, (int) $colli );
		$per   = max( 0.1, round( (float) $peso / $colli, 2 ) );
		$collo = array( 'peso' => $per );
		if ( 3 === count( (array) $dim ) ) {
			// Misure in cm (lato lungo = profondità): SDA EXTRALARGE le vuole.
			$collo += array( 'larghezza' => (int) $dim[1], 'profondita' => (int) $dim[0], 'altezza' => (int) $dim[2] );
		}
		$risp  = self::api(
			self::SPED,
			array(
				'ldv'           => array(
					'mittente'       => self::anagrafica( array_merge( self::noi(), array( 'email' => self::noi()['email'] ?: (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) ) ) ) ),
					'destinatario'   => self::anagrafica( $dest ),
					'datiSpedizione' => array(
						'codiceServizio' => $serv,
						'datiGenerali'   => array(
							'dataSpedizione' => current_time( 'd/m/Y' ),
							'numRifInterno'  => mb_substr( $rif, 0, 40 ),
							'contenuto'      => mb_substr( '' !== trim( $contenuto ) ? $contenuto : 'Merce', 0, 60 ),
						),
						'accessori'      => new stdClass(),
						'sezioneColli'   => array( 'colli' => array_fill( 0, $colli, $collo ) ),
					),
				),
				// A6 = etichetta 10x15 per la stampante termica. Va sempre mandato: senza, SDA non genera la LDV (indicazione BSSI 08/12/2026).
				'formatoStampa' => 'A6',
			)
		);
		if ( is_wp_error( $risp ) ) {
			return $risp;
		}
		if ( 'OK' !== ( $risp['outcome'] ?? '' ) ) {
			$m = $risp['messages']['messages'][0] ?? array();
			return new WP_Error( 'ssfa_resi', trim( ( $m['code'] ?? '' ) . ' ' . ( $m['message'] ?? $m['description'] ?? 'errore' ) ) );
		}
		$ldv = (string) ( $risp['spedizioni'][0]['datiSpedizione']['datiGenerali']['shipNumber'] ?? '' );
		if ( '' === $ldv ) {
			return new WP_Error( 'ssfa_resi', 'SDA non ha restituito il numero di spedizione: controlla nel portale prima di riprovare.' );
		}
		return array(
			'ldv' => $ldv,
			'id'  => (int) ( $risp['spedizioni'][0]['datiSpedizione']['datiGenerali']['idSpedizione'] ?? 0 ),
			'pdf' => ! empty( $risp['documentoDiStampa'] ) ? base64_decode( $risp['documentoDiStampa'] ) : '', // phpcs:ignore
		);
	}

	/**
	 * Annulla una spedizione SDA (anche con LDV già generata, finché non è affidata al corriere).
	 * Per SDA parte in automatico una richiesta all'assistenza BSSI. Messaggio di spedireonline o WP_Error.
	 */
	public static function annulla_ldv( $id_sped, $motivo = '' ) {
		$risp = self::api( str_replace( '/spedizioneService', '/annullaSpedizioneService', self::SPED ), array_filter( array( 'idSpedizione' => (int) $id_sped, 'motivo' => mb_substr( (string) $motivo, 0, 100 ) ) ) );
		if ( is_wp_error( $risp ) ) {
			return $risp;
		}
		$m = $risp['messages']['messages'][0] ?? array();
		if ( 'OK' !== ( $risp['outcome'] ?? '' ) ) {
			return new WP_Error( 'ssfa_resi', trim( ( $m['code'] ?? '' ) . ' ' . ( $m['message'] ?? 'annullamento non riuscito' ) ) );
		}
		return (string) ( $m['message'] ?? 'Annullata.' );
	}

	/** Ritiro SDA al nostro indirizzo (spedizioni create con crea_ldv). Codice prenotazione ('' se non dato) o WP_Error. */
	public static function ritiro_noi( $colli, $peso, $giorno, $note = '' ) {
		$n  = self::noi();
		$tz = wp_timezone();
		$b  = self::api(
			self::RITIRO,
			array(
				'mittente' => array(
					'ragioneSociale' => $n['nome'],
					'indirizzo'      => $n['ind'],
					'cap'            => $n['cap'],
					'localita'       => $n['loc'],
					'provincia'      => $n['prov'],
					'telefono'       => $n['tel'],
				),
				'ritiro'   => array_filter(
					array(
						'dataRichiesta' => ( new DateTime( 'now', $tz ) )->format( 'c' ),
						'dataRitiro'    => ( new DateTime( $giorno . ' 09:00:00', $tz ) )->format( 'c' ),
						'note1'         => mb_substr( $note, 0, 150 ),
						'tiporitiro'    => array(
							'servizio' => 'PF',
							'buste'    => array(
								'numeroColli' => max( 1, (int) $colli ),
								'peso'        => max( 0.1, round( (float) $peso, 1 ) ),
							),
						),
					)
				),
			)
		);
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$ri = (array) ( $b['risposta'] ?? $b['response'] ?? array() );
		if ( 'OK' !== ( $ri['result'] ?? '' ) ) {
			return new WP_Error( 'ssfa_resi', 'Ritiro non prenotato: ' . trim( ( $ri['code'] ?? '' ) . ' ' . ( $ri['description'] ?? 'errore' ) ) );
		}
		return (string) ( $b['ritiroPrenotato']['codicePrenotazione'] ?? '' );
	}

	/** Il nostro indirizzo (destinatario dei resi): salvato, altrimenti quello del negozio WooCommerce. */
	public static function noi() {
		$n = (array) get_option( self::NOI, array() );
		if ( ! empty( $n['nome'] ) ) {
			return $n;
		}
		$paese = explode( ':', (string) get_option( 'woocommerce_default_country', 'IT' ) );
		return array(
			'nome'  => get_bloginfo( 'name' ),
			'ind'   => trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_address_2', '' ) ),
			'cap'   => (string) get_option( 'woocommerce_store_postcode', '' ),
			'loc'   => (string) get_option( 'woocommerce_store_city', '' ),
			'prov'  => (string) ( $paese[1] ?? '' ),
			'tel'   => '',
			'email' => '',
		);
	}

	/** Resi registrati (13 mesi): id => dati, i più recenti prima. */
	public static function elenco() {
		$r      = (array) get_option( self::OPZ, array() );
		$limite = gmdate( 'Y-m-d', strtotime( '-13 months' ) );
		$via    = array_filter( $r, fn( $x ) => ( $x['data'] ?? '' ) < $limite );
		if ( $via ) {
			foreach ( $via as $x ) {
				if ( ! empty( $x['pdf'] ) ) {
					wp_delete_file( self::cartella() . '/' . basename( $x['pdf'] ) );
				}
			}
			$r = array_diff_key( $r, $via );
			update_option( self::OPZ, $r, false );
		}
		uasort( $r, fn( $a, $b ) => strcmp( $b['ora'] ?? $b['data'], $a['ora'] ?? $a['data'] ) );
		return $r;
	}

	public static function cartella() {
		$d = wp_upload_dir()['basedir'] . '/ssfa-resi';
		if ( ! is_dir( $d ) ) {
			wp_mkdir_p( $d );
			file_put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			file_put_contents( $d . '/index.php', '<?php // Silenzio.' ); // phpcs:ignore
		}
		return $d;
	}

	/* ---------- Dati dal modulo ---------- */

	private static function campo( $k, $max = 100 ) {
		return mb_substr( trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ) ), 0, $max ); // phpcs:ignore
	}

	private static function telefono( $t ) {
		$t = preg_replace( '/\D/', '', (string) $t );
		return ( 12 === strlen( $t ) && 0 === strpos( $t, '39' ) ) ? substr( $t, 2 ) : $t;
	}

	/** Cliente dal modulo, controllato. */
	private static function cliente_post() {
		$c = array(
			'nome'  => self::campo( 'nome' ),
			'ind'   => self::campo( 'ind' ),
			'cap'   => preg_replace( '/\D/', '', self::campo( 'cap', 5 ) ),
			'loc'   => self::campo( 'loc', 60 ),
			'prov'  => strtoupper( self::campo( 'prov', 2 ) ),
			'tel'   => self::telefono( self::campo( 'tel', 20 ) ),
			'email' => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ), // phpcs:ignore
		);
		foreach ( array( 'nome' => 'nome', 'ind' => 'indirizzo', 'loc' => 'località', 'tel' => 'telefono' ) as $k => $n ) {
			if ( '' === $c[ $k ] ) {
				wp_send_json_error( 'Manca ' . $n . ' del cliente.' );
			}
		}
		if ( 5 !== strlen( $c['cap'] ) || ! preg_match( '/^[A-Z]{2}$/', $c['prov'] ) ) {
			wp_send_json_error( 'CAP di 5 cifre e provincia in sigla di 2 lettere (es. RM).' );
		}
		return $c;
	}

	/** Il nostro indirizzo dal modulo (e lo ricorda). */
	private static function noi_post() {
		$n = array(
			'nome'  => self::campo( 'n_nome' ),
			'ind'   => self::campo( 'n_ind' ),
			'cap'   => preg_replace( '/\D/', '', self::campo( 'n_cap', 5 ) ),
			'loc'   => self::campo( 'n_loc', 60 ),
			'prov'  => strtoupper( self::campo( 'n_prov', 2 ) ),
			'tel'   => self::telefono( self::campo( 'n_tel', 20 ) ),
			'email' => sanitize_email( wp_unslash( $_POST['n_email'] ?? '' ) ), // phpcs:ignore
		);
		if ( '' === $n['nome'] || '' === $n['ind'] || 5 !== strlen( $n['cap'] ) || '' === $n['loc'] || ! preg_match( '/^[A-Z]{2}$/', $n['prov'] ) || '' === $n['tel'] ) {
			wp_send_json_error( 'Completa il tuo indirizzo di reso (nome, indirizzo, CAP, località, provincia, telefono).' );
		}
		update_option( self::NOI, $n, false );
		return $n;
	}

	private static function anagrafica( $x ) {
		return array_filter(
			array(
				'intestatario'   => $x['nome'],
				'indirizzo'      => $x['ind'],
				'cap'            => $x['cap'],
				'localita'       => $x['loc'],
				'provincia'      => $x['prov'],
				'codNazione'     => 'ITA',
				'tipoAnagrafica' => 'S',
				'referente'      => $x['nome'],
				'telefono'       => $x['tel'],
				'email'          => $x['email'],
			),
			'strlen'
		);
	}

	/* ---------- Ricerca dell'ordine per compilare il modulo ---------- */

	/** Dati del cliente da un ordine del sito o da una spedizione generata (anche ordine Amazon). */
	private static function cerca( $q ) {
		$q = trim( (string) $q );
		// Spedizioni generate dalla pagina Etichette: hanno indirizzo completo e mail ponte Amazon.
		foreach ( (array) get_option( SSFA_Etichette::TEL, array() ) as $ldv => $t ) {
			if ( '' !== $q && ( $q === (string) $ldv || $q === (string) ( $t['rif'] ?? '' ) ) && ! empty( $t['ind'] ) ) {
				return array(
					'rif'   => (string) ( $t['rif'] ?? $ldv ),
					'nome'  => $t['nome'],
					'ind'   => $t['ind'],
					'cap'   => $t['cap'],
					'loc'   => $t['loc'],
					'prov'  => $t['prov'],
					'tel'   => $t['tel'],
					'email' => (string) ( $t['email'] ?? '' ),
				);
			}
		}
		$o = ctype_digit( $q ) ? wc_get_order( (int) $q ) : false;
		if ( ! $o ) {
			$ids = wc_get_orders(
				array(
					'limit'      => 1,
					'return'     => 'ids',
					'meta_key'   => '_ssfa_amazon_id', // phpcs:ignore
					'meta_value' => $q, // phpcs:ignore
					'status'     => 'any',
					'type'       => 'shop_order',
				)
			);
			$o   = $ids ? wc_get_order( $ids[0] ) : false;
		}
		if ( ! $o ) {
			return new WP_Error( 'ssfa_resi', 'Ordine non trovato.' );
		}
		$az = (string) $o->get_meta( '_ssfa_amazon_id' );
		if ( '' !== $az && 'Amazon' === $o->get_shipping_last_name() ) {
			return new WP_Error( 'ssfa_resi', 'Ordine Amazon ' . $az . ': il sito non ha l\'indirizzo completo. Compilalo a mano (dal dettaglio ordine in Seller Central) oppure cercalo per LDV se l\'etichetta è stata generata da questa pagina.' );
		}
		$tipo = $o->get_shipping_address_1() ? 'shipping' : 'billing';
		return array(
			'rif'   => '' !== $az ? $az : (string) $o->get_order_number(),
			'nome'  => trim( $o->{"get_{$tipo}_first_name"}() . ' ' . $o->{"get_{$tipo}_last_name"}() . ( $o->{"get_{$tipo}_company"}() ? ' - ' . $o->{"get_{$tipo}_company"}() : '' ) ),
			'ind'   => trim( $o->{"get_{$tipo}_address_1"}() . ' ' . $o->{"get_{$tipo}_address_2"}() ),
			'cap'   => $o->{"get_{$tipo}_postcode"}(),
			'loc'   => $o->{"get_{$tipo}_city"}(),
			'prov'  => $o->{"get_{$tipo}_state"}(),
			'tel'   => $o->get_shipping_phone() ? $o->get_shipping_phone() : $o->get_billing_phone(),
			'email' => $o->get_billing_email(),
		);
	}

	/* ---------- Azioni ---------- */

	public static function ajax() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$op = sanitize_key( $_POST['op'] ?? '' );
		if ( 'cerca' === $op ) {
			$c = self::cerca( self::campo( 'q', 60 ) );
			is_wp_error( $c ) ? wp_send_json_error( $c->get_error_message() ) : wp_send_json_success( $c );
		}
		$resi = (array) get_option( self::OPZ, array() );
		$id   = sanitize_key( $_POST['id'] ?? '' );
		if ( 'noi' === $op ) {
			self::noi_post();
			wp_send_json_success( 'Indirizzo salvato: è il mittente delle LDV SDA e il destinatario dei resi.' );
		}
		if ( 'invia' === $op ) {
			self::invia( $resi, $id );
		}
		if ( 'elimina' === $op && isset( $resi[ $id ] ) ) {
			if ( ! empty( $resi[ $id ]['pdf'] ) ) {
				wp_delete_file( self::cartella() . '/' . basename( $resi[ $id ]['pdf'] ) );
			}
			unset( $resi[ $id ] );
			update_option( self::OPZ, $resi, false );
			wp_send_json_success( 'Tolto dall\'elenco (su spedireonline resta).' );
		}
		if ( ! self::attivo() ) {
			wp_send_json_error( 'Servono utente e password API di spedireonline nelle impostazioni.' );
		}
		if ( 'etichetta' === $op ) {
			self::etichetta();
		}
		if ( 'ritiro' === $op ) {
			self::ritiro( $resi, $id );
		}
		wp_send_json_error( 'Operazione sconosciuta.' );
	}

	/** Etichetta di reso: mittente il cliente, destinatario noi. */
	private static function etichetta() {
		$c     = self::cliente_post();
		$n     = self::noi_post();
		$rif   = self::campo( 'rif', 40 );
		$colli = max( 1, min( 10, (int) ( $_POST['colli'] ?? 1 ) ) );
		$peso  = max( 0.1, min( 500, (float) str_replace( ',', '.', (string) ( $_POST['peso'] ?? 1 ) ) ) );
		$serv  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', self::campo( 'servizio', 10 ) ) );
		if ( '' === $serv ) {
			wp_send_json_error( 'Indica il codice del servizio SDA (lo stesso che usi per le spedizioni).' );
		}
		update_option( 'ssfa_reso_servizio', $serv, false );
		$per  = round( $peso / $colli, 2 );
		$risp = self::api(
			self::SPED,
			array(
				'ldv'           => array(
					'mittente'       => self::anagrafica( $c ),
					'destinatario'   => self::anagrafica( $n ),
					'datiSpedizione' => array(
						'codiceServizio' => $serv,
						'datiGenerali'   => array(
							'dataSpedizione' => current_time( 'd/m/Y' ),
							'numRifInterno'  => mb_substr( 'RESO ' . ( '' !== $rif ? $rif : $c['nome'] ) . ' ' . current_time( 'His' ), 0, 40 ),
							'contenuto'      => 'Reso',
							'note'           => self::campo( 'note', 100 ),
						),
						'accessori'      => new stdClass(),
						'sezioneColli'   => array( 'colli' => array_fill( 0, $colli, array( 'peso' => $per ) ) ),
					),
				),
				'formatoStampa' => 'A4',
			)
		);
		if ( is_wp_error( $risp ) ) {
			wp_send_json_error( $risp->get_error_message() );
		}
		if ( 'OK' !== ( $risp['outcome'] ?? '' ) ) {
			$m = $risp['messages']['messages'][0] ?? array();
			wp_send_json_error( 'Etichetta non creata: ' . trim( ( $m['code'] ?? '' ) . ' ' . ( $m['message'] ?? $m['description'] ?? 'errore' ) ) );
		}
		$ldv = (string) ( $risp['spedizioni'][0]['datiSpedizione']['datiGenerali']['shipNumber'] ?? '' );
		$pdf = '';
		if ( ! empty( $risp['documentoDiStampa'] ) ) {
			$pdf = 'reso-' . ( '' !== $ldv ? preg_replace( '/\W/', '', $ldv ) : current_time( 'YmdHis' ) ) . '-' . wp_generate_password( 12, false ) . '.pdf';
			file_put_contents( self::cartella() . '/' . $pdf, base64_decode( $risp['documentoDiStampa'] ) ); // phpcs:ignore
		}
		$id          = 'r' . time() . wp_rand( 10, 99 );
		$resi        = (array) get_option( self::OPZ, array() );
		$resi[ $id ] = array(
			'data'    => current_time( 'Y-m-d' ),
			'ora'     => current_time( 'Y-m-d H:i:s' ),
			'rif'     => $rif,
			'cliente' => $c,
			'colli'   => $colli,
			'peso'    => $peso,
			'ldv'     => $ldv,
			'pdf'     => $pdf,
			'ritiro'  => '',
			'inviata' => '',
		);
		update_option( self::OPZ, $resi, false );
		wp_send_json_success( 'Etichetta di reso creata' . ( $ldv ? ' (LDV ' . $ldv . ')' : '' ) . '. Ora puoi mandarla al cliente e prenotare il ritiro da lui.' );
	}

	/** Ritiro all'indirizzo del cliente (di un reso già in elenco, o dai dati del modulo). */
	private static function ritiro( $resi, $id ) {
		$n = self::noi_post();
		if ( isset( $resi[ $id ] ) ) {
			$r = $resi[ $id ];
		} else {
			$r  = array(
				'data'    => current_time( 'Y-m-d' ),
				'ora'     => current_time( 'Y-m-d H:i:s' ),
				'rif'     => self::campo( 'rif', 40 ),
				'cliente' => self::cliente_post(),
				'colli'   => max( 1, min( 10, (int) ( $_POST['colli'] ?? 1 ) ) ),
				'peso'    => max( 0.1, min( 500, (float) str_replace( ',', '.', (string) ( $_POST['peso'] ?? 1 ) ) ) ),
				'ldv'     => '',
				'pdf'     => '',
				'ritiro'  => '',
				'inviata' => '',
			);
			$id = 'r' . time() . wp_rand( 10, 99 );
		}
		$giorno = self::campo( 'data', 10 );
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d$/', $giorno ) || $giorno < current_time( 'Y-m-d' ) ) {
			wp_send_json_error( 'Scegli la data del ritiro.' );
		}
		$porto = 'PF' === self::campo( 'porto', 2 ) ? 'PF' : 'PA';
		$note  = trim( ( $r['ldv'] ? 'LDV ' . $r['ldv'] . ' ' : '' ) . self::campo( 'note', 150 ) );
		$c     = $r['cliente'];
		$tz    = wp_timezone();
		$b     = self::api(
			self::RITIRO,
			array(
				'mittente'     => array(
					'ragioneSociale' => $c['nome'],
					'indirizzo'      => $c['ind'],
					'cap'            => $c['cap'],
					'localita'       => $c['loc'],
					'provincia'      => $c['prov'],
					'telefono'       => $c['tel'],
				),
				'destinatario' => array(
					'ragioneSociale' => $n['nome'],
					'indirizzo'      => $n['ind'],
					'cap'            => $n['cap'],
					'localita'       => $n['loc'],
					'provincia'      => $n['prov'],
					'telefono'       => $n['tel'],
				),
				'ritiro'       => array_filter(
					array(
						'dataRichiesta' => ( new DateTime( 'now', $tz ) )->format( 'c' ),
						'dataRitiro'    => ( new DateTime( $giorno . ' 09:00:00', $tz ) )->format( 'c' ),
						'note1'         => mb_substr( $note, 0, 150 ),
						'tiporitiro'    => array(
							'servizio' => $porto,
							'buste'    => array(
								'numeroColli' => (int) $r['colli'],
								'peso'        => (float) $r['peso'],
							),
						),
					)
				),
			)
		);
		if ( is_wp_error( $b ) ) {
			wp_send_json_error( $b->get_error_message() );
		}
		$ri = (array) ( $b['risposta'] ?? $b['response'] ?? array() );
		if ( 'OK' !== ( $ri['result'] ?? '' ) ) {
			wp_send_json_error( 'Ritiro non prenotato: ' . trim( ( $ri['code'] ?? '' ) . ' ' . ( $ri['description'] ?? 'errore' ) ) );
		}
		$cod         = (string) ( $b['ritiroPrenotato']['codicePrenotazione'] ?? $b['ritiro']['codPrenotazione'] ?? '' );
		$r['ritiro'] = $giorno . ( '' !== $cod ? ' · ' . $cod : '' );
		$resi        = (array) get_option( self::OPZ, array() );
		$resi[ $id ] = $r;
		update_option( self::OPZ, $resi, false );
		wp_send_json_success( 'Ritiro dal cliente prenotato per il ' . gmdate( 'd/m', strtotime( $giorno ) ) . ( '' !== $cod ? ' (codice ' . $cod . ')' : '' ) . '.' );
	}

	/** Manda l'etichetta al cliente (per Amazon: la mail ponte, che Amazon inoltra dal centro messaggi). */
	private static function invia( $resi, $id ) {
		$r = $resi[ $id ] ?? null;
		if ( ! $r || empty( $r['pdf'] ) || ! is_email( $r['cliente']['email'] ?? '' ) ) {
			wp_send_json_error( 'Manca l\'etichetta o l\'email del cliente.' );
		}
		$file = self::cartella() . '/' . basename( $r['pdf'] );
		if ( ! file_exists( $file ) ) {
			wp_send_json_error( 'File dell\'etichetta non trovato.' );
		}
		$s     = ssfa_settings();
		$mio   = trim( (string) explode( ',', ssfa_email_lista( $s['alert_email'] ) )[0] );
		$testo = self::messaggio( $r );
		$head = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( $mio ) {
			$head[] = 'Bcc: ' . $mio;
		}
		$ogg = 'Etichetta di reso' . ( $r['rif'] ? ' - ordine ' . $r['rif'] : '' );
		if ( ! wp_mail( $r['cliente']['email'], $ogg, $testo, $head, array( $file ) ) ) {
			wp_send_json_error( 'Invio non riuscito.' );
		}
		$resi[ $id ]['inviata'] = current_time( 'Y-m-d H:i' );
		update_option( self::OPZ, $resi, false );
		wp_send_json_success( 'Etichetta inviata a ' . $r['cliente']['email'] . '.' );
	}

	public static function messaggio( $r ) {
		$nome = get_bloginfo( 'name' );
		return "Gentile cliente,\n\nin allegato trova l'etichetta per il reso" . ( $r['rif'] ? " dell'ordine " . $r['rif'] : '' ) . ".\n\n"
			. "1. Stampi l'etichetta e la applichi ben visibile sul pacco (senza coprire altre etichette vecchie: le rimuova o le copra).\n"
			. '2. ' . ( $r['ritiro'] ? 'Il corriere SDA passerà a ritirare il pacco il ' . gmdate( 'd/m/Y', strtotime( substr( $r['ritiro'], 0, 10 ) ) ) . ' al suo indirizzo.' : 'Il corriere SDA passerà a ritirare il pacco al suo indirizzo: le confermeremo il giorno.' ) . "\n"
			. "3. Non serve pagare nulla al corriere.\n\n"
			. ( $r['ldv'] ? 'Numero di spedizione del reso: ' . $r['ldv'] . "\n\n" : '' )
			. "Grazie e cordiali saluti,\n" . $nome;
	}

	public static function pdf() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$r    = ( (array) get_option( self::OPZ, array() ) )[ sanitize_key( $_GET['id'] ?? '' ) ] ?? null;
		$file = $r && $r['pdf'] ? self::cartella() . '/' . basename( $r['pdf'] ) : '';
		if ( ! $file || ! file_exists( $file ) ) {
			wp_die( 'Etichetta non trovata.' );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . basename( $r['pdf'] ) . '"' );
		readfile( $file ); // phpcs:ignore
		exit;
	}

	/* ---------- Sezione nella pagina Etichette ---------- */

	/** @param array $servizi codici servizio visti nelle spedizioni in attesa. */
	public static function sezione( $servizi = array() ) {
		echo '<h2 style="margin-top:32px">↩️ Resi e ritiri fuori sede</h2>';
		if ( ! self::attivo() ) {
			echo '<p class="ssfa-sotto" style="font-size:14px">Per creare etichette di reso e prenotare ritiri all\'indirizzo di un cliente servono <strong>utente e password API</strong> di spedireonline (sono diversi dal token e dall\'accesso al portale: li fornisce il referente). Inseriscili nelle impostazioni di Amazon Sync, alla voce spedireonline.net (SDA).</p>';
			return;
		}
		$n    = self::noi();
		$serv = (string) get_option( 'ssfa_reso_servizio', '' );
		$f    = fn( $k, $v, $ph, $w = 160, $extra = '' ) => sprintf( '<input type="text" data-k="%s" value="%s" placeholder="%s" style="width:%dpx" %s>', esc_attr( $k ), esc_attr( $v ), esc_attr( $ph ), $w, $extra );
		$rec  = array();
		foreach ( (array) get_option( SSFA_Etichette::TEL, array() ) as $ldv => $t ) {
			if ( ! empty( $t['ind'] ) && ( $t['data'] ?? '' ) >= gmdate( 'Y-m-d', strtotime( '-90 days' ) ) ) {
				$rec[ $ldv ] = $t;
			}
		}
		uasort( $rec, fn( $a, $b ) => strcmp( $b['data'], $a['data'] ) );
		echo '<p class="ssfa-sotto" style="font-size:14px">Per un reso: crea l\'etichetta con mittente il cliente, mandagliela per email (per gli ordini Amazon alla mail ponte, che Amazon gli inoltra nel centro messaggi) e prenota il ritiro al suo indirizzo. Il ritiro fuori sede si può prenotare anche senza etichetta.</p>';
		echo '<div id="ssfa-reso" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 14px;max-width:1100px">';
		echo '<div class="ssfa-barra"><label>Compila da ordine <input type="text" id="ssfa-reso-q" placeholder="n° ordine sito, Amazon o LDV" style="width:220px"></label><button type="button" class="button" id="ssfa-reso-cerca">🔎 Cerca</button>';
		if ( $rec ) {
			echo '<label>o spedizione recente <select id="ssfa-reso-rec"><option value="">—</option>';
			foreach ( array_slice( $rec, 0, 150, true ) as $ldv => $t ) {
				printf( '<option value="%s">%s</option>', esc_attr( $ldv ), esc_html( gmdate( 'd/m', strtotime( $t['data'] ) ) . ' · ' . ( $t['rif'] ?? $ldv ) . ' · ' . $t['nome'] . ' · ' . $t['loc'] ) );
			}
			echo '</select></label>';
		}
		echo '<span class="ssfa-reso-esito0"></span></div>';
		echo '<p style="margin:8px 0 4px"><strong>Cliente (ritiro qui)</strong></p><div class="ssfa-barra">';
		echo $f( 'rif', '', 'rif. ordine', 150 ) . $f( 'nome', '', 'nome e cognome', 200 ) . $f( 'ind', '', 'indirizzo', 240 ) . $f( 'cap', '', 'CAP', 70, 'maxlength="5"' ) . $f( 'loc', '', 'località', 150 ) . $f( 'prov', '', 'prov.', 50, 'maxlength="2"' ) . $f( 'tel', '', 'telefono', 120 ) . $f( 'email', '', 'email (anche mail ponte Amazon)', 260 ); // phpcs:ignore
		echo '</div><p style="margin:8px 0 4px"><strong>Pacco e ritiro</strong></p><div class="ssfa-barra">';
		echo '<label>Colli <input type="number" data-k="colli" value="1" min="1" max="10" style="width:60px"></label><label>Peso kg <input type="text" data-k="peso" value="1" style="width:60px"></label>';
		echo '<label>Servizio ' . $f( 'servizio', $serv ? $serv : ( $servizi[0] ?? '' ), 'es. S09', 80, 'list="ssfa-reso-serv"' ) . '</label><datalist id="ssfa-reso-serv">'; // phpcs:ignore
		foreach ( $servizi as $sv ) {
			echo '<option value="' . esc_attr( $sv ) . '">';
		}
		printf( '</datalist><label>Ritiro il <input type="date" data-k="data" min="%s"></label>', esc_attr( current_time( 'Y-m-d' ) ) );
		echo '<label>Porto <select data-k="porto"><option value="PA">assegnato (paghi tu, destinatario)</option><option value="PF">franco</option></select></label>';
		echo $f( 'note', '', 'note per l\'autista', 220, 'maxlength="150"' ) . '</div>'; // phpcs:ignore
		echo '<details style="margin:8px 0"' . ( '' === $n['tel'] ? ' open' : '' ) . '><summary>Il tuo indirizzo (mittente delle LDV SDA, destinatario dei resi): <strong>' . esc_html( $n['nome'] . ', ' . $n['ind'] . ', ' . $n['loc'] ) . '</strong>' . ( '' === $n['tel'] ? ' <span class="ssfa-pill giallo">manca il telefono</span>' : '' ) . '</summary><div class="ssfa-barra" style="margin-top:6px">';
		echo $f( 'n_nome', $n['nome'], 'ragione sociale', 200 ) . $f( 'n_ind', $n['ind'], 'indirizzo', 240 ) . $f( 'n_cap', $n['cap'], 'CAP', 70, 'maxlength="5"' ) . $f( 'n_loc', $n['loc'], 'località', 150 ) . $f( 'n_prov', $n['prov'], 'prov.', 50, 'maxlength="2"' ) . $f( 'n_tel', $n['tel'], 'telefono', 120 ) . $f( 'n_email', $n['email'], 'email', 200 ); // phpcs:ignore
		echo '<button type="button" class="button" id="ssfa-reso-noi">💾 Salva il mio indirizzo</button><span class="ssfa-reso-esito-noi"></span></div></details>';
		echo '<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-reso-etichetta">🏷️ Crea etichetta di reso</button><button type="button" class="button" id="ssfa-reso-ritiro">🚚 Prenota ritiro dal cliente</button><span class="ssfa-reso-esito"></span></div></div>';

		$resi = self::elenco();
		$non  = wp_create_nonce( 'ssfa_etichette' );
		echo '<table class="widefat striped ssfa-tab" style="margin-top:14px"><thead><tr><th>Creato</th><th>Ordine</th><th>Cliente</th><th>LDV reso</th><th class="num">Colli / kg</th><th>Ritiro</th><th>Etichetta al cliente</th><th></th></tr></thead><tbody>';
		foreach ( $resi as $id => $r ) {
			$c = $r['cliente'];
			printf(
				'<tr data-id="%s" data-email="%s"><td>%s</td><td>%s</td><td>%s<br><small>%s</small></td><td>%s</td><td class="num">%s</td><td>%s</td><td>%s</td><td><a href="#" class="ssfa-reso-via" title="Togli dall\'elenco">✕</a></td></tr>',
				esc_attr( $id ),
				esc_attr( $c['email'] ),
				esc_html( gmdate( 'd/m H:i', strtotime( $r['ora'] ?? $r['data'] ) ) ),
				esc_html( $r['rif'] ),
				esc_html( $c['nome'] ),
				esc_html( $c['ind'] . ', ' . $c['cap'] . ' ' . $c['loc'] . ' (' . $c['prov'] . ') · ' . $c['tel'] ),
				$r['ldv'] ? '<a href="' . esc_url( SSFA_Spedizioni::link( $r['ldv'], 'SDA' ) ) . '" target="_blank">' . esc_html( $r['ldv'] ) . '</a>' . ( $r['pdf'] ? ' · <a href="' . esc_url( admin_url( 'admin-post.php?action=ssfa_reso_pdf&id=' . $id . '&_wpnonce=' . $non ) ) . '" target="_blank">📄 PDF</a>' : '' ) : '—', // phpcs:ignore
				esc_html( (int) $r['colli'] . ' / ' . number_format_i18n( (float) $r['peso'], 1 ) ),
				$r['ritiro'] ? '<span class="ssfa-pill verde">' . esc_html( gmdate( 'd/m', strtotime( substr( $r['ritiro'], 0, 10 ) ) ) . substr( $r['ritiro'], 10 ) ) . '</span>' : '<button type="button" class="button button-small ssfa-reso-rit">🚚 Prenota</button>', // phpcs:ignore
				$r['inviata'] ? '<span class="ssfa-pill verde">inviata ' . esc_html( gmdate( 'd/m H:i', strtotime( $r['inviata'] ) ) ) . '</span>' : ( $r['pdf'] && is_email( $c['email'] ) ? '<button type="button" class="button button-small ssfa-reso-invia">📧 Invia</button>' : '<small>' . ( $r['pdf'] ? 'manca l\'email' : '—' ) . '</small>' ) // phpcs:ignore
			);
		}
		if ( ! $resi ) {
			echo '<tr><td colspan="8">Nessun reso o ritiro fuori sede.</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="ssfa-sotto">L\'email parte dall\'indirizzo di invio del sito, con copia nascosta a te: per la mail ponte Amazon quell\'indirizzo deve essere tra i mittenti autorizzati in Seller Central (Impostazioni → Notifiche → Messaggi), altrimenti Amazon la blocca. Il testo spiega come applicare l\'etichetta e quando passa il corriere (se il ritiro è già prenotato, meglio inviarla dopo). Il pulsante 🚚 Prenota nell\'elenco usa la data, il porto e le note scritti nel modulo sopra.</p>';
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $non ); ?>, $m = $('#ssfa-reso');
	function dati() { var d = {}; $m.find('[data-k]').each(function () { d[$(this).data('k')] = $(this).val(); }); return d; }
	function riempi(c) { $.each(c, function (k, v) { $m.find('[data-k="' + k + '"]').val(v); }); }
	function chiama(d, $es, $b, ricarica) {
		$b.prop('disabled', true); $es.text('Attendere…');
		return $.post(ajaxurl, $.extend({ action: 'ssfa_resi', _ajax_nonce: nonce }, d)).done(function (r) {
			$es.text((r && r.success ? (typeof r.data === 'string' ? '✅ ' + r.data : '✅ compilato') : '❌ ' + (r && r.data ? r.data : 'errore')));
			if (r && r.success && typeof r.data === 'object') { riempi(r.data); }
			if (r && r.success && ricarica) { setTimeout(function () { location.reload(); }, 1800); } else { $b.prop('disabled', false); }
		}).fail(function () { $es.text('❌ errore di rete: ricarica la pagina per vedere cosa è stato fatto'); $b.prop('disabled', false); });
	}
	$('#ssfa-reso-noi').on('click', function () { chiama($.extend(dati(), { op: 'noi' }), $('.ssfa-reso-esito-noi'), $(this), true); });
	$('#ssfa-reso-cerca').on('click', function () { chiama({ op: 'cerca', q: $('#ssfa-reso-q').val() }, $('.ssfa-reso-esito0'), $(this), false); });
	$('#ssfa-reso-rec').on('change', function () { if (this.value) { chiama({ op: 'cerca', q: this.value }, $('.ssfa-reso-esito0'), $(this), false); } });
	$('#ssfa-reso-etichetta').on('click', function () {
		var d = dati();
		if (!confirm('Creare un\'etichetta di reso SDA da ' + d.nome + ' (' + d.loc + ') al tuo indirizzo, ' + d.colli + ' colli? La spedizione viene addebitata sul tuo contratto.')) { return; }
		chiama($.extend(d, { op: 'etichetta' }), $('.ssfa-reso-esito'), $(this), true);
	});
	$('#ssfa-reso-ritiro').on('click', function () {
		var d = dati();
		if (!d.data) { alert('Scegli la data del ritiro.'); return; }
		if (!confirm('Prenotare un ritiro SDA presso ' + d.nome + ', ' + d.ind + ' ' + d.loc + ' per il ' + d.data + '?')) { return; }
		chiama($.extend(d, { op: 'ritiro' }), $('.ssfa-reso-esito'), $(this), true);
	});
	$(document).on('click', '.ssfa-reso-rit', function () {
		var d = dati(), $tr = $(this).closest('tr');
		if (!d.data) { alert('Scegli prima la data del ritiro nel modulo sopra.'); return; }
		if (!confirm('Prenotare il ritiro SDA presso ' + $tr.find('td').eq(2).text() + ' per il ' + d.data + '?')) { return; }
		chiama({ op: 'ritiro', id: $tr.data('id'), data: d.data, porto: d.porto, note: d.note, n_nome: d.n_nome, n_ind: d.n_ind, n_cap: d.n_cap, n_loc: d.n_loc, n_prov: d.n_prov, n_tel: d.n_tel, n_email: d.n_email }, $('.ssfa-reso-esito'), $(this), true);
	});
	$(document).on('click', '.ssfa-reso-invia', function () {
		var $tr = $(this).closest('tr');
		if (!confirm('Inviare l\'etichetta di reso (PDF in allegato, con le istruzioni) a ' + $tr.data('email') + '?')) { return; }
		chiama({ op: 'invia', id: $tr.data('id') }, $('.ssfa-reso-esito'), $(this), true);
	});
	$(document).on('click', '.ssfa-reso-via', function (e) {
		e.preventDefault();
		if (confirm('Togliere questa riga dall\'elenco? (Su spedireonline la spedizione resta.)')) { chiama({ op: 'elimina', id: $(this).closest('tr').data('id') }, $('.ssfa-reso-esito'), $(this), true); }
	});
});
</script>
		<?php
	}
}
