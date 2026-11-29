<?php
/**
 * Generatore di contenuti A+ (Amazon) per i prodotti collegati.
 * Carica le foto del sito impaginate alle misure richieste da Amazon; testi, immagini della
 * libreria A+ e tabella di confronto si possono personalizzare con i filtri ssfa_aplus_*.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Aplus {

	const RESOURCE = 'aplus/2020-11-01/contentDocuments';

	/* ---------- Dati prodotto ---------- */

	/**
	 * Prodotti attivi collegati, uno per ASIN.
	 * Il filtro ssfa_aplus_idoneo permette di escludere accessori o prodotti senza A+.
	 */
	public static function prodotti() {
		$out = array();
		foreach ( get_option( 'ssfa_listings', array() ) as $sku => $l ) {
			if ( empty( $l['asin'] ) || isset( $out[ $l['asin'] ] ) || 'active' !== strtolower( $l['status'] ) ) {
				continue;
			}
			$pid = wc_get_product_id_by_sku( $sku );
			$p   = $pid ? wc_get_product( $pid ) : null;
			if ( ! $p || 'publish' !== $p->get_status() || ! apply_filters( 'ssfa_aplus_idoneo', true, $p ) ) {
				continue;
			}
			$out[ $l['asin'] ] = array(
				'pid' => $pid,
				'sku' => $sku,
			);
		}
		return $out;
	}

	/** Informazioni sul prodotto (il profilo del negozio può aggiungerne con il filtro ssfa_aplus_info). */
	public static function info( $pid ) {
		$p     = wc_get_product( $pid );
		$info  = array(
			'nome'     => wp_trim_words( $p->get_name(), 10 ),
			'gruppo'   => SSFA_Creator::gruppo( $p->get_name() ),
			'immagini' => array_values( array_filter( array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) ) ),
			'punti'    => self::punti( $p ),
		);
		return apply_filters( 'ssfa_aplus_info', $info, $p );
	}

	/** Punti elenco della descrizione breve (<li>). */
	private static function punti( $p ) {
		preg_match_all( '/<li[^>]*>(.*?)<\/li>/is', $p->get_short_description(), $li );
		return array_values( array_filter( array_map( fn( $b ) => trim( wp_strip_all_tags( $b ) ), $li[1] ) ) );
	}

	/* ---------- Immagini ---------- */

	/** Crea un'immagine JPEG w x h su fondo bianco con la foto contenuta (senza tagliare il prodotto). */
	private static function prepara( $att_id, $w, $h ) {
		$src = get_attached_file( $att_id );
		if ( ! $src || ! file_exists( $src ) ) {
			return new WP_Error( 'ssfa_img', 'Immagine ' . $att_id . ' non trovata.' );
		}
		$dir = wp_upload_dir()['basedir'] . '/ssfa-aplus';
		wp_mkdir_p( $dir );
		$dst = "$dir/{$att_id}_{$w}x{$h}.jpg";
		if ( file_exists( $dst ) ) {
			return $dst;
		}
		$img = @imagecreatefromstring( file_get_contents( $src ) );
		if ( ! $img ) {
			return new WP_Error( 'ssfa_img', 'Formato immagine non leggibile: ' . basename( $src ) );
		}
		$sw     = imagesx( $img );
		$sh     = imagesy( $img );
		$canvas = imagecreatetruecolor( $w, $h );
		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 255, 255, 255 ) );
		$scala = min( ( $w * 0.92 ) / $sw, ( $h * 0.92 ) / $sh );
		$nw    = (int) round( $sw * $scala );
		$nh    = (int) round( $sh * $scala );
		imagecopyresampled( $canvas, $img, (int) ( ( $w - $nw ) / 2 ), (int) ( ( $h - $nh ) / 2 ), 0, 0, $nw, $nh, $sw, $sh );
		imagejpeg( $canvas, $dst, 90 );
		imagedestroy( $img );
		imagedestroy( $canvas );
		return $dst;
	}

	/** Carica un file nella libreria A+ di Amazon (con cache). Restituisce l'uploadDestinationId. */
	private static function carica( $att_id, $w, $h ) {
		$cache = get_option( 'ssfa_aplus_img', array() );
		$k     = "{$att_id}_{$w}x{$h}";
		if ( ! empty( $cache[ $k ] ) ) {
			return $cache[ $k ];
		}
		$file = self::prepara( $att_id, $w, $h );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$s   = ssfa_settings();
		$md5 = base64_encode( md5_file( $file, true ) );
		$r   = SSFA_API::request(
			'POST',
			'/uploads/2020-11-01/uploadDestinations/' . self::RESOURCE,
			array(
				'marketplaceIds' => $s['marketplace_id'],
				'contentMD5'     => $md5,
				'contentType'    => 'image/jpeg',
			)
		);
		if ( is_wp_error( $r ) || empty( $r['body']['payload']['url'] ) ) {
			return new WP_Error( 'ssfa_up', 'Destinazione caricamento non ottenuta: ' . SSFA_API::error_text( $r ) );
		}
		$pl = $r['body']['payload'];
		// Lo spazio A+ è un "POST con policy" S3: i parametri dell'URL vanno inviati come campi del modulo.
		$u = wp_parse_url( $pl['url'] );
		parse_str( $u['query'] ?? '', $campi );
		$b    = '----ssfa' . wp_generate_password( 16, false );
		$body = '';
		foreach ( $campi as $campo => $valore ) {
			$body .= "--$b\r\nContent-Disposition: form-data; name=\"$campo\"\r\n\r\n$valore\r\n";
		}
		$body .= "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"immagine.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n" . file_get_contents( $file ) . "\r\n--$b--\r\n";
		$put   = wp_remote_post(
			$u['scheme'] . '://' . $u['host'] . ( $u['path'] ?? '/' ),
			array(
				'timeout' => 60,
				'headers' => array( 'Content-Type' => "multipart/form-data; boundary=$b" ),
				'body'    => $body,
			)
		);
		$code = is_wp_error( $put ) ? 0 : (int) wp_remote_retrieve_response_code( $put );
		if ( $code < 200 || $code > 299 ) {
			return new WP_Error( 'ssfa_up', 'Caricamento immagine fallito (HTTP ' . $code . ').' );
		}
		$cache[ $k ] = $pl['uploadDestinationId'];
		update_option( 'ssfa_aplus_img', $cache, false );
		return $pl['uploadDestinationId'];
	}

	/** Componente immagine A+. */
	private static function img( $id, $w, $h, $alt, $x = 0, $y = 0 ) {
		$px = fn( $v ) => array(
			'value' => (int) $v,
			'units' => 'pixels',
		);
		return array(
			'uploadDestinationId'    => $id,
			'imageCropSpecification' => array(
				'size'   => array(
					'width'  => $px( $w ),
					'height' => $px( $h ),
				),
				'offset' => array(
					'x' => $px( $x ),
					'y' => $px( $y ),
				),
			),
			'altText'                => mb_substr( $alt, 0, 100 ),
		);
	}

	private static function asset( $a, $alt ) {
		return self::img( $a[0], $a[1], $a[2], $alt, $a[3], $a[4] );
	}

	/** Foto del sito caricata su Amazon alla misura indicata. */
	private static function foto( $att_id, $w, $h, $alt ) {
		$id = self::carica( $att_id, $w, $h );
		return is_wp_error( $id ) ? $id : self::img( $id, $w, $h, $alt );
	}

	private static function t( $v ) {
		return array(
			'value'        => $v,
			'decoratorSet' => array(),
		);
	}

	private static function par( $righe ) {
		return array( 'textList' => array_map( array( __CLASS__, 't' ), array_values( array_filter( (array) $righe ) ) ) );
	}

	/* ---------- Testi ---------- */

	/**
	 * Testi e immagini dell'A+ per un prodotto (usati sia per l'anteprima sia per Amazon).
	 *
	 * Struttura (modificabile con il filtro ssfa_aplus_testi):
	 * - header_title, header_head, header_body[], header_img (asset libreria A+ o null = foto del prodotto)
	 * - tre_titolo, tre[] = array( titolo, testo, asset | indice foto | null = foto n. del blocco )
	 * - cosa_titolo, cosa[]            (vuoto = modulo saltato)
	 * - prep_titolo, prep[], prep_img  (vuoto = modulo saltato)
	 * Un "asset" è array( uploadDestinationId, larghezza, altezza, offset_x, offset_y, alt, url_anteprima ).
	 */
	public static function testi( $pid ) {
		$i     = self::info( $pid );
		$p     = wc_get_product( $pid );
		$punti = $i['punti'];
		$intro = trim( wp_strip_all_tags( preg_replace( '/<(ul|ol)[^>]*>.*?<\/\1>/is', '', $p->get_short_description() ) ) );
		$tre   = array();
		if ( count( $punti ) >= 3 ) {
			foreach ( array_slice( $punti, 0, 3 ) as $pt ) {
				$parti = preg_split( '/\s*[–:]\s*/u', $pt, 2 );
				$tre[] = array( mb_substr( $parti[0], 0, 80 ), $parti[1] ?? $pt, null );
			}
		}
		$tx = array(
			'header_title' => get_bloginfo( 'name' ),
			'header_head'  => mb_substr( $i['nome'], 0, 150 ),
			'header_body'  => array( $intro ? mb_substr( $intro, 0, 600 ) : $p->get_name() ),
			'header_img'   => null,
			'tre_titolo'   => 'Caratteristiche principali',
			'tre'          => $tre,
			'cosa_titolo'  => 'In sintesi',
			'cosa'         => array_map( fn( $x ) => '• ' . $x, $punti ),
			'prep_titolo'  => '',
			'prep'         => array(),
			'prep_img'     => null,
		);
		return apply_filters( 'ssfa_aplus_testi', $tx, $i, $p );
	}

	/** Righe della tabella di confronto (filtro ssfa_aplus_righe). */
	public static function righe() {
		return apply_filters( 'ssfa_aplus_righe', array( 'Dimensioni', 'Peso' ) );
	}

	/** Valori di un prodotto per la tabella di confronto, uno per riga (filtro ssfa_aplus_valori). */
	public static function valori( $pid ) {
		$p   = wc_get_product( $pid );
		$dim = $p->has_dimensions() ? wc_format_dimensions( $p->get_dimensions( false ) ) : '';
		$val = array(
			$dim ? html_entity_decode( wp_strip_all_tags( $dim ) ) : 'n.d.',
			$p->get_weight() ? $p->get_weight() . ' ' . get_option( 'woocommerce_weight_unit' ) : 'n.d.',
		);
		return array_map( 'strval', (array) apply_filters( 'ssfa_aplus_valori', $val, self::info( $pid ), $p ) );
	}

	/** Prodotti da mettere in tabella di confronto (stesso gruppo, nomi più simili). */
	public static function confronto( $asin ) {
		$tutti = self::prodotti();
		$me    = self::info( $tutti[ $asin ]['pid'] );
		$cand  = array();
		foreach ( $tutti as $a => $x ) {
			if ( $a === $asin ) {
				continue;
			}
			$inf = self::info( $x['pid'] );
			if ( $inf['gruppo'] !== $me['gruppo'] ) {
				continue;
			}
			similar_text( (string) apply_filters( 'ssfa_aplus_chiave_confronto', $me['nome'], $me ), (string) apply_filters( 'ssfa_aplus_chiave_confronto', $inf['nome'], $inf ), $pct );
			$cand[ $a ] = $pct;
		}
		arsort( $cand );
		return array_merge( array( $asin ), array_slice( array_keys( $cand ), 0, 5 ) );
	}

	/* ---------- Documento ---------- */

	/**
	 * Costruisce il documento A+ (carica le immagini necessarie).
	 *
	 * @return array|WP_Error
	 */
	public static function documento( $asin ) {
		$tutti = self::prodotti();
		if ( empty( $tutti[ $asin ] ) ) {
			return new WP_Error( 'ssfa_aplus', 'Prodotto non idoneo per l\'A+.' );
		}
		$pid = $tutti[ $asin ]['pid'];
		$i   = self::info( $pid );
		$tx  = self::testi( $pid );
		$ims = $i['immagini'];
		if ( ! $ims ) {
			return new WP_Error( 'ssfa_aplus', 'Il prodotto non ha foto sul sito.' );
		}
		$alt = $i['nome'];
		$q   = array();
		foreach ( array( '', ' dettaglio', ' vista' ) as $n => $suf ) {
			$q[ $n ] = self::foto( $ims[ $n ] ?? $ims[0], 600, 600, $alt . $suf );
			if ( is_wp_error( $q[ $n ] ) ) {
				return $q[ $n ];
			}
		}
		$header = $tx['header_img'] ? self::asset( $tx['header_img'], $tx['header_img'][5] ?? $alt ) : self::foto( $ims[0], 970, 600, $alt );
		if ( is_wp_error( $header ) ) {
			return $header;
		}
		$moduli = array(
			array(
				'contentModuleType'       => 'STANDARD_HEADER_IMAGE_TEXT',
				'standardHeaderImageText' => array(
					'headline' => self::t( $tx['header_title'] ),
					'block'    => array(
						'image'    => $header,
						'headline' => self::t( $tx['header_head'] ),
						'body'     => self::par( $tx['header_body'] ),
					),
				),
			),
		);
		if ( 3 === count( $tx['tre'] ) ) {
			$blocchi = array();
			foreach ( array_values( $tx['tre'] ) as $n => $b ) {
				$blocchi[ 'block' . ( $n + 1 ) ] = array(
					'image'    => is_array( $b[2] ?? null ) ? self::asset( $b[2], $b[2][5] ?? $b[0] ) : $q[ is_int( $b[2] ?? null ) ? $b[2] : $n ],
					'headline' => self::t( $b[0] ),
					'body'     => self::par( array( $b[1] ) ),
				);
			}
			$moduli[] = array(
				'contentModuleType'      => 'STANDARD_THREE_IMAGE_TEXT',
				'standardThreeImageText' => array( 'headline' => self::t( $tx['tre_titolo'] ) ) + $blocchi,
			);
		}
		if ( $tx['cosa'] ) {
			$moduli[] = array(
				'contentModuleType'       => 'STANDARD_SINGLE_SIDE_IMAGE',
				'standardSingleSideImage' => array(
					'imagePositionType' => 'LEFT',
					'block'             => array(
						'image'    => $q[1],
						'headline' => self::t( $tx['cosa_titolo'] ),
						'body'     => self::par( $tx['cosa'] ),
					),
				),
			);
		}
		if ( $tx['prep'] ) {
			$moduli[] = array(
				'contentModuleType'       => 'STANDARD_SINGLE_SIDE_IMAGE',
				'standardSingleSideImage' => array(
					'imagePositionType' => 'RIGHT',
					'block'             => array(
						'image'    => $tx['prep_img'] ? self::asset( $tx['prep_img'], $tx['prep_img'][5] ?? $alt ) : $q[2],
						'headline' => self::t( $tx['prep_titolo'] ),
						'body'     => self::par( $tx['prep'] ),
					),
				),
			);
		}

		// Tabella di confronto.
		$colonne = array();
		$righe   = self::righe();
		foreach ( self::confronto( $asin ) as $a ) {
			$x   = self::info( $tutti[ $a ]['pid'] );
			$col = $x['immagini'] ? self::foto( $x['immagini'][0], 300, 600, $x['nome'] ) : null;
			if ( is_wp_error( $col ) || ! $col ) {
				continue;
			}
			$metriche = array();
			foreach ( self::valori( $tutti[ $a ]['pid'] ) as $k => $v ) {
				$metriche[] = array(
					'position' => $k + 1,
					'value'    => '' !== $v ? $v : 'n.d.',
				);
			}
			$colonne[] = array(
				'position'  => count( $colonne ) + 1,
				'image'     => $col,
				'title'     => mb_substr( $x['nome'], 0, 80 ),
				'asin'      => $a,
				'highlight' => $a === $asin,
				'metrics'   => array_slice( $metriche, 0, count( $righe ) ),
			);
		}
		if ( count( $colonne ) >= 2 && $righe ) {
			$moduli[] = array(
				'contentModuleType'       => 'STANDARD_COMPARISON_TABLE',
				'standardComparisonTable' => array(
					'productColumns'  => $colonne,
					'metricRowLabels' => array_map(
						fn( $v, $k ) => array(
							'position' => $k + 1,
							'value'    => $v,
						),
						$righe,
						array_keys( $righe )
					),
				),
			);
		}
		return array(
			'name'              => mb_substr( 'SSFA ' . $tutti[ $asin ]['sku'] . ' ' . gmdate( 'Y-m-d' ), 0, 100 ),
			'contentType'       => 'EBC',
			'locale'            => apply_filters( 'ssfa_aplus_locale', 'it-IT' ),
			'contentModuleList' => $moduli,
		);
	}

	/* ---------- Anteprima (HTML nel pannello) ---------- */

	/** URL di anteprima di una foto del sito alla misura A+ (se già preparata) o la foto originale. */
	private static function url_foto( $att_id, $w, $h ) {
		$up = wp_upload_dir();
		$f  = "/ssfa-aplus/{$att_id}_{$w}x{$h}.jpg";
		return file_exists( $up['basedir'] . $f ) ? $up['baseurl'] . $f : wp_get_attachment_image_url( $att_id, 'medium' );
	}

	/** Disegna un'anteprima indicativa dell'A+ (le immagini "libreria Amazon" senza URL sono segnaposto). */
	public static function anteprima( $asin ) {
		$tutti = self::prodotti();
		if ( empty( $tutti[ $asin ] ) ) {
			return '<p>Prodotto non idoneo.</p>';
		}
		$pid   = $tutti[ $asin ]['pid'];
		$i     = self::info( $pid );
		$tx    = self::testi( $pid );
		$ims   = $i['immagini'];
		$box   = fn( $txt ) => '<div style="aspect-ratio:1;background:#2b2b2b;color:#fff;display:flex;align-items:center;justify-content:center;text-align:center;font-size:12px;padding:8px">' . esc_html( $txt ) . '<br>(immagine già su Amazon)</div>';
		$img   = fn( $id, $w, $h ) => '<img src="' . esc_url( self::url_foto( $id, $w, $h ) ) . '" style="width:100%;display:block;background:#fff">';
		$asset = fn( $a, $fallback ) => ! empty( $a[6] ) ? '<img src="' . esc_url( $a[6] ) . '" style="width:100%;display:block">' : $box( $a[5] ?? $fallback );
		$ul    = fn( $r ) => '<p style="margin:4px 0">' . implode( '</p><p style="margin:4px 0">', array_map( 'esc_html', $r ) ) . '</p>';
		$foto0 = $ims ? $ims[0] : 0;
		$h     = '<div style="max-width:970px;background:#fff;border:1px solid #ddd;padding:16px;font-family:Arial,sans-serif;color:#0f1111">';
		$h    .= '<h3 style="margin:0 0 8px">' . esc_html( $tx['header_title'] ) . '</h3>';
		$h    .= '<div style="aspect-ratio:970/600;overflow:hidden">' . ( $tx['header_img'] ? $asset( $tx['header_img'], 'Immagine di testata' ) : $img( $foto0, 970, 600 ) ) . '</div>';
		$h    .= '<h4 style="margin:12px 0 4px">' . esc_html( $tx['header_head'] ) . '</h4>' . $ul( $tx['header_body'] );
		if ( 3 === count( $tx['tre'] ) ) {
			$h .= '<h3 style="margin:24px 0 8px">' . esc_html( $tx['tre_titolo'] ) . '</h3><div style="display:grid;grid-template-columns:repeat(3,1fr);gap:16px">';
			foreach ( array_values( $tx['tre'] ) as $n => $b ) {
				$k  = is_int( $b[2] ?? null ) ? $b[2] : $n;
				$im = is_array( $b[2] ?? null ) ? $asset( $b[2], $b[0] ) : $img( $ims[ $k ] ?? $foto0, 600, 600 );
				$h .= '<div>' . $im . '<strong style="display:block;margin-top:8px">' . esc_html( $b[0] ) . '</strong><small>' . esc_html( $b[1] ) . '</small></div>';
			}
			$h .= '</div>';
		}
		if ( $tx['cosa'] ) {
			$h .= '<div style="display:grid;grid-template-columns:300px 1fr;gap:16px;margin-top:24px;align-items:start">' . $img( $ims[1] ?? $foto0, 600, 600 ) . '<div><h4 style="margin:0 0 6px">' . esc_html( $tx['cosa_titolo'] ) . '</h4>' . $ul( $tx['cosa'] ) . '</div></div>';
		}
		if ( $tx['prep'] ) {
			$h .= '<div style="display:grid;grid-template-columns:1fr 300px;gap:16px;margin-top:24px;align-items:start"><div><h4 style="margin:0 0 6px">' . esc_html( $tx['prep_titolo'] ) . '</h4>' . $ul( $tx['prep'] ) . '</div>' . ( $tx['prep_img'] ? $asset( $tx['prep_img'], $tx['prep_titolo'] ) : $img( $ims[2] ?? $foto0, 600, 600 ) ) . '</div>';
		}
		$righe = self::righe();
		$cols  = self::confronto( $asin );
		if ( count( $cols ) >= 2 && $righe ) {
			$h .= '<h4 style="margin:24px 0 8px">Confronta</h4><div style="overflow-x:auto"><table style="border-collapse:collapse;width:100%;font-size:12px;text-align:center"><tr><td></td>';
			$val = array();
			foreach ( $cols as $a ) {
				$x         = self::info( $tutti[ $a ]['pid'] );
				$val[ $a ] = self::valori( $tutti[ $a ]['pid'] );
				$h        .= '<td style="padding:6px;vertical-align:top;' . ( $a === $asin ? 'background:#fff7e6;' : '' ) . '"><img src="' . esc_url( $x['immagini'] ? self::url_foto( $x['immagini'][0], 300, 600 ) : '' ) . '" style="width:90px;height:180px;object-fit:contain;background:#fff"><br>' . esc_html( $x['nome'] ) . '</td>';
			}
			$h .= '</tr>';
			foreach ( $righe as $r => $lab ) {
				$h .= '<tr><th style="text-align:left;padding:6px;border-top:1px solid #eee">' . esc_html( $lab ) . '</th>';
				foreach ( $cols as $a ) {
					$h .= '<td style="padding:6px;border-top:1px solid #eee">' . esc_html( ( $val[ $a ][ $r ] ?? '' ) !== '' ? $val[ $a ][ $r ] : 'n.d.' ) . '</td>';
				}
				$h .= '</tr>';
			}
			$h .= '</table></div>';
		}
		return $h . '<p style="color:#888;font-size:11px;margin-top:12px">Anteprima indicativa: su Amazon impaginazione e caratteri sono quelli di Amazon.</p></div>';
	}

	/* ---------- API A+ ---------- */

	/** Solo verifica: Amazon controlla il documento per quell'ASIN, non pubblica nulla. */
	public static function verifica( $asin ) {
		$doc = self::documento( $asin );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$s = ssfa_settings();
		$r = SSFA_API::request(
			'POST',
			'/aplus/2020-11-01/contentAsinValidations',
			array(
				'marketplaceId' => $s['marketplace_id'],
				'asinSet'       => $asin,
			),
			array( 'contentDocument' => $doc )
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return array(
			'ok'     => 200 === $r['code'] && empty( $r['body']['errors'] ),
			'errori' => (array) ( $r['body']['errors'] ?? array() ),
			'avvisi' => (array) ( $r['body']['warnings'] ?? array() ),
			'http'   => $r['code'],
		);
	}

	/** Crea il documento, lo associa all'ASIN e lo invia in approvazione ad Amazon. */
	public static function invia( $asin ) {
		$doc = self::documento( $asin );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$s  = ssfa_settings();
		$mk = array( 'marketplaceId' => $s['marketplace_id'] );
		$c  = SSFA_API::request( 'POST', '/aplus/2020-11-01/contentDocuments', $mk, array( 'contentDocument' => $doc ) );
		if ( is_wp_error( $c ) || empty( $c['body']['contentReferenceKey'] ) ) {
			return new WP_Error( 'ssfa_aplus', 'Creazione A+ fallita: ' . SSFA_API::error_text( $c ) );
		}
		$key = $c['body']['contentReferenceKey'];
		$a   = SSFA_API::request( 'POST', '/aplus/2020-11-01/contentDocuments/' . rawurlencode( $key ) . '/asins', $mk, array( 'asinSet' => array( $asin ) ) );
		if ( is_wp_error( $a ) || 200 !== $a['code'] ) {
			return new WP_Error( 'ssfa_aplus', 'A+ creato (' . $key . ') ma collegamento all\'ASIN fallito: ' . SSFA_API::error_text( $a ) );
		}
		$p = SSFA_API::request( 'POST', '/aplus/2020-11-01/contentDocuments/' . rawurlencode( $key ) . '/approvalSubmissions', $mk );
		if ( is_wp_error( $p ) || 200 !== $p['code'] ) {
			return new WP_Error( 'ssfa_aplus', 'A+ creato (' . $key . ') ma invio in approvazione fallito: ' . SSFA_API::error_text( $p ) );
		}
		$tutti = self::prodotti();
		$imp   = get_option( 'ssfa_aplus_foto', array() );
		$imp[ $asin ] = self::impronta_foto( $doc );
		update_option( 'ssfa_aplus_foto', $imp, false );
		$diff = get_option( 'ssfa_aplus_diff', array() );
		unset( $diff[ $asin ] );
		update_option( 'ssfa_aplus_diff', $diff, false );
		SSFA_Sync::log(
			array(
				'sku'    => $tutti[ $asin ]['sku'],
				'pid'    => $tutti[ $asin ]['pid'],
				'dir'    => 'A+ inviato',
				'result' => 'Documento ' . $key . ' inviato in approvazione ad Amazon per ASIN ' . $asin,
			)
		);
		delete_transient( 'ssfa_aplus_stato' );
		return $key;
	}

	/** Stato A+ attuale per ASIN (cache 1 ora): asin => array( array( nome, stato ) ). */
	public static function stato() {
		$c = get_transient( 'ssfa_aplus_stato' );
		if ( false !== $c ) {
			return $c;
		}
		$s   = ssfa_settings();
		$mk  = array( 'marketplaceId' => $s['marketplace_id'] );
		$out = array();
		$r   = SSFA_API::request( 'GET', '/aplus/2020-11-01/contentDocuments', $mk );
		if ( ! is_wp_error( $r ) && 200 === $r['code'] ) {
			foreach ( (array) ( $r['body']['contentMetadataRecords'] ?? array() ) as $d ) {
				$a = SSFA_API::request( 'GET', '/aplus/2020-11-01/contentDocuments/' . rawurlencode( $d['contentReferenceKey'] ) . '/asins', $mk );
				foreach ( (array) ( is_wp_error( $a ) ? array() : ( $a['body']['asinMetadataSet'] ?? array() ) ) as $m ) {
					$out[ $m['asin'] ][] = array(
						'nome'   => $d['contentMetadata']['name'] ?? '',
						'stato'  => $d['contentMetadata']['status'] ?? '',
						'chiave' => $d['contentReferenceKey'],
					);
				}
			}
		}
		set_transient( 'ssfa_aplus_stato', $out, HOUR_IN_SECONDS );
		return $out;
	}

	/* ---------- Confronto con l'A+ già su Amazon ---------- */

	/** Impronta delle foto usate in un documento (Amazon rinomina le foto, quindi si confronta con quella salvata all'invio). */
	public static function impronta_foto( $doc ) {
		$id = array();
		array_walk_recursive(
			$doc['contentModuleList'],
			function ( $v, $k ) use ( &$id ) {
				if ( 'uploadDestinationId' === $k ) {
					$id[] = $v;
				}
			}
		);
		return md5( implode( '|', $id ) );
	}

	/** Solo i testi di un documento: percorso => valore (senza foto e testi alternativi, che Amazon riscrive). */
	private static function testi_doc( $moduli, $pre = '' ) {
		$out = array();
		foreach ( (array) $moduli as $k => $v ) {
			if ( 'image' === $k || 'altText' === $k || 'decoratorSet' === $k || null === $v ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$out += self::testi_doc( $v, "$pre/$k" );
			} else {
				$out[ "$pre/$k" ] = trim( (string) $v );
			}
		}
		return $out;
	}

	/** Nome leggibile di un punto del documento A+. */
	private static function etichetta( $percorso, $moduli ) {
		$nomi = array(
			'STANDARD_HEADER_IMAGE_TEXT'  => 'Testata',
			'STANDARD_THREE_IMAGE_TEXT'   => 'Tre immagini',
			'STANDARD_SINGLE_SIDE_IMAGE'  => 'Immagine e testo',
			'STANDARD_COMPARISON_TABLE'   => 'Tabella di confronto',
			'STANDARD_TEXT'               => 'Testo',
			'STANDARD_FOUR_IMAGE_TEXT'    => 'Quattro immagini',
			'STANDARD_IMAGE_TEXT_OVERLAY' => 'Immagine con testo',
		);
		$p    = explode( '/', trim( $percorso, '/' ) );
		$tipo = $moduli[ (int) $p[0] ]['contentModuleType'] ?? '';
		$dove = $nomi[ $tipo ] ?? $tipo;
		$cosa = preg_match( '/headline/', $percorso ) ? 'titolo' : ( preg_match( '/productColumns\/(\d+)/', $percorso, $m ) ? 'colonna ' . ( $m[1] + 1 ) : ( preg_match( '/block(\d)/', $percorso, $m ) ? 'blocco ' . $m[1] : 'testo' ) );
		return $dove . ' (' . ( (int) $p[0] + 1 ) . '° modulo), ' . $cosa;
	}

	/**
	 * Confronta l'A+ approvato su Amazon con quello che il plugin genererebbe adesso dal sito.
	 * Salva l'esito in ssfa_aplus_diff: asin => array( uguale, differenze[], nome, tempo ).
	 *
	 * @return array|WP_Error
	 */
	public static function confronta( $asin ) {
		$docs = self::stato()[ $asin ] ?? array();
		$ok   = array_values( array_filter( $docs, fn( $d ) => 'APPROVED' === $d['stato'] ) );
		if ( ! $ok ) {
			$esito = array( 'uguale' => false, 'differenze' => array( 'Su Amazon non c\'è un A+ approvato per questo prodotto.' ), 'nome' => '' );
		} else {
			// Se ce n'è più di uno, quello con la data più recente nel nome.
			usort( $ok, fn( $a, $b ) => strcmp( preg_match( '/\d{4}-\d\d-\d\d/', $b['nome'], $x ) ? $x[0] : '', preg_match( '/\d{4}-\d\d-\d\d/', $a['nome'], $y ) ? $y[0] : '' ) );
			$s = ssfa_settings();
			$r = SSFA_API::request( 'GET', '/aplus/2020-11-01/contentDocuments/' . rawurlencode( $ok[0]['chiave'] ), array( 'marketplaceId' => $s['marketplace_id'], 'includedDataSet' => 'CONTENTS' ) );
			$am = is_wp_error( $r ) ? null : ( $r['body']['contentRecord']['contentDocument']['contentModuleList'] ?? null );
			if ( null === $am ) {
				return new WP_Error( 'ssfa_aplus', 'A+ di Amazon non leggibile: ' . SSFA_API::error_text( $r ) );
			}
			$mio = self::documento( $asin );
			if ( is_wp_error( $mio ) ) {
				return $mio;
			}
			$A   = self::testi_doc( $am );
			$M   = self::testi_doc( $mio['contentModuleList'] );
			$dif = array();
			$cut = fn( $t ) => '' === $t ? '(vuoto)' : '«' . mb_strimwidth( $t, 0, 90, '…' ) . '»';
			if ( count( $am ) !== count( $mio['contentModuleList'] ) || array_column( $am, 'contentModuleType' ) !== array_column( $mio['contentModuleList'], 'contentModuleType' ) ) {
				$dif[] = sprintf( 'Moduli diversi: su Amazon %d, dal sito %d.', count( $am ), count( $mio['contentModuleList'] ) );
			} else {
				foreach ( array_unique( array_merge( array_keys( $A ), array_keys( $M ) ) ) as $k ) {
					$a = $A[ $k ] ?? '';
					$m = $M[ $k ] ?? '';
					if ( $a !== $m && ! ( is_numeric( $a ) && is_numeric( $m ) && (float) $a === (float) $m ) ) {
						$dif[] = self::etichetta( $k, $mio['contentModuleList'] ) . ': su Amazon ' . $cut( $a ) . ' → dal sito ' . $cut( $m );
					}
				}
			}
			$imp = get_option( 'ssfa_aplus_foto', array() );
			if ( isset( $imp[ $asin ] ) && $imp[ $asin ] !== self::impronta_foto( $mio ) ) {
				$dif[] = 'Foto: sul sito ci sono foto diverse da quelle inviate.';
			}
			$esito = array( 'uguale' => ! $dif, 'differenze' => $dif, 'nome' => $ok[0]['nome'] );
		}
		$esito['tempo'] = current_time( 'mysql' );
		$tutte          = get_option( 'ssfa_aplus_diff', array() );
		$tutte[ $asin ] = $esito;
		update_option( 'ssfa_aplus_diff', $tutte, false );
		return $esito;
	}
}
