<?php
/**
 * Plugin Name: Seller Sync for Amazon – profilo di esempio
 * Description: Esempio di personalizzazione per un negozio. Copialo in wp-content/mu-plugins/ e adattalo.
 *
 * Tutti i filtri sono facoltativi: usa solo quelli che ti servono.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Gruppo del prodotto: qui il materiale ricavato dal nome. Modello "Crea su Amazon" e tabella A+ restano nello stesso gruppo.
add_filter( 'ssfa_gruppo', fn( $g, $nome ) => false !== stripos( $nome, 'inox' ) ? 'inox' : 'altro', 10, 2 );

// "Crea sul sito": categoria WooCommerce in base al titolo Amazon.
add_filter(
	'ssfa_import_categorie',
	function ( $ids, $titolo ) {
		$t = get_term_by( 'name', false !== stripos( $titolo, 'inox' ) ? 'Acciaio inox' : 'Accessori', 'product_cat' );
		return $t ? array( $t->term_id ) : $ids;
	},
	10,
	2
);

// "Crea su Amazon": prefisso SKU e dati proposti (se la tua scheda modello su Amazon non li ha).
add_filter( 'ssfa_prefisso_sku', fn() => 'WEB_' );
add_filter(
	'ssfa_dati_base',
	fn( $d, $nome ) => array_merge(
		$d,
		array_filter(
			array(
				'marca'      => $d['marca'] ? '' : 'IlMioMarchio',
				'produttore' => $d['produttore'] ? '' : 'IlMioMarchio',
				'origine'    => $d['origine'] ? '' : 'IT',
			)
		)
	),
	10,
	2
);

/* ---------- A+ ---------- */

// Solo i prodotti della categoria "Pentole" ricevono l'A+.
add_filter( 'ssfa_aplus_idoneo', fn( $ok, $p ) => $ok && has_term( 'pentole', 'product_cat', $p->get_id() ), 10, 2 );

// Dati extra ricavati dal prodotto (qui: diametro dal nome, es. "Ø 24 cm").
add_filter(
	'ssfa_aplus_info',
	function ( $info, $p ) {
		preg_match( '/(\d{2})\s*cm/i', $p->get_name(), $m );
		return $info + array( 'diametro' => $m ? $m[1] . ' cm' : '' );
	},
	10,
	2
);

// Tabella di confronto: righe e valori (stesso ordine).
add_filter( 'ssfa_aplus_righe', fn() => array( 'Diametro', 'Materiale' ) );
add_filter( 'ssfa_aplus_valori', fn( $v, $info ) => array( $info['diametro'] ?: 'n.d.', 'inox' === $info['gruppo'] ? 'Acciaio inox' : 'Altro' ), 10, 2 );

/*
 * Testi e immagini A+. Un "asset" della libreria A+ già presente su Amazon è:
 * array( uploadDestinationId, larghezza, altezza, offset_x, offset_y, testo_alternativo, url_per_anteprima )
 * Nei 3 blocchi il terzo valore può essere un asset, un indice di foto del prodotto (0, 1, 2) o null.
 * Amazon rifiuta alcuni caratteri (ad es. la lineetta lunga "—").
 */
add_filter(
	'ssfa_aplus_testi',
	function ( $tx, $info ) {
		$tx['header_title'] = 'IlMioMarchio: pentole per la cucina di tutti i giorni';
		$tx['tre_titolo']   = 'Perché sceglierla';
		$tx['tre']          = array(
			array( 'Fondo spesso', 'Distribuisce il calore in modo uniforme.', 0 ),
			array( 'Manici robusti', 'Rivettati e sicuri anche in forno.', 1 ),
			array( 'Facile da pulire', 'Lavabile in lavastoviglie.', 2 ),
		);
		$tx['prep_titolo']  = 'Uso e pulizia';
		$tx['prep']         = array( 'Lavare prima del primo utilizzo.', 'Non usare pagliette abrasive.' );
		// Immagine di testata già presente nella libreria A+ (970x600 o più grande):
		// $tx['header_img'] = array( 'aplus-media-library-service-media/xxxx.jpg', 1940, 1200, 0, 0, 'Pentola in cucina', '' );
		return $tx;
	},
	10,
	2
);
