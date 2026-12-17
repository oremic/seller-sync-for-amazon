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
	const CORR = 'ssfa_gls_corretti'; // id spedireonline => indirizzo corretto e provato su GLS (usato all'etichetta)
	const FIX  = 'ssfa_gls_fix';    // id spedireonline => etichetta rifiutata da GLS (indirizzo fuori stradario)

	public static function init() {
		add_action( 'wp_ajax_ssfa_gls_ws', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_ssfa_gls_file', array( __CLASS__, 'file' ) );
		add_action( 'admin_post_ssfa_gls_ristampa', array( __CLASS__, 'ristampa' ) );
		add_action( 'admin_post_ssfa_gls_bordero', array( __CLASS__, 'carica_bordero' ) );
		add_action( 'ssfa_cron_gls_sera', array( __CLASS__, 'giro_sera' ) );
		add_action( 'admin_init', array( __CLASS__, 'pianifica_sera' ) );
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

	/* ---------- Isole (fuori contratto GLS: meglio SDA) ---------- */

	/** CAP delle isole minori fuori da Sicilia e Sardegna (usati solo da comuni isolani). */
	const CAP_ISOLE = '80071,80073,80074,80075,80076,80077,80079,57030,57031,57032,57033,57034,57036,57037,57038,57039,58012,04027,04031';

	/** Nomi di località delle isole minori (per i CAP condivisi con la terraferma). */
	const NOMI_ISOLE = 'capri|anacapri|ischia(?! di castro)|barano d.?ischia|casamicciola|forio|lacco ameno|serrara fontana|(?<!monte di )procida|portoferraio|campo nell.?elba|capoliveri|marciana|porto azzurro|rio marina|rio nell.?elba|capraia isola|giglio|ponza|ventotene|tremiti|san domino|lipari|vulcano|stromboli|panarea|filicudi|alicudi|santa marina salina|malfa|leni|favignana|levanzo|marettimo|pantelleria|lampedusa|linosa|ustica|la maddalena|carloforte';

	/**
	 * Destinazione da non spedire con GLS: '' se va bene, altrimenti "isola minore".
	 * Sicilia, Sardegna, Calabria e località disagiate sono comprese nel contratto GLS; le isole minori no.
	 */
	public static function sconsigliata( $d ) {
		$cap  = preg_replace( '/\D/', '', (string) ( $d['cap'] ?? '' ) );
		$loc  = strtolower( trim( (string) ( $d['localita'] ?? '' ) ) );
		if ( in_array( $cap, explode( ',', self::CAP_ISOLE ), true ) || preg_match( '/\b(' . self::NOMI_ISOLE . ')\b/', $loc ) ) {
			return 'isola minore';
		}
		if ( 0 === strpos( $cap, '09' ) && isset( self::bloccati()[ self::nome_comune( $loc ) ] ) ) {
			return 'comune bloccato da GLS (sede Sestu)';
		}
		return '';
	}

	const BLOCCATI = 'ssfa_gls_bloccati'; // comuni dove GLS oggi non accetta spedizioni (avviso "comunicazioni" di Sell&Send)

	/** Comuni sardi (CAP 09…) bloccati dalla sede GLS di Sestu: elenco del PDF GLS del 08/12/2026, modificabile in ⚙️ Corrieri. */
	const BLOCCATI_DEF = "Armungia, Assemini, Ballao, Barrali, Buggerru, Burcei, Cagliari, Calasetta, Capoterra, Carbonia, Castiadas, Decimomannu, Decimoputzu, Dolianova, Domus De Maria, Domusnovas, Donori', Escalaplano, Esterzili, Fluminimaggiore, Gesico, Giba, Goni, Gonnesa, Guamaggiore, Guasila, Iglesias, Masainas, Monastir, Monserrato, Muravera, Musei, Narcao, Nuraminis, Nuxis, Ortacesus, Perdaxius, Pimentel, Piscinas, Portoscuso, Pula, Quartu Sant'elena, Quartucciu, Sadali, Samassi, Samatzai, San Basilio, San Giovanni Suergiu, San Nicolo' Gerrei, San Sperate, San Vito, Santadi, Sant'andrea Frius, Sant'anna Arresi, Sant'antioco, Sarroch, Selegas, Senorbi', Serdiana, Serramanna, Serrenti, Sestu, Settimo San Pietro, Seulo, Siliqua, Silius, Siurgus Donigala, Soleminis, Suelli, Teulada, Tratalias, Ussana, Uta, Vallermosa, Villa San Pietro, Villamassargia, Villanova Tulo, Villaperuccio, Villaputzu, Villasalto, Villasimius, Villasor, Villaspeciosa, Abbasanta, Albagiara, Ales, Allai, Arborea, Arbus, Ardauli, Aritzo, Assolo, Asuni, Atzara, Baradili, Baratili San Pietro, Baressa, Barumini, Bauladu, Belvi', Bidoni', Bonarcado, Boroneddu, Busachi, Cabras, Collinas, Cuglieri, Curcuris, Escolca, Fordongianus, Furtei, Gadoni, Genoni, Genuri, Gergei, Gesturi, Ghilarza, Gonnoscodina, Gonnosfanadiga, Gonnosno', Gonnostramatza, Guspini, Isili, Laconi, Las Plassas, Lunamatrona, Mandas, Marrubiu, Masullas, Meana Sardo, Milis, Mogorella, Mogoro, Morgongiori, Narbolia, Neoneli, Norbello, Nughedu Santa Vittoria, Nurachi, Nuragus, Nurallao, Nureci, Nurri, Ollastra, Oristano, Orroli, Ortueri, Pabillonis, Palmas Arborea, Pau, Pauli Arbarei, Paulilatino, Pompu, Riola Sardo, Ruinas, Samugheo, San Gavino Monreale, San Nicolo' D'arcidano, San Vero Milis, Sanluri, Santa Giusta, Santu Lussurgiu, Sardara, Segariu, Seneghe, Senis, Serri, Setzu, Siamaggiore, Siamanna, Siapiccia, Siddi, Simala, Simaxis, Sini, Siris, Soddi', Solarussa, Sorradile, Tadasuni, Terralba, Tramatza, Tuili, Turri, Ula' Tirso, Uras, Usellus, Ussaramanna, Villa Sant'antonio, Villa Verde, Villacidro, Villamar, Villanova Truschedu, Villanovaforru, Villanovafranca, Villaurbana, Zeddiani, Zerfaliu";

	const PDF_AVVISI = 'https://glsitaly-download.s3.eu-central-1.amazonaws.com/MOBILE_APP/comunicazioni.pdf'; // avviso "comunicazioni" di Sell&Send

	/**
	 * Rilegge l'avviso GLS (PDF "comunicazioni" di Sell&Send) e aggiorna i comuni bloccati: due volte al giorno
	 * e da "Scarica nuovi ordini". PDF sparito o senza blocchi = blocco tolto. Errore di rete = resta com'è.
	 * Restituisce il numero di comuni bloccati, o WP_Error.
	 */
	public static function aggiorna_bloccati() {
		$r = wp_remote_get( self::PDF_AVVISI, array( 'timeout' => 20 ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$pdf  = (string) wp_remote_retrieve_body( $r );
		$info = array( 'data' => current_time( 'mysql' ), 'esito' => '' );
		if ( in_array( $code, array( 403, 404, 410 ), true ) ) {
			$lista         = array(); // avviso tolto da GLS
			$info['esito'] = 'avviso GLS non più pubblicato: nessun blocco';
		} elseif ( 200 !== $code || 0 !== strpos( $pdf, '%PDF' ) ) {
			return new WP_Error( 'ssfa_gls', 'Avviso GLS non leggibile (HTTP ' . $code . ').' );
		} else {
			$righe = self::testo_pdf( $pdf );
			$lista = array();
			$sedi  = array();
			$dentro = false;
			foreach ( $righe as $t ) {
				$t = trim( $t );
				if ( preg_match( '/sede di (.+?):\s*$/i', $t, $m ) ) {
					$sedi[] = trim( $m[1] );
					$dentro = true;
					continue;
				}
				if ( preg_match( '/^(stiamo|ci scusiamo)/i', $t ) ) {
					$dentro = false;
				}
				if ( $dentro && '' !== $t && strlen( $t ) <= 40 && false === strpos( $t, ':' ) ) {
					$lista[] = $t;
				}
			}
			if ( ! $righe ) {
				return new WP_Error( 'ssfa_gls', 'Avviso GLS: testo del PDF non leggibile, elenco lasciato com\'era.' );
			}
			$info['esito'] = $lista ? count( $lista ) . ' comuni bloccati' . ( $sedi ? ' (sede ' . implode( ', ', $sedi ) . ')' : '' ) : 'nell\'avviso GLS non ci sono comuni bloccati';
		}
		update_option( self::BLOCCATI, implode( ', ', $lista ), false );
		update_option( self::BLOCCATI . '_info', $info, false );
		return count( $lista );
	}

	/** Righe di testo di un PDF semplice (flussi FlateDecode, font con ToUnicode): una riga per ogni TJ/Tj. */
	private static function testo_pdf( $pdf ) {
		preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m );
		$fl = array();
		foreach ( $m[1] as $x ) {
			$z    = function_exists( 'gzuncompress' ) ? @gzuncompress( $x ) : false; // phpcs:ignore
			$fl[] = false === $z ? $x : $z;
		}
		$map = array();
		foreach ( $fl as $t ) {
			if ( preg_match_all( '/beginbfchar(.*?)endbfchar/s', $t, $bb ) ) {
				foreach ( $bb[1] as $blk ) {
					preg_match_all( '/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $blk, $cc, PREG_SET_ORDER );
					foreach ( $cc as $c ) {
						$map[ hexdec( $c[1] ) ] = mb_convert_encoding( hex2bin( $c[2] ), 'UTF-8', 'UTF-16BE' );
					}
				}
			}
			if ( preg_match_all( '/beginbfrange(.*?)endbfrange/s', $t, $bb ) ) {
				foreach ( $bb[1] as $blk ) {
					preg_match_all( '/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $blk, $cc, PREG_SET_ORDER );
					foreach ( $cc as $c ) {
						for ( $i = hexdec( $c[1] ); $i <= hexdec( $c[2] ); $i++ ) {
							$map[ $i ] = mb_chr( hexdec( $c[3] ) + $i - hexdec( $c[1] ), 'UTF-8' );
						}
					}
				}
			}
		}
		if ( ! $map ) {
			return array();
		}
		$out = array();
		foreach ( $fl as $t ) {
			if ( preg_match_all( '/\[(.*?)\]\s*TJ|<([0-9A-Fa-f]+)>\s*Tj/s', $t, $tj, PREG_SET_ORDER ) ) {
				foreach ( $tj as $x ) {
					preg_match_all( '/<([0-9A-Fa-f]{4})>/', '' !== $x[1] ? $x[1] : '<' . ( $x[2] ?? '' ) . '>', $hh );
					$riga = '';
					foreach ( $hh[1] as $h ) {
						$riga .= $map[ hexdec( $h ) ] ?? '';
					}
					$out[] = $riga;
				}
			}
		}
		return $out;
	}

	/** Testo dei comuni bloccati, come salvato (uno per riga o separati da virgola). */
	public static function bloccati_testo() {
		$v = get_option( self::BLOCCATI, null );
		return null === $v ? self::BLOCCATI_DEF : (string) $v;
	}

	/** Comuni bloccati: nome normalizzato => true. */
	public static function bloccati() {
		static $b = null;
		if ( null === $b ) {
			$b = array();
			foreach ( preg_split( '/[,\n]+/', self::bloccati_testo() ) as $c ) {
				$k = self::nome_comune( $c );
				if ( '' !== $k ) {
					$b[ $k ] = true;
				}
			}
		}
		return $b;
	}

	/** Nome di comune confrontabile: minuscolo, senza accenti, apostrofi e doppi spazi ("Donorì" = "Donori'"). */
	public static function nome_comune( $n ) {
		$n = strtolower( remove_accents( (string) $n ) );
		$n = preg_replace( '/[^a-z ]+/', ' ', $n );
		return trim( preg_replace( '/\s+/', ' ', $n ) );
	}

	/**
	 * Controllo dell'indirizzo sullo stradario GLS (CheckAddress), con cache di un giorno.
	 * Restituisce array( esito: ok|comune|indirizzo, msg, sugg: indirizzi o località proposti da GLS ).
	 */
	/**
	 * Divide "via e civico" dal resto (scala, interno, piano, c/o…): a GLS va solo via e civico,
	 * il resto nelle note per il corriere. Es. "Via Sestio Calvino 55, Scala A interno 13".
	 */
	public static function dividi( $ind ) {
		$ind = trim( preg_replace( '/\s+/', ' ', (string) $ind ) );
		$civ = '\d+\s*[a-z]?(?:\s*\/\s*[a-z0-9]+)?';
		if ( preg_match( '/^(.*?' . $civ . ')\s*[,;]\s*(.*\pL.*)$/iu', $ind, $m )
			|| preg_match( '/^(.*' . $civ . ')\s*[,;\-]?\s+((?:scala|sc\.|int\.|interno|piano|p\.|pal\.|palazzina|edificio|ed\.|lotto|isolato|torre|blocco|c\/o|presso|citofono|cit\.|campanello)(?:\b|\s).*)$/iu', $ind, $m ) ) {
			return array( trim( $m[1], ' ,;-' ), trim( $m[2], ' ,;-' ) );
		}
		return array( $ind, '' );
	}

	/**
	 * Provincia del comune dallo stradario GLS (elenco ufficiale di comuni e frazioni con CAP).
	 * Vale solo se GLS risponde con lo stesso CAP. Cache 60 giorni. '' se non si sa; null se oggi non si chiede più (limite).
	 */
	public static function provincia_da_comune( $loc, $cap ) {
		$loc = trim( (string) $loc );
		$cap = preg_replace( '/\D/', '', (string) $cap );
		if ( '' === $loc || 5 !== strlen( $cap ) || ! self::attivo() ) {
			return '';
		}
		$k = 'ssfa_prov_' . md5( strtolower( $loc ) . '|' . $cap );
		$v = get_transient( $k );
		if ( false !== $v ) {
			return 'x' === $v ? '' : $v;
		}
		static $chieste = 0;
		if ( ++$chieste > 15 ) {
			return null; // le altre al prossimo caricamento
		}
		$c = self::cred();
		$r = wp_remote_post( 'https://checkaddress.gls-italy.com/wsCheckAddress.asmx/CheckAddress', array( 'timeout' => 20, 'body' => array( 'SedeGls' => $c['sede'], 'CodiceClienteGls' => $c['cliente'], 'PasswordClienteGls' => $c['pass'], 'SiglaProvincia' => '', 'Cap' => $cap, 'Localita' => $loc, 'Indirizzo' => '' ) ) );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return '';
		}
		$sig = array();
		if ( preg_match_all( '/<Address>(.*?)<\/Address>/s', (string) wp_remote_retrieve_body( $r ), $m ) ) {
			foreach ( $m[1] as $a ) {
				if ( preg_match( '/<Cap>(\d{5})<\/Cap>/', $a, $cc ) && $cc[1] === $cap && preg_match( '/<SiglaProvincia>([A-Z]{2})<\/SiglaProvincia>/', $a, $sp ) ) {
					$sig[ $sp[1] ] = true;
				}
			}
		}
		$v = 1 === count( $sig ) ? array_key_first( $sig ) : '';
		set_transient( $k, '' === $v ? 'x' : $v, 60 * DAY_IN_SECONDS );
		return $v;
	}

	public static function verifica( $d ) {
		$d['indirizzo'] = self::dividi( $d['indirizzo'] ?? '' )[0];
		$c    = self::cred();
		$dati = array(
			'SedeGls'            => $c['sede'],
			'CodiceClienteGls'   => $c['cliente'],
			'PasswordClienteGls' => $c['pass'],
			'SiglaProvincia'     => strtoupper( (string) ( $d['provincia'] ?? '' ) ),
			'Cap'                => (string) ( $d['cap'] ?? '' ),
			'Localita'           => (string) ( $d['localita'] ?? '' ),
			'Indirizzo'          => (string) ( $d['indirizzo'] ?? '' ),
		);
		$k = 'ssfa_glsck3_' . md5( wp_json_encode( array_slice( $dati, 3 ) ) );
		$v = get_transient( $k );
		if ( is_array( $v ) ) {
			return $v;
		}
		$r = wp_remote_post( 'https://checkaddress.gls-italy.com/wsCheckAddress.asmx/CheckAddress', array( 'timeout' => 30, 'body' => $dati ) );
		$b = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_body( $r );
		$x = new DOMDocument();
		if ( '' === $b || ! @$x->loadXML( $b, LIBXML_NONET ) ) { // phpcs:ignore
			return array( 'esito' => 'ok', 'msg' => '', 'sugg' => array(), 'dis' => false, 'ztl' => false );
		}
		$msg  = self::testo( $x->documentElement, 'Esito' );
		// Pallini come in Sell&Send: località disagiata (rosso) e ZTL (arancione), dal primo indirizzo trovato.
		$primo = $x->getElementsByTagName( 'Address' )->item( 0 );
		$dis   = $primo && 'SI' === strtoupper( self::testo( $primo, 'LocalitaDisagiata' ) );
		$ztl   = $primo && 'SI' === strtoupper( self::testo( $primo, 'ZTL' ) );
		$sugg = array();
		$esito = 'ok';
		if ( preg_match( '/comune non identificat|localit. non/i', $msg ) ) {
			$esito = 'comune';
		} elseif ( preg_match( '/indirizzo non identificat/i', $msg ) ) {
			$esito = 'indirizzo';
		}
		foreach ( $x->getElementsByTagName( 'Address' ) as $a ) {
			if ( 'indirizzo' === $esito ) {
				$i = self::testo( $a, 'Indirizzo' );
			} else {
				$i = trim( self::testo( $a, 'Comune' ) . ' ' . self::testo( $a, 'Frazione' ) ) . ' (' . self::testo( $a, 'SiglaProvincia' ) . ') ' . self::testo( $a, 'Cap' );
				// Solo le località della stessa provincia: le altre non c'entrano.
				if ( strtoupper( self::testo( $a, 'SiglaProvincia' ) ) !== $dati['SiglaProvincia'] ) {
					continue;
				}
			}
			if ( '' !== trim( $i ) ) {
				$sugg[] = $i;
			}
		}
		$sugg = array_values( array_unique( $sugg ) );
		if ( 'indirizzo' === $esito ) {
			// Prima le vie con più parole in comune con quella scritta dal cliente ("XV Traversa" → "Via Traversa Xv").
			$parole = fn( $t ) => array_diff( preg_split( '/[^a-z0-9]+/', strtolower( remove_accents( $t ) ), -1, PREG_SPLIT_NO_EMPTY ), array( 'via', 'viale', 'piazza', 'n', 'nr', 'snc', 'v', 'p', 'za' ) );
			$mie    = array_filter( $parole( $dati['Indirizzo'] ), fn( $w ) => ! ctype_digit( $w ) );
			$punti  = array();
			foreach ( $sugg as $g ) {
				similar_text( strtolower( $g ), strtolower( $dati['Indirizzo'] ), $pc );
				$punti[ $g ] = count( array_intersect( $parole( $g ), $mie ) ) * 100 + $pc;
			}
			usort( $sugg, fn( $a, $b ) => $punti[ $b ] <=> $punti[ $a ] );
		}
		$v = array( 'esito' => $esito, 'msg' => $msg, 'sugg' => array_slice( $sugg, 0, 10 ), 'dis' => 'ok' === $esito && $dis, 'ztl' => 'ok' === $esito && $ztl );
		set_transient( $k, $v, DAY_IN_SECONDS );
		return $v;
	}

	/** Spedizioni rifiutate da GLS (etichetta "ERRORE"), da correggere o mandare con SDA. */
	/** Indirizzo corretto e provato su GLS per la spedizione $id (array vuoto se non c'è). */
	public static function corretto( $id ) {
		return (array) ( ( (array) get_option( self::CORR, array() ) )[ (int) $id ] ?? array() );
	}

	/** Toglie gli indirizzi corretti delle spedizioni $ids (etichetta fatta, o di nuovo da sistemare). */
	private static function togli_corretti( $ids ) {
		$c = (array) get_option( self::CORR, array() );
		$n = count( $c );
		foreach ( (array) $ids as $i ) {
			unset( $c[ (int) $i ] );
		}
		if ( count( $c ) !== $n ) {
			update_option( self::CORR, $c, false );
		}
	}

	public static function da_sistemare() {
		$f = (array) get_option( self::FIX, array() );
		// Le vecchie etichette di errore salvate come buone (numero senza sigla sede) passano qui.
		$tutte = (array) get_option( self::OPZ, array() );
		$cambia = false;
		foreach ( $tutte as $t => $x ) {
			if ( ! preg_match( '/^[A-Z]{2}\d+$/', (string) $t ) ) {
				if ( ! empty( $x['so'] ) && ! isset( $f[ (int) $x['so'] ] ) ) {
					$f[ (int) $x['so'] ] = array( 'rif' => $x['rif'], 'nome' => $x['nome'], 'loc' => $x['loc'], 'motivo' => 'indirizzo non trovato nello stradario GLS', 'data' => $x['data'] );
				}
				foreach ( (array) $x['pdf'] as $pf ) {
					wp_delete_file( self::cartella() . '/' . basename( $pf ) );
				}
				unset( $tutte[ $t ] );
				$cambia = true;
			}
		}
		if ( $cambia ) {
			update_option( self::OPZ, $tutte, false );
			update_option( self::FIX, $f, false );
		}
		$limite = gmdate( 'Y-m-d', time() - 14 * DAY_IN_SECONDS );
		return array_filter( $f, fn( $x ) => ( $x['data'] ?? '' ) >= $limite );
	}

	/* ---------- Tariffa del contratto e bordero (allegato fattura) ---------- */

	const TARIFFA = 'ssfa_gls_tariffa';
	const BORDERO = 'ssfa_gls_bordero';

	/** Tariffa salvata nel database (non nel codice): fino3, fino5, kg oltre 5, ZTL, carburante %. */
	public static function tariffa() {
		return wp_parse_args( (array) get_option( self::TARIFFA, array() ), array( 'f3' => 0, 'f5' => 0, 'kg' => 0, 'ztl' => 0, 'carb' => 0 ) );
	}

	/** Nolo GLS di un collo (tariffe della scheda ⚙️ Corrieri). */
	public static function nolo( $peso ) {
		return SSFA_Etichette::nolo( 'gls', $peso );
	}

	/** Costo GLS stimato (noli + supplementi). */
	public static function costo( $peso_collo, $colli = 1, $ztl = false ) {
		return SSFA_Etichette::costo( 'gls', $peso_collo, $colli, array( 'ztl' => $ztl ) );
	}

	/** Legge il PDF "Dettaglio spedizioni" GLS con Ghostscript (testo impaginato) e ne estrae le righe. */
	private static function leggi_bordero( $pdf ) {
		$g = array();
		exec( 'command -v gs 2>/dev/null', $g ); // phpcs:ignore
		if ( ! preg_match( '#^/[\w./-]+$#', (string) ( $g[0] ?? '' ) ) ) {
			return new WP_Error( 'ssfa_gls', 'Sul server manca Ghostscript per leggere il PDF.' );
		}
		$o = array();
		exec( escapeshellarg( $g[0] ) . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=txtwrite -o - ' . escapeshellarg( $pdf ) . ' 2>/dev/null', $o ); // phpcs:ignore
		$num   = fn( $t ) => (float) str_replace( array( '.', ',' ), array( '', '.' ), $t );
		$col   = array();
		$righe = array();
		$per   = '';
		$tot   = array();
		foreach ( $o as $l ) {
			if ( preg_match( '/periodo dal (\d\d\/\d\d\/\d{4}) al (\d\d\/\d\d\/\d{4})/', $l, $m ) ) {
				$per = $m[1] . ' – ' . $m[2];
			}
			if ( false !== strpos( $l, 'Supp. ZTL' ) ) {
				foreach ( array( 'Nolo', 'Dir.C/Assegno', 'Dir.Assicurativo', 'Varie', 'Supp. ZTL', 'Dir.Fisso' ) as $h ) {
					$pos = strpos( $l, $h );
					if ( false !== $pos ) {
						$col[ $h ] = $pos + strlen( $h );
					}
				}
				continue;
			}
			if ( preg_match( '/^\s*(NOLI|SUPPLEMENTO ZTL|SUPPLEMENTO CARBURANTE|SERVIZI AGGIUNTIVI|TOTALE \(escluso IVA\))\s.*?([\d.]+,\d\d)\s*$/', $l, $m ) ) {
				$tot[ $m[1] ] = $num( $m[2] );
				continue;
			}
			if ( preg_match( '/^\s*Serviz\.Agg\.\s+(\S+)\s+\d\d\/\d\d\/\d{4}\s+([A-Z]{2}\d{9})\b.*?([\d.]+,\d\d)\s*$/', $l, $m ) ) {
				$righe[ $m[2] ]['serv'][] = array( $m[1], $num( $m[3] ) );
				continue;
			}
			if ( ! preg_match( '/^\s*(Partenza|Addebito|Ritorno|Reso|Giacenza)\s+(\S+)\s+(\d\d\/\d\d\/\d{4})\s+([A-Z]{2}\d{9})\s+(\S+)\s+(.*)$/', $l, $m ) ) {
				continue;
			}
			// Colli, peso, nolo: i primi tre numeri dopo la località; gli altri importi per colonna.
			preg_match_all( '/(?<=\s)(\d+(?:,\d+)?)(?=\s|$)/', $l, $nn, PREG_OFFSET_CAPTURE );
			$v = array();
			foreach ( $nn[1] as $x ) {
				if ( $x[1] > strpos( $l, $m[4] ) + 25 ) {
					$v[] = $x;
				}
			}
			if ( count( $v ) < 3 ) {
				continue;
			}
			$r = array(
				'tipo'  => $m[1],
				'serv'  => array(),
				'data'  => $m[3],
				'bda'   => $m[5],
				'colli' => (int) $v[ count( $v ) >= 3 ? 0 : 0 ][0],
				'peso'  => 0,
				'nolo'  => 0,
				'ztl'   => 0,
				'altro' => 0,
				'loc'   => '',
			);
			// Dall'ultimo indietro: gli importi oltre la colonna Nolo sono supplementi.
			$fine_nolo = $col['Nolo'] ?? 0;
			$base      = array();
			foreach ( $v as $x ) {
				$end = $x[1] + strlen( $x[0] );
				if ( $fine_nolo && $end > $fine_nolo + 3 ) {
					$z = isset( $col['Supp. ZTL'] ) && abs( $end - $col['Supp. ZTL'] ) <= 4;
					$r[ $z ? 'ztl' : 'altro' ] += $num( $x[0] );
				} else {
					$base[] = $x[0];
				}
			}
			if ( count( $base ) >= 3 ) {
				$b          = array_slice( $base, -3 );
				$r['colli'] = (int) $b[0];
				$r['peso']  = $num( $b[1] );
				$r['nolo']  = $num( $b[2] );
			}
			$righe[ $m[4] ] = array_merge( $righe[ $m[4] ] ?? array(), $r, array( 'serv' => $righe[ $m[4] ]['serv'] ?? array() ) );
		}
		if ( ! $righe ) {
			return new WP_Error( 'ssfa_gls', 'Nessuna spedizione trovata: è l\'allegato "Dettaglio spedizioni" della fattura GLS?' );
		}
		return array( 'periodo' => $per, 'righe' => $righe, 'totali' => $tot, 'caricato' => current_time( 'Y-m-d H:i' ) );
	}

	/** Carica il PDF del bordero (form nella scheda Affidate). */
	public static function carica_bordero() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_gls_bordero' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$torna = admin_url( 'admin.php?page=ssfa-etichette&vista=affidate' );
		if ( isset( $_POST['tariffa'] ) ) {
			$t = array();
			foreach ( array( 'f3', 'f5', 'kg', 'ztl', 'carb' ) as $k ) {
				$t[ $k ] = round( max( 0, (float) str_replace( ',', '.', (string) wp_unslash( $_POST['tariffa'][ $k ] ?? 0 ) ) ), 2 ); // phpcs:ignore
			}
			update_option( self::TARIFFA, $t, false );
			wp_safe_redirect( $torna . '&bordero=tariffa#ssfa-bordero' );
			exit;
		}
		$f = $_FILES['pdf'] ?? null; // phpcs:ignore
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) || 0 !== strpos( (string) file_get_contents( $f['tmp_name'], false, null, 0, 5 ), '%PDF' ) ) { // phpcs:ignore
			wp_safe_redirect( $torna . '&bordero=errore#ssfa-bordero' );
			exit;
		}
		$b = self::leggi_bordero( $f['tmp_name'] );
		if ( is_wp_error( $b ) ) {
			set_transient( 'ssfa_bordero_err_' . get_current_user_id(), $b->get_error_message(), 300 );
			wp_safe_redirect( $torna . '&bordero=errore#ssfa-bordero' );
			exit;
		}
		$tutti = (array) get_option( self::BORDERO, array() );
		$k     = preg_match( '/(\d\d)\/(\d\d)\/(\d{4})/', $b['periodo'], $m ) ? $m[3] . '-' . $m[2] : current_time( 'Y-m' );
		$tutti[ $k ] = $b;
		krsort( $tutti );
		update_option( self::BORDERO, array_slice( $tutti, 0, 13, true ), false ); // 13 mesi
		wp_safe_redirect( $torna . '&bordero=' . rawurlencode( $k ) . '#ssfa-bordero' );
		exit;
	}

	/** Spiegazione di una riga fuori tariffa: cerca un supplemento del contratto con lo stesso importo. */
	private static function spiega( $r, $dif ) {
		$cerca = 'Partenza' !== $r['tipo'] ? $r['nolo'] : ( null !== $dif ? round( $dif, 2 ) : 0 );
		foreach ( (array) ( SSFA_Etichette::corrieri()['gls']['supp'] ?? array() ) as $su ) {
			if ( 'eur' === ( $su['tipo'] ?? '' ) && $cerca > 0 && abs( (float) $su['valore'] - $cerca ) < 0.01 ) {
				return 'probabile "' . $su['nome'] . '" (' . number_format_i18n( (float) $su['valore'], 2 ) . ' € da contratto)';
			}
		}
		if ( 'Partenza' !== $r['tipo'] ) {
			return 'addebito separato (es. reso o giacenza)';
		}
		return $r['altro'] > 0 ? 'altri addebiti ' . number_format_i18n( $r['altro'], 2 ) . ' €' : 'nolo diverso dalla tariffa: chiedi alla sede GLS';
	}

	/** Riquadro "Controllo bordero GLS" nella scheda Affidate. */
	public static function bordero_sezione() {
		$tutti = (array) get_option( self::BORDERO, array() );
		$t     = self::tariffa();
		$mese  = sanitize_text_field( wp_unslash( $_GET['mese'] ?? '' ) ); // phpcs:ignore
		$mese  = isset( $tutti[ $mese ] ) ? $mese : (string) array_key_first( $tutti );
		echo '<h2 id="ssfa-bordero" style="margin-top:28px">📑 Controllo bordero GLS</h2><p class="ssfa-sotto">Carica ogni mese l\'allegato <strong>Dettaglio spedizioni</strong> della fattura GLS (PDF): ogni riga viene confrontata con la tariffa del contratto e quelle fuori prezzo vengono segnalate.</p>';
		$err = get_transient( 'ssfa_bordero_err_' . get_current_user_id() );
		if ( 'errore' === ( $_GET['bordero'] ?? '' ) ) { // phpcs:ignore
			echo '<div class="notice notice-error inline"><p>' . esc_html( $err ?: 'File non valido: serve il PDF dell\'allegato GLS.' ) . '</p></div>';
		}
		printf(
			'<form method="post" action="%1$s" enctype="multipart/form-data" class="ssfa-barra"><input type="hidden" name="action" value="ssfa_gls_bordero">%2$s<input type="file" name="pdf" accept="application/pdf" required><button class="button button-primary">📑 Carica bordero</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'ssfa_gls_bordero', '_wpnonce', true, false ) // phpcs:ignore
		);
		echo '<p class="ssfa-sotto">Le tariffe per il confronto si impostano nella scheda <a href="' . esc_url( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri' ) ) . '">⚙️ Corrieri</a>.</p>';
		if ( ! $tutti ) {
			echo '<p class="ssfa-sotto">Nessun bordero caricato.</p>';
			return;
		}
		echo '<p>';
		foreach ( $tutti as $k => $b ) {
			printf( '<a class="ssfa-chip%s" href="%s" style="margin-right:6px">%s</a>', $k === $mese ? ' on' : '', esc_url( admin_url( 'admin.php?page=ssfa-etichette&vista=affidate&mese=' . rawurlencode( $k ) ) . '#ssfa-bordero' ), esc_html( wp_date( 'F Y', strtotime( $k . '-01' ) ) ) );
		}
		echo '</p>';
		$b     = $tutti[ $mese ];
		$fuori = array();
		$n     = 0;
		$noli  = 0;
		$ztl   = 0;
		foreach ( $b['righe'] as $trk => $r ) {
			if ( empty( $r['tipo'] ) ) {
				continue;
			}
			++$n;
			$noli += $r['nolo'];
			$ztl  += $r['ztl'];
			$att   = 'Partenza' === $r['tipo'] ? self::nolo( $r['colli'] > 1 ? $r['peso'] / $r['colli'] : $r['peso'] ) : null;
			$att   = null === $att ? null : $att * max( 1, $r['colli'] );
			if ( 'Partenza' !== $r['tipo'] || ( null !== $att && abs( $att - $r['nolo'] ) > 0.01 ) || $r['altro'] > 0 ) {
				$fuori[ $trk ] = $r + array( 'atteso' => $att );
			}
		}
		$tot = $b['totali'];
		printf(
			'<div class="ssfa-kpi"><div class="ssfa-box"><div class="t">Periodo</div><div class="v" style="font-size:16px">%s</div><div class="n">caricato il %s</div></div><div class="ssfa-box"><div class="t">Spedizioni</div><div class="v">%d</div><div class="n">noli %s €</div></div><div class="ssfa-box"><div class="t">Totale fattura</div><div class="v">%s €</div><div class="n">media %s € a spedizione</div></div><div class="ssfa-box" style="border-top:3px solid %s"><div class="t">Fuori tariffa</div><div class="v" style="color:%s">%d</div><div class="n">ZTL %s € · carburante %s €</div></div></div>',
			esc_html( $b['periodo'] ),
			esc_html( $b['caricato'] ),
			$n,
			esc_html( number_format_i18n( $tot['NOLI'] ?? $noli, 2 ) ),
			esc_html( number_format_i18n( $tot['TOTALE (escluso IVA)'] ?? 0, 2 ) ),
			esc_html( $n ? number_format_i18n( ( $tot['TOTALE (escluso IVA)'] ?? 0 ) / $n, 2 ) : '—' ),
			$fuori ? '#d63638' : '#00a32a',
			$fuori ? '#d63638' : '#00a32a',
			count( $fuori ),
			esc_html( number_format_i18n( $tot['SUPPLEMENTO ZTL'] ?? $ztl, 2 ) ),
			esc_html( number_format_i18n( $tot['SUPPLEMENTO CARBURANTE'] ?? 0, 2 ) )
		);
		if ( null === self::nolo( 1 ) ) {
			echo '<p class="ssfa-sotto">Imposta le tariffe GLS nella scheda ⚙️ Corrieri per il confronto riga per riga.</p>';
		}
		if ( $fuori ) {
			$tel = (array) get_option( SSFA_Etichette::TEL, array() );
			echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Spedizione</th><th>Tipo</th><th>Data</th><th>Ordine</th><th class="num">Peso</th><th class="num">Nolo</th><th class="num">Da tariffa</th><th class="num">Differenza</th><th>Note</th></tr></thead><tbody>';
			foreach ( $fuori as $trk => $r ) {
				$dif = null === $r['atteso'] ? null : $r['nolo'] - $r['atteso'];
				printf(
					'<tr><td><a href="%s" target="_blank">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td class="num">%s</td><td class="num">%s €</td><td class="num">%s</td><td class="num" style="%s">%s</td><td><small>%s</small></td></tr>',
					esc_url( SSFA_Spedizioni::link( $trk, 'GLS' ) ),
					esc_html( $trk ),
					esc_html( $r['tipo'] ),
					esc_html( $r['data'] ),
					esc_html( $tel[ $trk ]['rif'] ?? $r['bda'] ),
					esc_html( number_format_i18n( $r['peso'], 2 ) ),
					esc_html( number_format_i18n( $r['nolo'], 2 ) ),
					null === $r['atteso'] ? '—' : esc_html( number_format_i18n( $r['atteso'], 2 ) . ' €' ),
					null !== $dif && $dif > 0.01 ? 'color:#d63638;font-weight:600' : '',
					null === $dif ? '—' : esc_html( ( $dif > 0 ? '+' : '' ) . number_format_i18n( $dif, 2 ) . ' €' ),
					esc_html( self::spiega( $r, $dif ) )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="ssfa-sotto">✅ Tutte le righe corrispondono alla tariffa.</p>';
		}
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
			foreach ( (array) ( $x['extra'] ?? array() ) as $e ) {
				$m[ (int) $e['so'] ] = $trk . ' (unita)';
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
		list( $via, $extra ) = self::dividi( $d['indirizzo'] ?? '' );
		// Bda (n° documento, max 11) unico: id spedireonline, con suffisso se si rifà dopo una cancellazione.
		// Etichetta manuale (id 0): Bda "M" + contatore, così non si confonde con le spedizioni di spedireonline.
		if ( (int) $s['id'] ) {
			$n = (int) get_option( 'ssfa_gls_bda_' . (int) $s['id'], 0 );
			update_option( 'ssfa_gls_bda_' . (int) $s['id'], $n + 1, false );
			$bda = substr( (string) (int) $s['id'] . ( $n ? 'R' . $n : '' ), 0, 11 );
		} else {
			$bda = 'M' . ( (int) get_option( self::CONT, 1000 ) + 1 );
		}
		// Note sotto l'indirizzo (le legge l'autista, max 40): telefono, aggiunte all'indirizzo (scala, piano…), ordine se ci sta.
		$nota = trim( ( '' !== $tel ? 'tel:' . $tel : '' ) . ' ' . $extra );
		$nota = mb_substr( $nota, 0, 40 );
		if ( mb_strlen( trim( $nota . ' Ord. ' . $rif ) ) <= 40 ) {
			$nota = trim( $nota . ' Ord. ' . $rif );
		}
		$xml = '<Info>' . self::login() . '<AddParcelResult>S</AddParcelResult>';
		for ( $i = 0; $i < $colli; $i++ ) {
			$xml .= '<Parcel>'
				. '<CodiceContrattoGls>' . self::x( $c['contratto'] ) . '</CodiceContrattoGls>'
				. '<RagioneSociale>' . self::x( $d['ragioneSociale'] ?? '', 35 ) . '</RagioneSociale>'
				. '<Indirizzo>' . self::x( $via, 35 ) . '</Indirizzo>'
				. '<Localita>' . self::x( $d['localita'] ?? '', 30 ) . '</Localita>'
				. '<Zipcode>' . self::x( $d['cap'] ?? '', 5 ) . '</Zipcode>'
				. '<Provincia>' . self::x( strtoupper( (string) ( $d['provincia'] ?? '' ) ), 2 ) . '</Provincia>'
				. '<Bda>' . self::x( $bda ) . '</Bda>'
				. '<Colli>1</Colli>'
				. '<PesoReale>' . number_format( $per, 1, ',', '' ) . '</PesoReale>'
				. ( ! empty( $s['contrassegno'] ) && 0 === $i ? '<ImportoContrassegno>' . number_format( (float) $s['contrassegno'], 2, ',', '' ) . '</ImportoContrassegno><ModalitaIncasso>CONT</ModalitaIncasso>' : '' )
				. '<NoteSpedizione>' . self::x( $nota, 40 ) . '</NoteSpedizione>'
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
			$sigla = strtoupper( self::testo( $p, 'SiglaMittente' ) );
			if ( ! preg_match( '/^[A-Z]{2}$/', $sigla ) || ! ctype_digit( $num ) ) {
				// Etichetta "ERRORE": GLS non trova l'indirizzo nello stradario, non è una spedizione valida.
				return new WP_Error( 'ssfa_gls_stradario', '' !== $note ? $note : 'indirizzo non trovato nello stradario GLS' );
			}
			$trk = $sigla . $num;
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
			'prod'   => (string) ( $s['prodotto'] ?? $s['contenuto'] ?? '' ),
			'ind'    => (string) ( $d['indirizzo'] ?? '' ),
			'wc'     => (int) ( $s['sito'] ?? 0 ), // ordine del sito: alla trasmissione diventa Completato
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
			if ( ! empty( $s['ind_ordine'] ) ) {
				$tt[ $trk ]['ind_ordine'] = (string) $s['ind_ordine']; // indirizzo corretto per GLS: l'originale dell'ordine
			}
			update_option( SSFA_Etichette::TEL, $tt, false );
		}
		return array( $trk, $avviso );
	}

	/** Salva i dati di un'etichetta annullata: l'ordine torna in Crea anche se spedireonline non lo elenca più. */
	public static function ricorda_annullata( $t, $x ) {
		if ( empty( $x['rif'] ) ) {
			return;
		}
		$tt   = (array) get_option( SSFA_Etichette::TEL, array() );
		$tel  = (array) ( $tt[ $t ] ?? array() );
		$ann  = (array) get_option( SSFA_Etichette::ANN, array() );
		$loc  = (string) ( $x['loc'] ?? '' );
		$dati = array(
			'nome'  => (string) ( $tel['nome'] ?? $x['nome'] ?? '' ),
			'ind'   => (string) ( $tel['ind'] ?? $x['ind'] ?? '' ),
			'cap'   => (string) ( $tel['cap'] ?? '' ),
			'loc'   => (string) ( $tel['loc'] ?? preg_replace( '/\s*\(.*$/', '', $loc ) ),
			'prov'  => (string) ( $tel['prov'] ?? ( preg_match( '/\(([A-Z]{2})\)/', $loc, $m ) ? $m[1] : '' ) ),
			'tel'   => (string) ( $tel['tel'] ?? '' ),
			'email' => (string) ( $tel['email'] ?? '' ),
			'data'  => current_time( 'Y-m-d' ),
			'ora'   => current_time( 'Y-m-d\TH:i:s' ),
		);
		$ext = (array) ( $x['extra'] ?? array() );
		// Spedizione unita: ogni ordine torna per conto suo (il peso si ricalcola dai prodotti).
		$ann[ (string) $x['rif'] ] = $dati + array( 'colli' => (int) ( $x['colli'] ?? 1 ), 'peso' => $ext ? 0 : (float) ( $x['peso'] ?? 0 ), 'prod' => $ext ? '' : (string) ( $x['prod'] ?? '' ), 'sito' => (int) ( $x['wc'] ?? 0 ), 'wc' => (int) ( $x['wc'] ?? 0 ) );
		foreach ( $ext as $e ) {
			$ann[ (string) $e['rif'] ] = $dati + array( 'colli' => 1, 'peso' => 0, 'prod' => '', 'sito' => (int) ( $e['wc'] ?? 0 ), 'wc' => (int) ( $e['wc'] ?? 0 ) );
		}
		update_option( SSFA_Etichette::ANN, $ann, false );
	}

	/** Numero GLS senza la sigla sede ("FW660322437" → "660322437"). */
	/**
	 * Tutte le spedizioni GLS chiuse del codice cliente negli ultimi $giorni (servizio ListSpedPeriod),
	 * anche quelle fatte fuori dal plugin: tracking => dati. Tenute 30 minuti. Le annullate non ci sono.
	 */
	public static function spedizioni_periodo( $giorni = 365 ) {
		$k = 'ssfa_gls_periodo_' . (int) $giorni;
		$c = get_transient( $k );
		if ( is_array( $c ) ) {
			return $c;
		}
		if ( ! self::attivo() ) {
			return array();
		}
		$cr = self::cred();
		$r  = self::soap(
			'ListSpedPeriod',
			array(
				'SedeGls'            => $cr['sede'],
				'CodiceClienteGls'   => $cr['cliente'],
				'PasswordClienteGls' => $cr['pass'],
				'DataInizio'         => wp_date( 'Ymd', time() - (int) $giorni * DAY_IN_SECONDS ),
				'DataFine'           => wp_date( 'Ymd', time() + DAY_IN_SECONDS ),
			),
			60
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( $r->getElementsByTagName( 'Parcel' ) as $p ) {
			$v   = function ( $n ) use ( $p ) {
				$e = $p->getElementsByTagName( $n );
				return $e->length ? trim( $e->item( 0 )->textContent ) : '';
			};
			$num = $v( 'NumSpedizione' );
			if ( '' === $num ) {
				continue;
			}
			$d                     = $v( 'Data' );
			$out[ $cr['sede'] . $num ] = array(
				'data'  => preg_match( '#(\d\d)/(\d\d)/(\d{4})#', $d, $m ) ? $m[3] . '-' . $m[2] . '-' . $m[1] : '',
				'rif'   => $v( 'RiferimentiCliente' ),
				'nome'  => $v( 'DenominazioneDestinatario' ),
				'loc'   => $v( 'CittaDestinatario' ),
				'prov'  => $v( 'ProvinciaDestinatario' ),
				'ind'   => $v( 'IndirizzoDestinatario' ),
				'colli' => (int) $v( 'TotaleColli' ),
				'peso'  => $v( 'PesoSpedizione' ),
			);
		}
		set_transient( $k, $out, 30 * MINUTE_IN_SECONDS );
		return $out;
	}

	private static function numero( $trk ) {
		return preg_replace( '/^[A-Z]{2}/', '', strtoupper( $trk ) );
	}

	/* ---------- Azioni (solo dai pulsanti) ---------- */

	/**
	 * Chiude la giornata (affida a GLS) delle spedizioni indicate e conferma gli ordini Amazon col tracking.
	 * Usata dal pulsante e dall'invio automatico serale. Restituisce array( n_affidate, messaggio ) o WP_Error.
	 */
	public static function chiudi( $trks ) {
		$tutte = (array) get_option( self::OPZ, array() );
		$xml = '<Info>' . self::login();
		foreach ( $trks as $t ) {
			$xml .= '<Parcel><NumeroDiSpedizioneGLSDaConfermare>' . self::x( self::numero( $t ) ) . '</NumeroDiSpedizioneGLSDaConfermare></Parcel>';
		}
		$xml .= '</Info>';
		$r    = self::soap( 'CloseWorkDayByShipmentNumber', array( '_xmlRequest' => $xml ), 120 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$e = self::errore( $r );
		if ( '' !== $e ) {
			return new WP_Error( 'ssfa_gls', 'Chiusura non riuscita: ' . $e );
		}
		$ok  = 0;
		$err = array();
		$amz = array();
		foreach ( $r->getElementsByTagName( 'Parcel' ) as $p ) {
			$num = self::testo( $p, 'NumeroDiSpedizioneGLSDaConfermare' );
			$es  = self::testo( $p, 'esito' );
			foreach ( $trks as $t ) {
				if ( self::numero( $t ) === $num ) {
					// "Già Chiusa in precedenza": chiusa altrove (Sell&Send, sede GLS), quindi affidata: si prosegue come OK.
					if ( 'OK' === strtoupper( $es ) || preg_match( '/gi.{0,2}\s*chius/iu', $es ) ) {
						$tutte[ $t ]['stato']  = 'chiusa';
						$tutte[ $t ]['chiusa'] = current_time( 'mysql', true );
						$amz[]                 = $t;
						++$ok;
					} else {
						$err[] = $t . ': ' . $es;
					}
				}
			}
		}
		// Conferma su Amazon con il tracking GLS (solo ordini Amazon ancora da spedire).
		$conf = 0;
		$noamz = array();
		foreach ( $amz as $t ) {
			$e = self::conferma_amazon( $t, $tutte );
			if ( 0 === strpos( $e, 'confermato' ) ) {
				++$conf;
			} elseif ( false !== strpos( $e, 'non riuscita' ) || false !== strpos( $e, 'non risponde' ) ) {
				$noamz[] = $t . ': ' . $e;
			}
			usleep( 500000 );
		}
		update_option( self::OPZ, $tutte, false );
		// Ordini del sito: Completato con nota al cliente e link al tracking (come faceva Sell&Send).
		$sito = 0;
		foreach ( $amz as $t ) {
			$wcs = array_merge( array( (int) ( $tutte[ $t ]['wc'] ?? 0 ) ), array_map( fn( $e ) => (int) ( $e['wc'] ?? 0 ), (array) ( $tutte[ $t ]['extra'] ?? array() ) ) );
			foreach ( array_filter( $wcs ) as $wid ) {
				$w = function_exists( 'wc_get_order' ) ? wc_get_order( $wid ) : null;
				if ( $w ) {
					self::tracking_ordine( $w, $t );
				}
				if ( $w && $w->has_status( array( 'processing', 'on-hold' ) ) ) {
					$w->add_order_note( 'Spedito con GLS, tracking ' . $t . ': ' . SSFA_Spedizioni::link( $t, 'GLS' ), 1 );
					$w->update_status( 'completed', 'Affidato a GLS (' . $t . ').' );
					++$sito;
				}
			}
		}
		$msg = sprintf( '%d spedizioni affidate a GLS (giornata chiusa), %d confermate su Amazon con il tracking.', $ok, $conf ) . ( $sito ? sprintf( ' %d ordini del sito segnati Completati con il tracking.', $sito ) : '' ) . ( $noamz ? ' Amazon: ' . implode( ' · ', $noamz ) . ' (riprova dalla pagina Affidate).' : '' ) . ( $err ? ' Problemi: ' . implode( ' · ', $err ) : '' );
		return array( $ok, $msg );
	}

	/* ---------- Invio automatico serale (opzione nella scheda ⚙️ Corrieri) ---------- */

	const AUTO = 'ssfa_auto';

	public static function auto() {
		return wp_parse_args( (array) get_option( self::AUTO, array() ), array( 'gls_sera' => 0, 'sda_sera' => 0, 'ora' => '19:00', 'anche_non_stampate' => 0 ) );
	}

	/** Pianifica (o toglie) il giro serale all'ora scelta, nel fuso del sito. */
	public static function pianifica_sera() {
		$a  = self::auto();
		$ev = wp_get_scheduled_event( 'ssfa_cron_gls_sera' );
		if ( empty( $a['gls_sera'] ) && empty( $a['sda_sera'] ) ) {
			if ( $ev ) {
				wp_clear_scheduled_hook( 'ssfa_cron_gls_sera' );
			}
			return;
		}
		$t = ( new DateTime( 'today ' . $a['ora'], wp_timezone() ) )->getTimestamp();
		if ( $t < time() + 60 ) {
			$t += DAY_IN_SECONDS;
		}
		if ( $ev && 'daily' === $ev->schedule && abs( ( $ev->timestamp - $t ) % DAY_IN_SECONDS ) < 120 ) {
			return;
		}
		wp_clear_scheduled_hook( 'ssfa_cron_gls_sera' );
		wp_schedule_event( $t, 'daily', 'ssfa_cron_gls_sera' );
	}

	/** Giro serale: trasmette a GLS le etichette rimaste aperte (di norma solo quelle stampate). */
	public static function giro_sera() {
		$a = self::auto();
		if ( empty( $a['gls_sera'] ) || ! self::attivo() ) {
			return;
		}
		$trks = array();
		foreach ( self::elenco() as $t => $x ) {
			if ( 'aperta' === $x['stato'] && ( ! empty( $x['stampata'] ) || ! empty( $a['anche_non_stampate'] ) ) ) {
				$trks[] = $t;
			}
		}
		$non = count( array_filter( self::elenco(), fn( $x ) => 'aperta' === $x['stato'] && empty( $x['stampata'] ) ) );
		if ( ! $trks && ! $non ) {
			return;
		}
		$r   = $trks ? self::chiudi( $trks ) : array( 0, 'Nessuna etichetta stampata da trasmettere.' );
		$msg = is_wp_error( $r ) ? '❌ ' . $r->get_error_message() : $r[1];
		if ( $non && empty( $a['anche_non_stampate'] ) ) {
			$msg .= "\n\nAttenzione: " . $non . ' etichette GLS create ma non stampate sono rimaste aperte (non trasmesse).';
		}
		update_option( 'ssfa_auto_ultimo', array( 'data' => current_time( 'mysql' ), 'msg' => $msg ), false );
		$to = (string) ( ssfa_settings()['alert_email'] ?? '' );
		if ( '' !== trim( $to ) ) {
			wp_mail( $to, '[' . get_bloginfo( 'name' ) . '] Invio automatico GLS della sera', $msg . "\n\n" . admin_url( 'admin.php?page=ssfa-etichette&vista=affidate' ) );
		}
	}

	public static function ajax() {
		check_ajax_referer( 'ssfa_etichette' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::attivo() ) {
			wp_send_json_error( 'Permesso negato o credenziali GLS mancanti.' );
		}
		$op = sanitize_key( $_POST['op'] ?? '' );
		if ( 'svincolo' === $op ) {
			self::svincolo();
		}
		if ( 'flex' === $op ) {
			// Link FlexDelivery dall'email GLS (incollata intera o solo il link): vale solo per la sua spedizione.
			$trk = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_POST['trk'] ?? '' ) ) );
			$txt = html_entity_decode( wp_unslash( (string) ( $_POST['testo'] ?? '' ) ) ); // phpcs:ignore
			if ( ! preg_match( '#https://www\.gls-italy\.com/flexdelivery\?[^\s"<>]+#i', $txt, $m ) ) {
				wp_send_json_error( 'Nel testo non c\'è il link FlexDelivery di GLS (https://www.gls-italy.com/flexdelivery?…).' );
			}
			$url = $m[0];
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			if ( strtoupper( ( $q['loc'] ?? '' ) . ( $q['num'] ?? '' ) ) !== $trk || empty( $q['tkn'] ) ) {
				wp_send_json_error( 'Il link è di un\'altra spedizione (' . sanitize_text_field( ( $q['loc'] ?? '' ) . ' ' . ( $q['num'] ?? '' ) ) . ').' );
			}
			$url        = 'https://www.gls-italy.com/flexdelivery?' . http_build_query( array( 'loc' => $q['loc'], 'num' => $q['num'], 'tkn' => $q['tkn'], 'post' => 'ok' ) );
			$fl         = (array) get_option( 'ssfa_gls_flex', array() );
			$fl[ $trk ] = array( 'url' => $url, 'data' => current_time( 'Y-m-d' ) );
			update_option( 'ssfa_gls_flex', array_slice( $fl, -100, null, true ), false );
			wp_send_json_success( $url );
		}
		$tutte = (array) get_option( self::OPZ, array() );
		$trks  = array_values( array_filter( array_map( fn( $t ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $t ) ), (array) ( $_POST['trk'] ?? array() ) ) ) );
		if ( 'genera' === $op ) {
			self::genera();
		}
		if ( 'rif' === $op ) {
			// Solo il riferimento di un'etichetta manuale (es. cambio di un ordine vecchio): l'etichetta su GLS resta la stessa.
			$t   = $trks[0] ?? '';
			$rif = sanitize_text_field( wp_unslash( (string) ( $_POST['rif'] ?? '' ) ) );
			if ( ! isset( $tutte[ $t ] ) || 1 !== (int) ( $tutte[ $t ]['man'] ?? 0 ) || '' === $rif ) {
				wp_send_json_error( '' === $rif ? 'Scrivi il riferimento.' : 'Etichetta manuale non trovata: ricarica la pagina.' );
			}
			$tutte[ $t ]['rif']      = $rif;
			$tutte[ $t ]['m']['rif'] = $rif;
			update_option( self::OPZ, $tutte, false );
			$tt = (array) get_option( SSFA_Etichette::TEL, array() );
			if ( isset( $tt[ $t ] ) ) {
				$tt[ $t ]['rif'] = $rif;
				update_option( SSFA_Etichette::TEL, $tt, false );
			}
			wp_send_json_success( 'Riferimento di ' . $t . ' ora: ' . $rif . '. L\'etichetta resta la stessa.' );
		}
		if ( 'manuale' === $op ) {
			self::manuale();
		}
		if ( 'prova' === $op ) {
			// Solo verifica sullo stradario GLS: non crea nulla.
			$d = array();
			foreach ( array( 'indirizzo', 'localita', 'cap', 'provincia' ) as $c ) {
				$d[ $c ] = sanitize_text_field( wp_unslash( $_POST['dest'][ $c ] ?? '' ) ); // phpcs:ignore
			}
			$v  = self::verifica( $d );
			$id = (int) ( $_POST['id'] ?? 0 );
			if ( 'ok' === $v['esito'] && $id ) {
				// Prova riuscita: l'indirizzo è segnato come corretto e la spedizione esce da "Da sistemare".
				$c        = (array) get_option( self::CORR, array() );
				$c[ $id ] = $d + array( 'data' => current_time( 'Y-m-d H:i' ) );
				update_option( self::CORR, $c, false );
				$fix = (array) get_option( self::FIX, array() );
				unset( $fix[ $id ] );
				update_option( self::FIX, $fix, false );
				$v['salvata'] = 1;
			}
			$v['msg'] = 'ok' === $v['esito'] ? ( ! empty( $v['salvata'] ) ? 'Corretto: GLS riconosce l\'indirizzo. La spedizione torna tra quelle da creare.' : 'GLS riconosce l\'indirizzo.' ) : ( 'comune' === $v['esito'] ? 'Località non trovata da GLS (' . $v['msg'] . ')' : 'Via non trovata da GLS.' );
			'ok' === $v['esito'] ? wp_send_json_success( $v ) : wp_send_json_error( $v );
		}
		if ( 'sistema' === $op ) {
			// "Modifica indirizzo" da Da generare: la spedizione passa nel riquadro Da sistemare.
			$id  = (int) ( $_POST['id'] ?? 0 );
			$att = SSFA_Etichette::in_attesa();
			foreach ( is_wp_error( $att ) ? array() : $att as $s ) {
				if ( (int) $s['id'] === $id ) {
					$d         = (array) ( $s['destinatario'] ?? array() );
					$fix       = (array) get_option( self::FIX, array() );
					$fix[ $id ] = array(
						'rif'    => (string) ( $s['riferimento'] ?? $id ),
						'nome'   => (string) ( $d['ragioneSociale'] ?? '' ),
						'loc'    => trim( ( $d['localita'] ?? '' ) . ' (' . ( $d['provincia'] ?? '' ) . ')' ),
						'motivo' => 'modifica manuale',
						'data'   => current_time( 'Y-m-d' ),
					);
					update_option( self::FIX, $fix, false );
					wp_send_json_success( 'Modificala nel riquadro "Da sistemare" (sezione GLS).' );
				}
			}
			wp_send_json_error( 'Spedizione non trovata tra quelle in attesa.' );
		}
		if ( 'sda' === $op ) {
			// Tolta dal riquadro "Da sistemare": resta in "Da generare" per l'LDV SDA.
			$fix = (array) get_option( self::FIX, array() );
			unset( $fix[ (int) ( $_POST['id'] ?? 0 ) ] );
			update_option( self::FIX, $fix, false );
			wp_send_json_success( 'Lasciata per SDA: generala da "Da generare" con 🏷️ Genera LDV SDA.' );
		}
		if ( ! $trks ) {
			wp_send_json_error( 'Seleziona almeno una spedizione GLS.' );
		}
		if ( 'chiudi' === $op ) {
			$r = self::chiudi( $trks );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( $r->get_error_message() );
			}
			$r[0] ? wp_send_json_success( $r[1] ) : wp_send_json_error( $r[1] );
		}
		if ( 'amazon' === $op ) {
			$fat = array();
			foreach ( $trks as $t ) {
				if ( isset( $tutte[ $t ] ) && 'aperta' !== $tutte[ $t ]['stato'] ) {
					$fat[] = $t . ': ' . self::conferma_amazon( $t, $tutte );
					usleep( 500000 );
				}
			}
			update_option( self::OPZ, $tutte, false );
			$fat ? wp_send_json_success( implode( ' · ', $fat ) ) : wp_send_json_error( 'Scegli spedizioni già affidate a GLS.' );
		}
		if ( 'stampate' === $op || 'dastampare' === $op ) {
			foreach ( $trks as $t ) {
				if ( isset( $tutte[ $t ] ) ) {
					$tutte[ $t ]['stampata'] = 'stampate' === $op ? current_time( 'Y-m-d H:i:s' ) : '';
				}
			}
			update_option( self::OPZ, $tutte, false );
			wp_send_json_success( 'stampate' === $op ? 'Spostate in "Stampate".' : 'Rimesse in "Da stampare".' );
		}
		if ( 'elimina' === $op ) {
			$c   = self::cred();
			$fat = array();
			foreach ( $trks as $t ) {
				if ( ! preg_match( '/^[A-Z]{2}\d+$/', $t ) ) {
					// Etichetta di errore: non esiste su GLS, si toglie solo da qui.
					foreach ( (array) ( $tutte[ $t ]['pdf'] ?? array() ) as $f ) {
						wp_delete_file( self::cartella() . '/' . basename( $f ) );
					}
					unset( $tutte[ $t ] );
					$fat[] = $t . ': tolta (non era una spedizione GLS valida)';
					continue;
				}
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
					self::ricorda_annullata( $t, $tutte[ $t ] ?? array() );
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
		$att = array_values( array_filter( $att, fn( $s ) => empty( $s['solo_amz'] ) ) ); // senza nome e via: non si spedisce
		$amz = SSFA_Etichette::stato_amazon( $att );
		$gia = self::da_so();
		$fix = (array) get_option( self::FIX, array() );
		$nuove = array();
		// Indirizzo corretto a mano dal riquadro "Da sistemare" (vale solo per l'etichetta GLS).
		$nuovo = array();
		foreach ( array( 'indirizzo', 'localita', 'cap', 'provincia' ) as $c ) {
			if ( isset( $_POST['dest'][ $c ] ) ) { // phpcs:ignore
				$nuovo[ $c ] = sanitize_text_field( wp_unslash( $_POST['dest'][ $c ] ) ); // phpcs:ignore
			}
		}
		// Più spedizioni corrette insieme dal riquadro "Da sistemare": id => indirizzo provato.
		$dests = array();
		foreach ( (array) ( $_POST['dests'] ?? array() ) as $did => $dd ) { // phpcs:ignore
			foreach ( array( 'indirizzo', 'localita', 'cap', 'provincia' ) as $c ) {
				if ( isset( $dd[ $c ] ) ) {
					$dests[ (int) $did ][ $c ] = sanitize_text_field( wp_unslash( $dd[ $c ] ) );
				}
			}
		}
		$ok  = array();
		$err = array();
		// Unisci: più ordini dello stesso cliente in una sola spedizione (la prima fa da etichetta, le altre la seguono).
		if ( ! empty( $_POST['unisci'] ) && count( $ids ) > 1 ) {
			$sel = array_values( array_filter( $att, fn( $x ) => in_array( (int) $x['id'], $ids, true ) && ! isset( $gia[ (int) $x['id'] ] ) && '' === SSFA_Etichette::gia_spedito( $x, $amz ) ) );
			if ( count( $sel ) < 2 ) {
				wp_send_json_error( 'Da unire ne servono almeno 2 non ancora spedite (ricarica la pagina).' );
			}
			$base  = $sel[0];
			$extra = array();
			$tot   = 0.0;
			$cod   = 0.0;
			$prod  = array();
			foreach ( $sel as $x ) {
				$pk = (float) ( $x['peso'] ?? 0 );
				if ( ! $pk && class_exists( 'SSFA_Pesi' ) ) {
					$ps = SSFA_Pesi::di( $x, $amz );
					$pk = $ps ? (float) $ps['reale'] : 0;
				}
				$tot   += $pk ? $pk : $peso;
				$cod   += (float) ( $x['contrassegno'] ?? 0 );
				$prod[] = (string) ( $x['prodotto'] ?? $x['contenuto'] ?? '' );
				if ( $x !== $base ) {
					$extra[] = array( 'so' => (int) $x['id'], 'rif' => (string) ( $x['riferimento'] ?? $x['id'] ), 'wc' => (int) ( $x['sito'] ?? 0 ) );
				}
			}
			$base['colli']        = 1;
			$base['peso']         = round( $tot, 1 );
			$base['contrassegno'] = $cod;
			$base['prodotto']     = implode( ' + ', $prod );
			$r = self::crea( $base, $peso );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( 'Spedizione unita non creata: ' . $r->get_error_message() );
			}
			$tutte                    = (array) get_option( self::OPZ, array() );
			$tutte[ $r[0] ]['extra']  = $extra;
			update_option( self::OPZ, $tutte, false );
			wp_send_json_success( sprintf( 'Creata 1 etichetta GLS %s per %d ordini (%s), %s kg.', $r[0], count( $sel ), implode( ', ', array_map( fn( $x ) => (string) ( $x['riferimento'] ?? $x['id'] ), $sel ) ), number_format_i18n( $base['peso'], 1 ) ) . ( $r[1] ? ' ' . $r[1] : '' ) );
		}
		foreach ( $att as $s ) {
			if ( ! in_array( (int) $s['id'], $ids, true ) ) {
				continue;
			}
			$nd = $dests[ (int) $s['id'] ] ?? ( 1 === count( $ids ) && $nuovo ? $nuovo : array_intersect_key( self::corretto( $s['id'] ), array_flip( array( 'indirizzo', 'localita', 'cap', 'provincia' ) ) ) );
			if ( $nd ) {
				$orig              = (array) ( $s['destinatario'] ?? array() );
				$s['destinatario'] = array_merge( $orig, array_filter( $nd, 'strlen' ) );
				// L'indirizzo dell'ordine resta salvato (per la riconsegna e per le email alle sedi).
				$s['ind_ordine']   = trim( ( $orig['indirizzo'] ?? '' ) . ', ' . ( $orig['cap'] ?? '' ) . ' ' . ( $orig['localita'] ?? '' ) . ( ! empty( $orig['provincia'] ) ? ' (' . $orig['provincia'] . ')' : '' ), ' ,' );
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
			if ( ! (float) ( $s['peso'] ?? 0 ) && class_exists( 'SSFA_Pesi' ) ) {
				$ps = SSFA_Pesi::di( $s, $amz );
				if ( $ps ) {
					$s['peso'] = $ps['reale']; // sull'etichetta il peso reale (teglie + imballo)
				}
			}
			$r = self::crea( $s, $peso );
			if ( is_wp_error( $r ) && 'ssfa_gls_stradario' === $r->get_error_code() ) {
				$d                   = (array) ( $s['destinatario'] ?? array() );
				$fix[ (int) $s['id'] ] = array(
					'rif'    => $rif,
					'nome'   => (string) ( $d['ragioneSociale'] ?? '' ),
					'loc'    => trim( ( $d['localita'] ?? '' ) . ' (' . ( $d['provincia'] ?? '' ) . ')' ),
					'motivo' => $r->get_error_message(),
					'data'   => current_time( 'Y-m-d' ),
				);
				$err[] = $rif . ': indirizzo non trovato da GLS, vedi "Da sistemare"';
				self::togli_corretti( array( $s['id'] ) );
				continue;
			}
			if ( is_wp_error( $r ) ) {
				$err[] = $rif . ': ' . $r->get_error_message();
				if ( preg_match( '/login|password|cliente gls non valido|contratto gls non valido|non abilitata|xml non/i', $r->get_error_message() ) ) {
					break; // credenziali o formato: inutile continuare
				}
				continue;
			}
			$ok[]    = $r[0] . ( $r[1] ? ' (' . $r[1] . ')' : '' );
			$nuove[] = (string) $r[0];
			unset( $fix[ (int) $s['id'] ] );
			self::togli_corretti( array( $s['id'] ) );
		}
		update_option( self::FIX, $fix, false );
		if ( ! empty( $_POST['stampa'] ) && $nuove ) {
			// "Crea e stampa": il PDF si apre subito, quindi le etichette vanno dritte al passo 3 – Trasmetti.
			$tutte = (array) get_option( self::OPZ, array() );
			foreach ( $nuove as $t ) {
				if ( isset( $tutte[ $t ] ) ) {
					$tutte[ $t ]['stampata'] = current_time( 'Y-m-d H:i:s' );
				}
			}
			update_option( self::OPZ, $tutte, false );
			$msg = sprintf( '%d etichette GLS create e mandate in stampa.', count( $ok ) ) . ( $err ? ' Non create: ' . implode( ' · ', $err ) . '.' : '' );
			wp_send_json_success( array( 'msg' => $msg, 'trk' => $nuove ) );
		}
		$msg = sprintf( '%d etichette GLS create.', count( $ok ) ) . ( $err ? ' Non create: ' . implode( ' · ', $err ) . '.' : '' ) . ( $ok ? ' Ricordati di chiudere la giornata prima del ritiro.' : '' );
		$ok ? wp_send_json_success( $msg ) : wp_send_json_error( $msg );
	}

	/** Etichetta GLS con i dati scritti a mano (scheda GLS, passo 1): non serve una spedizione di spedireonline. */
	private static function manuale() {
		$in = (array) wp_unslash( $_POST['m'] ?? array() ); // phpcs:ignore
		$m  = array();
		foreach ( array( 'nome', 'referente', 'indirizzo', 'cap', 'localita', 'provincia', 'tel', 'email', 'rif', 'contenuto', 'colli', 'peso', 'cod' ) as $c ) {
			$m[ $c ] = sanitize_text_field( (string) ( $in[ $c ] ?? '' ) );
		}
		$m['cap']       = preg_replace( '/\D/', '', $m['cap'] );
		$m['provincia'] = strtoupper( $m['provincia'] );
		$colli          = max( 1, min( 20, (int) $m['colli'] ) );
		$peso           = (float) str_replace( ',', '.', $m['peso'] );
		$cod            = max( 0, (float) str_replace( ',', '.', $m['cod'] ) );
		$manca          = array();
		foreach ( array( 'nome' => 'nome', 'indirizzo' => 'indirizzo', 'localita' => 'località' ) as $c => $n ) {
			if ( '' === $m[ $c ] ) {
				$manca[] = $n;
			}
		}
		if ( 5 !== strlen( $m['cap'] ) ) {
			$manca[] = 'CAP (5 cifre)';
		}
		if ( ! SSFA_Etichette::provincia_ok( $m['provincia'] ) ) {
			$manca[] = 'provincia (sigla di 2 lettere)';
		}
		if ( $peso <= 0 || $peso > 100 * $colli ) {
			$manca[] = 'peso in kg';
		}
		if ( '' !== $m['email'] && ! is_email( $m['email'] ) ) {
			$manca[] = 'email valida (o lasciala vuota)';
		}
		if ( $manca ) {
			wp_send_json_error( 'Controlla: ' . implode( ', ', $manca ) . '.' );
		}
		$d  = array(
			'ragioneSociale' => $m['nome'],
			'referente'      => '' !== $m['referente'] ? $m['referente'] : $m['nome'],
			'indirizzo'      => $m['indirizzo'],
			'cap'            => $m['cap'],
			'localita'       => $m['localita'],
			'provincia'      => $m['provincia'],
			'cellulare'      => $m['tel'],
			'email'          => $m['email'],
		);
		$sc = self::sconsigliata( $d );
		if ( '' !== $sc ) {
			wp_send_json_error( 'Destinazione non adatta a GLS (' . $sc . '): spediscila con SDA.' );
		}
		// Prima la prova sullo stradario (gratis): se GLS non riconosce l'indirizzo non si crea nulla.
		$v = self::verifica( $d );
		if ( 'ok' !== $v['esito'] ) {
			wp_send_json_error(
				array(
					'msg'  => ( 'comune' === $v['esito'] ? 'Località non trovata da GLS' : 'Via non trovata da GLS' ) . ( $v['sugg'] ? ': scegli una delle proposte e riprova.' : '.' ),
					'sugg' => $v['sugg'],
					'tipo' => $v['esito'],
				)
			);
		}
		$s = array(
			'id'           => 0,
			'riferimento'  => '' !== $m['rif'] ? $m['rif'] : 'Manuale ' . current_time( 'd/m H:i' ),
			'colli'        => $colli,
			'peso'         => $peso,
			'contrassegno' => $cod,
			'contenuto'    => $m['contenuto'],
			'destinatario' => $d,
		);
		// Spedizione di un ordine (✏️ dalla tabella Crea) con i dati modificati: resta legata all'ordine.
		$so = (int) ( $in['so'] ?? 0 );
		if ( $so ) {
			$att  = SSFA_Etichette::in_attesa();
			$orig = null;
			foreach ( is_wp_error( $att ) ? array() : $att as $x ) {
				if ( (int) $x['id'] === $so ) {
					$orig = $x;
				}
			}
			if ( ! $orig ) {
				wp_send_json_error( 'Spedizione non più tra quelle da creare: ricarica la pagina.' );
			}
			if ( isset( self::da_so()[ $so ] ) || '' !== SSFA_Etichette::gia_spedito( $orig, SSFA_Etichette::stato_amazon( array( $orig ) ) ) ) {
				wp_send_json_error( 'Questa spedizione è già stata fatta.' );
			}
			$od                = (array) ( $orig['destinatario'] ?? array() );
			$s['id']           = $so;
			$s['riferimento']  = (string) ( $orig['riferimento'] ?? $so );
			$s['sito']         = (int) ( $orig['sito'] ?? 0 );
			$s['prodotto']     = '' !== $m['contenuto'] ? $m['contenuto'] : (string) ( $orig['prodotto'] ?? $orig['contenuto'] ?? '' );
			$s['ind_ordine']   = trim( ( $od['indirizzo'] ?? '' ) . ', ' . ( $od['cap'] ?? '' ) . ' ' . ( $od['localita'] ?? '' ) . ( ! empty( $od['provincia'] ) ? ' (' . $od['provincia'] . ')' : '' ), ' ,' );
		}
		// Modifica di un'etichetta manuale ancora aperta: prima si crea la nuova, poi si annulla la vecchia.
		$sost = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $in['sost'] ?? '' ) ) );
		if ( '' !== $sost ) {
			$vec = ( (array) get_option( self::OPZ, array() ) )[ $sost ] ?? null;
			if ( ! $vec || 'aperta' !== $vec['stato'] || 1 !== (int) ( $vec['man'] ?? 0 ) ) {
				wp_send_json_error( 'L\'etichetta ' . $sost . ' non è più modificabile (già trasmessa o annullata): ricarica la pagina.' );
			}
			if ( '' === $m['rif'] ) {
				$s['riferimento'] = (string) $vec['rif'];
			}
		}
		$r = self::crea( $s, $peso / $colli );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( 'Etichetta non creata: ' . $r->get_error_message() . ( '' !== $sost ? ' (la vecchia ' . $sost . ' resta valida)' : '' ) );
		}
		$nota = '';
		if ( '' !== $sost ) {
			$c  = self::cred();
			$dr = self::soap(
				'DeleteSped',
				array(
					'SedeGls'            => $c['sede'],
					'CodiceClienteGls'   => $c['cliente'],
					'PasswordClienteGls' => $c['pass'],
					'NumSpedizione'      => self::numero( $sost ),
				)
			);
			$tutte = (array) get_option( self::OPZ, array() );
			if ( ! is_wp_error( $dr ) && preg_match( '/avvenuta|non presente/i', trim( $dr->textContent ) ) ) {
				foreach ( (array) ( $tutte[ $sost ]['pdf'] ?? array() ) as $f ) {
					wp_delete_file( self::cartella() . '/' . basename( $f ) );
				}
				unset( $tutte[ $sost ] );
				update_option( self::OPZ, $tutte, false );
				$nota = ' La vecchia ' . $sost . ' è annullata: non usarla.';
			} else {
				$nota = ' ATTENZIONE: la vecchia ' . $sost . ' non si è annullata (' . ( is_wp_error( $dr ) ? $dr->get_error_message() : trim( $dr->textContent ) ) . '): annullala dal passo 2.';
			}
		}
		if ( $so ) {
			$fix = (array) get_option( self::FIX, array() );
			unset( $fix[ $so ] );
			update_option( self::FIX, $fix, false );
			self::togli_corretti( array( $so ) );
		}
		$tutte = (array) get_option( self::OPZ, array() );
		if ( isset( $tutte[ $r[0] ] ) ) {
			$tutte[ $r[0] ]['man'] = $so ? 2 : 1; // 1 = scritta a mano, 2 = ordine con dati modificati
			$tutte[ $r[0] ]['m']   = array_diff_key( $m, array_flip( array( 'colli', 'peso' ) ) ) + array( 'colli' => $colli, 'peso' => $peso ); // per la ✏️
			if ( ! empty( $_POST['stampa'] ) ) {
				$tutte[ $r[0] ]['stampata'] = current_time( 'Y-m-d H:i:s' ); // "Crea e stampa": dritta al passo 3
			}
			update_option( self::OPZ, $tutte, false );
		}
		wp_send_json_success(
			array(
				'msg' => 'Etichetta GLS ' . $r[0] . ' creata per ' . $m['nome'] . ( $so ? ' (ordine ' . $s['riferimento'] . ')' : '' ) . ( $r[1] ? ' (' . $r[1] . ')' : '' ) . '.' . $nota,
				'trk' => array( $r[0] ),
			)
		);
	}

	/** Modulo "Etichetta manuale" (scheda GLS, passo 1): spedizione con i dati scritti a mano. */
	public static function manuale_form( $att = array(), $amz = array() ) {
		if ( ! self::attivo() ) {
			return;
		}
		// Dati delle spedizioni da creare: la ✏️ di una riga apre il modulo già compilato.
		$pre = array();
		$gia = self::da_so();
		foreach ( (array) $att as $x ) {
			if ( ! empty( $x['solo_amz'] ) || isset( $gia[ (int) $x['id'] ] ) || '' !== SSFA_Etichette::gia_spedito( $x, $amz ) ) {
				continue; // già fatte: niente da modificare
			}
			$d  = array_merge( (array) ( $x['destinatario'] ?? array() ), array_intersect_key( self::corretto( $x['id'] ), array_flip( array( 'indirizzo', 'localita', 'cap', 'provincia' ) ) ) );
			$kg = (float) ( $x['peso'] ?? 0 );
			if ( ! $kg && class_exists( 'SSFA_Pesi' ) ) {
				$ps = SSFA_Pesi::di( $x, $amz );
				$kg = $ps ? (float) $ps['reale'] : 0;
			}
			$pre[ (int) $x['id'] ] = array(
				'nome'      => (string) ( $d['ragioneSociale'] ?? '' ),
				'referente' => (string) ( $d['referente'] ?? '' ),
				'indirizzo' => (string) ( $d['indirizzo'] ?? '' ),
				'cap'       => (string) ( $d['cap'] ?? '' ),
				'localita'  => (string) ( $d['localita'] ?? '' ),
				'provincia' => (string) ( $d['provincia'] ?? '' ),
				'tel'       => (string) ( $d['cellulare'] ?? $d['telefono'] ?? '' ),
				'email'     => (string) ( $d['email'] ?? '' ),
				'rif'       => (string) ( $x['riferimento'] ?? $x['id'] ),
				'contenuto' => (string) ( $x['prodotto'] ?? $x['contenuto'] ?? '' ),
				'colli'     => max( 1, (int) ( $x['colli'] ?? 1 ) ),
				'peso'      => $kg ? str_replace( '.', ',', (string) round( $kg, 1 ) ) : '',
				'cod'       => (float) ( $x['contrassegno'] ?? 0 ) ? str_replace( '.', ',', (string) (float) $x['contrassegno'] ) : '',
			);
		}
		$mod = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_GET['modifica'] ?? '' ) ) ); // phpcs:ignore
		$vec = '' !== $mod ? ( self::elenco()[ $mod ] ?? null ) : null;
		$edi = null;
		if ( $vec && 'aperta' === $vec['stato'] && 1 === (int) ( $vec['man'] ?? 0 ) ) {
			$tt  = ( (array) get_option( SSFA_Etichette::TEL, array() ) )[ $mod ] ?? array();
			$edi = array_merge(
				array(
					'nome'      => (string) $vec['nome'],
					'indirizzo' => (string) ( $tt['ind'] ?? $vec['ind'] ?? '' ),
					'cap'       => (string) ( $tt['cap'] ?? '' ),
					'localita'  => (string) ( $tt['loc'] ?? preg_replace( '/\s*\(.*$/', '', (string) $vec['loc'] ) ),
					'provincia' => (string) ( $tt['prov'] ?? ( preg_match( '/\((\w\w)\)/', (string) $vec['loc'], $pm ) ? $pm[1] : '' ) ),
					'tel'       => (string) ( $tt['tel'] ?? '' ),
					'email'     => (string) ( $tt['email'] ?? '' ),
					'rif'       => (string) $vec['rif'],
					'contenuto' => (string) ( $vec['prod'] ?? '' ),
					'colli'     => (int) $vec['colli'],
				),
				(array) ( $vec['m'] ?? array() )
			);
			$edi['peso'] = str_replace( '.', ',', (string) round( (float) ( $edi['peso'] ?? $vec['peso'] ), 1 ) );
			$edi['cod']  = (float) str_replace( ',', '.', (string) ( $edi['cod'] ?? '' ) ) ? (string) $edi['cod'] : '';
			$edi['trk']  = $mod;
		}
		$non  = wp_create_nonce( 'ssfa_etichette' );
		$mm   = (string) ( get_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', true ) ?: '100x150' );
		$file = admin_url( 'admin-post.php?action=ssfa_gls_file&_wpnonce=' . $non );
		$base = admin_url( 'admin.php?page=ssfa-etichette&vista=gls' );
		$in   = function ( $k, $ph, $w, $extra = '' ) {
			return '<input type="text" data-k="' . esc_attr( $k ) . '" placeholder="' . esc_attr( $ph ) . '" style="width:' . esc_attr( $w ) . '"' . $extra . '>';
		};
		echo '<details id="ssfa-gls-man" style="margin:14px;padding:10px 14px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #ffd100"><summary style="cursor:pointer;font-weight:600;font-size:14px"><span class="ssfa-man-tit">✍️ Etichetta manuale</span> <span class="ssfa-sotto ssfa-man-sot" style="font-weight:400">— spedizione con i dati scritti a mano (per un ordine in elenco usa la ✏️ sulla sua riga)</span></summary>';
		echo '<div style="display:flex;flex-direction:column;gap:6px;margin-top:10px;max-width:760px">';
		echo '<div>' . $in( 'nome', 'Nome e cognome / ragione sociale *', '48%' ) . ' ' . $in( 'referente', 'Persona di riferimento (facoltativo)', '48%' ) . '</div>'; // phpcs:ignore
		echo '<div>' . $in( 'indirizzo', 'Via e civico * (scala, piano… dopo una virgola)', '97%', ' list="ssfa-man-sugg"' ) . '<datalist id="ssfa-man-sugg"></datalist></div>'; // phpcs:ignore
		echo '<div>' . $in( 'cap', 'CAP *', '14%', ' maxlength="5" inputmode="numeric"' ) . ' ' . $in( 'localita', 'Località *', '60%', ' list="ssfa-man-loc"' ) . '<datalist id="ssfa-man-loc"></datalist> ' . $in( 'provincia', 'PR *', '10%', ' maxlength="2" style="text-transform:uppercase"' ) . '</div>'; // phpcs:ignore
		echo '<div>' . $in( 'tel', 'Cellulare (per l\'autista)', '30%', ' inputmode="tel"' ) . ' ' . $in( 'email', 'Email (avvisi GLS, facoltativa)', '40%' ) . '</div>'; // phpcs:ignore
		echo '<div>' . $in( 'rif', 'Riferimento / n° ordine (facoltativo)', '30%' ) . ' ' . $in( 'contenuto', 'Contenuto (facoltativo)', '40%' ) . '</div>'; // phpcs:ignore
		echo '<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap"><label>Colli <input type="number" data-k="colli" value="1" min="1" max="20" style="width:60px"></label><label>Peso totale kg * <input type="text" data-k="peso" inputmode="decimal" style="width:70px"></label><label>Contrassegno € <input type="text" data-k="cod" inputmode="decimal" placeholder="0" style="width:80px"></label></div>';
		echo '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:4px"><button type="button" class="button ssfa-man-prova">🔎 Prova indirizzo</button><button type="button" class="button ssfa-grande gls ssfa-man-crea" style="min-width:0">🟡 Crea etichetta</button><button type="button" class="button ssfa-grande gls ssfa-man-crea" data-stampa="1" style="min-width:0">⚡ Crea e stampa</button><button type="button" class="button ssfa-man-rif" style="display:none" title="Cambia solo il riferimento (es. numero dell\'ordine vecchio per un cambio): l\'etichetta resta la stessa, anche se è già sul pacco">🔖 Salva solo riferimento</button><button type="button" class="button ssfa-man-nuova" style="display:none">✖ Annulla modifica</button><span class="ssfa-man-es" style="font-weight:600"></span></div>';
		echo '<p class="ssfa-sotto" style="margin:4px 0 0">* obbligatori. Prima di creare l\'indirizzo viene provato sullo stradario GLS: se non lo trova non si crea nulla e compaiono le proposte. Se nel riferimento scrivi un <strong>numero d\'ordine Amazon</strong>, alla trasmissione l\'ordine viene confermato con il tracking. L\'etichetta poi segue i soliti passi 2 – Stampa e 3 – Trasmetti.</p></div></details>';
		?>
<script>
jQuery(function ($) {
	var $f = $('#ssfa-gls-man'), $es = $f.find('.ssfa-man-es'), nonce = <?php echo wp_json_encode( $non ); ?>;
	var file = <?php echo wp_json_encode( $file ); ?>, mm = <?php echo wp_json_encode( preg_replace( '/[^0-9x]/', '', $mm ) ); ?>, base = <?php echo wp_json_encode( $base ); ?>;
	var pre = <?php echo wp_json_encode( (object) $pre ); ?>, so = 0, sost = '', edi = <?php echo wp_json_encode( $edi ); ?>;
	function dati() { var m = { so: so, sost: sost }; $f.find('[data-k]').each(function () { m[$(this).data('k')] = $.trim($(this).val()); }); return m; }
	// ✏️ sulla riga di un ordine: modulo compilato con i suoi dati, l'etichetta resta legata all'ordine.
	function apri(id) {
		var p = pre[id];
		if (!p) { return; }
		so = id; sost = '';
		$f.find('.ssfa-man-rif').hide();
		$f.find('.ssfa-man-crea').first().text('🟡 Crea etichetta');
		$f.find('[data-k]').each(function () { var k = $(this).data('k'); $(this).val(p[k] !== undefined ? p[k] : ''); });
		$f.find('[data-k=rif]').prop('readonly', true);
		$f.find('.ssfa-man-tit').text('✏️ Modifica spedizione ordine ' + p.rif);
		$f.find('.ssfa-man-sot').text('— cambia i dati che servono e crea l\'etichetta: resta legata all\'ordine (conferma Amazon / ordine del sito alla trasmissione)');
		$f.find('.ssfa-man-nuova').show();
		$es.text('');
		$f.prop('open', true)[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
	}
	// ✏️ su un'etichetta manuale (passo 2/3): modulo compilato, salvando si rifà l'etichetta e la vecchia si annulla.
	if (edi) {
		sost = edi.trk;
		$f.find('[data-k]').each(function () { var k = $(this).data('k'); $(this).val(edi[k] !== undefined ? edi[k] : ''); });
		$f.find('.ssfa-man-tit').text('✏️ Modifica etichetta manuale ' + edi.trk);
		$f.find('.ssfa-man-sot').text('— GLS non permette di cambiarla: salvando si crea un\'etichetta nuova con questi dati e la ' + edi.trk + ' viene annullata');
		$f.find('.ssfa-man-crea').first().text('🟡 Salva e rifai etichetta');
		$f.find('.ssfa-man-nuova, .ssfa-man-rif').show();
		$f.prop('open', true);
		setTimeout(function () { $f[0].scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 300);
	}
	$f.find('.ssfa-man-rif').on('click', function () {
		var rif = $.trim($f.find('[data-k=rif]').val()), $b = $(this).prop('disabled', true);
		$.post(ajaxurl, { action: 'ssfa_gls_ws', _ajax_nonce: nonce, op: 'rif', trk: [sost], rif: rif }, function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + ((r && r.data) || 'errore'));
			if (r && r.success) { setTimeout(function () { location.href = /vista=gls/.test(document.referrer) ? document.referrer : base + '&passo=3'; }, 1500); } else { $b.prop('disabled', false); }
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});
	$(document).on('click', '.ssfa-et-modifica', function (e) { e.preventDefault(); apri($(this).data('id')); });
	$f.find('.ssfa-man-nuova').on('click', function () {
		so = 0; sost = '';
		$f.find('.ssfa-man-crea').first().text('🟡 Crea etichetta');
		$f.find('[data-k]').val('').prop('readonly', false);
		$f.find('[data-k=colli]').val(1);
		$f.find('.ssfa-man-tit').text('✍️ Etichetta manuale');
		$f.find('.ssfa-man-sot').text('— spedizione con i dati scritti a mano (per un ordine in elenco usa la ✏️ sulla sua riga)');
		$(this).hide();
		$f.find('.ssfa-man-rif').hide();
		$es.text('');
	});
	function proposte(x) {
		var $dl = $('#' + (x.tipo === 'comune' ? 'ssfa-man-loc' : 'ssfa-man-sugg')).empty();
		$.each(x.sugg || [], function (i, g) { $dl.append($('<option>').attr('value', x.tipo === 'comune' ? g.replace(/\s*\(.*$/, '') : g)); });
		return x.sugg && x.sugg.length ? ' Proposte GLS: ' + x.sugg.slice(0, 5).join(' · ') : '';
	}
	$f.find('.ssfa-man-prova').on('click', function () {
		var m = dati(), $b = $(this).prop('disabled', true);
		$es.text('🔎 Controllo su GLS…');
		$.post(ajaxurl, { action: 'ssfa_gls_ws', _ajax_nonce: nonce, op: 'prova', id: 0, dest: { indirizzo: m.indirizzo, localita: m.localita, cap: m.cap, provincia: m.provincia } }, function (x) {
			$b.prop('disabled', false);
			var d = (x && x.data) || {};
			$es.text((x && x.success ? '✅ ' : '❌ ') + (d.msg || 'errore') + (x && x.success ? '' : proposte({ tipo: d.esito, sugg: d.sugg })));
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});
	$f.find('.ssfa-man-crea').on('click', function () {
		var m = dati(), subito = !!$(this).data('stampa'), $b = $f.find('button');
		if (!m.nome || !m.indirizzo || !m.cap || !m.localita || !m.provincia || !m.peso) { $es.text('❌ Compila i campi con *.'); return; }
		if (!confirm((sost ? 'Rifare l\'etichetta ' + sost + ' (la vecchia viene annullata) per ' : 'Creare l\'etichetta GLS per ') + m.nome + ' – ' + m.localita + ' (' + m.provincia.toUpperCase() + '), ' + (m.colli || 1) + ' colli, ' + m.peso + ' kg' + (parseFloat(String(m.cod).replace(',', '.')) > 0 ? ', contrassegno ' + m.cod + ' €' : '') + '?')) { return; }
		var dir = window.ssfaDir && ssfaDir.on, w = subito && !dir ? window.open('', 'ssfa-gls-pdf') : null;
		if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Creo l\'etichetta GLS e preparo il PDF…</p>'); }
		$b.prop('disabled', true);
		$es.text('⏳ Creo l\'etichetta GLS…');
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 180000, data: { action: 'ssfa_gls_ws', _ajax_nonce: nonce, op: 'manuale', stampa: subito ? 1 : 0, m: m } }).done(function (r) {
			if (!r || !r.success) {
				if (w) { w.close(); }
				var d = r && r.data;
				$es.text('❌ ' + (d && d.msg ? d.msg + proposte(d) : (d || 'errore')));
				$b.prop('disabled', false);
				return;
			}
			$es.text('✅ ' + r.data.msg);
			if (!subito) { setTimeout(function () { location.href = base + '&passo=2'; }, 1500); return; }
			var u = file + '&formato=unico&mm=' + mm + '&trk=' + r.data.trk.join(',');
			if (dir) { ssfaStampa(u, 'et').always(function () { setTimeout(function () { location.href = base + '&passo=3'; }, 1500); }); return; }
			if (w) { w.location = u; } else { window.open(u, '_blank'); }
			setTimeout(function () { location.href = base + '&passo=3'; }, 1500);
		}).fail(function () { if (w) { w.close(); } $b.prop('disabled', false); $es.text('❌ errore di rete: ricarica la pagina e guarda nel passo 2 se è stata creata'); });
	});
});
</script>
		<?php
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
			wp_send_json_error( 'GLS non ha accettato la richiesta: ' . $e );
		}
		$es = self::testo( $r, 'Svincolo' );
		if ( false !== stripos( $es, 'svincolat' ) ) {
			// Svincolata altrove (Sell&Send o sede GLS): la segniamo, così il plugin non la propone più.
			$fatti         = (array) get_option( 'ssfa_gls_svincoli', array() );
			$fatti[ $trk ] = array( 'tipo' => 0, 'data' => current_time( 'Y-m-d H:i' ), 'altrove' => 1 );
			update_option( 'ssfa_gls_svincoli', array_slice( $fatti, -200, null, true ), false );
			wp_send_json_success( 'GLS dice che la giacenza è già stata svincolata (da Sell&Send o dalla sede): segnata come svincolata.' );
		}
		if ( 'OK' !== strtoupper( $es ) ) {
			wp_send_json_error( 'Svincolo non accettato: ' . ( '' !== $es ? $es : trim( $r->textContent ) ) );
		}
		$fatti         = (array) get_option( 'ssfa_gls_svincoli', array() );
		$fatti[ $trk ] = array(
			'tipo' => $tipo,
			'data' => current_time( 'Y-m-d H:i' ),
		);
		update_option( 'ssfa_gls_svincoli', array_slice( $fatti, -200, null, true ), false );
		wp_send_json_success( 'Disposizione inviata a GLS per ' . $trk . '.' );
	}

	public static function svincolato( $trk ) {
		return ( (array) get_option( 'ssfa_gls_svincoli', array() ) )[ strtoupper( (string) $trk ) ] ?? null;
	}

	/**
	 * Unisce più PDF in uno, ogni pagina adattata a 100×150 mm, con Ghostscript del server.
	 * Restituisce il contenuto del PDF o WP_Error.
	 */
	private static function unisci( $files, $w_mm = 100, $h_mm = 150, $fogli = array() ) {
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
		// Fogli d'ordine: disegnati nella stessa area dell'etichetta, così escono alla stessa misura.
		$tmp = array();
		if ( $fogli ) {
			$lista = array();
			foreach ( $files as $i => $f ) {
				$lista[] = $f;
				if ( isset( $fogli[ $i ] ) ) {
					$t = tempnam( get_temp_dir(), 'fgl' );
					file_put_contents( $t, self::foglio( $fogli[ $i ], $box ) ); // phpcs:ignore
					$tmp[]   = $t;
					$lista[] = $t;
				}
			}
			$files = $lista;
		}
		$out   = tempnam( get_temp_dir(), 'gls' );
		$righe = array();
		$esito = 1;
		exec( escapeshellarg( $gs ) . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -dDEVICEWIDTHPOINTS=' . (int) round( $pw ) . ' -dDEVICEHEIGHTPOINTS=' . (int) round( $ph ) . ' -dFIXEDMEDIA -o ' . escapeshellarg( $out ) . ' -c ' . escapeshellarg( $ps ) . ' -f ' . implode( ' ', array_map( 'escapeshellarg', $files ) ) . ' 2>&1', $righe, $esito ); // phpcs:ignore
		$pdf = file_exists( $out ) ? (string) file_get_contents( $out ) : ''; // phpcs:ignore
		wp_delete_file( $out );
		foreach ( $tmp as $t ) {
			wp_delete_file( $t );
		}
		if ( 0 !== $esito || 0 !== strpos( $pdf, '%PDF' ) ) {
			return new WP_Error( 'ssfa_gls', 'PDF unico non creato: ' . implode( ' ', array_slice( $righe, 0, 3 ) ) );
		}
		return $pdf;
	}

	/**
	 * Foglio d'ordine (packing slip) come PDF A6, con il testo dentro $box (l'area dell'etichetta GLS):
	 * nel PDF unico viene adattato alla misura del rotolo come le etichette.
	 */
	private static function foglio( $o, $box ) {
		$enc  = fn( $t ) => str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), (string) mb_convert_encoding( (string) $t, 'Windows-1252', 'UTF-8' ) );
		$w    = $box[2] - $box[0] - 16;
		$x    = $box[0] + 8;
		$y    = $box[3] - 8;
		$cs   = '';
		$riga = function ( $t, $size, $bold = false, $gap = 1.25 ) use ( &$cs, &$y, $x, $w, $enc, $box ) {
			// A capo a parole (larghezza media Helvetica ~0,52 della dimensione).
			$max = max( 10, (int) floor( $w / ( $size * ( $bold ? 0.56 : 0.52 ) ) ) );
			foreach ( explode( "\n", wordwrap( (string) $t, $max, "\n", true ) ) as $r ) {
				$y -= $size * $gap;
				if ( $y < $box[1] + 4 ) {
					return;
				}
				$cs .= sprintf( "BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $enc( $r ) );
			}
		};
		$linea = function () use ( &$cs, &$y, $x, $w ) {
			$y -= 5;
			$cs .= sprintf( "0.6 w %.2F %.2F m %.2F %.2F l S\n", $x, $y, $x + $w, $y );
		};
		$riga( get_bloginfo( 'name' ) . ' - foglio d\'ordine', 9 );
		$riga( 'Ordine ' . $o['rif'], 13, true, 1.4 );
		$riga( 'Data ' . wp_date( 'd/m/Y', strtotime( $o['data'] ) ) . '   Colli ' . (int) $o['colli'], 9 );
		$linea();
		$riga( $o['nome'], 11, true, 1.5 );
		if ( '' !== (string) ( $o['ind'] ?? '' ) ) {
			$riga( $o['ind'], 9 );
		}
		$riga( $o['loc'], 9 );
		$linea();
		$riga( 'Contenuto', 9, true, 1.6 );
		$prodotti = array_filter( array_map( 'trim', explode( ';', (string) ( $o['prod'] ?? '' ) ) ) );
		foreach ( $prodotti ?: array( '(prodotti non disponibili)' ) as $pr ) {
			$pr = preg_replace( '/^(\d+)\s*pz\s*\|\s*/i', '$1 x  ', $pr );
			$riga( '[  ]  ' . $pr, 9, false, 1.3 );
			$y -= 3;
		}
		$linea();
		$riga( 'GLS ' . $o['trk'], 9 );
		$mb   = sprintf( '[0 0 %.2F %.2F]', max( 298, $box[2] + 1 ), max( 420, $box[3] + 1 ) );
		$obj  = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox ' . $mb . ' /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
			'<< /Length ' . strlen( $cs ) . " >>\nstream\n" . $cs . "endstream",
		);
		$pdf = "%PDF-1.4\n";
		$off = array();
		foreach ( $obj as $i => $b ) {
			$off[] = strlen( $pdf );
			$pdf  .= ( $i + 1 ) . " 0 obj\n" . $b . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= "xref\n0 " . ( count( $obj ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $off as $o2 ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o2 );
		}
		return $pdf . "trailer\n<< /Size " . ( count( $obj ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%EOF\n";
	}

	/** Etichette: PDF di una spedizione (salvato alla creazione), PDF unico di più spedizioni o ZPL. */
	public static function file() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) || ! self::attivo() ) {
			wp_die( 'Non autorizzato.' );
		}
		$tutte = (array) get_option( self::OPZ, array() );
		$trks  = array_slice( array_values( array_filter( array_map( fn( $t ) => strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $t ) ), explode( ',', (string) ( $_GET['trk'] ?? '' ) ) ) ) ), 0, 100 );
		// Aperte per la stampa: passano in "Stampate" (si possono ristampare da lì).
		foreach ( $trks as $t ) {
			if ( isset( $tutte[ $t ] ) && empty( $tutte[ $t ]['stampata'] ) ) {
				$tutte[ $t ]['stampata'] = current_time( 'Y-m-d H:i:s' );
			}
		}
		update_option( self::OPZ, $tutte, false );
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
			$fogli = array();
			$con   = ! empty( $_GET['foglio'] );
			update_user_meta( get_current_user_id(), 'ssfa_foglio_ordine', $con ? 1 : 0 );
			$att   = null;
			foreach ( $trks as $t ) {
				foreach ( (array) ( $tutte[ $t ]['pdf'] ?? array() ) as $f ) {
					$p = self::cartella() . '/' . basename( $f );
					if ( file_exists( $p ) ) {
						$files[] = $p;
					}
				}
				if ( $con && $files && isset( $tutte[ $t ] ) ) {
					$o = $tutte[ $t ];
					if ( ! isset( $o['prod'] ) ) {
						// Etichette create prima del foglio d'ordine: prodotti dalle spedizioni in attesa.
						if ( null === $att ) {
							$att = SSFA_Etichette::in_attesa();
							$att = is_wp_error( $att ) ? array() : array_column( $att, null, 'id' );
						}
						$s         = $att[ (int) ( $o['so'] ?? 0 ) ] ?? array();
						$o['prod'] = (string) ( $s['prodotto'] ?? $s['contenuto'] ?? '' );
						$o['ind']  = (string) ( $s['destinatario']['indirizzo'] ?? '' );
					}
					$o['trk']                       = $t;
					$fogli[ count( $files ) - 1 ] = $o; // dopo l'ultima etichetta della spedizione
				}
			}
			if ( ! $files ) {
				wp_die( 'Nessuna etichetta PDF trovata per le spedizioni scelte.' );
			}
			// Misura dell'etichetta della stampante (mm), ricordata per utente.
			$mm = preg_match( '/^(\d{2,3})x(\d{2,3})$/', (string) ( $_GET['mm'] ?? '' ), $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 100, 150 );
			$mm = array( max( 50, min( 220, $mm[0] ) ), max( 50, min( 300, $mm[1] ) ) );
			update_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', $mm[0] . 'x' . $mm[1] );
			$pdf = self::unisci( $files, $mm[0], $mm[1], $fogli );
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

	/**
	 * Ristampa l'etichetta di qualunque spedizione GLS del codice cliente (anche fatta da Sell&Send):
	 * PDF salvati se creata da qui, altrimenti chiesti a GLS collo per collo (GetPdfBySped).
	 */
	public static function ristampa() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_etichette' ) || ! self::attivo() ) {
			wp_die( 'Non autorizzato o web service GLS non configurato.' );
		}
		$t     = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_GET['trk'] ?? '' ) ) ); // phpcs:ignore
		$x     = ( (array) get_option( self::OPZ, array() ) )[ $t ] ?? array();
		$files = array();
		foreach ( (array) ( $x['pdf'] ?? array() ) as $f ) {
			$p = self::cartella() . '/' . basename( $f );
			if ( file_exists( $p ) ) {
				$files[] = $p;
			}
		}
		$tmp = array();
		if ( ! $files && '' !== $t ) {
			$c = self::cred();
			for ( $k = 1; $k <= max( 1, min( 20, (int) ( $x['colli'] ?? 20 ) ) ); $k++ ) {
				$r = self::soap(
					'GetPdfBySped',
					array(
						'SedeGls'          => $c['sede'],
						'CodiceCliente'    => $c['cliente'],
						'Password'         => $c['pass'],
						'CodiceContratto'  => $c['contratto'],
						'NumeroSpedizione' => self::numero( $t ),
						'Bda'              => '0',
						'NumeroCollo'      => (string) $k,
						'TipoPorto'        => 'F',
					),
					60
				);
				$b = is_wp_error( $r ) ? '' : base64_decode( trim( $r->textContent ), true ); // phpcs:ignore
				if ( ! $b || 0 !== strpos( $b, '%PDF' ) ) {
					break; // collo che non esiste: le etichette sono finite
				}
				$p = self::cartella() . '/ristampa-' . wp_generate_password( 12, false ) . '.pdf';
				file_put_contents( $p, $b ); // phpcs:ignore
				$files[] = $p;
				$tmp[]   = $p;
			}
		}
		if ( ! $files ) {
			wp_die( 'GLS non ha restituito l\'etichetta della spedizione ' . esc_html( $t ) . ' (forse è di un altro codice cliente o troppo vecchia).' );
		}
		$mm  = preg_match( '/^(\d{2,3})x(\d{2,3})$/', (string) get_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', true ), $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 100, 150 );
		$pdf = self::unisci( $files, $mm[0], $mm[1] );
		array_map( 'wp_delete_file', $tmp );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ) );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="gls-' . $t . '.pdf"' );
		echo $pdf; // phpcs:ignore
		exit;
	}

	/* ---------- Sezione nella pagina Etichette ---------- */

	/** Conteggi dei passi Stampa e Trasmetti. */
	public static function conteggi() {
		$el = self::elenco();
		return array(
			'da' => count( array_filter( $el, fn( $x ) => empty( $x['stampata'] ) && 'aperta' === $x['stato'] ) ),
			'st' => count( array_filter( $el, fn( $x ) => ! empty( $x['stampata'] ) && 'aperta' === $x['stato'] ) ),
		);
	}

	/** Scheda GLS: passo 1 riquadro "Da sistemare", passo 2 stampa (filtro Da stampare / Stampate), passo 3 trasmetti. */
	public static function sezione( $att = array(), $passo = 1 ) {
		if ( ! self::attivo() ) {
			echo '<p class="ssfa-sotto" style="font-size:14px;margin-top:24px">Per le etichette <strong>GLS</strong> inserisci nelle impostazioni (voce GLS Italia) codice cliente, password e codice contratto del web service che ti ha dato la sede.</p>';
			return;
		}
		$fix = self::da_sistemare();
		$el  = self::elenco();
		$non = wp_create_nonce( 'ssfa_etichette' );
		$url = admin_url( 'admin-post.php?action=ssfa_gls_file&_wpnonce=' . $non );
		$mm  = (string) ( get_user_meta( get_current_user_id(), 'ssfa_etichetta_mm', true ) ?: '100x150' );
		$da  = array_filter( $el, fn( $x ) => empty( $x['stampata'] ) && 'aperta' === $x['stato'] );
		$st  = array_filter( $el, fn( $x ) => ! empty( $x['stampata'] ) && 'aperta' === $x['stato'] );
		$ap  = count( $st );
		$dest = array();
		foreach ( (array) $att as $s ) {
			$dest[ (int) $s['id'] ] = array_merge( (array) ( $s['destinatario'] ?? array() ), array_intersect_key( self::corretto( $s['id'] ), array_flip( array( 'indirizzo', 'localita', 'cap', 'provincia' ) ) ) );
		}

		echo '<div class="ssfa-gls-esito" style="font-weight:600;margin:6px 14px"></div>';
		$filtro = 'stampate' === ( $_GET['filtro'] ?? '' ); // phpcs:ignore

		// 1. Rifiutate da GLS: indirizzo fuori stradario.
		if ( 1 === $passo && $fix ) {
			printf( '<h3>⚠️ Da sistemare <span class="ssfa-pill rosso">%d</span></h3><p class="ssfa-sotto">GLS non ha trovato l\'indirizzo nel suo stradario e ha dato un\'etichetta <strong>ERRORE</strong> (non valida, non stamparla). Correggi l\'indirizzo (o scegli quello proposto da GLS) e premi <strong>🟡 Prova e crea</strong>: se GLS lo riconosce l\'etichetta viene creata con l\'indirizzo corretto, altrimenti la riga resta qui. Con più righe usa <strong>Prova e crea tutte</strong>. Oppure <strong>Usa SDA</strong>: la generi dalla scheda 🔵 SDA.</p>', count( $fix ) );
			if ( count( $fix ) > 1 ) {
				echo '<p><button type="button" class="button ssfa-grande gls" id="ssfa-gls-fix-tutte" style="min-width:0">🟡 Prova e crea tutte</button> <span id="ssfa-gls-fix-es" style="font-weight:600"></span></p>';
			}
			echo '<table class="widefat striped ssfa-tab" id="ssfa-gls-fix" style="margin-bottom:14px"><thead><tr><th>Ordine</th><th>Destinatario</th><th>Problema</th><th>Indirizzo per GLS</th><th></th></tr></thead><tbody>';
			foreach ( $fix as $id => $f ) {
				$d = $dest[ (int) $id ] ?? null;
				if ( null === $d ) {
					// Non più in attesa: cerca come è partita (pagina Spedizioni) e, se spedita, la toglie da qui.
					$sped = null;
					foreach ( (array) SSFA_Spedizioni::dati()['pacchi'] as $pp ) {
						if ( (string) $pp['ordine'] === (string) $f['rif'] && ! empty( $pp['tracking'] ) ) {
							$sped = $pp;
						}
					}
					if ( $sped ) {
						$msg = '✅ Già spedita con <strong>' . esc_html( $sped['corriere'] ?: 'altro corriere' ) . '</strong> – LDV <a href="' . esc_url( SSFA_Spedizioni::link( $sped['tracking'], $sped['corriere'] ) ) . '" target="_blank">' . esc_html( $sped['tracking'] ) . '</a>' . ( $sped['spedito'] ? ' del ' . esc_html( SSFA_Spedizioni::data( $sped['spedito'] ) ) : '' ) . '. Tolta da questo elenco.';
						$tutte_fix = (array) get_option( self::FIX, array() );
						unset( $tutte_fix[ $id ] );
						update_option( self::FIX, $tutte_fix, false );
					} else {
						$msg = 'Non è più tra le spedizioni in attesa e non risulta ancora spedita: è stata tolta dal portale spedireonline? Se non serve più premi Togli.';
					}
					printf( '<tr><td><strong>%s</strong></td><td>%s <small>%s</small></td><td colspan="2"><small>%s</small></td><td>%s</td></tr>', esc_html( $f['rif'] ), esc_html( $f['nome'] ), esc_html( $f['loc'] ), $msg, $sped ? '' : '<button type="button" class="button button-small ssfa-gls-sda" data-id="' . (int) $id . '">Togli</button>' ); // phpcs:ignore
					continue;
				}
				$v     = self::verifica( $d );
				$lista = 'ssfa-gls-sg-' . (int) $id;
				$opt   = '';
				foreach ( $v['sugg'] as $g ) {
					$opt .= '<option value="' . esc_attr( $g ) . '">';
				}
				// Civico dell'indirizzo del cliente (anche "30/B", "12 A"), da aggiungere alla via proposta da GLS.
				$civ = preg_match( '/\b(\d+\s*[a-z]?(?:\s*\/\s*[a-z0-9]+)?)\s*$/i', self::dividi( (string) ( $d['indirizzo'] ?? '' ) )[0], $m ) ? preg_replace( '/\s+/', '', $m[1] ) : '';
				if ( 'ok' === $v['esito'] ) {
					$prob = '<strong>' . ( 'modifica manuale' === $f['motivo'] ? '✏️ Modifica indirizzo' : 'Indirizzo ora riconosciuto' ) . '</strong><br><small>GLS riconosce l\'indirizzo attuale: cambialo se serve, poi 🟡 Prova e crea.</small>';
				} elseif ( 'comune' === $v['esito'] ) {
					$prob = '<strong>Località non servita da GLS</strong> (non è nello stradario)' . ( $v['sugg'] ? '<br><small>Simili in provincia: ' . esc_html( implode( ', ', $v['sugg'] ) ) . '</small>' : '<br><small>Nessuna località simile in provincia: spediscila con SDA.</small>' );
				} else {
					$prob = '<strong>Via non trovata</strong>' . ( $v['sugg'] ? '<br><small>GLS propone: ' . esc_html( implode( ' · ', array_slice( $v['sugg'], 0, 5 ) ) ) . '</small>' : '' );
				}
				// Via proposta da GLS + civico + aggiunte del cliente (scala, piano…: all'etichetta vanno nelle note).
			$agg = self::dividi( (string) ( $d['indirizzo'] ?? '' ) )[1];
			$ind = ( 'indirizzo' === $v['esito'] && $v['sugg'] ) ? $v['sugg'][0] . ( '' !== $civ ? ' ' . $civ : '' ) . ( '' !== $agg ? ', ' . $agg : '' ) : (string) ( $d['indirizzo'] ?? '' );
				printf(
					'<tr data-id="%1$d"><td><strong>%2$s</strong></td><td>%3$s<br><small>%4$s, %5$s %6$s (%7$s)</small></td><td>%8$s</td><td><input type="text" class="ssfa-fx-ind" value="%9$s" list="%10$s" style="width:100%%" placeholder="via e civico"><datalist id="%10$s">%11$s</datalist><input type="text" class="ssfa-fx-loc" value="%6$s" style="width:58%%;margin-top:3px" placeholder="località"> <input type="text" class="ssfa-fx-cap" value="%5$s" style="width:18%%" placeholder="CAP"> <input type="text" class="ssfa-fx-prov" value="%7$s" style="width:14%%" placeholder="PR"><div class="ssfa-fx-esito" style="margin-top:4px;font-size:12px"></div></td><td style="white-space:nowrap"><button type="button" class="button button-small ssfa-gls-prova">🔎 Prova</button> %12$s<button type="button" class="button button-small ssfa-gls-sda" data-id="%1$d">Usa SDA</button></td></tr>',
					(int) $id,
					esc_html( $f['rif'] ),
					esc_html( $f['nome'] ),
					esc_html( (string) ( $d['indirizzo'] ?? '' ) ),
					esc_attr( (string) ( $d['cap'] ?? '' ) ),
					esc_attr( (string) ( $d['localita'] ?? '' ) ),
					esc_attr( (string) ( $d['provincia'] ?? '' ) ),
					$prob, // phpcs:ignore
					esc_attr( $ind ),
					esc_attr( $lista ),
					$opt, // phpcs:ignore
					( 'comune' === $v['esito'] && ! $v['sugg'] ) ? '' : '<button type="button" class="button button-small ssfa-gls-rifai" style="background:#ffd100;border-color:#e0b800;color:#061ab1" title="Controlla l\'indirizzo su GLS e, se lo riconosce, crea l\'etichetta">🟡 Prova e crea</button> '
				);
			}
			echo '</tbody></table><p class="ssfa-sotto">Il nuovo indirizzo vale solo per l\'etichetta GLS (il portale spedireonline non si modifica da qui). Se GLS lo rifiuta ancora, la riga resta qui.</p>';
		}

		// 2 e 3. Da stampare / Stampate.
		$riga = function ( $t, $x, $sel ) use ( $url ) {
			$pdf = array();
			foreach ( (array) $x['pdf'] as $k => $f ) {
				$pdf[] = '<a href="' . esc_url( $url . '&trk=' . $t . '&collo=' . $k ) . '" target="_blank">📄 ' . ( count( $x['pdf'] ) > 1 ? ( $k + 1 ) : 'PDF' ) . '</a>';
			}
			printf(
				'<tr><th class="check-column"><input type="checkbox" value="%1$s"%2$s></th><td><a href="%3$s" target="_blank"><strong>%1$s</strong></a></td><td>%4$s</td><td>%5$s <small>%6$s</small></td><td class="num">%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td></tr>',
				esc_attr( $t ),
				$sel ? ' checked' : '',
				esc_url( SSFA_Spedizioni::link( $t, 'GLS' ) ),
				( 1 === (int) ( $x['man'] ?? 0 ) && 'aperta' === $x['stato'] ? esc_html( $x['rif'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=ssfa-etichette&vista=gls&passo=1&modifica=' . rawurlencode( $t ) ) ) . '" title="Modifica i dati: si crea un\'etichetta nuova e questa viene annullata" style="text-decoration:none">✏️</a>' : SSFA_Etichette::link_ordine( $x['rif'], (int) ( $x['wc'] ?? 0 ) ) ) . implode( '', array_map( fn( $e ) => '<br>+ ' . SSFA_Etichette::link_ordine( (string) $e['rif'], (int) ( $e['wc'] ?? 0 ) ), (array) ( $x['extra'] ?? array() ) ) ), // phpcs:ignore
				esc_html( $x['nome'] ),
				esc_html( $x['loc'] ),
				esc_html( (int) $x['colli'] . ' / ' . number_format_i18n( (float) $x['peso'], 1 ) ),
				$pdf ? implode( ' ', $pdf ) : '—', // phpcs:ignore
				esc_html( gmdate( 'd/m H:i', strtotime( $x['ora'] ) ) ) . ( empty( $x['stampata'] ) ? '' : '<br><small>stampata ' . esc_html( gmdate( 'd/m H:i', strtotime( $x['stampata'] ) ) ) . '</small>' ), // phpcs:ignore
				( 'aperta' === $x['stato'] ? '<span class="ssfa-pill giallo">da chiudere</span>' : '<span class="ssfa-pill verde">affidata</span>' ) . ( $x['avviso'] ? '<br><small>' . esc_html( $x['avviso'] ) . '</small>' : '' ), // phpcs:ignore
				'aperta' === $x['stato'] ? '<button type="button" class="button button-small ssfa-gls-annulla" data-trk="' . esc_attr( $t ) . '" title="Cancella l\'etichetta su GLS: la spedizione torna al passo 1 – Crea (anche per farla con SDA)">↩️ Annulla</button>' : '' // phpcs:ignore
			);
		};
		$testa = '<thead><tr><td class="check-column"><input type="checkbox" class="ssfa-gls-tutti"></td><th>Spedizione</th><th>Ordine</th><th>Destinatario</th><th class="num">Colli / kg</th><th>Etichetta</th><th>Creata</th><th>Stato</th><th></th></tr></thead><tbody>';

		$conf = '<button type="button" class="button ssfa-conf" data-gls="1" data-tab="%1$s">🧾 Stampa conferme d’ordine</button>';
		$opz  = '<label style="font-size:12px">etichetta <input type="text" class="ssfa-gls-mm" value="' . esc_attr( $mm ) . '" style="width:84px" title="larghezza x altezza in mm, es. 100x150 o 110x120"> mm</label><label style="font-size:12px"><input type="checkbox" class="ssfa-gls-foglio"' . checked( '0' !== (string) get_user_meta( get_current_user_id(), 'ssfa_foglio_ordine', true ), true, false ) . '> + foglio d\'ordine</label>';
		if ( 2 === $passo ) {
			$base  = admin_url( 'admin.php?page=ssfa-etichette&vista=gls&passo=2' );
			$lista = $filtro ? $st : $da;
			printf(
				'<div class="ssfa-barra" data-tab="#ssfa-gls-tab"><select onchange="location.href=this.value"><option value="%s"%s>🖨️ Da stampare (%d)</option><option value="%s"%s>✅ Stampate (%d) – per ristampare</option></select>%s<button type="button" class="button ssfa-gls-b" data-op="zpl">ZPL</button><button type="button" class="button ssfa-gls-b" data-op="%s">%s</button><button type="button" class="button ssfa-gls-b" data-op="elimina">↩️ Annulla etichetta</button>%s</div>',
				esc_attr( $base ),
				selected( $filtro, false, false ),
				count( $da ),
				esc_attr( $base . '&filtro=stampate' ),
				selected( $filtro, true, false ),
				count( $st ),
				$opz, // phpcs:ignore
				$filtro ? 'dastampare' : 'stampate',
				$filtro ? '↺ Rimetti da stampare' : '✔️ Segna come stampate',
				sprintf( $conf, '#ssfa-gls-tab' ) // phpcs:ignore
			);
			echo '<table class="widefat striped ssfa-tab ssfa-gls-t" id="ssfa-gls-tab">' . $testa; // phpcs:ignore
			foreach ( $lista as $t => $x ) {
				$riga( $t, $x, ! $filtro );
			}
			if ( ! $lista ) {
				echo '<tr><td colspan="9">' . ( $filtro ? 'Nessuna etichetta stampata da chiudere.' : 'Nessuna etichetta da stampare.' ) . '</td></tr>';
			}
			echo '</tbody></table><p class="ssfa-sotto">Il pulsante giallo crea il PDF unico alla misura della stampante (con il foglio d\'ordine se spuntato): dopo la stampa le etichette passano al passo 3. Hai già stampato altrove? Usa <strong>✔️ Segna come stampate</strong>.</p>';
		}
		if ( 3 === $passo ) {
			printf( '<div class="ssfa-barra" data-tab="#ssfa-gls-tab2"><button type="button" class="button ssfa-gls-b" data-op="pdf">🖨️ Ristampa PDF</button>%s<button type="button" class="button ssfa-gls-b" data-op="dastampare">↺ Rimetti da stampare</button><button type="button" class="button ssfa-gls-b" data-op="elimina">↩️ Annulla etichetta</button>%s<button type="button" class="button button-primary" id="ssfa-gls-verifica" title="Elenco da stampare e spuntare pacco per pacco mentre il corriere carica, prima di trasmettere">📋 Elenco di verifica</button></div>', $opz, sprintf( $conf, '#ssfa-gls-tab2' ) ); // phpcs:ignore
			echo '<table class="widefat striped ssfa-tab ssfa-gls-t" id="ssfa-gls-tab2">' . $testa; // phpcs:ignore
			foreach ( $st as $t => $x ) {
				$riga( $t, $x, true );
			}
			if ( ! $st ) {
				echo '<tr><td colspan="9">Nessuna etichetta da trasmettere.</td></tr>';
			}
			echo '</tbody></table><p class="ssfa-sotto"><strong>📤 Trasmetti a GLS</strong> chiude la giornata (GLS prende in carico i pacchi) e conferma gli ordini Amazon con il tracking: poi le spedizioni passano in 📦 Affidate e in 📍 Tracking. <strong>↩️ Annulla</strong> (sulla riga o sulle selezionate) la cancella su GLS e la spedizione torna al passo 1 – Crea.</p>';
		}
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $non ); ?>, file = <?php echo wp_json_encode( $url ); ?>;
	var mmDef = <?php echo wp_json_encode( $mm ); ?>, foglioDef = <?php echo wp_json_encode( '0' !== (string) get_user_meta( get_current_user_id(), 'ssfa_foglio_ordine', true ) ); ?>;
	var base = <?php echo wp_json_encode( admin_url( 'admin.php?page=ssfa-etichette&vista=gls' ) ); ?>, oggi = <?php echo wp_json_encode( current_time( 'Y-m-d' ) ); ?>;
	var dist = <?php echo wp_json_encode( admin_url( 'admin-post.php?action=ssfa_distinta&corriere=gls&_wpnonce=' . $non ) ); ?>, aff = <?php echo wp_json_encode( admin_url( 'admin.php?page=ssfa-etichette&vista=affidate' ) ); ?>;
	$('#ssfa-gls-verifica').on('click', function () {
		var t = $('#ssfa-gls-tab2 tbody input:checked').map(function () { return this.value; }).get();
		window.open(dist + '&prima=1' + (t.length ? '&trk=' + t.join(',') : ''), '_blank');
	});
	var nomi = { pdf: '🖨️ PDF unico', zpl: 'ZPL', stampate: '✔️ Segna come stampate', elimina: '↩️ Annulla etichetta', chiudi: '📤 Chiudi giornata', dastampare: '↺ Rimetti da stampare' };
	function scelte(t) { return $(t).find('tbody input:checked').map(function () { return this.value; }).get(); }
	function agg() {
		$('.ssfa-gls-b').each(function () {
			var $b = $(this), n = scelte($b.closest('.ssfa-barra').data('tab')).length, op = $b.data('op');
			var nome = $b.hasClass('ssfa-grande') ? (op === 'pdf' ? '🖨️ Stampa etichette' : '📤 Trasmetti a GLS') : ((op === 'pdf' && $b.closest('.ssfa-barra').data('tab') === '#ssfa-gls-tab2') ? '🖨️ Ristampa PDF' : nomi[op]);
			$b.prop('disabled', !n).text(nome + ' (' + n + ')');
		});
	}
	$(document).on('change', '.ssfa-gls-t input', function () { if ($(this).hasClass('ssfa-gls-tutti')) { $(this).closest('table').find('tbody input').prop('checked', this.checked); } agg(); });
	agg();
	// dopo(r): cosa fare se va a buon fine (es. passare al passo successivo); altrimenti si ricarica la pagina.
	function chiama(d, $b, dopo, male) {
		var $es = $('.ssfa-gls-esito'); $b.prop('disabled', true); $es.text('Attendere…');
		$('html,body').animate({ scrollTop: $es.offset().top - 120 }, 200);
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 300000, data: $.extend({ action: 'ssfa_gls_ws', _ajax_nonce: nonce }, d) }).done(function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? (r.data.msg || r.data) : 'errore'));
			if (r && r.success && dopo) { setTimeout(function () { dopo(r); }, 1500); return; }
			if (!(r && r.success) && male) { male(); }
			setTimeout(function () { location.reload(); }, r && r.success ? 2500 : 6000);
		}).fail(function () { if (male) { male(); } $es.text('❌ errore di rete: ricarica la pagina per vedere cosa è stato fatto'); $b.prop('disabled', false); });
	}
	$('.ssfa-gls-b').on('click', function () {
		var $b = $(this), $br = $b.closest('.ssfa-barra'), t = scelte($br.data('tab')), op = $b.data('op');
		if (!t.length) { return; }
		if (op === 'pdf') {
			var mm = String($('.ssfa-gls-mm').first().val() || '').toLowerCase().replace(/[^0-9x]/g, '');
			var avanti = $br.data('tab') === '#ssfa-gls-tab' && !/filtro=stampate/.test(location.search);
			ssfaStampa(file + '&formato=unico&mm=' + mm + ($('.ssfa-gls-foglio').first().is(':checked') ? '&foglio=1' : '') + '&trk=' + t.join(','), 'et').done(function (ok) {
				// Dopo la stampa si passa da soli al passo 3 – Trasmetti (in diretta solo se è andata in coda).
				if (avanti && (ok || !ssfaDir.on)) { setTimeout(function () { location.href = base + '&passo=3'; }, ok ? 1000 : 3000); }
			});
			return;
		}
		if (op === 'zpl') { window.open(file + '&formato=zpl&trk=' + t.join(','), '_blank'); setTimeout(function () { location.reload(); }, 4000); return; }
		if (op === 'chiudi' && !confirm('Chiudere la giornata e affidare a GLS ' + t.length + ' spedizioni? Dopo la chiusura partono con il ritiro e gli ordini Amazon vengono confermati come spediti, con il tracking GLS (Amazon avvisa il cliente).')) { return; }
		if (op === 'elimina' && !confirm('Annullare ' + t.length + ' etichette GLS (' + t.join(', ') + ')? Vengono cancellate su GLS e le spedizioni tornano al passo 1 – Crea (anche per farle con SDA). Se avevi già chiuso la giornata, avvisa anche la sede GLS.')) { return; }
		if (op === 'chiudi') {
			// La finestra della distinta si apre subito (al clic), così il browser non la blocca; poi si riempie.
			var w = window.open('', 'ssfa-distinta');
			if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Trasmetto a GLS e preparo la distinta…</p>'); }
			chiama({ op: op, trk: t }, $b, function () { if (w) { w.location = dist + '&giorno=' + oggi; } location.href = aff + '&aperto=gls-' + oggi; }, function () { if (w) { w.close(); } });
			return;
		}
		chiama({ op: op, trk: t }, $b);
	});
	$(document).on('click', '.ssfa-gls-annulla', function () {
		var t = String($(this).data('trk')), rif = $.trim($(this).closest('tr').children('td').eq(1).text());
		if (!confirm('Annullare l\'etichetta GLS ' + t + (rif ? ' (ordine ' + rif + ')' : '') + '? Viene cancellata su GLS e la spedizione torna al passo 1 – Crea.')) { return; }
		chiama({ op: 'elimina', trk: [t] }, $(this));
	});
	// Indirizzo della riga "Da sistemare" e prova su GLS: promessa con l'indirizzo se GLS lo riconosce, altrimenti null.
	function destDi($r) { return { indirizzo: $.trim($r.find('.ssfa-fx-ind').val()), localita: $.trim($r.find('.ssfa-fx-loc').val()), cap: $.trim($r.find('.ssfa-fx-cap').val()), provincia: $.trim($r.find('.ssfa-fx-prov').val()) }; }
	function provaRiga($r) {
		var d = $.Deferred(), dest = destDi($r), $es = $r.find('.ssfa-fx-esito').text('Controllo su GLS…');
		$.post(ajaxurl, { action: 'ssfa_gls_ws', _ajax_nonce: nonce, op: 'prova', id: $r.data('id') || 0, dest: dest }, function (x) {
			if (!x || !x.data) { $es.text('❌ errore'); d.resolve(null); return; }
			$es.html((x.success ? '✅ ' : '❌ ') + $('<span>').text(x.data.msg).html());
			var $dl = $r.find('datalist').empty();
			$.each(x.data.sugg || [], function (i, g) { $dl.append($('<option>').attr('value', g)); });
			if (!x.success && x.data.sugg && x.data.sugg.length) { $es.append($('<div>').text('Proposte: ' + x.data.sugg.slice(0, 5).join(' · ') + ' (clicca nel campo via per sceglierle)')); }
			if (x.success && x.data.salvata) { $r.css('background', '#edfaef').find('td').first().append(' <span class="ssfa-pill verde">✅ corretto</span>'); }
			d.resolve(x.success ? dest : null);
		}).fail(function () { $es.text('❌ errore di rete'); d.resolve(null); });
		return d.promise();
	}
	$('.ssfa-gls-rifai').on('click', function () {
		var $b = $(this), $r = $b.closest('tr');
		$b.prop('disabled', true);
		provaRiga($r).then(function (dest) {
			$b.prop('disabled', false);
			if (!dest) { return; }
			if (!confirm('GLS riconosce l\'indirizzo. Creare l\'etichetta con:\n' + dest.indirizzo + ', ' + dest.cap + ' ' + dest.localita + ' (' + dest.provincia + ')?')) { return; }
			chiama({ op: 'genera', ids: [$r.data('id')], peso: $('#ssfa-et-peso').val() || 2, dest: dest }, $b);
		});
	});
	// Tutte insieme: prova una riga alla volta, poi crea in un colpo solo quelle che passano.
	$('#ssfa-gls-fix-tutte').on('click', function () {
		var $b = $(this), righe = $('#ssfa-gls-fix tbody tr').filter(function () { return $(this).find('.ssfa-gls-rifai').length; }).get(), ok = {}, n = 0, no = 0, $es = $('#ssfa-gls-fix-es');
		if (!righe.length) { return; }
		$b.prop('disabled', true);
		(function prossima(i) {
			if (i >= righe.length) {
				$b.prop('disabled', false);
				$es.text(n + ' riconosciute da GLS' + (no ? ', ' + no + ' ancora da correggere' : '') + '.');
				if (!n) { return; }
				if (!confirm('GLS riconosce ' + n + ' indirizzi' + (no ? ' (' + no + ' no: restano qui)' : '') + '. Creare ' + n + ' etichette con gli indirizzi corretti?')) { return; }
				chiama({ op: 'genera', ids: Object.keys(ok), dests: ok, peso: $('#ssfa-et-peso').val() || 2 }, $b);
				return;
			}
			$es.text('Controllo ' + (i + 1) + ' di ' + righe.length + '…');
			provaRiga($(righe[i])).then(function (dest) { if (dest) { ok[$(righe[i]).data('id')] = dest; n++; } else { no++; } prossima(i + 1); });
		})(0);
	});
	$('.ssfa-gls-prova').on('click', function () {
		provaRiga($(this).closest('tr')).then(function (dest) { if (dest) { setTimeout(function () { location.reload(); }, 1800); } });
	});
	$('.ssfa-gls-sda').on('click', function () { chiama({ op: 'sda', id: $(this).data('id') }, $(this)); });
	$(document).on('click', '.ssfa-unisci', function () {
		var $b = $(this), ids = String($b.data('ids') || '').split(',').filter(Boolean), trk = String($b.data('trk') || '').split(',').filter(Boolean), so = String($b.data('so') || '').split(',').filter(Boolean);
		if (!confirm('Fare una sola spedizione GLS per ' + (ids.length + trk.length) + ' ordini dello stesso cliente?' + (trk.length ? '\nPrima viene annullata l\'etichetta già fatta (' + trk.join(', ') + ').' : '') + '\nIl peso è la somma degli ordini; alla trasmissione tutti gli ordini Amazon vengono confermati con lo stesso tracking.')) { return; }
		var unisci = function () { chiama({ op: 'genera', unisci: 1, ids: ids.concat(so), peso: $('#ssfa-et-peso').val() || 2 }, $b, function () { location.href = base + '&passo=2'; }); };
		if (trk.length) { chiama({ op: 'elimina', trk: trk }, $b, unisci); } else { unisci(); }
	});
	$('#ssfa-et-gls, #ssfa-et-gls-stampa').on('click', function () {
		var ids = $('#ssfa-et-att tbody input:checked').map(function () { return this.value; }).get();
		if (!ids.length) { return; }
		var subito = this.id === 'ssfa-et-gls-stampa';
		var no = $('#ssfa-et-att tbody input:checked').filter(function () { return $(this).closest('tr').data('nogls'); }).length;
		if (!confirm('Creare ' + (ids.length - no) + ' etichette GLS' + (subito ? ' e stamparle subito' : '') + '?' + (no ? ' ' + no + ' sono isole: restano per SDA.' : '') + ' Le spedizioni senza peso useranno ' + $('#ssfa-et-peso').val() + ' kg per collo.' + (subito ? '\nSi apre il PDF da stampare e le etichette passano diritte al passo 3 – Trasmetti.' : ''))) { return; }
		if (!subito) {
			chiama({ op: 'genera', ids: ids, peso: $('#ssfa-et-peso').val() }, $(this), function () { location.href = base + '&passo=2'; });
			return;
		}
		// La finestra del PDF si apre subito (al clic), così il browser non la blocca; poi si riempie.
		var dir = window.ssfaDir && ssfaDir.on, w = dir ? null : window.open('', 'ssfa-gls-pdf');
		if (w) { w.document.write('<p style="font-family:Arial;padding:20px">Creo le etichette GLS e preparo il PDF…</p>'); }
		chiama({ op: 'genera', stampa: 1, ids: ids, peso: $('#ssfa-et-peso').val() }, $(this), function (r) {
			var t = (r.data && r.data.trk) || [], u = file + '&formato=unico&mm=' + String(mmDef).replace(/[^0-9x]/g, '') + (foglioDef ? '&foglio=1' : '') + '&trk=' + t.join(',');
			if (dir) { ssfaStampa(u, 'et').done(function (ok) { if (ok) { setTimeout(function () { location.href = base + '&passo=3'; }, /Non create/.test(r.data.msg || '') ? 6000 : 1000); } }); return; }
			if (w) { w.location = u; } else { window.open(u, '_blank'); }
			// Se qualcuna non è stata creata, il messaggio resta a video qualche secondo in più.
			setTimeout(function () { location.href = base + '&passo=3'; }, /Non create/.test(r.data.msg || '') ? 6000 : 0);
		}, function () { if (w) { w.close(); } });
	});
});
</script>
		<?php
	}

	/**
	 * Conferma su Amazon (spedito + tracking GLS) di una spedizione affidata. Restituisce il testo dell'esito
	 * e lo salva nella spedizione ('amz'). Ordini non Amazon o già spediti: nessun invio.
	 */
	public static function conferma_amazon( $t, &$tutte ) {
		$es = self::conferma_rif( $t, $tutte, (string) ( $tutte[ $t ]['rif'] ?? '' ), 'amz' );
		foreach ( (array) ( $tutte[ $t ]['extra'] ?? array() ) as $i => $e ) {
			if ( 0 === strpos( (string) ( $e['amz'] ?? '' ), 'confermato' ) || false !== strpos( (string) ( $e['amz'] ?? '' ), 'già' ) ) {
				continue;
			}
			usleep( 500000 );
			$x = self::conferma_rif( $t, $tutte, (string) $e['rif'], '' );
			$tutte[ $t ]['extra'][ $i ]['amz'] = $x;
			$es .= ' · ' . $e['rif'] . ': ' . $x;
		}
		return $es;
	}

	/** Conferma su Amazon di un ordine ($rif) con il tracking $t. $campo = dove salvare l'esito sulla spedizione ('' = non salvare). */
	/** Conferma su Amazon di un ordine spedito con SDA (LDV creata con l'API Basic): testo dell'esito. */
	public static function conferma_sda( $rif, $ldv ) {
		$tmp = array( $ldv => array( 'chiusa' => current_time( 'mysql', true ) ) );
		return self::conferma_rif( $ldv, $tmp, $rif, '', 'SDA' );
	}

	private static function conferma_rif( $t, &$tutte, $rif, $campo, $corriere = 'GLS' ) {
		$x   = $tutte[ $t ] ?? array();
		if ( ! preg_match( '/^\d{3}-\d{7}-\d{7}$/', $rif ) || ! class_exists( 'SSFA_API' ) ) {
			return 'non è un ordine Amazon';
		}
		$g = SSFA_API::request( 'GET', '/orders/2026-01-01/orders/' . rawurlencode( $rif ), array( 'includedData' => 'FULFILLMENT' ) );
		if ( is_wp_error( $g ) || 200 !== $g['code'] ) {
			return 'Amazon non risponde: ' . SSFA_API::error_text( $g );
		}
		$o  = $g['body']['order'] ?? $g['body'];
		$st = (string) ( $o['fulfillment']['fulfillmentStatus'] ?? '' );
		if ( in_array( $st, array( 'SHIPPED', 'CANCELLED' ), true ) ) {
			$es = 'SHIPPED' === $st ? 'già spedito su Amazon' : 'ordine annullato';
			if ( $campo ) {
				$tutte[ $t ][ $campo ] = $es;
			}
			return $es;
		}
		$art = array();
		foreach ( (array) ( $o['orderItems'] ?? array() ) as $i ) {
			$q = (int) ( $i['fulfillment']['quantityUnfulfilled'] ?? $i['quantityOrdered'] ?? 0 );
			if ( $q > 0 ) {
				$art[] = array( 'orderItemId' => (string) $i['orderItemId'], 'quantity' => $q );
			}
		}
		if ( ! $art ) {
			return 'nessun articolo da confermare';
		}
		$ora = strtotime( (string) ( $x['chiusa'] ?? '' ) ) ?: time();
		$r   = SSFA_API::request(
			'POST',
			'/orders/v0/orders/' . rawurlencode( $rif ) . '/shipmentConfirmation',
			array(),
			array(
				'marketplaceId' => ssfa_settings()['marketplace_id'],
				'packageDetail' => array(
					'packageReferenceId' => '1',
					'carrierCode'        => $corriere,
					'carrierName'        => $corriere,
					'shippingMethod'     => 'Standard',
					'trackingNumber'     => $t,
					'shipDate'           => gmdate( 'Y-m-d\TH:i:s\Z', min( time(), $ora ) ),
					'orderItems'         => $art,
				),
			)
		);
		if ( ! is_wp_error( $r ) && in_array( $r['code'], array( 200, 204 ), true ) ) {
			$es = 'confermato ' . current_time( 'd/m H:i' );
			if ( $campo ) {
				$tutte[ $t ][ $campo ] = $es;
			}
			return $es;
		}
		$e = 'conferma non riuscita: ' . SSFA_API::error_text( $r );
		if ( $campo ) {
			$tutte[ $t ]['amz_err'] = $e;
		}
		return $e;
	}

	/**
	 * Tracking GLS o SDA nell'ordine del sito (colonna "Monitoraggio della spedizione" di Advanced Shipment
	 * Tracking: il cliente lo vede nell'ordine e nelle email). Non lo aggiunge due volte.
	 */
	public static function tracking_ordine( $w, $t, $prov = 'gls-italy' ) {
		if ( ! function_exists( 'ast_insert_tracking_number' ) ) {
			return false;
		}
		foreach ( (array) $w->get_meta( '_wc_shipment_tracking_items' ) as $i ) {
			if ( strtoupper( (string) ( $i['tracking_number'] ?? '' ) ) === strtoupper( $t ) ) {
				return false;
			}
		}
		ast_insert_tracking_number( $w->get_id(), $t, $prov, time(), 0 );
		return true;
	}

	/** Giorno (Y-m-d, fuso del sito) in cui la spedizione è stata affidata a GLS. */
	public static function giorno_affido( $x ) {
		return ! empty( $x['chiusa'] ) ? wp_date( 'Y-m-d', strtotime( $x['chiusa'] . ' UTC' ) ) : substr( (string) $x['data'], 0, 10 );
	}

	/** Spedizioni GLS affidate (giornata chiusa), per la pagina Affidate. */
	public static function affidate() {
		$el  = array_filter( self::elenco(), fn( $x ) => 'aperta' !== $x['stato'] );
		$non = wp_create_nonce( 'ssfa_etichette' );
		$url = admin_url( 'admin-post.php?action=ssfa_gls_file&_wpnonce=' . $non );
		$nc = count( array_filter( $el, fn( $x ) => 0 !== strpos( (string) ( $x['amz'] ?? '' ), 'confermato' ) && false === strpos( (string) ( $x['amz'] ?? '' ), 'già' ) && preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $x['rif'] ) ) );
		printf( '<h2 style="margin-top:24px">🟡 GLS <span class="ssfa-pill verde">%d</span> <small>(ultimi 40 giorni)</small></h2>', count( $el ) );
		echo '<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-gls-amz" disabled>📦 Conferma su Amazon</button><span class="ssfa-gls-esito" style="margin-left:8px"></span></div>';
		if ( $nc ) {
			printf( '<div class="notice notice-warning inline"><p><strong>%d ordini Amazon non ancora confermati</strong> come spediti: sono già selezionati, premi Conferma su Amazon.</p></div>', (int) $nc );
		}
		echo '<table class="widefat striped ssfa-tab" id="ssfa-gls-aff"><thead><tr><td class="check-column"><input type="checkbox" class="ssfa-aff-tutti"></td><th>Spedizione</th><th>Ordine</th><th>Destinatario</th><th class="num">Colli / kg</th><th>Etichetta</th><th>Creata</th><th>Stato</th><th>Amazon</th></tr></thead><tbody>';
		// Raggruppate per giorno di affidamento, con la distinta da far firmare al corriere.
		$per = array();
		foreach ( $el as $t => $x ) {
			$per[ self::giorno_affido( $x ) ][ $t ] = $x;
		}
		krsort( $per );
		foreach ( $per as $g => $gruppo ) {
			printf(
				'<tr class="ssfa-giorno" data-g="gls-' . esc_attr( $g ) . '" style="background:#eef2fb;cursor:pointer"><td></td><td colspan="8"><strong style="font-size:14px"><span class="ssfa-fr">▸</span> 📅 %s</strong> — %d spedizioni · %d colli · %s kg <a class="button button-small" style="margin-left:10px" href="%s" target="_blank">🖨️ Distinta da far firmare</a></td></tr>',
				esc_html( ucfirst( wp_date( 'l d/m/Y', strtotime( $g . ' 12:00' ) ) ) ),
				count( $gruppo ),
				array_sum( array_map( fn( $x ) => (int) $x['colli'], $gruppo ) ),
				esc_html( number_format_i18n( array_sum( array_map( fn( $x ) => (float) $x['peso'], $gruppo ) ), 1 ) ),
				esc_url( admin_url( 'admin-post.php?action=ssfa_distinta&corriere=gls&giorno=' . $g . '&_wpnonce=' . $non ) )
			);
		foreach ( $gruppo as $t => $x ) {
			$gr  = 'gls-' . $g;
			$pdf = array();
			foreach ( (array) $x['pdf'] as $k => $f ) {
				$pdf[] = '<a href="' . esc_url( $url . '&trk=' . $t . '&collo=' . $k ) . '" target="_blank">📄 ' . ( count( $x['pdf'] ) > 1 ? ( $k + 1 ) : 'PDF' ) . '</a>';
			}
			printf(
				'<tr class="ssfa-gr" data-g="' . esc_attr( $gr ) . '" style="display:none"><th class="check-column"><input type="checkbox" value="%2$s"%10$s></th><td><a href="%1$s" target="_blank"><strong>%2$s</strong></a></td><td>%3$s</td><td>%4$s <small>%5$s</small></td><td class="num">%6$s</td><td>%7$s</td><td>%8$s</td><td>%11$s</td><td>%9$s</td></tr>',
				esc_url( SSFA_Spedizioni::link( $t, 'GLS' ) ),
				esc_html( $t ),
				SSFA_Etichette::link_ordine( $x['rif'], (int) ( $x['wc'] ?? 0 ) ), // phpcs:ignore
				esc_html( $x['nome'] ),
				esc_html( $x['loc'] ),
				esc_html( (int) $x['colli'] . ' / ' . number_format_i18n( (float) $x['peso'], 1 ) ),
				$pdf ? implode( ' ', $pdf ) : '—', // phpcs:ignore
				esc_html( gmdate( 'd/m H:i', strtotime( $x['ora'] ) ) ),
				! preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $x['rif'] ) ? '<small>—</small>' : ( 0 === strpos( (string) ( $x['amz'] ?? '' ), 'confermato' ) || false !== strpos( (string) ( $x['amz'] ?? '' ), 'già' ) ? '<span class="ssfa-pill verde">' . esc_html( $x['amz'] ) . '</span>' : '<span class="ssfa-pill rosso">da confermare</span>' . ( ! empty( $x['amz_err'] ) ? '<br><small>' . esc_html( $x['amz_err'] ) . '</small>' : '' ) ), // phpcs:ignore
				preg_match( '/^\d{3}-\d{7}-\d{7}$/', (string) $x['rif'] ) && 0 !== strpos( (string) ( $x['amz'] ?? '' ), 'confermato' ) && false === strpos( (string) ( $x['amz'] ?? '' ), 'già' ) ? ' checked' : '',
				SSFA_Spedizioni::pill_tracking( $t ) ?: '<small style="color:#8c8f94">—</small>' // phpcs:ignore
			);
		}
		}
		if ( ! $el ) {
			echo '<tr><td colspan="9">Nessuna spedizione GLS affidata.</td></tr>';
		}
		echo '</tbody></table>';
		?>
