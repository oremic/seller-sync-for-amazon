<?php
/**
 * Plugin Name: Seller Sync for Amazon
 * Plugin URI: https://github.com/oremic/seller-sync-for-amazon
 * Description: Sincronizza prezzi e quantità tra Amazon (Seller Central, SP-API) e WooCommerce, crea prodotti da Amazon al sito e dal sito ad Amazon, genera contenuti A+.
 * Version: 1.84.8
 * Author: oremic
 * Author URI: https://github.com/oremic
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: seller-sync-for-amazon
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SSFA_VERSION', '1.84.8' );
define( 'SSFA_DIR', plugin_dir_path( __FILE__ ) );
define( 'SSFA_URL', plugin_dir_url( __FILE__ ) );

require_once SSFA_DIR . 'includes/class-api.php';
require_once SSFA_DIR . 'includes/class-sync.php';
require_once SSFA_DIR . 'includes/class-importer.php';
require_once SSFA_DIR . 'includes/class-creator.php';
require_once SSFA_DIR . 'includes/class-aplus.php';
require_once SSFA_DIR . 'includes/class-stock.php';
require_once SSFA_DIR . 'includes/class-monitor.php';
require_once SSFA_DIR . 'includes/class-spedizioni.php';
require_once SSFA_DIR . 'includes/class-spedireonline.php';
require_once SSFA_DIR . 'includes/class-sellsend.php';
require_once SSFA_DIR . 'includes/class-vendite.php';
require_once SSFA_DIR . 'includes/class-ordini-amz.php';
require_once SSFA_DIR . 'includes/class-fatture.php';
require_once SSFA_DIR . 'includes/class-etichette.php';
require_once SSFA_DIR . 'includes/class-pesi.php';
require_once SSFA_DIR . 'includes/class-resi.php';
require_once SSFA_DIR . 'includes/class-gls.php';
require_once SSFA_DIR . 'includes/class-stampa.php';
require_once SSFA_DIR . 'includes/class-admin.php';

/**
 * Costo d'invio ai magazzini FBA per unità venduta: per pezzo (pesante o leggero, secondo le parole
 * delle impostazioni cercate in SKU e titolo) moltiplicato per i pezzi della confezione ("[2 PEZZI]").
 */
function ssfa_invio_fba( $sku, $titolo ) {
	$s       = ssfa_settings();
	$testo   = mb_strtolower( $sku . ' ' . $titolo );
	$leggero = false;
	foreach ( array_filter( array_map( 'trim', explode( ',', mb_strtolower( (string) $s['fba_leggeri'] ) ) ) ) as $parola ) {
		if ( false !== strpos( $testo, $parola ) ) {
			$leggero = true;
			break;
		}
	}
	$pezzi = class_exists( 'SSFA_Sync' ) ? max( 1, SSFA_Sync::pezzi( (string) $titolo ) ) : 1;
	return ( $leggero ? (float) $s['fba_invio_leggero'] : (float) $s['fba_invio'] ) * $pezzi;
}

/** Elenco di email separate da virgola, solo quelle valide: "a@b.it, c@d.it". */
function ssfa_email_lista( $testo ) {
	return implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) $testo ) ), 'is_email' ) );
}

/**
 * Impostazioni con valori predefiniti.
 */
