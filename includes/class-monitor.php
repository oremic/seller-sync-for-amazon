<?php
/**
 * Controlli giornalieri: vendite e giorni di scorta, Buy Box e altri venditori,
 * commissioni Amazon (guadagno per canale), problemi delle schede. Email solo per le novità.
 *
 * Lavora a passi (uno per chiamata) per non pesare sul server; il report ordini Amazon
 * viene preparato da Amazon in background e letto quando è pronto.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Monitor {

	const OPZ    = 'ssfa_monitor';
	const GIORNI = 30; // periodo vendite analizzato
	const PASSI  = array( 'report', 'fba', 'problemi', 'commissioni', 'offerte', 'vendite' );

	/* ---------- Stato ---------- */

	public static function stato() {
		return wp_parse_args(
			get_option( self::OPZ, array() ),
			array(
				'status'      => 'idle',
				'passi'       => array(),
				'report'      => '',
				'started'     => '',
				'finished'    => '',
				'message'     => '',
				'vendite'     => array(),
				'fba'         => array(),
				'problemi'    => array(),
				'commissioni' => array(),
				'offerte'     => array(),
				'avvisi'      => array(),
				'avvisati'    => array(),
			)
		);
	}

	private static function salva( $dati ) {
		update_option( self::OPZ, array_merge( self::stato(), $dati ), false );
	}

	/** Controllo giornaliero alle 6:30 (ora del sito). */
	public static function pianifica() {
		if ( ! wp_next_scheduled( 'ssfa_cron_controlli' ) ) {
			$t = ( new DateTime( 'today 06:30', wp_timezone() ) )->getTimestamp();
			wp_schedule_event( $t < time() ? $t + DAY_IN_SECONDS : $t, 'daily', 'ssfa_cron_controlli' );
		}
	}

	/* ---------- Avvio e passi ---------- */

	public static function avvia() {
		$st = self::stato();
		if ( 'waiting' === $st['status'] && strtotime( $st['started'] ) > time() - 2 * HOUR_IN_SECONDS ) {
			return $st;
		}
		self::salva(
			array(
				'status'  => 'waiting',
				'passi'   => self::PASSI,
				'report'  => '',
				'started' => current_time( 'mysql' ),
				'message' => 'Controlli avviati…',
			)
		);
		if ( ! wp_next_scheduled( 'ssfa_cron_controlli_poll' ) ) {
			wp_schedule_event( time() + 120, 'ssfa_5min', 'ssfa_cron_controlli_poll' );
		}
		return self::stato();
	}

	/** Da WP-Cron: esegue tutti i passi possibili (si ferma solo se il report ordini non è pronto). */
	public static function cron_poll() {
		@set_time_limit( 300 ); // phpcs:ignore
		for ( $i = 0; $i < count( self::PASSI ); $i++ ) {
			$st = self::passo();
			if ( 'waiting' !== $st['status'] || ! empty( $st['attesa'] ) ) {
				break;
			}
		}
	}

	/** Esegue un solo passo. 'attesa' = il report Amazon non è ancora pronto. */
	public static function passo() {
		$st = self::stato();
		if ( 'waiting' !== $st['status'] ) {
			wp_clear_scheduled_hook( 'ssfa_cron_controlli_poll' );
			return $st;
		}
		if ( strtotime( $st['started'] ) < time() - 2 * HOUR_IN_SECONDS ) {
			return self::fine( 'error', 'Controlli interrotti: Amazon non ha preparato il report ordini in 2 ore.' );
		}
		$passo  = $st['passi'][0] ?? '';
		$attesa = false;
		$nomi   = array(
			'report'      => 'Richiesta ordini Amazon',
			'fba'         => 'Magazzino FBA',
			'problemi'    => 'Problemi delle schede',
			'commissioni' => 'Commissioni Amazon',
			'offerte'     => 'Buy Box e altri venditori',
			'vendite'     => 'Vendite ultimi ' . self::GIORNI . ' giorni',
		);
		switch ( $passo ) {
			case 'report':
				$r = self::richiedi_report();
				if ( is_wp_error( $r ) ) {
					return self::fine( 'error', $r->get_error_message() );
				}
				$st['report'] = $r;
				break;
			case 'fba':
				$st['fba'] = self::leggi_fba();
				break;
			case 'problemi':
				$st['problemi'] = self::leggi_problemi();
				break;
			case 'commissioni':
				$st['commissioni'] = self::leggi_commissioni();
				break;
			case 'offerte':
				$st['offerte'] = self::leggi_offerte();
				break;
			case 'vendite':
				$v = self::leggi_vendite( $st['report'] );
				if ( null === $v ) {
					$attesa = true;
				} elseif ( is_wp_error( $v ) ) {
					return self::fine( 'error', $v->get_error_message() );
				} else {
					$st['vendite'] = $v;
				}
				break;
		}
		if ( ! $attesa && $passo ) {
			array_shift( $st['passi'] );
		}
		$st['message'] = $attesa ? 'Amazon sta preparando il report ordini…' : ( $st['passi'] ? ( $nomi[ $st['passi'][0] ] ?? '' ) . '…' : '' );
		self::salva( $st );
		if ( ! $st['passi'] ) {
			return self::fine( 'done', '' );
		}
		return self::stato() + array( 'attesa' => $attesa );
	}

	private static function fine( $status, $msg ) {
		wp_clear_scheduled_hook( 'ssfa_cron_controlli_poll' );
		$dati = array(
			'status'   => $status,
			'finished' => current_time( 'mysql' ),
			'passi'    => array(),
		);
		if ( 'done' === $status ) {
			$avvisi          = self::avvisi();
			$nuovi           = self::invia_email( $avvisi );
			$dati['avvisi']  = $avvisi;
			$dati['message'] = sprintf( 'Controlli completati: %d avvisi%s.', count( $avvisi ), $nuovi ? ', ' . $nuovi . ' nuovi inviati per email' : '' );
		} else {
			$dati['message'] = $msg;
			SSFA_Sync::log( array( 'dir' => 'Controlli', 'result' => $msg ) );
		}
		self::salva( $dati );
		return self::stato();
	}

	/* ---------- Letture da Amazon e dal sito ---------- */

	private static function richiedi_report() {
		$s = ssfa_settings();
		$r = SSFA_API::request(
			'POST',
			'/reports/2021-06-30/reports',
			array(),
			array(
				'reportType'     => 'GET_FLAT_FILE_ALL_ORDERS_DATA_BY_ORDER_DATE_GENERAL',
				'marketplaceIds' => array( $s['marketplace_id'] ),
				'dataStartTime'  => gmdate( 'Y-m-d\TH:i:s\Z', time() - self::GIORNI * DAY_IN_SECONDS ),
			)
		);
		if ( is_wp_error( $r ) || 202 !== $r['code'] || empty( $r['body']['reportId'] ) ) {
			return new WP_Error( 'ssfa_ordini', 'Richiesta report ordini fallita: ' . SSFA_API::error_text( $r ) );
		}
		return $r['body']['reportId'];
	}

	/**
	 * Pezzi venduti per SKU negli ultimi 30 giorni: Amazon (report ordini) + sito (ordini WooCommerce).
	 * Restituisce null se il report non è ancora pronto.
	 */
	private static function leggi_vendite( $report_id ) {
		$r = SSFA_API::get_report( $report_id );
		if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
			return null; // riprova al prossimo passo
		}
		$stato = $r['body']['processingStatus'] ?? '';
		if ( in_array( $stato, array( 'IN_QUEUE', 'IN_PROGRESS' ), true ) ) {
			return null;
		}
		$out = array();
		if ( 'DONE' === $stato && ! empty( $r['body']['reportDocumentId'] ) ) {
			$tsv = SSFA_API::download_report_document( $r['body']['reportDocumentId'] );
			if ( is_wp_error( $tsv ) ) {
				return $tsv;
			}
			$righe = preg_split( '/\r\n|\n|\r/', trim( $tsv ) );
			$testa = array_map( fn( $h ) => mb_strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', $h ) ) ), explode( "\t", (string) array_shift( $righe ) ) );
			$col   = array_flip( $testa );
			foreach ( $righe as $riga ) {
				$c   = explode( "\t", $riga );
				$sku = trim( $c[ $col['sku'] ?? -1 ] ?? '' );
				if ( '' === $sku || 'cancelled' === strtolower( trim( $c[ $col['order-status'] ?? -1 ] ?? '' ) ) || 'non-amazon' === strtolower( trim( $c[ $col['sales-channel'] ?? -1 ] ?? '' ) ) ) {
					continue;
				}
				$out[ $sku ]['amz'] = ( $out[ $sku ]['amz'] ?? 0 ) + (int) ( $c[ $col['quantity'] ?? -1 ] ?? 0 );
			}
		} elseif ( 'DONE_NO_DATA' !== $stato ) {
			return new WP_Error( 'ssfa_ordini', 'Report ordini Amazon terminato con stato ' . $stato . '.' );
		}
		// Ordini del sito.
		$ordini = wc_get_orders(
			array(
				'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'date_created' => '>' . ( time() - self::GIORNI * DAY_IN_SECONDS ),
				'limit'        => 1000,
			)
		);
		foreach ( $ordini as $o ) {
			foreach ( $o->get_items() as $item ) {
				$p   = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
				$sku = $p ? $p->get_sku() : '';
				if ( '' !== $sku ) {
					$out[ $sku ]['sito'] = ( $out[ $sku ]['sito'] ?? 0 ) + (int) $item->get_quantity();
				}
			}
		}
		return $out;
	}

	/** Quantità vendibili nei magazzini Amazon (FBA), per SKU. */
	private static function leggi_fba() {
		$s     = ssfa_settings();
		$out   = array();
		$token = '';
		for ( $pagina = 0; $pagina < 20; $pagina++ ) {
			$q = array(
				'granularityType' => 'Marketplace',
				'granularityId'   => $s['marketplace_id'],
				'marketplaceIds'  => $s['marketplace_id'],
				'details'         => 'true',
			);
			if ( $token ) {
				$q['nextToken'] = $token;
			}
			$r = SSFA_API::request( 'GET', '/fba/inventory/v1/summaries', $q );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				break;
			}
			foreach ( (array) ( $r['body']['payload']['inventorySummaries'] ?? array() ) as $i ) {
				$out[ $i['sellerSku'] ] = (int) ( $i['inventoryDetails']['fulfillableQuantity'] ?? 0 );
			}
			$token = $r['body']['pagination']['nextToken'] ?? '';
			if ( ! $token ) {
				break;
			}
		}
		return $out;
	}

	/** Schede con errori segnalati da Amazon (es. dati mancanti, scheda soppressa). */
	private static function leggi_problemi() {
		$s     = ssfa_settings();
		$elenco = get_option( 'ssfa_listings', array() );
		$ignora = self::ignorati();
		$out   = array();
		$token = '';
		for ( $pagina = 0; $pagina < 50; $pagina++ ) {
			$q = array(
				'marketplaceIds' => $s['marketplace_id'],
				'includedData'   => 'summaries,issues',
				'pageSize'       => 20,
				'issueLocale'    => 'it_IT',
			);
			if ( $token ) {
				$q['pageToken'] = $token;
			}
			$r = SSFA_API::request( 'GET', '/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ), $q );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				break;
			}
			foreach ( (array) ( $r['body']['items'] ?? array() ) as $it ) {
				$errori = array();
				$parole = array();
				foreach ( (array) ( $it['issues'] ?? array() ) as $is ) {
					if ( 'ERROR' === ( $is['severity'] ?? '' ) && ! in_array( (string) ( $is['code'] ?? '' ), $ignora, true ) ) {
						$msg      = wp_strip_all_tags( (string) ( $is['message'] ?? '' ) );
						$errori[ (string) ( $is['code'] ?? '' ) ] = mb_substr( $msg, 0, 220 ); // un messaggio per codice
						// Parole ripetute nel titolo: "...più di due volte in Titolo: [pizza, teglia]".
						if ( in_array( 'item_name', (array) ( $is['attributeNames'] ?? array() ), true ) && preg_match( '/\[([^\]]+)\]/u', $msg, $m ) ) {
							$parole = array_merge( $parole, array_map( 'trim', explode( ',', $m[1] ) ) );
						}
					}
				}
				$l = $elenco[ $it['sku'] ] ?? null;
				if ( $errori && $l && 'active' === strtolower( (string) $l['status'] ) ) {
					$out[ $it['sku'] ] = array(
						'titolo' => $it['summaries'][0]['itemName'] ?? '',
						'tipo'   => $it['summaries'][0]['productType'] ?? '',
						'stato'  => implode( ', ', (array) ( $it['summaries'][0]['status'] ?? array() ) ),
						'errori' => array_values( array_slice( $errori, 0, 5, true ) ),
						'codici' => array_map( 'strval', array_keys( array_slice( $errori, 0, 5, true ) ) ),
						'parole' => array_values( array_unique( $parole ) ),
					);
				}
			}
			$token = $r['body']['pagination']['nextToken'] ?? '';
			if ( ! $token ) {
				break;
			}
		}
		return $out;
	}

	/** Offerte attive con prezzo (una per SKU). */
	private static function attive() {
		return array_filter(
			get_option( 'ssfa_listings', array() ),
			fn( $l ) => 'active' === strtolower( (string) $l['status'] ) && ! empty( $l['asin'] ) && null !== $l['price']
		);
	}

	/** Commissioni Amazon stimate al prezzo attuale (a gruppi di 20 SKU). */
	private static function leggi_commissioni() {
		$s   = ssfa_settings();
		$out = array();
		foreach ( array_chunk( self::attive(), 20, true ) as $gruppo ) {
			$body = array();
			foreach ( $gruppo as $sku => $l ) {
				$body[] = array(
					'IdType'              => 'SellerSKU',
					'IdValue'             => (string) $sku,
					'FeesEstimateRequest' => array(
						'MarketplaceId'       => $s['marketplace_id'],
						'IsAmazonFulfilled'   => 0 === stripos( (string) $l['channel'], 'AMAZON' ),
						'Identifier'          => 'ssfa-' . md5( $sku ),
						'PriceToEstimateFees' => array(
							'ListingPrice' => array(
								'CurrencyCode' => 'EUR',
								'Amount'       => (float) $l['price'],
							),
						),
					),
				);
			}
			$r = SSFA_API::request( 'POST', '/products/fees/v0/feesEstimate', array(), $body );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				continue;
			}
			foreach ( (array) $r['body'] as $res ) {
				$sku = $res['FeesEstimateIdentifier']['IdValue'] ?? '';
				if ( '' !== $sku && 'Success' === ( $res['Status'] ?? '' ) ) {
					$out[ $sku ] = (float) ( $res['FeesEstimate']['TotalFeesEstimate']['Amount'] ?? 0 );
				}
			}
			usleep( 2100000 ); // limite Amazon: 0,5 richieste al secondo
		}
		return $out;
	}

	/** Buy Box e altri venditori sugli ASIN attivi (a gruppi di 20). */
	private static function leggi_offerte() {
		$s     = ssfa_settings();
		$mio   = $s['seller_id'];
		$asins = array_values( array_unique( array_column( self::attive(), 'asin' ) ) );
		$out   = array();
		foreach ( array_chunk( $asins, 20 ) as $n => $gruppo ) {
			if ( $n ) {
				sleep( 11 ); // limite Amazon: 1 richiesta ogni 10 secondi
			}
			$req = array_map(
				fn( $a ) => array(
					'uri'           => '/products/pricing/v0/items/' . $a . '/offers',
					'method'        => 'GET',
					'MarketplaceId' => $s['marketplace_id'],
					'ItemCondition' => 'New',
					'CustomerType'  => 'Consumer',
				),
				$gruppo
			);
			$r = SSFA_API::request( 'POST', '/batches/products/pricing/v0/itemOffers', array(), array( 'requests' => $req ) );
			if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
				continue;
			}
			foreach ( (array) ( $r['body']['responses'] ?? array() ) as $risp ) {
				$pl   = $risp['body']['payload'] ?? array();
				$asin = $pl['ASIN'] ?? ( $pl['Identifier']['ASIN'] ?? '' );
				if ( ! $asin ) {
					continue;
				}
				$bb       = 'nessuna';
				$bb_prezzo = null;
				$altri    = 0;
				$min      = null;
				foreach ( (array) ( $pl['Offers'] ?? array() ) as $o ) {
					$tot = (float) ( $o['ListingPrice']['Amount'] ?? 0 ) + (float) ( $o['Shipping']['Amount'] ?? 0 );
					$suo = ( $o['SellerId'] ?? '' ) === $mio;
					if ( ! empty( $o['IsBuyBoxWinner'] ) ) {
						$bb        = $suo ? 'tua' : 'altro';
						$bb_prezzo = $tot;
					}
					if ( ! $suo ) {
						++$altri;
						$min = null === $min ? $tot : min( $min, $tot );
					}
				}
				$out[ $asin ] = array(
					'bb'        => $bb,
					'bb_prezzo' => $bb_prezzo,
					'altri'     => $altri,
					'min_altri' => $min,
				);
			}
		}
		return $out;
	}

	/* ---------- Errori: tipi ignorati, spiegazioni, correzione titoli ---------- */

	/** Codici di errore Amazon che l'utente ha deciso di ignorare. */
	public static function ignorati() {
		return array_map( 'strval', (array) get_option( 'ssfa_codici_ignorati', array() ) );
	}

	/** Ignora (o torna a mostrare) un codice di errore e lo toglie subito dai dati salvati. */
	public static function ignora( $codice, $si = true ) {
		$lista = self::ignorati();
		$lista = $si ? array_values( array_unique( array_merge( $lista, array( (string) $codice ) ) ) ) : array_values( array_diff( $lista, array( (string) $codice ) ) );
		update_option( 'ssfa_codici_ignorati', $lista, false );
		if ( $si ) {
			$st = self::stato();
			foreach ( $st['problemi'] as $sku => $pr ) {
				$tieni = array_keys( array_diff( $pr['codici'] ?? array(), array( (string) $codice ) ) );
				if ( count( $tieni ) === count( $pr['codici'] ?? array() ) ) {
					continue;
				}
				if ( ! $tieni ) {
					unset( $st['problemi'][ $sku ] );
					continue;
				}
				$st['problemi'][ $sku ]['codici'] = array_values( array_intersect_key( $pr['codici'], array_flip( $tieni ) ) );
				$st['problemi'][ $sku ]['errori'] = array_values( array_intersect_key( $pr['errori'], array_flip( $tieni ) ) );
			}
			$st['avvisi'] = array();
			self::salva( $st );
			self::salva( array( 'avvisi' => self::avvisi() ) );
		}
	}

	/** Spiegazione in parole semplici dei codici di errore più comuni. */
	public static function spiegazione( $codice ) {
		$t = array(
			'100907' => 'Amazon non riesce più a leggere il documento allegato (di solito le informazioni di sicurezza GPSR) e lo ha nascosto. La scheda resta in vendita: ricarica il documento in Seller Central → Catalogo → Gestisci conformità prodotti.',
			'100470' => 'Titolo con parole ripetute più di 2 volte: correggilo qui sotto con «Correggi titolo».',
			'5995'   => 'Un vecchio invio ha provato a cambiare la marca dell\'ASIN: si può ignorare se la marca attuale è giusta.',
			'500211' => 'Errore interno di Amazon su un vecchio invio: di solito sparisce al prossimo aggiornamento della scheda.',
			'300403' => 'Amazon non riesce a scaricare un\'immagine o un file indicato da un link: ricaricalo.',
			'5886'   => 'Hai provato ad agganciarti a un ASIN con dati diversi dai tuoi: controlla marca ed EAN.',
		);
		return $t[ (string) $codice ] ?? '';
	}

	/** Titolo proposto: tiene la prima e l'ultima volta di ogni parola ripetuta, toglie quelle in mezzo. */
	public static function titolo_proposto( $titolo, $parole ) {
		foreach ( $parole as $w ) {
			$re = '/(?<![\p{L}\p{N}])' . preg_quote( $w, '/' ) . '(?![\p{L}\p{N}])/iu';
			if ( preg_match_all( $re, $titolo, $m, PREG_OFFSET_CAPTURE ) < 3 ) {
				continue;
			}
			$occ = $m[0];
			foreach ( array_reverse( array_slice( $occ, 1, -1 ) ) as $o ) {
				$titolo = substr_replace( $titolo, '', $o[1], strlen( $o[0] ) );
			}
		}
		return trim( preg_replace( array( '/\s{2,}/u', '/\s+([,.;:])/u' ), array( ' ', '$1' ), $titolo ) );
	}

	/** Cambia il titolo su Amazon. $verifica = true: solo controllo di Amazon, non pubblica. */
	public static function correggi_titolo( $sku, $titolo, $verifica = true ) {
		$st = self::stato();
		$pr = $st['problemi'][ $sku ] ?? null;
		$tipo = $pr['tipo'] ?? '';
		if ( ! $tipo ) {
			$tipo = SSFA_Sync::fetch_product_type( $sku );
			if ( is_wp_error( $tipo ) ) {
				return $tipo;
			}
		}
		$titolo = trim( wp_strip_all_tags( $titolo ) );
		if ( mb_strlen( $titolo ) < 10 ) {
			return new WP_Error( 'ssfa_titolo', 'Titolo troppo corto.' );
		}
		$r  = SSFA_API::patch_title( $sku, $tipo, $titolo, $verifica );
		$ok = ! is_wp_error( $r ) && 200 === $r['code'] && in_array( $r['body']['status'] ?? '', array( 'ACCEPTED', 'VALID' ), true );
		// Amazon risponde con gli errori che restano: basta che non ci siano errori sul titolo.
		$sul_titolo = array();
		foreach ( (array) ( is_wp_error( $r ) ? array() : ( $r['body']['issues'] ?? array() ) ) as $is ) {
			if ( 'ERROR' === ( $is['severity'] ?? '' ) && in_array( 'item_name', (array) ( $is['attributeNames'] ?? array() ), true ) ) {
				$sul_titolo[] = $is['message'];
			}
		}
		if ( $sul_titolo || ( ! $ok && is_wp_error( $r ) ) ) {
			return new WP_Error( 'ssfa_titolo', $sul_titolo ? implode( ' / ', $sul_titolo ) : SSFA_API::error_text( $r ) );
		}
		if ( ! $verifica && $ok ) {
			if ( isset( $st['problemi'][ $sku ] ) ) {
				$k = array_search( '100470', $st['problemi'][ $sku ]['codici'] ?? array(), true );
				if ( false !== $k ) {
					unset( $st['problemi'][ $sku ]['codici'][ $k ], $st['problemi'][ $sku ]['errori'][ $k ] );
					$st['problemi'][ $sku ]['codici'] = array_values( $st['problemi'][ $sku ]['codici'] );
					$st['problemi'][ $sku ]['errori'] = array_values( $st['problemi'][ $sku ]['errori'] );
				}
				$st['problemi'][ $sku ]['titolo'] = $titolo;
				$st['problemi'][ $sku ]['parole'] = array();
				if ( ! $st['problemi'][ $sku ]['codici'] ) {
					unset( $st['problemi'][ $sku ] );
				}
				self::salva( $st );
				self::salva( array( 'avvisi' => self::avvisi() ) );
			}
			$l = get_option( 'ssfa_listings', array() );
			if ( isset( $l[ $sku ] ) ) {
				$l[ $sku ]['title'] = $titolo;
				update_option( 'ssfa_listings', $l, false );
			}
			SSFA_Sync::log(
				array(
					'sku'    => $sku,
					'pid'    => (int) wc_get_product_id_by_sku( $sku ),
					'dir'    => 'Titolo → Amazon',
					'result' => 'Nuovo titolo inviato: ' . $titolo,
				)
			);
		}
		return $ok ? true : new WP_Error( 'ssfa_titolo', SSFA_API::error_text( $r ) );
	}

	/* ---------- Tabelle calcolate ---------- */

	/**
	 * Scorte: per ogni offerta attiva o venduta, pezzi venduti in 30 giorni, al giorno, scorta e giorni rimasti.
	 */
	public static function scorte() {
		$st  = self::stato();
		$out = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$v      = $st['vendite'][ $sku ] ?? array();
			$vend   = (int) ( $v['amz'] ?? 0 ) + (int) ( $v['sito'] ?? 0 );
			$attiva = 'active' === strtolower( (string) $l['status'] );
			if ( ! $attiva && ! $vend ) {
				continue;
			}
			$fba    = 0 === stripos( (string) $l['channel'], 'AMAZON' );
			$scorta = $fba ? ( $st['fba'][ $sku ] ?? null ) : ( '' === trim( (string) $l['qty'] ) ? null : (int) $l['qty'] );
			$giorno = $vend / self::GIORNI;
			$out[]  = array(
				'sku'      => $sku,
				'titolo'   => $l['title'],
				'fba'      => $fba,
				'amz'      => (int) ( $v['amz'] ?? 0 ),
				'sito'     => (int) ( $v['sito'] ?? 0 ),
				'venduti'  => $vend,
				'giorno'   => $giorno,
				'scorta'   => $scorta,
				'giorni'   => null !== $scorta && $giorno > 0 ? (int) floor( $scorta / $giorno ) : null,
			);
		}
		usort(
			$out,
			fn( $a, $b ) => ( $a['giorni'] ?? PHP_INT_MAX ) <=> ( $b['giorni'] ?? PHP_INT_MAX ) ?: $b['venduti'] <=> $a['venduti']
		);
		return $out;
	}

	/*
	 * Costi di acquisto, SEMPRE SENZA IVA (come nella fattura del fornitore): l'IVA sugli acquisti
	 * si recupera, quindi il guadagno vero si calcola senza IVA su tutto.
	 *
	 * Ogni SKU ha un costo diretto ("12.50") oppure una composizione di articoli base
	 * ("2x T40x30 + 1x PINZA"): così kit e confezioni da più pezzi usano i costi dei singoli.
	 */

	/** Articoli base: codice => array( nome, costo senza IVA ). */
	public static function articoli() {
		return (array) get_option( 'ssfa_articoli', array() );
	}

	public static function salva_articoli( $righe ) {
		$old = self::articoli();
		$out = array();
		foreach ( (array) $righe as $r ) {
			$cod = strtoupper( preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) ( $r['codice'] ?? '' ) ) );
			if ( '' === $cod ) {
				continue;
			}
			$c           = trim( str_replace( ',', '.', (string) ( $r['costo'] ?? '' ) ) );
			$out[ $cod ] = array(
				'nome'  => sanitize_text_field( (string) ( $r['nome'] ?? '' ) ),
				'costo' => '' === $c ? null : round( max( 0, (float) $c ), 2 ),
			);
			// Peso (kg) e scatola (cm, LxPxH) per la spedizione: se la riga non li porta restano quelli salvati.
			if ( array_key_exists( 'peso', $r ) ) {
				$p                     = trim( str_replace( ',', '.', (string) $r['peso'] ) );
				$out[ $cod ]['peso']   = '' === $p ? null : round( max( 0, (float) $p ), 3 );
				$out[ $cod ]['box']    = preg_match( '/^\d+(\.\d+)?x\d+(\.\d+)?x\d+(\.\d+)?$/', strtolower( str_replace( array( ' ', ',' ), array( '', '.' ), (string) ( $r['box'] ?? '' ) ) ) ) ? strtolower( str_replace( array( ' ', ',' ), array( '', '.' ), (string) $r['box'] ) ) : '';
				$out[ $cod ]['stima']  = ! empty( $old[ $cod ]['stima'] ) && (string) ( $old[ $cod ]['peso'] ?? '' ) === (string) $out[ $cod ]['peso'] ? 1 : 0;
			} else {
				foreach ( array( 'peso', 'box', 'stima' ) as $k ) {
					if ( isset( $old[ $cod ][ $k ] ) ) {
						$out[ $cod ][ $k ] = $old[ $cod ][ $k ];
					}
				}
			}
		}
		ksort( $out, SORT_NATURAL );
		update_option( 'ssfa_articoli', $out, false );
	}

	/** Costo o composizione scritti per ogni SKU: sku => testo. */
	public static function costi() {
		return (array) get_option( 'ssfa_costi', array() );
	}

	public static function salva_costo( $sku, $testo ) {
		$c     = self::costi();
		$testo = trim( (string) $testo );
		if ( '' === $testo ) {
			unset( $c[ $sku ] );
		} else {
			$c[ $sku ] = $testo;
		}
		update_option( 'ssfa_costi', $c, false );
	}

	/** Legge "2x T40x30 + 1x PINZA" (anche "2 * T40x30, PINZA"). Restituisce codice => quantità. */
	public static function composizione( $testo ) {
		$out = array();
		foreach ( preg_split( '/\s*[+,;]\s*/', trim( (string) $testo ) ) as $p ) {
			if ( '' === $p ) {
				continue;
			}
			if ( preg_match( '/^(\d+)\s*[x×*]\s*(.+)$/iu', $p, $m ) ) {
				$q   = (int) $m[1];
				$cod = $m[2];
			} else {
				$q   = 1;
				$cod = $p;
			}
			$cod         = strtoupper( trim( $cod ) );
			$out[ $cod ] = ( $out[ $cod ] ?? 0 ) + $q;
		}
		return $out;
	}

	/**
	 * Costo senza IVA di un articolo singolo alla data di una vendita: dallo storico delle fatture di acquisto
	 * (prezzo dell'ultima fattura fino a quella data). Dopo l'ultima fattura, o senza data, vale il costo in Costi.
	 */
	public static function costo_articolo( $cod, $data = '' ) {
		static $art = null, $sto = null;
		$art = $art ?? self::articoli();
		$sto = $sto ?? (array) get_option( 'ssfa_articoli_storico', array() );
		$ora = isset( $art[ $cod ] ) && null !== $art[ $cod ]['costo'] ? (float) $art[ $cod ]['costo'] : null;
		$h   = $sto[ $cod ] ?? array();
		if ( '' === $data || ! $h || $data >= end( $h )[0] ) {
			return $ora;
		}
		$c = $h[0][1]; // vendite prima della prima fattura: primo prezzo conosciuto
		foreach ( $h as $x ) {
			if ( $x[0] > $data ) {
				break;
			}
			$c = $x[1];
		}
		return (float) $c;
	}

	/**
	 * Costo senza IVA di uno SKU: array( costo|null, testo, codici mancanti ).
	 * Con $data (Y-m-d) gli articoli singoli usano il costo valido in quel giorno.
	 */
	public static function costo_di( $sku, $data = '' ) {
		$t = trim( (string) ( self::costi()[ $sku ] ?? '' ) );
		if ( '' === $t ) {
			return array( null, '', array() );
		}
		$num = str_replace( ',', '.', $t );
		if ( is_numeric( $num ) ) {
			return array( (float) $num, $t, array() );
		}
		$art      = self::articoli();
		$tot      = 0.0;
		$mancanti = array();
		foreach ( self::composizione( $t ) as $cod => $q ) {
			$c = isset( $art[ $cod ] ) ? self::costo_articolo( $cod, $data ) : null;
			if ( null === $c ) {
				$mancanti[] = $cod;
				continue;
			}
			$tot += $q * $c;
		}
		return array( $mancanti ? null : $tot, $t, $mancanti );
	}

	/** Composizione proposta per gli SKU senza costo (dal profilo del negozio, filtro ssfa_composizione_proposta). */
	public static function proponi_composizioni() {
		$c     = self::costi();
		$art   = self::articoli();
		$nuove = 0;
		foreach ( self::attive() as $sku => $l ) {
			if ( isset( $c[ $sku ] ) ) {
				continue;
			}
			$prop = (array) apply_filters( 'ssfa_composizione_proposta', array(), $l['title'], $sku );
			if ( ! $prop ) {
				continue;
			}
			$parti = array();
			foreach ( $prop as $cod => $x ) {
				$cod = strtoupper( $cod );
				if ( ! isset( $art[ $cod ] ) ) {
					$art[ $cod ] = array(
						'nome'  => (string) ( $x['nome'] ?? $cod ),
						'costo' => null,
					);
				}
				$parti[] = (int) ( $x['q'] ?? 1 ) . 'x ' . $cod;
			}
			$c[ $sku ] = implode( ' + ', $parti );
			++$nuove;
		}
		ksort( $art, SORT_NATURAL );
		update_option( 'ssfa_articoli', $art, false );
		update_option( 'ssfa_costi', $c, false );
		return $nuove;
	}

	/**
	 * Guadagno per canale, tutto SENZA IVA:
	 * ricavo Amazon = prezzo / (1 + IVA) − commissioni; ricavo sito = prezzo / (1 + IVA) − costo pagamenti.
	 * Utile = ricavo − costo di acquisto − spedizione e imballaggio. «pari» = prezzo sito (IVA inclusa) con lo stesso utile di Amazon.
	 */
	public static function guadagni() {
		$st  = self::stato();
		$s   = ssfa_settings();
		$pct = (float) $s['site_fee_pct'] / 100;
		$iva = 1 + (float) $s['iva_pct'] / 100;
		$out = array();
		foreach ( self::attive() as $sku => $l ) {
			if ( ! isset( $st['commissioni'][ $sku ] ) ) {
				continue;
			}
			$pid        = wc_get_product_id_by_sku( $sku );
			$p          = $pid ? wc_get_product( $pid ) : null;
			$sito       = $p && '' !== $p->get_price() ? (float) $p->get_price() : null;
			$netto      = (float) $l['price'] / $iva - $st['commissioni'][ $sku ];
			$netto_sito = null === $sito ? null : $sito / $iva - $sito * $pct;
			list( $costo, $testo, $mancanti ) = self::costo_di( $sku );
			$fba = 0 === stripos( (string) $l['channel'], 'AMAZON' );
			// Spedizione e imballaggio: già dentro la composizione se contiene articoli SPED…/IMB…, altrimenti valori medi.
			$codici   = array_keys( self::composizione( is_numeric( str_replace( ',', '.', $testo ) ) ? '' : $testo ) );
			$ha_sped  = (bool) array_filter( $codici, fn( $c ) => 0 === strpos( $c, 'SPED' ) );
			$ha_imb   = (bool) array_filter( $codici, fn( $c ) => 0 === strpos( $c, 'IMB' ) );
			$incluso  = $ha_sped && $ha_imb;
			$sped     = ( $ha_sped ? 0.0 : (float) $s['sped_pacco'] ) + ( $ha_imb ? 0.0 : (float) $s['imb_pacco'] );
			// Spedizione + imballo propri del prodotto (es. articoli grandi), impostati nella finestra del costo.
			$propria = ( (array) get_option( 'ssfa_sped_sku', array() ) )[ $sku ] ?? null;
			if ( is_numeric( $propria ) ) {
				$sped    = (float) $propria;
				$incluso = false;
			}
			$log_amz  = $fba ? ssfa_invio_fba( $sku, $l['title'] ) : $sped;
			$log_sito = $sped;
			$v        = $st['vendite'][ $sku ] ?? array();
			$utile_a  = null === $costo ? null : $netto - $costo - $log_amz;
			$utile_s  = null === $costo || null === $netto_sito ? null : $netto_sito - $costo - $log_sito;
			$out[]    = array(
				'sku'         => $sku,
				'asin'        => $l['asin'],
				'titolo'      => $l['title'],
				'fba'         => $fba,
				'prezzo_amz'  => (float) $l['price'],
				'commissioni' => $st['commissioni'][ $sku ],
				'netto_amz'   => $netto,
				'prezzo_sito' => $sito,
				'netto_sito'  => $netto_sito,
				'log_amz'     => $log_amz,
				'log_sito'    => $log_sito,
				'log_incluso' => $incluso,
				// Prezzo sito (IVA inclusa) che lascia lo stesso utile di Amazon.
				'pari'        => ( 1 / $iva - $pct ) > 0 ? ( $netto - $log_amz + $log_sito ) / ( 1 / $iva - $pct ) : null,
				'costo'       => $costo,
				'costo_testo' => $testo,
				'mancanti'    => $mancanti,
				'utile_amz'   => $utile_a,
				'utile_sito'  => $utile_s,
				'margine_amz' => null === $utile_a || $l['price'] <= 0 ? null : $utile_a / ( (float) $l['price'] / $iva ) * 100,
				'utile_30'    => null === $costo ? null : (int) ( $v['amz'] ?? 0 ) * $utile_a + ( null === $utile_s ? 0 : (int) ( $v['sito'] ?? 0 ) * $utile_s ),
			);
		}
		usort( $out, fn( $a, $b ) => ( $b['utile_30'] ?? -INF ) <=> ( $a['utile_30'] ?? -INF ) ?: strcmp( $a['sku'], $b['sku'] ) );
		return $out;
	}

	/* ---------- Nuovo prezzo Amazon: da prezzo o da margine % ---------- */

	/** Commissioni Amazon stimate per uno SKU a un certo prezzo (IVA inclusa). */
	public static function commissione_a( $sku, $prezzo, $fba ) {
		$s = ssfa_settings();
		$r = SSFA_API::request(
			'POST',
			'/products/fees/v0/listings/' . rawurlencode( $sku ) . '/feesEstimate',
			array(),
			array(
				'FeesEstimateRequest' => array(
					'MarketplaceId'       => $s['marketplace_id'],
					'IsAmazonFulfilled'   => $fba,
					'Identifier'          => 'ssfa-' . md5( $sku . $prezzo ),
					'PriceToEstimateFees' => array(
						'ListingPrice' => array(
							'CurrencyCode' => 'EUR',
							'Amount'       => round( $prezzo, 2 ),
						),
					),
				),
			)
		);
		$res = is_wp_error( $r ) ? array() : ( $r['body']['payload']['FeesEstimateResult'] ?? array() );
		if ( 'Success' !== ( $res['Status'] ?? '' ) ) {
			return new WP_Error( 'ssfa_comm', 'Commissioni non calcolabili: ' . SSFA_API::error_text( $r ) );
		}
		return (float) ( $res['FeesEstimate']['TotalFeesEstimate']['Amount'] ?? 0 );
	}

	/**
	 * Simula un nuovo prezzo Amazon. $richiesta = "46,90" (prezzo IVA inclusa) oppure "45%" (margine voluto).
	 * Per il margine cerca il prezzo con le commissioni vere di Amazon (poche chiamate, metodo delle secanti).
	 *
	 * @return array|WP_Error prezzo, commissioni, utile, margine
	 */
	public static function simula_prezzo( $sku, $richiesta ) {
		$g = null;
		foreach ( self::guadagni() as $r ) {
			if ( $r['sku'] === $sku ) {
				$g = $r;
			}
		}
		if ( ! $g ) {
			return new WP_Error( 'ssfa_prezzo', 'Prodotto non trovato tra le offerte attive con commissioni (esegui prima i controlli).' );
		}
		$s     = ssfa_settings();
		$iva   = 1 + (float) $s['iva_pct'] / 100;
		$costo = (float) $g['costo'];
		$log   = (float) $g['log_amz'];
		$calc  = function ( $p ) use ( $sku, $g, $iva, $costo, $log ) {
			$c = self::commissione_a( $sku, $p, $g['fba'] );
			if ( is_wp_error( $c ) ) {
				return $c;
			}
			$utile = $p / $iva - $c - $costo - $log;
			return array(
				'prezzo'      => round( $p, 2 ),
				'commissioni' => $c,
				'utile'       => null === $g['costo'] ? null : $utile,
				'margine'     => null === $g['costo'] ? null : $utile / ( $p / $iva ) * 100,
			);
		};
		$richiesta = trim( str_replace( ',', '.', (string) $richiesta ) );
		if ( '%' === substr( $richiesta, -1 ) ) {
			if ( null === $g['costo'] ) {
				return new WP_Error( 'ssfa_prezzo', 'Per calcolare il prezzo da un margine scrivi prima il costo del prodotto.' );
			}
			$m = (float) rtrim( $richiesta, '%' ) / 100;
			if ( $m <= -1 || $m >= 0.9 ) {
				return new WP_Error( 'ssfa_prezzo', 'Margine non valido (usa un valore tra 0% e 89%).' );
			}
			// Cerca P tale che utile(P) = m × P / IVA.
			$scarto = function ( $x ) use ( $m, $iva ) {
				return $x['utile'] - $m * $x['prezzo'] / $iva;
			};
			$p0 = $g['prezzo_amz'];
			$a  = $calc( $p0 );
			if ( is_wp_error( $a ) ) {
				return $a;
			}
			$p1 = $p0 * 1.15;
			for ( $i = 0; $i < 5; $i++ ) {
				usleep( 1100000 ); // limite Amazon: 1 richiesta al secondo
				$b = $calc( $p1 );
				if ( is_wp_error( $b ) ) {
					return $b;
				}
				$fa = $scarto( $a );
				$fb = $scarto( $b );
				if ( abs( $fb ) < 0.01 || abs( $fb - $fa ) < 1e-9 ) {
					break;
				}
				$p2 = $p1 - $fb * ( $p1 - $p0 ) / ( $fb - $fa );
				$p0 = $p1;
				$a  = $b;
				$p1 = max( 0.5, $p2 );
			}
			// Arrotonda al centesimo superiore e ricalcola con le commissioni esatte.
			usleep( 1100000 );
			return $calc( ceil( $b['prezzo'] * 100 - 0.0001 ) / 100 );
		}
		$p = (float) $richiesta;
		if ( $p <= 0 ) {
			return new WP_Error( 'ssfa_prezzo', 'Scrivi un prezzo (es. 46,90) oppure un margine (es. 45%).' );
		}
		return $calc( $p );
	}

	/** Applica il nuovo prezzo su Amazon (e sul sito, se per quel prodotto comanda Amazon). */
	public static function applica_prezzo( $sku, $prezzo ) {
		$prezzo = round( (float) $prezzo, 2 );
		$l      = get_option( 'ssfa_listings', array() );
		if ( empty( $l[ $sku ] ) || $prezzo <= 0 ) {
			return new WP_Error( 'ssfa_prezzo', 'Prezzo o SKU non valido.' );
		}
		$tipo = $l[ $sku ]['product_type'] ?? '';
		if ( ! $tipo ) {
			$tipo = SSFA_Sync::fetch_product_type( $sku );
			if ( is_wp_error( $tipo ) ) {
				return $tipo;
			}
		}
		$prima = $l[ $sku ]['price'];
		$r     = SSFA_API::patch_price( $sku, $tipo, $prezzo );
		if ( is_wp_error( $r ) || 200 !== $r['code'] || 'ACCEPTED' !== ( $r['body']['status'] ?? '' ) ) {
			return new WP_Error( 'ssfa_prezzo', 'Amazon non ha accettato il prezzo: ' . SSFA_API::error_text( $r ) );
		}
		$l[ $sku ]['price']        = $prezzo;
		$l[ $sku ]['product_type'] = $tipo;
		update_option( 'ssfa_listings', $l, false );
		// Commissioni al nuovo prezzo, per vedere subito utile e margine giusti.
		$c = self::commissione_a( $sku, $prezzo, 0 === stripos( (string) $l[ $sku ]['channel'], 'AMAZON' ) );
		if ( ! is_wp_error( $c ) ) {
			$st                        = self::stato();
			$st['commissioni'][ $sku ] = $c;
			self::salva( $st );
		}
		$sito = '';
		$pid  = wc_get_product_id_by_sku( $sku );
		$p    = $pid ? wc_get_product( $pid ) : null;
		if ( $p && 'amazon' === SSFA_Sync::mode_for( $p ) && ! $p->get_meta( '_ssfa_prezzo_fisso' ) ) {
			$nuovo = round( $prezzo * ( 1 + (float) ssfa_settings()['markup'] / 100 ), 2 );
			$p->set_regular_price( (string) $nuovo );
			$p->save();
			$sito = ' Sul sito: ' . number_format_i18n( $nuovo, 2 ) . ' €.';
		}
		SSFA_Sync::log(
			array(
				'sku'    => $sku,
				'pid'    => (int) $pid,
				'dir'    => 'Prezzo a mano → Amazon',
				'old'    => $prima,
				'new'    => $prezzo,
				'result' => 'Inviato ad Amazon.' . $sito,
			)
		);
		return 'Prezzo ' . number_format_i18n( $prezzo, 2 ) . ' € inviato ad Amazon (visibile in pochi minuti).' . $sito;
	}

	/* ---------- Nuovo prezzo sito: da prezzo o da margine % ---------- */

	/**
	 * Simula un nuovo prezzo sul sito. $richiesta = "49,90" (IVA inclusa) oppure "45%" (margine voluto).
	 * Utile = prezzo / IVA − costo pagamenti − costo − spedizione e imballo; nessuna chiamata ad Amazon.
	 *
	 * @return array|WP_Error prezzo, utile, margine
	 */
	public static function simula_prezzo_sito( $sku, $richiesta ) {
		$g = null;
		foreach ( self::guadagni() as $r ) {
			if ( $r['sku'] === $sku ) {
				$g = $r;
			}
		}
		if ( ! $g || ! wc_get_product_id_by_sku( $sku ) ) {
			return new WP_Error( 'ssfa_prezzo', 'Prodotto non trovato sul sito.' );
		}
		$s     = ssfa_settings();
		$iva   = 1 + (float) $s['iva_pct'] / 100;
		$pct   = (float) $s['site_fee_pct'] / 100;
		$costo = (float) $g['costo'];
		$log   = (float) $g['log_sito'];
		$calc  = function ( $p ) use ( $g, $iva, $pct, $costo, $log ) {
			$utile = $p / $iva - $p * $pct - $costo - $log;
			return array(
				'prezzo'  => round( $p, 2 ),
				'utile'   => null === $g['costo'] ? null : $utile,
				'margine' => null === $g['costo'] ? null : $utile / ( $p / $iva ) * 100,
			);
		};
		$richiesta = trim( str_replace( ',', '.', (string) $richiesta ) );
		if ( '%' === substr( $richiesta, -1 ) ) {
			if ( null === $g['costo'] ) {
				return new WP_Error( 'ssfa_prezzo', 'Per calcolare il prezzo da un margine scrivi prima il costo del prodotto.' );
			}
			$m   = (float) rtrim( $richiesta, '%' ) / 100;
			$den = ( 1 - $m ) / $iva - $pct;
			if ( $m >= 0.9 || $den <= 0 ) {
				return new WP_Error( 'ssfa_prezzo', 'Margine non valido (usa un valore tra 0% e 89%).' );
			}
			// utile = m × P / IVA  →  P = (costo + spedizione) / ((1 − m) / IVA − costo pagamenti).
			return $calc( ceil( ( $costo + $log ) / $den * 100 - 0.0001 ) / 100 );
		}
		$p = (float) $richiesta;
		if ( $p <= 0 ) {
			return new WP_Error( 'ssfa_prezzo', 'Scrivi un prezzo (es. 49,90) oppure un margine (es. 45%).' );
		}
		return $calc( $p );
	}

	/**
	 * Mette il nuovo prezzo sul sito. Se per quel prodotto comanda Amazon, il prezzo viene
	 * «fissato a mano» così la sincronizzazione non lo sovrascrive (scorte e ordini continuano).
	 */
	public static function applica_prezzo_sito( $sku, $prezzo ) {
		$prezzo = round( (float) $prezzo, 2 );
		$pid    = wc_get_product_id_by_sku( $sku );
		$p      = $pid ? wc_get_product( $pid ) : null;
		if ( ! $p || $prezzo <= 0 ) {
			return new WP_Error( 'ssfa_prezzo', 'Prezzo o prodotto non valido.' );
		}
		$prima = $p->get_regular_price();
		$p->set_regular_price( (string) $prezzo );
		$nota = '';
		if ( 'amazon' === SSFA_Sync::mode_for( $p ) ) {
			$p->update_meta_data( '_ssfa_prezzo_fisso', 1 );
			$nota = ' Fissato a mano: Amazon non lo cambierà più (si toglie nella scheda prodotto).';
		} elseif ( 'site' === SSFA_Sync::mode_for( $p ) ) {
			$nota = ' Comanda il sito: alla prossima sincronizzazione andrà anche su Amazon.';
		}
		$p->save();
		if ( $p->is_on_sale() ) {
			$nota .= ' Attenzione: il prodotto è in offerta a ' . number_format_i18n( (float) $p->get_sale_price(), 2 ) . ' €, i clienti vedono quel prezzo.';
		}
		SSFA_Sync::log(
			array(
				'sku'    => $sku,
				'pid'    => (int) $pid,
				'dir'    => 'Prezzo a mano → sito',
				'old'    => '' === $prima ? null : (float) $prima,
				'new'    => $prezzo,
				'result' => 'Salvato sul sito.' . $nota,
			)
		);
		return 'Prezzo sito ' . number_format_i18n( $prezzo, 2 ) . ' € salvato.' . $nota;
	}

	/** Prodotto in perdita su Amazon (con prezzo di acquisto inserito). */
	private static function in_perdita() {
		return array_filter( self::guadagni(), fn( $g ) => null !== $g['utile_amz'] && $g['utile_amz'] < 0 );
	}

	/* ---------- Avvisi ed email ---------- */

	/**
	 * Prodotti "tuoi": offerte attive collegate a un prodotto del sito (SKU uguale).
	 * Buy Box ed errori delle schede si segnalano solo per questi: sugli articoli che rivendi
	 * soltanto su Amazon è normale avere altri venditori. Filtro: ssfa_monitorati.
	 */
	public static function monitorati() {
		static $out = null;
		if ( null === $out ) {
			$out = array( 'sku' => array(), 'asin' => array() );
			foreach ( self::attive() as $sku => $l ) {
				if ( wc_get_product_id_by_sku( $sku ) ) {
					$out['sku'][ $sku ]       = true;
					$out['asin'][ $l['asin'] ] = true;
				}
			}
			$out = apply_filters( 'ssfa_monitorati', $out );
		}
		return $out;
	}

	/** SKU segnati "fuori produzione": esclusi da esauriti e scorte. */
	public static function eol() {
		return array_map( 'strval', (array) get_option( 'ssfa_eol', array() ) );
	}

	public static function segna_eol( $sku, $si = true ) {
		$l = array_diff( self::eol(), array( $sku ) );
		if ( $si ) {
			$l[] = $sku;
		}
		update_option( 'ssfa_eol', array_values( $l ), false );
	}

	/** Avvisi attuali: chiave => testo. */
	public static function avvisi() {
		$s      = ssfa_settings();
		$st     = self::stato();
		$out    = array();
		$asin_di = array();
		$titoli  = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$asin_di[ $sku ]     = $l['asin'];
			$titoli[ $l['asin'] ] = $l['title'];
		}
		$voce = fn( $tipo, $sku, $asin, $titolo, $dett, $extra = array() ) => array(
			'tipo'      => $tipo,
			'sku'       => $sku,
			'asin'      => $asin,
			'titolo'    => $titolo,
			'dettaglio' => $dett,
			'testo'     => $titolo . ' (' . ( $sku ? $sku : $asin ) . '): ' . $dett,
		) + $extra;
		$eol = array_flip( self::eol() );
		foreach ( self::scorte() as $r ) {
			if ( isset( $eol[ $r['sku'] ] ) ) {
				continue; // fuori produzione: niente avvisi di scorta
			}
			$ex = array(
				'scorta' => $r['scorta'],
				'fba'    => $r['fba'],
			);
			if ( null !== $r['scorta'] && 0 === $r['scorta'] && $r['venduti'] > 0 ) {
				$out[ 'esaurito:' . $r['sku'] ] = $voce( 'esaurito', $r['sku'], $asin_di[ $r['sku'] ] ?? '', $r['titolo'], sprintf( 'esaurito, venduti %d pezzi in 30 giorni.', $r['venduti'] ), $ex );
			} elseif ( null !== $r['giorni'] && $r['giorni'] < (int) $s['alert_days'] ) {
				$out[ 'scorta:' . $r['sku'] ] = $voce( 'scorta', $r['sku'], $asin_di[ $r['sku'] ] ?? '', $r['titolo'], sprintf( '%d pezzi, finisce tra circa %d giorni (%s al giorno).', $r['scorta'], $r['giorni'], number_format_i18n( $r['giorno'], 1 ) ), $ex );
			}
		}
		foreach ( self::in_perdita() as $g ) {
			$out[ 'perdita:' . $g['sku'] ] = $voce( 'perdita', $g['sku'], $asin_di[ $g['sku'] ] ?? '', $g['titolo'], sprintf( 'venduto a %s € (IVA incl.) ti restano %s € dopo IVA, commissioni, acquisto e spedizione.', number_format_i18n( $g['prezzo_amz'], 2 ), number_format_i18n( $g['utile_amz'], 2 ) ) );
		}
		$mon = self::monitorati();
		foreach ( $st['offerte'] as $asin => $o ) {
			if ( empty( $mon['asin'][ $asin ] ) ) {
				continue;
			}
			$sku = (string) array_search( $asin, $asin_di, true );
			if ( 'altro' === $o['bb'] ) {
				$out[ 'bb:' . $asin ] = $voce( 'bb', $sku, $asin, $titoli[ $asin ] ?? '', sprintf( 'la Buy Box la vince un altro venditore a %s €.', number_format_i18n( (float) $o['bb_prezzo'], 2 ) ) );
			} elseif ( $o['altri'] > 0 ) {
				$out[ 'venditori:' . $asin ] = $voce( 'venditori', $sku, $asin, $titoli[ $asin ] ?? '', sprintf( '%d altre offerte, la più bassa %s €.', $o['altri'], number_format_i18n( (float) $o['min_altri'], 2 ) ) );
			}
		}
		foreach ( $st['problemi'] as $sku => $pr ) {
			if ( empty( $mon['sku'][ $sku ] ) ) {
				continue;
			}
			$out[ 'err:' . $sku . ':' . md5( implode( '|', $pr['errori'] ) ) ] = $voce( 'err', $sku, $asin_di[ $sku ] ?? '', $pr['titolo'], implode( ' / ', $pr['errori'] ) );
		}
		return $out;
	}

	/** Invia un'email se ci sono avvisi nuovi rispetto all'ultimo invio. Restituisce quanti nuovi. */
	private static function invia_email( $avvisi ) {
		$s     = ssfa_settings();
		$prima = self::stato()['avvisati'];
		$nuovi = array_diff_key( $avvisi, array_flip( $prima ) );
		self::salva( array( 'avvisati' => array_keys( $avvisi ) ) );
		if ( ! $nuovi || empty( $s['alerts_on'] ) || ! ssfa_email_lista( $s['alert_email'] ) ) {
			return 0;
		}
		self::manda( $avvisi, $nuovi, sprintf( '[%s] Amazon: %d novità', get_bloginfo( 'name' ), count( $nuovi ) ) );
		return count( $nuovi );
	}

	/** Rimanda adesso il riepilogo di tutti gli avvisi aperti dell'ultimo controllo. */
	public static function invia_riepilogo() {
		$avvisi = (array) ( self::stato()['avvisi'] ?? array() );
		return $avvisi ? self::manda( $avvisi, array(), sprintf( '[%s] Amazon: riepilogo controlli (%d avvisi)', get_bloginfo( 'name' ), count( $avvisi ) ) ) : false;
	}

	private static function manda( $avvisi, $nuovi, $oggetto ) {
		$s = ssfa_settings();
		return wp_mail(
			array_map( 'trim', explode( ',', ssfa_email_lista( $s['alert_email'] ) ) ),
			$oggetto,
			self::email_html( $avvisi, $nuovi ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}

	/**
	 * Email leggibile (anche da inoltrare): divisa tra prodotti spediti da te, dove la quantità
	 * si cambia subito, e prodotti in logistica Amazon (FBA), che vanno riforniti con un invio.
	 */
	public static function email_html( $avvisi, $nuovi = array() ) {
		$canale = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$canale[ $sku ] = 0 === stripos( (string) $l['channel'], 'AMAZON' );
		}
		$gruppi = array(
			'esaurito'  => array( 'Esauriti', '#b42318' ),
			'scorta'    => array( 'Scorta bassa', '#b54708' ),
			'perdita'   => array( 'In perdita', '#b42318' ),
			'bb'        => array( 'Buy Box persa', '#6941c6' ),
			'venditori' => array( 'Altri venditori sulla tua offerta', '#475467' ),
			'err'       => array( 'Schede con errori', '#b42318' ),
		);
		$sezioni = array(
			'diretti' => array( 'Spedizione diretta (spedisci tu)', 'La quantità si può correggere subito da Seller Central o dal sito.', array() ),
			'fba'     => array( 'Logistica Amazon (FBA)', 'Per esauriti e scorte basse serve preparare un invio ai magazzini Amazon.', array() ),
		);
		foreach ( $avvisi as $k => $a ) {
			$fba = isset( $a['fba'] ) ? (bool) $a['fba'] : ! empty( $canale[ $a['sku'] ?? '' ] );
			$sezioni[ $fba ? 'fba' : 'diretti' ][2][ $a['tipo'] ][ $k ] = $a;
		}
		$e    = fn( $t ) => esc_html( (string) $t );
		$link = fn( $sku ) => 'https://sellercentral.amazon.it/myinventory/inventory?fulfilledBy=all&page=1&pageSize=25&searchField=all&searchTerm=' . rawurlencode( (string) $sku );
		$td   = 'padding:8px 10px;border-bottom:1px solid #eaecf0;vertical-align:top;font-size:14px;';

		$h  = '<div style="font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#101828;max-width:760px;margin:0 auto;">';
		$h .= '<h2 style="margin:0 0 4px;font-size:20px;">Controlli Amazon · ' . $e( get_bloginfo( 'name' ) ) . '</h2>';
		$h .= '<p style="margin:0 0 16px;color:#475467;font-size:14px;">' . $e( wp_date( 'l j F Y, H:i' ) ) . ' — ' . count( $avvisi ) . ' avvisi aperti' . ( $nuovi ? ', <b>' . count( $nuovi ) . ' nuovi</b>' : '' ) . '</p>';

		// Riepilogo in cima: quanti per sezione e tipo.
		$h .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;margin-bottom:20px;">';
		foreach ( $sezioni as $sez ) {
			$pezzi = array();
			foreach ( $gruppi as $tipo => $g ) {
				if ( ! empty( $sez[2][ $tipo ] ) ) {
					$pezzi[] = '<span style="color:' . $g[1] . ';font-weight:600;">' . count( $sez[2][ $tipo ] ) . '</span> ' . $e( mb_strtolower( $g[0] ) );
				}
			}
			$h .= '<tr><td style="' . $td . 'font-weight:600;width:40%;">' . $e( $sez[0] ) . '</td><td style="' . $td . '">' . ( $pezzi ? implode( ' · ', $pezzi ) : '<span style="color:#067647;">tutto ok</span>' ) . '</td></tr>';
		}
		$h .= '</table>';

		foreach ( $sezioni as $sez ) {
			if ( ! $sez[2] ) {
				continue;
			}
			$h .= '<h3 style="margin:24px 0 2px;font-size:18px;border-bottom:2px solid #101828;padding-bottom:4px;">' . $e( $sez[0] ) . '</h3>';
			$h .= '<p style="margin:0 0 10px;color:#475467;font-size:13px;">' . $e( $sez[1] ) . '</p>';
			foreach ( $gruppi as $tipo => $g ) {
				if ( empty( $sez[2][ $tipo ] ) ) {
					continue;
				}
				$righe = $sez[2][ $tipo ];
				if ( 'err' === $tipo ) { // stesso errore su più schede: il messaggio una volta sola
					uasort( $righe, fn( $x, $y ) => strcmp( $x['dettaglio'], $y['dettaglio'] ) );
				}
				$h .= '<h4 style="margin:16px 0 6px;font-size:15px;color:' . $g[1] . ';">' . $e( $g[0] ) . ' (' . count( $righe ) . ')</h4>';
				$h .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;">';
				$ultimo = null;
				foreach ( $righe as $k => $a ) {
					if ( 'err' === $tipo && $a['dettaglio'] !== $ultimo ) {
						$ultimo = $a['dettaglio'];
						$h     .= '<tr><td colspan="2" style="' . $td . 'background:#fef3f2;color:#912018;">' . $e( $a['dettaglio'] ) . '</td></tr>';
					}
					$nuovo = isset( $nuovi[ $k ] ) ? ' <span style="background:#d92d20;color:#fff;border-radius:4px;padding:1px 6px;font-size:11px;font-weight:600;">NUOVO</span>' : '';
					$cod   = $a['sku'] ? '<a href="' . esc_url( $link( $a['sku'] ) ) . '" style="color:#175cd3;">' . $e( $a['sku'] ) . '</a>' : $e( $a['asin'] );
					$h    .= '<tr><td' . ( 'err' === $tipo ? ' colspan="2"' : '' ) . ' style="' . $td . '">' . $e( mb_strimwidth( (string) $a['titolo'], 0, 95, '…' ) ) . $nuovo . '<br><span style="font-size:12px;color:#667085;">' . $cod . '</span></td>';
					$h    .= 'err' === $tipo ? '</tr>' : '<td style="' . $td . 'width:38%;">' . $e( $a['dettaglio'] ) . '</td></tr>';
				}
				$h .= '</table>';
			}
		}
		$h .= '<p style="margin:24px 0 0;font-size:13px;color:#667085;">Dettagli e correzioni: <a href="' . esc_url( admin_url( 'admin.php?page=seller-sync-for-amazon&tab=controlli' ) ) . '" style="color:#175cd3;">pagina Controlli del plugin</a>.</p></div>';
		return $h;
	}
}