<script>
jQuery(function ($) {
	var nonce = <?php echo wp_json_encode( $non ); ?>;
	function sc() { return $('#ssfa-gls-aff tbody input:checked').map(function () { return this.value; }).get(); }
	function agg() { var n = sc().length; $('#ssfa-gls-amz').prop('disabled', !n).text('📦 Conferma su Amazon (' + n + ')'); }
	$(document).on('change', '#ssfa-gls-aff input', function () { if ($(this).hasClass('ssfa-aff-tutti')) { $('#ssfa-gls-aff tbody input').prop('checked', this.checked); } agg(); });
	agg();
	$('#ssfa-gls-amz').on('click', function () {
		var t = sc(), $b = $(this), $es = $('.ssfa-gls-esito');
		if (!confirm('Confermare su Amazon come spediti ' + t.length + ' ordini, con corriere GLS e il loro tracking? Amazon avvisa il cliente.')) { return; }
		$b.prop('disabled', true); $es.text('Invio ad Amazon…');
		$.ajax({ url: ajaxurl, method: 'POST', timeout: 300000, data: { action: 'ssfa_gls_ws', _ajax_nonce: nonce, op: 'amazon', trk: t } }).done(function (r) {
			$es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore')); setTimeout(function () { location.reload(); }, 6000);
		}).fail(function () { $es.text('❌ errore di rete: ricarica la pagina'); $b.prop('disabled', false); });
	});
});
</script>
		<?php
	}

	/** Pulsante "Svincola" per un pacco GLS in giacenza (pagina Spedizioni). */
	/**
	 * Il cliente ha già scelto su FlexDelivery? Legge la pagina GLS del link salvato (al massimo ogni 2 ore):
	 * "disposizioni fornite … trasferite alla Sede" = già prenotato. Restituisce la data in cui l'ha visto, o ''.
	 */
	public static function flex_prenotato( $trk ) {
		$trk = strtoupper( (string) $trk );
		$fl  = (array) get_option( 'ssfa_gls_flex', array() );
		if ( empty( $fl[ $trk ]['url'] ) ) {
			return '';
		}
		if ( ! empty( $fl[ $trk ]['fatto'] ) ) {
			return $fl[ $trk ]['fatto'];
		}
		if ( get_transient( 'ssfa_flex_ck_' . $trk ) ) {
			return '';
		}
		set_transient( 'ssfa_flex_ck_' . $trk, 1, 2 * HOUR_IN_SECONDS );
		// La pagina reindirizza tenendo la sessione in un cookie; senza lingua del browser risponde in inglese.
		$arg = array( 'timeout' => 15, 'redirection' => 0, 'headers' => array( 'Accept-Language' => 'it-IT,it' ) );
		$r   = wp_remote_get( $fl[ $trk ]['url'], $arg );
		$loc = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' );
		if ( '' !== $loc ) {
			$r = wp_remote_get( 0 === strpos( $loc, '/' ) ? 'https://www.gls-italy.com' . $loc : $loc, $arg + array( 'cookies' => wp_remote_retrieve_cookies( $r ) ) );
		}
		if ( is_wp_error( $r ) || ! preg_match( '/disposizioni fornite sono state trasferite|dispositions have been sent/i', wp_strip_all_tags( wp_remote_retrieve_body( $r ) ) ) ) {
			return '';
		}
		$fl[ $trk ]['fatto'] = current_time( 'Y-m-d H:i' );
		update_option( 'ssfa_gls_flex', $fl, false );
		return $fl[ $trk ]['fatto'];
	}

	/** Primo giorno lavorativo dopo oggi (no sabato, domenica e festività nazionali): per la riconsegna. */
	public static function primo_giorno_utile() {
		$feste = array( '01-01', '01-06', '04-25', '05-01', '06-02', '08-15', '11-01', '12-08', '12-25', '12-26' );
		$t     = current_time( 'timestamp' );
		$anno  = (int) gmdate( 'Y', $t );
		// Lunedì dell'Angelo (Pasqua col metodo di Gauss/Meeus).
		$a      = $anno % 19;
		$b      = intdiv( $anno, 100 );
		$c      = $anno % 100;
		$h      = ( 19 * $a + $b - intdiv( $b, 4 ) - intdiv( $b - intdiv( $b + 8, 25 ) + 1, 3 ) + 15 ) % 30;
		$l      = ( 32 + 2 * ( $b % 4 ) + 2 * intdiv( $c, 4 ) - $h - $c % 4 ) % 7;
		$m      = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$mese   = intdiv( $h + $l - 7 * $m + 114, 31 );
		$giorno = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		$feste[] = gmdate( 'm-d', gmmktime( 0, 0, 0, $mese, $giorno + 1, $anno ) );
		do {
			$t += DAY_IN_SECONDS;
		} while ( (int) gmdate( 'N', $t ) >= 6 || in_array( gmdate( 'm-d', $t ), $feste, true ) );
		return gmdate( 'Y-m-d', $t );
	}

	public static function bottone_svincolo( $p ) {
		if ( ! self::attivo() || false === stripos( (string) ( $p['corriere'] ?? '' ), 'gls' ) ) {
			return '';
		}
		// Oltre alle giacenze: pacchi FlexDelivery fermi in sede dopo il primo passaggio ("prenotare la consegna")
		// o con indirizzo errato. GLS non ha un servizio a parte: si usa la stessa disposizione (svincolo).
		$flex = 'problema' === ( $p['stato'] ?? '' ) && preg_match( '/assente|prenotare la consegna|programmare la riconsegna|indirizzo errato|indirizzo insufficiente/i', (string) ( $p['evento'] ?? '' ) );
		if ( 'giacenza' !== ( $p['stato'] ?? '' ) && ! $flex ) {
			return '';
		}
		$fatto = self::svincolato( $p['tracking'] );
		if ( $fatto ) {
			return '<div style="margin-top:6px"><span class="ssfa-pill verde">' . ( empty( $fatto['altrove'] ) ? ( $flex ? 'consegna prenotata ' : 'svincolo inviato ' ) : 'già svincolata, vista il ' ) . esc_html( gmdate( 'd/m H:i', strtotime( $fatto['data'] ) ) ) . '</span></div>';
		}
		static $js = false;
		$out = '';
		if ( ! $js ) {
			$js  = true;
			$out = '<script>jQuery(function($){if(window.ssfaSvincolo){return;}window.ssfaSvincolo=1;$(document).on("click",".ssfa-svincola",function(){$(this).next(".ssfa-svf").toggle();});'
				. '$(document).on("click",".ssfa-svinvia",function(){var $f=$(this).closest(".ssfa-svf"),t=$f.data("trk"),tipo=$f.find("select").val(),d=$f.find("input[type=date]").val();'
				. 'if(tipo==="1"&&!d){alert("Scegli la data di riconsegna.");return;}'
				. 'var txt={"1":"riconsegna allo stesso indirizzo"+(d?" il "+d:""),"7":"il cliente ritira in sede GLS","3":"reso al mittente"}[tipo];'
				. 'if(!confirm("Inviare a GLS la disposizione per la spedizione "+t+": "+txt+"?"))return;var $b=$(this).prop("disabled",true),$es=$f.find(".ssfa-svesito").text("Invio…");'
				. '$.post(ajaxurl,{action:"ssfa_gls_ws",_ajax_nonce:$f.data("n"),op:"svincolo",trk:t,tipo:tipo,data:d,tel:$f.find(".ssfa-svtel").val(),note:$f.find(".ssfa-svnote").val()},function(r){$es.text((r&&r.success?"✅ ":"❌ ")+(r&&r.data?r.data:"errore"));if(!(r&&r.success)){$b.prop("disabled",false);}}).fail(function(){$es.text("❌ errore di rete");$b.prop("disabled",false);});});});</script>';
		}
		// Telefono per il preavviso: quello del cliente, o quello salvato con l'etichetta.
		$tel = preg_replace( '/\D/', '', (string) ( ( $p['tel_cli'] ?? '' ) ?: ( ( (array) get_option( 'ssfa_so_tel', array() ) )[ strtoupper( (string) $p['tracking'] ) ]['tel'] ?? '' ) ) );
		$tel = ( 12 === strlen( $tel ) && 0 === strpos( $tel, '39' ) ) ? substr( $tel, 2 ) : $tel;
		if ( $flex && ( $vista = self::flex_prenotato( $p['tracking'] ) ) ) { // phpcs:ignore
			// Il cliente ha già scelto su FlexDelivery: niente altre disposizioni (si sovrapporrebbero alla sua).
			$fl = ( (array) get_option( 'ssfa_gls_flex', array() ) )[ strtoupper( (string) $p['tracking'] ) ]['url'] ?? '';
			return '<div style="margin-top:6px"><span class="ssfa-pill verde" title="Le disposizioni del cliente sono passate alla sede GLS: il tracking si aggiorna quando la sede le elabora">✅ FlexDelivery già prenotato dal cliente</span> <a href="' . esc_url( $fl ) . '" target="_blank" rel="noopener" style="font-size:11px">vedi</a><br><small style="color:#646970">visto il ' . esc_html( gmdate( 'd/m H:i', strtotime( $vista ) ) ) . '</small></div>';
		}
		$fx = '';
		if ( $flex ) {
			// FlexDelivery: la pagina GLS con tutte le opzioni si apre solo col link personale dell'email.
			$fl = ( (array) get_option( 'ssfa_gls_flex', array() ) )[ strtoupper( (string) $p['tracking'] ) ]['url'] ?? '';
			$fx = ( $fl
				? '<a class="button button-small button-primary" href="' . esc_url( $fl ) . '" target="_blank" rel="noopener" title="Pagina GLS per scegliere data, punto di ritiro o altre opzioni">📅 FlexDelivery</a>'
				: '<button type="button" class="button button-small ssfa-flex-incolla" data-trk="' . esc_attr( strtoupper( $p['tracking'] ) ) . '" data-n="' . esc_attr( wp_create_nonce( 'ssfa_etichette' ) ) . '" data-sc="' . ( 'amazon' === ( $p['canale'] ?? '' ) ? esc_url( 'https://sellercentral.amazon.it/messaging/inbox-v3?fi=search&ss=' . rawurlencode( (string) $p['ordine'] ) ) : '' ) . '" title="Apre i Messaggi acquirente dell\'ordine: incolla l\'email GLS «abbiamo provato a consegnare» e si apre la pagina GLS per scegliere la consegna">📅 FlexDelivery</button>' );
			static $jsf = false;
			if ( ! $jsf ) {
				$jsf  = true;
				$out .= '<script>jQuery(function($){if(window.ssfaFlex){return;}window.ssfaFlex=1;$(document).on("click",".ssfa-flex-incolla",function(){var $b=$(this);if($b.data("sc")){window.open($b.data("sc"),"ssfa-sc");}var t=prompt(($b.data("sc")?"Ho aperto i Messaggi acquirente di questo ordine su Seller Central: apri l\'email GLS «abbiamo provato a consegnare», copiala e incollala qui":"Incolla l\'email GLS «abbiamo provato a consegnare» (o solo il link flexdelivery)")+" — spedizione "+$b.data("trk")+":","");if(!t)return;var w=window.open("","_blank");'
					. '$.post(ajaxurl,{action:"ssfa_gls_ws",_ajax_nonce:$b.data("n"),op:"flex",trk:$b.data("trk"),testo:t},function(r){if(r&&r.success){if(w){w.location=r.data;}$b.replaceWith($("<a class=\"button button-small button-primary\" target=\"_blank\" rel=\"noopener\">📅 FlexDelivery</a>").attr("href",r.data));}else{if(w){w.close();}alert(r&&r.data?r.data:"Errore");}}).fail(function(){if(w){w.close();}alert("Errore di rete");});});});</script>';
			}
		}
		return $out . sprintf(
			// Pulsanti affiancati; il modulo si apre sotto, in un riquadro con le etichette dei campi.
			'<div style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px;align-items:center">%8$s<button type="button" class="button button-small ssfa-svincola">%5$s</button>'
			. '<div class="ssfa-svf" data-trk="%1$s" data-n="%2$s" style="display:none;flex-basis:100%%;min-width:220px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;padding:8px;font-size:12px">'
			. '<label style="display:block">Cosa fare<select style="display:block;width:100%%;margin-top:2px"><option value="1">Riconsegna stesso indirizzo</option><option value="7">Il cliente ritira in sede GLS</option><option value="3">Reso al mittente</option></select></label>'
			. '<label style="display:block;margin-top:6px">Data riconsegna<input type="date" min="%3$s" value="%3$s" style="display:block;margin-top:2px"></label>'
			. '<label style="display:block;margin-top:6px">Telefono per il preavviso<input type="text" class="ssfa-svtel" value="%4$s" style="display:block;width:100%%;margin-top:2px"></label>'
			. '<label style="display:block;margin-top:6px">Note per GLS (max 65)<input type="text" class="ssfa-svnote" maxlength="65" placeholder="%6$s" style="display:block;width:100%%;margin-top:2px"></label>'
			. '<div style="margin-top:8px"><button type="button" class="button button-primary button-small ssfa-svinvia">%7$s</button> <span class="ssfa-svesito"></span></div></div></div>',
			esc_attr( strtoupper( $p['tracking'] ) ),
			esc_attr( wp_create_nonce( 'ssfa_etichette' ) ),
			esc_attr( self::primo_giorno_utile() ),
			esc_attr( $tel ),
			$flex ? '📅 Prenota consegna' : '🔓 Svincola giacenza',
			esc_attr( $flex ? 'note per GLS (es. citofono, orari, civico corretto)' : 'note per GLS (facoltative)' ),
			$flex ? 'Prenota con GLS' : 'Invia svincolo',
			$fx
		);
	}
}