function ssfa_settings() {
	$defaults = array(
		'client_id'      => '',
		'client_secret'  => '',
		'refresh_token'  => '',
		'seller_id'      => '',
		'marketplace_id' => 'APJ6JRA9NG5V4', // amazon.it
		'endpoint'       => 'https://sellingpartnerapi-eu.amazon.com',
		'default_mode'   => 'amazon',        // amazon = Amazon comanda, site = il sito comanda
		'markup'         => 0,               // % applicata al prezzo del sito rispetto ad Amazon
		'interval'       => 'twicedaily',    // frequenza aggiornamento automatico
		'auto_sync'      => 0,               // 0 = solo anteprima, 1 = applica davvero le modifiche
		'stock_sync'     => 1,               // 1 = quantità Amazon -> sito in automatico (Amazon comanda)
		'order_push'     => 1,               // 1 = un ordine sul sito scala subito la quantità su Amazon
		'alerts_on'      => 1,               // 1 = email quando i controlli trovano novità
		'alert_email'    => get_option( 'admin_email' ),
		'alert_days'     => 14,              // avviso se la scorta finisce entro questi giorni
		'site_fee_pct'   => 0,               // costo dei pagamenti sul sito in % (PayPal, Stripe…)
		'iva_pct'        => 22,              // aliquota IVA dei prezzi di vendita (per l'utile senza IVA)
		'sped_pacco'     => 0,               // costo corriere per pacco spedito da te, senza IVA
		'imb_pacco'      => 0,               // costo imballaggio per pacco spedito da te, senza IVA
		'fba_invio'      => 0,
		'iva_comm_detraibile' => 1,          // 1 = l'IVA sulle commissioni Amazon è a credito (non è un costo)
		'fba_invio_leggero' => 0,            // invio FBA per pezzo dei prodotti leggeri
		'fba_leggeri'    => '',              // parole (SKU o titolo) dei prodotti leggeri, separate da virgola
		'ss_email'       => '',              // accesso a GLS Sell&Send (telefono del destinatario), facoltativo
		'ss_password'    => '',              // cifrata
		'so_email'       => '',              // accesso al portale spedireonline.net (SDA), facoltativo
		'so_password'    => '',              // cifrata
		'so_api_user'    => '',              // utente API spedireonline (Gestione Spedizioni/Ritiri, Basic Auth): resi e ritiri fuori sede
		'so_api_pass'    => '',              // password API, cifrata
		'so_token'       => '',              // token API spedireonline (BSSI-TokenKey), cifrato: tracking SDA senza login
		'gls_sede'       => '',              // sigla della sede GLS (2 caratteri, es. FW)
		'gls_cliente'    => '',
		'gls_ws_cliente'   => '',            // web service etichette GLS (Label Service): codice cliente
		'gls_ws_pass'      => '',            // password del web service, cifrata
		'gls_ws_contratto' => '',            // codice contratto GLS
		'gls_nome'       => '',              // nome sul contratto GLS (firma delle segnalazioni alla sede)
		'gls_email'      => '',              // email della sede GLS (anche più, separate da virgola)
		'gls_email_cc'   => '',              // in copia (anche più)              // email della sede GLS per le segnalazioni              // codice cliente GLS Italia per il tracking ufficiale
		'sped_email'     => 1,
		'vendite_on'     => 0,               // 1 = importa gli ordini Amazon in WooCommerce (stato "Amazon")
		'vendite_dal'    => gmdate( 'Y' ) . '-01-01', // da quale data importare               // 1 = riepilogo spedizioni via email ogni mattina               // costo per pezzo per mandare la merce ai magazzini Amazon (FBA), senza IVA
	);
	return wp_parse_args( get_option( 'ssfa_settings', array() ), $defaults );
}

// Intervallo ogni 5 minuti per controllare lo stato del report Amazon.
add_filter(
	'cron_schedules',
	function ( $s ) {
		$s['ssfa_5min'] = array(
			'interval' => 300,
			'display'  => 'Ogni 5 minuti (Seller Sync)',
		);
		return $s;
	}
);

register_activation_hook(
	__FILE__,
	function () {
		add_option( 'ssfa_settings', array(), '', false );
		add_option( 'ssfa_listings', array(), '', false );
		add_option( 'ssfa_log', array(), '', false );
		add_option( 'ssfa_state', array(), '', false );
		SSFA_Sync::reschedule();
		SSFA_Monitor::pianifica();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'ssfa_cron_start' );
		wp_clear_scheduled_hook( 'ssfa_cron_poll' );
		wp_clear_scheduled_hook( 'ssfa_cron_controlli' );
		wp_clear_scheduled_hook( 'ssfa_cron_controlli_poll' );
		wp_clear_scheduled_hook( 'ssfa_cron_spedizioni' );
		wp_clear_scheduled_hook( 'ssfa_cron_spedizioni_passo' );
		wp_clear_scheduled_hook( 'ssfa_cron_vendite' );
		wp_clear_scheduled_hook( 'ssfa_cron_vendite_extra' );
	}
);

// Compatibile con la tabella ordini HPOS e con carrello/checkout a blocchi (il plugin non tocca gli ordini).
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'ssfa_cron_start', array( 'SSFA_Sync', 'start_report' ) );
add_action( 'ssfa_cron_poll', array( 'SSFA_Sync', 'poll_report' ) );
add_action( 'ssfa_cron_controlli', array( 'SSFA_Monitor', 'avvia' ) );
add_action( 'ssfa_cron_controlli_poll', array( 'SSFA_Monitor', 'cron_poll' ) );
SSFA_Stock::init();
SSFA_Spedizioni::init();
SSFA_Vendite::init();
SSFA_Ordini_Amz::init();
SSFA_Fatture::init();
SSFA_Etichette::init();
SSFA_Pesi::init();
SSFA_Resi::init();
SSFA_Gls::init();
SSFA_Stampa::init();

add_action(
	'plugins_loaded',
	function () {
		if ( is_admin() ) {
			SSFA_Admin::init();
			add_action( 'admin_init', array( 'SSFA_Monitor', 'pianifica' ) );
		}
	}
);
