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

	/** Dati di spedizione di un prodotto (per SKU), o null se lo SKU non c'è nel sito. */
	public static function prodotto( $sku ) {
		static $cache = array();
		$sku = trim( (string) $sku );
		if ( '' === $sku ) {
			return null;
		}
		if ( array_key_exists( $sku, $cache ) ) {
			return $cache[ $sku ];
		}
		$id = function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( $sku ) : 0;
		$p  = $id ? wc_get_product( $id ) : null;
		if ( ! $p ) {
			return $cache[ $sku ] = null;
		}
		$o    = self::opz();
		$man  = $o['prodotti'][ $sku ] ?? array();
		$comp = ! empty( $man['comp'] ) ? self::comp_da_testo( $man['comp'] ) : self::da_nome( $p->get_name() );
		$box  = self::box_da_comp( $comp );
		if ( ! empty( $man['box'] ) && preg_match( '/^(\d+(?:[.,]\d+)?)x(\d+(?:[.,]\d+)?)x(\d+(?:[.,]\d+)?)$/i', str_replace( ' ', '', $man['box'] ), $b ) ) {
			$box = array( (float) str_replace( ',', '.', $b[1] ), (float) str_replace( ',', '.', $b[2] ), (float) str_replace( ',', '.', $b[3] ) );
		}
		$g     = 0;
		$stima = false;
		foreach ( $comp as $x ) {
			$g += $x[0] * self::grammi( $x[1], $stima );
		}
		return $cache[ $sku ] = array(
			'id'    => $p->get_id(),
			'nome'  => $p->get_name(),
			'comp'  => $comp,
			'man'   => $man,
			'box'   => $box,
			'netto' => round( $g / 1000, 2 ),
			'reale' => round( $g / 1000 + (float) $o['imballo'], 2 ),
			'cm3'   => $box[0] * $box[1] * $box[2],
			'stima' => $stima || ! $comp,
			'wc'    => array( $p->get_weight(), $p->get_length() . 'x' . $p->get_width() . 'x' . $p->get_height() ),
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
		foreach ( preg_split( '/\s*,\s*/', (string) $testo ) as $r ) {
			if ( ! preg_match( '/^(\d+)\s*×\s*(.+)$/u', trim( $r ), $m ) ) {
				continue;
			}
			$p = self::prodotto( $m[2] );
			if ( ! $p ) {
				return null;
			}
			$reale += (int) $m[1] * $p['netto'];
			$cm3   += (int) $m[1] * $p['cm3'];
			$n     += (int) $m[1];
		}
		if ( ! $n ) {
			return null;
		}
		$reale = round( $reale + (float) self::opz()['imballo'], 2 );
		$vg    = self::volume_kg( $cm3, 'gls' );
		$vs    = self::volume_kg( $cm3, 'sda' );
		return array( 'reale' => $reale, 'vgls' => $vg, 'vsda' => $vs, 'gls' => max( $reale, $vg ), 'sda' => max( $reale, $vs ) );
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
		$prod = array();
		foreach ( wc_get_products( array( 'limit' => 300, 'status' => array( 'publish', 'private' ), 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			foreach ( $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $p->get_children() ) ) : array( $p ) as $x ) {
				if ( '' !== $x->get_sku() ) {
					$prod[ $x->get_sku() ] = self::prodotto( $x->get_sku() );
				}
			}
		}
		if ( ! empty( $_GET['pesi'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success inline"><p>' . esc_html( 'schede' === $_GET['pesi'] ? 'Peso e misure scritti nelle schede prodotto.' : 'Pesi salvati.' ) . '</p></div>'; // phpcs:ignore
		}
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="ssfa_pesi">%s', esc_url( admin_url( 'admin-post.php' ) ), wp_nonce_field( 'ssfa_pesi', '_wpnonce', true, false ) ); // phpcs:ignore
		$div = fn( $k ) => (int) round( 1000000 / max( 1, (float) $o['kgm3'][ $k ] ) );
		echo '<details class="ssfa-det" data-k="pesi-reg"><summary>⚖️ Regole di calcolo<small>imballo ' . esc_html( $v( $o['imballo'] ) ) . ' kg · GLS ÷' . (int) $div( 'gls' ) . ' · SDA ÷' . (int) $div( 'sda' ) . '</small></summary><div class="in">';
		printf(
			'<p>Il corriere fa pagare il <strong>maggiore</strong> tra il <strong>peso reale</strong> (teglie + imballo) e il <strong>peso volume</strong> = lunghezza × larghezza × altezza della scatola in cm ÷ divisore del corriere. Divisore: <label>GLS ÷ <input name="div[gls]" value="%d" style="width:65px"></label> <label>SDA ÷ <input name="div[sda]" value="%d" style="width:65px"></label> (es. ÷5000 = 200 kg/m³, ÷3333 = 300 kg/m³). <label>Imballo <input name="imballo" value="%s" style="width:55px"> kg per pacco</label></p>',
			(int) $div( 'gls' ),
			(int) $div( 'sda' ),
			esc_attr( $v( $o['imballo'] ) )
		);
		echo '<p class="ssfa-sotto">Peso delle singole teglie in grammi. Quelle in giallo sono stimate dall\'area: scrivi il peso vero e salva.</p><div style="display:flex;flex-wrap:wrap;gap:6px 14px">';
		$usati = array();
		foreach ( $prod as $p ) {
			foreach ( $p ? $p['comp'] : array() as $x ) {
				$usati[ $x[1] ] = true;
			}
		}
		$tutti = $o['teglie'] + array_fill_keys( array_keys( $usati ), null );
		ksort( $tutti );
		foreach ( $tutti as $f => $g ) {
			$st = null === $g;
			printf( '<label style="font-family:monospace;font-size:12px;%s">%s <input name="teglie[%s]" value="%s" style="width:62px" placeholder="%s"> g</label>', $st ? 'background:#fcf9e8;padding:0 4px' : '', esc_html( $f ), esc_attr( $f ), $st ? '' : esc_attr( (string) $g ), $st ? esc_attr( '~' . self::grammi( $f ) ) : '' );
		}
		echo '</div></div></details>';

		echo '<details class="ssfa-det" data-k="pesi-prod"><summary>📦 Peso di spedizione dei prodotti<small>' . count( array_filter( $prod ) ) . ' prodotti</small></summary><div class="in"><p class="ssfa-sotto">Composizione e scatola si ricavano dal nome: correggile se servono (es. <code>2×40x30x2 + 1×PINZA</code>, scatola <code>42x32x5</code>); vuoto = calcolo automatico. Il tassabile serve per il costo stimato; sull\'etichetta GLS va il peso reale. Righe gialle = c\'è una teglia con peso stimato.</p>';
		echo '<table class="widefat striped" style="font-size:12px"><thead><tr><th>SKU</th><th>Composizione</th><th>Scatola cm</th><th class="num">Reale kg</th><th class="num">Volume GLS / SDA kg</th><th class="num">Tassabile GLS / SDA</th><th>Ora nella scheda</th></tr></thead><tbody>';
		foreach ( $prod as $sku => $p ) {
			if ( ! $p ) {
				continue;
			}
			$vg = self::volume_kg( $p['cm3'], 'gls' );
			$vs = self::volume_kg( $p['cm3'], 'sda' );
			printf(
				'<tr%s><td><span class="ssfa-prod" style="font-size:11px">%s<span class="ssfa-prod-tip">%s</span></span></td><td><input name="comp[%s]" value="%s" placeholder="%s" style="width:230px;font-family:monospace;font-size:11px"></td><td><input name="box[%s]" value="%s" placeholder="%s" style="width:90px;font-family:monospace;font-size:11px"></td><td class="num">%s</td><td class="num">%s / %s</td><td class="num"><strong>%s</strong> / <strong>%s</strong></td><td><small>%s kg · %s</small></td></tr>',
				$p['stima'] ? ' style="background:#fcf9e8"' : '',
				esc_html( $sku ),
				esc_html( $p['nome'] ),
				esc_attr( $sku ),
				esc_attr( $p['man']['comp'] ?? '' ),
				esc_attr( self::comp_testo( $p['comp'] ) ),
				esc_attr( $sku ),
				esc_attr( $p['man']['box'] ?? '' ),
				esc_attr( implode( 'x', array_map( $v, $p['box'] ) ) ),
				esc_html( $v( $p['reale'] ) ),
				esc_html( $v( $vg ) ),
				esc_html( $v( $vs ) ),
				esc_html( $v( max( $p['reale'], $vg ) ) ),
				esc_html( $v( max( $p['reale'], $vs ) ) ),
				esc_html( '' === (string) $p['wc'][0] ? '—' : $p['wc'][0] ),
				esc_html( 'xx' === $p['wc'][1] ? 'senza misure' : $p['wc'][1] )
			);
		}
		echo '</tbody></table><p style="margin-top:10px"><button class="button button-primary" name="op" value="salva">💾 Salva</button> <button class="button" name="op" value="schede" onclick="return confirm(\'Scrivo in ogni scheda prodotto il peso reale (kg) e le misure della scatola (cm)? I valori attuali vengono sostituiti. Sul sito la spedizione è a tariffa fissa: il prezzo di spedizione per il cliente non cambia.\')">📝 Scrivi peso e misure nelle schede prodotto</button></p></div></details></form>';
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
		$t = array();
		foreach ( (array) wp_unslash( $_POST['teglie'] ?? array() ) as $f => $g ) { // phpcs:ignore
			$f = sanitize_text_field( (string) $f );
			if ( '' !== trim( (string) $g ) && $num( $g ) > 0 && ( self::TEGLIE[ $f ] ?? null ) !== (int) round( $num( $g ) ) ) {
				$t[ $f ] = (int) round( $num( $g ) );
			}
		}
		$o['teglie']   = $t;
		$o['prodotti'] = array();
		foreach ( (array) wp_unslash( $_POST['comp'] ?? array() ) as $sku => $c ) { // phpcs:ignore
			$sku = sanitize_text_field( (string) $sku );
			$c   = self::comp_da_testo( $c ) ? sanitize_text_field( (string) $c ) : '';
			$b   = sanitize_text_field( (string) wp_unslash( $_POST['box'][ $sku ] ?? '' ) ); // phpcs:ignore
			if ( '' !== $c || '' !== $b ) {
				$o['prodotti'][ $sku ] = array( 'comp' => $c, 'box' => $b );
			}
		}
		update_option( self::OPZ, $o, false );
		$fatto = 'salva';
		if ( 'schede' === ( $_POST['op'] ?? '' ) ) {
			foreach ( array_keys( (array) ( $_POST['comp'] ?? array() ) ) as $sku ) { // phpcs:ignore
				$p = self::prodotto( sanitize_text_field( (string) $sku ) );
				$w = $p ? wc_get_product( $p['id'] ) : null;
				if ( $w ) {
					$w->set_weight( (string) $p['reale'] );
					$w->set_length( (string) $p['box'][0] );
					$w->set_width( (string) $p['box'][1] );
					$w->set_height( (string) $p['box'][2] );
					$w->save();
				}
			}
			$fatto = 'schede';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri&c=pesi&pesi=' . $fatto ) );
		exit;
	}
}
