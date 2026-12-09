<?php
/**
 * Lettura delle spedizioni dal portale spedireonline.net (Business Service Srl / Kipoint),
 * con l'accesso del venditore: destinatario, chi ha ritirato, misure rilevate e storico completo.
 * Con il token API (BSSI-TokenKey) il tracking si legge dalle API ufficiali, 50 pacchi per chiamata;
 * il login al portale resta come riserva e per il telefono del destinatario.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Spedireonline {

	const BASE = 'https://web.spedireonline.cloud/globaltrs/';

	public static function attivo() {
		$s = ssfa_settings();
		return '' !== $s['so_email'] && '' !== $s['so_password'];
	}

	const API = 'https://web.spedireonline.cloud/globaltrs/TRACKING-WS-WEB/rest/TrackingRSService';

	public static function api_attiva() {
		return '' !== (string) ( ssfa_settings()['so_token'] ?? '' );
	}

	/** Chiamata al tracking ufficiale: array di LDV (max 50) => risposta decodificata. */
	private static function api_chiama( $ldv ) {
		$r = wp_remote_post(
			self::API,
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'BSSI-TokenKey' => self::decifra( ssfa_settings()['so_token'] ),
				),
				'body'    => wp_json_encode( array( 'datiSpedizione' => array_map( fn( $l ) => array( 'shipNumber' => (string) $l, 'ultimoStato' => 'N' ), array_values( $ldv ) ) ) ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$b    = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 403 === $code ) {
			return new WP_Error( 'ssfa_so_api', 'Token API non valido o non abilitato (' . ( $b['Message'] ?? '403' ) . ').' );
		}
		if ( 200 !== $code || ! is_array( $b ) ) {
			return new WP_Error( 'ssfa_so_api', 'API spedireonline non raggiungibile (HTTP ' . $code . ').' );
		}
		if ( 'KO' === ( $b['outcome'] ?? '' ) ) {
			return new WP_Error( 'ssfa_so_api', 'API spedireonline: ' . ( $b['messages']['messages'][0]['message'] ?? $b['messages']['messages'][0]['code'] ?? 'errore' ) );
		}
		return $b;
	}

	/** Id spedizione spedireonline di una LDV (dal tracking ufficiale), 0 se non trovato. */
	public static function id_spedizione( $ldv ) {
		$b = self::api_chiama( array( (string) $ldv ) );
		return is_wp_error( $b ) ? 0 : (int) ( $b['spedizione'][0]['idSpedizione'] ?? 0 );
	}

	/** Id spedizione di più LDV (50 per chiamata al tracking): ldv => id. */
	public static function id_spedizioni( $ldv ) {
		$m = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', (array) $ldv ) ) ), 50 ) as $pezzo ) {
			$b = self::api_chiama( $pezzo );
			foreach ( is_wp_error( $b ) ? array() : (array) ( $b['spedizione'] ?? array() ) as $s ) {
				if ( ! empty( $s['idSpedizione'] ) ) {
					$m[ strtoupper( (string) ( $s['shipNumber'] ?? $s['idLdv'] ?? '' ) ) ] = (int) $s['idSpedizione'];
				}
			}
		}
		return $m;
	}

	/** Verifica il token con una richiesta senza spedizioni reali. */
	public static function api_prova() {
		$b = self::api_chiama( array( '0' ) );
		return is_wp_error( $b ) ? $b : true;
	}

	/**
	 * Eventi di una LDV dalle API, nello stesso formato di eventi(). Legge insieme fino a 50 pacchi SDA
	 * in coda nel controllo spedizioni e tiene le risposte 20 minuti (limite: 85 chiamate l'ora).
	 */
	public static function api_eventi( $ldv, $lotto = true ) {
		$cache = get_transient( 'ssfa_so_api' );
		$cache = is_array( $cache ) ? $cache : array();
		if ( ! isset( $cache[ $ldv ] ) ) {
			$lista = array( $ldv );
			if ( $lotto && class_exists( 'SSFA_Spedizioni' ) ) {
				$d = SSFA_Spedizioni::dati();
				foreach ( (array) ( $d['coda'] ?? array() ) as $k ) {
					$p = $d['pacchi'][ $k ] ?? null;
					if ( $p && $p['tracking'] && ! isset( $cache[ $p['tracking'] ] ) && preg_match( '/\bsda\b|poste/i', (string) $p['corriere'] ) ) {
						$lista[] = $p['tracking'];
					}
				}
				$lista = array_slice( array_values( array_unique( $lista ) ), 0, 50 );
			}
			$b = self::api_chiama( $lista );
			if ( is_wp_error( $b ) ) {
				return $b;
			}
			foreach ( $lista as $l ) {
				$cache[ $l ] = null; // nessun risultato per questa LDV
			}
			foreach ( (array) ( $b['spedizione'] ?? array() ) as $sp ) {
				$chiavi = array_filter( array_merge( array( $sp['shipNumber'] ?? '' ), array_column( (array) ( $sp['colli'] ?? array() ), 'idLdv' ) ) );
				foreach ( $chiavi as $c ) {
					if ( in_array( $c, $lista, true ) ) {
						$cache[ $c ] = self::api_formato( $sp );
					}
				}
			}
			set_transient( 'ssfa_so_api', $cache, 20 * MINUTE_IN_SECONDS );
		}
		return $cache[ $ldv ] ?? new WP_Error( 'ssfa_so_api', 'Spedizione non trovata nelle API.' );
	}

	/** Risposta API di una spedizione => ev (data, luogo, stato, note), citta, tel, prova. */
	private static function api_formato( $sp ) {
		$dt  = fn( $x ) => preg_match( '/^(\d{4})-(\d\d)-(\d\d)[ T](\d\d:\d\d)/', (string) $x, $m ) ? "$m[3]/$m[2]/$m[1] $m[4]" : (string) $x;
		$ev  = array();
		foreach ( (array) ( $sp['tracking'] ?? array() ) as $t ) {
			$ev[] = array( $dt( $t['data'] ?? '' ), (string) ( $t['filiale'] ?? $t['luogo'] ?? '' ), ucfirst( mb_strtolower( trim( (string) ( $t['descrizioneStato'] ?? $t['stato'] ?? '' ) ) ) ), ! empty( $t['firma'] ) ? 'Firma: ' . $t['firma'] : '' );
		}
		usort( $ev, fn( $a, $b ) => strcmp( self::ordinabile( $b[0] ), self::ordinabile( $a[0] ) ) );
		// Le bandierine della spedizione valgono più della descrizione dell'ultimo evento.
		if ( $ev ) {
			$t = mb_strtolower( $ev[0][2] );
			if ( ! empty( $sp['consegnata'] ) && false === strpos( $t, 'consegnat' ) ) {
				$ev[0][2] = 'Consegnata';
			} elseif ( ! empty( $sp['inReso'] ) && false === strpos( $t, 'reso' ) ) {
				$ev[0][2] = 'Reso al mittente – ' . $ev[0][2];
			} elseif ( ! empty( $sp['inGiacenza'] ) && false === strpos( $t, 'giacen' ) ) {
				$ev[0][2] = 'In giacenza – ' . $ev[0][2];
			}
		}
		$de = (array) ( $sp['destinatario'] ?? array() );
		$p  = array(
			'Destinatario'    => (string) ( $de['ragioneSociale'] ?? $de['intestatario'] ?? '' ),
			'Indirizzo'       => (string) ( $de['indirizzo'] ?? '' ),
			'CAP'             => (string) ( $de['cap'] ?? '' ),
			'Località'        => (string) ( $de['localita'] ?? '' ),
			'Provincia'       => (string) ( $de['provincia'] ?? '' ),
			'Telefono'        => (string) ( $de['telefono'] ?? $de['cellulare'] ?? '' ),
			'Email'           => (string) ( $de['email'] ?? '' ),
			'Riferimento'     => (string) ( $sp['numRifInterno'] ?? '' ),
			'Partita il'      => (string) ( $sp['dataPartenza'] ?? '' ),
			'Consegnata il'   => (string) ( $sp['dataConsegna'] ?? '' ),
			'Firma'           => (string) ( array_values( array_filter( array_column( (array) ( $sp['tracking'] ?? array() ), 'firma' ) ) )[0] ?? '' ),
			'Colli'           => isset( $sp['numeroColli'] ) ? (string) $sp['numeroColli'] : '',
			'Peso dichiarato' => isset( $sp['pesoDichiarato'] ) ? $sp['pesoDichiarato'] . ' kg' : '',
			'Corriere'        => 'SDA (API spedireonline)',
		);
		$p = array_filter( $p, 'strlen' );
		return array(
			'ev'    => $ev,
			'citta' => trim( ( $p['Località'] ?? '' ) . ( ! empty( $p['CAP'] ) ? ' (' . $p['CAP'] . ')' : '' ) ),
			'tel'   => '',
			'prova' => $p,
		);
	}

	/* ---------- Password cifrata con le chiavi di WordPress ---------- */

	private static function chiave() {
		return hash( 'sha256', ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' ), true );
	}

	public static function cifra( $testo ) {
		if ( '' === $testo || ! function_exists( 'openssl_encrypt' ) ) {
			return $testo;
		}
		$iv = random_bytes( 16 );
		return 'enc:' . base64_encode( $iv . openssl_encrypt( $testo, 'aes-256-cbc', self::chiave(), OPENSSL_RAW_DATA, $iv ) );
	}

	public static function decifra( $v ) {
		if ( 0 !== strpos( (string) $v, 'enc:' ) ) {
			return (string) $v;
		}
		$b = base64_decode( substr( $v, 4 ) );
		return (string) openssl_decrypt( substr( $b, 16 ), 'aes-256-cbc', self::chiave(), OPENSSL_RAW_DATA, substr( $b, 0, 16 ) );
	}

	/* ---------- Accesso ---------- */

	private static function unisci_cookie( $vecchi, $risposta ) {
		$tutti = array();
		foreach ( array_merge( (array) $vecchi, (array) wp_remote_retrieve_cookies( $risposta ) ) as $c ) {
			$tutti[ $c->name ] = $c;
		}
		return array_values( $tutti );
	}

	/** Entra nel portale e salva i cookie della sessione. */
	public static function login() {
		$s  = ssfa_settings();
		$ua = 'Mozilla/5.0 (compatible; SellerSync)';
		$g  = wp_remote_get(
			self::BASE . 'Account/Login',
			array(
				'timeout'    => 20,
				'user-agent' => $ua,
			)
		);
		if ( is_wp_error( $g ) ) {
			return $g;
		}
		$campi = array();
		preg_match_all( '/<input[^>]+type="hidden"[^>]*>/i', wp_remote_retrieve_body( $g ), $m );
		foreach ( $m[0] as $in ) {
			if ( preg_match( '/name="([^"]+)"/', $in, $n ) ) {
				$campi[ $n[1] ] = preg_match( '/value="([^"]*)"/', $in, $v ) ? html_entity_decode( $v[1] ) : '';
			}
		}
		$campi['__EVENTTARGET']                = 'ctl00$MainContent$ctl03';
		$campi['ctl00$MainContent$Email']      = $s['so_email'];
		$campi['ctl00$MainContent$Password']   = self::decifra( $s['so_password'] );
		$campi['ctl00$MainContent$RememberMe'] = 'on';
		$cookie                                = self::unisci_cookie( array(), $g );
		$p                                     = wp_remote_post(
			self::BASE . 'Account/Login',
			array(
				'timeout'     => 25,
				'user-agent'  => $ua,
				'redirection' => 0,
				'cookies'     => $cookie,
				'body'        => $campi,
			)
		);
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$cookie = self::unisci_cookie( $cookie, $p );
		$dove   = (string) wp_remote_retrieve_header( $p, 'location' );
		if ( 302 !== (int) wp_remote_retrieve_response_code( $p ) || false !== stripos( $dove, 'Login' ) ) {
			return new WP_Error( 'ssfa_so', 'Accesso a spedireonline non riuscito: controlla email e password.' );
		}
		set_transient( 'ssfa_so_cookie', $cookie, 6 * HOUR_IN_SECONDS );
		return $cookie;
	}

	/** Pagina di una lettera di vettura (rientra da solo se la sessione è scaduta). */
	private static function pagina( $ldv ) {
		$cookie = get_transient( 'ssfa_so_cookie' );
		for ( $giro = 0; $giro < 2; $giro++ ) {
			if ( ! $cookie ) {
				$cookie = self::login();
				if ( is_wp_error( $cookie ) ) {
					return $cookie;
				}
			}
			$r = wp_remote_get(
				self::BASE . 'WebFormTrack?ldv=' . rawurlencode( $ldv ),
				array(
					'timeout'     => 25,
					'user-agent'  => 'Mozilla/5.0 (compatible; SellerSync)',
					'redirection' => 0,
					'cookies'     => $cookie,
				)
			);
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$h = wp_remote_retrieve_body( $r );
			if ( 200 === (int) wp_remote_retrieve_response_code( $r ) && false !== strpos( $h, 'Destinatario' ) && false === strpos( $h, 'fase: avvio' ) ) {
				return $h;
			}
			delete_transient( 'ssfa_so_cookie' );
			$cookie = null;
		}
		return new WP_Error( 'ssfa_so', 'Spedizione non leggibile su spedireonline.' );
	}

	/* ---------- Lettura dei dati ---------- */

	/** Stesso formato di SSFA_Spedizioni::eventi_gls(): ev (data, luogo, stato, note), citta, tel, prova. */
	public static function eventi( $ldv ) {
		$h = self::pagina( $ldv );
		if ( is_wp_error( $h ) ) {
			return $h;
		}
		$out = array(
			'ev'    => array(),
			'citta' => '',
			'tel'   => '',
			'prova' => array(),
		);
		// Storico: righe della tabella Data | Filiale | Id filiale | Descrizione.
		if ( preg_match_all( '/<tr>\s*<th[^>]*>[^<]*<\/th>\s*<td>([^<]+)<\/td>\s*<td>([^<]*)<\/td>\s*<td>([^<]*)<\/td>\s*<td>([^<]*)<\/td>/i', $h, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $r ) {
				$out['ev'][] = array( preg_replace( '/:\d\d$/', '', trim( $r[1] ) ), trim( html_entity_decode( $r[2] ) ), ucfirst( strtolower( trim( html_entity_decode( $r[4] ) ) ) ), '' );
			}
		}
		// Testo a righe per i campi con etichetta.
		$t = preg_replace( '/<(br|\/div|\/p|\/tr|\/td|\/th|\/h\d|hr)[^>]*>/i', "\n", preg_replace( '/<(script|style)\b.*?<\/\1>/is', '', $h ) );
		$l = array_values( array_filter( array_map( fn( $x ) => trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $x ) ) ) ), explode( "\n", $t ) ), 'strlen' ) );
		$i = array_search( 'Destinatario', $l, true );
		$p = array();
		if ( false !== $i ) {
			$p['Destinatario'] = $l[ $i + 1 ] ?? '';
			$ind               = array();
			for ( $k = $i + 2; $k < count( $l ) && ! preg_match( '/^Colli:/', $l[ $k ] ); $k++ ) {
				$x = $l[ $k ];
				if ( preg_match( '/^Email:\s*(.+)$/i', $x, $e ) ) {
					$p['Email'] = trim( $e[1] );
				} elseif ( preg_match( '/^Cell:\s*([+\d ]+)/i', $x, $e ) ) {
					$p['Telefono'] = trim( $e[1] );
				} elseif ( preg_match( '/^\d{5}$/', $x ) ) {
					$p['CAP'] = $x;
				} elseif ( isset( $p['CAP'] ) && ! isset( $p['Località'] ) ) {
					$p['Località'] = $x;
				} elseif ( isset( $p['Località'] ) && preg_match( '/^[A-Z]{2}$/', $x ) ) {
					$p['Provincia'] = $x;
				} elseif ( ! isset( $p['CAP'] ) && ! preg_match( '/whatsapp|telegram/i', $x ) ) {
					$ind[] = $x;
				}
			}
			// Senza CAP: le ultime righe sono città e sigla provincia.
			if ( ! isset( $p['CAP'] ) && count( $ind ) >= 3 && preg_match( '/^[A-Z]{2}$/', end( $ind ) ) ) {
				$p['Provincia'] = array_pop( $ind );
				$p['Località']  = array_pop( $ind );
			}
			$p['Indirizzo'] = implode( ', ', $ind );
		}
		$cerca = function ( $etichetta ) use ( $l ) {
			foreach ( $l as $x ) {
				if ( 0 === stripos( $x, $etichetta ) ) {
					return trim( substr( $x, strlen( $etichetta ) ) );
				}
			}
			return '';
		};
		$p['Riferimento']           = $cerca( 'Riferimento spedizione:' );
		$p['Nominativo comunicato'] = $cerca( 'Nominativo comunicato:' );
		$p['Mancata consegna']      = $cerca( 'Mancata consegna:' );
		$mis                        = array_search( 'Misure registrate', $l, true );
		if ( false !== $mis ) {
			$v = array();
			foreach ( array_slice( $l, $mis + 1, 6 ) as $x ) {
				if ( preg_match( '/^(Colli|Peso|Larg|Prof|Alt):\s*(.+)$/', $x, $e ) ) {
					$v[] = $e[1] . ' ' . $e[2];
				}
			}
			$p['Misure rilevate'] = implode( ', ', $v );
		}
		$p['Corriere'] = 'SDA (da spedireonline.net)';
		$out['prova']  = array_filter( $p, 'strlen' );
		$out['citta']  = trim( ( $p['Località'] ?? '' ) . ( ! empty( $p['CAP'] ) ? ' (' . $p['CAP'] . ')' : '' ) );
		usort( $out['ev'], fn( $a, $b ) => strcmp( self::ordinabile( $b[0] ), self::ordinabile( $a[0] ) ) );
		return $out;
	}

	private static function ordinabile( $dt ) {
		return preg_match( '/^(\d\d)\/(\d\d)\/(\d{4})(.*)$/', $dt, $m ) ? "$m[3]-$m[2]-$m[1]$m[4]" : $dt;
	}
}
