<?php
/**
 * Client minimo per Amazon Selling Partner API (SP-API).
 * Dal 2023 SP-API non richiede più la firma AWS: basta il token LWA.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_API {

	const LWA_URL = 'https://api.amazon.com/auth/o2/token';

	/**
	 * Restituisce un access token LWA valido (in cache per circa un'ora).
	 *
	 * @return string|WP_Error
	 */
	public static function token() {
		$cached = get_transient( 'ssfa_token' );
		if ( $cached ) {
			return $cached;
		}
		$s = ssfa_settings();
		if ( ! $s['client_id'] || ! $s['client_secret'] || ! $s['refresh_token'] ) {
			return new WP_Error( 'ssfa_config', 'Credenziali Amazon mancanti: compila Impostazioni.' );
		}
		$r = wp_remote_post(
			self::LWA_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $s['refresh_token'],
					'client_id'     => $s['client_id'],
					'client_secret' => $s['client_secret'],
				),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$b = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $b['access_token'] ) ) {
			$msg = isset( $b['error_description'] ) ? $b['error_description'] : ( isset( $b['error'] ) ? $b['error'] : 'risposta non valida' );
			return new WP_Error( 'ssfa_lwa', 'Login Amazon (LWA) fallito: ' . $msg );
		}
		$ttl = max( 60, (int) ( $b['expires_in'] ?? 3600 ) - 120 );
		set_transient( 'ssfa_token', $b['access_token'], $ttl );
		return $b['access_token'];
	}

	/**
	 * Chiamata generica SP-API.
	 *
	 * @return array|WP_Error  array( 'code' => int, 'body' => array )
	 */
	public static function request( $method, $path, $query = array(), $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$s   = ssfa_settings();
		$url = rtrim( $s['endpoint'], '/' ) . $path;
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array(
				'x-amz-access-token' => $token,
				'content-type'       => 'application/json',
				'accept'             => 'application/json',
				'user-agent'         => 'SellerSyncForAmazon/' . SSFA_VERSION . ' (Language=PHP)',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		for ( $try = 0; $try < 3; $try++ ) {
			$r = wp_remote_request( $url, $args );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			if ( 429 !== $code ) {
				break;
			}
			sleep( 2 ); // limite di chiamate superato: attesa breve e nuovo tentativo
		}
		if ( 403 === $code ) {
			delete_transient( 'ssfa_token' );
		}
		$decoded = json_decode( wp_remote_retrieve_body( $r ), true );
		return array(
			'code' => $code,
			'body' => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Estrae un messaggio d'errore leggibile da una risposta SP-API.
	 */
	public static function error_text( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res->get_error_message();
		}
		$parts = array( 'HTTP ' . $res['code'] );
		foreach ( (array) ( $res['body']['errors'] ?? array() ) as $e ) {
			$parts[] = trim( ( $e['code'] ?? '' ) . ' ' . ( $e['message'] ?? '' ) );
		}
		foreach ( (array) ( $res['body']['issues'] ?? array() ) as $e ) {
			$parts[] = trim( ( $e['severity'] ?? '' ) . ' ' . ( $e['message'] ?? '' ) );
		}
		return implode( ' | ', $parts );
	}

	/** Test connessione: elenca i marketplace dell'account. */
	public static function marketplaces() {
		return self::request( 'GET', '/sellers/v1/marketplaceParticipations' );
	}

	/** Chiede ad Amazon il report con tutte le offerte del venditore. */
	public static function create_listings_report() {
		$s = ssfa_settings();
		return self::request(
			'POST',
			'/reports/2021-06-30/reports',
			array(),
			array(
				'reportType'     => 'GET_MERCHANT_LISTINGS_ALL_DATA',
				'marketplaceIds' => array( $s['marketplace_id'] ),
			)
		);
	}

	public static function get_report( $report_id ) {
		return self::request( 'GET', '/reports/2021-06-30/reports/' . rawurlencode( $report_id ) );
	}

	/**
	 * Scarica il contenuto (TSV) di un documento report.
	 *
	 * @return string|WP_Error
	 */
	public static function download_report_document( $document_id ) {
		$res = self::request( 'GET', '/reports/2021-06-30/documents/' . rawurlencode( $document_id ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res['code'] || empty( $res['body']['url'] ) ) {
			return new WP_Error( 'ssfa_doc', 'Documento report non disponibile: ' . self::error_text( $res ) );
		}
		$r = wp_remote_get( $res['body']['url'], array( 'timeout' => 25 ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$data = wp_remote_retrieve_body( $r );
		// Decomprime solo se è davvero gzip (a volte WordPress lo ha già decompresso).
		if ( "\x1f\x8b" === substr( $data, 0, 2 ) ) {
			$data = gzdecode( $data );
			if ( false === $data ) {
				return new WP_Error( 'ssfa_gzip', 'Impossibile decomprimere il report.' );
			}
		}
		if ( ! mb_check_encoding( $data, 'UTF-8' ) ) {
			$data = mb_convert_encoding( $data, 'UTF-8', 'Windows-1252' );
		}
		return $data;
	}

	/** Dettaglio di una propria offerta (tipo prodotto, attributi, prezzo). */
	public static function get_listing( $sku, $included = 'summaries,attributes,offers' ) {
		$s = ssfa_settings();
		return self::request(
			'GET',
			'/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ) . '/' . rawurlencode( $sku ),
			array(
				'marketplaceIds' => $s['marketplace_id'],
				'includedData'   => $included,
				'issueLocale'    => 'it_IT',
			)
		);
	}

	/** Aggiorna il prezzo di un'offerta su Amazon (IVA inclusa). */
	public static function patch_price( $sku, $product_type, $price ) {
		$s = ssfa_settings();
		return self::request(
			'PATCH',
			'/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ) . '/' . rawurlencode( $sku ),
			array(
				'marketplaceIds' => $s['marketplace_id'],
				'issueLocale'    => 'it_IT',
			),
			array(
				'productType' => $product_type,
				'patches'     => array(
					array(
						'op'    => 'replace',
						'path'  => '/attributes/purchasable_offer',
						'value' => array(
							array(
								'marketplace_id' => $s['marketplace_id'],
								'currency'       => 'EUR',
								'our_price'      => array(
									array(
										'schedule' => array(
											array( 'value_with_tax' => round( (float) $price, 2 ) ),
										),
									),
								),
							),
						),
					),
				),
			)
		);
	}

	/** Imposta la quantità di un'offerta spedita dal venditore (non FBA). */
	public static function patch_quantity( $sku, $product_type, $qty ) {
		$s = ssfa_settings();
		return self::request(
			'PATCH',
			'/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ) . '/' . rawurlencode( $sku ),
			array(
				'marketplaceIds' => $s['marketplace_id'],
				'issueLocale'    => 'it_IT',
			),
			array(
				'productType' => $product_type,
				'patches'     => array(
					array(
						'op'    => 'replace',
						'path'  => '/attributes/fulfillment_availability',
						'value' => array(
							array(
								'fulfillment_channel_code' => 'DEFAULT',
								'quantity'                 => max( 0, (int) $qty ),
							),
						),
					),
				),
			)
		);
	}

	/** Cambia il titolo di un'offerta. $preview = true: Amazon controlla soltanto. */
	public static function patch_title( $sku, $product_type, $title, $preview = true ) {
		$s     = ssfa_settings();
		$query = array(
			'marketplaceIds' => $s['marketplace_id'],
			'issueLocale'    => 'it_IT',
		);
		if ( $preview ) {
			$query['mode'] = 'VALIDATION_PREVIEW';
		}
		return self::request(
			'PATCH',
			'/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ) . '/' . rawurlencode( $sku ),
			$query,
			array(
				'productType' => $product_type,
				'patches'     => array(
					array(
						'op'    => 'replace',
						'path'  => '/attributes/item_name',
						'value' => array(
							array(
								'value'          => $title,
								'language_tag'   => 'it_IT',
								'marketplace_id' => $s['marketplace_id'],
							),
						),
					),
				),
			)
		);
	}

	/** Cerca nel catalogo Amazon un prodotto tramite EAN. */
	public static function search_catalog_ean( $ean ) {
		$s = ssfa_settings();
		return self::request(
			'GET',
			'/catalog/2022-04-01/items',
			array(
				'identifiers'     => $ean,
				'identifiersType' => 'EAN',
				'marketplaceIds'  => $s['marketplace_id'],
				'includedData'    => 'summaries,productTypes',
				'locale'          => 'it_IT',
			)
		);
	}

	/**
	 * Crea o sostituisce una propria offerta/scheda su Amazon.
	 * $preview = true: Amazon controlla soltanto (VALIDATION_PREVIEW), non pubblica nulla.
	 */
	public static function put_listing( $sku, $product_type, $requirements, $attributes, $preview = true ) {
		$s     = ssfa_settings();
		$query = array(
			'marketplaceIds' => $s['marketplace_id'],
			'issueLocale'    => 'it_IT',
		);
		if ( $preview ) {
			$query['mode'] = 'VALIDATION_PREVIEW';
		}
		return self::request(
			'PUT',
			'/listings/2021-08-01/items/' . rawurlencode( $s['seller_id'] ) . '/' . rawurlencode( $sku ),
			$query,
			array(
				'productType'  => $product_type,
				'requirements' => $requirements,
				'attributes'   => $attributes,
			)
		);
	}

	/** Dati di catalogo (immagini, titolo, attributi) di un ASIN. */
	public static function get_catalog_item( $asin ) {
		$s = ssfa_settings();
		return self::request(
			'GET',
			'/catalog/2022-04-01/items/' . rawurlencode( $asin ),
			array(
				'marketplaceIds' => $s['marketplace_id'],
				'includedData'   => 'attributes,images,summaries,identifiers',
				'locale'         => 'it_IT',
			)
		);
	}
}
