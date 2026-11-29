<?php
/**
 * Crea su Amazon un prodotto presente sul sito.
 * - EAN già nel catalogo Amazon  -> solo la propria offerta su quell'ASIN.
 * - Prodotto nuovo               -> scheda completa partendo da una propria scheda "modello".
 * Sempre possibile la sola verifica (Amazon controlla senza pubblicare).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Creator {

	/** Attributi del modello da NON copiare (identità del prodotto, offerta, varianti). */
	const ESCLUDI = array(
		'merchant_suggested_asin',
		'externally_assigned_product_identifier',
		'item_name',
		'product_description',
		'bullet_point',
		'main_product_image_locator',
		'swatch_product_image_locator',
		'purchasable_offer',
		'fulfillment_availability',
		'list_price',
		'child_parent_sku_relationship',
		'parentage_level',
		'variation_theme',
		'skip_offer',
		'generic_keyword',
	);

	/** Dati proposti per il modulo, presi dal prodotto del sito. */
	public static function defaults( $pid ) {
		$p = wc_get_product( $pid );
		if ( ! $p ) {
			return null;
		}
		$name = $p->get_name();
		preg_match( '/(\d{2})\s*x\s*(\d{2})\s*x\s*(\d+)/i', $name, $d );
		$ean  = method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : '';
		$base = preg_replace( '/[^A-Za-z0-9]+/', '_', $d ? $d[1] . 'x' . $d[2] : $p->get_slug() );
		// Punti elenco: quelli della descrizione breve, altrimenti proposti in automatico.
		preg_match_all( '/<li[^>]*>(.*?)<\/li>/is', $p->get_short_description(), $li );
		$punti = array_filter( array_map( fn( $b ) => trim( wp_strip_all_tags( $b ) ), $li[1] ) );
		// Se il sito non ha punti elenco, il profilo del negozio può proporli (filtro).
		if ( ! $punti ) {
			$punti = array_filter( (array) apply_filters( 'ssfa_punti_elenco', array(), $p ) );
		}
		$modello = self::modello_suggerito( $name );
		$base_id = self::dati_base( $modello, $name );
		return $base_id + array(
			'punti'     => implode( "\n", array_slice( $punti, 0, 5 ) ),
			'modelnum'  => '',
			'sku'       => $p->get_sku() ? $p->get_sku() : apply_filters( 'ssfa_prefisso_sku', 'SITO_' ) . substr( trim( $base, '_' ), 0, 20 ) . '_' . $pid,
			'titolo'    => $name,
			'ean'       => $ean,
			'prezzo'    => $p->get_regular_price(),
			'quantita'  => $p->managing_stock() ? max( 0, (int) $p->get_stock_quantity() ) : ( $p->is_in_stock() ? 5 : 0 ),
			'pezzi'     => max( 1, SSFA_Sync::pezzi( $name ) ),
			'lunghezza' => $d ? $d[1] : '',
			'larghezza' => $d ? $d[2] : '',
			'altezza'   => $d ? $d[3] : '',
			'peso'      => $p->get_weight(),
			'modello'   => $modello,
			// Foto principale per Amazon: deve avere fondo bianco, senza scritte né loghi (filtro ssfa_foto_principale).
			'foto'      => (int) apply_filters( 'ssfa_foto_principale', (int) $p->get_image_id(), $p ),
		);
	}

	/**
	 * Copia JPG della foto su fondo bianco pieno, quadrata 2000 px (le PNG trasparenti su Amazon diventano nere).
	 *
	 * @return string URL (vuoto se non riesce).
	 */
	public static function foto_amazon( $att_id ) {
		$file = get_attached_file( $att_id );
		$up   = wp_upload_dir();
		$rel  = '/ssfa-amazon/' . (int) $att_id . '_main.jpg';
		if ( file_exists( $up['basedir'] . $rel ) ) {
			return $up['baseurl'] . $rel;
		}
		$src = $file && function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( (string) file_get_contents( $file ) ) : false; // phpcs:ignore
		if ( ! $src ) {
			return '';
		}
		$w = imagesx( $src );
		$h = imagesy( $src );
		$l = 2000;
		$c = imagecreatetruecolor( $l, $l );
		imagefill( $c, 0, 0, imagecolorallocate( $c, 255, 255, 255 ) );
		$k = min( $l * 0.92 / $w, $l * 0.92 / $h );
		imagecopyresampled( $c, $src, (int) ( ( $l - $w * $k ) / 2 ), (int) ( ( $l - $h * $k ) / 2 ), 0, 0, (int) ( $w * $k ), (int) ( $h * $k ), $w, $h );
		wp_mkdir_p( $up['basedir'] . '/ssfa-amazon' );
		$ok = imagejpeg( $c, $up['basedir'] . $rel, 92 );
		imagedestroy( $src );
		imagedestroy( $c );
		return $ok ? $up['baseurl'] . $rel : '';
	}

	/**
	 * Marca, produttore, materiale e paese di origine: dal catalogo Amazon del prodotto modello,
	 * altrimenti valori predefiniti (modificabili nel modulo).
	 */
	public static function dati_base( $modello_sku, $name ) {
		$out = apply_filters(
			'ssfa_dati_base',
			array(
				'marca'      => '',
				'produttore' => '',
				'materiale'  => '',
				'origine'    => '',
			),
			$name
		);
		$l = get_option( 'ssfa_listings', array() )[ $modello_sku ] ?? null;
		if ( empty( $l['asin'] ) ) {
			return $out;
		}
		$cache = get_transient( 'ssfa_cat_' . $l['asin'] );
		if ( false === $cache ) {
			$c     = SSFA_API::get_catalog_item( $l['asin'] );
			$cache = ( ! is_wp_error( $c ) && 200 === $c['code'] ) ? (array) ( $c['body']['attributes'] ?? array() ) : array();
			set_transient( 'ssfa_cat_' . $l['asin'], $cache, DAY_IN_SECONDS );
		}
		foreach ( array( 'marca' => 'brand', 'produttore' => 'manufacturer', 'materiale' => 'material', 'origine' => 'country_of_origin' ) as $k => $a ) {
			if ( ! empty( $cache[ $a ][0]['value'] ) && is_string( $cache[ $a ][0]['value'] ) ) {
				$out[ $k ] = $cache[ $a ][0]['value'];
			}
		}
		return $out;
	}

	/** Gruppo del prodotto (es. materiale): il modello si cerca nello stesso gruppo. Vuoto = tutti. */
	public static function gruppo( $name ) {
		return (string) apply_filters( 'ssfa_gruppo', '', $name );
	}

	/** Propria scheda Amazon più simile (stesso gruppo), da usare come modello. */
	public static function modello_suggerito( $name ) {
		$gruppo = self::gruppo( $name );
		$best   = '';
		$max  = -1;
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			if ( 'active' !== strtolower( $l['status'] ) || self::gruppo( $l['title'] ) !== $gruppo ) {
				continue;
			}
			similar_text( mb_strtolower( $name ), mb_strtolower( $l['title'] ), $pct );
			if ( 0 === stripos( (string) $l['channel'], 'AMAZON' ) ) {
				$pct -= 30; // le offerte FBA hanno pochi dati propri: meglio un modello spedito dal venditore
			}
			if ( $pct > $max ) {
				$max  = $pct;
				$best = $sku;
			}
		}
		return $best;
	}

	/** Cerca l'EAN nel catalogo Amazon. Restituisce array( asin, tipo, titolo ) o null. */
	public static function trova_ean( $ean ) {
		if ( ! preg_match( '/^\d{8,14}$/', $ean ) ) {
			return null;
		}
		$r = SSFA_API::search_catalog_ean( $ean );
		if ( is_wp_error( $r ) || 200 !== $r['code'] || empty( $r['body']['items'][0]['asin'] ) ) {
			return null;
		}
		$it = $r['body']['items'][0];
		return array(
			'asin'   => $it['asin'],
			'tipo'   => $it['productTypes'][0]['productType'] ?? '',
			'titolo' => $it['summaries'][0]['itemName'] ?? '',
		);
	}

	/**
	 * Prepara e invia la scheda. $preview = true: solo verifica.
	 *
	 * @return array( 'ok' => bool, 'stato' => string, 'issues' => array, 'modo' => string ) | WP_Error
	 */
	public static function invia( $pid, $in, $preview = true ) {
		$p = wc_get_product( $pid );
		if ( ! $p ) {
			return new WP_Error( 'ssfa_crea', 'Prodotto del sito non trovato.' );
		}
		$s   = ssfa_settings();
		$mk  = $s['marketplace_id'];
		$sku = trim( $in['sku'] );
		if ( '' === $sku || ! preg_match( '/^[A-Za-z0-9._\-]{1,40}$/', $sku ) ) {
			return new WP_Error( 'ssfa_crea', 'SKU non valido: usa lettere, numeri, _ - . (max 40).' );
		}
		$listings = get_option( 'ssfa_listings', array() );
		if ( isset( $listings[ $sku ] ) && wc_get_product_id_by_sku( $sku ) !== (int) $pid ) {
			return new WP_Error( 'ssfa_crea', 'Lo SKU ' . $sku . ' esiste già su Amazon per un altro prodotto.' );
		}
		$prezzo = round( (float) str_replace( ',', '.', $in['prezzo'] ), 2 );
		if ( $prezzo <= 0 ) {
			return new WP_Error( 'ssfa_crea', 'Indica un prezzo valido.' );
		}

		$offerta = array(
			'condition_type'           => array( array( 'value' => 'new_new', 'marketplace_id' => $mk ) ),
			'purchasable_offer'        => array(
				array(
					'marketplace_id' => $mk,
					'currency'       => 'EUR',
					'our_price'      => array( array( 'schedule' => array( array( 'value_with_tax' => $prezzo ) ) ) ),
				),
			),
			'fulfillment_availability' => array(
				array(
					'fulfillment_channel_code' => 'DEFAULT',
					'quantity'                 => max( 0, (int) $in['quantita'] ),
				),
			),
		);

		// Caso 1: l'EAN esiste già su Amazon -> solo offerta.
		$trovato = $in['ean'] ? self::trova_ean( $in['ean'] ) : null;
		if ( $trovato && $trovato['tipo'] ) {
			$attr                            = $offerta;
			$attr['merchant_suggested_asin'] = array( array( 'value' => $trovato['asin'], 'marketplace_id' => $mk ) );
			$tipo                            = $trovato['tipo'];
			$req                             = 'LISTING_OFFER_ONLY';
			$modo                            = 'Offerta su prodotto Amazon esistente (ASIN ' . $trovato['asin'] . ')';
		} else {
			// Caso 2: prodotto nuovo, partendo dalla scheda modello.
			if ( empty( $in['modello'] ) ) {
				return new WP_Error( 'ssfa_crea', 'Scegli una tua scheda Amazon da usare come modello.' );
			}
			$m = SSFA_API::get_listing( $in['modello'], 'summaries,attributes' );
			if ( is_wp_error( $m ) || 200 !== $m['code'] ) {
				return new WP_Error( 'ssfa_crea', 'Lettura scheda modello fallita: ' . SSFA_API::error_text( $m ) );
			}
			$tipo = $m['body']['summaries'][0]['productType'] ?? '';
			$attr = array();
			foreach ( (array) ( $m['body']['attributes'] ?? array() ) as $k => $v ) {
				if ( ! in_array( $k, self::ESCLUDI, true ) && 0 !== strpos( $k, 'other_product_image_locator' ) ) {
					$attr[ $k ] = $v;
				}
			}
			$lang = array(
				'marketplace_id' => $mk,
				'language_tag'   => 'it_IT',
			);
			$attr['item_name'] = array( array( 'value' => mb_substr( wp_strip_all_tags( $in['titolo'] ), 0, 200 ) ) + $lang );
			$desc              = trim( preg_replace( "/\n{3,}/", "\n\n", wp_strip_all_tags( str_replace( array( '<br>', '<br/>', '<br />', '</p>' ), "\n", $p->get_description() ) ) ) );
			if ( $desc ) {
				$attr['product_description'] = array( array( 'value' => mb_substr( $desc, 0, 2000 ) ) + $lang );
			}
			$bullets = array_slice( array_filter( array_map( 'trim', preg_split( '/\r\n|\n|\r/', (string) $in['punti'] ) ) ), 0, 5 );
			if ( $bullets ) {
				$attr['bullet_point'] = array_map( fn( $b ) => array( 'value' => mb_substr( $b, 0, 500 ) ) + $lang, array_values( $bullets ) );
			}
			if ( $in['ean'] ) {
				$attr['externally_assigned_product_identifier'] = array(
					array(
						'type'           => 'ean',
						'value'          => preg_replace( '/\D/', '', $in['ean'] ),
						'marketplace_id' => $mk,
					),
				);
			}
			// Immagini del sito (principale + galleria, max 9).
			$imgs = array_values( array_unique( array_filter( array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) ) ) );
			// La foto scelta come principale va per prima (le altre, anche con scritte, restano secondarie).
			$main = (int) ( $in['foto'] ?? 0 );
			if ( $main && in_array( $main, $imgs, true ) ) {
				$imgs = array_merge( array( $main ), array_values( array_diff( $imgs, array( $main ) ) ) );
			}
			$i = 0;
			foreach ( $imgs as $img ) {
				$url = 0 === $i ? self::foto_amazon( $img ) : '';
				$url = $url ? $url : wp_get_attachment_url( $img );
				if ( ! $url ) {
					continue;
				}
				$key          = 0 === $i ? 'main_product_image_locator' : 'other_product_image_locator_' . $i;
				$attr[ $key ] = array( array( 'media_location' => $url, 'marketplace_id' => $mk ) );
				if ( ++$i > 8 ) {
					break;
				}
			}
			// Numero di pezzi.
			$pezzi = max( 1, (int) $in['pezzi'] );
			foreach ( array( 'number_of_items', 'item_package_quantity', 'unit_count' ) as $k ) {
				if ( isset( $attr[ $k ][0]['value'] ) ) {
					$attr[ $k ][0]['value'] = $pezzi;
				}
			}
			// Misure del singolo articolo, se indicate.
			$dim = array_map( fn( $x ) => (float) str_replace( ',', '.', (string) $x ), array( $in['lunghezza'], $in['larghezza'], $in['altezza'] ) );
			if ( min( $dim ) > 0 ) {
				foreach ( array( 'item_dimensions', 'item_length_width_height', 'item_depth_width_height' ) as $k ) {
					if ( isset( $attr[ $k ][0] ) && is_array( $attr[ $k ][0] ) ) {
						$assi = array_values( array_intersect( array( 'length', 'depth', 'width', 'height' ), array_keys( $attr[ $k ][0] ) ) );
						foreach ( $assi as $n => $asse ) {
							if ( isset( $dim[ $n ] ) && is_array( $attr[ $k ][0][ $asse ] ) ) {
								$attr[ $k ][0][ $asse ] = array(
									'value' => $dim[ $n ],
									'unit'  => 'centimeters',
								);
							}
						}
					}
				}
			}
			$peso = (float) str_replace( ',', '.', (string) $in['peso'] );
			if ( $peso > 0 && isset( $attr['item_weight'][0] ) ) {
				$attr['item_weight'][0]['value'] = $peso;
				$attr['item_weight'][0]['unit']  = 'kilograms';
			}
			// Marca, produttore, materiale, origine: sempre dal modulo.
			if ( '' !== trim( (string) ( $in['marca'] ?? '' ) ) ) {
				$attr['brand'] = array( array( 'value' => $in['marca'] ) + $lang );
			}
			if ( '' !== trim( (string) ( $in['produttore'] ?? '' ) ) ) {
				$attr['manufacturer'] = array( array( 'value' => $in['produttore'] ) + $lang );
			}
			if ( '' !== trim( (string) ( $in['materiale'] ?? '' ) ) ) {
				$attr['material'] = array( array( 'value' => $in['materiale'] ) + $lang );
			}
			if ( preg_match( '/^[A-Za-z]{2}$/', (string) ( $in['origine'] ?? '' ) ) ) {
				$attr['country_of_origin'] = array( array( 'value' => strtoupper( $in['origine'] ), 'marketplace_id' => $mk ) );
			}
			// Campi obbligatori che il modello potrebbe non avere.
			$attr['model_number'] = array( array( 'value' => $in['modelnum'] ? $in['modelnum'] : $sku, 'marketplace_id' => $mk ) );
			if ( empty( $attr['supplier_declared_dg_hz_regulation'] ) ) {
				$attr['supplier_declared_dg_hz_regulation'] = array( array( 'value' => 'not_applicable', 'marketplace_id' => $mk ) );
			}
			$attr['list_price'] = array( array( 'value_with_tax' => $prezzo, 'currency' => 'EUR', 'marketplace_id' => $mk ) );
			$attr = array_merge( $attr, $offerta );
			$req  = 'LISTING';
			$modo = 'Nuovo prodotto su Amazon (modello: ' . $in['modello'] . ', tipo ' . $tipo . ')';
		}

		$r = SSFA_API::put_listing( $sku, $tipo, $req, $attr, $preview );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$stato  = $r['body']['status'] ?? '';
		$issues = (array) ( $r['body']['issues'] ?? array() );
		$errori = array_filter( $issues, fn( $x ) => 'ERROR' === ( $x['severity'] ?? '' ) );
		$http   = in_array( $r['code'], array( 200, 202 ), true );
		$ok     = $http && ! $errori && ( $preview ? in_array( $stato, array( 'VALID', 'ACCEPTED' ), true ) : 'ACCEPTED' === $stato );
		if ( ! $http && ! $issues ) {
			$issues[] = array(
				'severity' => 'ERROR',
				'message'  => SSFA_API::error_text( $r ),
			);
		}

		if ( $ok && ! $preview ) {
			// Collega subito il prodotto del sito e registra l'offerta.
			try {
				if ( $p->get_sku() !== $sku ) {
					$p->set_sku( $sku );
				}
				if ( ! empty( $trovato['asin'] ) ) {
					$p->update_meta_data( '_ssfa_asin', $trovato['asin'] );
				}
				$p->save();
			} catch ( WC_Data_Exception $e ) {
				$issues[] = array(
					'severity' => 'WARNING',
					'message'  => 'Inviato ad Amazon ma SKU non salvato sul sito: ' . $e->getMessage(),
				);
			}
			$listings[ $sku ] = array(
				'sku'          => $sku,
				'asin'         => $trovato['asin'] ?? '',
				'title'        => $in['titolo'],
				'price'        => $prezzo,
				'qty'          => (string) (int) $in['quantita'],
				'status'       => 'Active',
				'channel'      => 'DEFAULT',
				// Vuoto di proposito: Amazon può cambiare il tipo (es. SHEET_PAN -> BAKING_PAN);
				// verrà riletto da Amazon al primo aggiornamento di prezzo.
				'product_type' => '',
				'creato'       => time(),
			);
			update_option( 'ssfa_listings', $listings, false );
			SSFA_Sync::log(
				array(
					'sku'    => $sku,
					'pid'    => $pid,
					'dir'    => 'Creato su Amazon',
					'new'    => $prezzo,
					'result' => $modo . ' — Amazon: ' . $stato . ' (pubblicazione in elaborazione, può richiedere qualche ora)',
				)
			);
		}

		return array(
			'ok'     => $ok,
			'stato'  => $stato,
			'issues' => $issues,
			'modo'   => $modo,
		);
	}
}
