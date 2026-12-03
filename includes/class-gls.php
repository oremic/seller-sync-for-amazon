<?php
/**
 * GLS Italy "Label Service" (labelservice.gls-italy.com, SOAP): etichette GLS dalle spedizioni in attesa
 * di spedireonline, chiusura giornata (affido a GLS), cancellazione, ristampa PDF/ZPL e svincolo giacenze.
 * Credenziali del web service dalla sede GLS (sede, codice cliente, password, codice contratto).
 * Tutto parte solo dai pulsanti, con conferma.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Gls {

	const URL  = 'https://labelservice.gls-italy.com/ilswebservice.asmx';
	const NS   = 'https://labelservice.gls-italy.com/';
	const OPZ  = 'ssfa_gls_sped';   // tracking => dati della spedizione creata da qui
	const CONT = 'ssfa_gls_contatore';

	public static function init() {
		add_action( 'wp_ajax_ssfa_gls_ws', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_ssfa_gls_file', array( __CLASS__, 'file' ) );
	}

	public static function attivo() {
		$s = ssfa_settings();
		return '' !== (string) ( $s['gls_sede'] ?? '' ) && '' !== (string) ( $s['gls_ws_cliente'] ?? '' ) && '' !== (string) ( $s['gls_ws_pass'] ?? '' ) && '' !== (string) ( $s['gls_ws_contratto'] ?? '' );
	}

	private static function cred() {
		$s = ssfa_settings();
		return array(
			'sede'      => strtoupper( (string) $s['gls_sede'] ),
			'cliente'   => (string) $s['gls_ws_cliente'],
			'pass'      => SSFA_Spedireonline::decifra( (string) $s['gls_ws_pass'] ),
			'contratto' => (string) $s['gls_ws_contratto'],
		);
	}

	/* ---------- SOAP ---------- */

	/** Testo per l'XML di GLS: caratteri speciali e accentate come entità numeriche. */
	private static function x( $v, $max = 0 ) {
		$v = trim( preg_replace( '/\s+/', ' ', (string) $v ) );
		if ( $max ) {
			$v = mb_substr( $v, 0, $max );
		}
		$v = htmlspecialchars( $v, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		return mb_encode_numericentity( $v, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), 'UTF-8' );
	}

	/** Intestazione con le credenziali per gli XML interni. */
	private static function login() {
		$c = self::cred();
		return '<SedeGls>' . self::x( $c['sede'] ) . '</SedeGls><CodiceClienteGls>' . self::x( $c['cliente'] ) . '</CodiceClienteGls><PasswordClienteGls>' . self::x( $c['pass'] ) . '</PasswordClienteGls>';
	}

	/**
	 * Chiama un metodo: $campi nome => valore (un XML interno va passato già composto: viene inserito
	 * come testo). Restituisce il risultato come DOMElement, oppure WP_Error.
	 */
	private static function soap( $metodo, $campi, $timeout = 90 ) {
		$corpo = '';
		foreach ( $campi as $k => $v ) {
			$corpo .= '<' . $k . '>' . htmlspecialchars( (string) $v, ENT_XML1, 'UTF-8' ) . '</' . $k . '>';
		}
		$env = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema"><soap:Body><' . $metodo . ' xmlns="' . self::NS . '">' . $corpo . '</' . $metodo . '></soap:Body></soap:Envelope>';
		$r   = wp_remote_post(
			self::URL,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type' => 'text/xml; charset=utf-8',
					'SOAPAction'   => '"' . self::NS . $metodo . '"',
				),
				'body'    => $env,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$body = wp_remote_retrieve_body( $r );
		$dom  = new DOMDocument();
		if ( '' === $body || ! @$dom->loadXML( $body, LIBXML_NONET ) ) { // phpcs:ignore
			return new WP_Error( 'ssfa_gls', 'GLS non risponde (HTTP ' . wp_remote_retrieve_response_code( $r ) . ').' );
		}
		$f = $dom->getElementsByTagName( 'faultstring' );
		if ( $f->length ) {
			return new WP_Error( 'ssfa_gls', 'GLS: ' . $f->item( 0 )->textContent );
		}
		$res = $dom->getElementsByTagName( $metodo . 'Result' );
		if ( ! $res->length ) {
			return new WP_Error( 'ssfa_gls', 'Risposta GLS senza risultato.' );
		}
		$el = $res->item( 0 );
		// Alcuni metodi restituiscono l'XML come testo: lo rilegge.
		$tx = trim( $el->textContent );
		if ( ! $el->firstElementChild && '' !== $tx && '<' === $tx[0] ) {
			$d2 = new DOMDocument();
			if ( @$d2->loadXML( $tx, LIBXML_NONET ) ) { // phpcs:ignore
				return $d2->documentElement;
			}
		}
		return $el;
	}

	private static function testo( $el, $tag ) {
		$n = $el->getElementsByTagName( $tag );
		return $n->length ? trim( $n->item( 0 )->textContent ) : '';
	}

	/** Errore generale (login, contratto...) se presente. */
	private static function errore( $el ) {
		$e = self::testo( $el, 'DescrizioneErrore' );
		return ( '' !== $e && 'OK' !== strtoupper( $e ) ) ? $e : '';
	}

	/** Prova le credenziali senza creare nulla (elenco spedizioni degli ultimi giorni). */
	public static function prova() {
		$c = self::cred();
		$r = self::soap(
			'ListSped',
			array(
				'SedeGls'            => $c['sede'],
				'CodiceClienteGls'   => $c['cliente'],
				'PasswordClienteGls' => $c['pass'],
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$e = self::errore( $r );
		return '' !== $e ? new WP_Error( 'ssfa_gls', $e ) : $r->getElementsByTagName( 'Parcel' )->length;
	}

	/* ---------- Isole e località disagiate (GLS costa di più: meglio SDA) ---------- */

	const ISOLE = 'AG,CL,CT,EN,ME,PA,RG,SR,TP,CA,NU,OR,SS,SU';

	/**
	 * Destinazione sconsigliata per GLS: '' se va bene, altrimenti il motivo ("isola", "località disagiata").
	 * Le isole dalla provincia; le località disagiate dal servizio GLS Check Address (tenute 30 giorni).
	 */
	public static function sconsigliata( $d ) {
		$prov = strtoupper( trim( (string) ( $d['provincia'] ?? '' ) ) );
		if ( in_array( $prov, explode( ',', self::ISOLE ), true ) ) {
			return 'isola';
		}
		if ( ! self::attivo() ) {
			return '';
		}
		$cap  = preg_replace( '/\D/', '', (string) ( $d['cap'] ?? '' ) );
		$loc  = trim( (string) ( $d['localita'] ?? '' ) );
		$k    = md5( strtolower( $prov . '|' . $cap . '|' . $loc ) );
		$mem  = (array) get_option( 'ssfa_gls_zone', array() );
		if ( isset( $mem[ $k ] ) && $mem[ $k ]['t'] > time() - 30 * DAY_IN_SECONDS ) {
			return $mem[ $k ]['dis'] ? 'località disagiata' : '';
		}
		static $chiamate = 0;
		if ( ++$chiamate > 40 ) {
			return ''; // al massimo 40 verifiche per pagina: le altre alla prossima apertura
		}
		$c = self::cred();
		$r = wp_remote_post(
			'https://checkaddress.gls-italy.com/wsCheckAddress.asmx/CheckAddress',
			array(
				'timeout' => 12,
				'body'    => array(
					'SedeGls'            => $c['sede'],
					'CodiceClienteGls'   => $c['cliente'],
					'PasswordClienteGls' => $c['pass'],
					'SiglaProvincia'     => $prov,
					'Cap'                => $cap,
					'Localita'           => $loc,
					'Indirizzo'          => (string) ( $d['indirizzo'] ?? '' ),
				),
			)
		);
		$body = is_wp_error( $r ) ? '' : wp_remote_retrieve_body( $r );
		if ( ! preg_match_all( '/<LocalitaDisagiata>\s*(SI|NO)\s*<\/LocalitaDisagiata>/i', $body, $m ) ) {
			return ''; // GLS non risponde o indirizzo non trovato: nessun avviso, si riprova la prossima volta
		}
		$dis        = in_array( 'SI', array_map( 'strtoupper', $m[1] ), true );
		$mem[ $k ]  = array(
			'dis' => $dis,
			't'   => time(),
		);
		if ( count( $mem ) > 3000 ) {
			$mem = array_slice( $mem, -2000, null, true );
		}
		update_option( 'ssfa_gls_zone', $mem, false );
		return $dis ? 'località disagiata' : '';
	}

	/* ---------- Spedizioni ---------- */

	public static function elenco() {
		$r      = (array) get_option( self::OPZ, array() );
		$limite = gmdate( 'Y-m-d', time() - 40 * DAY_IN_SECONDS ); // GLS le tiene 40 giorni
		$r      = array_filter( $r, fn( $x ) => ( $x['data'] ?? '' ) >= $limite );
		uasort( $r, fn( $a, $b ) => strcmp( $b['ora'], $a['ora'] ) );
		return $r;
	}

	/** Id spedireonline => tracking GLS già creato da qui (per non crearla due volte). */
	public static function da_so() {
		$m = array();
		foreach ( self::elenco() as $trk => $x ) {
			if ( ! empty( $x['so'] ) ) {
				$m[ (int) $x['so'] ] = $trk;
			}
		}
		return $m;
	}

	private static function cartella() {
		$d = wp_upload_dir()['basedir'] . '/ssfa-gls';
		if ( ! is_dir( $d ) ) {
			wp_mkdir_p( $d );
			file_put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			file_put_contents( $d . '/index.php', '<?php // Silenzio.' ); // phpcs:ignore
		}
		return $d;
	}

	private static function contatore() {
		$n = (int) get_option( self::CONT, 1000 ) + 1;
		update_option( self::CONT, $n, false );
		return $n;
	}

	/**
	 * Crea la spedizione GLS di una spedizione in attesa di spedireonline (un <Parcel> per collo).
	 * Restituisce array( tracking, avviso ) o WP_Error.
	 */
	private static function crea( $s, $peso_def ) {
		$c     = self::cred();
		$d     = (array) ( $s['destinatario'] ?? array() );
		$colli = max( 1, min( 20, (int) ( $s['colli'] ?? 1 ) ) );
		$peso  = (float) ( $s['peso'] ?? 0 );
		$peso  = $peso > 0 ? $peso : $peso_def * $colli;
		$per   = max( 0.1, round( $peso / $colli, 1 ) );
		$tel   = preg_replace( '/\D/', '', (string) ( $d['cellulare'] ?? $d['telefono'] ?? '' ) );
		$tel   = ( 12 === strlen( $tel ) && 0 === strpos( $tel, '39' ) ) ? substr( $tel, 2 ) : $tel;
		$rif   = (string) ( $s['riferimento'] ?? $s['id'] );
		// Bda (n° documento, max 11) unico: id spedireonline, con suffisso se si rifà dopo una cancellazione.
		$n = (int) get_option( 'ssfa_gls_bda_' . (int) $s['id'], 0 );
		update_option( 'ssfa_gls_bda_' . (int) $s['id'], $n + 1, false );
		$bda = substr( (string) (int) $s['id'] . ( $n ? 'R' . $n : '' ), 0, 11 );
		$xml = '<Info>' . self::login() . '<AddParcelResult>S</AddParcelResult>';
		for ( $i = 0; $i < $colli; $i++ ) {
			$xml .= '<Parcel>'
				. '<CodiceContrattoGls>' . self::x( $c['contratto'] ) . '</CodiceContrattoGls>'
				. '<RagioneSociale>' . self::x( $d['ragioneSociale'] ?? '', 35 ) . '</RagioneSociale>'
				. '<Indirizzo>' . self::x( $d['indirizzo'] ?? '', 35 ) . '</Indirizzo>'
				. '<Localita>' . self::x( $d['localita'] ?? '', 30 ) . '</Localita>'
				. '<Zipcode>' . self::x( $d['cap'] ?? '', 5 ) . '</Zipcode>'
				. '<Provincia>' . self::x( strtoupper( (string) ( $d['provincia'] ?? '' ) ), 2 ) . '</Provincia>'
				. '<Bda>' . self::x( $bda ) . '</Bda>'
				. '<Colli>1</Colli>'
				. '<PesoReale>' . number_format( $per, 1, ',', '' ) . '</PesoReale>'
				. ( ! empty( $s['contrassegno'] ) && 0 === $i ? '<ImportoContrassegno>' . number_format( (float) $s['contrassegno'], 2, ',', '' ) . '</ImportoContrassegno><ModalitaIncasso>CONT</ModalitaIncasso>' : '' )
				. '<NoteSpedizione>' . self::x( 'Ord. ' . $rif, 40 ) . '</NoteSpedizione>'
				. '<TipoPorto>F</TipoPorto>'
				. '<RiferimentoCliente>' . self::x( $rif, 60 ) . '</RiferimentoCliente>'
				. '<TipoCollo>0</TipoCollo>'
				. ( is_email( $d['email'] ?? '' ) ? '<Email>' . self::x( $d['email'] ) . '</Email>' : '' )
				. ( '' !== $tel ? '<Cellulare1>' . self::x( $tel, 20 ) . '</Cellulare1><TelefonoDestinatario>' . self::x( $tel, 15 ) . '</TelefonoDestinatario>' : '' )
				. '<PersonaRiferimento>' . self::x( $d['referente'] ?? $d['ragioneSociale'] ?? '', 50 ) . '</PersonaRiferimento>'
				. '<GeneraPdf>4</GeneraPdf><FormatoPdf>A6</FormatoPdf>'
				. '<ContatoreProgressivo>' . self::contatore() . '</ContatoreProgressivo>'
				. '</Parcel>';
		}
		$xml .= '</Info>';
		$r    = self::soap( 'AddParcel', array( 'XMLInfoParcel' => $xml ), 120 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$e = self::errore( $r );
		if ( '' !== $e ) {
			return new WP_Error( 'ssfa_gls', $e );
		}
		$trk    = '';
		$avviso = '';
		$pdf    = array();
		foreach ( $r->getElementsByTagName( 'Parcel' ) as $i => $p ) {
			$num  = trim( self::testo( $p, 'NumeroSpedizione' ) );
			$note = self::testo( $p, 'NoteSpedizione' );
			if ( '' === ltrim( $num, '0' ) ) {
				return new WP_Error( 'ssfa_gls', '' !== $note ? $note : 'spedizione non creata' );
			}
			$trk = strtoupper( self::testo( $p, 'SiglaMittente' ) ) . $num;
			if ( 'GLS CHECK' === strtoupper( self::testo( $p, 'DescrizioneSedeDestino' ) ) || false !== stripos( $note, 'non conforme' ) ) {
				$avviso = 'indirizzo da verificare in sede (GLS Check)';
			}
			$b64 = self::testo( $p, 'PdfLabel' );
			if ( '' !== $b64 ) {
				$f = preg_replace( '/\W/', '', $trk ) . '-' . ( $i + 1 ) . '-' . wp_generate_password( 10, false ) . '.pdf';
				file_put_contents( self::cartella() . '/' . $f, base64_decode( $b64 ) ); // phpcs:ignore
				$pdf[] = $f;
			}
		}
		if ( '' === $trk ) {
			return new WP_Error( 'ssfa_gls', 'nessuna spedizione nella risposta' );
		}
		$tutte         = (array) get_option( self::OPZ, array() );
		$tutte[ $trk ] = array(
			'so'     => (int) $s['id'],
			'rif'    => $rif,
			'nome'   => (string) ( $d['ragioneSociale'] ?? '' ),
			'loc'    => trim( ( $d['localita'] ?? '' ) . ' (' . ( $d['provincia'] ?? '' ) . ')' ),
			'colli'  => $colli,
			'peso'   => $per * $colli,
			'data'   => current_time( 'Y-m-d' ),
			'ora'    => current_time( 'Y-m-d H:i:s' ),
			'stato'  => 'aperta',
			'pdf'    => $pdf,
			'avviso' => $avviso,
		);
		update_option( self::OPZ, $tutte, false );
		// Telefono e indirizzo restano salvati con il numero di spedizione, come per SDA (avvisi e resi).
		if ( '' !== $tel ) {
			$tt         = (array) get_option( SSFA_Etichette::TEL, array() );
			$tt[ $trk ] = array(
				'tel'   => $tel,
				'nome'  => (string) ( $d['ragioneSociale'] ?? '' ),
				'data'  => current_time( 'Y-m-d' ),
				'rif'   => $rif,
				'ind'   => (string) ( $d['indirizzo'] ?? '' ),
				'cap'   => (string) ( $d['cap'] ?? '' ),
				'loc'   => (string) ( $d['localita'] ?? '' ),
				'prov'  => (string) ( $d['provincia'] ?? '' ),
				'email' => (string) ( $d['email'] ?? '' ),
			);
			update_option( SSFA_Etichette::TEL, $tt, false );
		}
		return array( $trk, $avviso );
	}

	/** Numero GLS senza la sigla sede ("FW660322437" → "660322437"). */
	private static function numero( $trk ) {
		return preg_replace( '/^[A-Z]{2}/', '', strtoupper( $trk ) );
	}

	/* ---------- Azioni (solo dai pulsanti) ---------- */

	public static function ajax() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::attivo() ) {
			wp_send_json_error( 'Permesso negato o credenziali GLS mancanti.' );
		}
		$op = sanitize_key( $_POST['op'] ?? '' );
		if ( 'svincolo' === $op ) {
			self::svincolo();
		}
		$tutte = (array) get_option( self::OPZ, array() );
		$trks  = array_values( array_filter( array_map( fn( $t ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $t ) ), (array) ( $_POST['trk'] ?? array() ) ) ) );
		if ( 'genera' === $op ) {
			self::genera();
		}
		if ( ! $trks ) {
			wp_send_json_error( 'Seleziona almeno una spedizione GLS.' );
		}
		if ( 'chiudi' === $op ) {
			$xml = '<Info>' . self::login();
			foreach ( $trks as $t ) {
				$xml .= '<Parcel><NumeroDiSpedizioneGLSDaConfermare>' . self::x( self::numero( $t ) ) . '</NumeroDiSpedizioneGLSDaConfermare></Parcel>';
			}
			$xml .= '</Info>';
			$r    = self::soap( 'CloseWorkDayByShipmentNumber', array( '_xmlRequest' => $xml ), 120 );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( $r->get_error_message() );
			}
			$e = self::errore( $r );
			if ( '' !== $e ) {
				wp_send_json_error( 'Chiusura non riuscita: ' . $e );
			}
			$ok  = 0;
			$err = array();
			foreach ( $r->getElementsByTagName( 'Parcel' ) as $p ) {
				$num = self::testo( $p, 'NumeroDiSpedizioneGLSDaConfermare' );
				$es  = self::testo( $p, 'esito' );
				foreach ( $trks as $t ) {
					if ( self::numero( $t ) === $num ) {
						if ( 'OK' === strtoupper( $es ) ) {
							$tutte[ $t ]['stato'] = 'chiusa';
							++$ok;
						} else {
							$err[] = $t . ': ' . $es;
						}
					}
				}
			}
			update_option( self::OPZ, $tutte, false );
			$msg = sprintf( '%d spedizioni affidate a GLS (giornata chiusa).', $ok ) . ( $err ? ' Problemi: ' . implode( ' · ', $err ) : '' );
			$ok ? wp_send_json_success( $msg ) : wp_send_json_error( $msg );
		}
		if ( 'elimina' === $op ) {
			$c   = self::cred();
			$fat = array();
			foreach ( $trks as $t ) {
				$r  = self::soap(
					'DeleteSped',
					array(
						'SedeGls'            => $c['sede'],
						'CodiceClienteGls'   => $c['cliente'],
						'PasswordClienteGls' => $c['pass'],
						'NumSpedizione'      => self::numero( $t ),
					)
				);
				$es = is_wp_error( $r ) ? $r->get_error_message() : trim( $r->textContent );
				if ( ! is_wp_error( $r ) && preg_match( '/avvenuta|non presente/i', $es ) ) {
					foreach ( (array) ( $tutte[ $t ]['pdf'] ?? array() ) as $f ) {
						wp_delete_file( self::cartella() . '/' . basename( $f ) );
					}
					unset( $tutte[ $t ] );
				}
				$fat[] = $t . ': ' . $es;
			}
			update_option( self::OPZ, $tutte, false );
			wp_send_json_success( implode( ' · ', $fat ) );
		}
		wp_send_json_error( 'Operazione sconosciuta.' );
	}

	/** Crea le etichette GLS delle spedizioni in attesa scelte. */
	private static function genera() {
		$ids  = array_values( array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? array() ) ) ) );
		$peso = max( 0.1, min( 100, (float) str_replace( ',', '.', (string) ( $_POST['peso'] ?? 2 ) ) ) );
		update_user_meta( get_current_user_id(), 'ssfa_gls_peso', $peso );
		$att = SSFA_Etichette::in_attesa();
		if ( is_wp_error( $att ) ) {
			wp_send_json_error( $att->get_error_message() );
		}
		$amz = SSFA_Etichette::stato_amazon( $att );
		$gia = self::da_so();
		$ok  = array();
		$err = array();
		foreach ( $att as $s ) {
			if ( ! in_array( (int) $s['id'], $ids, true ) ) {
				continue;
			}
			$rif = (string) ( $s['riferimento'] ?? $s['id'] );
			if ( isset( $gia[ (int) $s['id'] ] ) || '' !== SSFA_Etichette::gia_spedito( $s, $amz ) ) {
				$err[] = $rif . ': già spedita';
				continue;
			}
			if ( ! SSFA_Etichette::provincia_ok( $s['destinatario']['provincia'] ?? '' ) ) {
				$err[] = $rif . ': provincia non valida';
				continue;
			}
			$sc = self::sconsigliata( (array) ( $s['destinatario'] ?? array() ) );
			if ( '' !== $sc ) {
				$err[] = $rif . ': ' . $sc . ', lasciata per SDA';
				continue;
			}
			$r = self::crea( $s, $peso );
			if ( is_wp_error( $r ) ) {
				$err[] = $rif . ': ' . $r->get_error_message();
				if ( preg_match( '/login|password|cliente gls non valido|contratto gls non valido|non abilitata|xml non/i', $r->get_error_message() ) ) {
					break; // credenziali o formato: inutile continuare
				}
				continue;
			}
			$ok[] = $r[0] . ( $r[1] ? ' (' . $r[1] . ')' : '' );
		}
		$msg = sprintf( '%d etichette GLS create.', count( $ok ) ) . ( $err ? ' Non create: ' . implode( ' · ', $err ) . '.' : '' ) . ( $ok ? ' Ricordati di chiudere la giornata prima del ritiro.' : '' );
		$ok ? wp_send_json_success( $msg ) : wp_send_json_error( $msg );
	}

	/** Svincolo di una giacenza GLS (ReleaseShipmentStock). */
	private static function svincolo() {
		$trk  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_POST['trk'] ?? '' ) ) );
		$tipo = (int) ( $_POST['tipo'] ?? 0 );
		if ( ! preg_match( '/^[A-Z]{2}\d{6,9}$/', $trk ) || ! in_array( $tipo, array( 1, 3, 7 ), true ) ) {
			wp_send_json_error( 'Dati dello svincolo non validi.' );
		}
		$data = sanitize_text_field( wp_unslash( $_POST['data'] ?? '' ) ); // phpcs:ignore
		if ( 1 === $tipo && ! preg_match( '/^\d{4}-\d\d-\d\d$/', $data ) ) {
			wp_send_json_error( 'Per la riconsegna scegli la data.' );
		}
		$c    = self::cred();
		$tel  = preg_replace( '/\D/', '', (string) ( $_POST['tel'] ?? '' ) );
		$note = mb_substr( sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ), 0, 65 ); // phpcs:ignore
		$xml  = '<Info>' . self::login() . '<ReleaseShipmentStock>'
			. '<CodiceContrattoGls>' . self::x( $c['contratto'] ) . '</CodiceContrattoGls>'
			. '<NumeroSpedizione>' . self::x( $trk ) . '</NumeroSpedizione>'
			. '<TipoSvincolo>' . $tipo . '</TipoSvincolo>'
			. ( '' !== $tel ? '<ConPreavvisoTelefonico>S</ConPreavvisoTelefonico><TelefonoDestinatario>' . self::x( $tel, 15 ) . '</TelefonoDestinatario>' : '<ConPreavvisoTelefonico>N</ConPreavvisoTelefonico>' )
			. ( 1 === $tipo ? '<DataRiconsegna>' . gmdate( 'd/m/y', strtotime( $data ) ) . '</DataRiconsegna>' : '' )
			. ( '' !== $note ? '<Note>' . self::x( $note ) . '</Note>' : '' )
			. '</ReleaseShipmentStock></Info>';
		$r    = self::soap( 'ReleaseShipmentStock', array( 'XMLInfoReleaseShipmentStock' => $xml ) );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message() );
		}
		$e = self::errore( $r );
		if ( '' !== $e ) {
			wp_send_json_error( 'Svincolo non inviato: ' . $e );
		}
		$es = self::testo( $r, 'Svincolo' );
		if ( 'OK' !== strtoupper( $es ) ) {
			wp_send_json_error( 'Svincolo non accettato: ' . ( '' !== $es ? $es : trim( $r->textContent ) ) );
		}
		$fatti         = (array) get_option( 'ssfa_gls_svincoli', array() );
		$fatti[ $trk ] = array(
			'tipo' => $tipo,
			'data' => current_time( 'Y-m-d H:i' ),
		);
		update_option( 'ssfa_gls_svincoli', array_slice( $fatti, -200, null, true ), false );
		wp_send_json_success( 'Svincolo inviato a GLS per ' . $trk . '.' );
	}

	public static function svincolato( $trk ) {
		return ( (array) get_option( 'ssfa_gls_svincoli', array() ) )[ strtoupper( (string) $trk ) ] ?? null;
	}

	/**
	 * Unisce più PDF in uno, ogni pagina adattata a 100×150 mm, con Ghostscript del server.
	 * Restituisce il contenuto del PDF o WP_Error.
	 */
	private static function unisci( $files, $w_mm = 100, $h_mm = 150 ) {
		$gs = '';
		if ( function_exists( 'exec' ) ) {
			$trovato = array();
			exec( 'command -v gs 2>/dev/null', $trovato ); // phpcs:ignore -- open_basedir può impedire is_executable
			$gs = preg_match( '#^/[\w./-]+$#', (string) ( $trovato[0] ?? '' ) ) ? $trovato[0] : '';
		}
		if ( '' === $gs ) {
			return 1 === count( $files ) ? (string) file_get_contents( $files[0] ) : new WP_Error( 'ssfa_gls', 'Sul server manca Ghostscript per unire i PDF: usa i PDF singoli o lo ZPL.' ); // phpcs:ignore
		}
		// Area stampata dell'etichetta (il PDF GLS è un A6 con spazio vuoto sotto): ritagliata e adattata
		// alla misura dell'etichetta della stampante, in un solo passaggio.
		$bb = array();
		exec( escapeshellarg( $gs ) . ' -q -dBATCH -dNOPAUSE -dSAFER -sDEVICE=bbox ' . escapeshellarg( $files[0] ) . ' 2>&1', $bb ); // phpcs:ignore
		$box = array( 0, 0, 298, 420 ); // A6 intero se il ritaglio non riesce
		foreach ( $bb as $riga ) {
			if ( preg_match( '/HiResBoundingBox:\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)/', $riga, $m ) && $m[3] > $m[1] && $m[4] > $m[2] ) {
				$box = array( max( 0, $m[1] - 3 ), max( 0, $m[2] - 3 ), $m[3] + 3, $m[4] + 3 );
			}
		}
		// Scala e posizione: l'area stampata riempie la pagina della stampante, centrata.
		$pw  = $w_mm / 25.4 * 72;
		$ph  = $h_mm / 25.4 * 72;
		$bw  = $box[2] - $box[0];
		$bh  = $box[3] - $box[1];
		$sc  = min( $pw / $bw, $ph / $bh );
		$ox  = ( $pw - $sc * $bw ) / 2;
		$oy  = ( $ph - $sc * $bh ) / 2;
		$ps  = sprintf( '<</BeginPage {pop %.2F %.2F translate %.4F %.4F scale %.2F %.2F translate}>> setpagedevice', $ox, $oy, $sc, $sc, -$box[0], -$box[1] );
		$out   = tempnam( get_temp_dir(), 'gls' );
		$righe = array();
		$esito = 1;
		exec( escapeshellarg( $gs ) . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -dDEVICEWIDTHPOINTS=' . (int) round( $pw ) . ' -dDEVICEHEIGHTPOINTS=' . (int) round( $ph ) . ' -dFIXEDMEDIA -o ' . escapeshellarg( $out ) . ' -c ' . escapeshellarg( $ps ) . ' -f ' . implode( ' ', array_map( 'escapeshellarg', $files ) ) . ' 2>&1', $righe, $esito ); // phpcs:ignore
		$pdf = file_exists( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore
		wp_delete_file( $out );
		if ( 0 !== $esito || 0 !== strpos( $pdf, '%PDF' ) ) {
			return new WP_Error( 'ssfa_gls', 'PDF unico non creato: ' . implode( ' ', array_slice( $righe, 0, 3 ) ) );
		}
		return $pdf;
	}

	/** Etichette: PDF di una spedizione (salvato alla creazione), PDF unico di più spedizioni o ZPL. */
	public static function file() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) || ! self::attivo() ) {
			wp_die( 'Non autorizzato.' );
		}
		$tutte = (array) get_option( self::OPZ, array() );
		$trks  = array_slice( array_values( array_filter( array_map( fn( $t ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $t ) ), explode( ',', (string) ( $_GET['trk'] ?? '' ) ) ) ) ), 0, 100 );
		if ( 'zpl' === ( $_GET['formato'] ?? '' ) ) {
			$c   = self::cred();
			$zpl = '';
			foreach ( $trks as $t ) {
				for ( $k = 1; $k <= (int) ( $tutte[ $t ]['colli'] ?? 1 ); $k++ ) {
					$r = self::soap(
						'GetZplBySped',
						array(
							'SedeGls'          => $c['sede'],
							'CodiceCliente'    => $c['cliente'],
							'Password'         => $c['pass'],
							'CodiceContratto'  => $c['contratto'],
							'NumeroSpedizione' => self::numero( $t ),
							'Bda'              => '0',
							'NumeroCollo'      => (string) $k,
							'TipoPorto'        => 'F',
						)
					);
					if ( ! is_wp_error( $r ) && false !== strpos( $r->textContent, '^XA' ) ) {
						$zpl .= trim( $r->textContent ) . "\n";
					}
				}
			}
			if ( '' === $zpl ) {
				wp_die( 'GLS non ha restituito lo ZPL per queste spedizioni.' );
			}
			header( 'Content-Type: application/octet-stream' );
			header( 'Content-Disposition: attachment; filename="gls-' . current_time( 'Y-m-d-His' ) . '.zpl"' );
			echo $zpl; // phpcs:ignore
			exit;
		}
		if ( 'unico' === ( $_GET['formato'] ?? '' ) ) {
			// Tutte le etichette scelte in un solo PDF, una per pagina 100×150 mm (stampante termica 10×15).
			$files = array();
			foreach ( $trks as $t ) {
				foreach ( (array) ( $tutte[ $t ]['pdf'] ?? array() ) as $f ) {
					$p = self::cartella() . '/' . basename( $f );
					if ( file_exists( $p ) ) {
						$files[] = $p;
					}
				}
			}
			if ( ! $files ) {
				wp_die( 'Nessuna etichetta PDF trovata per le spedizioni scelte.' );
			}
			// Misura dell'etichetta della stampante (mm), ricordata per utente.
			$mm = preg_match( '/^(\d{2,3})x(\d{2,3})$/', (string) ( $_GET['mm'] ?? '' ), $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 100, 150 );
			$mm = array( max( 50, min( 220, $mm[0] ) ), max( 50, min( 300, $mm[1] ) ) );
			update_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', $mm[0] . 'x' . $mm[1] );
			$pdf = self::unisci( $files, $mm[0], $mm[1] );
			if ( is_wp_error( $pdf ) ) {
				wp_die( esc_html( $pdf->get_error_message() ) );
			}
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: inline; filename="gls-' . current_time( 'Y-m-d-His' ) . '.pdf"' );
			echo $pdf; // phpcs:ignore
			exit;
		}
		$t = $trks[0] ?? '';
		$k = max( 0, (int) ( $_GET['collo'] ?? 0 ) );
		$f = $tutte[ $t ]['pdf'][ $k ] ?? '';
		$p = $f ? self::cartella() . '/' . basename( $f ) : '';
		if ( ! $p || ! file_exists( $p ) ) {
			wp_die( 'Etichetta non trovata.' );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $t . '-' . ( $k + 1 ) . '.pdf"' );
		readfile( $p ); // phpcs:ignore
		exit;
	}

	/* ---------- Sezione nella pagina Etichette ---------- */

	public static function sezione() {
		if ( ! self::attivo() ) {
			echo '<p class="ssfa-sotto" style="font-size:14px;margin-top:24px">Per le etichette <strong>GLS</strong> inserisci nelle impostazioni (voce GLS Italia) codice cliente, password e codice contratto del web service che ti ha dato la sede.</p>';
			return;
		}
		$el  = self::elenco();
		$non = wp_create_nonce( 'ssfa_etichette' );
		$url = admin_url( 'admin-post.php?action=ssfa_gls_file&_wpnonce=' . $non );
		$ap  = count( array_filter( $el, fn( $x ) => 'aperta' === $x['stato'] ) );
		printf( '<h2 style="margin-top:28px">🟡 Etichette GLS <span class="ssfa-pill giallo">%d da chiudere</span> <small>(ultimi 40 giorni)</small></h2>', (int) $ap );
		echo '<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-gls-chiudi" disabled>📤 Chiudi giornata</button><button type="button" class="button" id="ssfa-gls-pdf" disabled>🖨️ PDF unico</button><label style="font-size:12px">etichetta <input type="text" id="ssfa-gls-mm" value="' . esc_attr( (string) ( get_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', true ) ?: '100x150' ) ) . '" style="width:70px" title="larghezza x altezza in mm, es. 100x150 o 110x120"> mm</label><button type="button" class="button" id="ssfa-gls-zpl" disabled>ZPL selezionate</button><button type="button" class="button" id="ssfa-gls-elimina" disabled>↩️ Annulla etichetta</button><span class="ssfa-gls-esito" style="margin-left:auto"></span></div>';
		echo '<table class="widefat striped ssfa-tab" id="ssfa-gls-tab"><thead><tr><td class="check-column"><input type="checkbox" class="ssfa-gls-tutti"></td><th>Spedizione</th><th>Ordine</th><th>Destinatario</th><th class="num">Colli / kg</th><th>Etichetta</th><th>Creata</th><th>Stato</th></tr></thead><tbody>';
		foreach ( $el as $t => $x ) {
			$pdf = array();
			foreach ( (array) $x['pdf'] as $k => $f ) {
				$pdf[] = '<a href="' . esc_url( $url . '&trk=' . $t . '&collo=' . $k ) . '" target="_blank">📄 ' . ( count( $x['pdf'] ) > 1 ? ( $k + 1 ) : 'PDF' ) . '</a>';
			}
			printf(
				'<tr><th class="check-column"><input type="checkbox" value="%1$s"%2$s></th><td><a href="%3$s" target="_blank"><strong>%1$s</strong></a></td><td>%4$s</td><td>%5$s <small>%6$s</small></td><td class="num">%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td></tr>',
				esc_attr( $t ),
				'aperta' === $x['stato'] ? ' checked' : '',
				esc_url( SSFA_Spedizioni::link( $t, 'GLS' ) ),
				esc_html( $x['rif'] ),
				esc_html( $x['nome'] ),
				esc_html( $x['loc'] ),
				esc_html( (int) $x['colli'] . ' / ' . number_format_i18n( (float) $x['peso'], 1 ) ),
				$pdf ? implode( ' ', $pdf ) : '—', // phpcs:ignore
				esc_html( gmdate( 'd/m H:i', strtotime( $x['ora'] ) ) ),
				( 'aperta' === $x['stato'] ? '<span class="ssfa-pill giallo">da chiudere</span>' : '<span class="ssfa-pill verde">affidata</span>' ) . ( $x['avviso'] ? '<br><small>' . esc_html( $x['avviso'] ) . '</small>' : '' ) // phpcs:ignore
			);
		}
		if ( ! $el ) {
			echo '<tr><td colspan="8">Nessuna etichetta GLS creata da qui.</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="ssfa-sotto">Le etichette GLS si creano dalle spedizioni "Da generare" qui sopra (pulsante 🟡 Genera GLS). Restano "da chiudere" finché non premi <strong>Chiudi giornata</strong>: solo allora GLS le prende in carico, quindi chiudi prima del ritiro. Per spedire un pacco con SDA invece che GLS premi <strong>↩️ Annulla etichetta</strong>: la spedizione torna in "Da generare" (meglio prima di chiudere la giornata; dopo, avvisa anche la sede). <strong>PDF unico</strong>: tutte le etichette selezionate in un file, una per pagina 10×15 cm (stampante termica, es. Phomemo); c\'è anche il PDF del singolo pacco e lo ZPL per le stampanti Zebra.</p>';
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $non ); ?>, file = <?php echo wp_json_encode( $url ); ?>;
	function scelte() { return $('#ssfa-gls-tab tbody input:checked').map(function () { return this.value; }).get(); }
	function agg() { var n = scelte().length; $('#ssfa-gls-chiudi').prop('disabled', !n).text('📤 Chiudi giornata (' + n + ')'); $('#ssfa-gls-pdf').prop('disabled', !n).text('🖨️ PDF unico (' + n + ')'); $('#ssfa-gls-zpl').prop('disabled', !n).text('ZPL (' + n + ')'); $('#ssfa-gls-elimina').prop('disabled', !n).text('↩️ Annulla etichetta (' + n + ')'); }
	$(document).on('change', '#ssfa-gls-tab input', function () { if ($(this).hasClass('ssfa-gls-tutti')) { $('#ssfa-gls-tab tbody input').prop('checked', this.checked); } agg(); });
	agg();
	function chiama(d, $b) {
		var $es = $('.ssfa-gls-esito'); $b.prop('disabled', true); $es.text('Attendere…');
		$('html,body').animate({ scrollTop: $es.offset().top - 120 }, 200);
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 300000, data: $.extend({ action: 'ssfa_gls_ws', _ajax_nonce: nonce }, d) }).done(function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
			if (r && r.success) { setTimeout(function () { location.reload(); }, 3000); } else { $b.prop('disabled', false); }
		}).fail(function () { $es.text('❌ errore di rete: ricarica la pagina per vedere cosa è stato fatto'); $b.prop('disabled', false); });
	}
	$('#ssfa-gls-chiudi').on('click', function () { var t = scelte(); if (confirm('Chiudere la giornata e affidare a GLS ' + t.length + ' spedizioni? Dopo la chiusura partono con il ritiro.')) { chiama({ op: 'chiudi', trk: t }, $(this)); } });
	$('#ssfa-gls-elimina').on('click', function () { var t = scelte(); if (confirm('Annullare ' + t.length + ' etichette GLS (' + t.join(', ') + ')? Vengono cancellate su GLS e le spedizioni tornano in "Da generare", pronte per SDA. Se avevi già chiuso la giornata, avvisa anche la sede GLS.')) { chiama({ op: 'elimina', trk: t }, $(this)); } });
	$('#ssfa-gls-zpl').on('click', function () { window.open(file + '&formato=zpl&trk=' + scelte().join(','), '_blank'); });
	$('#ssfa-gls-pdf').on('click', function () { var mm = String($('#ssfa-gls-mm').val()).toLowerCase().replace(/[^0-9x]/g, ''); window.open(file + '&formato=unico&mm=' + mm + '&trk=' + scelte().join(','), '_blank'); });
	$('#ssfa-et-gls').on('click', function () {
		var ids = $('#ssfa-et-att tbody input:checked').map(function () { return this.value; }).get();
		if (!ids.length) { return; }
		var no = $('#ssfa-et-att tbody input:checked').filter(function () { return $(this).closest('tr').data('nogls'); }).length;
		if (!confirm('Creare ' + (ids.length - no) + ' etichette GLS?' + (no ? ' ' + no + ' sono isole o località disagiate: restano per SDA.' : '') + ' Le spedizioni senza peso useranno ' + $('#ssfa-et-peso').val() + ' kg per collo.')) { return; }
		chiama({ op: 'genera', ids: ids, peso: $('#ssfa-et-peso').val() }, $(this));
	});
});
</script>
		<?php
	}

	/** Pulsante "Svincola" per un pacco GLS in giacenza (pagina Spedizioni). */
	public static function bottone_svincolo( $p ) {
		if ( ! self::attivo() || 'giacenza' !== ( $p['stato'] ?? '' ) || false === stripos( (string) ( $p['corriere'] ?? '' ), 'gls' ) ) {
			return '';
		}
		$fatto = self::svincolato( $p['tracking'] );
		if ( $fatto ) {
			return '<div style="margin-top:6px"><span class="ssfa-pill verde">svincolo inviato ' . esc_html( gmdate( 'd/m H:i', strtotime( $fatto['data'] ) ) ) . '</span></div>';
		}
		static $js = false;
		$out = '';
		if ( ! $js ) {
			$js  = true;
			$out = '<script>jQuery(function($){$(document).on("click",".ssfa-svincola",function(){$(this).next(".ssfa-svf").toggle();});'
				. '$(document).on("click",".ssfa-svinvia",function(){var $f=$(this).closest(".ssfa-svf"),t=$f.data("trk"),tipo=$f.find("select").val(),d=$f.find("input[type=date]").val();'
				. 'if(tipo==="1"&&!d){alert("Scegli la data di riconsegna.");return;}'
				. 'var txt={"1":"riconsegna allo stesso indirizzo"+(d?" il "+d:""),"7":"il cliente ritira in sede GLS","3":"reso al mittente"}[tipo];'
				. 'if(!confirm("Inviare a GLS lo svincolo della giacenza "+t+": "+txt+"?"))return;var $b=$(this).prop("disabled",true),$es=$f.find(".ssfa-svesito").text("Invio…");'
				. '$.post(ajaxurl,{action:"ssfa_gls_ws",_ajax_nonce:$f.data("n"),op:"svincolo",trk:t,tipo:tipo,data:d,tel:$f.find(".ssfa-svtel").val(),note:$f.find(".ssfa-svnote").val()},function(r){$es.text((r&&r.success?"✅ ":"❌ ")+(r&&r.data?r.data:"errore"));if(!(r&&r.success)){$b.prop("disabled",false);}}).fail(function(){$es.text("❌ errore di rete");$b.prop("disabled",false);});});});</script>';
		}
		$tel = preg_replace( '/\D/', '', (string) ( $p['tel_cli'] ?? '' ) );
		return $out . sprintf(
			'<div style="margin-top:6px"><button type="button" class="button button-small ssfa-svincola">🔓 Svincola giacenza</button><div class="ssfa-svf" data-trk="%1$s" data-n="%2$s" style="display:none;margin-top:6px;min-width:220px"><select style="width:100%%"><option value="1">Riconsegna stesso indirizzo</option><option value="7">Il cliente ritira in sede GLS</option><option value="3">Reso al mittente</option></select><label style="display:block;margin-top:4px">Data riconsegna <input type="date" min="%3$s"></label><input type="text" class="ssfa-svtel" value="%4$s" placeholder="telefono per il preavviso" style="width:100%%;margin-top:4px"><input type="text" class="ssfa-svnote" maxlength="65" placeholder="note per GLS (facoltative)" style="width:100%%;margin-top:4px"><button type="button" class="button button-primary button-small ssfa-svinvia" style="margin-top:4px">Invia svincolo</button> <span class="ssfa-svesito"></span></div></div>',
			esc_attr( strtoupper( $p['tracking'] ) ),
			esc_attr( wp_create_nonce( 'ssfa_etichette' ) ),
			esc_attr( gmdate( 'Y-m-d', current_time( 'timestamp' ) + DAY_IN_SECONDS ) ),
			esc_attr( $tel )
		);
	}
}
