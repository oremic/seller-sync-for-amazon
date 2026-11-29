<?php
/**
 * Flusso: report Amazon -> elenco offerte -> piano prezzi -> applicazione.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Sync {

	const LOG_MAX = 300;

	/* ---------- Pianificazione ---------- */

	public static function reschedule() {
		wp_clear_scheduled_hook( 'ssfa_cron_start' );
		$s = ssfa_settings();
		if ( in_array( $s['interval'], array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
			wp_schedule_event( time() + 600, $s['interval'], 'ssfa_cron_start' );
		}
	}

	public static function state() {
		return wp_parse_args(
			get_option( 'ssfa_state', array() ),
			array(
				'status'   => 'idle',
				'report'   => '',
				'started'  => '',
				'finished' => '',
				'message'  => '',
			)
		);
	}

	private static function set_state( $data ) {
		update_option( 'ssfa_state', array_merge( self::state(), $data ), false );
	}

	/* ---------- Report Amazon ---------- */

	/** Chiede il report ad Amazon e avvia il controllo ogni 5 minuti. */
	public static function start_report() {
		$st = self::state();
		if ( 'waiting' === $st['status'] && strtotime( $st['started'] ) > time() - 2 * HOUR_IN_SECONDS ) {
			return true; // un report è già in preparazione
		}
		$res = SSFA_API::create_listings_report();
		if ( is_wp_error( $res ) || 202 !== $res['code'] || empty( $res['body']['reportId'] ) ) {
			$msg = 'Richiesta report fallita: ' . SSFA_API::error_text( $res );
			self::set_state( array( 'status' => 'error', 'message' => $msg ) );
			self::log( array( 'result' => $msg ) );
			return new WP_Error( 'ssfa_report', $msg );
		}
		self::set_state(
			array(
				'status'  => 'waiting',
				'report'  => $res['body']['reportId'],
				'started' => current_time( 'mysql' ),
				'message' => 'Amazon sta preparando l\'elenco offerte…',
			)
		);
		if ( ! wp_next_scheduled( 'ssfa_cron_poll' ) ) {
			wp_schedule_event( time() + 120, 'ssfa_5min', 'ssfa_cron_poll' );
		}
		return true;
	}

	/** Controlla se il report è pronto; se sì lo scarica, aggiorna l'elenco e sincronizza. */
	public static function poll_report() {
		$st = self::state();
		if ( 'waiting' !== $st['status'] ) {
			wp_clear_scheduled_hook( 'ssfa_cron_poll' );
			return $st;
		}
		$res = SSFA_API::get_report( $st['report'] );
		if ( is_wp_error( $res ) || 200 !== $res['code'] ) {
			self::set_state( array( 'message' => 'Controllo report non riuscito, riprovo: ' . SSFA_API::error_text( $res ) ) );
			return self::state();
		}
		$status = $res['body']['processingStatus'] ?? '';
		if ( in_array( $status, array( 'IN_QUEUE', 'IN_PROGRESS' ), true ) ) {
			if ( strtotime( $st['started'] ) < time() - 2 * HOUR_IN_SECONDS ) {
				self::finish( 'error', 'Amazon non ha completato il report in 2 ore.' );
			}
			return self::state();
		}
		if ( 'DONE' !== $status || empty( $res['body']['reportDocumentId'] ) ) {
			self::finish( 'error', 'Report Amazon terminato con stato ' . $status . '.' );
			return self::state();
		}
		$tsv = SSFA_API::download_report_document( $res['body']['reportDocumentId'] );
		if ( is_wp_error( $tsv ) ) {
			self::finish( 'error', $tsv->get_error_message() );
			return self::state();
		}
		$count = self::store_listings( $tsv );
		$s     = ssfa_settings();
		$plan  = self::plan();
		$todo  = count( array_filter( $plan, fn( $p ) => in_array( $p['action'], array( 'to_site', 'to_amazon' ), true ) ) );
		if ( $s['auto_sync'] && $todo ) {
			$done = self::apply( $plan );
			$msg  = sprintf( 'Elenco aggiornato (%d offerte). Prezzi aggiornati: %d.', $count, $done );
		} else {
			$msg = sprintf( 'Elenco aggiornato (%d offerte). Modifiche prezzo in attesa: %d.', $count, $todo );
		}
		if ( $s['stock_sync'] ) {
			$msg .= sprintf( ' Quantità aggiornate: %d.', self::apply_stock() );
		}
		self::finish( 'done', $msg );
		return self::state();
	}

	private static function finish( $status, $msg ) {
		wp_clear_scheduled_hook( 'ssfa_cron_poll' );
		self::set_state(
			array(
				'status'   => $status,
				'finished' => current_time( 'mysql' ),
				'message'  => $msg,
			)
		);
		if ( 'error' === $status ) {
			self::log( array( 'result' => $msg ) );
		}
	}

	/** Legge il TSV del report e salva l'elenco offerte (chiave = SKU). */
	public static function store_listings( $tsv ) {
		$old   = get_option( 'ssfa_listings', array() );
		$lines = preg_split( '/\r\n|\n|\r/', trim( $tsv ) );
		$head  = array_map( 'trim', explode( "\t", array_shift( $lines ) ) );
		$head  = array_map( fn( $h ) => mb_strtolower( preg_replace( '/^\xEF\xBB\xBF/', '', $h ) ), $head );
		// Amazon.it può mandare le intestazioni in italiano: le riportiamo ai nomi inglesi.
		$alias = array(
			"nome dell'articolo" => 'item-name',
			'sku venditore'      => 'seller-sku',
			'prezzo'             => 'price',
			'quantità'           => 'quantity',
			'asin 1'             => 'asin1',
			'stato'              => 'status',
			'canale di gestione' => 'fulfillment-channel',
		);
		$head  = array_map( fn( $h ) => $alias[ $h ] ?? $h, $head );
		$out   = array();
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cols = explode( "\t", $line );
			$row  = array();
			foreach ( $head as $i => $h ) {
				$row[ $h ] = isset( $cols[ $i ] ) ? trim( $cols[ $i ] ) : '';
			}
			$sku = $row['seller-sku'] ?? '';
			if ( '' === $sku ) {
				continue;
			}
			$price       = str_replace( ',', '.', $row['price'] ?? '' );
			$out[ $sku ] = array(
				'sku'          => $sku,
				'asin'         => $row['asin1'] ?? '',
				'title'        => $row['item-name'] ?? '',
				'price'        => '' === $price ? null : (float) $price,
				'qty'          => $row['quantity'] ?? '',
				'status'       => $row['status'] ?? '',
				'channel'      => $row['fulfillment-channel'] ?? '',
				'product_type' => $old[ $sku ]['product_type'] ?? '',
			);
		}
		// Le offerte appena create (ultimi 3 giorni) possono non essere ancora nel report: si tengono.
		foreach ( (array) $old as $sku => $l ) {
			if ( ! isset( $out[ $sku ] ) && ! empty( $l['creato'] ) && $l['creato'] > time() - 3 * DAY_IN_SECONDS ) {
				$out[ $sku ] = $l;
			}
		}
		update_option( 'ssfa_listings', $out, false );
		return count( $out );
	}

	/* ---------- Piano e applicazione ---------- */

	/** Modalità effettiva di un prodotto: amazon | site | off. */
	public static function mode_for( $product ) {
		$m = $product->get_meta( '_ssfa_mode' );
		if ( in_array( $m, array( 'amazon', 'site', 'off' ), true ) ) {
			return $m;
		}
		return ssfa_settings()['default_mode'];
	}

	/**
	 * Calcola cosa andrebbe fatto per ogni offerta, senza cambiare nulla.
	 * action: none | to_site | to_amazon | skip | unlinked
	 */
	public static function plan() {
		$s      = ssfa_settings();
		$factor = 1 + ( (float) $s['markup'] / 100 );
		$plan   = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$row = array(
				'sku'     => $sku,
				'listing' => $l,
				'pid'     => 0,
				'mode'    => '',
				'site'    => null,
				'target'  => null,
				'action'  => 'unlinked',
				'note'    => '',
			);
			$pid = wc_get_product_id_by_sku( $sku );
			$p   = $pid ? wc_get_product( $pid ) : null;
			if ( ! $p ) {
				$plan[ $sku ] = $row;
				continue;
			}
			$row['pid']  = $pid;
			$row['mode'] = self::mode_for( $p );
			$site        = $p->get_regular_price();
			$row['site'] = '' === $site ? null : (float) $site;

			$pz_amz  = self::pezzi( $l['title'] );
			$pz_sito = self::pezzi( $p->get_name() );
			if ( $pz_amz && $pz_sito && $pz_amz !== $pz_sito ) {
				// Protezione: Amazon e sito indicano un numero di pezzi diverso.
				$row['action'] = 'skip';
				$row['note']   = sprintf( 'Pezzi diversi (Amazon %d, sito %d): controlla il collegamento', $pz_amz, $pz_sito );
			} elseif ( 'off' === $row['mode'] ) {
				$row['action'] = 'skip';
				$row['note']   = 'Sincronizzazione disattivata per questo prodotto';
			} elseif ( 'amazon' === $row['mode'] && $p->get_meta( '_ssfa_prezzo_fisso' ) ) {
				$row['action'] = 'skip';
				$row['note']   = 'Prezzo sito fissato a mano: non segue Amazon (si toglie nella scheda prodotto)';
			} elseif ( 'amazon' === $row['mode'] ) {
				if ( null === $l['price'] ) {
					$row['action'] = 'skip';
					$row['note']   = 'Su Amazon non c\'è un prezzo';
				} else {
					$row['target'] = round( $l['price'] * $factor, 2 );
					$row['action'] = ( null === $row['site'] || abs( $row['site'] - $row['target'] ) >= 0.01 ) ? 'to_site' : 'none';
				}
			} elseif ( null === $row['site'] ) {
				$row['action'] = 'skip';
				$row['note']   = 'Sul sito non c\'è un prezzo';
			} else {
				$row['target'] = round( $row['site'] / $factor, 2 );
				$row['action'] = ( null === $l['price'] || abs( $l['price'] - $row['target'] ) >= 0.01 ) ? 'to_amazon' : 'none';
			}
			$plan[ $sku ] = $row;
		}
		return $plan;
	}

	/**
	 * Numero di pezzi indicato nel titolo ("[2 PEZZI]", "2 pezzi", "1 pezzo").
	 * 0 = non si capisce (nessuna indicazione o più indicazioni diverse, es. kit misti).
	 */
	public static function pezzi( $titolo ) {
		if ( preg_match( '/\[\s*(\d+)\s*pezz[io]\s*\]/iu', $titolo, $m ) ) {
			return (int) $m[1];
		}
		preg_match_all( '/(\d+)\s*pezz[io]\b/iu', $titolo, $m );
		$n = array_unique( array_map( 'intval', $m[1] ) );
		return 1 === count( $n ) && 1 === count( $m[1] ) ? (int) reset( $n ) : 0;
	}

	/** Applica il piano. Restituisce il numero di prezzi cambiati. */
	public static function apply( $plan ) {
		$done     = 0;
		$listings = get_option( 'ssfa_listings', array() );
		foreach ( $plan as $sku => $r ) {
			if ( 'to_site' === $r['action'] ) {
				$p = wc_get_product( $r['pid'] );
				if ( ! $p ) {
					continue;
				}
				$p->set_regular_price( (string) $r['target'] );
				$p->save();
				++$done;
				self::log( self::entry( $r, 'Amazon → sito', $r['site'], $r['target'], 'OK' ) );
			} elseif ( 'to_amazon' === $r['action'] ) {
				$type = $listings[ $sku ]['product_type'] ?? '';
				if ( ! $type ) {
					$type = self::fetch_product_type( $sku );
					if ( is_wp_error( $type ) ) {
						self::log( self::entry( $r, 'sito → Amazon', $r['listing']['price'], $r['target'], $type->get_error_message() ) );
						continue;
					}
					$listings[ $sku ]['product_type'] = $type;
				}
				$res = SSFA_API::patch_price( $sku, $type, $r['target'] );
				$ok  = ! is_wp_error( $res ) && 200 === $res['code'] && 'ACCEPTED' === ( $res['body']['status'] ?? '' );
				if ( $ok ) {
					++$done;
					$listings[ $sku ]['price'] = $r['target'];
				}
				self::log( self::entry( $r, 'sito → Amazon', $r['listing']['price'], $r['target'], $ok ? 'Inviato ad Amazon' : SSFA_API::error_text( $res ) ) );
			}
		}
		update_option( 'ssfa_listings', $listings, false );
		return $done;
	}

	/* ---------- Quantità: Amazon -> sito ---------- */

	/**
	 * Cosa andrebbe cambiato nel magazzino del sito per ogni prodotto collegato.
	 * Restituisce sku => array( pid, prima, dopo, gestisci, stato ) solo dove c'è una differenza.
	 */
	public static function stock_plan() {
		$out = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			$pid = wc_get_product_id_by_sku( $sku );
			$p   = $pid ? wc_get_product( $pid ) : null;
			if ( ! $p || 'off' === self::mode_for( $p ) ) {
				continue;
			}
			$attiva = 'active' === strtolower( (string) $l['status'] );
			$fba    = 0 === stripos( (string) $l['channel'], 'AMAZON' );
			$qta    = trim( (string) $l['qty'] );
			if ( $fba || '' === $qta ) {
				// Quantità non disponibile nel report: solo disponibile/esaurito, senza numeri.
				$gest  = false;
				$dopo  = null;
				$stato = $attiva ? 'instock' : 'outofstock';
			} else {
				$gest  = true;
				$dopo  = $attiva ? max( 0, (int) $qta ) : 0;
				$stato = $dopo > 0 ? 'instock' : 'outofstock';
			}
			$prima_gest = $p->managing_stock();
			$prima      = $prima_gest ? (int) $p->get_stock_quantity() : null;
			$cambia     = $gest !== $prima_gest || ( $gest && $prima !== $dopo ) || ( ! $gest && $p->get_stock_status() !== $stato );
			if ( $cambia ) {
				$out[ $sku ] = array(
					'pid'      => $pid,
					'prima'    => $prima_gest ? (string) $prima : $p->get_stock_status(),
					'dopo'     => $gest ? (string) $dopo : $stato,
					'gestisci' => $gest,
					'qta'      => $dopo,
					'stato'    => $stato,
				);
			}
		}
		return $out;
	}

	/** Applica le quantità di Amazon al sito. Restituisce quanti prodotti sono cambiati. */
	public static function apply_stock() {
		$n = 0;
		foreach ( self::stock_plan() as $sku => $c ) {
			$p = wc_get_product( $c['pid'] );
			if ( ! $p ) {
				continue;
			}
			$p->set_manage_stock( $c['gestisci'] );
			if ( $c['gestisci'] ) {
				$p->set_stock_quantity( $c['qta'] );
			} else {
				$p->set_stock_status( $c['stato'] );
			}
			$p->save();
			++$n;
			$tr = array( 'instock' => 'disponibile', 'outofstock' => 'esaurito', 'onbackorder' => 'su ordinazione' );
			self::log(
				array(
					'sku'    => $sku,
					'pid'    => $c['pid'],
					'dir'    => 'Quantità Amazon → sito',
					'result' => 'Magazzino: ' . ( $tr[ $c['prima'] ] ?? $c['prima'] ) . ' → ' . ( $tr[ $c['dopo'] ] ?? $c['dopo'] ),
				)
			);
		}
		return $n;
	}

	/** Recupera da Amazon il tipo prodotto (serve per cambiare il prezzo). */
	public static function fetch_product_type( $sku ) {
		$res = SSFA_API::get_listing( $sku, 'summaries' );
		if ( is_wp_error( $res ) || 200 !== $res['code'] ) {
			return new WP_Error( 'ssfa_type', 'Tipo prodotto non trovato: ' . SSFA_API::error_text( $res ) );
		}
		$type = $res['body']['summaries'][0]['productType'] ?? '';
		return $type ? $type : new WP_Error( 'ssfa_type', 'Tipo prodotto vuoto per ' . $sku );
	}

	/* ---------- Registro ---------- */

	private static function entry( $r, $dir, $old, $new, $result ) {
		return array(
			'sku'    => $r['sku'],
			'pid'    => $r['pid'],
			'dir'    => $dir,
			'old'    => $old,
			'new'    => $new,
			'result' => $result,
		);
	}

	public static function log( $e ) {
		$log = get_option( 'ssfa_log', array() );
		array_unshift( $log, array_merge( array( 'time' => current_time( 'mysql' ), 'sku' => '', 'pid' => 0, 'dir' => '', 'old' => '', 'new' => '', 'result' => '' ), $e ) );
		update_option( 'ssfa_log', array_slice( $log, 0, self::LOG_MAX ), false );
	}
}
