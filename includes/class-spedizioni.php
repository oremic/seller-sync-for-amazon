<?php
/**
 * Controllo spedizioni: ordini Amazon (spediti dal venditore) e del sito degli ultimi giorni,
 * stato dei pacchi letto dal tracking pubblico del corriere (per ora GLS Italia),
 * riepilogo ogni mattina via email.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Spedizioni {

	const OPZ    = 'ssfa_spedizioni';
	const GIORNI = 15;  // ordini degli ultimi N giorni
	const LOTTO  = 25;  // pacchi controllati per passo (circa 1 al secondo)

	public static function init() {
		add_action( 'ssfa_cron_spedizioni', array( __CLASS__, 'avvia' ) );
		add_action( 'ssfa_cron_spedizioni_passo', array( __CLASS__, 'passo' ) );
		add_action( 'ssfa_cron_recupero', array( __CLASS__, 'recupero_passo' ) );
		add_action( 'admin_init', array( __CLASS__, 'pianifica' ) );
	}

	/** Ogni mattina alle 7:00 (fuso del sito). */
	public static function pianifica() {
		if ( ! wp_next_scheduled( 'ssfa_cron_spedizioni' ) ) {
			$t = ( new DateTime( 'today 07:00', wp_timezone() ) )->getTimestamp();
			wp_schedule_event( $t < time() ? $t + DAY_IN_SECONDS : $t, 'daily', 'ssfa_cron_spedizioni' );
		}
	}

	public static function dati() {
		return wp_parse_args(
			get_option( self::OPZ, array() ),
			array(
				'pacchi'    => array(), // chiave ordine => dati
				'coda'      => array(), // chiavi ancora da controllare in questo giro
				'email'     => false,   // inviare l'email a fine giro
				'inizio'    => '',
				'fine'      => '',
				'messaggio' => '',
			)
		);
	}

	private static function salva( $d ) {
		update_option( self::OPZ, $d, false );
	}

	/* ---------- Raccolta ordini ---------- */

	/** Ordini Amazon degli ultimi giorni con pacchi e numero di tracking (API ordini 2026-01-01). */
	private static function ordini_amazon() {
		$s     = ssfa_settings();
		$out   = array();
		$token = null;
		$giri  = 0;
		$da    = gmdate( 'Y-m-d\TH:i:s\Z', time() - self::GIORNI * DAY_IN_SECONDS ); // uguale per tutte le pagine
		do {
			$q = array(
				'marketplaceIds'    => $s['marketplace_id'],
				'createdAfter'      => $da,
				'includedData'      => 'PACKAGES,FULFILLMENT',
				'maxResultsPerPage' => 100,
			);
			if ( $token ) {
				$q['paginationToken'] = $token;
			}
			$r = SSFA_API::request( 'GET', '/orders/2026-01-01/orders', $q );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				return new WP_Error( 'ssfa_sped', 'Ordini Amazon non letti: ' . SSFA_API::error_text( $r ) );
			}
			foreach ( (array) ( $r['body']['orders'] ?? array() ) as $o ) {
				$f = $o['fulfillment'] ?? array();
				if ( 'MERCHANT' !== ( $f['fulfilledBy'] ?? '' ) || in_array( $f['fulfillmentStatus'] ?? '', array( 'CANCELLED', 'PENDING' ), true ) ) {
					continue; // FBA lo consegna Amazon; annullati e non ancora pagati esclusi
				}
				$prodotti = array();
				foreach ( (array) ( $o['orderItems'] ?? array() ) as $it ) {
					$prodotti[] = ( (int) ( $it['quantityOrdered'] ?? 1 ) ) . '× ' . ( $it['product']['sellerSku'] ?? '' );
				}
				$pk = ( $o['packages'] ?? array() )[0] ?? array();
				$out[ 'a:' . $o['orderId'] ] = array(
					'canale'   => 'amazon',
					'ordine'   => $o['orderId'],
					'data'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $o['createdTime'] ) ), 'Y-m-d' ),
					'prodotti' => implode( ', ', $prodotti ),
					'corriere' => $pk['carrier'] ?? '',
					'tracking' => $pk['trackingNumber'] ?? '',
					'spedito'  => isset( $pk['shipTime'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $pk['shipTime'] ) ), 'Y-m-d' ) : '',
					'spedire'  => isset( $f['shipByWindow']['latestDateTime'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $f['shipByWindow']['latestDateTime'] ) ), 'Y-m-d' ) : '',
					'entro'    => isset( $f['deliverByWindow']['latestDateTime'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $f['deliverByWindow']['latestDateTime'] ) ), 'Y-m-d' ) : '',
				);
			}
			$token = $r['body']['pagination']['nextToken'] ?? null;
			if ( $token ) {
				usleep( 600000 );
			}
		} while ( $token && ++$giri < 20 );
		return $out;
	}

	/** Ordini del sito degli ultimi giorni, con il tracking del plugin Advanced Shipment Tracking (o filtro ssfa_tracking_ordine). */
	private static function ordini_sito() {
		$out = array();
		$os  = wc_get_orders(
			array(
				'limit'        => -1,
				'status'       => array( 'processing', 'completed', 'on-hold' ),
				'date_created' => '>' . ( time() - self::GIORNI * DAY_IN_SECONDS ),
			)
		);
		foreach ( $os as $o ) {
			$tr = (array) $o->get_meta( '_wc_shipment_tracking_items' );
			$tr = $tr ? end( $tr ) : array();
			$tr = apply_filters( 'ssfa_tracking_ordine', is_array( $tr ) ? $tr : array(), $o );
			$prodotti = array();
			foreach ( $o->get_items() as $it ) {
				$p          = $it->get_product();
				$prodotti[] = $it->get_quantity() . '× ' . ( $p && $p->get_sku() ? $p->get_sku() : $it->get_name() );
			}
			$creato = $o->get_date_created();
			$out[ 's:' . $o->get_id() ] = array(
				'canale'   => 'sito',
				'ordine'   => $o->get_order_number(),
				'id'       => $o->get_id(),
				'data'     => $creato ? $creato->date( 'Y-m-d' ) : '',
				'prodotti' => implode( ', ', $prodotti ),
				'corriere' => $tr['tracking_provider'] ?? ( $tr['custom_tracking_provider'] ?? '' ),
				'tracking' => $tr['tracking_number'] ?? '',
				'spedito'  => empty( $tr['date_shipped'] ) ? '' : gmdate( 'Y-m-d', (int) $tr['date_shipped'] ),
				'spedire'  => $creato ? gmdate( 'Y-m-d', $creato->getTimestamp() + 2 * DAY_IN_SECONDS ) : '',
				'entro'    => '',
				'tel_cli'  => $o->get_billing_phone(),
				'nome_cli' => $o->get_billing_first_name(),
			);
		}
		return $out;
	}

	/* ---------- Tracking GLS ---------- */

	public static function link( $tracking, $corriere = '' ) {
		if ( self::is_sda( $corriere ) ) {
			return 'https://www.poste.it/cerca/index.html#/risultati-spedizioni/' . rawurlencode( $tracking );
		}
		if ( preg_match( '/tnt|fedex/i', (string) $corriere ) ) {
			return 'https://www.tnt.it/tracking/getTrack?WT=1&ConsigNos=' . rawurlencode( $tracking );
		}
		return 'https://www.gls-italy.com/index.php?option=com_gls&view=track_e_trace&mode=search&numero_spedizione=' . rawurlencode( $tracking ) . '&tipo_codice=nazionale';
	}

	private static function is_sda( $corriere ) {
		return (bool) preg_match( '/\bsda\b|poste/i', (string) $corriere );
	}

	/** Stato del pacco dal corriere giusto. */
	public static function eventi( $p ) {
		if ( self::is_sda( $p['corriere'] ) ) {
			// Con l'accesso a spedireonline: destinatario, chi ha ritirato, misure. Altrimenti tracking pubblico Poste.
			if ( SSFA_Spedireonline::attivo() ) {
				$so = SSFA_Spedireonline::eventi( $p['tracking'] );
				if ( ! is_wp_error( $so ) && $so['ev'] ) {
					return $so;
				}
			}
			return self::eventi_sda( $p['tracking'] );
		}
		return self::eventi_gls( $p['tracking'] );
	}

	/** SDA / Poste Italiane: tracking pubblico di poste.it (passaggi con data, luogo e stato). */
	public static function eventi_sda( $tracking ) {
		$r = wp_remote_post(
			'https://www.poste.it/online/dovequando/DQ-REST/ricercasemplice',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'User-Agent'   => 'Mozilla/5.0 (compatible; SellerSync)',
				),
				'body'    => wp_json_encode(
					array(
						'tipoRichiedente'  => 'WEB',
						'codiceSpedizione' => $tracking,
						'periodoRicerca'   => 1,
					)
				),
			)
		);
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return new WP_Error( 'ssfa_sda', 'Poste/SDA non raggiungibile' );
		}
		$b   = json_decode( wp_remote_retrieve_body( $r ), true );
		$out = array(
			'ev'    => array(),
			'citta' => '',
			'tel'   => '',
			'prova' => array(),
		);
		foreach ( (array) ( $b['listaMovimenti'] ?? array() ) as $m ) {
			$out['ev'][] = array( wp_date( 'd/m/Y H:i', (int) ( $m['dataOra'] / 1000 ) ), trim( (string) ( $m['luogo'] ?? '' ) ), ucfirst( trim( (string) ( $m['statoLavorazione'] ?? '' ) ) ), '' );
		}
		usort( $out['ev'], fn( $a, $c ) => strcmp( self::ordinabile( $c[0] ), self::ordinabile( $a[0] ) ) );
		if ( $out['ev'] && ! empty( $b['tipoProdotto'] ) ) {
			$out['prova'] = array(
				'Corriere'      => 'SDA (Poste Italiane)',
				'Prodotto'      => (string) $b['tipoProdotto'],
				'Ultimo stato'  => $out['ev'][0][2] . ' — ' . $out['ev'][0][0] . ', ' . $out['ev'][0][1],
			);
		}
		return $out;
	}

	/**
	 * Dati del pacco GLS Italia: array( 'ev' => eventi (data_ora, luogo, stato) dal più recente, 'citta', 'tel' sede GLS ).
	 * Con il codice cliente usa il servizio ufficiale GLS (XML); altrimenti la pagina pubblica di tracking.
	 * Nome, indirizzo e firma del destinatario non vengono letti né salvati.
	 */
	public static function eventi_gls( $tracking ) {
		$cfg = ssfa_settings();
		$cli = trim( (string) $cfg['gls_cliente'] );
		// Il numero GLS di solito comincia con la sigla della sede (es. FW660316623); se manca si usa quella delle impostazioni.
		if ( preg_match( '/^\d{5,9}$/', $tracking ) && $cfg['gls_sede'] ) {
			$tracking = strtoupper( $cfg['gls_sede'] ) . $tracking;
		}
		if ( $cli && preg_match( '/^([A-Z0-9]{2})\s*(\d{5,9})$/i', $tracking, $m ) ) {
			$r = wp_remote_get( 'https://infoweb.gls-italy.com/XML/get_xml_track.php?locpartenza=' . rawurlencode( strtoupper( $m[1] ) ) . '&NumSped=' . rawurlencode( $m[2] ) . '&CodCli=' . rawurlencode( $cli ), array( 'timeout' => 20 ) );
			$x = is_wp_error( $r ) ? false : @simplexml_load_string( wp_remote_retrieve_body( $r ), 'SimpleXMLElement', LIBXML_NOCDATA ); // phpcs:ignore
			if ( $x && isset( $x->SPEDIZIONE ) ) {
				$sp  = $x->SPEDIZIONE[0];
				$out = array(
					'ev'    => array(),
					'citta' => ucwords( strtolower( trim( (string) $sp->CittaDestinazione ) ) ) . ( trim( (string) $sp->CapDestinatario ) ? ' (' . trim( (string) $sp->CapDestinatario ) . ')' : '' ),
					'tel'   => trim( (string) $sp->LocalitaSedeDestinazione ) . ' ' . trim( (string) $sp->TelefonoSedeDestinazione ),
					// Prova di consegna, per le contestazioni dei clienti.
					'prova' => array_filter(
						array(
							'Destinatario'      => trim( (string) $sp->Destinatario ),
							'Indirizzo'         => trim( (string) $sp->IndirizzoDestinazione ),
							'CAP e città'       => trim( trim( (string) $sp->CapDestinatario ) . ' ' . trim( (string) $sp->CittaDestinazione ) ),
							'Riferimento (DDT)' => trim( (string) $sp->Bda ),
							'Data partenza'     => trim( (string) $sp->DataPartenza ),
							'Stato'             => trim( (string) $sp->StatoSpedizione ),
							'Consegnato il'     => trim( trim( (string) $sp->DataConsegna ) . ' ' . trim( (string) $sp->OraConsegna ) ),
							'Firma'             => trim( (string) $sp->Firma ),
							'Colli'             => trim( (string) $sp->NumeroColli ),
							'Peso (kg)'         => trim( (string) $sp->Peso ),
							'Sede GLS'          => trim( trim( (string) $sp->SedeDestinazione ) . ', ' . trim( (string) $sp->IndirizzoSedeDestinazione ) . ' ' . trim( (string) $sp->LocalitaSedeDestinazione ) . ' — ' . trim( (string) $sp->TelefonoSedeDestinazione ) ),
						)
					),
				);
				// GLS mette tutti i passaggi dentro un solo <TRACKING>, come elementi ripetuti.
				foreach ( $sp->TRACKING as $t ) {
					$n = count( $t->Data );
					for ( $i = 0; $i < $n; $i++ ) {
						$data = trim( (string) $t->Data[ $i ] );
						if ( preg_match( '/^(\d\d\/\d\d\/)(\d\d)$/', $data, $d ) ) {
							$data = $d[1] . '20' . $d[2];
						}
						$out['ev'][] = array( trim( $data . ' ' . trim( (string) $t->Ora[ $i ] ) ), trim( (string) $t->Luogo[ $i ] ), trim( (string) $t->Stato[ $i ] ), trim( (string) $t->Note[ $i ] ) );
					}
				}
				usort( $out['ev'], fn( $a, $b ) => strcmp( self::ordinabile( $b[0] ), self::ordinabile( $a[0] ) ) );
				return $out;
			}
		}
		$r = wp_remote_get(
			self::link( $tracking ),
			array(
				'timeout'    => 20,
				'user-agent' => 'Mozilla/5.0 (compatible; SellerSync)',
			)
		);
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return new WP_Error( 'ssfa_gls', 'GLS non raggiungibile' );
		}
		$out = array( 'ev' => array(), 'citta' => '', 'tel' => '', 'prova' => array() );
		if ( preg_match( '/ESITO SPEDIZIONE.*?<\/table>/s', wp_remote_retrieve_body( $r ), $m ) ) {
			foreach ( preg_split( '/<\/tr>/i', $m[0] ) as $tr ) {
				preg_match_all( '/<td[^>]*>(.*?)<\/td>/is', $tr, $c );
				$c = array_map( fn( $x ) => trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $x ) ) ) ), $c[1] );
				if ( isset( $c[2] ) && preg_match( '/^\d\d\/\d\d\/\d{4}/', $c[0] ) ) {
					$out['ev'][] = array( $c[0], $c[1], $c[2], $c[3] ?? '' );
				}
			}
		}
		return $out;
	}

	/** "25/11/2026 11:05" → "2026-11-25 11:05" per ordinare. */
	private static function ordinabile( $dt ) {
		return preg_match( '/^(\d\d)\/(\d\d)\/(\d{4})(.*)$/', $dt, $m ) ? "$m[3]-$m[2]-$m[1]$m[4]" : $dt;
	}

	/** Stato semplice dall'ultimo evento del corriere. */
	public static function stato_da( $testo ) {
		$t = mb_strtolower( $testo );
		if ( preg_match( '/^consegnat|stata consegnata|è stato consegnato/u', $t ) && ! preg_match( '/non .*consegn|mancata/u', $t ) ) {
			return 'consegnato';
		}
		if ( preg_match( '/giacen/', $t ) ) {
			return 'giacenza';
		}
		if ( preg_match( '/ritiro presso|gls ?point|fermo deposito|parcel ?shop/', $t ) ) {
			return 'da ritirare al point';
		}
		if ( preg_match( '/non in consegna|riconsegna|mancata|non consegn|assente|indirizzo|rifiut|dannegg|smarr|chius|respint|reso al mittente|ritorno|errore/', $t ) ) {
			return 'problema';
		}
		if ( preg_match( '/consegna prevista|in consegna/', $t ) ) {
			return 'in consegna';
		}
		if ( preg_match( '/creata dal mittente|attendiamo|in attesa di essere/', $t ) ) {
			return 'in attesa di ritiro';
		}
		return 'in viaggio';
	}

	/* ---------- Archivio prove di consegna (13 mesi, una opzione per mese) ---------- */

	const MESI = 13;

	private static function chiave_mese( $ymd ) {
		return 'ssfa_consegne_' . str_replace( '-', '_', substr( $ymd ?: current_time( 'Y-m-d' ), 0, 7 ) );
	}

	/** Salva (o aggiorna) la prova di consegna di un pacco, nel mese dell'ordine. */
	private static function archivia( $p, $gls ) {
		$k   = self::chiave_mese( $p['data'] );
		$arc = get_option( $k, array() );
		$arc[ $p['tracking'] ] = array(
			'canale'   => $p['canale'],
			'ordine'   => $p['ordine'],
			'data'     => $p['data'],
			'prodotti' => $p['prodotti'],
			'tracking' => $p['tracking'],
			'corriere' => $p['corriere'],
			'stato'    => $p['stato'] ?? '',
			'entro'    => $p['entro'],
			'prova'    => $gls['prova'] ? $gls['prova'] : ( $arc[ $p['tracking'] ]['prova'] ?? array() ),
			'storico'  => $gls['ev'],
			'letto'    => current_time( 'mysql' ),
		);
		if ( false === get_option( $k, false ) ) {
			add_option( $k, $arc, '', false );
		} else {
			update_option( $k, $arc, false );
		}
	}

	private static function archiviato( $p ) {
		static $mesi = array();
		$k = self::chiave_mese( $p['data'] );
		if ( ! isset( $mesi[ $k ] ) ) {
			$mesi[ $k ] = get_option( $k, array() );
		}
		$a = $mesi[ $k ][ $p['tracking'] ] ?? null;
		if ( ! $a ) {
			return false;
		}
		// Con un accesso che dà più dati (codice GLS, spedireonline) si rilegge finché non c'è il destinatario.
		$completo = self::is_sda( $p['corriere'] ) ? ! SSFA_Spedireonline::attivo() : '' === trim( (string) ssfa_settings()['gls_cliente'] );
		return ! empty( $a['prova']['Destinatario'] ) || $completo;
	}

	/** Cancella i mesi più vecchi di 13 mesi. */
	private static function pulisci_archivio() {
		global $wpdb;
		$limite = self::chiave_mese( gmdate( 'Y-m-d', strtotime( '-' . self::MESI . ' months' ) ) );
		foreach ( (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'ssfa\\_consegne\\_%'" ) as $n ) { // phpcs:ignore
			if ( strcmp( $n, $limite ) < 0 ) {
				delete_option( $n );
			}
		}
	}

	/** Cerca nell'archivio per numero d'ordine o tracking (anche parziale). */
	public static function cerca( $q ) {
		$q   = strtolower( trim( $q ) );
		$out = array();
		if ( strlen( $q ) < 4 ) {
			return $out;
		}
		for ( $i = 0; $i <= self::MESI; $i++ ) {
			foreach ( get_option( self::chiave_mese( gmdate( 'Y-m-d', strtotime( "-$i months" ) ) ), array() ) as $t => $a ) {
				if ( false !== strpos( strtolower( $t . ' ' . $a['ordine'] . ' ' . ( $a['prova']['Destinatario'] ?? '' ) ), $q ) ) {
					$out[ $t ] = $a;
				}
			}
		}
		return $out;
	}

	/* ---------- Giro di controllo (a passi, per non bloccare il server) ---------- */

	/** Raccoglie gli ordini e mette in coda i pacchi da controllare. $email = invia il riepilogo alla fine. */
	public static function avvia( $email = true ) {
		$d   = self::dati();
		$amz = self::ordini_amazon();
		if ( is_wp_error( $amz ) ) {
			$d['messaggio'] = $amz->get_error_message();
			self::salva( $d );
			return $amz;
		}
		$nuovi = $amz + self::ordini_sito();
		$old   = $d['pacchi'];
		foreach ( $nuovi as $k => $p ) {
			// Mantiene quanto già saputo dal corriere.
			if ( isset( $old[ $k ] ) && ( $old[ $k ]['tracking'] ?? '' ) === $p['tracking'] ) {
				foreach ( array( 'stato', 'evento', 'luogo', 'quando', 'consegnato', 'controllato', 'citta', 'tel', 'point', 'tel_cli', 'nome_cli' ) as $c ) {
					if ( isset( $old[ $k ][ $c ] ) ) {
						$p[ $c ] = $old[ $k ][ $c ];
					}
				}
			}
			$nuovi[ $k ] = $p;
		}
		// Tiene anche i pacchi più vecchi non ancora consegnati (fino a 40 giorni).
		foreach ( $old as $k => $p ) {
			if ( ! isset( $nuovi[ $k ] ) && 'consegnato' !== ( $p['stato'] ?? '' ) && $p['data'] > gmdate( 'Y-m-d', time() - 40 * DAY_IN_SECONDS ) ) {
				$nuovi[ $k ] = $p;
			}
		}
		self::pulisci_archivio();
		$d['pacchi']    = $nuovi;
		// Da controllare: i non consegnati, e i consegnati non ancora nell'archivio prove.
		$d['coda']      = array_keys( array_filter( $nuovi, fn( $p ) => $p['tracking'] && self::supportato( $p ) && ( 'consegnato' !== ( $p['stato'] ?? '' ) || ! self::archiviato( $p ) ) ) );
		$d['email']     = (bool) $email;
		$d['inizio']    = current_time( 'mysql' );
		$d['fine']      = '';
		$d['messaggio'] = sprintf( 'Ordini letti: %d. Pacchi da controllare: %d.', count( $nuovi ), count( $d['coda'] ) );
		self::salva( $d );
		return self::passo();
	}

	private static function supportato( $p ) {
		return (bool) apply_filters( 'ssfa_tracking_supportato', '' === $p['corriere'] || false !== stripos( $p['corriere'], 'gls' ) || self::is_sda( $p['corriere'] ), $p );
	}

	/**
	 * Legge il pacco dal corriere, aggiorna stato/evento/consegna, archivia i dati di consegna
	 * e salva lo stato sull'ordine Amazon importato. Restituisce il pacco aggiornato o null se il corriere non risponde.
	 */
	public static function aggiorna( $p ) {
		$gls = self::eventi( $p );
		if ( is_wp_error( $gls ) ) {
			return null;
		}
		$ev = $gls['ev'];
		if ( $gls['citta'] ) {
			$p['citta'] = $gls['citta'];
		}
		if ( trim( $gls['tel'] ) ) {
			$p['tel'] = trim( $gls['tel'] );
		}
		if ( $ev ) {
			$u           = $ev[0];
			$p['stato']  = self::stato_da( $u[2] );
			$p['evento'] = $u[2];
			$p['luogo']  = $u[1];
			$p['quando'] = $u[0];
			// Indirizzo del GLS Point (nelle note dei passaggi, es. "Nome - Via, 7 - 20821 - Meda - (Mb)").
			unset( $p['point'] );
			if ( 'da ritirare al point' === $p['stato'] ) {
				foreach ( $ev as $e ) {
					if ( ! empty( $e[3] ) && preg_match( '/ - \d{3,5} - /', $e[3] ) ) {
						$p['point'] = trim( preg_replace( '/\s+/', ' ', $e[3] ) );
						break;
					}
				}
			}
			if ( 'consegnato' === $p['stato'] && preg_match( '/^(\d\d)\/(\d\d)\/(\d{4})/', $u[0], $m ) ) {
				$p['consegnato'] = "$m[3]-$m[2]-$m[1]";
			}
		} else {
			$p['stato'] = 'non trovato';
		}
		$p['controllato'] = current_time( 'mysql' );
		// Pacco con un problema: telefono del cliente per poterlo chiamare (consentito da Amazon per i problemi di consegna).
		if ( in_array( $p['stato'], array( 'giacenza', 'problema', 'da ritirare al point' ), true ) && empty( $p['tel_cli'] ) ) {
			if ( ! empty( $gls['prova']['Telefono'] ) ) {
				$p['tel_cli']  = $gls['prova']['Telefono'];
				$p['nome_cli'] = $p['nome_cli'] ?? self::nome( $gls['prova']['Destinatario'] ?? '' );
			} elseif ( ! self::is_sda( $p['corriere'] ) && class_exists( 'SSFA_Sellsend' ) && SSFA_Sellsend::attivo() ) {
				$dest = SSFA_Sellsend::destinatario( $p['tracking'] );
				if ( ! is_wp_error( $dest ) && $dest['tel'] ) {
					$p['tel_cli']  = $dest['tel'];
					$p['nome_cli'] = $p['nome_cli'] ?? self::nome( $dest['nome'] );
				}
			}
		}
		self::archivia( $p, $gls );
		if ( 'amazon' === $p['canale'] && class_exists( 'SSFA_Vendite' ) ) {
			$w = SSFA_Vendite::mappa_ordini( array( $p['ordine'] ) );
			if ( $w ) {
				update_post_meta( reset( $w ), '_ssfa_consegna', $p['stato'] . '|' . ( $p['consegnato'] ?? '' ) );
			}
		}
		return $p;
	}

	/* ---------- Recupero: stato di tutti gli ordini Amazon importati (una volta, a lotti) ---------- */

	const RECUPERO = 'ssfa_sped_recupero';

	/** Mette in coda gli ordini Amazon spediti dal venditore che non risultano ancora consegnati. */
	public static function recupero_avvia() {
		global $wpdb;
		$ids = array_map(
			'intval',
			$wpdb->get_col(
				"SELECT p.ID FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_ssfa_tracking' AND t.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_ssfa_consegna'
				WHERE p.post_type = 'shop_order' AND p.post_status = 'wc-amazon' AND ( c.meta_value IS NULL OR c.meta_value NOT LIKE 'consegnato%' )
				ORDER BY p.post_date DESC"
			)
		);
		update_option( self::RECUPERO, array( 'coda' => $ids, 'totale' => count( $ids ), 'inizio' => current_time( 'mysql' ) ), false );
		wp_clear_scheduled_hook( 'ssfa_cron_recupero' );
		wp_schedule_single_event( time() + 5, 'ssfa_cron_recupero' );
		return count( $ids );
	}

	public static function recupero_passo() {
		$r = get_option( self::RECUPERO, array() );
		if ( empty( $r['coda'] ) ) {
			return $r;
		}
		$fine = time() + 50; // un minuto di lavoro per volta
		while ( $r['coda'] && time() < $fine ) {
			$id = array_shift( $r['coda'] );
			$o  = wc_get_order( $id );
			if ( ! $o ) {
				continue;
			}
			$tr = trim( (string) $o->get_meta( '_ssfa_tracking' ) );
			$pz = preg_split( '/\s+/', $tr, 2 );
			if ( isset( $pz[1] ) && ! self::supportato( array( 'corriere' => $pz[0] ) ) ) {
				update_post_meta( $id, '_ssfa_consegna', 'non controllato|' );
				continue; // corriere senza tracking collegato (es. TNT/FedEx)
			}
			$prodotti = array();
			foreach ( $o->get_items() as $it ) {
				$prodotti[] = $it->get_quantity() . '× ' . $it->get_meta( 'SKU Amazon' );
			}
			$p = self::aggiorna(
				array(
					'canale'   => 'amazon',
					'ordine'   => (string) $o->get_meta( '_ssfa_amazon_id' ),
					'data'     => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d' ) : '',
					'prodotti' => implode( ', ', $prodotti ),
					'corriere' => isset( $pz[1] ) ? $pz[0] : '',
					'tracking' => isset( $pz[1] ) ? $pz[1] : $pz[0],
					'spedito'  => $o->get_date_completed() ? $o->get_date_completed()->date( 'Y-m-d' ) : '',
					'spedire'  => '',
					'entro'    => '',
				)
			);
			// Spedizioni vecchie che il corriere non tiene più: non sono un problema, solo non più tracciabili.
			if ( $p && 'non trovato' === $p['stato'] && $o->get_date_created() && $o->get_date_created()->getTimestamp() < time() - 60 * DAY_IN_SECONDS ) {
				update_post_meta( $id, '_ssfa_consegna', 'non tracciabile|' );
			}
			usleep( 300000 );
		}
		$r['fatti'] = $r['totale'] - count( $r['coda'] );
		update_option( self::RECUPERO, $r, false );
		if ( $r['coda'] ) {
			wp_schedule_single_event( time() + 30, 'ssfa_cron_recupero' );
		}
		return $r;
	}

	/** Controlla un lotto di pacchi; se ne restano, si riprogramma tra un minuto. */
	public static function passo() {
		$d     = self::dati();
		$fatti = 0;
		while ( $d['coda'] && $fatti < self::LOTTO ) {
			$k = array_shift( $d['coda'] );
			$p = $d['pacchi'][ $k ] ?? null;
			if ( ! $p ) {
				continue;
			}
			$nuovo = self::aggiorna( $p );
			if ( $nuovo ) {
				$d['pacchi'][ $k ] = $nuovo;
			}
			++$fatti;
			usleep( 700000 ); // gentile con il sito del corriere
		}
		if ( $d['coda'] ) {
			$d['messaggio'] = sprintf( 'Controllo in corso: mancano %d pacchi…', count( $d['coda'] ) );
			self::salva( $d );
			if ( ! wp_next_scheduled( 'ssfa_cron_spedizioni_passo' ) ) {
				wp_schedule_single_event( time() + 60, 'ssfa_cron_spedizioni_passo' );
			}
			return $d;
		}
		$d['fine']      = current_time( 'mysql' );
		$d['messaggio'] = 'Controllo completato.';
		$email          = $d['email'];
		$d['email']     = false;
		self::salva( $d );
		if ( $email ) {
			self::invia_email();
		}
		return $d;
	}

	/* ---------- Riepilogo ---------- */

	/** Pacchi divisi per gruppo, nell'ordine in cui vanno guardati. */
	public static function gruppi() {
		$oggi = current_time( 'Y-m-d' );
		$ieri = gmdate( 'Y-m-d', strtotime( $oggi ) - DAY_IN_SECONDS );
		$g    = array_fill_keys( array_keys( self::titoli() ), array() );
		foreach ( self::dati()['pacchi'] as $k => $p ) {
			$stato = $p['stato'] ?? '';
			if ( ! $p['tracking'] ) {
				$g['spedire'][ $k ] = $p;
			} elseif ( in_array( $stato, array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) ) {
				$g['problemi'][ $k ] = $p;
			} elseif ( 'consegnato' !== $stato ) {
				if ( $p['entro'] && $p['entro'] < $oggi ) {
					$g['ritardo'][ $k ] = $p;
				} else {
					$g['viaggio'][ $k ] = $p;
				}
			} else {
				if ( ( $p['consegnato'] ?? '' ) === $ieri ) {
					$g['ieri'][ $k ] = $p;
				}
				if ( $p['entro'] && ( $p['consegnato'] ?? '' ) > $p['entro'] ) {
					$g['tardi'][ $k ] = $p;
				}
				$g['consegnati'][ $k ] = $p;
			}
		}
		uasort( $g['spedire'], fn( $a, $b ) => strcmp( $a['spedire'], $b['spedire'] ) );
		return $g;
	}

	public static function titoli() {
		return array(
			'spedire'    => 'Da spedire',
			'problemi'   => 'Giacenze e problemi: chiama il corriere',
			'ritardo'    => 'In ritardo (oltre la data promessa, non consegnati)',
			'viaggio'    => 'In viaggio',
			'ieri'       => 'Consegnati ieri',
			'tardi'      => 'Consegnati dopo la data promessa',
			'consegnati' => 'Tutti i consegnati',
		);
	}

	public static function data( $ymd ) {
		return $ymd ? date_i18n( 'd/m', strtotime( $ymd ) ) : '';
	}

	/** Una riga di testo per l'email. */
	private static function riga( $p ) {
		$t = ( 'amazon' === $p['canale'] ? 'Amazon ' : 'Sito n. ' ) . $p['ordine'] . ' del ' . self::data( $p['data'] ) . ' — ' . $p['prodotti'];
		if ( ! $p['tracking'] ) {
			return $t . ( $p['spedire'] ? ' — spedire entro ' . self::data( $p['spedire'] ) : '' );
		}
		$t .= ' — ' . ( $p['corriere'] ? $p['corriere'] : 'Tracking' ) . ' ' . $p['tracking'];
		if ( ! empty( $p['evento'] ) ) {
			$t .= ' — ' . $p['quando'] . ' ' . $p['luogo'] . ': ' . $p['evento'];
		}
		if ( $p['entro'] ) {
			$t .= ' (promessa: entro ' . self::data( $p['entro'] ) . ')';
		}
		if ( ! empty( $p['tel'] ) && in_array( $p['stato'] ?? '', array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) ) {
			$t .= "\n  Sede corriere: " . $p['tel'];
		}
		return $t . "\n  " . self::link( $p['tracking'], $p['corriere'] );
	}

	public static function invia_email() {
		$s = ssfa_settings();
		if ( empty( $s['sped_email'] ) || ! ssfa_email_lista( $s['alert_email'] ) ) {
			return false;
		}
		$g    = self::gruppi();
		$tit  = self::titoli();
		$txt  = 'Controllo spedizioni di ' . get_bloginfo( 'name' ) . ' — ' . date_i18n( 'l j F Y' ) . "\n\n";
		// I pacchi al GLS Point / Locker in una sezione a parte: è il cliente che deve ritirarli, si avvisa lui.
		$point          = array_filter( $g['problemi'], fn( $p ) => 'da ritirare al point' === ( $p['stato'] ?? '' ) );
		$g['problemi'] = array_diff_key( $g['problemi'], $point );
		$txt .= sprintf( "Da spedire: %d · Al Point/Locker: %d · Problemi: %d · In ritardo: %d · In viaggio: %d · Consegnati ieri: %d\n", count( $g['spedire'] ), count( $point ), count( $g['problemi'] ), count( $g['ritardo'] ), count( $g['viaggio'] ), count( $g['ieri'] ) );
		if ( $point ) {
			$txt .= "\n== AL GLS POINT / LOCKER: AVVISA IL CLIENTE ==\n";
			foreach ( $point as $p ) {
				$txt .= '• ' . ( 'amazon' === $p['canale'] ? 'Amazon ' : 'Sito n. ' ) . $p['ordine'] . ' — ' . $p['prodotti'] . ' — ' . $p['tracking'] . "\n  Point: " . ( $p['point'] ?? 'vedi tracking' ) . ( ! empty( $p['tel_cli'] ) ? "\n  Cliente: " . trim( ( $p['nome_cli'] ?? '' ) . ' ' . $p['tel_cli'] ) : '' ) . ( 'amazon' === $p['canale'] ? "\n  Messaggio Amazon: https://sellercentral.amazon.it/messaging/contact?orderID=" . rawurlencode( $p['ordine'] ) : '' ) . "\n";
			}
		}
		foreach ( array( 'spedire', 'problemi', 'ritardo', 'ieri' ) as $k ) {
			if ( $g[ $k ] ) {
				$txt .= "\n== " . mb_strtoupper( $tit[ $k ] ) . " ==\n• " . implode( "\n• ", array_map( array( __CLASS__, 'riga' ), $g[ $k ] ) ) . "\n";
			}
		}
		$txt .= "\nTutti i dettagli: " . admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni' ) . "\n";
		$ogg  = sprintf( '[%s] Spedizioni: %d da spedire, %d al Point, %d problemi, %d in ritardo', get_bloginfo( 'name' ), count( $g['spedire'] ), count( $point ), count( $g['problemi'] ), count( $g['ritardo'] ) );
		return wp_mail( array_map( 'trim', explode( ',', ssfa_email_lista( $s['alert_email'] ) ) ), $ogg, $txt );
	}

	/* ---------- Scheda nel pannello ---------- */

	public static function scheda() {
		$d    = self::dati();
		$g    = self::gruppi();
		$tit  = self::titoli();
		$vedi = sanitize_key( $_GET['gruppo'] ?? '' ); // phpcs:ignore
		echo SSFA_Ordini_Amz::stile(); // phpcs:ignore
		echo '<p class="ssfa-sotto" style="margin-top:14px">Ordini degli ultimi ' . (int) self::GIORNI . ' giorni spediti da te (Amazon e sito), con lo stato letto da GLS e SDA. Ogni mattina alle 7 il controllo si ripete e arriva il riepilogo via email.</p>';
		// Barra: aggiorna + ricerca nell'archivio dati di consegna.
		$q = sanitize_text_field( wp_unslash( $_GET['cerca'] ?? '' ) ); // phpcs:ignore
		printf(
			'<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-sped-aggiorna">Aggiorna ora</button><span id="ssfa-sped-stato" style="color:#646970">%s</span><form method="get" style="display:flex;gap:8px;margin-left:auto"><input type="hidden" name="page" value="seller-sync-for-amazon"><input type="hidden" name="tab" value="spedizioni"><input type="search" name="cerca" value="%s" placeholder="Ordine, tracking o nome"><button class="button">Cerca dati di consegna</button></form></div>',
			esc_html( $d['fine'] ? 'Ultimo controllo: ' . mysql2date( 'd/m/Y H:i', $d['fine'] ) : $d['messaggio'] ),
			esc_attr( $q )
		);
		if ( $q ) {
			$trovati = self::cerca( $q );
			if ( ! $trovati ) {
				echo '<p><em>Nessun pacco trovato nell\'archivio (ultimi ' . (int) self::MESI . ' mesi).</em></p>';
			}
			foreach ( $trovati as $a ) {
				echo self::prova_html( $a ); // phpcs:ignore
			}
		}
		$col = array(
			'spedire'    => '#2271b1',
			'problemi'   => '#b32d2e',
			'ritardo'    => '#d63638',
			'viaggio'    => '#646970',
			'ieri'       => '#00a32a',
			'tardi'      => '#996800',
			'consegnati' => '#00a32a',
		);
		$brevi = array(
			'spedire'    => array( 'Da spedire', 'ordini senza tracking' ),
			'problemi'   => array( 'Problemi', 'giacenze, GLS Point, mancate consegne' ),
			'ritardo'    => array( 'In ritardo', 'oltre la data promessa' ),
			'viaggio'    => array( 'In viaggio', 'nei tempi' ),
			'ieri'       => array( 'Consegnati ieri', '' ),
			'tardi'      => array( 'Consegnati in ritardo', 'dopo la data promessa' ),
			'consegnati' => array( 'Consegnati', 'ultimi ' . (int) self::GIORNI . ' giorni' ),
		);
		echo '<div class="ssfa-kpi">';
		foreach ( $brevi as $k => $b ) {
			$href = 'consegnati' === $k ? admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni&gruppo=consegnati' ) . '#ssfa-g-consegnati' : '#ssfa-g-' . $k;
			printf( '<a href="%s" class="ssfa-box" style="text-decoration:none;border-top:3px solid %s"><div class="t">%s</div><div class="v" style="color:%s">%d</div><div class="n">%s</div></a>', esc_url( $href ), esc_attr( $col[ $k ] ), esc_html( $b[0] ), esc_attr( $g[ $k ] ? $col[ $k ] : '#8c8f94' ), count( $g[ $k ] ), esc_html( $b[1] ) );
		}
		echo '</div>';
		foreach ( $tit as $k => $t ) {
			if ( ! $g[ $k ] || ( 'consegnati' === $k && 'consegnati' !== $vedi ) ) {
				continue;
			}
			$azioni = in_array( $k, array( 'problemi', 'ritardo' ), true );
			printf( '<h2 id="ssfa-g-%s" style="margin-top:22px">%s <span class="ssfa-pill grigio">%d</span>%s</h2>', esc_attr( $k ), esc_html( $t ), count( $g[ $k ] ), 'problemi' === $k ? ' ' . self::bottone_email( self::dati()['pacchi'] ) : '' ); // phpcs:ignore
			echo '<table class="widefat striped ssfa-tab"><thead><tr><th>Canale</th><th>Ordine</th><th>Data</th><th>Prodotti</th><th>Destinazione</th><th>Spedire entro</th><th>Tracking</th><th>Spedito</th><th>Consegna promessa</th><th>Stato</th><th>Ultimo evento</th>' . ( $azioni ? '<th>Avvisa il cliente</th>' : '' ) . '</tr></thead><tbody>';
			foreach ( $g[ $k ] as $p ) {
				$ordine  = 'amazon' === $p['canale']
					? '<a href="https://sellercentral.amazon.it/orders-v3/order/' . rawurlencode( $p['ordine'] ) . '" target="_blank">' . esc_html( $p['ordine'] ) . '</a>'
					: '<a href="' . esc_url( admin_url( 'post.php?post=' . (int) ( $p['id'] ?? 0 ) . '&action=edit' ) ) . '">' . esc_html( $p['ordine'] ) . '</a>';
				$ritardo = $p['entro'] && ( ! empty( $p['consegnato'] ) ? $p['consegnato'] > $p['entro'] : $p['entro'] < current_time( 'Y-m-d' ) );
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td style="%s">%s</td><td>%s</td><td>%s</td>%s</tr>',
					'amazon' === $p['canale'] ? 'Amazon' : 'Sito',
					$ordine, // phpcs:ignore
					esc_html( self::data( $p['data'] ) ),
					esc_html( $p['prodotti'] ),
					esc_html( $p['citta'] ?? '' ),
					esc_html( $p['tracking'] ? '' : self::data( $p['spedire'] ) ),
					$p['tracking'] ? '<a href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" target="_blank">' . esc_html( $p['tracking'] ) . '</a>' . ( empty( $p['controllato'] ) ? '' : '<br><a href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni&cerca=' . rawurlencode( $p['tracking'] ) ) ) . '"><small>dati consegna</small></a>' ) : '—', // phpcs:ignore
					esc_html( self::data( $p['spedito'] ) ),
					$ritardo ? 'color:#b32d2e;font-weight:600' : '',
					esc_html( self::data( $p['entro'] ) ),
					self::pill( $p ), // phpcs:ignore
					( ! empty( $p['point'] ) ? '<strong>📍 ' . esc_html( $p['point'] ) . '</strong><br>' : '' ) . esc_html( ( empty( $p['evento'] ) ? '' : $p['quando'] . ' · ' . $p['luogo'] . ' · ' . $p['evento'] ) . ( ! empty( $p['tel'] ) && in_array( $p['stato'] ?? '', array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) ? ' — Sede ' . $p['tel'] : '' ) ), // phpcs:ignore
					$azioni ? '<td>' . self::bottone_cliente( $p ) . '</td>' : '' // phpcs:ignore
				);
			}
			echo '</tbody></table>';
		}
	}

	/** Scheda "prova di consegna" stampabile. */
	public static function prova_html( $a ) {
		$h  = '<div class="ssfa-prova" style="background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:0 0 12px;max-width:900px">';
		$h .= '<h3 style="margin:0 0 8px">Dati di consegna GLS — ' . esc_html( ( 'amazon' === $a['canale'] ? 'ordine Amazon ' : 'ordine sito n. ' ) . $a['ordine'] ) . ' <button type="button" class="button button-small" onclick="var w=window.open(\'\');w.document.write(\'<html><body style=&quot;font-family:Arial&quot;>\'+this.closest(\'.ssfa-prova\').innerHTML+\'</body></html>\');w.document.close();w.print();">Stampa</button></h3>';
		$h .= '<table class="widefat" style="max-width:860px"><tbody>';
		$righe = array(
			'Ordine del'  => self::data( $a['data'] ) . ' ' . substr( $a['data'], 0, 4 ),
			'Prodotti'    => $a['prodotti'],
			'Tracking'    => $a['tracking'],
			'Consegna promessa entro' => $a['entro'] ? self::data( $a['entro'] ) . ' ' . substr( $a['entro'], 0, 4 ) : '',
		) + (array) $a['prova'];
		foreach ( $righe as $k => $v ) {
			if ( '' !== (string) $v ) {
				$h .= '<tr><th style="width:200px">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
			}
		}
		$h .= '</tbody></table><h4 style="margin:10px 0 4px">Storico del corriere</h4><table class="widefat striped" style="max-width:860px"><thead><tr><th>Data e ora</th><th>Luogo</th><th>Stato</th><th>Note</th></tr></thead><tbody>';
		foreach ( (array) $a['storico'] as $e ) {
			$h .= '<tr><td>' . esc_html( $e[0] ) . '</td><td>' . esc_html( $e[1] ) . '</td><td>' . esc_html( $e[2] ) . '</td><td>' . esc_html( $e[3] ?? '' ) . '</td></tr>';
		}
		return $h . '</tbody></table><p style="color:#646970;font-size:11px;margin:6px 0 0">Dati letti dal corriere il ' . esc_html( $a['letto'] ) . '. Link tracking: ' . esc_html( self::link( $a['tracking'], $a['corriere'] ?? '' ) ) . '</p></div>';
	}

	/** Etichetta colorata dello stato del pacco. */
	private static function pill( $p ) {
		$st  = $p['stato'] ?? ( ! $p['tracking'] ? 'non spedito' : ( self::supportato( $p ) ? 'da controllare' : 'non controllato' ) );
		$col = 'consegnato' === $st ? 'verde' : ( in_array( $st, array( 'giacenza', 'problema', 'da ritirare al point', 'non trovato' ), true ) ? 'rosso' : ( 'non spedito' === $st ? 'giallo' : 'blu' ) );
		return '<span class="ssfa-pill ' . $col . '">' . esc_html( ucfirst( $st ) ) . '</span>';
	}

	/* ---------- Avvisi: cliente e sede del corriere ---------- */

	/** Testo per il cliente, secondo lo stato del pacco. */
	public static function testo_cliente( $p ) {
		$neg = get_bloginfo( 'name' );
		$ciao = 'Buongiorno' . ( ! empty( $p['nome_cli'] ) ? ' ' . $p['nome_cli'] : '' ) . ', le scriviamo per il suo ordine ' . $p['ordine'] . ' (' . $p['prodotti'] . ').';
		switch ( $p['stato'] ?? '' ) {
			case 'da ritirare al point':
				$t = ' Il pacco è disponibile per il ritiro presso il GLS Point' . ( ! empty( $p['point'] ) ? ': ' . $p['point'] : '' ) . '. Può ritirarlo con il codice ricevuto da GLS via email o SMS (tracking ' . $p['tracking'] . '). Se non viene ritirato nei prossimi giorni torna indietro: ci scriva se ha bisogno di aiuto.';
				break;
			case 'problema':
			case 'giacenza':
				$t = ' Il corriere non è riuscito a consegnare il pacco (' . rtrim( (string) ( $p['evento'] ?? '' ), '.' ) . '). Può prenotare una nuova consegna dal link ricevuto da ' . ( $p['corriere'] ? $p['corriere'] : 'corriere' ) . ' via email o SMS, oppure risponderci con un recapito e un orario in cui è presente.';
				break;
			default:
				$t = ' Il pacco è in viaggio con un po\' di ritardo, ce ne scusiamo: lo stiamo seguendo con il corriere (tracking ' . $p['tracking'] . ').';
		}
		return $ciao . $t . ' Grazie, ' . $neg;
	}

	/** Nome di battesimo per il saluto ("MARIO ROSSI" → "Mario"). */
	private static function nome( $n ) {
		$n = trim( (string) $n );
		return '' === $n ? '' : ucfirst( strtolower( strtok( $n, ' ' ) ) );
	}

	/** WhatsApp per gli ordini del sito; per Amazon la messaggistica Amazon (le regole Amazon vietano altri canali). */
	public static function bottone_cliente( $p ) {
		$testo = self::testo_cliente( $p );
		if ( 'amazon' === $p['canale'] ) {
			$url      = 'https://sellercentral.amazon.it/messaging/contact?orderID=' . rawurlencode( $p['ordine'] ) . '&marketplaceID=' . rawurlencode( ssfa_settings()['marketplace_id'] );
			$chiama   = '';
			$tel      = preg_replace( '/[^\d+]/', '', (string) ( $p['tel_cli'] ?? '' ) );
			if ( $tel ) {
				$chiama = sprintf( '<a class="button button-small" href="tel:%s" title="Amazon consente di telefonare al cliente per un problema di consegna">📞 %s</a> ', esc_attr( $tel ), esc_html( $tel ) );
			}
			return $chiama . sprintf( '<a class="button button-small ssfa-copia" href="%s" target="_blank" data-testo="%s" title="Apre la chat Amazon dell\'ordine e copia il messaggio: incollalo con Cmd+V">💬 Messaggio Amazon</a>', esc_url( $url ), esc_attr( $testo ) );
		}
		$tel = preg_replace( '/\D/', '', (string) ( $p['tel_cli'] ?? '' ) );
		if ( ! $tel ) {
			return '<small>nessun telefono</small>';
		}
		if ( 10 === strlen( $tel ) && '3' === $tel[0] ) {
			$tel = '39' . $tel;
		}
		return sprintf( '<a class="button button-small" style="background:#25d366;border-color:#1da851;color:#fff" href="https://wa.me/%s?text=%s" target="_blank">WhatsApp</a>', esc_attr( $tel ), rawurlencode( $testo ) );
	}

	/** Email già compilata per la sede del corriere con il riepilogo dei pacchi da sistemare. */
	private static function bottone_email( $pacchi ) {
		$m = self::email_gls( $pacchi );
		if ( ! $m ) {
			return '';
		}
		$s = ssfa_settings();
		return sprintf(
			'<a class="button button-primary" style="vertical-align:middle;margin-left:8px" href="mailto:%s?%ssubject=%s&body=%s" title="%s">✉️ Email alla sede GLS (%d pacchi)</a>%s',
			esc_attr( str_replace( ' ', '', $s['gls_email'] ) ),
			$s['gls_email_cc'] ? 'cc=' . esc_attr( str_replace( ' ', '', $s['gls_email_cc'] ) ) . '&' : '',
			rawurlencode( $m['oggetto'] ),
			rawurlencode( $m['testo'] ),
			esc_attr( 'A: ' . ( $s['gls_email'] ? $s['gls_email'] : '—' ) . ( $s['gls_email_cc'] ? ' · Cc: ' . $s['gls_email_cc'] : '' ) ),
			$m['n'],
			$s['gls_email'] ? '' : ' <small style="font-weight:normal">(scrivi l\'email della sede in Impostazioni → GLS Italia)</small>'
		);
	}

	/**
	 * Testo della segnalazione alla sede GLS: solo giacenze, problemi e pacchi non affidati,
	 * raggruppati per tipo, un blocco per spedizione (testo semplice: il mailto non supporta l'HTML).
	 */
	public static function email_gls( $pacchi ) {
		$s      = ssfa_settings();
		$ieri   = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) ) - DAY_IN_SECONDS );
		$tipi   = array(
			'giacenza'     => array( 'IN GIACENZA', 'Vi chiedo il motivo della giacenza e di riprogrammare la consegna.' ),
			'problema'     => array( 'PROBLEMI DI CONSEGNA', 'Vi chiedo di verificare e di farmi sapere come procedere.' ),
			'non trovato'  => array( 'SENZA INFORMAZIONI DI TRACKING', 'Il tracking non restituisce informazioni: vi chiedo di verificare.' ),
			'non affidato' => array( 'NON ANCORA RITIRATI DA GLS', 'Etichetta creata ma il pacco risulta mai ritirato: vi chiedo di passare a ritirarlo.' ),
		);
		$gruppi = array();
		foreach ( $pacchi as $p ) {
			if ( ! $p['tracking'] || self::is_sda( $p['corriere'] ) ) {
				continue; // solo GLS: la sede GLS non gestisce i pacchi SDA
			}
			$stato = $p['stato'] ?? '';
			if ( 'in attesa di ritiro' === $stato && $p['spedito'] && $p['spedito'] < $ieri ) {
				$stato = 'non affidato';
			}
			if ( ! isset( $tipi[ $stato ] ) ) {
				continue;
			}
			$b = array(
				'Spedizione:   ' . $p['tracking'],
				'Rif. ordine:  ' . $p['ordine'],
				'Spedita il:   ' . self::data( $p['spedito'] ),
				'Destinazione: ' . ( $p['citta'] ?? '' ),
			);
			if ( 'non affidato' !== $stato && ! empty( $p['evento'] ) ) {
				$b[] = 'Ultimo stato: ' . trim( ( $p['quando'] ?? '' ) . ' ' . ( $p['luogo'] ?? '' ) ) . ' - ' . $p['evento'];
			}
			if ( ! empty( $p['point'] ) ) {
				$b[] = 'GLS Point:    ' . $p['point'];
			}
			if ( ! empty( $p['entro'] ) ) {
				$b[] = 'Consegna promessa entro il ' . self::data( $p['entro'] );
			}
			$gruppi[ $stato ][] = implode( "\n", $b );
		}
		if ( ! $gruppi ) {
			return null;
		}
		$n    = 0;
		$riep = array();
		$corpo = '';
		foreach ( $tipi as $k => $t ) {
			if ( empty( $gruppi[ $k ] ) ) {
				continue;
			}
			$n      += count( $gruppi[ $k ] );
			$riep[]  = '- ' . count( $gruppi[ $k ] ) . ' ' . str_ireplace( 'gls', 'GLS', mb_strtolower( $t[0] ) );
			$corpo  .= "\n\n" . str_repeat( '=', 40 ) . "\n" . $t[0] . ' (' . count( $gruppi[ $k ] ) . ")\n" . $t[1] . "\n" . str_repeat( '=', 40 ) . "\n\n" . implode( "\n\n", $gruppi[ $k ] );
		}
		$firma = get_bloginfo( 'name' ) . ( $s['gls_cliente'] ? "\nCodice cliente " . $s['gls_cliente'] . ( $s['gls_sede'] ? ' - sede ' . $s['gls_sede'] : '' ) : '' );
		return array(
			'n'       => $n,
			'oggetto' => 'Segnalazione ' . $n . ( 1 === $n ? ' spedizione' : ' spedizioni' ) . ( $s['gls_cliente'] ? ' - cliente ' . $s['gls_cliente'] : '' ) . ' - ' . get_bloginfo( 'name' ),
			'testo'   => "Buongiorno,\nvi segnalo queste spedizioni da verificare:\n" . implode( "\n", $riep ) . $corpo . "\n\n\nGrazie e buon lavoro,\n" . $firma,
		);
	}
}
