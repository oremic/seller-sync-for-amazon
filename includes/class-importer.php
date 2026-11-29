<?php
/**
 * Crea un prodotto WooCommerce (in bozza) partendo da un'offerta Amazon.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Importer {

	const MAX_IMAGES = 6;

	/**
	 * @return int|WP_Error  ID del prodotto creato.
	 */
	public static function import( $sku ) {
		$listings = get_option( 'ssfa_listings', array() );
		if ( empty( $listings[ $sku ] ) ) {
			return new WP_Error( 'ssfa_import', 'SKU non presente nell\'elenco Amazon: aggiorna l\'elenco.' );
		}
		if ( wc_get_product_id_by_sku( $sku ) ) {
			return new WP_Error( 'ssfa_import', 'Esiste già un prodotto con SKU ' . $sku . '.' );
		}
		@set_time_limit( 120 );
		$l = $listings[ $sku ];

		// 1) Dati della propria offerta (titolo, descrizione, punti elenco, tipo prodotto).
		$res = SSFA_API::get_listing( $sku, 'summaries,attributes' );
		if ( is_wp_error( $res ) || 200 !== $res['code'] ) {
			return new WP_Error( 'ssfa_import', 'Lettura offerta Amazon fallita: ' . SSFA_API::error_text( $res ) );
		}
		$attr = $res['body']['attributes'] ?? array();
		$sum  = $res['body']['summaries'][0] ?? array();
		$asin = $sum['asin'] ?? $l['asin'];

		// 2) Dati di catalogo (immagini ad alta risoluzione, attributi di riserva).
		$cat = array();
		if ( $asin ) {
			$c = SSFA_API::get_catalog_item( $asin );
			if ( ! is_wp_error( $c ) && 200 === $c['code'] ) {
				$cat = $c['body'];
			}
		}
		$cattr = $cat['attributes'] ?? array();

		$title   = self::first( $attr, 'item_name' ) ?: self::first( $cattr, 'item_name' ) ?: ( $sum['itemName'] ?? $l['title'] );
		$desc    = self::first( $attr, 'product_description' ) ?: self::first( $cattr, 'product_description' );
		$bullets = self::all( $attr, 'bullet_point' ) ?: self::all( $cattr, 'bullet_point' );
		$ean     = self::ean( $attr ) ?: self::ean_catalog( $cat );

		$s       = ssfa_settings();
		$product = new WC_Product_Simple();
		$product->set_name( wp_strip_all_tags( $title ) );
		$product->set_status( 'draft' );
		$product->set_description( wp_kses_post( $desc ) );
		if ( $bullets ) {
			$short = '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $bullets ) ) . '</li></ul>';
			$product->set_short_description( $short );
		}
		if ( null !== $l['price'] ) {
			$product->set_regular_price( (string) round( $l['price'] * ( 1 + (float) $s['markup'] / 100 ), 2 ) );
		}
		try {
			$product->set_sku( $sku );
		} catch ( WC_Data_Exception $e ) {
			return new WP_Error( 'ssfa_import', 'SKU non valido: ' . $e->getMessage() );
		}
		if ( $ean && method_exists( $product, 'set_global_unique_id' ) ) {
			try {
				$product->set_global_unique_id( $ean );
			} catch ( WC_Data_Exception $e ) {
				// EAN già usato da un altro prodotto: lo saltiamo.
				unset( $e );
			}
		}
		$product->update_meta_data( '_ssfa_asin', $asin );
		// Categoria: decisa dal profilo del negozio (filtro), altrimenti nessuna.
		$cat_ids = array_filter( array_map( 'intval', (array) apply_filters( 'ssfa_import_categorie', array(), $title, $cat ) ) );
		if ( $cat_ids ) {
			$product->set_category_ids( $cat_ids );
		}
		$pid = $product->save();

		// 3) Immagini.
		$urls = self::image_urls( $cat );
		if ( ! $urls && ! empty( $sum['mainImage']['link'] ) ) {
			$urls = array( $sum['mainImage']['link'] );
		}
		$ids = self::sideload( $urls, $pid, $title );
		if ( $ids ) {
			$product->set_image_id( array_shift( $ids ) );
			$product->set_gallery_image_ids( $ids );
			$product->save();
		}

		// Memorizza il tipo prodotto per i futuri aggiornamenti di prezzo.
		if ( ! empty( $sum['productType'] ) ) {
			$listings[ $sku ]['product_type'] = $sum['productType'];
			update_option( 'ssfa_listings', $listings, false );
		}

		SSFA_Sync::log(
			array(
				'sku'    => $sku,
				'pid'    => $pid,
				'dir'    => 'Import da Amazon',
				'new'    => $product->get_regular_price(),
				'result' => 'Prodotto creato in bozza (' . count( $urls ) . ' immagini trovate)',
			)
		);
		return $pid;
	}

	/* ---------- Utilità lettura attributi Amazon ---------- */

	private static function first( $attr, $key ) {
		if ( empty( $attr[ $key ] ) ) {
			return '';
		}
		foreach ( $attr[ $key ] as $v ) {
			if ( isset( $v['value'] ) && ( empty( $v['language_tag'] ) || 0 === strpos( $v['language_tag'], 'it' ) ) ) {
				return (string) $v['value'];
			}
		}
		return (string) ( $attr[ $key ][0]['value'] ?? '' );
	}

	private static function all( $attr, $key ) {
		$out = array();
		foreach ( (array) ( $attr[ $key ] ?? array() ) as $v ) {
			if ( isset( $v['value'] ) && ( empty( $v['language_tag'] ) || 0 === strpos( $v['language_tag'], 'it' ) ) ) {
				$out[] = (string) $v['value'];
			}
		}
		return $out;
	}

	private static function ean( $attr ) {
		foreach ( (array) ( $attr['externally_assigned_product_identifier'] ?? array() ) as $v ) {
			if ( in_array( strtolower( $v['type'] ?? '' ), array( 'ean', 'gtin', 'upc' ), true ) && ! empty( $v['value'] ) ) {
				return preg_replace( '/\D/', '', $v['value'] );
			}
		}
		return '';
	}

	private static function ean_catalog( $cat ) {
		foreach ( (array) ( $cat['identifiers'] ?? array() ) as $mk ) {
			foreach ( (array) ( $mk['identifiers'] ?? array() ) as $id ) {
				if ( in_array( strtoupper( $id['identifierType'] ?? '' ), array( 'EAN', 'GTIN', 'UPC' ), true ) ) {
					return preg_replace( '/\D/', '', $id['identifier'] );
				}
			}
		}
		return '';
	}

	/** Per ogni variante (MAIN, PT01…) tiene l'immagine più grande. */
	private static function image_urls( $cat ) {
		$best = array();
		foreach ( (array) ( $cat['images'] ?? array() ) as $mk ) {
			foreach ( (array) ( $mk['images'] ?? array() ) as $img ) {
				$v    = $img['variant'] ?? 'X';
				$size = (int) ( $img['width'] ?? 0 ) * (int) ( $img['height'] ?? 0 );
				if ( ! isset( $best[ $v ] ) || $size > $best[ $v ]['size'] ) {
					$best[ $v ] = array(
						'size' => $size,
						'link' => $img['link'],
					);
				}
			}
			break; // basta il primo marketplace
		}
		uksort( $best, fn( $a, $b ) => ( 'MAIN' === $a ? -1 : ( 'MAIN' === $b ? 1 : strcmp( $a, $b ) ) ) );
		return array_slice( array_column( $best, 'link' ), 0, self::MAX_IMAGES );
	}

	private static function sideload( $urls, $pid, $title ) {
		if ( ! $urls ) {
			return array();
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$ids = array();
		foreach ( $urls as $u ) {
			if ( 0 !== strpos( $u, 'https://' ) ) {
				continue;
			}
			$id = media_sideload_image( $u, $pid, $title, 'id' );
			if ( ! is_wp_error( $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}
}
