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
		add_action( 'ssfa_cron_spedizioni', array( __CLASS__, 'giro' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'intervalli' ) );
		add_action( 'ssfa_cron_spedizioni_passo', array( __CLASS__, 'passo' ) );
		add_action( 'ssfa_cron_recupero', array( __CLASS__, 'recupero_passo' ) );
		add_action( 'admin_init', array( __CLASS__, 'pianifica' ) );
		add_action( 'wp_ajax_ssfa_trk_det', array( __CLASS__, 'ajax_dettaglio' ) );
		add_action( 'admin_post_ssfa_sedi_gls', array( __CLASS__, 'post_sedi' ) );
		add_action( 'wp_ajax_ssfa_contatto', array( __CLASS__, 'ajax_contatto' ) );
		add_action( 'wp_ajax_ssfa_sede_una', array( __CLASS__, 'ajax_sede_una' ) );
		add_action( 'admin_post_ssfa_pod', array( __CLASS__, 'post_pod' ) );
	}

	const POD     = 'ssfa_pod';
	const POD_URL = 'https://web.spedireonline.cloud/globaltrs/POD-WS-WEB/rest/';

	/** Pulsante "📄 POD" per le spedizioni SDA consegnate ('' per le altre). */
	private static function bottone_pod( $p ) {
		if ( empty( $p['tracking'] ) || 'consegnato' !== ( $p['stato'] ?? '' ) || ! self::is_sda( $p['corriere'] ) || ! class_exists( 'SSFA_Spedireonline' ) || ! SSFA_Spedireonline::api_attiva() ) {
			return '';
		}
		$st  = (string) ( ( (array) get_option( self::POD, array() ) )[ $p['tracking'] ]['stato'] ?? '' );
		$tit = array( 'DISPONIBILE' => '📄 POD ✓', 'IN_LAVORAZIONE' => '📄 POD richiesto', 'IN_ATTESA' => '📄 POD richiesto' );
		return ' <a class="button button-small" target="_blank" rel="noopener" title="Prova di consegna firmata (SDA)" href="' . esc_url( admin_url( 'admin-post.php?action=ssfa_pod&ldv=' . rawurlencode( $p['tracking'] ) . '&_wpnonce=' . wp_create_nonce( 'ssfa_pod' ) ) ) . '">' . esc_html( $tit[ $st ] ?? '📄 POD' ) . '</a>';
	}

	/** Chiamata al servizio POD di spedireonline: risposta decodificata o WP_Error. */
	private static function pod_api( $servizio, $ldv ) {
		$h = array( 'BSSI-TokenKey' => SSFA_Spedireonline::decifra( ssfa_settings()['so_token'] ), 'Accept' => 'application/json' );
		if ( 'richiediPodService' === $servizio ) {
			$r = wp_remote_post( self::POD_URL . $servizio, array( 'timeout' => 60, 'headers' => $h + array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( 'idLdv' => $ldv ) ) ) );
		} else {
			$r = wp_remote_get( self::POD_URL . $servizio . '?idLdv=' . rawurlencode( $ldv ), array( 'timeout' => 60, 'headers' => $h ) );
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 403 === (int) wp_remote_retrieve_response_code( $r ) ) {
			return new WP_Error( 'ssfa_pod', 'Credenziali API spedireonline non valide per il POD.' );
		}
		$b = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $b ) ? $b : new WP_Error( 'ssfa_pod', 'Risposta non valida dal servizio POD (HTTP ' . (int) wp_remote_retrieve_response_code( $r ) . ').' );
	}

	/**
	 * POD SDA: prima prova a scaricarlo (gratis). Se non è ancora stato chiesto, una pagina chiede conferma
	 * perché la richiesta ha un costo (una sola volta per spedizione). In lavorazione: al massimo un controllo l'ora.
	 */
	public static function post_pod() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_pod' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$ldv = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_REQUEST['ldv'] ?? '' ) ) );
		$all = (array) get_option( self::POD, array() );
		$x   = (array) ( $all[ $ldv ] ?? array() );
		$pag = function ( $titolo, $testo, $form = '' ) use ( $ldv ) {
			echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>POD ' . esc_html( $ldv ) . '</title><style>body{font:15px Arial,sans-serif;margin:24px;max-width:620px}.b{padding:12px 18px;font-size:15px;font-weight:700;border:0;border-radius:6px;background:#0b5fa5;color:#fff;cursor:pointer}</style></head><body><h2>📄 ' . esc_html( $titolo ) . '</h2><p>Spedizione SDA <strong>' . esc_html( $ldv ) . '</strong></p>' . $testo . $form . '</body></html>'; // phpcs:ignore
			exit;
		};
		if ( '' === $ldv ) {
			$pag( 'POD', '<p>Lettera di vettura mancante.</p>' );
		}
		$salva = function ( $b ) use ( &$all, $ldv, $x ) {
			$all[ $ldv ] = array_merge( $x, array( 'stato' => (string) ( $b['code'] ?? $b['stato'] ?? '' ), 't' => time() ), ! empty( $b['ticket'] ) ? array( 'ticket' => (string) $b['ticket'] ) : array() );
			update_option( self::POD, array_slice( $all, -300, null, true ), false );
		};
		if ( ! empty( $_POST['richiedi'] ) ) {
			// Richiesta a pagamento: solo dopo la conferma nella pagina.
			$b = self::pod_api( 'richiediPodService', $ldv );
			if ( is_wp_error( $b ) ) {
				$pag( 'POD non richiesto', '<p>❌ ' . esc_html( $b->get_error_message() ) . '</p>' );
			}
			$salva( $b );
			$ok = 'OK' === ( $b['outcome'] ?? '' );
			$pag( $ok ? 'POD richiesto' : 'POD non richiesto', '<p>' . ( $ok ? '✅ ' : '❌ ' ) . esc_html( (string) ( $b['message'] ?? $b['code'] ?? '' ) ) . '</p>' . ( $ok ? '<p>Per SDA il documento lo recupera l\'assistenza BSSI: non è immediato. Riprova più tardi con lo stesso pulsante 📄 POD (lo scarico è gratuito).</p>' : '' ) );
		}
		// In lavorazione e controllato meno di un'ora fa: niente chiamata (limite del servizio).
		if ( in_array( $x['stato'] ?? '', array( 'IN_LAVORAZIONE', 'IN_ATTESA' ), true ) && time() - (int) ( $x['t'] ?? 0 ) < HOUR_IN_SECONDS ) {
			$pag( 'POD in lavorazione', '<p>Richiesto' . ( ! empty( $x['ticket'] ) ? ' (ticket ' . esc_html( $x['ticket'] ) . ')' : '' ) . ': l\'assistenza BSSI lo sta recuperando da SDA.</p><p>Ultimo controllo alle ' . esc_html( wp_date( 'H:i', (int) $x['t'] ) ) . '. Il servizio permette un controllo all\'ora: riprova dopo le ' . esc_html( wp_date( 'H:i', (int) $x['t'] + HOUR_IN_SECONDS ) ) . '.</p>' );
		}
		$b = self::pod_api( 'scaricaPodService', $ldv );
		if ( is_wp_error( $b ) ) {
			$pag( 'POD', '<p>❌ ' . esc_html( $b->get_error_message() ) . '</p>' );
		}
		$code = (string) ( $b['code'] ?? '' );
		if ( 'DA_RICHIEDERE' !== $code ) {
			$salva( $b );
		}
		if ( 'DISPONIBILE' === $code && ! empty( $b['documento'] ) ) {
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: inline; filename="' . sanitize_file_name( (string) ( $b['nomeFile'] ?? 'POD_' . $ldv . '.pdf' ) ) . '"' );
			echo base64_decode( (string) $b['documento'] ); // phpcs:ignore
			exit;
		}
		if ( 'DA_RICHIEDERE' === $code ) {
			$pag(
				'Richiedere il POD?',
				'<p>La prova di consegna di questa spedizione <strong>non è ancora stata richiesta</strong>.</p><p>⚠️ <strong>La richiesta ha un costo</strong> (come da listino spedireonline), addebitato una sola volta per spedizione. Lo scarico poi è gratuito e si può ripetere.</p><p>Per SDA il documento non è immediato: lo recupera l\'assistenza BSSI.</p>',
				'<form method="post"><input type="hidden" name="ldv" value="' . esc_attr( $ldv ) . '"><input type="hidden" name="richiedi" value="1">' . wp_nonce_field( 'ssfa_pod', '_wpnonce', true, false ) . '<button class="b" type="submit">Sì, richiedi il POD (a pagamento)</button></form>'
			);
		}
		$pag( 'POD non ancora disponibile', '<p>' . esc_html( (string) ( $b['message'] ?? $code ) ) . '</p>' . ( in_array( $code, array( 'IN_LAVORAZIONE', 'NON_DISPONIBILE', 'IN_ATTESA' ), true ) ? '<p>Riprova più tardi con lo stesso pulsante (al massimo un controllo all\'ora).</p>' : '' ) );
	}

	public static function intervalli( $s ) {
		$s['ssfa_30min'] = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => 'Ogni 30 minuti',
		);
		$s['ssfa_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Ogni 5 minuti',
		);
		$s['ssfa_4ore'] = array(
			'interval' => 4 * HOUR_IN_SECONDS,
			'display'  => 'Ogni 4 ore',
		);
		return $s;
	}

	/** Controllo ogni 4 ore (3, 7, 11, 15, 19, 23 nel fuso del sito); il riepilogo via email solo al giro delle 7. */
	public static function pianifica() {
		$ev = wp_get_scheduled_event( 'ssfa_cron_spedizioni' );
		if ( $ev && 'ssfa_4ore' === $ev->schedule ) {
			return;
		}
		wp_clear_scheduled_hook( 'ssfa_cron_spedizioni' );
		$t = ( new DateTime( 'today 03:00', wp_timezone() ) )->getTimestamp();
		while ( $t < time() + 60 ) {
			$t += 4 * HOUR_IN_SECONDS;
		}
		wp_schedule_event( $t, 'ssfa_4ore', 'ssfa_cron_spedizioni' );
	}

	/** Giro automatico: l'email solo la prima volta dopo le 7 di ogni giorno. */
	public static function giro() {
		$oggi  = current_time( 'Y-m-d' );
		$email = (int) current_time( 'G' ) >= 7 && get_option( 'ssfa_sped_email_giorno' ) !== $oggi;
		if ( $email ) {
			update_option( 'ssfa_sped_email_giorno', $oggi, false );
		}
		return self::avvia( $email );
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
				'type'         => 'shop_order', // niente rimborsi: non hanno numero ordine né spedizione
				'status'       => array( 'processing', 'completed', 'on-hold' ),
				'date_created' => '>' . ( time() - self::GIORNI * DAY_IN_SECONDS ),
			)
		);
		foreach ( $os as $o ) {
			if ( ! $o instanceof WC_Order || $o instanceof WC_Order_Refund ) {
				continue;
			}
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
			// Token API spedireonline: tracking ufficiale (storico, giacenza, reso). Poi il portale, poi il tracking pubblico Poste.
			if ( SSFA_Spedireonline::api_attiva() ) {
				$so = SSFA_Spedireonline::api_eventi( $p['tracking'] );
				if ( ! is_wp_error( $so ) && $so['ev'] ) {
					return $so;
				}
			}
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
		if ( preg_match( '/^spedizione (cancellata|annullata)/u', $t ) ) {
			return 'annullata';
		}
		// Torna indietro: restituita al mittente, o non più disponibile al GLS Point (non ritirata).
		if ( preg_match( "/restitu\\w*[^.]*mittente|res[oa] (al )?mittente|(ritorn|rientr|consegnat)\\w*[^.]*al mittente|non [eè]'? pi[uù]'? disponibile/u", $t ) ) {
			return 'reso al mittente';
		}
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
			} elseif ( self::is_sda( $p['corriere'] ) && class_exists( 'SSFA_Etichette' ) && SSFA_Etichette::telefono( $p['tracking'] ) ) {
				// Telefono salvato quando l'etichetta è stata generata dalla pagina Etichette.
				$t             = SSFA_Etichette::telefono( $p['tracking'] );
				$p['tel_cli']  = $t['tel'];
				$p['nome_cli'] = $p['nome_cli'] ?? self::nome( $t['nome'] );
			} elseif ( self::is_sda( $p['corriere'] ) && SSFA_Spedireonline::attivo() && SSFA_Spedireonline::api_attiva() ) {
				// Le API non danno il telefono: lo legge dal portale, solo per i pacchi con problemi.
				$so = SSFA_Spedireonline::eventi( $p['tracking'] );
				if ( ! is_wp_error( $so ) && ! empty( $so['prova']['Telefono'] ) ) {
					$p['tel_cli']  = $so['prova']['Telefono'];
					$p['nome_cli'] = $p['nome_cli'] ?? self::nome( $so['prova']['Destinatario'] ?? '' );
				}
			} elseif ( ! self::is_sda( $p['corriere'] ) && class_exists( 'SSFA_Sellsend' ) && SSFA_Sellsend::attivo() ) {
				$dest = SSFA_Sellsend::destinatario( $p['tracking'] );
				if ( ! is_wp_error( $dest ) && $dest['tel'] ) {
					$p['tel_cli']  = $dest['tel'];
					$p['nome_cli'] = $p['nome_cli'] ?? self::nome( $dest['nome'] );
				}
			}
		}
		// Segnato a mano come consegnato (il corriere non ha aggiornato lo stato): resta consegnato.
		$man = ( (array) get_option( self::MANUALE, array() ) )[ (string) $p['tracking'] ] ?? null;
		if ( $man && 'consegnato' !== $p['stato'] ) {
			$p['stato']      = 'consegnato';
			$p['consegnato'] = $man['data'];
			$p['evento']     = 'Segnato a mano come consegnato' . ( '' !== (string) ( $man['nota'] ?? '' ) ? ': ' . $man['nota'] : '' );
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
		self::aggiorna_archivio( $d );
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

	/**
	 * Pacchi usciti dalla lista in corso ma non ancora arrivati (ultimi 40 giorni): ogni giorno rilegge il corriere
	 * e aggiorna lo stato nell'archivio, così la ricerca non mostra «in viaggio» un pacco consegnato o tornato indietro.
	 */
	private static function aggiorna_archivio( $d ) {
		$live = array();
		foreach ( $d['pacchi'] as $p ) {
			$live[ strtoupper( (string) $p['tracking'] ) ] = 1;
		}
		$prima = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 20 * HOUR_IN_SECONDS );
		$fatti = 0;
		foreach ( self::archivio_pacchi( 40 ) as $p ) {
			if ( $fatti >= 15 || isset( $live[ strtoupper( $p['tracking'] ) ] ) || in_array( $p['stato'], array( 'consegnato', 'reso al mittente', 'annullata' ), true ) || ( $p['letto'] ?? '' ) > $prima || ! self::supportato( $p ) ) {
				continue;
			}
			$g = self::eventi( $p );
			++$fatti;
			if ( is_wp_error( $g ) || empty( $g['ev'] ) ) {
				continue;
			}
			$p['stato'] = self::stato_da( $g['ev'][0][2] );
			self::archivia( $p, $g );
			usleep( 700000 );
		}
	}

	/* ---------- Riepilogo ---------- */

	/** Pacchi divisi per gruppo, nell'ordine in cui vanno guardati. */
	public static function gruppi() {
		$oggi = current_time( 'Y-m-d' );
		$ieri = gmdate( 'Y-m-d', strtotime( $oggi ) - DAY_IN_SECONDS );
		// GLS mostra il pacco solo dopo il primo passaggio in sede (anche ore dopo il ritiro, o il lunedì per le etichette
		// del venerdì): «non trovato» è un problema solo se è partito da più di 3 giorni.
		$fresco = gmdate( 'Y-m-d', strtotime( $oggi ) - 3 * DAY_IN_SECONDS );
		$g    = array_fill_keys( array_keys( self::titoli() ), array() );
		foreach ( self::dati()['pacchi'] as $k => $p ) {
			$stato = $p['stato'] ?? '';
			if ( ! $p['tracking'] ) {
				$g['spedire'][ $k ] = $p;
			} elseif ( 'giacenza' === $stato && class_exists( 'SSFA_Gls' ) && SSFA_Gls::svincolato( $p['tracking'] ) ) {
				$g['viaggio'][ $k ] = $p; // giacenza già svincolata: si aspetta la riconsegna
			} elseif ( 'non trovato' === $stato && ( $p['spedito'] ?? '' ) >= $fresco ) {
				$g['viaggio'][ $k ] = $p; // appena spedito: GLS non lo mostra ancora
			} elseif ( in_array( $stato, array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point', 'reso al mittente' ), true ) ) {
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

	/** Link WhatsApp dal numero del cliente (aggiunge 39 ai cellulari italiani senza prefisso). */
	private static function wa( $tel ) {
		$n = preg_replace( '/\D/', '', (string) $tel );
		$n = preg_replace( '/^00/', '', $n );
		if ( 10 >= strlen( $n ) && '3' === substr( $n, 0, 1 ) ) {
			$n = '39' . $n;
		}
		return $n ? 'https://wa.me/' . $n : '';
	}

	/** Bottoncino colorato per l'email. */
	private static function btn( $url, $testo, $col ) {
		return sprintf( '<a href="%s" style="display:inline-block;margin:6px 6px 0 0;padding:6px 12px;border-radius:6px;background:%s;color:#fff;text-decoration:none;font-size:13px;font-weight:600">%s</a>', esc_url( $url ), esc_attr( $col ), esc_html( $testo ) );
	}

	/** Un pacco nell'email HTML: una scheda con ordine, prodotti, stato e bottoni. */
	private static function riga_html( $p, $col ) {
		$amz   = 'amazon' === $p['canale'];
		$url   = $amz ? 'https://sellercentral.amazon.it/orders-v3/order/' . rawurlencode( $p['ordine'] ) : admin_url( 'post.php?post=' . (int) ( $p['id'] ?? 0 ) . '&action=edit' );
		$oggi  = current_time( 'Y-m-d' );
		$h     = '<tr><td style="padding:12px 14px;border-left:4px solid ' . esc_attr( $col ) . ';border-bottom:1px solid #e5e5e5;background:#fff">';
		$h    .= sprintf( '<div style="font-size:15px;font-weight:700"><a href="%s" style="color:#1d2327;text-decoration:none">%s %s</a> <span style="font-weight:400;color:#8c8f94;font-size:13px">%s</span></div>', esc_url( $url ), $amz ? 'Amazon' : 'Sito n.', esc_html( $p['ordine'] ), $p['data'] ? 'del ' . esc_html( self::data( $p['data'] ) ) : '' );
		$h    .= '<div style="font-size:14px;color:#3c434a;margin-top:3px">📦 ' . esc_html( $p['prodotti'] ) . '</div>';
		if ( ! $p['tracking'] ) {
			if ( ! empty( $p['spedire'] ) ) {
				$tardi = substr( $p['spedire'], 0, 10 ) <= $oggi;
				$h    .= sprintf( '<div style="margin-top:6px"><span style="display:inline-block;padding:2px 8px;border-radius:10px;font-size:13px;font-weight:600;background:%s;color:%s">spedire entro %s</span></div>', $tardi ? '#fcf0f1' : '#fcf9e8', $tardi ? '#b32d2e' : '#996800', esc_html( self::data( $p['spedire'] ) ) );
			}
		} else {
			$h .= sprintf( '<div style="font-size:13px;margin-top:5px">🚚 <a href="%s" style="color:#2271b1">%s %s</a>%s</div>', esc_url( self::link( $p['tracking'], $p['corriere'] ) ), esc_html( $p['corriere'] ? $p['corriere'] : 'Tracking' ), esc_html( $p['tracking'] ), $p['entro'] ? ' <span style="color:#8c8f94">· promessa entro ' . esc_html( self::data( $p['entro'] ) ) . '</span>' : '' );
			if ( ! empty( $p['evento'] ) ) {
				$h .= '<div style="font-size:13px;color:#646970;margin-top:3px">' . esc_html( trim( $p['quando'] . ' ' . $p['luogo'] ) . ': ' . $p['evento'] ) . '</div>';
			}
		}
		if ( ! empty( $p['point'] ) ) {
			$h .= '<div style="font-size:13px;margin-top:5px">📍 <strong>' . esc_html( $p['point'] ) . '</strong></div>';
		}
		if ( ! empty( $p['tel_cli'] ) ) {
			$h .= '<div style="font-size:13px;margin-top:5px">👤 ' . esc_html( trim( (string) ( $p['nome_cli'] ?? '' ) ) ) . ' <a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $p['tel_cli'] ) ) . '" style="color:#2271b1">' . esc_html( $p['tel_cli'] ) . '</a></div>';
		}
		if ( ! empty( $p['tel'] ) && in_array( $p['stato'] ?? '', array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) ) {
			$h .= '<div style="font-size:13px;margin-top:3px;color:#646970">☎️ Sede corriere: ' . esc_html( $p['tel'] ) . '</div>';
		}
		$b = '';
		if ( ! empty( $p['tel_cli'] ) && self::wa( $p['tel_cli'] ) && 'da ritirare al point' === ( $p['stato'] ?? '' ) ) {
			$b .= self::btn( self::wa( $p['tel_cli'] ), 'WhatsApp', '#25a244' );
		}
		if ( $amz && $p['tracking'] && in_array( $p['stato'] ?? '', array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) ) {
			$b .= self::btn( 'https://sellercentral.amazon.it/messaging/contact?orderID=' . rawurlencode( $p['ordine'] ), 'Messaggio Amazon', '#232f3e' );
		}
		return $h . ( $b ? '<div>' . $b . '</div>' : '' ) . '</td></tr>';
	}

	public static function invia_email() {
		$s = ssfa_settings();
		if ( empty( $s['sped_email'] ) || ! ssfa_email_lista( $s['alert_email'] ) ) {
			return false;
		}
		$m = self::email_html();
		return wp_mail( array_map( 'trim', explode( ',', ssfa_email_lista( $s['alert_email'] ) ) ), $m['oggetto'], $m['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/** Riepilogo del mattino in HTML (leggibile anche da telefono). */
	public static function email_html() {
		$g   = self::gruppi();
		$tit = self::titoli();
		// I pacchi al GLS Point / Locker in una sezione a parte: è il cliente che deve ritirarli, si avvisa lui.
		$point         = array_filter( $g['problemi'], fn( $p ) => 'da ritirare al point' === ( $p['stato'] ?? '' ) );
		$g['problemi'] = array_diff_key( $g['problemi'], $point );
		$sez           = array(
			'point'    => array( 'Al Point / Locker: avvisa il cliente', '#dba617', $point ),
			'spedire'  => array( $tit['spedire'], '#2271b1', $g['spedire'] ),
			'problemi' => array( $tit['problemi'], '#b32d2e', $g['problemi'] ),
			'ritardo'  => array( $tit['ritardo'], '#d63638', $g['ritardo'] ),
			'ieri'     => array( $tit['ieri'], '#00a32a', $g['ieri'] ),
		);
		$kpi = array(
			array( 'Da spedire', count( $g['spedire'] ), '#2271b1' ),
			array( 'Al Point', count( $point ), '#dba617' ),
			array( 'Problemi', count( $g['problemi'] ), '#b32d2e' ),
			array( 'In ritardo', count( $g['ritardo'] ), '#d63638' ),
			array( 'In viaggio', count( $g['viaggio'] ), '#646970' ),
			array( 'Consegnati ieri', count( $g['ieri'] ), '#00a32a' ),
		);
		$h  = '<div style="background:#f0f0f1;padding:12px 0;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1d2327">';
		$h .= '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="max-width:640px;margin:0 auto;border-collapse:collapse">';
		$h .= '<tr><td style="padding:4px 14px 12px"><div style="font-size:20px;font-weight:700">Spedizioni</div><div style="font-size:13px;color:#646970">' . esc_html( get_bloginfo( 'name' ) . ' · ' . date_i18n( 'l j F Y' ) ) . '</div></td></tr>';
		// Riquadri con i numeri: 3 per riga, si leggono bene anche dal telefono.
		$h .= '<tr><td style="padding:0 8px 8px"><table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;border-spacing:6px">';
		foreach ( array_chunk( $kpi, 3 ) as $riga ) {
			$h .= '<tr>';
			foreach ( $riga as $k ) {
				$h .= sprintf( '<td width="33%%" style="background:#fff;border-radius:8px;border-top:3px solid %s;padding:8px 6px;text-align:center"><div style="font-size:24px;font-weight:700;color:%s">%d</div><div style="font-size:12px;color:#646970">%s</div></td>', esc_attr( $k[2] ), esc_attr( $k[1] ? $k[2] : '#a7aaad' ), (int) $k[1], esc_html( $k[0] ) );
			}
			$h .= '</tr>';
		}
		$h .= '</table></td></tr>';
		foreach ( $sez as $x ) {
			if ( ! $x[2] ) {
				continue;
			}
			$h .= sprintf( '<tr><td style="padding:16px 14px 6px;font-size:16px;font-weight:700;color:%s">%s <span style="display:inline-block;min-width:18px;padding:1px 7px;border-radius:10px;background:%s;color:#fff;font-size:12px;text-align:center">%d</span></td></tr>', esc_attr( $x[1] ), esc_html( $x[0] ), esc_attr( $x[1] ), count( $x[2] ) );
			$h .= '<tr><td style="padding:0 8px"><table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;border-radius:8px;overflow:hidden">';
			foreach ( $x[2] as $p ) {
				$h .= self::riga_html( $p, $x[1] );
			}
			$h .= '</table></td></tr>';
		}
		$h .= '<tr><td style="padding:18px 14px;text-align:center">' . self::btn( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni' ), 'Apri tutti i dettagli', '#2271b1' ) . '</td></tr>';
		$h .= '</table></div>';
		$ogg = sprintf( '[%s] Spedizioni: %d da spedire, %d al Point, %d problemi, %d in ritardo', get_bloginfo( 'name' ), count( $g['spedire'] ), count( $point ), count( $g['problemi'] ), count( $g['ritardo'] ) );
		return array( 'oggetto' => $ogg, 'html' => $h );
	}

	/* ---------- Scheda nel pannello ---------- */

	public static function scheda() {
		$d    = self::dati();
		$g    = self::gruppi();
		$tit  = self::titoli();
		$vedi = sanitize_key( $_GET['gruppo'] ?? '' ); // phpcs:ignore
		echo SSFA_Ordini_Amz::stile(); // phpcs:ignore
		echo '<p class="ssfa-sotto" style="margin-top:14px">Ordini degli ultimi ' . (int) self::GIORNI . ' giorni spediti da te (Amazon e sito), con lo stato letto da GLS e SDA. Il controllo si ripete ogni 4 ore (3, 7, 11, 15, 19, 23); il riepilogo via email arriva al giro delle 7.</p>';
		// Barra: aggiorna + ricerca nell'archivio dati di consegna.
		$q = sanitize_text_field( wp_unslash( $_GET['cerca'] ?? '' ) ); // phpcs:ignore
		printf(
			'<div class="ssfa-barra"><button type="button" class="button button-primary" id="ssfa-sped-aggiorna">Aggiorna ora</button><span id="ssfa-sped-stato" style="color:#646970">%s</span><form method="get" style="display:flex;gap:8px;margin-left:auto"><input type="hidden" name="page" value="seller-sync-for-amazon"><input type="hidden" name="tab" value="spedizioni"><input type="search" name="cerca" value="%s" placeholder="Ordine, tracking o nome"><button class="button">Cerca dati di consegna</button></form></div>',
			esc_html( $d['fine'] ? 'Ultimo controllo: ' . mysql2date( 'd/m/Y H:i', $d['fine'] ) : $d['messaggio'] ),
			esc_attr( $q )
		);
		// Controllo fermo (es. un errore durante il giro automatico): meglio dirlo che mostrare stati vecchi.
		$ultimo = $d['fine'] ? $d['fine'] : $d['inizio'];
		if ( $ultimo && strtotime( $ultimo ) < current_time( 'timestamp' ) - ( $d['fine'] ? 9 : 2 ) * HOUR_IN_SECONDS ) {
			printf( '<div class="notice notice-error inline"><p><strong>Gli stati dei pacchi sono fermi al %s</strong>: il controllo automatico (ogni 4 ore) non è andato a buon fine. Premi «Aggiorna ora»; se si ripete, dimmelo.</p></div>', esc_html( mysql2date( 'd/m H:i', $ultimo ) ) );
		}
		if ( $q ) {
			$trovati = self::cerca( $q );
			$avv     = self::annullate_html( $q, $trovati );
			echo $avv; // phpcs:ignore
			if ( ! $trovati && '' === $avv ) {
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

	/**
	 * Scheda Tracking nella pagina Etichette, come in Sell&Send: filtri con i conteggi a sinistra,
	 * elenco al centro, riepilogo e grafico spedite/consegnate a destra.
	 */
	/** Nome e cognome dei destinatari: ordine Amazon/sito → nome, tracking → nome (etichette fatte da qui). */
	private static function nomi( $tutti ) {
		global $wpdb;
		$m = array();
		foreach ( (array) get_option( class_exists( 'SSFA_Etichette' ) ? SSFA_Etichette::TEL : 'ssfa_so_tel', array() ) as $t => $x ) {
			if ( ! empty( $x['nome'] ) ) {
				$m[ 't:' . strtoupper( (string) $t ) ] = (string) $x['nome'];
				if ( ! empty( $x['rif'] ) ) {
					$m[ 'o:' . $x['rif'] ] = (string) $x['nome'];
				}
			}
		}
		// Destinatario letto dal corriere (archivio dati di consegna) ed etichette GLS fatte da qui.
		for ( $i = 0; $i <= self::MESI; $i++ ) {
			foreach ( (array) get_option( self::chiave_mese( gmdate( 'Y-m-d', strtotime( "-$i months" ) ) ), array() ) as $t => $a ) {
				$n = trim( (string) ( $a['prova']['Destinatario'] ?? '' ) );
				if ( '' !== $n && ! isset( $m[ 't:' . strtoupper( (string) $t ) ] ) ) {
					$m[ 't:' . strtoupper( (string) $t ) ] = $n;
				}
			}
		}
		if ( class_exists( 'SSFA_Gls' ) ) {
			foreach ( SSFA_Gls::elenco() as $t => $x ) {
				if ( ! empty( $x['nome'] ) && ! isset( $m[ 't:' . strtoupper( (string) $t ) ] ) ) {
					$m[ 't:' . strtoupper( (string) $t ) ] = (string) $x['nome'];
				}
			}
		}
		$az = array();
		$id = array();
		foreach ( $tutti as $p ) {
			if ( ! empty( $p['prova']['Destinatario'] ) && ! empty( $p['tracking'] ) && ! isset( $m[ 't:' . strtoupper( (string) $p['tracking'] ) ] ) ) {
				$m[ 't:' . strtoupper( (string) $p['tracking'] ) ] = trim( (string) $p['prova']['Destinatario'] );
			}
			if ( 'amazon' === $p['canale'] ) {
				$az[] = (string) $p['ordine'];
			} elseif ( ! empty( $p['id'] ) ) {
				$id[] = (int) $p['id'];
			}
		}
		foreach ( array_chunk( $az, 500 ) as $pz ) {
			$in = "'" . implode( "','", array_map( 'esc_sql', $pz ) ) . "'";
			foreach ( $wpdb->get_results( "SELECT a.meta_value az, f.meta_value fn, l.meta_value ln FROM {$wpdb->postmeta} a LEFT JOIN {$wpdb->postmeta} f ON f.post_id = a.post_id AND f.meta_key = '_shipping_first_name' LEFT JOIN {$wpdb->postmeta} l ON l.post_id = a.post_id AND l.meta_key = '_shipping_last_name' WHERE a.meta_key = '_ssfa_amazon_id' AND a.meta_value IN ($in)" ) as $r ) { // phpcs:ignore
				$n = trim( $r->fn . ' ' . $r->ln );
				if ( '' !== $n && ! isset( $m[ 'o:' . $r->az ] ) && false === stripos( $n, 'cliente amazon' ) ) {
					$m[ 'o:' . $r->az ] = $n;
				}
			}
		}
		foreach ( array_chunk( $id, 500 ) as $pz ) {
			$in = implode( ',', array_map( 'intval', $pz ) );
			foreach ( $wpdb->get_results( "SELECT p.ID id, COALESCE(NULLIF(f.meta_value,''), bf.meta_value) fn, COALESCE(NULLIF(l.meta_value,''), bl.meta_value) ln FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_shipping_first_name' LEFT JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = '_shipping_last_name' LEFT JOIN {$wpdb->postmeta} bf ON bf.post_id = p.ID AND bf.meta_key = '_billing_first_name' LEFT JOIN {$wpdb->postmeta} bl ON bl.post_id = p.ID AND bl.meta_key = '_billing_last_name' WHERE p.ID IN ($in)" ) as $r ) { // phpcs:ignore
				$n = trim( $r->fn . ' ' . $r->ln );
				if ( '' !== $n ) {
					$m[ 's:' . $r->id ] = $n;
				}
			}
		}
		return $m;
	}

	/**
	 * Etichette annullate (e rifatte) che corrispondono alla ricerca (numero, ordine o nome): per GLS sono
	 * cancellate e non hanno tracking, quindi si dice con quale numero è partito il pacco. HTML degli avvisi.
	 */
	private static function annullate_html( $q, $gia = array() ) {
		$parole = preg_split( '/\s+/', strtolower( trim( (string) $q ) ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parole || strlen( trim( (string) $q ) ) < 4 || ! class_exists( 'SSFA_Etichette' ) ) {
			return '';
		}
		$el  = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::elenco() : array();
		$out = '';
		foreach ( (array) get_option( SSFA_Etichette::TEL, array() ) as $t => $x ) {
			if ( isset( $el[ $t ] ) || isset( $gia[ $t ] ) || ! preg_match( '/^[A-Z]{2}\d+$/', (string) $t ) || ( $x['data'] ?? '' ) < gmdate( 'Y-m-d', strtotime( '-365 days' ) ) ) {
				continue; // solo GLS: le LDV SDA non sono nell'elenco GLS ma non sono annullate
			}
			$rif   = (string) ( $x['rif'] ?? '' );
			$testo = strtolower( $t . ' ' . $rif . ' ' . ( $x['nome'] ?? '' ) . ' ' . ( $x['loc'] ?? '' ) );
			foreach ( $parole as $w ) {
				if ( false === strpos( $testo, $w ) ) {
					continue 2;
				}
			}
			$dopo = array();
			foreach ( $el as $t2 => $y ) {
				if ( (string) ( $y['rif'] ?? '' ) === $rif || in_array( $rif, array_column( (array) ( $y['extra'] ?? array() ), 'rif' ), true ) ) {
					$dopo[] = 'GLS ' . $t2;
				}
			}
			$pk = self::dati()['pacchi'][ 'a:' . $rif ] ?? array(); // tracking confermato su Amazon (anche SDA)
			if ( ! empty( $pk['tracking'] ) && $pk['tracking'] !== $t && ! array_filter( $dopo, fn( $z ) => false !== strpos( $z, (string) $pk['tracking'] ) ) ) {
				$dopo[] = trim( $pk['corriere'] . ' ' . $pk['tracking'] );
			}
			foreach ( '' !== $rif ? self::cerca( $rif ) : array() as $t2 => $y ) {
				if ( $t2 !== $t && ! array_filter( $dopo, fn( $z ) => false !== strpos( $z, (string) $t2 ) ) ) {
					$dopo[] = ( $y['corriere'] ?: 'corriere' ) . ' ' . $t2;
				}
			}
			$out .= sprintf(
				'<div class="notice notice-warning inline" style="margin:8px 0"><p><strong>%s è un\'etichetta annullata</strong> (ordine %s · %s · %s, creata il %s): per GLS risulta cancellata e non ha tracking. %s</p></div>',
				esc_html( $t ),
				esc_html( $rif ),
				esc_html( (string) ( $x['nome'] ?? '' ) ),
				esc_html( (string) ( $x['loc'] ?? '' ) ),
				esc_html( mysql2date( 'd/m/Y', (string) ( $x['data'] ?? '' ) ) ),
				esc_html( $dopo ? 'Il pacco è partito con: ' . implode( ', ', $dopo ) . '. Controlla che sul pacco ci sia questa etichetta e non quella annullata.' : 'Non trovo un\'etichetta nuova per questo ordine.' )
			);
		}
		return $out;
	}

	/** Pacchi dell'archivio consegne (ultimi $giorni), nello stesso formato di quelli in corso: chiave "z:tracking". */
	private static function archivio_pacchi( $giorni = 365 ) {
		$out = array();
		$lim = gmdate( 'Y-m-d', strtotime( '-' . (int) $giorni . ' days' ) );
		for ( $i = 0; $i <= self::MESI; $i++ ) {
			foreach ( (array) get_option( self::chiave_mese( gmdate( 'Y-m-d', strtotime( "-$i months" ) ) ), array() ) as $t => $a ) {
				if ( ( $a['data'] ?? '' ) < $lim ) {
					continue;
				}
				$ev   = (array) ( ( (array) ( $a['storico'] ?? array() ) )[0] ?? array() );
				$cons = 'consegnato' === ( $a['stato'] ?? '' ) && preg_match( '#(\d\d)/(\d\d)/(\d{4})#', (string) ( $ev[0] ?? '' ), $m ) ? $m[3] . '-' . $m[2] . '-' . $m[1] : '';
				$out[ 'z:' . $t ] = array(
					'canale'     => (string) ( $a['canale'] ?? 'amazon' ),
					'ordine'     => (string) ( $a['ordine'] ?? '' ),
					'id'         => 0,
					'data'       => (string) ( $a['data'] ?? '' ),
					'prodotti'   => (string) ( $a['prodotti'] ?? '' ),
					'corriere'   => (string) ( $a['corriere'] ?? '' ),
					'tracking'   => (string) $t,
					'spedito'    => (string) ( $a['data'] ?? '' ),
					'spedire'    => '',
					'entro'      => (string) ( $a['entro'] ?? '' ),
					'stato'      => (string) ( $a['stato'] ?? '' ),
					'consegnato' => $cons,
					'quando'     => (string) ( $ev[0] ?? '' ),
					'evento'     => (string) ( $ev[2] ?? '' ),
					'citta'      => (string) ( $ev[1] ?? '' ),
					'prova'      => (array) ( $a['prova'] ?? array() ),
					'letto'      => (string) ( $a['letto'] ?? '' ),
					'archivio'   => 1,
				);
			}
		}
		return $out;
	}

	/** Spedizioni del codice cliente GLS (ultimo anno) come pacchi: chiave "g:tracking". */
	private static function pacchi_gls() {
		$l = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::spedizioni_periodo( 365 ) : array();
		if ( is_wp_error( $l ) ) {
			return array();
		}
		$out = array();
		foreach ( $l as $t => $x ) {
			$out[ 'g:' . $t ] = array(
				'canale'   => preg_match( '/^\d{3}-\d{7}-\d{7}$/', $x['rif'] ) ? 'amazon' : 'sito',
				'ordine'   => $x['rif'],
				'id'       => 0,
				'data'     => $x['data'],
				'prodotti' => $x['colli'] . ' coll' . ( 1 === $x['colli'] ? 'o' : 'i' ) . ' · ' . $x['peso'] . ' kg',
				'corriere' => 'GLS',
				'tracking' => (string) $t,
				'spedito'  => $x['data'],
				'spedire'  => '',
				'entro'    => '',
				'citta'    => trim( $x['loc'] . ( '' !== $x['prov'] ? ' (' . $x['prov'] . ')' : '' ) ),
				'cerca'    => $x['ind'],
				'prova'    => array( 'Destinatario' => $x['nome'] ),
				'gls_lista' => 1,
			);
		}
		return $out;
	}

	public static function tracking() {
		$d    = self::dati();
		$g    = self::gruppi();
		$tutti = $d['pacchi'];
		$oggi = current_time( 'Y-m-d' );
		$f    = sanitize_key( $_GET['f'] ?? '' ); // phpcs:ignore
		$base = admin_url( 'admin.php?page=ssfa-etichette&vista=tracking' );
		$corr = fn( $p ) => false !== stripos( (string) ( $p['corriere'] ?? '' ), 'gls' ) ? 'GLS' : ( false !== stripos( (string) ( $p['corriere'] ?? '' ), 'sda' ) ? 'SDA' : 'altro' );
		$filtri = array(
			'attenzione' => array( 'Attenzione', '#c62828', $g['problemi'] ),
			'ritardo'    => array( 'In ritardo', '#e2b007', $g['ritardo'] ),
			'gls'        => array( 'GLS', '#061ab1', array_filter( $tutti, fn( $p ) => $p['tracking'] && 'GLS' === $corr( $p ) && 'consegnato' !== ( $p['stato'] ?? '' ) ) ),
			'sda'        => array( 'SDA', '#0b5fa5', array_filter( $tutti, fn( $p ) => $p['tracking'] && 'SDA' === $corr( $p ) && 'consegnato' !== ( $p['stato'] ?? '' ) ) ),
			'spedire'    => array( 'Da spedire', '#37474f', $g['spedire'] ),
			'viaggio'    => array( 'In viaggio', '#1e66c7', $g['viaggio'] ),
			'problemi'   => array( 'Giacenze e problemi', '#c62828', $g['problemi'] ),
			'consegnati' => array( 'Consegnati', '#2e7d32', $g['consegnati'] ),
		);
		// Resi al mittente (ultimi 60 giorni): quelli in corso e quelli già usciti dalla lista (archivio).
		$resi = array_filter( $tutti, fn( $p ) => 'reso al mittente' === ( $p['stato'] ?? '' ) );
		$in   = array_flip( array_map( fn( $p ) => strtoupper( (string) $p['tracking'] ), $resi ) );
		foreach ( self::archivio_pacchi( 60 ) as $kz => $pz ) {
			if ( 'reso al mittente' === $pz['stato'] && ! isset( $in[ strtoupper( $pz['tracking'] ) ] ) ) {
				$resi[ $kz ] = $pz;
			}
		}
		$filtri['resi'] = array( 'Resi al mittente', '#8e24aa', $resi );
		if ( ! isset( $filtri[ $f ] ) ) {
			$f = $g['problemi'] ? 'attenzione' : ( $g['ritardo'] ? 'ritardo' : 'viaggio' );
		}
		// Ricerca: numero di spedizione, numero d'ordine, nome e cognome (anche in ordine inverso), città, prodotto.
		$q    = trim( sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) ); // phpcs:ignore
		$dove = $tutti;
		$avv  = '';
		if ( '' !== $q ) {
			// La ricerca guarda anche l'archivio dell'ultimo anno (pacchi già consegnati o usciti dai 15 giorni).
			$in = array_flip( array_filter( array_map( fn( $p ) => (string) $p['tracking'], $tutti ) ) );
			foreach ( self::archivio_pacchi( 365 ) as $kz => $pz ) {
				if ( ! isset( $in[ $pz['tracking'] ] ) ) {
					$dove[ $kz ]           = $pz;
					$in[ $pz['tracking'] ] = true;
				}
			}
			// ...e tutte le spedizioni del codice cliente GLS (anche quelle fatte fuori dal plugin).
			foreach ( self::pacchi_gls() as $kg => $pg ) {
				if ( ! isset( $in[ $pg['tracking'] ] ) ) {
					$dove[ $kg ] = $pg;
				}
			}
		}
		$nomi = self::nomi( $dove );
		$nome = fn( $kp, $p ) => $nomi[ 't:' . strtoupper( (string) $p['tracking'] ) ] ?? ( $nomi[ 'o:' . $p['ordine'] ] ?? ( $nomi[ 's:' . ( $p['id'] ?? 0 ) ] ?? '' ) );
		if ( '' !== $q ) {
			$parole = preg_split( '/\s+/', strtolower( $q ) );
			$trovati = array();
			$avv     = self::annullate_html( $q );
			foreach ( $dove as $kp => $p ) {
				$testo = strtolower( $p['tracking'] . ' ' . $p['ordine'] . ' ' . $nome( $kp, $p ) . ' ' . ( $p['citta'] ?? '' ) . ' ' . $p['prodotti'] . ' ' . ( $p['cerca'] ?? '' ) );
				$ok    = true;
				foreach ( $parole as $w ) {
					$ok = $ok && false !== strpos( $testo, $w );
				}
				if ( $ok ) {
					$trovati[ $kp ] = $p;
				}
			}
			$filtri['cerca'] = array( 'Ricerca «' . $q . '»', '#2271b1', $trovati );
			$f               = 'cerca';
		}
		$riga_f = function ( $k ) use ( $filtri, $f, $base ) {
			printf( '<a href="%s" style="display:flex;gap:8px;align-items:center;padding:4px 12px;text-decoration:none;color:#1d2327;%s"><span style="min-width:28px;text-align:center;border-radius:3px;font-size:11px;padding:1px 4px;color:#fff;background:%s">%d</span>%s</a>', esc_url( $base . '&f=' . $k ), $k === $f ? 'background:#c9def0;font-weight:600' : '', count( $filtri[ $k ][2] ) ? esc_attr( $filtri[ $k ][1] ) : '#9db3c8', count( $filtri[ $k ][2] ), esc_html( $filtri[ $k ][0] ) );
		};
		echo '<style>#ssfa-trk{display:grid;grid-template-columns:200px minmax(0,1fr) 380px;gap:12px;padding:14px}#ssfa-trk>div{position:relative;min-width:0}.ssfa-pchiudi{position:absolute;top:4px;right:4px;z-index:5;border:1px solid #c3c4c7;background:#fff;border-radius:3px;cursor:pointer;font-size:13px;line-height:18px;padding:0 6px;color:#50575e}.ssfa-pchiuso{display:none;cursor:pointer;background:#dbeaf6;border-radius:4px;height:100%;min-height:300px;writing-mode:vertical-rl;text-align:center;font-weight:600;color:#061ab1;padding:10px 0}.ssfa-pchiuso span:before{content:"» "}#ssfa-trk .chiuso>.ssfa-pchiuso{display:block}#ssfa-trk .chiuso>:not(.ssfa-pchiuso){display:none}#ssfa-trk-cx{overflow-x:auto}</style>';
		echo '<div id="ssfa-trk">';
		echo '<div id="ssfa-trk-sx"><div class="ssfa-pchiuso" data-p="sx" title="Riapri"><span>Filtri</span></div><div style="background:#dbeaf6;border-radius:4px;padding:6px 0;align-self:start"><button type="button" class="ssfa-pchiudi" data-p="sx" title="Nascondi questo pannello">«</button><form method="get" style="margin:6px 10px 4px;display:flex;gap:4px"><input type="hidden" name="page" value="ssfa-etichette"><input type="hidden" name="vista" value="tracking"><input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="🔍 Spedizione, ordine, nome…" style="flex:1;min-width:0" title="Numero di spedizione, numero d\'ordine, nome e cognome del cliente, città o prodotto"><button class="button">Cerca</button></form>' . ( '' !== $q ? '<a href="' . esc_url( $base ) . '" style="display:block;margin:0 12px 4px;font-size:12px">✕ Togli la ricerca</a>' : '' ) . '<h4 style="margin:6px 12px">Filtri rapidi</h4>';
		array_map( $riga_f, array( 'attenzione', 'ritardo' ) );
		echo '<h4 style="margin:10px 12px 6px">Corriere</h4>';
		array_map( $riga_f, array( 'gls', 'sda' ) );
		echo '<h4 style="margin:10px 12px 6px">Stati</h4>';
		array_map( $riga_f, array( 'spedire', 'viaggio', 'problemi', 'resi', 'consegnati' ) );
		echo '</div></div>';

		// Elenco.
		$lista = $filtri[ $f ][2];
		// Corriere dentro il filtro scelto (es. Consegnati solo GLS o solo SDA): pulsantini con i conteggi.
		$cf   = strtoupper( sanitize_key( $_GET['c'] ?? '' ) ); // phpcs:ignore
		$cf   = in_array( $cf, array( 'GLS', 'SDA' ), true ) && ! in_array( $f, array( 'gls', 'sda' ), true ) ? $cf : '';
		$nc   = array(
			''    => count( $lista ),
			'GLS' => count( array_filter( $lista, fn( $p ) => 'GLS' === $corr( $p ) ) ),
			'SDA' => count( array_filter( $lista, fn( $p ) => 'SDA' === $corr( $p ) ) ),
		);
		$chip = '';
		if ( ! in_array( $f, array( 'gls', 'sda' ), true ) && $nc['GLS'] && $nc['SDA'] ) {
			$u0   = $base . '&f=' . rawurlencode( $f ) . ( '' !== $q ? '&q=' . rawurlencode( $q ) : '' );
			$col  = array( '' => '#50575e', 'GLS' => '#061ab1', 'SDA' => '#0b5fa5' );
			$chip = '<div style="display:flex;gap:6px;align-items:center;padding:6px 10px;border-bottom:1px solid #f0f0f1"><span class="ssfa-sotto" style="margin:0">Corriere:</span>';
			foreach ( array( '' => 'Tutti', 'GLS' => 'GLS', 'SDA' => 'SDA' ) as $kc => $nm ) {
				$on    = $kc === $cf;
				$chip .= '<a href="' . esc_url( $u0 . ( '' !== $kc ? '&c=' . strtolower( $kc ) : '' ) ) . '" style="text-decoration:none;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;border:1px solid ' . $col[ $kc ] . ';' . ( $on ? 'background:' . $col[ $kc ] . ';color:#fff' : 'background:#fff;color:' . $col[ $kc ] ) . '">' . esc_html( $nm ) . ' ' . (int) $nc[ $kc ] . '</a>';
			}
			$chip .= '</div>';
		}
		if ( '' !== $cf ) {
			$lista = array_filter( $lista, fn( $p ) => $cf === $corr( $p ) );
		}
		uasort( $lista, fn( $a, $b ) => strcmp( (string) ( $a['spedito'] ?? $a['data'] ), (string) ( $b['spedito'] ?? $b['data'] ) ) );
		$azioni = in_array( $f, array( 'attenzione', 'ritardo', 'problemi' ), true );
		printf( '<div id="ssfa-trk-cx"><div class="ssfa-pchiuso" data-p="cx" title="Riapri"><span>Elenco spedizioni</span></div><div style="background:#fff;border:1px solid #dcdcde;border-radius:4px;min-width:0"><div class="ssfa-barra" style="margin:0;padding-right:40px"><button type="button" class="ssfa-pchiudi" data-p="cx" title="Nascondi questo pannello">«</button><strong>%s (%d)</strong>' . str_replace( '%', '%%', self::bottone_email( $tutti ) ) . '<button type="button" class="button" id="ssfa-sped-aggiorna" style="margin-left:auto">🔄 Aggiorna ora</button><span id="ssfa-sped-stato" class="ssfa-sotto" style="margin:0">%s</span><a class="button" href="%s">Vista completa</a></div>', esc_html( $filtri[ $f ][0] ), count( $lista ), esc_html( $d['fine'] ? 'controllo ' . mysql2date( 'd/m H:i', $d['fine'] ) : '' ), esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=spedizioni' ) ) );
		echo '<style>.ssfa-info{position:relative;max-width:190px}.ssfa-info .b{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:190px;font-size:12px;color:#50575e}.ssfa-info .pop{display:none;position:absolute;z-index:30;left:0;top:100%;width:320px;background:#fff;border:1px solid #c3c4c7;box-shadow:0 4px 14px rgba(0,0,0,.15);padding:8px 10px;font-size:12px;line-height:1.45;white-space:normal}.ssfa-info:hover .pop{display:block}.ssfa-trk-riga td{vertical-align:middle}</style>';
		echo '' !== $avv ? '<div style="padding:0 10px">' . $avv . '</div>' : ''; // phpcs:ignore
		echo $chip; // phpcs:ignore
		echo '<table class="widefat striped ssfa-tab" id="ssfa-trk-tab" style="border:0"><thead><tr><th></th><th>Ordine</th><th class="ssfa-ord-col" data-c="2" style="cursor:pointer" title="Ordina per data di spedizione">Spedito ⇅</th><th class="num ssfa-ord-col" data-c="3" style="cursor:pointer" title="Ordina per giorni">giorni ⇅</th><th>Destinazione</th><th>Info</th><th><select id="ssfa-trk-stato" style="font-weight:600;min-height:26px;padding:0 20px 0 4px"><option value="">Stato: tutti</option></select></th>' . ( $azioni ? '<th></th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $lista as $kp => $p ) {
			$c   = $corr( $p );
			$gg  = $p['spedito'] ? (int) floor( ( strtotime( 'consegnato' === ( $p['stato'] ?? '' ) && ! empty( $p['consegnato'] ) ? $p['consegnato'] : $oggi ) - strtotime( $p['spedito'] ) ) / DAY_IN_SECONDS ) : null;
			$rit = $p['entro'] && ( ! empty( $p['consegnato'] ) ? $p['consegnato'] > $p['entro'] : $p['entro'] < $oggi );
			printf(
				'<tr class="ssfa-trk-riga" data-k="' . esc_attr( $kp ) . '" style="cursor:pointer"><td>%s</td><td>%s<br><small>%s</small></td><td>%s</td><td class="num" style="%s">%s</td><td>%s</td><td class="ssfa-info">%s</td><td>%s</td>%s</tr>',
				$p['tracking'] ? '<a href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" target="_blank" title="' . esc_attr( $p['tracking'] ) . '"><span class="ssfa-pill" style="background:' . ( 'SDA' === $c ? '#0b5fa5' : '#061ab1' ) . ';color:#fff">' . esc_html( 'altro' === $c ? ( $p['corriere'] ?: '?' ) : $c ) . '</span></a>' : '—', // phpcs:ignore
				( class_exists( 'SSFA_Etichette' ) ? SSFA_Etichette::link_ordine( (string) $p['ordine'], (int) ( $p['id'] ?? 0 ) ) : esc_html( $p['ordine'] ) ) . ( '' !== $nome( $kp, $p ) ? '<br><span style="color:#50575e">' . esc_html( $nome( $kp, $p ) ) . '</span>' : '' ), // phpcs:ignore
				esc_html( $p['prodotti'] ),
				esc_html( $p['tracking'] ? self::data( $p['spedito'] ) : 'entro ' . self::data( $p['spedire'] ) ),
				$rit ? 'color:#d63638;font-weight:600' : '',
				null === $gg ? '' : (int) $gg,
				esc_html( $p['citta'] ?? '' ),
				self::info_breve( $p ), // phpcs:ignore
				self::pill( $p ), // phpcs:ignore
				$azioni ? '<td>' . self::bottone_cliente( $p ) . '</td>' : '' // phpcs:ignore
			);
		}
		if ( ! $lista ) {
			echo '<tr><td colspan="8">' . ( 'cerca' === $f ? ( '' !== $avv ? 'È un\'etichetta annullata: vedi l\'avviso sopra.' : 'Nessuna spedizione trovata nell\'ultimo anno.' ) : 'Nessuna spedizione.' ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';

		// Riepilogo e grafico (ultimi giorni controllati).
		$in_corso = count( $g['viaggio'] ) + count( $g['ritardo'] ) + count( $g['problemi'] );
		echo '<div id="ssfa-trk-dx"><div class="ssfa-pchiuso" data-p="dx" title="Riapri"><span>Dettagli e riepilogo</span></div><div style="position:sticky;top:40px"><button type="button" class="ssfa-pchiudi" data-p="dx" title="Nascondi questo pannello">»</button><div id="ssfa-trk-det" style="display:none"></div><div id="ssfa-trk-kpi">';
		printf( '<div class="ssfa-box"><strong>Spedizioni in corso</strong><div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px"><div>In corso<b style="display:block;font-size:22px;color:#00a32a">%d</b></div><div>Con problemi<b style="display:block;font-size:22px;color:#d63638">%d</b></div><div>In ritardo<b style="display:block;font-size:22px;color:#dba617">%d</b></div><div>Consegnati<b style="display:block;font-size:22px">%d</b></div></div>', $in_corso, count( $g['problemi'] ), count( $g['ritardo'] ), count( $g['consegnati'] ) );
		$sped = array();
		$cons = array();
		for ( $i = self::GIORNI - 1; $i >= 0; $i-- ) {
			$k          = gmdate( 'Y-m-d', strtotime( $oggi ) - $i * DAY_IN_SECONDS );
			$sped[ $k ] = 0;
			$cons[ $k ] = 0;
		}
		foreach ( $tutti as $p ) {
			if ( isset( $sped[ $p['spedito'] ?? '' ] ) ) {
				++$sped[ $p['spedito'] ];
			}
			if ( isset( $cons[ $p['consegnato'] ?? '' ] ) ) {
				++$cons[ $p['consegnato'] ];
			}
		}
		$max = max( 1, max( $sped ), max( $cons ) );
		echo '<div style="display:flex;align-items:flex-end;gap:2px;height:110px;margin-top:12px;border-bottom:1px solid #dcdcde">';
		foreach ( $sped as $k => $n ) {
			printf( '<div title="%s: %d spediti, %d consegnati" style="flex:1;display:flex;gap:1px;align-items:flex-end;height:100%%"><i style="flex:1;background:#061ab1;height:%d%%"></i><i style="flex:1;background:#3cb371;height:%d%%"></i></div>', esc_attr( self::data( $k ) ), $n, $cons[ $k ], (int) round( $n / $max * 100 ), (int) round( $cons[ $k ] / $max * 100 ) );
		}
		printf( '</div><div class="ssfa-sotto" style="margin:4px 0 0"><span style="color:#061ab1">■</span> Spediti <span style="color:#3cb371">■</span> Consegnati · ultimi %d giorni</div></div>', (int) self::GIORNI );
		printf( '<div class="ssfa-box" style="margin-top:12px"><strong>Monitor</strong><div class="ssfa-sotto" style="margin:4px 0 0">Controllo automatico ogni 4 ore (3, 7, 11, 15, 19, 23)%s.<br>Riepilogo via email al giro delle 7.<br>Clicca una riga per vedere qui i dettagli della spedizione.</div></div></div></div></div>', esc_html( $d['fine'] ? '; ultimo ' . mysql2date( 'd/m H:i', $d['fine'] ) : '' ) );
		echo '</div>';
		self::script_aggiorna();
	}

	/** Pannello di dettaglio di una spedizione (scheda Tracking), come in Sell&Send. */
	public static function ajax_dettaglio() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$k = sanitize_text_field( wp_unslash( $_POST['k'] ?? '' ) );
		$p = 0 === strpos( $k, 'z:' ) ? ( self::archivio_pacchi( 400 )[ $k ] ?? null ) : ( 0 === strpos( $k, 'g:' ) ? ( self::pacchi_gls()[ $k ] ?? null ) : ( self::dati()['pacchi'][ $k ] ?? null ) );
		if ( ! $p ) {
			wp_send_json_error( 'Spedizione non trovata: aggiorna la pagina.' );
		}
		$sda  = self::is_sda( $p['corriere'] );
		$ev   = $p['tracking'] ? self::eventi( $p ) : array();
		$ev   = is_wp_error( $ev ) ? array() : $ev;
		$tel  = $p['tracking'] ? ( (array) get_option( 'ssfa_so_tel', array() ) )[ $p['tracking'] ] ?? array() : array();
		$pr   = (array) ( $ev['prova'] ?? array() );
		$col  = $sda ? '#0b5fa5' : '#061ab1';
		$riga = fn( $t, $v ) => '' === trim( (string) $v ) ? '' : '<div style="border-bottom:1px solid #e5e7eb;padding:5px 0"><strong>' . esc_html( $t ) . ':</strong> ' . $v . '</div>';
		$h    = '<div class="ssfa-box" style="padding:0;overflow:hidden">';
		$h   .= '<div style="background:' . $col . ';color:#fff;padding:10px 12px;display:flex;align-items:center;gap:10px"><span style="font-weight:800;font-size:16px">' . ( $sda ? 'SDA' : 'GLS<span style="color:#ffd100">.</span>' ) . '</span><span style="font-size:14px">' . esc_html( $p['tracking'] ?: 'non ancora spedito' ) . '</span>' . ( $p['tracking'] ? ' <button type="button" class="button button-small ssfa-trk-copia" data-t="' . esc_attr( $p['tracking'] ) . '" title="Copia">⧉</button>' : '' ) . '<button type="button" class="button button-small ssfa-trk-chiudi" style="margin-left:auto" title="Chiudi">✕</button></div>';
		$h   .= '<div style="background:#eef2fb;padding:8px 12px"><strong>Stato:</strong> ' . self::pill( $p ) . self::chip_costo( $p, $pr ) . self::bottone_pod( $p ) . ( ! empty( $p['evento'] ) ? '<div class="ssfa-sotto" style="margin:4px 0 0">' . esc_html( $p['quando'] . ' · ' . $p['evento'] ) . '</div>' : '' ) . '</div>';
		$h   .= '<div style="padding:6px 12px">';
		$cp   = fn( $t ) => ' <button type="button" class="button button-small ssfa-trk-copia" data-t="' . esc_attr( $t ) . '" title="Copia ' . esc_attr( $t ) . '">⧉</button>';
		$h   .= $riga( 'Ordine', 'amazon' === $p['canale'] ? '<a href="https://sellercentral.amazon.it/orders-v3/order/' . rawurlencode( $p['ordine'] ) . '" target="_blank">' . esc_html( $p['ordine'] ) . '</a>' . $cp( $p['ordine'] ) . ' <a class="button button-small" href="https://sellercentral.amazon.it/messaging/inbox-v3?fi=search&amp;ss=' . rawurlencode( $p['ordine'] ) . '" target="_blank" rel="noopener" title="Messaggi con l\'acquirente su Seller Central">✉️</a> (Amazon)' : '<a href="' . esc_url( admin_url( 'post.php?post=' . (int) ( $p['id'] ?? 0 ) . '&action=edit' ) ) . '">n. ' . esc_html( $p['ordine'] ) . '</a>' . $cp( $p['ordine'] ) . ' (sito)' );
		$h   .= $p['tracking'] ? $riga( 'LDV ' . ( $sda ? 'SDA' : 'GLS' ), '<a href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" target="_blank">' . esc_html( $p['tracking'] ) . '</a>' . $cp( $p['tracking'] ) ) : '';
		$h   .= $riga( 'Prodotti', esc_html( $p['prodotti'] ) );
		$h   .= $riga( 'Data ordine', esc_html( self::data( $p['data'] ) ) ) . $riga( 'Spedito il', esc_html( self::data( $p['spedito'] ) ) ) . $riga( 'Consegna promessa', esc_html( self::data( $p['entro'] ) ) ) . ( 'consegnato' === ( $p['stato'] ?? '' ) ? $riga( 'Consegnato', esc_html( $pr['Consegnato il'] ?? self::data( $p['consegnato'] ?? '' ) ) ) : '' );
		$h   .= $riga( 'Colli / peso', esc_html( trim( ( $pr['Colli'] ?? '' ) . ( isset( $pr['Peso (kg)'] ) ? ' / ' . $pr['Peso (kg)'] . ' kg' : '' ), ' /' ) ) );
		$h   .= '</div><div style="padding:8px 12px;border-top:1px solid #e5e7eb"><div style="font-size:15px;font-weight:600;margin-bottom:4px">👤 ' . esc_html( $tel['nome'] ?? ( $pr['Destinatario'] ?? ( $p['nome_cli'] ?? '' ) ) ) . '</div>';
		$h   .= $riga( 'Indirizzo', esc_html( $tel['ind'] ?? ( $pr['Indirizzo'] ?? '' ) ) );
		$h   .= $riga( 'CAP e località', esc_html( isset( $tel['loc'] ) ? trim( $tel['cap'] . ' ' . $tel['loc'] . ( $tel['prov'] ? ' (' . $tel['prov'] . ')' : '' ) ) : ( $pr['CAP e città'] ?? ( $p['citta'] ?? '' ) ) ) );
		$h   .= $riga( 'Email', esc_html( $tel['email'] ?? '' ) );
		$h   .= $riga( 'Telefono', esc_html( ( $tel['tel'] ?? '' ) ?: ( $p['tel_cli'] ?? '' ) ) );
		$h   .= $riga( 'Sede corriere', esc_html( $pr['Sede GLS'] ?? ( $p['tel'] ?? '' ) ) . ( ! $sda && $p['tracking'] ? self::mail_sede_box( $p ) : '' ) );
		$h   .= ( ! empty( $p['point'] ) ? $riga( 'GLS Point', '📍 ' . esc_html( $p['point'] ) ) : '' );
		$h   .= '<div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">' . ( $p['tracking'] ? '<a class="button" href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" target="_blank">Tracking pubblico</a>' : '' ) . '</div>'; // svincolo e FlexDelivery sono già nel riquadro del cliente qui sotto
		if ( $p['tracking'] && in_array( $p['stato'] ?? '', array( 'giacenza', 'problema', 'non trovato', 'da ritirare al point' ), true ) || ( $p['entro'] && $p['entro'] < current_time( 'Y-m-d' ) && 'consegnato' !== ( $p['stato'] ?? '' ) ) ) {
			$h .= '<div style="margin-top:8px">' . self::bottone_cliente( $p ) . '</div>';
		} elseif ( $p['tracking'] && 'consegnato' === ( $p['stato'] ?? '' ) ) {
			$h .= '<div style="margin-top:10px;padding:8px 10px;background:#edfaef;border-radius:4px"><div style="font-weight:600;margin-bottom:4px">💬 Messaggio di cortesia: consegna avvenuta</div>' . self::bottone_cliente( $p ) . '</div>';
		}
		$h .= '</div><div style="padding:8px 12px;border-top:1px solid #e5e7eb"><div style="font-size:15px;font-weight:600;margin-bottom:6px">Tracking</div>';
		if ( empty( $ev['ev'] ) ) {
			$h .= '<p class="ssfa-sotto">Nessun evento dal corriere.</p>';
		}
		foreach ( array_slice( (array) ( $ev['ev'] ?? array() ), 0, 20 ) as $i => $e ) {
			$e     = array_map( fn( $x ) => html_entity_decode( (string) $x, ENT_QUOTES, 'UTF-8' ), $e );
			$stato = self::stato_da( $e[2] . ' ' . ( $e[3] ?? '' ) );
			$cerch = in_array( $stato, array( 'giacenza', 'problema', 'non trovato', 'reso al mittente' ), true ) ? '#c62828' : ( 'consegnato' === $stato ? '#2e7d32' : $col );
			$h    .= '<div style="display:flex;gap:10px;padding:5px 0;' . ( $i ? 'opacity:.85' : '' ) . '"><span style="flex:0 0 12px;height:12px;border-radius:50%;background:' . $cerch . ';margin-top:4px"></span><div style="flex:1"><div style="display:flex;justify-content:space-between;gap:8px"><strong style="font-size:12px">' . esc_html( $e[2] ) . '</strong><small style="white-space:nowrap">' . esc_html( $e[0] ) . '</small></div><small>' . esc_html( trim( ( $e[3] ?? '' ) . ' ' . $e[1] ) ) . '</small></div></div>';
		}
		$h .= '</div></div>';
		wp_send_json_success( $h );
	}

	/** Info della riga in una sola riga corta; il testo completo compare al passaggio del mouse. */
	private static function info_breve( $p ) {
		$ev   = html_entity_decode( (string) ( $p['evento'] ?? '' ), ENT_QUOTES, 'UTF-8' );
		$tutt = trim( ( ! empty( $p['point'] ) ? '📍 ' . $p['point'] . "\n" : '' ) . ( '' !== $ev ? $p['quando'] . ' · ' . $ev : '' ) );
		if ( '' === $tutt ) {
			return '';
		}
		$breve = ! empty( $p['point'] ) ? '📍 GLS Point · ' . $ev : $ev;
		return '<span class="b">ℹ️ ' . esc_html( $breve ) . '</span><div class="pop">' . nl2br( esc_html( $tutt ) ) . '</div>';
	}

	/** "Aggiorna ora" nella scheda Tracking (la pagina Etichette non carica admin.js). */
	private static function script_aggiorna() {
		?>
<script>
jQuery(function ($) {
	var n = <?php echo wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) ); ?>;
	// Pannelli richiudibili (sinistra filtri, centro elenco, destra dettagli): scelta ricordata in questo browser.
	var vis = { sx: 1, cx: 1, dx: 1 };
	try { $.extend(vis, JSON.parse(localStorage.getItem('ssfaTrkPannelli') || '{}')); } catch (e) {}
	function applica() {
		if (!vis.cx && !vis.dx) { vis.dx = 1; }
		var c = [vis.sx ? '200px' : '34px', vis.cx ? 'minmax(0,1fr)' : '34px', vis.dx ? (vis.cx ? '380px' : 'minmax(0,1fr)') : '34px'];
		$('#ssfa-trk').css('grid-template-columns', c.join(' '));
		$.each(vis, function (k, v) { $('#ssfa-trk-' + k).toggleClass('chiuso', !v); });
		try { localStorage.setItem('ssfaTrkPannelli', JSON.stringify(vis)); } catch (e) {}
	}
	applica();
	$(document).on('click', '.ssfa-pchiudi', function () { vis[$(this).data('p')] = 0; applica(); });
	$(document).on('click', '.ssfa-pchiuso', function () { vis[$(this).data('p')] = 1; applica(); });
	$(document).on('click', '.ssfa-trk-riga', function (e) {
		// Clic su pulsanti, campi e svincolo: non aprono i dettagli e non riaprono il pannello.
		if ($(e.target).closest('a,button,input,select,textarea,label,.ssfa-avvisa,.ssfa-svf').length) { return; }
		if (!vis.dx) { vis.dx = 1; applica(); }
		var $r = $(this);
		$('.ssfa-trk-riga').css('background', ''); $r.css('background', '#fdf6b2');
		$('#ssfa-trk-kpi').hide(); $('#ssfa-trk-det').show().html('<div class="ssfa-box">Carico i dettagli dal corriere…</div>');
		$.post(ajaxurl, { action: 'ssfa_trk_det', _ajax_nonce: n, k: $r.data('k') }, function (x) {
			$('#ssfa-trk-det').html(x && x.success ? x.data : '<div class="ssfa-box">❌ ' + (x && x.data ? x.data : 'errore') + '</div>');
		}).fail(function () { $('#ssfa-trk-det').html('<div class="ssfa-box">❌ errore di rete</div>'); });
	});
	// Filtro per stato e ordinamento per giorni / data di spedizione, nell'elenco.
	(function () {
		var $t = $('#ssfa-trk-tab'), $s = $('#ssfa-trk-stato'), conta = {};
		$t.find('tbody tr.ssfa-trk-riga').each(function () { var st = $.trim($(this).children().eq(6).text()); $(this).attr('data-st', st); conta[st] = (conta[st] || 0) + 1; });
		$.each(conta, function (st, n) { $s.append($('<option>').val(st).text(st + ' (' + n + ')')); });
		$s.on('change', function () { var v = this.value; $t.find('tbody tr.ssfa-trk-riga').each(function () { $(this).toggle(!v || $(this).attr('data-st') === v); }); });
		var verso = {};
		$t.on('click', '.ssfa-ord-col', function () {
			var c = $(this).data('c'), d = verso[c] = -(verso[c] || 1);
			var val = function (tr) { var x = $.trim($(tr).children().eq(c).text()); if (c === 2) { var m = x.match(/(\d+)\/(\d+)/); return m ? (+m[2]) * 100 + (+m[1]) : 0; } return parseFloat(x) || 0; };
			var righe = $t.find('tbody tr.ssfa-trk-riga').get().sort(function (a, b) { return (val(a) - val(b)) * d; });
			$t.find('tbody').append(righe);
		});
	})();
	$(document).on('click', '.ssfa-trk-chiudi', function () { $('#ssfa-trk-det').hide().empty(); $('#ssfa-trk-kpi').show(); $('.ssfa-trk-riga').css('background', ''); });
	$(document).on('click', '.ssfa-trk-copia', function () {
		var $b = $(this), t = String($b.data('t'));
		if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t); } else { var a = $('<textarea>').val(t).appendTo('body').select(); document.execCommand('copy'); a.remove(); }
		$b.text('✅'); setTimeout(function () { $b.text('⧉'); }, 1500);
	});
	$('#ssfa-sped-aggiorna').on('click', function () {
		var $b = $(this).prop('disabled', true), $st = $('#ssfa-sped-stato').text('Leggo gli ordini…');
		(function giro(op) {
			$.post(ajaxurl, { action: 'ssfa_spedizioni', _ajax_nonce: n, op: op }, function (r) {
				if (!(r && r.success)) { $st.text('❌ ' + (r && r.data ? r.data : 'errore')); $b.prop('disabled', false); return; }
				$st.text(r.data.msg);
				if (r.data.resta > 0) { giro('passo'); } else { location.reload(); }
			}).fail(function () { $st.text('❌ errore di rete'); $b.prop('disabled', false); });
		})('avvia');
	});
});
</script>
		<?php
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
	/**
	 * Costo della spedizione accanto allo stato: quello vero dal bordero GLS caricato (nolo + ZTL + altri addebiti,
	 * senza carburante e IVA), altrimenti la stima del plugin dal peso.
	 */
	private static function chip_costo( $p, $pr = array() ) {
		if ( empty( $p['tracking'] ) ) {
			return '';
		}
		$trk = strtoupper( (string) $p['tracking'] );
		if ( ! self::is_sda( $p['corriere'] ) && class_exists( 'SSFA_Gls' ) && class_exists( 'SSFA_Etichette' ) ) {
			foreach ( (array) get_option( SSFA_Gls::BORDERO, array() ) as $mese => $b ) {
				$r = $b['righe'][ $trk ] ?? null;
				if ( $r ) {
					// Costo completo: nolo + supplementi sempre dovuti in % (carburante) + ZTL + altri addebiti della riga.
					$nolo = (float) ( $r['nolo'] ?? 0 );
					$perc = 0.0;
					foreach ( (array) ( SSFA_Etichette::corrieri()['gls']['supp'] ?? array() ) as $x ) {
						if ( 'sempre' === ( $x['quando'] ?? '' ) && 'perc' === ( $x['tipo'] ?? '' ) ) {
							$perc += (float) $x['valore'];
						}
					}
					$fuel = round( $nolo * $perc / 100, 2 );
					$tot  = $nolo + $fuel + (float) ( $r['ztl'] ?? 0 ) + (float) ( $r['altro'] ?? 0 );
					$f2   = fn( $v ) => number_format_i18n( (float) $v, 2 );
					$det  = 'Bordero GLS ' . $mese . ' (' . $r['peso'] . ' kg): nolo ' . $f2( $nolo ) . ( $fuel ? ' + carburante ' . $perc . '% ' . $f2( $fuel ) : '' ) . ( (float) $r['ztl'] ? ' + ZTL ' . $f2( $r['ztl'] ) : '' ) . ( (float) $r['altro'] ? ' + altri addebiti ' . $f2( $r['altro'] ) : '' ) . ' € (IVA esclusa)';
					return ' <span class="ssfa-pill" style="background:#f0f0f1;color:#1d2327" title="' . esc_attr( $det ) . '">💶 ' . esc_html( $f2( $tot ) ) . ' € <small style="color:#646970">+ IVA</small></span>';
				}
			}
		}
		// Stima: peso dalla prova di consegna o dall'etichetta.
		$kg    = (float) str_replace( ',', '.', (string) ( $pr['Peso (kg)'] ?? ( $pr['Peso dichiarato'] ?? '' ) ) ); // GLS / SDA
		$colli = max( 1, (int) ( $pr['Colli'] ?? 1 ) );
		if ( $kg <= 0 || ! class_exists( 'SSFA_Etichette' ) ) {
			return '';
		}
		$cr  = self::is_sda( $p['corriere'] ) ? 'sda' : 'gls';
		$cap = preg_match( '/\b(\d{5})\b/', (string) ( $pr['CAP'] ?? ( $pr['CAP e città'] ?? ( $p['citta'] ?? '' ) ) ), $m ) ? $m[1] : '';
		$casi = array( 'arrivi' => SSFA_Etichette::gls_arrivi( $cap ) );
		if ( 'gls' === $cr && class_exists( 'SSFA_Gls' ) && ! empty( $pr['Indirizzo'] ) && '' !== $cap ) {
			// ZTL e località disagiata dal controllo indirizzi GLS (risposta tenuta in cache un giorno).
			$v    = SSFA_Gls::verifica( array( 'indirizzo' => $pr['Indirizzo'], 'cap' => $cap, 'localita' => trim( preg_replace( '/^\D*\d{5}\s*/', '', (string) ( $pr['CAP e città'] ?? '' ) ) ), 'provincia' => '' ) );
			$casi += array( 'ztl' => ! empty( $v['ztl'] ), 'dis' => ! empty( $v['dis'] ) );
		}
		$st  = SSFA_Etichette::costo( $cr, $kg / $colli, $colli, 'sda' === $cr ? array( 'dis' => SSFA_Etichette::sda_dis( $cap ), 'scs' => SSFA_Etichette::is_scs( $cap ) ) : $casi );
		return null === $st ? '' : ' <span class="ssfa-pill" style="background:#f0f0f1;color:#646970" title="Stima del plugin dal peso (' . esc_attr( $kg ) . ' kg) con carburante e supplementi (ZTL, disagiata, addizionale arrivi): il costo vero arriva col bordero">💶 ≈ ' . esc_html( number_format_i18n( $st, 2 ) ) . ' € <small>+ IVA</small></span>';
	}

	/** Bollino dello stato di una spedizione dal tracking già salvato (pacchi in corso e archivio degli ultimi 3 mesi), '' se non noto. */
	public static function pill_tracking( $trk ) {
		static $mappa = null, $mesi = 3;
		$k = strtoupper( (string) $trk );
		if ( null === $mappa ) {
			$mappa = array();
			foreach ( self::dati()['pacchi'] as $p ) {
				if ( ! empty( $p['tracking'] ) && ! empty( $p['stato'] ) ) {
					$mappa[ strtoupper( (string) $p['tracking'] ) ] = $p;
				}
			}
		}
		// Non tra i pacchi in corso: archivio mensile, letto solo se serve (dal mese più recente).
		while ( ! isset( $mappa[ $k ] ) && $mesi > 0 ) {
			--$mesi;
			$mese = gmdate( 'Y-m-01', strtotime( gmdate( 'Y-m-01', current_time( 'timestamp' ) ) . ' -' . ( 2 - $mesi ) . ' month' ) );
			foreach ( (array) get_option( self::chiave_mese( $mese ), array() ) as $t => $a ) {
				$t = strtoupper( (string) $t );
				if ( ! empty( $a['stato'] ) && ! isset( $mappa[ $t ] ) ) {
					$mappa[ $t ] = array( 'stato' => $a['stato'], 'tracking' => $t, 'corriere' => $a['corriere'] ?? '' );
				}
			}
		}
		return isset( $mappa[ $k ] ) ? self::pill( $mappa[ $k ] ) : '';
	}

	public static function pill( $p ) {
		$st  = $p['stato'] ?? ( ! $p['tracking'] ? 'non spedito' : ( self::supportato( $p ) ? 'da controllare' : 'non controllato' ) );
		if ( 'giacenza' === $st && $p['tracking'] && class_exists( 'SSFA_Gls' ) && SSFA_Gls::svincolato( $p['tracking'] ) ) {
			return '<span class="ssfa-pill blu">Giacenza svincolata</span>';
		}
		if ( 'non trovato' === $st && ( $p['spedito'] ?? '' ) >= gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) ) - 3 * DAY_IN_SECONDS ) ) {
			return '<span class="ssfa-pill giallo" title="Il corriere lo mostra dopo il primo passaggio in sede">⏳ Non ancora in rete</span>';
		}
		$col = 'consegnato' === $st ? 'verde' : ( in_array( $st, array( 'giacenza', 'problema', 'da ritirare al point', 'non trovato', 'reso al mittente' ), true ) ? 'rosso' : ( in_array( $st, array( 'non spedito', 'annullata' ), true ) ? 'giallo' : 'blu' ) );
		return '<span class="ssfa-pill ' . $col . '">' . esc_html( ucfirst( $st ) ) . '</span>';
	}

	/* ---------- Avvisi: cliente e sede del corriere ---------- */

	/** Testo per il cliente, secondo lo stato del pacco. */
	public static function testo_cliente( $p, $risposta = false ) {
		$neg  = get_bloginfo( 'name' );
		if ( 'consegnato' === ( $p['stato'] ?? '' ) ) {
			// Messaggio di cortesia dopo la consegna: niente corriere né codici prodotto.
			$c     = (string) ( $p['consegnato'] ?? '' );
			$quando = '' === $c ? '' : ( current_time( 'Y-m-d' ) === $c ? ' oggi' : ( wp_date( 'Y-m-d', strtotime( '-1 day', current_time( 'timestamp' ) ) ) === $c ? ' ieri' : ' il ' . wp_date( 'd/m', strtotime( $c ) ) ) ); // phpcs:ignore
			if ( ! empty( $p['nome_cli'] ) ) {
				$nm = (string) $p['nome_cli'];
			} else {
				$mm = self::nomi( array( $p ) ); // etichetta, dati di consegna del corriere o ordine
				$nm = self::nome( $mm[ 't:' . strtoupper( (string) ( $p['tracking'] ?? '' ) ) ] ?? ( $mm[ 'o:' . $p['ordine'] ] ?? '' ) );
			}
			return implode(
				"\n",
				array(
					'Buongiorno' . ( '' !== $nm ? ' ' . $nm : '' ) . ',',
					( $risposta ? 'grazie per averci scritto! ' : '' ) . 'Ci risulta che il suo ordine ' . $p['ordine'] . ' è stato consegnato' . $quando . ' 📦',
					'Speriamo che sia arrivato tutto in perfette condizioni e che le teglie le piacciano!',
					'Per qualsiasi dubbio sull\'uso o sulla cura delle teglie ci scriva pure qui: siamo a disposizione.',
					'Buone pizze e grazie per averci scelto 🍕',
					$neg,
				)
			);
		}
		$gls  = false !== stripos( (string) ( $p['corriere'] ?? '' ), 'gls' );
		$ciao = 'Buongiorno' . ( ! empty( $p['nome_cli'] ) ? ' ' . $p['nome_cli'] : '' ) . ( $risposta ? ', grazie per averci contattato per il suo ordine ' : ', le scriviamo per il suo ordine ' ) . $p['ordine'] . ' (' . $p['prodotti'] . ').';
		$righe = array( $ciao );
		switch ( $p['stato'] ?? '' ) {
			case 'da ritirare al point':
				$righe[] = 'Il pacco ' . $p['tracking'] . ' è disponibile per il ritiro presso il GLS Point:';
				$righe[] = ! empty( $p['point'] ) ? $p['point'] : '(indirizzo nel messaggio GLS ricevuto via email/SMS)';
				$righe[] = 'Per ritirarlo serve il codice ricevuto da GLS via email o SMS e un documento. Se non viene ritirato entro pochi giorni torna indietro.';
				break;
			case 'reso al mittente':
				$righe[] = 'Il corriere non è riuscito a consegnare il pacco ' . $p['tracking'] . ' e ce lo sta riportando indietro.';
				$righe[] = 'Ci risponda per dirci se preferisce una nuova spedizione (ci confermi indirizzo e un numero di telefono) oppure il rimborso.';
				break;
			case 'problema':
			case 'giacenza':
			case 'non trovato':
				$righe[] = 'Il corriere ' . ( $p['corriere'] ?: '' ) . ' non è riuscito a consegnare il pacco ' . $p['tracking'] . ( ! empty( $p['evento'] ) ? ': ' . rtrim( (string) $p['evento'], '.' ) : '' ) . '.';
				$righe[] = 'Come preferisce riceverlo? Ci risponda con una di queste scelte e lo comunichiamo subito a ' . ( $gls ? 'GLS' : 'corriere' ) . ':';
				$righe[] = '1) nuova consegna allo stesso indirizzo (ci indichi giorno, orario e un numero di telefono)';
				$righe[] = $gls ? '2) ritiro in un GLS Point vicino a lei (ci dica la zona)' : '2) consegna a un altro indirizzo';
				$righe[] = $gls ? '3) ritiro presso la sede GLS' . ( ! empty( $p['tel'] ) ? ' (' . trim( $p['tel'] ) . ')' : '' ) : '3) ritiro presso la sede del corriere';
				if ( $gls ) {
					$righe[] = 'Può anche scegliere lei la consegna o il GLS Point dal link personale "FlexDelivery" che GLS le ha mandato via email/SMS.';
				}
				break;
			default:
				$righe[] = 'Il pacco ' . $p['tracking'] . ' è in viaggio con un po\' di ritardo, ce ne scusiamo: lo stiamo seguendo con il corriere.';
		}
		if ( ! empty( $p['tracking'] ) ) {
			$righe[] = 'Stato della spedizione: ' . self::link( $p['tracking'], $p['corriere'] ?? '' );
		}
		$righe[] = 'Grazie, ' . $neg;
		return implode( "\n", $righe );
	}


	/** Nome di battesimo per il saluto ("MARIO ROSSI" → "Mario"). */
	private static function nome( $n ) {
		$n = trim( (string) $n );
		return '' === $n ? '' : ucfirst( strtolower( strtok( $n, ' ' ) ) );
	}

	/** Numero per WhatsApp (39 + cellulare) e da leggere ("329 732 0046"). */
	private static function numero( $tel ) {
		$d = preg_replace( '/\D/', '', (string) $tel );
		if ( 0 === strpos( $d, '0039' ) ) {
			$d = substr( $d, 2 );
		}
		$naz = ( 12 === strlen( $d ) || 11 === strlen( $d ) ) && 0 === strpos( $d, '39' ) ? substr( $d, 2 ) : $d;
		$wa  = '' === $naz ? '' : ( $naz === $d ? '39' . $d : $d );
		$vis = preg_match( '/^3\d{9}$/', $naz ) ? substr( $naz, 0, 3 ) . ' ' . substr( $naz, 3, 3 ) . ' ' . substr( $naz, 6 ) : $naz;
		return array( 'wa' => '3' === ( $naz[0] ?? '' ) ? $wa : '', 'vis' => $vis, 'tel' => '' === $naz ? '' : '+' . ( $naz === $d ? '39' . $d : $d ) );
	}

	/**
	 * Pulsanti "Avvisa il cliente": chiama, WhatsApp, copia o condividi il messaggio.
	 * Per Amazon WhatsApp è solo per rispondere a chi ti ha scritto lui (helpdesk): chiede conferma.
	 */
	/** Pulsante per ristampare l'etichetta di una spedizione GLS o SDA ('' se il corriere non lo permette). */
	/** Pulsante "Ristampa etichetta" della spedizione di un ordine (per l'anteprima ordine), '' se non c'è. */
	public static function ristampa_ordine( $rif ) {
		foreach ( self::dati()['pacchi'] as $p ) {
			if ( (string) $p['ordine'] === (string) $rif && ! empty( $p['tracking'] ) ) {
				$c = self::is_sda( $p['corriere'] ) ? 'SDA' : ( false !== stripos( (string) $p['corriere'], 'gls' ) ? 'GLS' : '' );
				$l = self::link_ristampa( $p['tracking'], $c );
				return '' === $l ? '' : str_replace( array( '<br><a class="button button-small" style="margin-top:4px"', '>🖨️</a>' ), array( '<a class="button"', '>🖨️ Ristampa etichetta</a>' ), $l );
			}
		}
		return '';
	}

	public static function link_ristampa( $trk, $corr ) {
		if ( 'GLS' === $corr && class_exists( 'SSFA_Gls' ) && SSFA_Gls::attivo() ) {
			$u = 'admin-post.php?action=ssfa_gls_ristampa&trk=';
		} elseif ( 'SDA' === $corr && class_exists( 'SSFA_Etichette' ) && SSFA_Etichette::attivo() ) {
			$u = 'admin-post.php?action=ssfa_sda_ristampa&ldv=';
		} else {
			return '';
		}
		return '<br><a class="button button-small" style="margin-top:4px" href="' . esc_url( admin_url( $u . rawurlencode( (string) $trk ) . '&_wpnonce=' . wp_create_nonce( 'ssfa_etichette' ) ) ) . '" target="_blank" title="Ristampa l\'etichetta">🖨️</a>';
	}

	public static function bottone_cliente( $p ) {
		$amz   = 'amazon' === $p['canale'];
		$testo = self::testo_cliente( $p );
		$tc    = (string) ( $p['tel_cli'] ?? '' );
		if ( '' === $tc && ! empty( $p['tracking'] ) ) {
			// Ordini Amazon: il telefono non è nell'ordine del sito, ma è salvato quando si crea l'etichetta.
			$tc = (string) ( ( (array) get_option( 'ssfa_so_tel', array() ) )[ $p['tracking'] ]['tel'] ?? '' );
		}
		$n     = self::numero( $tc );
		$out   = self::script_condividi() . '<div class="ssfa-avvisa">';
		if ( $n['tel'] ) {
			$out .= sprintf(
				'<div class="ssfa-tel"><a href="tel:%1$s" title="Chiama il cliente">📞 %2$s</a><button type="button" class="ssfa-cp ssfa-ico" data-testo="%2$s" title="Copia il numero">⧉</button></div>',
				esc_attr( $n['tel'] ),
				esc_html( $n['vis'] )
			);
		} else {
			$out .= '<div class="ssfa-tel" style="color:#8c8f94">nessun telefono' . ( empty( $p['tracking'] ) ? '' : ' · <a href="#" class="ssfa-cont-tel" title="Aggiungi a mano il telefono del cliente">➕ aggiungi</a>' ) . '</div>';
		}
		$out .= '<div class="ssfa-azioni">';
		if ( $n['wa'] ) {
			$out .= sprintf(
				'<a class="button button-small ssfa-wa%1$s" href="https://wa.me/%2$s?text=%3$s" data-web="https://web.whatsapp.com/send?phone=%2$s&amp;text=%3$s" target="ssfa-whatsapp" rel="noopener" title="%4$s">💬 %5$s</a>',
				$amz ? ' ssfa-wa-amz' : '',
				esc_attr( $n['wa'] ),
				rawurlencode( $amz ? self::testo_cliente( $p, true ) : $testo ),
				$amz ? 'Rispondi su WhatsApp al cliente che ti ha contattato' : 'Scrivi al cliente su WhatsApp',
				$amz ? 'Rispondi' : 'WhatsApp'
			);
		}
		$out .= sprintf(
			'<button type="button" class="button button-small ssfa-cp" data-testo="%1$s" title="Copia il messaggio per il cliente">📋</button><button type="button" class="button button-small ssfa-condividi" data-testo="%1$s" data-titolo="%2$s" title="Condividi il messaggio (Seller Central, Mail, Note…)">📤</button>',
			esc_attr( $testo ),
			esc_attr( 'Ordine ' . $p['ordine'] )
		);
		$out .= '</div>' . self::stato_contatto( $p );
		return $out . ( class_exists( 'SSFA_Gls' ) ? SSFA_Gls::bottone_svincolo( $p ) : '' ) . '</div>';
	}

	/* ---------- Registro contatti col cliente (per non ricontattarlo inutilmente) ---------- */

	const CONTATTI = 'ssfa_contatti';
	const MANUALE  = 'ssfa_sped_consegnati_man'; // tracking => data e nota: consegnati segnati a mano

	public static function contatto( $ordine ) {
		return ( (array) get_option( self::CONTATTI, array() ) )[ (string) $ordine ] ?? null;
	}

	/** Riga sotto i pulsanti: contattato / ha risposto, con promemoria dopo 3 giorni. */
	private static function stato_contatto( $p ) {
		$c   = self::contatto( $p['ordine'] );
		$ord = esc_attr( $p['ordine'] );
		if ( ! $c ) {
			return '<div class="ssfa-contatto" data-o="' . $ord . '" style="margin-top:4px;font-size:11px;color:#8c8f94">non ancora contattato' . self::azioni_contatto( $p, true ) . '</div>';
		}
		$giorni = (int) floor( ( current_time( 'timestamp' ) - strtotime( $c['data'] ) ) / DAY_IN_SECONDS );
		$quando = wp_date( 'd/m H:i', strtotime( $c['data'] ) );
		if ( 'risposto' === $c['esito'] ) {
			$t = '<span class="ssfa-pill verde">✅ ha risposto ' . esc_html( $quando ) . '</span>' . ( ! empty( $c['nota'] ) ? ' <small>' . esc_html( $c['nota'] ) . '</small>' : '' );
		} else {
			$t = '<span class="ssfa-pill blu">💬 contattato ' . esc_html( $quando ) . '</span>';
		}
		if ( $giorni >= 3 && 'consegnato' !== ( $p['stato'] ?? '' ) ) {
			$t .= ' <span class="ssfa-pill rosso" title="Sono passati ' . $giorni . ' giorni e il pacco non è ancora consegnato">⏰ ricontatta</span>';
		}
		return '<div class="ssfa-contatto" data-o="' . $ord . '" style="margin-top:4px;font-size:11px">' . $t . ' <a href="#" class="ssfa-cont-annulla" title="Cancella" style="color:#8c8f94">✕</a>' . self::azioni_contatto( $p, 'risposto' !== $c['esito'] ) . '</div>';
	}

	/** Riga di pulsanti "Segna: …" sotto lo stato del contatto (sono azioni, non stati). */
	private static function azioni_contatto( $p, $risp ) {
		$b = ( $risp ? '<a href="#" class="button button-small ssfa-cont-risp" title="Segna che il cliente ti ha risposto (con una nota facoltativa)">✍️ Segna: ha risposto</a>' : '' ) . self::link_consegnato( $p );
		return '' === $b ? '' : '<div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:4px;align-items:center">' . $b . '</div>';
	}

	/** «Già consegnato» per i pacchi che il corriere non aggiorna (es. ritirato al GLS Point), o l'annullamento. */
	private static function link_consegnato( $p ) {
		if ( empty( $p['tracking'] ) ) {
			return '';
		}
		if ( isset( ( (array) get_option( self::MANUALE, array() ) )[ (string) $p['tracking'] ] ) ) {
			return '<span class="ssfa-pill verde">📦 consegnato (segnato a mano)</span> <a href="#" class="ssfa-cont-noncons" title="Torna allo stato del corriere" style="color:#8c8f94">annulla</a>';
		}
		return 'consegnato' === ( $p['stato'] ?? '' ) ? '' : '<a href="#" class="button button-small ssfa-cont-cons" title="Il cliente ha già il pacco ma il corriere non ha aggiornato lo stato: lo archivia tra i consegnati">📦 Segna: consegnato</a>';
	}

	public static function ajax_contatto() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$o   = sanitize_text_field( wp_unslash( $_POST['o'] ?? '' ) );
		$op  = sanitize_key( $_POST['op'] ?? '' );
		$all = (array) get_option( self::CONTATTI, array() );
		if ( '' === $o ) {
			wp_send_json_error( 'Ordine mancante.' );
		}
		if ( 'tel' === $op ) {
			// Telefono del cliente aggiunto a mano dove manca: resta sul pacco anche ai prossimi controlli.
			$num = preg_replace( '/[^\d+]/', '', sanitize_text_field( wp_unslash( $_POST['nota'] ?? '' ) ) );
			if ( strlen( preg_replace( '/\D/', '', $num ) ) < 6 ) {
				wp_send_json_error( 'Numero non valido.' );
			}
			$d = self::dati();
			$k = '';
			foreach ( $d['pacchi'] as $kk => $pp ) {
				if ( (string) $pp['ordine'] === $o && ! empty( $pp['tracking'] ) ) {
					$k = $kk;
				}
			}
			if ( '' === $k ) {
				wp_send_json_error( 'Spedizione non trovata.' );
			}
			$d['pacchi'][ $k ]['tel_cli'] = $num;
			self::salva( $d );
			wp_send_json_success();
		}
		if ( 'consegnato' === $op || 'nonconsegnato' === $op ) {
			// Pacco segnato a mano come consegnato (o tolto): vale anche per i prossimi controlli del corriere.
			$d   = self::dati();
			$man = (array) get_option( self::MANUALE, array() );
			$k   = '';
			foreach ( $d['pacchi'] as $kk => $pp ) {
				if ( (string) $pp['ordine'] === $o && ! empty( $pp['tracking'] ) ) {
					$k = $kk;
				}
			}
			if ( '' === $k ) {
				wp_send_json_error( 'Spedizione non trovata.' );
			}
			$t = (string) $d['pacchi'][ $k ]['tracking'];
			if ( 'consegnato' === $op ) {
				$nota      = mb_substr( sanitize_text_field( wp_unslash( $_POST['nota'] ?? '' ) ), 0, 120 );
				$man[ $t ] = array( 'data' => current_time( 'Y-m-d' ), 'nota' => $nota );
				$d['pacchi'][ $k ]['stato']      = 'consegnato';
				$d['pacchi'][ $k ]['consegnato'] = current_time( 'Y-m-d' );
				$d['pacchi'][ $k ]['evento']     = 'Segnato a mano come consegnato' . ( '' !== $nota ? ': ' . $nota : '' );
			} else {
				unset( $man[ $t ] );
				$d['pacchi'][ $k ]['stato'] = 'in viaggio'; // al prossimo controllo torna lo stato del corriere
				unset( $d['pacchi'][ $k ]['consegnato'] );
				$d['coda'][] = $k;
			}
			// Tenuti 60 giorni, come il registro dei contatti.
			$lim = gmdate( 'Y-m-d', current_time( 'timestamp' ) - 60 * DAY_IN_SECONDS );
			update_option( self::MANUALE, array_filter( $man, fn( $x ) => $x['data'] >= $lim ), false );
			self::salva( $d );
			wp_send_json_success();
		}
		if ( 'annulla' === $op ) {
			unset( $all[ $o ] );
		} elseif ( 'contattato' === $op ) {
			if ( 'risposto' !== ( $all[ $o ]['esito'] ?? '' ) ) {
				$all[ $o ] = array( 'esito' => 'contattato', 'data' => current_time( 'mysql' ) );
			}
		} elseif ( 'risposto' === $op ) {
			$all[ $o ] = array( 'esito' => 'risposto', 'data' => current_time( 'mysql' ), 'nota' => mb_substr( sanitize_text_field( wp_unslash( $_POST['nota'] ?? '' ) ), 0, 120 ) );
		}
		// Tenuti 60 giorni.
		$limite = gmdate( 'Y-m-d', current_time( 'timestamp' ) - 60 * DAY_IN_SECONDS );
		$all    = array_filter( $all, fn( $x ) => substr( $x['data'], 0, 10 ) >= $limite );
		update_option( self::CONTATTI, $all, false );
		wp_send_json_success();
	}

	/** Script (una volta per pagina) dei pulsanti Copia e Condividi. */
	private static function script_condividi() {
		static $fatto = false;
		if ( $fatto ) {
			return '';
		}
		$fatto = true;
		return '<style>.ssfa-avvisa{min-width:190px}.ssfa-tel{display:flex;align-items:center;gap:6px;white-space:nowrap;margin-bottom:5px;font-weight:600}.ssfa-tel a{text-decoration:none}.ssfa-ico{border:0;background:none;cursor:pointer;color:#2271b1;font-size:14px;padding:0 2px}.ssfa-azioni{display:flex;gap:4px;flex-wrap:nowrap}.ssfa-azioni .button{white-space:nowrap;margin:0}.ssfa-wa{background:#25d366!important;border-color:#1da851!important;color:#fff!important}.ssfa-wa:hover{background:#1da851!important}</style><script>jQuery(function($){if(window.ssfaAvvisa){return;}window.ssfaAvvisa=1;'
			. 'function ok($b,t){var v=$b.html();$b.text(t);setTimeout(function(){$b.html(v);},1600);}'
			. 'function copia(t,$b){if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(function(){ok($b,"✅ Copiato");});}else{var a=$("<textarea>").val(t).appendTo("body").select();document.execCommand("copy");a.remove();ok($b,"✅ Copiato");}}'
			. '$(document).on("click",".ssfa-cp",function(e){e.preventDefault();copia(String($(this).data("testo")),$(this));});'
			. 'var tel=/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);'
			. 'var nn=' . wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) ) . ';function reg($el,op,nota){var $c=$el.closest(".ssfa-avvisa").find(".ssfa-contatto");if(!$c.length)return;$.post(ajaxurl,{action:"ssfa_contatto",_ajax_nonce:nn,o:$c.data("o"),op:op,nota:nota||""},function(r){if(r&&r.success&&op!=="contattato"){location.reload();}});}'
			. '$(document).on("click",".ssfa-avvisa .ssfa-wa,.ssfa-avvisa .ssfa-azioni .ssfa-cp,.ssfa-avvisa .ssfa-condividi",function(){reg($(this),"contattato");});'
			. '$(document).on("click",".ssfa-cont-risp",function(e){e.preventDefault();var n=prompt("Il cliente ha risposto. Nota (facoltativa, es. ritira lunedì):","");if(n===null)return;reg($(this),"risposto",n);});'
			. '$(document).on("click",".ssfa-cont-cons",function(e){e.preventDefault();var n=prompt("Segnare il pacco come già consegnato e archiviarlo? Nota (facoltativa, es. ritirato al point):","");if(n===null)return;reg($(this),"consegnato",n);});'
			. '$(document).on("click",".ssfa-cont-tel",function(e){e.preventDefault();var n=prompt("Telefono del cliente (es. 329 1234567):","");if(!n)return;var $c=$(this).closest(".ssfa-avvisa").find(".ssfa-contatto");$.post(ajaxurl,{action:"ssfa_contatto",_ajax_nonce:nn,o:$c.data("o"),op:"tel",nota:n},function(r){if(r&&r.success){location.reload();}else{alert(r&&r.data?r.data:"Errore");}});});'
			. '$(document).on("click",".ssfa-cont-noncons",function(e){e.preventDefault();if(confirm("Togliere «consegnato» e tornare allo stato del corriere?"))reg($(this),"nonconsegnato");});'
			. '$(document).on("click",".ssfa-cont-annulla",function(e){e.preventDefault();if(confirm("Cancellare lo stato del contatto?"))reg($(this),"annulla");});'
			. 'var ultimo=0;$(document).on("click",".ssfa-wa",function(e){e.preventDefault();e.stopImmediatePropagation();if(Date.now()-ultimo<1500){return;}ultimo=Date.now();if($(this).hasClass("ssfa-wa-amz")&&!confirm("Rispondi su WhatsApp solo a un cliente che ti ha contattato lui (helpdesk): Amazon vieta di scrivere per primi ai clienti fuori dalla messaggistica di Seller Central. Aprire WhatsApp?")){e.preventDefault();return;}'
			. 'window.open(tel?$(this).attr("href"):$(this).data("web"),"ssfa-whatsapp");});'
			. '$(document).on("click",".ssfa-condividi",function(e){e.preventDefault();var $b=$(this),t=String($b.data("testo"));if(navigator.share){navigator.share({title:String($b.data("titolo")),text:t}).catch(function(){});}else{copia(t,$b);}});'
			. '});</script>';
	}

	/** Pulsanti per la segnalazione alla sede GLS: anteprima e invio (email HTML, risposte al tuo indirizzo). */
	private static function bottone_email( $pacchi ) {
		$n = count( self::da_segnalare( $pacchi ) );
		if ( ! $n ) {
			return '';
		}
		$s = ssfa_settings();
		if ( ! $s['gls_email'] ) {
			return ' <small style="font-weight:normal">(per segnalarli a GLS scrivi l\'email della sede in Impostazioni → GLS Italia)</small>';
		}
		$a     = 'A: ' . $s['gls_email'] . ( $s['gls_email_cc'] ? ' — Cc: ' . $s['gls_email_cc'] : '' );
		$prev  = wp_nonce_url( admin_url( 'admin-ajax.php?action=ssfa_gls&op=anteprima' ), 'ssfa_ajax' );
		$js    = sprintf(
			"if(!confirm(%s))return false;var b=this;b.disabled=true;b.textContent='Invio…';jQuery.post(ajaxurl,{action:'ssfa_gls',op:'invia',_ajax_nonce:%s},function(r){b.textContent=r&&r.success?'✅ Inviata':'❌ '+(r&&r.data?r.data:'Errore');});return false;",
			wp_json_encode( "Inviare la segnalazione a GLS?\n" . $a ),
			wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) )
		);
		$nsd   = count( array_filter( self::da_segnalare( $pacchi ), fn( $p ) => in_array( $p['tipo'], array( 'giacenza', 'problema' ), true ) ) );
		$psd   = wp_nonce_url( admin_url( 'admin-ajax.php?action=ssfa_gls&op=anteprima_sedi' ), 'ssfa_ajax' );
		$jsd   = sprintf(
			"if(!confirm(%s))return false;var b=this;b.disabled=true;b.textContent='Invio…';jQuery.post(ajaxurl,{action:'ssfa_gls',op:'invia_sedi',_ajax_nonce:%s},function(r){b.textContent=r&&r.success?'✅ '+r.data:'❌ '+(r&&r.data?r.data:'Errore');}).fail(function(){b.textContent='❌ Errore di rete';});return false;",
			wp_json_encode( "Inviare a ogni sede GLS di destinazione le sue giacenze e i suoi problemi?\nCc: " . implode( ', ', self::cc_sedi() ) . "\n(guarda prima l'anteprima)" ),
			wp_json_encode( wp_create_nonce( 'ssfa_ajax' ) )
		);
		return sprintf(
			'<a class="button" style="vertical-align:middle;margin-left:8px" href="%s" target="_blank">👁 Anteprima email GLS</a> <button type="button" class="button button-primary" style="vertical-align:middle" title="%s" onclick="%s">✉️ Invia a GLS (%d pacchi)</button>',
			esc_url( $prev ),
			esc_attr( $a ),
			esc_attr( $js ),
			$n
		) . ( $nsd ? sprintf(
			' <a class="button" style="vertical-align:middle" href="%s" target="_blank" title="Una mail per ogni sede GLS di destinazione">👁 Mail sedi</a> <button type="button" class="button" style="vertical-align:middle" onclick="%s" title="Giacenze e problemi alla sede di destinazione, con la tua sede in copia">🏢 Invia alle sedi (%d)</button>',
			esc_url( $psd ),
			esc_attr( $jsd ),
			$nsd
		) : '' );
	}

	/** Indirizzo di spedizione dell'ordine originale (WooCommerce, anche per gli ordini Amazon importati): array o null. */
	private static function indirizzo_ordine( $p ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		$o = null;
		if ( 'amazon' === ( $p['canale'] ?? '' ) ) {
			$os = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'meta_key' => '_ssfa_amazon_id', 'meta_value' => (string) $p['ordine'] ) ); // phpcs:ignore
			$o  = $os[0] ?? null;
		} elseif ( ! empty( $p['id'] ) ) {
			$o = wc_get_order( (int) $p['id'] );
		}
		if ( ! $o instanceof WC_Order ) {
			return null;
		}
		// Come l'anteprima ordine: spedizione, o fatturazione se la spedizione è vuota (ordini Amazon importati).
		$sp = $o->get_address( 'shipping' );
		$x  = ! empty( $sp['address_1'] ) ? $sp : $o->get_address( 'billing' );
		$ind = trim( ( $x['address_1'] ?? '' ) . ' ' . ( $x['address_2'] ?? '' ) );
		if ( '' === $ind ) {
			return null;
		}
		return array(
			'nome' => trim( ( $x['first_name'] ?? '' ) . ' ' . ( $x['last_name'] ?? '' ) ) ?: (string) ( $x['company'] ?? '' ),
			'ind'  => $ind,
			'loc'  => trim( ( $x['postcode'] ?? '' ) . ' ' . ( $x['city'] ?? '' ) . ( ! empty( $x['state'] ) ? ' (' . $x['state'] . ')' : '' ) ),
			'tel'  => $o->get_shipping_phone() ?: $o->get_billing_phone(),
		);
	}

	/**
	 * Indirizzo completo del destinatario con telefono, in HTML, per la riconsegna: quello dell'ordine
	 * (salvato quando si crea l'etichetta, o dall'ordine del sito); senza, i dati GLS della spedizione.
	 * Se nell'indirizzo manca il numero civico lo segnala in rosso.
	 */
	private static function destinazione( $p ) {
		$e   = fn( $t ) => esc_html( (string) $t );
		$a   = ( (array) get_option( 'ssfa_so_tel', array() ) )[ $p['tracking'] ] ?? array();
		$ord = ! empty( $a['ind'] ) ? array(
			'nome' => $a['nome'] ?? '',
			'ind'  => $a['ind'],
			'loc'  => trim( ( $a['cap'] ?? '' ) . ' ' . ( $a['loc'] ?? '' ) . ( ! empty( $a['prov'] ) ? ' (' . $a['prov'] . ')' : '' ) ),
			'tel'  => $a['tel'] ?? '',
		) : self::indirizzo_ordine( $p );
		if ( $ord && ! empty( $a['ind_ordine'] ) ) {
			// Indirizzo corretto per l'etichetta GLS: per la riconsegna conta quello originale dell'ordine.
			$dest = '<span style="color:#475467;font-size:12px;">Indirizzo dell\'ordine:</span><br><b>' . $e( $ord['nome'] ) . '</b><br>' . $e( $a['ind_ordine'] ) . '<br><span style="color:#b42318;font-size:12px;">Sull\'etichetta: ' . $e( $ord['ind'] . ', ' . $ord['loc'] ) . '</span>';
			$via  = $a['ind_ordine'];
		} elseif ( $ord ) {
			$dest = '<span style="color:#475467;font-size:12px;">Indirizzo dell\'ordine:</span><br><b>' . $e( $ord['nome'] ) . '</b><br>' . $e( $ord['ind'] ) . '<br>' . $e( $ord['loc'] );
			$via  = $ord['ind'];
		} else {
			// Etichetta fatta fuori dal plugin (es. Sell&Send): indirizzo dai dati GLS della spedizione.
			$g    = self::eventi_gls( $p['tracking'] );
			$g    = is_wp_error( $g ) ? array() : (array) ( $g['prova'] ?? array() );
			$via  = (string) ( $g['Indirizzo'] ?? '' );
			$dest = '' !== $via ? '<b>' . $e( $g['Destinatario'] ?? '' ) . '</b><br>' . $e( $via ) . '<br>' . $e( $g['CAP e città'] ?? ( $p['citta'] ?? '' ) ) : $e( $p['citta'] ?? '' );
		}
		if ( '' !== $via && ! preg_match( '/\d/', $via ) ) {
			$dest .= '<br><b style="color:#b42318;font-size:12px;">⚠️ Nell\'ordine manca il numero civico: chiedetelo al destinatario al telefono.</b>';
		}
		$tel = ( $ord['tel'] ?? '' ) ?: ( $p['tel_cli'] ?? '' );
		if ( '' !== (string) $tel ) {
			$dest .= '<br>Tel. ' . $e( self::numero( $tel )['vis'] );
		}
		return $dest;
	}

	/* ---------- Mail alle sedi GLS di destinazione ---------- */

	const SEDI        = 'ssfa_gls_sedi';         // nome sede => email, ok, quando, man
	const SEDI_INVIATE = 'ssfa_gls_sedi_inviate'; // tracking => data dell'ultima segnalazione alla sede

	/** Sede GLS di destinazione di una spedizione: array( nome, info ) o null. */
	public static function sede_di( $trk ) {
		$g = self::eventi_gls( $trk );
		$s = is_wp_error( $g ) ? '' : (string) ( $g['prova']['Sede GLS'] ?? '' );
		$n = trim( (string) strtok( $s, ',' ) );
		return '' === $n ? null : array( 'nome' => strtoupper( $n ), 'info' => $s );
	}

	/**
	 * Chiede al server di posta GLS quali indirizzi esistono (RCPT, senza inviare nulla).
	 * Pochi tentativi per connessione: dopo troppi rifiuti il server chiude. Gli indirizzi a cui il server
	 * non ha dato una risposta certa (250 o 5xx) finiscono in $incerti. null = server non raggiungibile.
	 */
	private static function smtp_esiste( $indirizzi, &$incerti = array() ) {
		$trovato = array();
		$incerti = array();
		$aperta  = false;
		foreach ( array_chunk( array_values( array_unique( $indirizzi ) ), 8 ) as $gruppo ) {
			$s = @fsockopen( 'mx01.gls-italy.com', 25, $en, $es, 10 ); // phpcs:ignore
			if ( ! $s ) {
				$incerti = array_merge( $incerti, $gruppo );
				continue;
			}
			$aperta = true;
			stream_set_timeout( $s, 15 );
			$leggi = function () use ( $s ) {
				$o = '';
				while ( false !== ( $l = fgets( $s, 1024 ) ) ) { // phpcs:ignore
					$o .= $l;
					if ( isset( $l[3] ) && ' ' === $l[3] ) {
						break;
					}
				}
				return $o;
			};
			$cmd = function ( $c ) use ( $s, $leggi ) {
				fwrite( $s, $c . "\r\n" ); // phpcs:ignore
				return $leggi();
			};
			$leggi();
			$cmd( 'EHLO ' . wp_parse_url( home_url(), PHP_URL_HOST ) );
			$cmd( 'MAIL FROM:<>' );
			foreach ( $gruppo as $x ) {
				$rx = $cmd( 'RCPT TO:<' . $x . '>' );
				if ( 0 === strpos( $rx, '250' ) ) {
					$trovato[] = $x;
				} elseif ( 0 !== strpos( $rx, '5' ) ) {
					$incerti[] = $x; // nessuna risposta o 4xx (rallenta): da riprovare
				}
			}
			$cmd( 'QUIT' );
			fclose( $s ); // phpcs:ignore
		}
		return $aperta ? $trovato : null;
	}

	/** Indirizzi da provare per una sede: nomesede.customercare@ e nomesede@gls-italy.com (senza spazi, con punto o trattino). */
	private static function candidati( $nome ) {
		$b     = strtolower( remove_accents( $nome ) );
		$cand  = array_unique( array_filter( array( preg_replace( '/[^a-z]/', '', $b ), trim( preg_replace( '/[^a-z]+/', '.', $b ), '.' ), trim( preg_replace( '/[^a-z]+/', '-', $b ), '-' ) ) ) );
		$prova = array();
		foreach ( $cand as $c ) {
			$prova[] = $c . '.customercare@gls-italy.com';
			$prova[] = $c . '@gls-italy.com';
		}
		return $prova;
	}

	/** Aggiorna una voce della rubrica tenendo i dati già presenti (indirizzo, telefono, pacchi). */
	private static function metti_sede( $nome, $dati ) {
		$r          = (array) get_option( self::SEDI, array() );
		$r[ $nome ] = array_merge( (array) ( $r[ $nome ] ?? array() ), $dati );
		update_option( self::SEDI, $r, false );
	}

	/**
	 * Email della sede: dalla rubrica, oppure verificate sul server GLS (una volta ogni 60 giorni):
	 * nomesede.customercare@gls-italy.com (assistenza consegne) e nomesede@gls-italy.com. Più indirizzi separati da virgola.
	 */
	public static function email_sede( $nome, $forza = false ) {
		$x = ( (array) get_option( self::SEDI, array() ) )[ $nome ] ?? null;
		if ( ! $forza && $x && ( ! empty( $x['man'] ) || ( 2 === ( $x['v'] ?? 0 ) && ( $x['quando'] ?? '' ) > gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ) ) ) ) {
			return (string) $x['email'];
		}
		$ok = self::smtp_esiste( self::candidati( $nome ), $inc );
		if ( null === $ok || ( ! $ok && $inc ) ) {
			return (string) ( $x['email'] ?? '' ); // server non raggiungibile: riprova la prossima volta
		}
		$ok = implode( ', ', $ok );
		self::metti_sede( $nome, array( 'email' => $ok, 'quando' => gmdate( 'Y-m-d' ), 'man' => 0, 'v' => 2 ) );
		return $ok;
	}

	/** Email della sede scritta a mano (vuota = torna alla ricerca automatica). */
	public static function salva_sede( $nome, $email ) {
		$nome = strtoupper( trim( $nome ) );
		if ( '' === $nome ) {
			return;
		}
		$lista = array_values( array_filter( array_map( 'sanitize_email', explode( ',', (string) $email ) ), 'is_email' ) );
		if ( $lista ) {
			self::metti_sede( $nome, array( 'email' => implode( ', ', $lista ), 'quando' => gmdate( 'Y-m-d' ), 'man' => 1 ) );
		} else {
			self::metti_sede( $nome, array( 'email' => '', 'quando' => '', 'man' => 0, 'v' => 0 ) );
			self::email_sede( $nome, true );
		}
	}

	/**
	 * Riempie la rubrica con le sedi delle spedizioni GLS recenti (indirizzo, telefono, n. pacchi)
	 * e cerca in una sola connessione al server GLS le email che mancano.
	 *
	 * @return array( sedi, nuove email trovate, senza email )
	 */
	public static function riempi_sedi() {
		$t0   = time();
		$sedi = array();
		foreach ( self::dati()['pacchi'] as $p ) {
			if ( empty( $p['tracking'] ) || self::is_sda( $p['corriere'] ) || false !== stripos( (string) $p['corriere'], 'tnt' ) ) {
				continue;
			}
			if ( time() - $t0 > 150 ) {
				break; // il resto alla prossima volta
			}
			$sd = self::sede_di( $p['tracking'] );
			if ( $sd ) {
				$sedi[ $sd['nome'] ]['info'] = $sd['info'];
				$sedi[ $sd['nome'] ]['n']    = ( $sedi[ $sd['nome'] ]['n'] ?? 0 ) + 1;
			}
		}
		$r = (array) get_option( self::SEDI, array() );
		foreach ( $sedi as $nome => $s ) {
			$r[ $nome ] = array_merge( array( 'email' => '', 'quando' => '', 'man' => 0 ), (array) ( $r[ $nome ] ?? array() ), array( 'info' => $s['info'], 'pacchi' => $s['n'] ) );
		}
		// Email mancanti o da riverificare: tutti i candidati in una sola connessione.
		$da   = array_filter( $r, fn( $x ) => empty( $x['man'] ) && ( 2 !== ( $x['v'] ?? 0 ) || ( $x['quando'] ?? '' ) <= gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ) ) );
		$tutti = array();
		foreach ( array_keys( $da ) as $nome ) {
			$tutti = array_merge( $tutti, self::candidati( $nome ) );
		}
		$inc   = array();
		$trov  = $tutti ? self::smtp_esiste( $tutti, $inc ) : array();
		$nuove = 0;
		if ( null !== $trov ) {
			foreach ( array_keys( $da ) as $nome ) {
				$ok = array_values( array_intersect( self::candidati( $nome ), $trov ) );
				if ( ! $ok && array_intersect( self::candidati( $nome ), $inc ) ) {
					continue; // il server non ha risposto per questa sede: si riprova la prossima volta
				}
				$nuove       += $ok && '' === ( $r[ $nome ]['email'] ?? '' ) ? 1 : 0;
				$r[ $nome ]   = array_merge( $r[ $nome ], array( 'email' => implode( ', ', $ok ), 'quando' => gmdate( 'Y-m-d' ), 'man' => 0, 'v' => 2 ) );
			}
		}
		ksort( $r );
		update_option( self::SEDI, $r, false );
		return array( count( $r ), $nuove, count( array_filter( $r, fn( $x ) => '' === ( $x['email'] ?? '' ) ) ) );
	}

	/** Salvataggio dalla sezione "Sedi GLS" (scheda Corrieri): email modificate, riempi, verifica. */
	public static function post_sedi() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_sedi_gls' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		@set_time_limit( 280 ); // phpcs:ignore
		$op  = sanitize_text_field( wp_unslash( $_POST['op'] ?? 'salva' ) );
		$r   = (array) get_option( self::SEDI, array() );
		$msg = '';
		if ( 'riempi' === $op ) {
			list( $n, $nuove, $senza ) = self::riempi_sedi();
			$msg = $n . ' sedi in rubrica, ' . $nuove . ' email nuove trovate' . ( $senza ? ', ' . $senza . ' senza email (cercala sul Trova sede GLS e scrivila)' : '' ) . '.';
		} elseif ( 0 === strpos( $op, 'verifica:' ) ) {
			$nome = strtoupper( substr( $op, 9 ) );
			if ( ! empty( $r[ $nome ]['man'] ) ) {
				$lista = array_map( 'trim', explode( ',', (string) $r[ $nome ]['email'] ) );
				$ok    = self::smtp_esiste( $lista );
				$msg   = null === $ok ? 'Server GLS non raggiungibile, riprova.' : $nome . ': ' . implode( ' · ', array_map( fn( $x ) => $x . ( in_array( $x, $ok, true ) ? ' ✅ esiste' : ' ❌ non esiste' ), $lista ) );
			} else {
				$em  = self::email_sede( $nome, true );
				$msg = $nome . ': ' . ( '' !== $em ? $em . ' ✅' : 'nessuna email trovata con la regola nomesede@gls-italy.com' );
			}
		} else {
			$n = 0;
			foreach ( (array) wp_unslash( $_POST['email'] ?? array() ) as $nome => $email ) { // phpcs:ignore
				$nome  = strtoupper( sanitize_text_field( $nome ) );
				$email = sanitize_text_field( $email );
				if ( isset( $r[ $nome ] ) && $email !== (string) ( $r[ $nome ]['email'] ?? '' ) ) {
					self::salva_sede( $nome, $email );
					++$n;
				}
			}
			$msg = $n ? $n . ' email modificate (quelle scritte a mano restano fisse).' : 'Nessuna modifica.';
		}
		set_transient( 'ssfa_sedi_msg', $msg, 120 );
		wp_safe_redirect( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri#ssfa-sedi-gls' ) );
		exit;
	}

	/** Sezione "🏢 Sedi GLS" nella scheda Corrieri: rubrica delle sedi di destinazione con le email. */
	public static function sezione_sedi() {
		$r   = (array) get_option( self::SEDI, array() );
		uasort( $r, fn( $a, $b ) => ( $b['pacchi'] ?? 0 ) <=> ( $a['pacchi'] ?? 0 ) );
		$msg = get_transient( 'ssfa_sedi_msg' );
		delete_transient( 'ssfa_sedi_msg' );
		$sen = count( array_filter( $r, fn( $x ) => '' === ( $x['email'] ?? '' ) ) );
		// Chiusa di default; si apre da sola dopo un salvataggio (messaggio) e ricorda se l'hai lasciata aperta.
		echo '<details class="ssfa-box" id="ssfa-sedi-gls" style="margin:16px;border-top:4px solid #061ab1"' . ( $msg ? ' open' : '' ) . '><summary style="cursor:pointer;list-style:none"><h3 style="margin:0;display:inline">▸ 🏢 Sedi GLS di destinazione (' . count( $r ) . ( $sen ? ', <span style="color:#b42318">' . $sen . ' senza email</span>' : '' ) . ')</h3> <span class="ssfa-sotto" style="margin:0 0 0 6px">clicca per aprire o chiudere</span></summary><div style="margin-top:8px">';
		echo '<p class="ssfa-sotto" style="margin:0 0 8px">Servono per «🏢 Invia alle sedi» nel Tracking (giacenze e problemi alla sede che consegna, con la tua sede in copia). L\'email si trova da sola: <code>nomesede.customercare@gls-italy.com</code> e <code>nomesede@gls-italy.com</code>, verificate sul server di posta GLS senza inviare nulla. Se manca, cercala sul <a href="https://gls-group.com/IT/it/trova-sede-glspoint/" target="_blank" rel="noopener">Trova sede GLS</a> (per CAP) e scrivila: quelle scritte a mano (✍️) restano fisse.</p>';
		if ( $msg ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $msg ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ssfa_sedi_gls">';
		wp_nonce_field( 'ssfa_sedi_gls' );
		echo '<p style="margin:0 0 8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="search" id="ssfa-sedi-cerca" placeholder="🔍 Cerca sede, città, telefono o email…" style="width:340px"><span id="ssfa-sedi-conta" class="ssfa-sotto" style="margin:0"></span><button class="button" name="op" value="riempi" style="margin-left:auto" onclick="this.textContent=\'⏳ Leggo le spedizioni (fino a 3 minuti)…\'">🔄 Riempi con le sedi delle spedizioni recenti</button></p>';
		if ( $r ) {
			echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th>Sede</th><th>Indirizzo e telefono</th><th style="width:70px">Pacchi</th><th>Email (più indirizzi separati da virgola)</th><th style="width:150px">Verificata</th><th></th></tr></thead><tbody>';
			foreach ( $r as $nome => $x ) {
				$info = (string) ( $x['info'] ?? '' );
				$ind  = trim( (string) preg_replace( '/^[^,]*,\s*/', '', $info ) );
				printf(
					'<tr><td><strong>%1$s</strong></td><td><small>%2$s</small></td><td>%3$s</td><td><input type="text" name="email[%4$s]" value="%5$s" style="width:100%%%6$s" placeholder="email non trovata"></td><td><small>%7$s</small></td><td><button class="button button-small" name="op" value="verifica:%4$s" title="Controlla sul server GLS che l\'indirizzo esista">🔎 Verifica</button></td></tr>',
					esc_html( $nome ),
					esc_html( $ind ),
					esc_html( (string) ( $x['pacchi'] ?? '' ) ),
					esc_attr( $nome ),
					esc_attr( (string) ( $x['email'] ?? '' ) ),
					'' === ( $x['email'] ?? '' ) ? ';border-color:#b42318' : '',
					! empty( $x['man'] ) ? '✍️ a mano ' . esc_html( mysql2date( 'd/m/Y', $x['quando'] ?? '' ) ) : ( ! empty( $x['quando'] ) ? '✅ ' . esc_html( mysql2date( 'd/m/Y', $x['quando'] ) ) : '—' )
				);
			}
			echo '</tbody></table><p><button class="button button-primary" name="op" value="salva">💾 Salva email</button></p>';
		}
		echo '</form></div></details>';
		// Ricerca nelle righe (anche nel campo email) e ricordo aperta/chiusa.
		echo '<script>(function(){var d=document.getElementById("ssfa-sedi-gls");if(!d)return;var k="ssfaSediAperta",t=d.querySelector("summary h3");function freccia(){t.innerHTML=t.innerHTML.replace(/^[▸▾]/,d.open?"▾":"▸");}if(!d.open&&localStorage.getItem(k)==="1")d.open=true;if(location.hash==="#ssfa-sedi-gls")d.open=true;freccia();d.addEventListener("toggle",function(){localStorage.setItem(k,d.open?"1":"0");freccia();});var q=document.getElementById("ssfa-sedi-cerca"),c=document.getElementById("ssfa-sedi-conta"),rr=d.querySelectorAll("tbody tr");function filtra(){var v=q.value.trim().toLowerCase(),n=0;rr.forEach(function(r){var s=(r.textContent+" "+(r.querySelector("input[type=text]")||{}).value).toLowerCase();var ok=!v||s.indexOf(v)>=0;r.style.display=ok?"":"none";n+=ok?1:0;});c.textContent=v?n+" su "+rr.length:"";}q.addEventListener("input",filtra);q.addEventListener("keydown",function(e){if(e.key==="Enter")e.preventDefault();});})();</script>';
	}

	/**
	 * Una mail per ogni sede di destinazione con le sue giacenze e i suoi problemi.
	 * Salta i pacchi già segnalati alla sede negli ultimi 2 giorni.
	 *
	 * @return array nome sede => array( email, info, pacchi, oggetto, html )
	 */
	public static function email_sedi( $pacchi ) {
		$s      = ssfa_settings();
		$fatti  = (array) get_option( self::SEDI_INVIATE, array() );
		$limite = gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
		$sedi   = array();
		foreach ( self::da_segnalare( $pacchi ) as $p ) {
			if ( ! in_array( $p['tipo'], array( 'giacenza', 'problema' ), true ) || ( $fatti[ $p['tracking'] ] ?? '' ) > $limite ) {
				continue;
			}
			$sd = self::sede_di( $p['tracking'] );
			if ( $sd ) {
				$sedi[ $sd['nome'] ]['info']     = $sd['info'];
				$sedi[ $sd['nome'] ]['pacchi'][] = $p;
			}
		}
		ksort( $sedi );
		$e    = fn( $t ) => esc_html( (string) $t );
		$nome = $s['gls_nome'] ? $s['gls_nome'] : get_bloginfo( 'name' );
		$cod  = $s['gls_cliente'] ? 'codice cliente ' . $s['gls_cliente'] . ( $s['gls_sede'] ? ', sede ' . $s['gls_sede'] : '' ) : '';
		$td   = 'padding:7px 9px;border-bottom:1px solid #eaecf0;vertical-align:top;font-size:13px;';
		$th   = 'padding:7px 9px;border-bottom:2px solid #d0d5dd;text-align:left;font-size:12px;color:#475467;';
		foreach ( $sedi as $sede => &$x ) {
			$n            = count( $x['pacchi'] );
			$x['email']   = self::email_sede( $sede );
			$x['oggetto'] = 'Giacenze e problemi di consegna - sede ' . ucwords( strtolower( $sede ) ) . ' - ' . $n . ( 1 === $n ? ' spedizione' : ' spedizioni' ) . ( $s['gls_cliente'] ? ' - cliente ' . $s['gls_cliente'] : '' ) . ' - ' . $nome;
			$x['html']    = self::html_sede( $sede, $x['pacchi'], self::cc_mia_sede() );
		}
		unset( $x );
		return $sedi;
	}

	/** Testo HTML della mail a una sede GLS per i suoi pacchi (giacenze e problemi), con le istruzioni per ognuno. */
	private static function html_sede( $sede, $pacchi, $cc_sede = true ) {
		$s    = ssfa_settings();
		$e    = fn( $t ) => esc_html( (string) $t );
		$nome = $s['gls_nome'] ? $s['gls_nome'] : get_bloginfo( 'name' );
		$cod  = $s['gls_cliente'] ? 'codice cliente ' . $s['gls_cliente'] . ( $s['gls_sede'] ? ', sede ' . $s['gls_sede'] : '' ) : '';
		$n    = count( $pacchi );
		// Una scheda per spedizione (si legge bene anche dal telefono), non una tabella larga.
		$tit  = 'margin:12px 0 3px;font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:#667085;font-weight:600;';
		$h    = '<div style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#101828;max-width:640px;font-size:14px;line-height:1.45;">';
		$h   .= '<p style="margin:0 0 6px;">Buongiorno sede di ' . $e( ucwords( strtolower( $sede ) ) ) . ',</p>';
		$h   .= '<p style="margin:0 0 16px;">sono ' . $e( $nome ) . ( $cod ? ' (' . $e( $cod ) . ')' : '' ) . '. Vi segnalo ' . ( 1 === $n ? 'una spedizione in consegna nella vostra zona che risulta' : $n . ' spedizioni in consegna nella vostra zona che risultano' ) . ' in giacenza o con problemi di consegna: qui sotto trovate l\'indirizzo completo dell\'ordine, il telefono del destinatario e cosa vi chiedo di fare.' . ( $cc_sede ? ' La mia sede è in copia.' : '' ) . '</p>';
		foreach ( $pacchi as $p ) {
			list( $mot, $istr ) = self::istruzioni_sede( $p );
			$sit  = trim( ( $p['quando'] ?? '' ) . ' · ' . ( $p['luogo'] ?? '' ), ' ·' );
			$corr = array_values( array_filter( $istr, fn( $r ) => 0 === strpos( $r, 'CORREZIONE' ) ) );
			$alt  = array_values( array_filter( $istr, fn( $r ) => 0 !== strpos( $r, 'CORREZIONE' ) ) );
			$h   .= '<div style="border:1px solid #d0d5dd;border-radius:10px;padding:14px 16px;margin:0 0 16px;">';
			$h   .= '<div style="font-size:16px;font-weight:700;"><a href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" style="color:#175cd3;text-decoration:none;">' . $e( $p['tracking'] ) . '</a></div>';
			$h   .= '<div style="color:#475467;font-size:13px;margin-top:2px;">Ordine ' . $e( $p['ordine'] ) . ' · spedita il ' . $e( self::data( $p['spedito'] ) ) . ( ! empty( $p['entro'] ) ? ' · consegna promessa entro il ' . $e( self::data( $p['entro'] ) ) : '' ) . '</div>';
			$h   .= '<div style="' . $tit . '">Situazione</div><div>' . ( '' !== $sit ? '<span style="color:#475467;">' . $e( $sit ) . '</span><br>' : '' ) . '<b>' . $e( $p['evento'] ?? '' ) . '</b>' . ( '' !== $mot ? ' <span style="color:#b54708;">(' . $e( $mot ) . ')</span>' : '' ) . '</div>';
			$h   .= '<div style="' . $tit . '">Destinatario</div><div>' . self::destinazione( $p ) . '</div>';
			if ( $corr ) {
				$h .= '<div style="margin:12px 0 0;padding:10px 12px;border-radius:8px;background:#fef3f2;border:1px solid #fecdca;color:#b42318;"><b>Correzione indirizzo</b><br>' . $e( trim( preg_replace( '/^CORREZIONE INDIRIZZO:\s*/', '', $corr[0] ) ) ) . '</div>';
			}
			if ( $alt ) {
				$h .= '<div style="' . $tit . '">Cosa vi chiediamo</div><ul style="margin:0;padding-left:18px;">';
				foreach ( $alt as $r ) {
					$h .= '<li style="margin:0 0 4px;">' . $e( $r ) . '</li>';
				}
				$h .= '</ul>';
			}
			$h .= '</div>';
		}
		$h .= '<p style="margin:20px 0 0;">Grazie e buon lavoro,<br><b>' . $e( $nome ) . '</b>' . ( $cod ? '<br><span style="color:#475467;font-size:13px;">' . $e( ucfirst( $cod ) ) . '</span>' : '' ) . '</p></div>';
		return $h;
	}

	/** Icona ✉️ accanto a «Sede corriere»: mail alla sede di destinazione per questa spedizione, con note aggiunte. */
	private static function mail_sede_box( $p ) {
		$sd = self::sede_di( $p['tracking'] );
		if ( ! $sd ) {
			return '';
		}
		$em   = (string) ( ( (array) get_option( self::SEDI, array() ) )[ $sd['nome'] ]['email'] ?? '' );
		$gia  = ( (array) get_option( self::SEDI_INVIATE, array() ) )[ $p['tracking'] ] ?? '';
		$nota = ( (array) get_option( self::NOTE_SEDE, array() ) )[ $p['tracking'] ] ?? '';
		$out  = ' <button type="button" class="button button-small ssfa-sm-ap" title="Scrivi alla sede GLS di ' . esc_attr( ucwords( strtolower( $sd['nome'] ) ) ) . ' per questa spedizione">✉️</button>'
			. '<div class="ssfa-sm" data-trk="' . esc_attr( $p['tracking'] ) . '" data-n="' . esc_attr( wp_create_nonce( 'ssfa_ajax' ) ) . '" style="display:none;margin-top:6px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;padding:8px;font-size:12px">'
			. '<div style="margin-bottom:4px">A: <b>' . esc_html( '' !== $em ? $em : 'email cercata all\'invio' ) . '</b> · in copia tu' . ( $gia ? ' · <span style="color:#b54708">già scritto il ' . esc_html( gmdate( 'd/m', strtotime( $gia ) ) ) . '</span>' : '' ) . '</div>'
			. '<label style="display:block;margin-bottom:6px"><input type="checkbox" class="ssfa-sm-cc" value="1"' . checked( self::cc_mia_sede(), true, false ) . '> In copia la mia sede GLS</label>'
			. '<label style="display:block">Note da aggiungere (facoltative)<textarea class="ssfa-sm-nota" rows="3" maxlength="500" style="display:block;width:100%;margin-top:2px" placeholder="es. citofono Rossi, consegnare dopo le 15, il cliente è stato avvisato">' . esc_textarea( $nota ) . '</textarea></label>'
			. '<div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;align-items:center"><button type="button" class="button button-small ssfa-sm-go" data-op="ant">👁️ Anteprima</button><button type="button" class="button button-primary button-small ssfa-sm-go" data-op="inv">✉️ Invia alla sede</button><span class="ssfa-sm-esito"></span></div></div>';
		static $js = false;
		if ( ! $js ) {
			$js   = true;
			$out .= '<script>jQuery(function($){if(window.ssfaSm){return;}window.ssfaSm=1;$(document).on("click",".ssfa-sm-ap",function(){$(this).nextAll(".ssfa-sm").first().toggle();});'
				. '$(document).on("click",".ssfa-sm-go",function(){var $f=$(this).closest(".ssfa-sm"),op=$(this).data("op"),$es=$f.find(".ssfa-sm-esito");if(op==="inv"&&!confirm("Inviare la mail alla sede GLS per "+$f.data("trk")+"?"))return;var w=op==="ant"?window.open("","ssfa-sm-anteprima"):null;$es.text(op==="ant"?"Preparo…":"Invio…");'
				. '$.post(ajaxurl,{action:"ssfa_sede_una",_ajax_nonce:$f.data("n"),trk:$f.data("trk"),nota:$f.find(".ssfa-sm-nota").val(),cc:$f.find(".ssfa-sm-cc").is(":checked")?1:0,op:op},function(r){if(!(r&&r.success)){$es.text("❌ "+(r&&r.data?r.data:"errore"));if(w){w.close();}return;}if(op==="ant"){$es.text("");if(w){w.document.open();w.document.write(r.data);w.document.close();}}else{$es.text("✅ "+r.data);}}).fail(function(){$es.text("❌ errore di rete");if(w){w.close();}});});});</script>';
		}
		return $out;
	}

	/** Anteprima o invio della mail alla sede per una sola spedizione (salva anche la nota). */
	public static function ajax_sede_una() {
		check_ajax_referer( 'ssfa_ajax' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permesso negato.' );
		}
		$trk = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $_POST['trk'] ?? '' ) ) );
		$op  = sanitize_key( $_POST['op'] ?? '' );
		$p   = null;
		foreach ( self::dati()['pacchi'] as $x ) {
			if ( strtoupper( (string) $x['tracking'] ) === $trk ) {
				$p = $x + array( 'tipo' => $x['stato'] ?? '' );
			}
		}
		$sd = $p ? self::sede_di( $trk ) : null;
		if ( ! $sd ) {
			wp_send_json_error( 'Spedizione o sede GLS non trovata.' );
		}
		self::salva_nota_sede( $trk, sanitize_textarea_field( wp_unslash( $_POST['nota'] ?? '' ) ) );
		$cc   = ! empty( $_POST['cc'] );
		$html = self::html_sede( $sd['nome'], array( $p ), $cc );
		if ( 'inv' !== $op ) {
			wp_send_json_success( $html );
		}
		$em = self::email_sede( $sd['nome'] );
		if ( '' === $em ) {
			wp_send_json_error( 'Email della sede ' . $sd['nome'] . ' non trovata: aggiungila nella rubrica delle sedi GLS (in fondo al Tracking).' );
		}
		$s    = ssfa_settings();
		$mio  = trim( explode( ',', ssfa_email_lista( $s['alert_email'] ) )[0] );
		$head = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $mio ) {
			$head[] = 'Reply-To: ' . ( $s['gls_nome'] ? $s['gls_nome'] . ' <' . $mio . '>' : $mio );
		}
		update_option( 'ssfa_sede_cc_mia', $cc ? 1 : 0, false ); // ricorda la scelta (vale anche per le mail automatiche)
		foreach ( self::cc_sedi( $cc ) as $x ) {
			$head[] = 'Cc: ' . $x;
		}
		$ogg = 'Spedizione ' . $trk . ' - sede ' . ucwords( strtolower( $sd['nome'] ) ) . ( $s['gls_cliente'] ? ' - cliente ' . $s['gls_cliente'] : '' ) . ' - ' . ( $s['gls_nome'] ? $s['gls_nome'] : get_bloginfo( 'name' ) );
		if ( ! wp_mail( array_map( 'trim', explode( ',', $em ) ), $ogg, $html, $head ) ) {
			wp_send_json_error( 'Invio non riuscito.' );
		}
		$fatti         = (array) get_option( self::SEDI_INVIATE, array() );
		$fatti[ $trk ] = gmdate( 'Y-m-d' );
		update_option( self::SEDI_INVIATE, $fatti, false );
		wp_send_json_success( 'Inviata a ' . $em . ( $cc ? ' (in copia la tua sede e tu).' : ' (in copia tu).' ) );
	}

	/** In copia alle mail per le sedi: la tua sede GLS (A e Cc delle impostazioni) e te. */
	public static function cc_sedi( $con_sede = null ) {
		$s   = ssfa_settings();
		$mio = trim( explode( ',', ssfa_email_lista( $s['alert_email'] ) )[0] );
		$con = null === $con_sede ? self::cc_mia_sede() : (bool) $con_sede;
		return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', ( $con ? ssfa_email_lista( $s['gls_email'] ) . ',' . ssfa_email_lista( $s['gls_email_cc'] ) . ',' : '' ) . $mio ) ) ) ) );
	}

	/** Mettere in copia la propria sede GLS nelle mail alle sedi? (ultima scelta fatta, di base sì) */
	public static function cc_mia_sede() {
		return (bool) get_option( 'ssfa_sede_cc_mia', 1 );
	}

	const NOTE_SEDE = 'ssfa_gls_note_sede'; // tracking => nota scritta a mano per la sede

	/** Nota scritta a mano per la sede (vuota = solo le istruzioni automatiche). */
	public static function salva_nota_sede( $trk, $nota ) {
		$n = (array) get_option( self::NOTE_SEDE, array() );
		if ( '' === trim( $nota ) ) {
			unset( $n[ $trk ] );
		} else {
			$n[ $trk ] = mb_substr( trim( $nota ), 0, 500 );
		}
		update_option( self::NOTE_SEDE, $n, false );
	}

	/**
	 * Cosa chiedere alla sede per un pacco: correzione dell'indirizzo se l'etichetta è diversa dall'ordine,
	 * riconsegna con telefono del destinatario, più la nota scritta a mano. Testo semplice, una riga per punto.
	 *
	 * @return array( motivo GLS, righe di istruzioni )
	 */
	public static function istruzioni_sede( $p ) {
		$a   = ( (array) get_option( 'ssfa_so_tel', array() ) )[ $p['tracking'] ] ?? array();
		$g   = self::eventi_gls( $p['tracking'] );
		$g   = is_wp_error( $g ) ? array() : (array) $g;
		$pr  = (array) ( $g['prova'] ?? array() );
		$ult = (array) ( $g['ev'][0] ?? array() );
		$mot = trim( (string) ( $ult[3] ?? '' ) ); // es. "Manca civico", "Non risp al tel"
		$ev  = strtolower( ( $p['evento'] ?? '' ) . ' ' . $mot . ' ' . implode( ' ', array_map( fn( $x ) => (string) ( $x[2] ?? '' ) . ' ' . (string) ( $x[3] ?? '' ), array_slice( (array) ( $g['ev'] ?? array() ), 0, 4 ) ) ) );
		$tel = self::numero( ( $a['tel'] ?? '' ) ?: ( $p['tel_cli'] ?? '' ) )['vis'];
		$out = array();
		// Indirizzo dell'ordine contro quello letto da GLS: se il civico dell'ordine non c'è sull'etichetta, è la correzione.
		if ( $a && ! empty( $pr['Indirizzo'] ) ) {
			list( $via, $extra ) = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::dividi( $a['ind'] ?? '' ) : array( $a['ind'] ?? '', '' );
			preg_match( '/(\d+\s*[a-z]?(?:\/\w+)?)\s*$/i', $via, $c );
			$civ = $c[1] ?? '';
			if ( ( '' !== $civ && false === strpos( preg_replace( '/\s+/', '', strtolower( $pr['Indirizzo'] ) ), strtolower( preg_replace( '/\s+/', '', $civ ) ) ) ) || false !== strpos( $ev, 'indirizzo errato' ) || false !== strpos( $ev, 'civico' ) ) {
				$out[] = 'CORREZIONE INDIRIZZO: ' . $via . ( '' !== $extra ? ' – ' . $extra : '' ) . ', ' . trim( ( $a['cap'] ?? '' ) . ' ' . ( $a['loc'] ?? '' ) . ( ! empty( $a['prov'] ) ? ' (' . $a['prov'] . ')' : '' ) ) . '. Sull\'etichetta risulta «' . $pr['Indirizzo'] . '»' . ( '' !== $civ ? ': manca il civico ' . $civ : '' ) . '.';
			}
		}
		if ( false !== strpos( $ev, 'sconosciuto' ) ) {
			$out[] = 'L\'indirizzo è quello indicato dal cliente nell\'ordine' . ( '' !== $tel ? ': vi prego di chiamare il destinatario al ' . $tel . ' per farvi indicare dove consegnare' : '' ) . '.';
		}
		if ( 'giacenza' === ( $p['tipo'] ?? $p['stato'] ?? '' ) || false !== strpos( $ev, 'assente' ) || false !== strpos( $ev, 'giacenza' ) ) {
			$out[] = 'Istruzioni: riconsegnare allo stesso indirizzo' . ( '' !== $tel ? ', avvisando prima il destinatario al ' . $tel : '' ) . '.';
		} elseif ( $out ) {
			$out[] = 'Vi prego di riprogrammare la consegna' . ( '' !== $tel ? ' (destinatario: ' . $tel . ')' : '' ) . '.';
		}
		$man = ( (array) get_option( self::NOTE_SEDE, array() ) )[ $p['tracking'] ] ?? '';
		if ( '' !== $man ) {
			$out[] = 'Nota: ' . $man;
		}
		return array( $mot, array_values( array_unique( $out ) ) );
	}

	/** Invia le mail alle sedi che hanno un'email (Cc: la tua sede GLS e te). */
	public static function invia_sedi() {
		$s     = ssfa_settings();
		$sedi  = self::email_sedi( self::dati()['pacchi'] );
		$mio   = trim( explode( ',', ssfa_email_lista( $s['alert_email'] ) )[0] );
		$fatti = (array) get_option( self::SEDI_INVIATE, array() );
		$ok    = array();
		$no    = array();
		foreach ( $sedi as $sede => $x ) {
			if ( ! $x['email'] ) {
				$no[] = $sede;
				continue;
			}
			$head = array( 'Content-Type: text/html; charset=UTF-8' );
			if ( $mio ) {
				$head[] = 'Reply-To: ' . ( $s['gls_nome'] ? $s['gls_nome'] . ' <' . $mio . '>' : $mio );
			}
			foreach ( self::cc_sedi() as $cc ) {
				$head[] = 'Cc: ' . $cc;
			}
			if ( wp_mail( array_map( 'trim', explode( ',', $x['email'] ) ), $x['oggetto'], $x['html'], $head ) ) {
				$ok[] = $sede;
				foreach ( $x['pacchi'] as $p ) {
					$fatti[ $p['tracking'] ] = gmdate( 'Y-m-d' );
				}
			} else {
				$no[] = $sede . ' (invio non riuscito)';
			}
		}
		$fatti = array_filter( $fatti, fn( $d ) => $d > gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ) );
		update_option( self::SEDI_INVIATE, $fatti, false );
		if ( ! $ok && ! $no ) {
			return new WP_Error( 'ssfa', 'Nessuna giacenza o problema da segnalare alle sedi (quelli segnalati negli ultimi 2 giorni non si rimandano).' );
		}
		return ( $ok ? 'Inviata a: ' . implode( ', ', $ok ) . '.' : '' ) . ( $no ? ' Senza email: ' . implode( ', ', $no ) . ' (aggiungila dall\'anteprima).' : '' );
	}

	/** Pacchi GLS da segnalare alla sede: stato => pacchi (giacenze, problemi, senza tracking, affidati ma mai partiti). */
	private static function da_segnalare( $pacchi ) {
		$ieri = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) ) - DAY_IN_SECONDS );
		$out  = array();
		foreach ( $pacchi as $p ) {
			if ( ! $p['tracking'] || self::is_sda( $p['corriere'] ) || false !== stripos( (string) $p['corriere'], 'tnt' ) ) {
				continue; // solo GLS
			}
			$stato = $p['stato'] ?? '';
			if ( 'in attesa di ritiro' === $stato && $p['spedito'] && $p['spedito'] < $ieri ) {
				$stato = 'non affidato';
			}
			if ( in_array( $stato, array( 'giacenza', 'problema' ), true ) && class_exists( 'SSFA_Gls' ) && SSFA_Gls::svincolato( $p['tracking'] ) ) {
				continue; // giacenza svincolata o consegna già prenotata (Prenota consegna): niente da chiedere a GLS
			}
			if ( in_array( $stato, array( 'giacenza', 'problema' ), true ) && class_exists( 'SSFA_Gls' ) && SSFA_Gls::flex_prenotato( $p['tracking'] ) ) {
				continue; // il cliente ha già scelto la consegna su FlexDelivery: niente da chiedere a GLS
			}
			if ( in_array( $stato, array( 'giacenza', 'problema', 'non trovato', 'non affidato' ), true ) ) {
				$out[] = array( 'tipo' => $stato ) + $p;
			}
		}
		return $out;
	}

	/** Momento di un evento "gg/mm/aaaa hh:mm" come timestamp (null se non leggibile). */
	private static function ts( $quando ) {
		return preg_match( '/(\d\d)\/(\d\d)\/(\d{4})\D+(\d\d):(\d\d)/', (string) $quando, $m ) ? gmmktime( (int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[1], (int) $m[3] ) : null;
	}

	/** Ore lavorative in giorni e ore: 234 → "9 giorni e 18 ore". */
	public static function giorni_ore( $ore ) {
		$t = (int) round( $ore );
		$g = intdiv( $t, 24 );
		$h = $t % 24;
		$gs = $g ? $g . ( 1 === $g ? ' giorno' : ' giorni' ) : '';
		$hs = $h ? $h . ( 1 === $h ? ' ora' : ' ore' ) : '';
		return $gs && $hs ? $gs . ' e ' . $hs : ( $gs . $hs ? $gs . $hs : '0 ore' );
	}

	/** Ore lavorative (lunedì–venerdì) tra due momenti. */
	private static function ore_lavorative( $da, $a ) {
		$ore = 0;
		for ( $t = $da; $t < $a; $t += 900 ) {
			if ( (int) gmdate( 'N', $t ) <= 5 ) {
				$ore += min( 900, $a - $t ) / 3600;
			}
		}
		return $ore;
	}

	/**
	 * Tempi di consegna GLS degli ultimi N giorni, dall'archivio: dalla partenza dalla sede mittente
	 * alla consegna (o all'arrivo al GLS Point), in ore lavorative. Più i pacchi ancora in viaggio.
	 */
	public static function prestazioni_gls( $giorni = 30 ) {
		$dal   = current_time( 'timestamp' ) - $giorni * DAY_IN_SECONDS;
		$ora   = current_time( 'timestamp' );
		$out   = array( 'consegnati' => 0, 'oltre' => array( 24 => 0, 48 => 0, 72 => 0 ), 'media' => 0, 'lenti' => array(), 'aperti' => array(), 'ritardi' => 0 );
		$somma = 0;
		$visti = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$mese = gmdate( 'Y-m', strtotime( gmdate( 'Y-m-01', current_time( 'timestamp' ) ) . " -$i month" ) );
			foreach ( (array) get_option( self::chiave_mese( $mese . '-01' ), array() ) as $tr => $a ) {
				if ( isset( $visti[ $tr ] ) || self::is_sda( $a['corriere'] ?? '' ) || false !== stripos( (string) ( $a['corriere'] ?? '' ), 'tnt' ) || empty( $a['storico'] ) ) {
					continue;
				}
				$visti[ $tr ] = true;
				$ev      = array_reverse( (array) $a['storico'] ); // dal più vecchio
				$partito = null;
				$arrivo  = null;
				$luogo   = '';
				$ritardo = false;
				foreach ( $ev as $e ) {
					$t = self::ts( $e[0] ?? '' );
					if ( ! $t ) {
						continue;
					}
					if ( null === $partito && false === stripos( (string) $e[2], 'creata dal mittente' ) ) {
						$partito = $t;
					}
					if ( false !== stripos( (string) $e[2], 'non e\' arrivata presso la sede gls destinataria' ) ) {
						$ritardo = true;
					}
					if ( null === $arrivo && in_array( self::stato_da( (string) $e[2] ), array( 'consegnato', 'da ritirare al point' ), true ) ) {
						$arrivo = $t;
						$luogo  = (string) ( $e[1] ?? '' );
					}
				}
				if ( ! $partito || $partito < $dal ) {
					continue;
				}
				$riga = array(
					'tracking' => $tr,
					'ordine'   => $a['ordine'] ?? '',
					'partito'  => $partito,
					'luogo'    => $luogo,
				);
				if ( $arrivo ) {
					$h = self::ore_lavorative( $partito, $arrivo );
					$out['consegnati']++;
					$somma += $h;
					$out['ritardi'] += $ritardo ? 1 : 0;
					foreach ( array( 24, 48, 72 ) as $soglia ) {
						$out['oltre'][ $soglia ] += $h > $soglia ? 1 : 0;
					}
					if ( $h > 72 ) {
						$out['lenti'][] = $riga + array( 'arrivo' => $arrivo, 'ore' => $h );
					}
				} elseif ( ! in_array( $a['stato'] ?? '', array( 'consegnato', 'non tracciabile' ), true ) ) {
					$h = self::ore_lavorative( $partito, $ora );
					if ( $h > 72 ) {
						$sv              = 'giacenza' === ( $a['stato'] ?? '' ) && class_exists( 'SSFA_Gls' ) ? SSFA_Gls::svincolato( $riga['tracking'] ) : null;
						$fx              = class_exists( 'SSFA_Gls' ) ? SSFA_Gls::flex_prenotato( $riga['tracking'] ) : '';
						$out['aperti'][] = $riga + array( 'ore' => $h, 'stato' => $sv ? 'giacenza svincolata il ' . gmdate( 'd/m', strtotime( $sv['data'] ) ) . ', in riconsegna' : ( $fx ? 'riconsegna già prenotata dal cliente (FlexDelivery)' : ( $a['stato'] ?? '' ) ) );
					}
				}
			}
		}
		$out['media'] = $out['consegnati'] ? $somma / $out['consegnati'] : 0;
		usort( $out['lenti'], fn( $x, $y ) => $y['ore'] <=> $x['ore'] );
		usort( $out['aperti'], fn( $x, $y ) => $y['ore'] <=> $x['ore'] );
		return $out;
	}

	/**
	 * Segnalazione alla sede GLS in HTML: pacchi da sistemare raggruppati per tipo e riepilogo dei tempi di consegna.
	 * Per i pacchi mai partiti controlla su Sell&Send se la distinta è stata trasmessa (pacco affidato).
	 */
	public static function email_gls( $pacchi ) {
		$s     = ssfa_settings();
		$lista = self::da_segnalare( $pacchi );
		if ( ! $lista ) {
			return null;
		}
		$ss   = class_exists( 'SSFA_Sellsend' ) && SSFA_Sellsend::attivo();
		$tipi = array(
			'non affidato' => array( 'Affidati a GLS ma mai partiti', 'Distinta trasmessa ma il pacco non risulta partito dalla sede: vi chiedo di verificare se è fermo in sede e di farlo partire.', '#b42318' ),
			'giacenza'     => array( 'In giacenza', 'Vi chiedo il motivo della giacenza e di riprogrammare la consegna.', '#b54708' ),
			'problema'     => array( 'Problemi di consegna', 'Vi chiedo di verificare e di farmi sapere come procedere.', '#b54708' ),
			'non trovato'  => array( 'Senza informazioni di tracking', 'Il tracking non restituisce informazioni: vi chiedo di verificare.', '#475467' ),
		);
		$gruppi = array();
		foreach ( $lista as $p ) {
			$nota = '';
			if ( 'non affidato' === $p['tipo'] ) {
				$d = $ss ? SSFA_Sellsend::destinatario( $p['tracking'] ) : null;
				if ( $ss && ( is_wp_error( $d ) || empty( $d['trasmessa'] ) ) ) {
					continue; // distinta non trasmessa: il pacco non è ancora stato affidato, non è un problema di GLS
				}
				$nota = $d && $d['trasmessa'] ? 'Distinta trasmessa il ' . wp_date( 'd/m/Y \a\l\l\e H:i', strtotime( $d['trasmessa'] . ' ' . wp_timezone_string() ) ) . ', nessuna lettura GLS dopo' : 'Etichetta creata, mai ritirato';
			} else {
				$nota = trim( ( $p['quando'] ?? '' ) . ' ' . ( $p['luogo'] ?? '' ) ) . ': ' . ( $p['evento'] ?? '' ) . ( ! empty( $p['point'] ) ? ' — GLS Point: ' . $p['point'] : '' );
			}
			$gruppi[ $p['tipo'] ][] = $p + array( 'nota' => $nota );
		}
		$n = array_sum( array_map( 'count', $gruppi ) );
		$st = self::prestazioni_gls( 30 );
		if ( ! $n && ! $st['lenti'] && ! $st['aperti'] ) {
			return null;
		}
		$e    = fn( $t ) => esc_html( (string) $t );
		$nome = $s['gls_nome'] ? $s['gls_nome'] : get_bloginfo( 'name' );
		$cod  = $s['gls_cliente'] ? 'codice cliente ' . $s['gls_cliente'] . ( $s['gls_sede'] ? ', sede ' . $s['gls_sede'] : '' ) : '';
		$td   = 'padding:7px 9px;border-bottom:1px solid #eaecf0;vertical-align:top;font-size:13px;';
		$th   = 'padding:7px 9px;border-bottom:2px solid #d0d5dd;text-align:left;font-size:12px;color:#475467;';
		$h    = '<div style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#101828;max-width:820px;">';
		$h   .= '<p style="font-size:14px;margin:0 0 12px;">Buongiorno,<br>sono ' . $e( $nome ) . ( $cod ? ' (' . $e( $cod ) . ')' : '' ) . '. Vi segnalo le spedizioni da verificare e, in fondo, il riepilogo dei tempi di consegna degli ultimi 30 giorni.</p>';
		if ( $n ) {
			$chip = array();
			foreach ( $tipi as $k => $t ) {
				if ( ! empty( $gruppi[ $k ] ) ) {
					$chip[] = '<span style="display:inline-block;margin:0 6px 6px 0;padding:4px 10px;border-radius:12px;background:#f2f4f7;font-size:13px;"><b style="color:' . $t[2] . ';">' . count( $gruppi[ $k ] ) . '</b> ' . $e( mb_strtolower( $t[0] ) ) . '</span>';
				}
			}
			$h .= '<div style="margin:0 0 8px;">' . implode( '', $chip ) . '</div>';
		}
		foreach ( $tipi as $k => $t ) {
			if ( empty( $gruppi[ $k ] ) ) {
				continue;
			}
			$h .= '<h3 style="margin:20px 0 2px;font-size:16px;color:' . $t[2] . ';">' . $e( $t[0] ) . ' (' . count( $gruppi[ $k ] ) . ')</h3><p style="margin:0 0 8px;font-size:13px;color:#475467;">' . $e( $t[1] ) . '</p>';
			$h .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;"><tr><th style="' . $th . '">Spedizione</th><th style="' . $th . '">Rif. ordine</th><th style="' . $th . '">Spedita</th><th style="' . $th . '">Destinazione</th><th style="' . $th . '">Situazione</th></tr>';
			foreach ( $gruppi[ $k ] as $p ) {
				// Giacenze e problemi: indirizzo completo dell'ordine e telefono, per la riconsegna.
				$dest = in_array( $k, array( 'giacenza', 'problema' ), true ) ? self::destinazione( $p ) : $e( $p['citta'] ?? '' );
				$h .= '<tr><td style="' . $td . 'white-space:nowrap;"><a href="' . esc_url( self::link( $p['tracking'], $p['corriere'] ) ) . '" style="color:#175cd3;font-weight:600;">' . $e( $p['tracking'] ) . '</a></td><td style="' . $td . 'white-space:nowrap;">' . $e( $p['ordine'] ) . '</td><td style="' . $td . 'white-space:nowrap;">' . $e( self::data( $p['spedito'] ) ) . '</td><td style="' . $td . '">' . $dest . '</td><td style="' . $td . '">' . $e( $p['nota'] ) . ( ! empty( $p['entro'] ) ? '<br><span style="color:#667085;font-size:12px;">Consegna promessa entro il ' . $e( self::data( $p['entro'] ) ) . '</span>' : '' ) . '</td></tr>';
			}
			$h .= '</table>';
		}
		// Tempi di consegna.
		$pct = fn( $x ) => $st['consegnati'] ? round( 100 * $x / $st['consegnati'] ) . '%' : '—';
		$h  .= '<h3 style="margin:26px 0 2px;font-size:16px;">Tempi di consegna — ultimi 30 giorni</h3><p style="margin:0 0 8px;font-size:12px;color:#475467;">Dalla partenza dalla sede mittente alla consegna (o all\'arrivo al GLS Point), in tempo lavorativo lunedì–venerdì (sabato e domenica non contano).</p>';
		$righe = function ( $titolo, $elenco, $aperti ) use ( $e, $td, $th ) {
			if ( ! $elenco ) {
				return '';
			}
			$o = '<h4 style="margin:16px 0 6px;font-size:14px;' . ( $aperti ? 'color:#b42318;' : '' ) . '">' . ( $aperti ? '⚠️ ' : '' ) . $e( $titolo ) . ' (' . count( $elenco ) . ')</h4><table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;"><tr><th style="' . $th . '">Spedizione</th><th style="' . $th . '">Rif. ordine</th><th style="' . $th . '">Partita</th><th style="' . $th . '">' . ( $aperti ? 'Stato' : 'Consegnata' ) . '</th><th style="' . $th . '">Tempo (lun–ven)</th></tr>';
			foreach ( array_slice( $elenco, 0, 40 ) as $r ) {
				$o .= '<tr><td style="' . $td . '">' . $e( $r['tracking'] ) . '</td><td style="' . $td . '">' . $e( $r['ordine'] ) . '</td><td style="' . $td . '">' . $e( gmdate( 'd/m H:i', $r['partito'] ) ) . '</td><td style="' . $td . '">' . $e( $aperti ? $r['stato'] : gmdate( 'd/m H:i', $r['arrivo'] ) . ( $r['luogo'] ? ' · ' . $r['luogo'] : '' ) ) . '</td><td style="' . $td . 'font-weight:600;white-space:nowrap;">' . $e( self::giorni_ore( $r['ore'] ) ) . '</td></tr>';
			}
			return $o . '</table>';
		};
		// In cima e in evidenza: spedizioni partite da oltre 72 ore lavorative e non ancora consegnate.
		if ( $st['aperti'] ) {
			$h .= '<div style="border:2px solid #b42318;background:#fef3f2;border-radius:8px;padding:4px 12px 10px;margin:8px 0 14px;">' . $righe( 'Non ancora consegnate da oltre 72 ore', $st['aperti'], true ) . '</div>';
		}
		// Fasce separate: la loro somma è il totale delle consegnate.
		$o24   = $st['oltre'][24];
		$o48   = $st['oltre'][48];
		$o72   = $st['oltre'][72];
		$fasce = array(
			array( 'Entro 24 ore (puntuali)', $st['consegnati'] - $o24, '#067647' ),
			array( 'Da 24 a 48 ore', $o24 - $o48, '#b54708' ),
			array( 'Da 48 a 72 ore', $o48 - $o72, '#c4320a' ),
			array( 'Oltre 72 ore', $o72, '#b42318' ),
		);
		$h .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>';
		foreach ( $fasce as $f ) {
			$h .= '<th style="' . $th . '">' . $e( $f[0] ) . '</th>';
		}
		$h .= '<th style="' . $th . '">Totale consegnate</th><th style="' . $th . '">Media</th></tr><tr>';
		foreach ( $fasce as $f ) {
			$h .= '<td style="' . $td . 'font-size:15px;"><b style="color:' . $f[2] . ';">' . $f[1] . '</b> <span style="color:#667085;font-size:12px;">(' . $pct( $f[1] ) . ')</span></td>';
		}
		$h .= '<td style="' . $td . 'font-size:15px;font-weight:600;">' . $st['consegnati'] . '</td>';
		$h .= '<td style="' . $td . 'font-size:15px;">' . $e( self::giorni_ore( $st['media'] ) ) . '</td></tr></table>';
		if ( $st['ritardi'] ) {
			$h .= '<p style="margin:6px 0 0;font-size:13px;">' . $st['ritardi'] . ' consegne hanno avuto il passaggio «la spedizione non è arrivata presso la sede GLS destinataria».</p>';
		}

		$h .= $righe( 'Consegnate oltre 72 ore', $st['lenti'], false );
		$h .= '<p style="margin:24px 0 0;font-size:14px;">Grazie e buon lavoro,<br><b>' . $e( $nome ) . '</b>' . ( $cod ? '<br><span style="color:#475467;font-size:13px;">' . $e( ucfirst( $cod ) ) . '</span>' : '' ) . '</p></div>';
		return array(
			'n'       => $n,
			'oggetto' => ( $n ? 'Segnalazione ' . $n . ( 1 === $n ? ' spedizione' : ' spedizioni' ) : 'Tempi di consegna' ) . ( $s['gls_cliente'] ? ' - cliente ' . $s['gls_cliente'] : '' ) . ' - ' . $nome,
			'html'    => $h,
		);
	}

	/** Invia la segnalazione alla sede GLS (A e Cc dalle impostazioni); le risposte arrivano al tuo indirizzo. */
	public static function invia_gls() {
		$s = ssfa_settings();
		$m = self::email_gls( self::dati()['pacchi'] );
		if ( ! $m ) {
			return new WP_Error( 'ssfa', 'Niente da segnalare.' );
		}
		if ( ! ssfa_email_lista( $s['gls_email'] ) ) {
			return new WP_Error( 'ssfa', 'Manca l\'email della sede GLS nelle impostazioni.' );
		}
		$mio  = explode( ',', ssfa_email_lista( $s['alert_email'] ) )[0];
		$head = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $mio ) {
			$head[] = 'Reply-To: ' . ( $s['gls_nome'] ? $s['gls_nome'] . ' <' . trim( $mio ) . '>' : trim( $mio ) );
		}
		foreach ( array_filter( array_map( 'trim', explode( ',', ssfa_email_lista( $s['gls_email_cc'] ) . ( $mio ? ',' . $mio : '' ) ) ) ) as $cc ) {
			$head[] = 'Cc: ' . $cc;
		}
		return wp_mail( array_map( 'trim', explode( ',', ssfa_email_lista( $s['gls_email'] ) ) ), $m['oggetto'], $m['html'], $head ) ? true : new WP_Error( 'ssfa', 'Invio non riuscito.' );
	}
}
