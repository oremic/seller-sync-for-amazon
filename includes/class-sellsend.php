<?php
/**
 * GLS Sell&Send 2.0 (sellsend2.gls-italy.com) con l'accesso del venditore:
 * telefono e nome del destinatario di una spedizione GLS, per chiamare il cliente
 * quando c'è un problema di consegna. Si legge solo per i pacchi con problemi.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Sellsend {

	const BASE = 'https://sellsend2.gls-italy.com/';
	const UA   = 'Mozilla/5.0 (compatible; SellerSync)';

	public static function attivo() {
		$s = ssfa_settings();
		return '' !== $s['ss_email'] && '' !== $s['ss_password'];
	}

	private static function cookie( $vecchi, $risposta ) {
		$tutti = array();
		foreach ( array_merge( (array) $vecchi, (array) wp_remote_retrieve_cookies( $risposta ) ) as $c ) {
			$tutti[ $c->name ] = $c;
		}
		return array_values( $tutti );
	}

	/** Entra in Sell&Send e salva i cookie della sessione. */
	public static function login() {
		$s = ssfa_settings();
		$g = wp_remote_get(
			self::BASE,
			array(
				'timeout'    => 20,
				'user-agent' => self::UA,
			)
		);
		if ( is_wp_error( $g ) ) {
			return $g;
		}
		$campi  = array(
			'act'                     => 'login',
			'storeden_instance_value' => '',
			'sictransit'              => preg_match( '/name="sictransit"\s+value="([^"]*)"/', wp_remote_retrieve_body( $g ), $m ) ? $m[1] : '',
			'email'                   => $s['ss_email'],
			'password'                => SSFA_Spedireonline::decifra( $s['ss_password'] ),
		);
		$cookie = self::cookie( array(), $g );
		$p      = wp_remote_post(
			self::BASE . 'ACT',
			array(
				'timeout'     => 25,
				'user-agent'  => self::UA,
				'redirection' => 0,
				'cookies'     => $cookie,
				'headers'     => array( 'X-Requested-With' => 'XMLHttpRequest' ),
				'body'        => $campi,
			)
		);
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$cookie = self::cookie( $cookie, $p );
		// Verifica: con la sessione valida l'elenco spedizioni risponde con righe, non con il modulo di accesso.
		if ( is_wp_error( self::lista( '', $cookie ) ) ) {
			return new WP_Error( 'ssfa_ss', 'Accesso a Sell&Send non riuscito: controlla email e password.' );
		}
		set_transient( 'ssfa_ss_cookie', $cookie, 6 * HOUR_IN_SECONDS );
		return $cookie;
	}

	private static function lista( $cerca, $cookie ) {
		$r = wp_remote_get(
			self::BASE . 'trackList?corriereID=0&canaleID=0&status=-1&all=1&sort=O.nome&tiposort=ASC&hh=840&righe=0&cerca=' . rawurlencode( $cerca ),
			array(
				'timeout'     => 25,
				'user-agent'  => self::UA,
				'redirection' => 0,
				'cookies'     => $cookie,
				'headers'     => array( 'X-Requested-With' => 'XMLHttpRequest' ),
			)
		);
		$h = is_wp_error( $r ) ? '' : wp_remote_retrieve_body( $r );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) || false !== stripos( $h, 'loginForm' ) || preg_match( '/^\s*session expired/i', wp_strip_all_tags( $h ) ) ) {
			return new WP_Error( 'ssfa_ss', 'Sessione Sell&Send non valida.' );
		}
		return $h;
	}

	/** Telefono e nome del destinatario di una spedizione GLS (cerca per numero di tracking). */
	public static function destinatario( $tracking ) {
		$cookie = get_transient( 'ssfa_ss_cookie' );
		$h      = null;
		for ( $giro = 0; $giro < 2; $giro++ ) {
			if ( ! $cookie ) {
				$cookie = self::login();
				if ( is_wp_error( $cookie ) ) {
					return $cookie;
				}
			}
			$h = self::lista( $tracking, $cookie );
			if ( ! is_wp_error( $h ) ) {
				break;
			}
			delete_transient( 'ssfa_ss_cookie' );
			$cookie = null;
		}
		if ( is_wp_error( $h ) ) {
			return $h;
		}
		if ( ! preg_match( '/data-id="(\d+)"/', $h, $m ) ) {
			return new WP_Error( 'ssfa_ss', 'Spedizione non trovata su Sell&Send.' );
		}
		$r = wp_remote_get(
			self::BASE . 'track?id=' . $m[1],
			array(
				'timeout'    => 25,
				'user-agent' => self::UA,
				'cookies'    => $cookie,
				'headers'    => array( 'X-Requested-With' => 'XMLHttpRequest' ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		// Testo a righe: "Tel: 39…", "Utente: Nome Cognome" (etichetta e valore anche su righe separate).
		$t      = preg_replace( '/<(br|\/div|\/p|\/span|\/label|\/td|\/li|\/h\d)[^>]*>/i', "\n", preg_replace( '/<(script|style)\b.*?<\/\1>/is', '', wp_remote_retrieve_body( $r ) ) );
		$l      = array_values( array_filter( array_map( fn( $x ) => trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $x ) ) ) ), explode( "\n", $t ) ), 'strlen' ) );
		$valore = function ( $etichetta ) use ( $l ) {
			foreach ( $l as $i => $x ) {
				if ( preg_match( '/^' . $etichetta . '\s*:\s*(.*)$/iu', $x, $v ) ) {
					return '' !== trim( $v[1] ) ? trim( $v[1] ) : ( $l[ $i + 1 ] ?? '' );
				}
			}
			return '';
		};
		$tel = preg_replace( '/[^\d+]/', '', $valore( 'Tel' ) );
		// Date di lavorazione: "Transmitted 23/11/26 15:34:57" = distinta trasmessa a GLS (pacco affidato).
		$data = function ( $etichetta ) use ( $l ) {
			foreach ( $l as $i => $x ) {
				$riga = preg_match( '/^' . $etichetta . '\b\s*(.*)$/i', $x, $v ) ? ( '' !== trim( $v[1] ) ? $v[1] : ( $l[ $i + 1 ] ?? '' ) ) : '';
				if ( preg_match( '/(\d\d)\/(\d\d)\/(\d\d)\s+(\d\d:\d\d)/', $riga, $d ) ) {
					return "20$d[3]-$d[2]-$d[1] $d[4]";
				}
			}
			return '';
		};
		return array(
			'tel'       => strlen( preg_replace( '/\D/', '', $tel ) ) >= 8 ? $tel : '',
			'nome'      => $valore( 'Utente' ),
			'creata'    => $data( 'Label Created' ),
			'trasmessa' => $data( 'Transmitted' ),
		);
	}

	/** Pagina di Sell&Send con la sessione salvata (rientra una volta se è scaduta). Testo o WP_Error. */
	private static function pagina( $percorso ) {
		$cookie = get_transient( 'ssfa_ss_cookie' );
		for ( $giro = 0; $giro < 2; $giro++ ) {
			if ( ! $cookie ) {
				$cookie = self::login();
				if ( is_wp_error( $cookie ) ) {
					return $cookie;
				}
			}
			$r = wp_remote_get(
				self::BASE . $percorso,
				array(
					'timeout'     => 25,
					'user-agent'  => self::UA,
					'redirection' => 0,
					'cookies'     => $cookie,
					'headers'     => array( 'X-Requested-With' => 'XMLHttpRequest' ),
				)
			);
			$h = is_wp_error( $r ) ? '' : wp_remote_retrieve_body( $r );
			if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) && false === stripos( $h, 'loginForm' ) && ! preg_match( '/^\s*session expired/i', wp_strip_all_tags( $h ) ) ) {
				return $h; // "Session expired" = sessione scaduta: si rientra
			}
			delete_transient( 'ssfa_ss_cookie' );
			$cookie = null;
		}
		return new WP_Error( 'ssfa_ss', 'Sell&Send non risponde.' );
	}

	/**
	 * Ordini da spedire in Sell&Send (scaricati da GLS dai canali collegati, es. Amazon), con l'indirizzo completo:
	 * array di array( ordine, data, nome, ind, cap, loc, prov, naz, tel, email, colli ). Tenuti 10 minuti.
	 */
	public static function ordini( $fresco = false ) {
		if ( ! self::attivo() ) {
			return array();
		}
		$c = get_transient( 'ssfa_ss_ordini' );
		if ( false !== $c && ! $fresco ) {
			return $c;
		}
		$out = array();
		$ch  = self::pagina( 'home/act?act=homeOrdersChannelsList' );
		if ( is_wp_error( $ch ) ) {
			return $ch;
		}
		preg_match_all( '/data-id="(\d+)"/', $ch, $m );
		foreach ( array_unique( $m[1] ) as $can ) {
			$co = self::pagina( 'home/act?act=homeOrdersCouriersList&channelID=' . $can );
			if ( is_wp_error( $co ) || ! preg_match_all( '/<tr[^>]*data-id="(\d+)"/', $co, $mc ) ) {
				continue;
			}
			foreach ( array_unique( $mc[1] ) as $cor ) {
				$h = self::pagina( 'orders/rows?channelID=' . $can . '&courierID=' . $cor );
				if ( is_wp_error( $h ) || ! preg_match_all( '/<tr[^>]*class="order\b.*?<\/tr>/is', $h, $mr ) ) {
					continue;
				}
				foreach ( $mr[0] as $tr ) {
					if ( ! preg_match( '/tableOrderID.*?data-id="([^"]+)"/is', $tr, $mo ) ) {
						continue;
					}
					preg_match_all( '/<td[^>]*>(.*?)<\/td>/is', $tr, $td );
					$celle = array_map( fn( $x ) => trim( html_entity_decode( wp_strip_all_tags( $x ) ) ), $td[1] );
					$stato = (string) ( $celle[7] ?? '' );
					if ( preg_match( '/shipped|cancel|annull|spedit/i', $stato ) && ! preg_match( '/unshipped/i', $stato ) ) {
						continue;
					}
					$ord = html_entity_decode( $mo[1] );
					$e   = self::pagina( 'orders/edit?act=ordineEdit&canaleID=' . $can . '&corriereID=' . $cor . '&tipo=label&id=' . rawurlencode( $ord ) . '&sorgente=tag' );
					if ( is_wp_error( $e ) ) {
						continue;
					}
					$v = function ( $n ) use ( $e ) {
						if ( preg_match( '/<input[^>]*name="' . $n . '"[^>]*>/i', $e, $x ) && preg_match( '/value="([^"]*)"/i', $x[0], $y ) ) {
							return trim( html_entity_decode( $y[1], ENT_QUOTES ) );
						}
						if ( preg_match( '/<select[^>]*name="' . $n . '".*?<\/select>/is', $e, $x ) && preg_match( '/<option[^>]*value="([^"]*)"[^>]*selected/i', $x[0], $y ) ) {
							return trim( html_entity_decode( $y[1], ENT_QUOTES ) );
						}
						return '';
					};
					$out[] = array(
						'ordine' => $ord,
						'data'   => preg_match( '#(\d\d)/(\d\d)/(\d{4})#', (string) ( $celle[5] ?? '' ), $d ) ? $d[3] . '-' . $d[2] . '-' . $d[1] : '',
						'nome'   => $v( 'ordineCliente' ),
						'ind'    => $v( 'ordineIndirizzo' ),
						'cap'    => $v( 'ordineCAP' ),
						'loc'    => $v( 'ordineCitta' ),
						'prov'   => strtoupper( $v( 'ordineProvincia' ) ),
						'naz'    => $v( 'ordineNazione' ) ?: 'IT',
						'tel'    => $v( 'ordineTelefono' ),
						'email'  => $v( 'ordineEmail' ),
						'colli'  => max( 1, (int) $v( 'colli' ) ),
					);
				}
			}
		}
		set_transient( 'ssfa_ss_ordini', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}
}
