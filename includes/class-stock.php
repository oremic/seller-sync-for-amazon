<?php
/**
 * Quantità sito → Amazon dopo un ordine sul sito.
 *
 * Il magazzino delle offerte spedite dal venditore è unico: quando WooCommerce scala (o rimette)
 * la quantità di un ordine, la stessa quantità viene tolta (o rimessa) anche su Amazon, partendo
 * dal valore attuale di Amazon, così una vendita su Amazon avvenuta nel frattempo non va persa.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Stock {

	public static function init() {
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'scalato' ) );
		add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'ripristinato' ) );
		add_action( 'ssfa_ordine_quantita', array( __CLASS__, 'esegui' ), 10, 2 );
	}

	public static function scalato( $order ) {
		self::programma( $order, -1 );
	}

	public static function ripristinato( $order ) {
		self::programma( $order, 1 );
	}

	/** L'aggiornamento parte subito in background: il cliente non aspetta Amazon al checkout. */
	private static function programma( $order, $segno ) {
		if ( empty( ssfa_settings()['order_push'] ) ) {
			return;
		}
		$id = is_object( $order ) ? $order->get_id() : (int) $order;
		if ( $id && ! wp_next_scheduled( 'ssfa_ordine_quantita', array( $id, $segno ) ) ) {
			wp_schedule_single_event( time(), 'ssfa_ordine_quantita', array( $id, $segno ) );
		}
	}

	/** Esegue lo scalo (-1) o il ripristino (+1) su Amazon per le righe dell'ordine. */
	public static function esegui( $order_id, $segno ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$fatto = (bool) $order->get_meta( '_ssfa_scalato' );
		if ( ( $segno < 0 && $fatto ) || ( $segno > 0 && ! $fatto ) ) {
			return; // già scalato, oppure niente da rimettere
		}
		if ( $segno < 0 ) {
			$order->update_meta_data( '_ssfa_scalato', current_time( 'mysql' ) );
		} else {
			$order->delete_meta_data( '_ssfa_scalato' );
		}
		$order->save();

		$listings = get_option( 'ssfa_listings', array() );
		foreach ( $order->get_items() as $item ) {
			$p   = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$sku = $p ? $p->get_sku() : '';
			$l   = $listings[ $sku ] ?? null;
			if ( ! $l || 0 === stripos( (string) $l['channel'], 'AMAZON' ) || 'off' === SSFA_Sync::mode_for( $p ) ) {
				continue; // non collegato, FBA (magazzino Amazon) o sincronizzazione spenta
			}
			self::cambia( $sku, $segno * (int) $item->get_quantity(), $order_id, $p );
		}
	}

	/** Cambia la quantità su Amazon di $delta pezzi e riallinea il sito al nuovo valore. */
	public static function cambia( $sku, $delta, $order_id, $p ) {
		$r      = SSFA_API::get_listing( $sku, 'summaries,fulfillmentAvailability' );
		$attuale = null;
		foreach ( (array) ( is_wp_error( $r ) ? array() : ( $r['body']['fulfillmentAvailability'] ?? array() ) ) as $fa ) {
			if ( 'DEFAULT' === ( $fa['fulfillmentChannelCode'] ?? '' ) && isset( $fa['quantity'] ) ) {
				$attuale = (int) $fa['quantity'];
			}
		}
		$tipo = is_wp_error( $r ) ? '' : ( $r['body']['summaries'][0]['productType'] ?? '' );
		$dir  = $delta < 0 ? 'Ordine sito → Amazon' : 'Ordine annullato → Amazon';
		if ( null === $attuale || ! $tipo ) {
			SSFA_Sync::log(
				array(
					'sku'    => $sku,
					'pid'    => $p->get_id(),
					'dir'    => $dir,
					'result' => 'Ordine #' . $order_id . ': quantità Amazon non leggibile, non cambiata. ' . ( is_wp_error( $r ) || 200 !== $r['code'] ? SSFA_API::error_text( $r ) : '' ),
				)
			);
			return false;
		}
		$nuova = max( 0, $attuale + $delta );
		$res   = SSFA_API::patch_quantity( $sku, $tipo, $nuova );
		$ok    = ! is_wp_error( $res ) && 200 === $res['code'] && 'ACCEPTED' === ( $res['body']['status'] ?? '' );
		if ( $ok ) {
			$listings = get_option( 'ssfa_listings', array() );
			if ( isset( $listings[ $sku ] ) ) {
				$listings[ $sku ]['qty'] = (string) $nuova;
				update_option( 'ssfa_listings', $listings, false );
			}
			// Amazon comanda: il sito si allinea alla nuova quantità di Amazon.
			if ( ! empty( ssfa_settings()['stock_sync'] ) && $p->managing_stock() && (int) $p->get_stock_quantity() !== $nuova ) {
				wc_update_product_stock( $p, $nuova, 'set' );
			}
		}
		SSFA_Sync::log(
			array(
				'sku'    => $sku,
				'pid'    => $p->get_id(),
				'dir'    => $dir,
				'result' => 'Ordine #' . $order_id . ': quantità Amazon ' . $attuale . ' → ' . $nuova . ( $ok ? '' : ' NON riuscito: ' . SSFA_API::error_text( $res ) ),
			)
		);
		return $ok;
	}

	/**
	 * Imposta a mano la quantità su Amazon (offerte spedite dal venditore) e allinea il sito.
	 *
	 * @return true|WP_Error
	 */
	public static function imposta( $sku, $qty ) {
		$l = get_option( 'ssfa_listings', array() )[ $sku ] ?? null;
		if ( ! $l ) {
			return new WP_Error( 'ssfa_qta', 'SKU non trovato.' );
		}
		if ( 0 === stripos( (string) $l['channel'], 'AMAZON' ) ) {
			return new WP_Error( 'ssfa_qta', 'Offerta FBA: la quantità la decide il magazzino Amazon (invia una spedizione da Seller Central).' );
		}
		$tipo = $l['product_type'] ?? '';
		if ( ! $tipo ) {
			$tipo = SSFA_Sync::fetch_product_type( $sku );
			if ( is_wp_error( $tipo ) ) {
				return $tipo;
			}
		}
		$qty = max( 0, (int) $qty );
		$res = SSFA_API::patch_quantity( $sku, $tipo, $qty );
		if ( is_wp_error( $res ) || 200 !== $res['code'] || 'ACCEPTED' !== ( $res['body']['status'] ?? '' ) ) {
			return new WP_Error( 'ssfa_qta', SSFA_API::error_text( $res ) );
		}
		$elenco                        = get_option( 'ssfa_listings', array() );
		$prima                         = $elenco[ $sku ]['qty'];
		$elenco[ $sku ]['qty']          = (string) $qty;
		$elenco[ $sku ]['product_type'] = $tipo;
		update_option( 'ssfa_listings', $elenco, false );
		$pid = wc_get_product_id_by_sku( $sku );
		$p   = $pid ? wc_get_product( $pid ) : null;
		if ( $p && ! empty( ssfa_settings()['stock_sync'] ) && 'off' !== SSFA_Sync::mode_for( $p ) ) {
			$p->set_manage_stock( true );
			$p->set_stock_quantity( $qty );
			$p->save();
		}
		SSFA_Sync::log(
			array(
				'sku'    => $sku,
				'pid'    => (int) $pid,
				'dir'    => 'Quantità a mano → Amazon',
				'result' => 'Quantità ' . $prima . ' → ' . $qty . ( $p ? ' (anche sul sito)' : '' ),
			)
		);
		return true;
	}
}
