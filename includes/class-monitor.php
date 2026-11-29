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
				foreach ( (array) ( $it['issues'] ?? array() ) as $is ) {
					if ( 'ERROR' === ( $is['severity'] ?? '' ) ) {
						$errori[] = mb_substr( wp_strip_all_tags( (string) ( $is['message'] ?? '' ) ), 0, 220 );
					}
				}
				$l = $elenco[ $it['sku'] ] ?? null;
				if ( $errori && $l && 'active' === strtolower( (string) $l['status'] ) ) {
					$out[ $it['sku'] ] = array(
						'titolo' => $it['summaries'][0]['itemName'] ?? '',
						'stato'  => implode( ', ', (array) ( $it['summaries'][0]['status'] ?? array() ) ),
						'errori' => array_slice( array_unique( $errori ), 0, 3 ),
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

	/**
	 * Guadagno per canale: netto Amazon (prezzo - commissioni) e netto sito (prezzo - costo pagamenti),
	 * più il prezzo sito che darebbe lo stesso guadagno di Amazon.
	 */
	public static function guadagni() {
		$st  = self::stato();
		$pct = (float) ssfa_settings()['site_fee_pct'] / 100;
		$out = array();
		foreach ( self::attive() as $sku => $l ) {
			if ( ! isset( $st['commissioni'][ $sku ] ) ) {
				continue;
			}
			$pid   = wc_get_product_id_by_sku( $sku );
			$p     = $pid ? wc_get_product( $pid ) : null;
			$sito  = $p && '' !== $p->get_price() ? (float) $p->get_price() : null;
			$netto = (float) $l['price'] - $st['commissioni'][ $sku ];
			$out[] = array(
				'sku'         => $sku,
				'titolo'      => $l['title'],
				'prezzo_amz'  => (float) $l['price'],
				'commissioni' => $st['commissioni'][ $sku ],
				'netto_amz'   => $netto,
				'prezzo_sito' => $sito,
				'netto_sito'  => null === $sito ? null : $sito * ( 1 - $pct ),
				'pari'        => $pct < 1 ? $netto / ( 1 - $pct ) : null,
			);
		}
		usort( $out, fn( $a, $b ) => ( $b['netto_sito'] ?? 0 ) - $b['netto_amz'] <=> ( $a['netto_sito'] ?? 0 ) - $a['netto_amz'] );
		return $out;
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

	/** Avvisi attuali: chiave => testo. */
	public static function avvisi() {
		$s   = ssfa_settings();
		$st  = self::stato();
		$out = array();
		foreach ( self::scorte() as $r ) {
			if ( null !== $r['scorta'] && 0 === $r['scorta'] && $r['venduti'] > 0 ) {
				$out[ 'esaurito:' . $r['sku'] ] = sprintf( 'ESAURITO: %s (%s), venduti %d pezzi in 30 giorni.', $r['titolo'], $r['sku'], $r['venduti'] );
			} elseif ( null !== $r['giorni'] && $r['giorni'] < (int) $s['alert_days'] ) {
				$out[ 'scorta:' . $r['sku'] ] = sprintf( 'Scorta bassa: %s (%s), %d pezzi, finisce tra circa %d giorni.', $r['titolo'], $r['sku'], $r['scorta'], $r['giorni'] );
			}
		}
		$titoli = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $l ) {
			$titoli[ $l['asin'] ] = $l['title'];
		}
		$mon = self::monitorati();
		foreach ( $st['offerte'] as $asin => $o ) {
			if ( empty( $mon['asin'][ $asin ] ) ) {
				continue;
			}
			if ( 'altro' === $o['bb'] ) {
				$out[ 'bb:' . $asin ] = sprintf( 'Buy Box persa: %s (%s), la vince un altro venditore a %s €.', $titoli[ $asin ] ?? '', $asin, number_format_i18n( (float) $o['bb_prezzo'], 2 ) );
			} elseif ( $o['altri'] > 0 ) {
				$out[ 'venditori:' . $asin ] = sprintf( 'Altri venditori sul tuo prodotto: %s (%s), %d offerte, la più bassa %s €.', $titoli[ $asin ] ?? '', $asin, $o['altri'], number_format_i18n( (float) $o['min_altri'], 2 ) );
			}
		}
		foreach ( $st['problemi'] as $sku => $pr ) {
			if ( empty( $mon['sku'][ $sku ] ) ) {
				continue;
			}
			$out[ 'err:' . $sku . ':' . md5( implode( '|', $pr['errori'] ) ) ] = sprintf( 'Problema scheda: %s (%s): %s', $pr['titolo'], $sku, implode( ' / ', $pr['errori'] ) );
		}
		return $out;
	}

	/** Invia un'email se ci sono avvisi nuovi rispetto all'ultimo invio. Restituisce quanti nuovi. */
	private static function invia_email( $avvisi ) {
		$s     = ssfa_settings();
		$prima = self::stato()['avvisati'];
		$nuovi = array_diff_key( $avvisi, array_flip( $prima ) );
		self::salva( array( 'avvisati' => array_keys( $avvisi ) ) );
		if ( ! $nuovi || empty( $s['alerts_on'] ) || ! is_email( $s['alert_email'] ) ) {
			return 0;
		}
		$testo  = "Novità dai controlli Amazon di " . get_bloginfo( 'name' ) . ":\n\n• " . implode( "\n• ", $nuovi ) . "\n";
		$altri  = array_diff_key( $avvisi, $nuovi );
		if ( $altri ) {
			$testo .= "\nGià segnalati e ancora aperti:\n• " . implode( "\n• ", $altri ) . "\n";
		}
		$testo .= "\nDettagli: " . admin_url( 'admin.php?page=seller-sync-for-amazon&tab=controlli' ) . "\n";
		wp_mail( $s['alert_email'], sprintf( '[%s] Amazon: %d novità', get_bloginfo( 'name' ), count( $nuovi ) ), $testo );
		return count( $nuovi );
	}
}
