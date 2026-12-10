<?php
/**
 * Peso di spedizione dei prodotti: peso reale (teglie + imballo) e peso volume (scatola × coefficiente
 * del corriere). Il corriere fa pagare il maggiore dei due ("peso tassabile").
 * Composizione e scatola di ogni prodotto si ricavano dal nome e si possono correggere a mano.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SSFA_Pesi {

	const OPZ = 'ssfa_pesi';

	/** Peso delle singole teglie in grammi (forniti dall'utente il 05/12/2026). "A" = alluminio. */
	const TEGLIE = array(
		'40x20x2'  => 700,
		'38x19x2'  => 640,
		'40x30x2'  => 970,
		'30x30x2'  => 870,
		'30x20x2'  => 500,
		'35x30x2'  => 700,
		'40x30x4'  => 1100,
		'40x34x2'  => 1095,
		'40x17x2'  => 550,
		'40x34x2A' => 500,
		'40x40x2'  => 1270,
		'40x20x2A' => 600,
	);

	public static function init() {
		add_action( 'admin_post_ssfa_pesi', array( __CLASS__, 'salva' ) );
	}

	public static function opz() {
		$o = wp_parse_args(
			(array) get_option( self::OPZ, array() ),
			array(
				'teglie'   => array(),
				'imballo'  => 0.3,   // kg di cartone e riempitivo per pacco
				'kgm3'     => array( 'gls' => 300, 'sda' => 200 ), // kg/m³: GLS ÷3333 (da verificare), SDA ÷5000 (indicato dall'utente il 05/12/2026)
				'prodotti' => array(), // sku => array( comp, box ) scritti a mano
			)
		);
		$o['teglie'] = (array) $o['teglie'] + self::TEGLIE;
		return $o;
	}

	/** "20 x 40 x 2" → "40x20x2" (lato lungo prima). */
	private static function fmt( $l, $w, $h ) {
		$a = array( (int) $l, (int) $w );
		rsort( $a );
		return $a[0] . 'x' . $a[1] . 'x' . (int) $h;
	}

	/** Composizione dal nome del prodotto: array( array( n, formato ) ). Formato "PINZA" per la pinza. */
	public static function da_nome( $nome ) {
		$t   = strtolower( preg_replace( '/(\d+)\s*x\s*(\d+)\s*x\s*(\d+)/i', '$1x$2x$3', (string) $nome ) );
		$alu = false !== strpos( $t, 'allumin' ) ? 'A' : '';
		if ( 0 === strpos( ltrim( $t, '[ ' ), 'pinza' ) ) {
			return array( array( 1, 'PINZA' ) );
		}
		preg_match_all( '/(\d+)x(\d+)x(\d+)/', $t, $m, PREG_OFFSET_CAPTURE );
		if ( ! $m[0] ) {
			return array();
		}
		$tot = 0;
		if ( preg_match( '/\[\s*(\d+)\s*(pezz|teglie)/', $t, $x ) || preg_match( '/(\d+)\s*pezzi/', $t, $x ) ) {
			$tot = (int) $x[1];
		}
		$tot  = $tot ?: 1;
		$par  = array( 'una' => 1, 'uno' => 1, 'due' => 2, 'tre' => 3, 'quattro' => 4 );
		$out  = array();
		$espl = true;
		$fmts = array();
		foreach ( $m[0] as $i => $g ) {
			$f      = self::fmt( $m[1][ $i ][0], $m[2][ $i ][0], $m[3][ $i ][0] ) . $alu;
			$fmts[] = $f;
			$prima  = substr( $t, max( 0, $g[1] - 12 ), min( 12, $g[1] ) );
			if ( preg_match( '/(una|uno|due|tre|quattro|\d+)\s*(pezz[io]+)?\s*$/', $prima, $q ) ) {
				$out[] = array( is_numeric( $q[1] ) ? (int) $q[1] : $par[ $q[1] ], $f );
			} else {
				$espl = false;
			}
		}
		$fmts = array_values( array_unique( $fmts ) );
		$pin  = false !== strpos( $t, 'pinza' ) ? array( array( 1, 'PINZA' ) ) : array();
		if ( $espl && $out ) {
			return array_merge( $out, $pin );
		}
		$teglie = max( 1, $tot - count( $pin ) );
		if ( 1 === count( $fmts ) ) {
			return array_merge( array( array( $teglie, $fmts[0] ) ), $pin );
		}
		// Kit di due formati (es. Effeuno 40x34 + 40x17): metà grandi, il resto piccole.
		usort( $fmts, fn( $a, $b ) => self::area( $b ) <=> self::area( $a ) );
		$gr = max( 1, intdiv( $teglie, 2 ) );
		return array_merge( array( array( $gr, $fmts[0] ), array( $teglie - $gr, $fmts[1] ) ), $pin );
	}

	private static function area( $f ) {
		return preg_match( '/^(\d+)x(\d+)/', $f, $m ) ? (int) $m[1] * (int) $m[2] : 0;
	}

	/** "2×40x30x2 + 1×PINZA" ↔ array. */
	public static function comp_testo( $c ) {
		return implode( ' + ', array_map( fn( $x ) => $x[0] . '×' . $x[1], (array) $c ) );
	}

	public static function comp_da_testo( $s ) {
		$out = array();
		foreach ( preg_split( '/\s*[+,]\s*/', strtoupper( (string) $s ) ) as $p ) {
			if ( preg_match( '/^(\d+)\s*(?:X|×|\*)\s*(PINZA|\d+X\d+X\d+A?)$/u', trim( $p ), $m ) ) {
				$f     = 'PINZA' === $m[2] ? 'PINZA' : ( preg_match( '/^(\d+)X(\d+)X(\d+)(A?)$/', $m[2], $z ) ? self::fmt( $z[1], $z[2], $z[3] ) . $z[4] : '' );
				$out[] = array( (int) $m[1], $f );
			}
		}
		return array_values( array_filter( $out, fn( $x ) => '' !== $x[1] && $x[0] > 0 ) );
	}

	/** Grammi di una teglia: dalla tabella, altrimenti stima dall'area (ferro 0,85 g/cm², alluminio 0,45). */
	public static function grammi( $f, &$stima = false ) {
		$t = self::opz()['teglie'];
		if ( isset( $t[ $f ] ) ) {
			return (float) $t[ $f ];
		}
		$stima = true;
		if ( 'PINZA' === $f ) {
			return 300.0;
		}
		return round( self::area( $f ) * ( 'A' === substr( $f, -1 ) ? 0.45 : 0.85 ) );
	}

	/** Scatola stimata: base della teglia più grande + 2 cm, altezza delle teglie impilate + 2 cm. */
	public static function box_da_comp( $c ) {
		$l = 0;
		$w = 0;
		$h = 0;
		$n = 0;
		foreach ( (array) $c as $x ) {
			if ( 'PINZA' === $x[1] || ! preg_match( '/^(\d+)x(\d+)x(\d+)/', $x[1], $m ) ) {
				continue;
			}
			$l  = max( $l, (int) $m[1] );
			$w  = max( $w, (int) $m[2] );
			$h  = max( $h, (int) $m[3] );
			$n += (int) $x[0];
		}
		if ( ! $l ) {
			return array( 38, 8, 6 );
		}
		return array( $l + 2, $w + 2, round( $h + 0.8 * max( 0, $n - 1 ) + 2, 1 ) );
	}

	/** Scatole standard delle teglie (misure interne in cm): la più piccola in cui entra la teglia più grande. */
	const SCATOLE = array( array( 40, 20, 4 ), array( 40, 34, 4 ), array( 60, 40, 4 ) );

	/** Codice articolo di Costi che è una teglia: "T40X30" / "A40X34" → array( 40, 30 ). */
	public static function lati_teglia( $cod ) {
		if ( preg_match( '/^[TA](\d+)X(\d+)$/i', (string) $cod, $m ) || preg_match( '/^\d+-TEBLU(\d+)X(\d+)X/i', (string) $cod, $m ) || preg_match( '/^TEBLU(\d+)X(\d+)X/i', (string) $cod, $m ) ) {
			$a = array( (int) $m[1], (int) $m[2] );
			rsort( $a );
			return $a;
		}
		return null;
	}

	/** Scatola esterna (cm) per teglie di lati $l × $w: scatola standard + 1 cm di cartone per lato. */
	public static function scatola_teglie( $l, $w ) {
		foreach ( self::SCATOLE as $s ) {
			if ( $l <= $s[0] && $w <= $s[1] ) {
				return array( $s[0] + 1, $s[1] + 1, $s[2] + 1 );
			}
		}
		return array( $l + 3, $w + 3, 5 );
	}

	/**
	 * Dati di spedizione di uno SKU. Composizione da Costi (articoli singoli con peso e scatola);
	 * se lo SKU non ha composizione, dal nome del prodotto WooCommerce. null se non si sa nulla.
	 */
	public static function prodotto( $sku ) {
		static $cache = array();
		$sku = trim( (string) $sku );
		if ( '' === $sku ) {
			return null;
		}
		if ( array_key_exists( $sku, $cache ) ) {
			return $cache[ $sku ];
		}
		$o    = self::opz();
		$man  = $o['prodotti'][ $sku ] ?? array();
		$id   = function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( $sku ) : 0;
		$wp   = $id ? wc_get_product( $id ) : null;
		$tx   = class_exists( 'SSFA_Monitor' ) ? trim( (string) ( SSFA_Monitor::costi()[ $sku ] ?? '' ) ) : '';
		$art  = class_exists( 'SSFA_Monitor' ) ? SSFA_Monitor::articoli() : array();
		$comp = array();
		$g    = 0.0;
		$stima = false;
		$manca = array();
		$tl    = array( 0, 0 ); // lati della teglia più grande
		$altri  = 0;            // volume della scatola degli articoli non teglia (cm³)
		$box_al = array( 0, 0, 0 );
		$pinza  = '';
		if ( '' !== $tx && ! is_numeric( str_replace( ',', '.', $tx ) ) ) {
			foreach ( SSFA_Monitor::composizione( $tx ) as $cod => $q ) {
				$a      = $art[ $cod ] ?? array();
				$comp[] = array( $q, $cod );
				if ( ! isset( $a['peso'] ) || null === $a['peso'] ) {
					$manca[] = $cod;
				} else {
					$g    += $q * 1000 * (float) $a['peso'];
					$stima = $stima || ! empty( $a['stima'] );
				}
				$lt = self::lati_teglia( $cod );
				if ( 'PINZA' === $cod ) {
					$pinza = ! empty( $a['box'] ) ? $a['box'] : '40x10x5'; // con le teglie entra nella loro scatola
				} elseif ( $lt && empty( $a['box'] ) ) {
					$tl = $lt[0] * $lt[1] > $tl[0] * $tl[1] ? $lt : $tl;
				} elseif ( ! empty( $a['box'] ) && preg_match( '/^([\d.]+)x([\d.]+)x([\d.]+)$/', $a['box'], $b ) ) {
					// Articoli non teglia: vanno nella stessa scatola, quella del più grande.
					if ( (float) $b[1] * (float) $b[2] * (float) $b[3] > $altri ) {
						$altri  = (float) $b[1] * (float) $b[2] * (float) $b[3];
						$box_al = array( (float) $b[1], (float) $b[2], (float) $b[3] );
					}
				} else {
					$manca[] = $cod . ' (scatola)';
				}
			}
			if ( '' !== $pinza && ! $tl[0] && preg_match( '/^([\d.]+)x([\d.]+)x([\d.]+)$/', $pinza, $b ) && (float) $b[1] * (float) $b[2] * (float) $b[3] > $altri ) {
				$altri  = (float) $b[1] * (float) $b[2] * (float) $b[3];
				$box_al = array( (float) $b[1], (float) $b[2], (float) $b[3] );
			}
			$box = $tl[0] ? self::scatola_teglie( $tl[0], $tl[1] ) : array( 0, 0, 0 );
			if ( ! $tl[0] && $altri ) {
				$box = $box_al;
			}
			$cm3 = $box[0] * $box[1] * $box[2] + ( $tl[0] ? $altri : 0 );
			if ( ! $tl[0] ) {
				$cm3 = $altri;
			}
		} elseif ( $wp ) {
			// Senza composizione in Costi: dal nome (formati delle teglie).
			foreach ( self::da_nome( $wp->get_name() ) as $x ) {
				$comp[] = $x;
				$g     += $x[0] * self::grammi( $x[1], $stima );
				if ( preg_match( '/^(\d+)x(\d+)/', $x[1], $m ) ) {
					$tl = (int) $m[1] * (int) $m[2] > $tl[0] * $tl[1] ? array( (int) $m[1], (int) $m[2] ) : $tl;
				}
			}
			$stima = true;
			$box   = $tl[0] ? self::scatola_teglie( $tl[0], $tl[1] ) : array( 38, 8, 6 );
			$cm3   = $box[0] * $box[1] * $box[2];
		} else {
			return $cache[ $sku ] = null;
		}
		if ( ! empty( $man['box'] ) && preg_match( '/^(\d+(?:[.,]\d+)?)x(\d+(?:[.,]\d+)?)x(\d+(?:[.,]\d+)?)$/i', str_replace( ' ', '', $man['box'] ), $b ) ) {
			$box = array( (float) str_replace( ',', '.', $b[1] ), (float) str_replace( ',', '.', $b[2] ), (float) str_replace( ',', '.', $b[3] ) );
			$cm3 = $box[0] * $box[1] * $box[2];
		}
		return $cache[ $sku ] = array(
			'id'    => $wp ? $wp->get_id() : 0,
			'nome'  => $wp ? $wp->get_name() : ( '' !== $tx ? $tx : $sku ),
			'comp'  => $comp,
			'costi' => $tx,
			'man'   => $man,
			'box'   => $box,
			'netto' => round( $g / 1000, 2 ),
			'reale' => $manca ? null : round( $g / 1000 + (float) $o['imballo'], 2 ),
			'cm3'   => $cm3,
			'manca' => $manca,
			'stima' => $stima,
			'wc'    => $wp ? array( $wp->get_weight(), $wp->get_length() . 'x' . $wp->get_width() . 'x' . $wp->get_height() ) : array( '', '' ),
		);
	}

	/** Peso volume in kg di un volume in cm³ per il corriere. */
	public static function volume_kg( $cm3, $corriere ) {
		$k = (float) ( self::opz()['kgm3'][ $corriere ] ?? 300 );
		return round( $cm3 * $k / 1000000, 2 );
	}

	/**
	 * Peso di una spedizione da "1× SKU, 2× SKU", o null se manca uno SKU.
	 * Più prodotti nello stesso pacco: pesi e volumi sommati, un solo imballo.
	 */
	public static function di_sku( $testo ) {
		$reale = 0;
		$cm3   = 0;
		$n     = 0;
		$sfusi = false; // articoli senza scatola propria: un solo imballo per tutti
		$box   = array( 0, 0, 0 ); // scatola del prodotto più grande
		foreach ( preg_split( '/\s*,\s*/', (string) $testo ) as $r ) {
			if ( ! preg_match( '/^(\d+)\s*×\s*(.+)$/u', trim( $r ), $m ) ) {
				continue;
			}
			$p = self::prodotto( $m[2] );
			if ( ! $p || null === $p['reale'] || ! $p['cm3'] ) {
				return null;
			}
			if ( ! empty( $p['box'][0] ) && $p['box'][0] * $p['box'][1] * $p['box'][2] > $box[0] * $box[1] * $box[2] ) {
				$box = $p['box'];
			}
			// Ogni pezzo con la sua scatola (es. pacchi di teglie, uniti col nastro in un collo): imballo contato per ogni scatola.
			if ( ! empty( $p['box'][0] ) ) {
				$reale += (int) $m[1] * ( $p['netto'] + (float) self::opz()['imballo'] );
			} else {
				$reale += (int) $m[1] * $p['netto'];
				$sfusi  = true;
			}
			$cm3   += (int) $m[1] * $p['cm3'];
			$n     += (int) $m[1];
		}
		if ( ! $n ) {
			return null;
		}
		$reale = round( $reale + ( $sfusi ? (float) self::opz()['imballo'] : 0 ), 2 );
		$vg    = self::volume_kg( $cm3, 'gls' );
		$vs    = self::volume_kg( $cm3, 'sda' );
		// Misure del pacco (cm): base della scatola più grande, altezza che dà il volume totale.
		$dim = $box[0] && $box[1] ? array( (int) ceil( $box[0] ), (int) ceil( $box[1] ), (int) max( 1, ceil( $cm3 / ( $box[0] * $box[1] ) ) ) ) : array();
		return array( 'reale' => $reale, 'vgls' => $vg, 'vsda' => $vs, 'gls' => max( $reale, $vg ), 'sda' => max( $reale, $vs ), 'dim' => $dim );
	}

	/** Peso di una spedizione in attesa (SKU dell'ordine del sito o dell'ordine Amazon), o null. */
	public static function di( $s, $amz ) {
		$sku = (string) ( $s['sku'] ?? ( $amz[ $s['riferimento'] ?? '' ]['sku'] ?? '' ) );
		return '' === $sku ? null : self::di_sku( $sku );
	}

	/* ---------- Sotto-scheda 📦 Pesi e volumi (Etichette → Corrieri) ---------- */

	public static function sezione() {
		$o    = self::opz();
		$v    = fn( $x ) => rtrim( rtrim( number_format( (float) $x, 2, ',', '' ), '0' ), ',' );
		$skus = array();
		foreach ( wc_get_products( array( 'limit' => 300, 'status' => array( 'publish', 'private' ) ) ) as $p ) {
			foreach ( $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $p->get_children() ) ) : array( $p ) as $x ) {
				if ( '' !== $x->get_sku() ) {
					$skus[ $x->get_sku() ] = true;
				}
			}
		}
		foreach ( class_exists( 'SSFA_Monitor' ) ? SSFA_Monitor::costi() : array() as $sku => $tx ) {
			if ( ! is_numeric( str_replace( ',', '.', (string) $tx ) ) ) {
				$skus[ $sku ] = true;
			}
		}
		ksort( $skus, SORT_NATURAL | SORT_FLAG_CASE );
		$costi = admin_url( 'admin.php?page=ssfa-costi' );
		if ( ! empty( $_GET['pesi'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success inline"><p>' . esc_html( 'schede' === $_GET['pesi'] ? 'Peso e misure scritti nelle schede prodotto del sito.' : 'Salvato.' ) . '</p></div>'; // phpcs:ignore
		}
		$div = fn( $k ) => (int) round( 1000000 / max( 1, (float) $o['kgm3'][ $k ] ) );
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="ssfa_pesi">%s', esc_url( admin_url( 'admin-post.php' ) ), wp_nonce_field( 'ssfa_pesi', '_wpnonce', true, false ) ); // phpcs:ignore
		echo '<details class="ssfa-det" data-k="pesi-reg"><summary>⚖️ Regole di calcolo<small>imballo ' . esc_html( $v( $o['imballo'] ) ) . ' kg · GLS ÷' . (int) $div( 'gls' ) . ' · SDA ÷' . (int) $div( 'sda' ) . '</small></summary><div class="in">';
		printf(
			'<p>Il corriere fa pagare il <strong>maggiore</strong> tra <strong>peso reale</strong> (pezzi + imballo) e <strong>peso volume</strong> = lunghezza × larghezza × altezza della scatola in cm ÷ divisore. Divisore: <label>GLS ÷ <input name="div[gls]" value="%d" style="width:65px"></label> <label>SDA ÷ <input name="div[sda]" value="%d" style="width:65px"></label> <label style="margin-left:10px">Imballo <input name="imballo" value="%s" style="width:55px"> kg per pacco</label></p><p><strong>Peso dei pezzi</strong>: si scrive una volta negli <a href="%s">articoli singoli di 💶 Costi</a>, accanto al prezzo; ogni prodotto lo calcola dalla sua composizione (es. <code>2x T40X30</code>). <strong>Scatole delle teglie</strong> (misure interne, +1 cm di cartone): 40×20×4 per le piccole, 40×34×4 per le grandi, 60×40×4 per le 60 cm, scelta in base alla teglia più grande. Per gli altri articoli (Shelly, macchine) vale la scatola scritta in Costi.</p>',
			(int) $div( 'gls' ),
			(int) $div( 'sda' ),
			esc_attr( $v( $o['imballo'] ) ),
			esc_url( $costi )
		);
		echo '</div></details>';
		$righe = '';
		$n     = 0;
		$nok   = 0;
		foreach ( array_keys( $skus ) as $sku ) {
			$p = self::prodotto( $sku );
			if ( ! $p ) {
				continue;
			}
			++$n;
			$ok = null !== $p['reale'] && $p['cm3'];
			$ok && ++$nok;
			$vg = $ok ? self::volume_kg( $p['cm3'], 'gls' ) : 0;
			$vs = $ok ? self::volume_kg( $p['cm3'], 'sda' ) : 0;
			$righe .= sprintf(
				'<tr data-orig="' . ( $p['id'] ? 'sito' : 'amz' ) . '" data-stato="' . ( ! $ok ? 'manca' : ( $p['stima'] ? 'stima' : 'ok' ) ) . '" data-box="' . esc_attr( $p['box'][0] ? implode( 'x', array_map( $v, $p['box'] ) ) : '' ) . '"%s><td><span class="ssfa-prod" style="font-size:11px">%s<span class="ssfa-prod-tip">%s</span></span>%s</td><td><small>%s</small></td><td><input name="box[%s]" value="%s" placeholder="%s" style="width:90px;font-family:monospace;font-size:11px"></td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td><small>%s</small></td></tr>',
				! $ok ? ' style="background:#fcf0f1"' : ( $p['stima'] ? ' style="background:#fcf9e8"' : '' ),
				esc_html( $sku ),
				esc_html( $p['nome'] ),
				$p['id'] ? '' : ' <small style="color:#8c8f94">solo Amazon</small>',
				'' !== $p['costi'] ? esc_html( $p['costi'] ) : '<em>dal nome: ' . esc_html( self::comp_testo( $p['comp'] ) ) . '</em> <a href="' . esc_url( $costi . '&tab=prodotti' ) . '">scrivi in Costi</a>',
				esc_attr( $sku ),
				esc_attr( $p['man']['box'] ?? '' ),
				esc_attr( $p['box'][0] ? implode( 'x', array_map( $v, $p['box'] ) ) : '' ),
				$ok ? esc_html( $v( $p['reale'] ) ) : '<span title="' . esc_attr( 'Manca in Costi: ' . implode( ', ', $p['manca'] ) ) . '">manca ' . esc_html( implode( ', ', array_slice( $p['manca'], 0, 2 ) ) ) . '</span>',
				$ok ? esc_html( $v( $vg ) . ' / ' . $v( $vs ) ) : '',
				$ok ? '<strong>' . esc_html( $v( max( $p['reale'], $vg ) ) ) . '</strong> / <strong>' . esc_html( $v( max( $p['reale'], $vs ) ) ) . '</strong>' : '',
				$p['id'] ? esc_html( ( '' === (string) $p['wc'][0] ? '—' : $p['wc'][0] . ' kg' ) . ' · ' . ( 'xx' === $p['wc'][1] ? 'senza misure' : $p['wc'][1] ) ) : '—'
			);
		}
		echo '<details class="ssfa-det" data-k="pesi-prod"><summary>📦 Peso di spedizione dei prodotti<small>' . (int) $nok . ' su ' . (int) $n . ' calcolati</small></summary><div class="in"><p class="ssfa-sotto">Righe rosse = manca il peso o la scatola di un articolo in Costi; gialle = c\'è un peso stimato. La scatola si può forzare per un singolo prodotto (es. <code>42x36x8</code>); vuoto = automatica. Il tassabile serve per il costo stimato; sull\'etichetta GLS va il peso reale.</p>';
		echo '<div class="ssfa-barra" style="margin:0 0 8px;gap:8px;flex-wrap:wrap"><input type="search" id="ssfa-pesi-cerca" placeholder="🔍 Cerca SKU, nome o articolo (es. T40X30, shelly)" style="width:300px"><select id="ssfa-pesi-orig"><option value="">Tutti i prodotti</option><option value="sito">Nel sito</option><option value="amz">Solo Amazon</option></select><select id="ssfa-pesi-stato"><option value="">Tutti gli stati</option><option value="ok">✅ Completi</option><option value="stima">🟡 Con stime</option><option value="manca">🔴 Mancano dati</option></select><select id="ssfa-pesi-box"><option value="">Tutte le scatole</option></select><span id="ssfa-pesi-conta" class="ssfa-sotto" style="margin:0"></span></div>';
		echo '<table class="widefat striped" id="ssfa-pesi-tab" style="font-size:12px"><thead><tr><th data-s="t">SKU ↕</th><th data-s="t">Composizione (Costi) ↕</th><th data-s="t">Scatola cm ↕</th><th class="num" data-s="n">Reale kg ↕</th><th class="num" data-s="n">Volume GLS / SDA ↕</th><th class="num" data-s="n">Tassabile GLS / SDA ↕</th><th data-s="t">Ora nella scheda del sito ↕</th></tr></thead><tbody>' . $righe . '</tbody></table>'; // phpcs:ignore
		echo '<style>#ssfa-pesi-tab th[data-s]{cursor:pointer;user-select:none}#ssfa-pesi-tab th[data-s]:hover{color:#2271b1}</style><script>jQuery(function($){var $t=$("#ssfa-pesi-tab"),$b=$t.find("tbody"),bx={};$b.find("tr").each(function(){var x=$(this).data("box");if(x)bx[x]=(bx[x]||0)+1;});Object.keys(bx).sort().forEach(function(x){$("#ssfa-pesi-box").append($("<option>").val(x).text(x+" ("+bx[x]+")"));});function filtra(){var q=$("#ssfa-pesi-cerca").val().toLowerCase(),o=$("#ssfa-pesi-orig").val(),s=$("#ssfa-pesi-stato").val(),x=$("#ssfa-pesi-box").val(),n=0,tot=0;$b.find("tr").each(function(){var $r=$(this),txt=($r.text()+" "+$r.find("input").val()).toLowerCase(),vis=(!q||txt.indexOf(q)>-1)&&(!o||$r.data("orig")===o)&&(!s||$r.data("stato")===s)&&(!x||$r.data("box")===x);$r.toggle(vis);tot++;if(vis)n++;});$("#ssfa-pesi-conta").text(n+" di "+tot);}$("#ssfa-pesi-cerca").on("input",filtra);$("#ssfa-pesi-orig,#ssfa-pesi-stato,#ssfa-pesi-box").on("change",filtra);filtra();$t.find("th[data-s]").on("click",function(){var i=$(this).index(),num=$(this).data("s")==="n",dir=$(this).data("dir")===1?-1:1;$(this).data("dir",dir);var v=function(r){var c=$(r).children().eq(i),t=(c.find("input").val()||c.text()).trim();if(num&&$(r).data("stato")==="manca")return -1;if(num){var m=t.replace(/\./g,"").replace(",",".").match(/[\d.]+/);return m?parseFloat(m[0]):-1;}return t.toLowerCase();};var rr=$b.find("tr").get().sort(function(a,b){var A=v(a),B=v(b);return (A>B?1:A<B?-1:0)*dir;});$b.append(rr);});});</script>';
		echo '<p style="margin-top:10px"><button class="button button-primary" name="op" value="salva">💾 Salva</button> <button class="button" name="op" value="schede" onclick="return confirm(\'Scrivo nelle schede prodotto del sito il peso reale (kg) e le misure della scatola (cm)? I valori attuali vengono sostituiti. La spedizione sul sito è a tariffa fissa: il prezzo per il cliente non cambia.\')">📝 Scrivi peso e misure nelle schede prodotto</button></p></div></details></form>';
	}

	public static function salva() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_pesi' ) ) {
			wp_die( 'Non autorizzato.' );
		}
		$num          = fn( $x ) => (float) str_replace( ',', '.', (string) $x );
		$o            = (array) get_option( self::OPZ, array() );
		$o['imballo'] = max( 0, min( 5, $num( $_POST['imballo'] ?? 0.3 ) ) );
		foreach ( array( 'gls', 'sda' ) as $k ) {
			$d               = max( 2000, min( 10000, (int) ( $_POST['div'][ $k ] ?? 3333 ) ) ); // divisore cm³ → kg
			$o['kgm3'][ $k ] = round( 1000000 / $d, 2 );
		}
		$o['prodotti'] = array();
		foreach ( (array) wp_unslash( $_POST['box'] ?? array() ) as $sku => $b ) { // phpcs:ignore
			$b = strtolower( str_replace( ' ', '', sanitize_text_field( (string) $b ) ) );
			if ( '' !== $b ) {
				$o['prodotti'][ sanitize_text_field( (string) $sku ) ] = array( 'box' => $b );
			}
		}
		update_option( self::OPZ, $o, false );
		$fatto = 'salva';
		if ( 'schede' === ( $_POST['op'] ?? '' ) ) {
			self::scrivi_schede( array_keys( (array) ( $_POST['box'] ?? array() ) ) );
			$fatto = 'schede';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri&c=pesi&pesi=' . $fatto ) );
		exit;
	}

	/** Scrive peso reale e scatola nelle schede prodotto WooCommerce degli SKU dati. Restituisce quante. */
	public static function scrivi_schede( $skus ) {
		$n = 0;
		foreach ( (array) $skus as $sku ) {
			$p = self::prodotto( sanitize_text_field( (string) $sku ) );
			$w = $p && $p['id'] && null !== $p['reale'] && $p['box'][0] ? wc_get_product( $p['id'] ) : null;
			if ( $w ) {
				$w->set_weight( (string) $p['reale'] );
				$w->set_length( (string) $p['box'][0] );
				$w->set_width( (string) $p['box'][1] );
				$w->set_height( (string) $p['box'][2] );
				$w->save();
				++$n;
			}
		}
		return $n;
	}
}
