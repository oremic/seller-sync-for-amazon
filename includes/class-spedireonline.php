<?php
/**
 * Lettura delle spedizioni dal portale spedireonline.net (Business Service Srl / Kipoint),
 * con l'accesso del venditore: destinatario, chi ha ritirato, misure rilevate e storico completo.
 * Provvisorio finché il portale non offre un'API.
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

	private static function decifra( $v ) {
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
