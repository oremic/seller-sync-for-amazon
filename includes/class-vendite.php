<?php
/**
 * Vendite Amazon dentro WooCommerce, per le analisi (WooCommerce → Analisi vede sito e Amazon insieme).
 * Ogni ordine Amazon diventa un ordine con stato "Amazon": niente email, niente fatture, scorte non toccate,
 * numero ordine = numero Amazon. Incasso, commissioni e rimborsi veri arrivano dall'API finanze di Amazon.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Vendite {

	const OPZ   = 'ssfa_vendite';
	const LOTTO = 60; // ordini letti per passo

	public static function init() {
		add_action( 'init', array( __CLASS__, 'registra_stato' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'stati' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'pagato' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( __CLASS__, 'pagato' ) );
		add_action( 'ssfa_cron_vendite', array( __CLASS__, 'passo' ) );
		add_action( 'ssfa_cron_vendite_extra', array( __CLASS__, 'passo' ) );
		add_action( 'ssfa_cron_vendite_storico', array( __CLASS__, 'storico_passo' ) );
		add_action( 'admin_init', array( __CLASS__, 'pianifica' ) );
	}

	public static function registra_stato() {
		register_post_status(
			'wc-amazon',
			array(
				'label'                     => 'Amazon',
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => false, // separati dagli ordini del sito: sono in «Ordini AMZ»
				'show_in_admin_status_list' => false,
				/* translators: %s: numero ordini */
				'label_count'               => _n_noop( 'Amazon <span class="count">(%s)</span>', 'Amazon <span class="count">(%s)</span>' ),
			)
		);
	}

	public static function stati( $s ) {
		$s['wc-amazon'] = 'Amazon';
		return $s;
	}

	public static function pagato( $s ) {
		$s   = (array) $s;
		$s[] = 'amazon';
		return array_values( array_unique( $s ) );
	}

	/** Ogni 30 minuti, se l'importazione è attiva. */
	public static function pianifica() {
		$on = ! empty( ssfa_settings()['vendite_on'] );
		$ev = wp_get_scheduled_event( 'ssfa_cron_vendite' );
		if ( $on && $ev && 'ssfa_30min' !== $ev->schedule ) {
			wp_clear_scheduled_hook( 'ssfa_cron_vendite' ); // da ogni ora a ogni 30 minuti
		}
		if ( $on && ! wp_next_scheduled( 'ssfa_cron_vendite' ) ) {
			wp_schedule_event( time() + 300, 'ssfa_30min', 'ssfa_cron_vendite' );
		} elseif ( ! $on && wp_next_scheduled( 'ssfa_cron_vendite' ) ) {
			wp_clear_scheduled_hook( 'ssfa_cron_vendite' );
		}
	}

	public static function dati() {
		$dal = ssfa_settings()['vendite_dal'];
		return wp_parse_args(
			get_option( self::OPZ, array() ),
			array(
				'cur_ordini'    => $dal . 'T00:00:00Z', // ultimo ordine letto (createdTime)
				'cur_tx'        => $dal . 'T00:00:00Z', // inizio della finestra finanze da leggere
				'tx_token'      => '',
				'tx_fine'       => '',
				'pendenti'      => array(),             // ordini non ancora pagati da ricontrollare
				'creati'        => 0,
				'aggiornati'    => 0,
				'rimborsi'      => 0,
				'ordini_finiti' => false,
				'finito'        => false,
				'messaggio'     => '',
				'ultimo'        => '',
			)
		);
	}

	private static function salva( $d ) {
		update_option( self::OPZ, $d, false );
	}

	/* ---------- Passo: ordini, poi finanze ---------- */

	public static function passo() {
		if ( empty( ssfa_settings()['vendite_on'] ) ) {
			return self::dati();
		}
		$tolti = self::sospendi_numerazione();
		$d     = self::ordini( self::dati() );
		if ( ! is_wp_error( $d ) ) {
			$d = self::finanze( $d );
		}
		self::ripristina_numerazione( $tolti );
		if ( is_wp_error( $d ) ) {
			$e              = $d;
			$d              = self::dati();
			$d['messaggio'] = $e->get_error_message();
			self::salva( $d );
			return $d;
		}
		$d['ultimo'] = current_time( 'mysql' );
		self::salva( $d );
		// Finché c'è arretrato, continua tra un minuto.
		if ( ! $d['finito'] && ! wp_next_scheduled( 'ssfa_cron_vendite_extra' ) ) {
			wp_schedule_single_event( time() + 60, 'ssfa_cron_vendite_extra' );
		}
		return $d;
	}

	/** Legge una pagina di ordini Amazon dal cursore e crea quelli nuovi. */
	private static function ordini( $d ) {
		$s = ssfa_settings();
		$r = SSFA_API::request(
			'GET',
			'/orders/2026-01-01/orders',
			array(
				'marketplaceIds'    => $s['marketplace_id'],
				'createdAfter'      => $d['cur_ordini'],
				'createdBefore'     => ! empty( $d['fine_ordini'] ) ? $d['fine_ordini'] : gmdate( 'Y-m-d\TH:i:s\Z', time() - 300 ),
				'includedData'      => 'RECIPIENT,PROCEEDS,FULFILLMENT,PACKAGES',
				'maxResultsPerPage' => self::LOTTO,
			)
		);
		if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
			return new WP_Error( 'ssfa_vendite', 'Ordini Amazon non letti: ' . SSFA_API::error_text( $r ) );
		}
		$pagina = (array) ( $r['body']['orders'] ?? array() );
		$ordini = $pagina;
		// Ricontrolla anche gli ordini rimasti in attesa di pagamento.
		foreach ( array_slice( $d['pendenti'], 0, 10 ) as $id ) {
			$g = SSFA_API::request( 'GET', '/orders/2026-01-01/orders/' . rawurlencode( $id ), array( 'includedData' => 'RECIPIENT,PROCEEDS,FULFILLMENT,PACKAGES' ) );
			if ( ! is_wp_error( $g ) && ! empty( $g['body']['order'] ) ) {
				$ordini[] = $g['body']['order'];
			}
			usleep( 500000 );
		}
		$gia = self::mappa_ordini( array_values( array_unique( array_map( fn( $o ) => $o['orderId'], $ordini ) ) ) );
		foreach ( $ordini as $o ) {
			$id            = $o['orderId'];
			$stato         = $o['fulfillment']['fulfillmentStatus'] ?? '';
			$d['pendenti'] = array_values( array_diff( $d['pendenti'], array( $id ) ) );
			if ( 'PENDING' === $stato ) {
				$d['pendenti'][] = $id;
				$lordo           = 0.0;
				foreach ( (array) ( $o['orderItems'] ?? array() ) as $it ) {
					$lordo += (float) ( $it['product']['price']['unitPrice']['amount'] ?? 0 ) * (int) ( $it['quantityOrdered'] ?? 0 );
				}
				// Importo e data per mostrarli nel cruscotto come "in attesa di pagamento" (come l'app Amazon).
				$d['pend_info'][ $id ] = array(
					'data' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( (string) ( $o['createdTime'] ?? 'now' ) ) ) ),
					'tot'  => round( $lordo, 2 ),
					'fba'  => 'AMAZON' === ( $o['fulfillment']['fulfilledBy'] ?? '' ) ? 1 : 0,
				);
				continue;
			}
			unset( $d['pend_info'][ $id ] );
			if ( isset( $gia[ $id ] ) ) {
				if ( 'CANCELLED' === $stato ) {
					$w = wc_get_order( $gia[ $id ] );
					if ( $w && 'amz-annullato' !== $w->get_status() ) {
						$w->set_status( 'amz-annullato', 'Annullato su Amazon.' );
						$w->save();
						++$d['aggiornati'];
					}
				}
				continue;
			}
			if ( 'CANCELLED' === $stato ) {
				continue;
			}
			$nuovo = self::crea( $o );
			if ( ! is_wp_error( $nuovo ) ) {
				$gia[ $id ] = $nuovo;
				++$d['creati'];
			}
		}
		$d['pend_info'] = array_intersect_key( (array) ( $d['pend_info'] ?? array() ), array_flip( $d['pendenti'] ) );
		if ( $pagina ) {
			// Gli ordini arrivano dal più vecchio al più nuovo: il cursore avanza all'ultimo letto.
			$d['cur_ordini'] = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( end( $pagina )['createdTime'] ) );
		}
		$d['ordini_finiti'] = empty( $r['body']['pagination']['nextToken'] );
		$d['messaggio']     = sprintf( 'Ordini Amazon importati: %d (letti fino al %s).', $d['creati'], get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $d['cur_ordini'] ) ), 'd/m/Y H:i' ) );
		return $d;
	}

	/**
	 * Ordini Amazon in attesa di pagamento (non ancora importati) creati tra $dal e $al (Y-m-d, ora del sito):
	 * array( numero, importo IVA inclusa ). $log: '' tutti, 'fba' o 'diretto'.
	 */
	public static function in_attesa( $dal = '', $al = '', $log = '' ) {
		$n   = 0;
		$tot = 0.0;
		foreach ( (array) ( get_option( self::OPZ, array() )['pend_info'] ?? array() ) as $x ) {
			$g = substr( (string) $x['data'], 0, 10 );
			if ( ( $dal && $g < substr( $dal, 0, 10 ) ) || ( $al && $g > substr( $al, 0, 10 ) ) || ( 'fba' === $log && empty( $x['fba'] ) ) || ( 'diretto' === $log && ! empty( $x['fba'] ) ) ) {
				continue;
			}
			++$n;
			$tot += (float) $x['tot'];
		}
		return array( $n, round( $tot, 2 ) );
	}

	/** Numero Amazon => id ordine WooCommerce. */
	public static function mappa_ordini( $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$sql  = $hpos
			? "SELECT meta_value AS a, order_id AS w FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_ssfa_amazon_id' AND meta_value IN ($in)"
			: "SELECT meta_value AS a, post_id AS w FROM {$wpdb->postmeta} WHERE meta_key = '_ssfa_amazon_id' AND meta_value IN ($in)";
		$out  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $ids ) ) as $r ) { // phpcs:ignore
			$out[ $r->a ] = (int) $r->w;
		}
		return $out;
	}

	/** Crea l'ordine WooCommerce di un ordine Amazon. */
	private static function crea( $o ) {
		$s   = ssfa_settings();
		$iva = (float) $s['iva_pct'] / 100;
		$tax = self::aliquota();
		$w   = new WC_Order();
		$w->set_created_via( 'amazon' );
		$w->set_currency( 'EUR' );
		$w->set_prices_include_tax( true );
		$w->set_payment_method( 'amazon' );
		$w->set_payment_method_title( 'Amazon' );
		$w->set_date_created( strtotime( $o['createdTime'] ) );
		$w->set_date_paid( strtotime( $o['createdTime'] ) );
		$pk = ( $o['packages'] ?? array() )[0] ?? array();
		if ( ! empty( $pk['shipTime'] ) ) {
			$w->set_date_completed( strtotime( $pk['shipTime'] ) );
		}
		$ind = $o['recipient']['deliveryAddress'] ?? array();
		foreach ( array( 'billing', 'shipping' ) as $tipo ) {
			$w->{"set_{$tipo}_first_name"}( 'Cliente' );
			$w->{"set_{$tipo}_last_name"}( 'Amazon' );
			$w->{"set_{$tipo}_city"}( ucwords( strtolower( (string) ( $ind['city'] ?? '' ) ) ) );
			$w->{"set_{$tipo}_postcode"}( (string) ( $ind['postalCode'] ?? '' ) );
			$w->{"set_{$tipo}_state"}( strtoupper( (string) ( $ind['stateOrRegion'] ?? '' ) ) );
			$w->{"set_{$tipo}_country"}( (string) ( $ind['countryCode'] ?? 'IT' ) );
		}
		$lordo = 0.0;
		foreach ( (array) ( $o['orderItems'] ?? array() ) as $it ) {
			$q = (int) ( $it['quantityOrdered'] ?? 0 );
			if ( $q < 1 ) {
				continue;
			}
			$sku  = $it['product']['sellerSku'] ?? '';
			$pid  = $sku ? wc_get_product_id_by_sku( $sku ) : 0;
			$tot  = round( (float) ( $it['product']['price']['unitPrice']['amount'] ?? 0 ) * $q, 2 );
			$net  = round( $tot / ( 1 + $iva ), 2 );
			$riga = new WC_Order_Item_Product();
			$riga->set_props(
				array(
					'product_id'   => $pid,
					'quantity'     => $q,
					'subtotal'     => $net,
					'total'        => $net,
					'subtotal_tax' => $tot - $net,
					'total_tax'    => $tot - $net,
					'taxes'        => array(
						'subtotal' => array( $tax => $tot - $net ),
						'total'    => array( $tax => $tot - $net ),
					),
				)
			);
			$riga->set_name( $it['product']['title'] ?? $sku );
			$riga->add_meta_data( 'SKU Amazon', $sku, true );
			$riga->add_meta_data( 'ASIN', $it['product']['asin'] ?? '', true );
			$w->add_item( $riga );
			$lordo += $tot;
		}
		// Differenza col totale Amazon: spedizione a pagamento (se in più) o promozione (se in meno).
		$totale = (float) ( $o['proceeds']['grandTotal']['amount'] ?? $lordo );
		$diff   = round( $totale - $lordo, 2 );
		if ( abs( $diff ) >= 0.01 ) {
			$net = round( $diff / ( 1 + $iva ), 2 );
			if ( $diff > 0 ) {
				$sp = new WC_Order_Item_Shipping();
				$sp->set_method_title( 'Spedizione Amazon' );
				$sp->set_total( $net );
				$sp->set_taxes( array( 'total' => array( $tax => $diff - $net ) ) );
				$w->add_item( $sp );
			} else {
				$fee = new WC_Order_Item_Fee();
				$fee->set_name( 'Promozione Amazon' );
				$fee->set_total( $net );
				$fee->set_total_tax( $diff - $net );
				$fee->set_taxes( array( 'total' => array( $tax => $diff - $net ) ) );
				$w->add_item( $fee );
			}
		}
		$w->update_taxes();
		$w->set_total( $totale );
		$w->set_status( 'amazon' );
		$f = $o['fulfillment'] ?? array();
		$w->add_meta_data( '_ssfa_amazon_id', $o['orderId'], true );
		$w->add_meta_data( '_order_number', $o['orderId'], true ); // numero mostrato = numero Amazon
		$w->add_meta_data( '_ssfa_logistica', 'AMAZON' === ( $f['fulfilledBy'] ?? '' ) ? 'FBA' : 'Venditore', true );
		if ( ! empty( $pk['trackingNumber'] ) ) {
			$w->add_meta_data( '_ssfa_tracking', trim( ( $pk['carrier'] ?? '' ) . ' ' . $pk['trackingNumber'] ), true );
		}
		// Il plugin di numerazione progressiva non deve consumare numeri (sospeso in passo()).
		try {
			$w->save();
		} catch ( Exception $e ) {
			return new WP_Error( 'ssfa_vendite', $e->getMessage() );
		}
		return $w->get_id();
	}

	/** Id dell'aliquota IVA del negozio con la percentuale delle impostazioni. */
	private static function aliquota() {
		static $id = null;
		if ( null === $id ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate = %f ORDER BY tax_rate_order LIMIT 1", (float) ssfa_settings()['iva_pct'] ) ); // phpcs:ignore
		}
		return $id;
	}

	/** Agganci su cui i plugin di numerazione progressiva assegnano un nuovo numero. */
	const AGGANCI_NUMERO = array( 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_process_shop_order_meta' );

	public static function sospendi_numerazione() {
		global $wp_filter;
		$tolti = array();
		foreach ( self::AGGANCI_NUMERO as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $prio => $cbs ) {
				foreach ( $cbs as $cb ) {
					if ( is_array( $cb['function'] ) && is_object( $cb['function'][0] ) && false !== stripos( get_class( $cb['function'][0] ), 'Order_Number' ) ) {
						remove_action( $hook, $cb['function'], $prio );
						$tolti[] = array( $hook, $cb['function'], $prio, $cb['accepted_args'] );
					}
				}
			}
		}
		return $tolti;
	}

	public static function ripristina_numerazione( $tolti ) {
		foreach ( $tolti as $t ) {
			add_action( $t[0], $t[1], $t[2], $t[3] );
		}
	}

	/* ---------- Finanze: incasso, commissioni e rimborsi veri ---------- */

	private static function finanze( $d ) {
		$s = ssfa_settings();
		if ( ! $d['tx_fine'] ) {
			// Finestre di 30 giorni (limite Amazon: 180), mai oltre gli ordini già importati.
			// Nello storico, finiti gli ordini, le finanze proseguono fino a fine_tx (pagamenti arrivati dopo la fine dell'anno).
			$tetto        = ! empty( $d['ordini_finiti'] ) && ! empty( $d['fine_tx'] ) ? strtotime( $d['fine_tx'] ) : strtotime( $d['cur_ordini'] );
			$d['tx_fine'] = gmdate( 'Y-m-d\TH:i:s\Z', min( strtotime( $d['cur_tx'] ) + 30 * DAY_IN_SECONDS, $tetto, time() - 300 ) );
		}
		if ( strtotime( $d['tx_fine'] ) <= strtotime( $d['cur_tx'] ) ) {
			$d['tx_fine'] = '';
			$d['finito']  = ! empty( $d['ordini_finiti'] );
			return $d;
		}
		$q = array(
			'postedAfter'   => $d['cur_tx'],
			'postedBefore'  => $d['tx_fine'],
			'marketplaceId' => $s['marketplace_id'],
		);
		if ( $d['tx_token'] ) {
			$q['nextToken'] = $d['tx_token'];
		}
		$r = SSFA_API::request( 'GET', '/finances/2024-06-19/transactions', $q );
		if ( is_wp_error( $r ) || 200 !== $r['code'] ) {
			return new WP_Error( 'ssfa_vendite', 'Finanze Amazon non lette: ' . SSFA_API::error_text( $r ) );
		}
		$tx    = (array) ( $r['body']['payload']['transactions'] ?? array() );
		$mappa = self::mappa_ordini( array_values( array_unique( array_filter( array_map( array( __CLASS__, 'id_ordine' ), $tx ) ) ) ) );
		foreach ( $tx as $t ) {
			$id = self::id_ordine( $t );
			if ( ! $id || empty( $mappa[ $id ] ) ) {
				continue;
			}
			$w = wc_get_order( $mappa[ $id ] );
			if ( ! $w ) {
				continue;
			}
			// Un pagamento "differito" e il suo "rilascio" sono due transazioni collegate dello stesso importo: si conta una volta.
			$chiavi = self::chiavi_tx( $t );
			$fatte  = array_filter( (array) $w->get_meta( '_ssfa_tx' ) );
			if ( array_intersect( $chiavi, $fatte ) ) {
				continue;
			}
			list( $merce, $commissioni, $parti ) = self::scomponi( $t );
			foreach ( $parti as $voce => $valore ) {
				$w->update_meta_data( '_ssfa_comm_' . $voce, round( (float) $w->get_meta( '_ssfa_comm_' . $voce ) + $valore, 2 ) );
			}
			$w->update_meta_data( '_ssfa_incasso', round( (float) $w->get_meta( '_ssfa_incasso' ) + (float) ( $t['totalAmount']['currencyAmount'] ?? 0 ), 2 ) );
			$w->update_meta_data( '_ssfa_commissioni', round( (float) $w->get_meta( '_ssfa_commissioni' ) + $commissioni, 2 ) );
			$fatte = array_values( array_unique( array_merge( $fatte, $chiavi ) ) );
			$w->update_meta_data( '_ssfa_tx', $fatte );
			$w->save();
			if ( 'Refund' === ( $t['transactionType'] ?? '' ) && $merce < 0 ) {
				$importo = min( -$merce, (float) $w->get_total() - (float) $w->get_total_refunded() );
				if ( $importo >= 0.01 ) {
					$rf = wc_create_refund(
						array(
							'order_id'       => $w->get_id(),
							'amount'         => round( $importo, 2 ),
							'reason'         => 'Rimborso Amazon',
							'refund_payment' => false,
							'restock_items'  => false,
						)
					);
					if ( ! is_wp_error( $rf ) ) {
						++$d['rimborsi'];
					}
				}
			}
		}
		$token = $r['body']['payload']['nextToken'] ?? ( $r['body']['pagination']['nextToken'] ?? ( $r['body']['nextToken'] ?? '' ) );
		if ( $token ) {
			$d['tx_token'] = $token;
		} else {
			// Finestra completata: passa alla successiva.
			$d['cur_tx']   = $d['tx_fine'];
			$d['tx_token'] = '';
			$d['tx_fine']  = '';
		}
		$d['finito'] = ! empty( $d['ordini_finiti'] ) && ! $token && strtotime( $d['cur_tx'] ) >= ( ! empty( $d['fine_tx'] ) ? min( strtotime( $d['fine_tx'] ), time() - 900 ) : time() - 900 );
		return $d;
	}

	/**
	 * Chiavi che identificano un movimento: il suo codice, il pagamento differito collegato e,
	 * per le spedizioni, tipo + numero di spedizione (i dati più vecchi non collegano differito e rilascio).
	 */
	private static function chiavi_tx( $t ) {
		$k = array( $t['transactionId'] );
		foreach ( (array) ( $t['relatedIdentifiers'] ?? array() ) as $ri ) {
			$n = $ri['relatedIdentifierName'] ?? '';
			if ( 'DEFERRED_TRANSACTION_ID' === $n || 'RELEASE_TRANSACTION_ID' === $n ) {
				$k[] = $ri['relatedIdentifierValue'];
			} elseif ( 'SHIPMENT_ID' === $n && 'Shipment' === ( $t['transactionType'] ?? '' ) ) {
				$k[] = 'spedizione:' . $ri['relatedIdentifierValue'];
			}
		}
		return array_values( array_unique( $k ) );
	}

	public static function id_ordine( $t ) {
		foreach ( (array) ( $t['relatedIdentifiers'] ?? array() ) as $ri ) {
			if ( 'ORDER_ID' === ( $ri['relatedIdentifierName'] ?? '' ) ) {
				return $ri['relatedIdentifierValue'];
			}
		}
		return '';
	}

	/**
	 * Merce (prezzo + IVA + spedizione, con segno) e commissioni Amazon di una transazione.
	 * Commissioni (positive = costo) divise in vendita, logistica (FBA e addebiti di spedizione), altre; più la loro IVA.
	 *
	 * @return array( merce, totale commissioni, array( vendita, logistica, altre, iva ) )
	 */
	private static function scomponi( $t ) {
		$merce = 0.0;
		$parti = array(
			'vendita'   => 0.0,
			'logistica' => 0.0,
			'altre'     => 0.0,
			'iva'       => 0.0,
		);
		foreach ( (array) ( $t['items'] ?? array() ) as $it ) {
			foreach ( (array) ( $it['breakdowns'] ?? array() ) as $b ) {
				$tipo = $b['breakdownType'] ?? '';
				$v    = (float) ( $b['breakdownAmount']['currencyAmount'] ?? 0 );
				if ( in_array( $tipo, array( 'ProductCharges', 'Tax', 'ShippingCharges', 'Shipping', 'ShippingTax', 'GiftWrap' ), true ) ) {
					$merce += $v;
					continue;
				}
				if ( ! preg_match( '/Fee|Commission/i', $tipo ) ) {
					continue;
				}
				// Secondo livello: Commission, FBAPerUnitFulfillmentFee, ShippingChargeback, DigitalServicesFee…
				$figli = (array) ( $b['breakdowns'] ?? array() );
				if ( ! $figli ) {
					$figli = array( $b );
				}
				foreach ( $figli as $f ) {
					$nome = $f['breakdownType'] ?? '';
					$voce = preg_match( '/Commission/i', $nome ) ? 'vendita' : ( preg_match( '/FBA|Fulfil|Shipping|Pick|Pack|Weight|Storage/i', $nome ) ? 'logistica' : 'altre' );
					$parti[ $voce ] -= (float) ( $f['breakdownAmount']['currencyAmount'] ?? 0 );
					foreach ( (array) ( $f['breakdowns'] ?? array() ) as $g ) {
						if ( 'Tax' === ( $g['breakdownType'] ?? '' ) ) {
							$parti['iva'] -= (float) ( $g['breakdownAmount']['currencyAmount'] ?? 0 );
						}
					}
				}
			}
		}
		return array( $merce, $parti['vendita'] + $parti['logistica'] + $parti['altre'], $parti );
	}

	/* ---------- Pannello ---------- */

	/* ---------- Storico: un anno passato, importato a parte ---------- */

	const STORICO = 'ssfa_vendite_storico';

	public static function storico_dati() {
		return get_option( self::STORICO, array() );
	}

	/** Prepara l'importazione di un anno intero (ordini dell'anno, finanze fino a metà febbraio dell'anno dopo). */
	public static function storico_avvia( $anno ) {
		$anno = (int) $anno;
		$d    = array(
			'anno'          => $anno,
			'cur_ordini'    => "$anno-01-01T00:00:00Z",
			'fine_ordini'   => ( $anno + 1 ) . '-01-01T00:00:00Z',
			'cur_tx'        => "$anno-01-01T00:00:00Z",
			'fine_tx'       => ( $anno + 1 ) . '-02-15T00:00:00Z',
			'tx_token'      => '',
			'tx_fine'       => '',
			'pendenti'      => array(),
			'creati'        => 0,
			'aggiornati'    => 0,
			'rimborsi'      => 0,
			'ordini_finiti' => false,
			'finito'        => false,
			'messaggio'     => 'Importazione ' . $anno . ' avviata…',
		);
		update_option( self::STORICO, $d, false );
		wp_clear_scheduled_hook( 'ssfa_cron_vendite_storico' );
		wp_schedule_single_event( time() + 5, 'ssfa_cron_vendite_storico' );
		return $d;
	}

	public static function storico_passo() {
		$d = self::storico_dati();
		if ( ! $d || ! empty( $d['finito'] ) ) {
			return $d;
		}
		$tolti = self::sospendi_numerazione();
		$n     = self::ordini( $d );
		if ( ! is_wp_error( $n ) && ! empty( $n['ordini_finiti'] ) ) {
			$n = self::finanze( $n );
		} elseif ( ! is_wp_error( $n ) ) {
			$n = self::finanze( $n );
		}
		self::ripristina_numerazione( $tolti );
		if ( is_wp_error( $n ) ) {
			$d['messaggio'] = $n->get_error_message();
			update_option( self::STORICO, $d, false );
			wp_schedule_single_event( time() + 300, 'ssfa_cron_vendite_storico' ); // riprova più tardi
			return $d;
		}
		$n['messaggio'] = sprintf( 'Storico %d: %d ordini importati, ordini letti fino al %s, finanze fino al %s.', $n['anno'], $n['creati'], get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $n['cur_ordini'] ) ), 'd/m/Y' ), get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $n['cur_tx'] ) ), 'd/m/Y' ) ) . ( $n['finito'] ? ' Completato.' : '' );
		update_option( self::STORICO, $n, false );
		if ( ! $n['finito'] ) {
			wp_schedule_single_event( time() + 45, 'ssfa_cron_vendite_storico' );
		}
		return $n;
	}

	public static function stato_html() {
		$d = self::dati();
		if ( empty( ssfa_settings()['vendite_on'] ) ) {
			return '<p class="description">Spenta.</p>';
		}
		return sprintf(
			'<p>%s Ordini creati: <strong>%d</strong> · annullati aggiornati: %d · rimborsi registrati: %d · finanze lette fino al %s%s.</p><p><button type="button" class="button" id="ssfa-vendite-ora">Importa ora</button> <span id="ssfa-vendite-stato"></span> <a href="%s">Vedi gli ordini Amazon</a></p>',
			esc_html( $d['messaggio'] ),
			(int) $d['creati'],
			(int) $d['aggiornati'],
			(int) $d['rimborsi'],
			esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $d['cur_tx'] ) ), 'd/m/Y' ) ),
			$d['finito'] ? ' · <strong>in pari</strong>' : ' · importazione in corso',
			esc_url( admin_url( 'admin.php?page=ssfa-ordini-amz' ) )
		) . self::storico_html();
	}

	private static function storico_html() {
		$st   = self::storico_dati();
		$anni = '';
		for ( $a = (int) current_time( 'Y' ) - 1; $a >= (int) current_time( 'Y' ) - 2; $a-- ) {
			$anni .= sprintf( '<option value="%d">%d</option>', $a, $a );
		}
		return sprintf(
			'<p style="margin-top:10px"><strong>Anni precedenti:</strong> importa anche le vendite di <select id="ssfa-storico-anno">%s</select> <button type="button" class="button" id="ssfa-storico-avvia">Importa storico</button> <span id="ssfa-storico-stato">%s</span><br><small>Amazon fornisce circa gli ultimi 2 anni. L\'importazione lavora in background, qualche decina di minuti per anno; serve per i confronti con l\'anno precedente in Ordini AMZ.</small></p>',
			$anni,
			esc_html( $st['messaggio'] ?? '' )
		);
	}
}
