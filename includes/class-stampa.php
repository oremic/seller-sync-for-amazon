<?php
/**
 * Stampa diretta: i PDF di etichette e conferme d'ordine vanno in una coda sul sito,
 * un piccolo agente sul computer (Mac o Windows) li prende e li manda alla stampante scelta, senza aprirli.
 *
 * @package SellerSyncForAmazon
 */

defined( 'ABSPATH' ) || exit;

class SSFA_Stampa {

	const OPT = 'ssfa_stampa';
	const JOB = 'ssfa_stampa_job';
	/** Oltre questi secondi senza notizie l'agente è considerato spento. */
	const ONLINE = 300;
	/** Un lavoro non stampato entro 15 minuti scade (niente stampe a sorpresa più tardi). */
	const SCADE = 900;
	/** Versione dell'agente Windows: se quella installata è diversa, l'agente si aggiorna da solo. */
	const VER_WIN = '8';
	/** SumatraPDF portatile (versione che va ancora su Windows 7): su Windows stampa i PDF senza aprirli. */
	const SUMATRA = 'https://files.sumatrapdfreader.org/software/sumatrapdf/rel/3.5.2/SumatraPDF-3.5.2';

	public static function init() {
		add_action( 'wp_ajax_ssfa_stampa_coda', array( __CLASS__, 'ajax_coda' ) );
		add_action( 'wp_ajax_ssfa_stampa_stato', array( __CLASS__, 'ajax_stato' ) );
		add_action( 'wp_ajax_ssfa_stampa_prova', array( __CLASS__, 'ajax_prova' ) );
		add_action( 'wp_ajax_ssfa_stampa_agente', array( __CLASS__, 'agente' ) );
		add_action( 'wp_ajax_nopriv_ssfa_stampa_agente', array( __CLASS__, 'agente' ) );
		add_action( 'admin_post_ssfa_stampa_salva', array( __CLASS__, 'salva' ) );
	}

	/**
	 * Impostazioni. et/conf = "agente|stampante"; agenti = id computer => visto, so (mac/win), st (stampanti).
	 * La chiave segreta degli agenti si crea al primo uso.
	 */
	public static function opt() {
		$o = wp_parse_args( (array) get_option( self::OPT, array() ), array( 'modo' => 'pdf', 'et' => '', 'conf' => '', 'k' => '', 'amz' => 0, 'agenti' => array() ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $o['k'] ) ) {
			$o['k'] = bin2hex( random_bytes( 16 ) );
			update_option( self::OPT, $o, false );
		}
		return $o;
	}

	private static function online( $o, $ag ) {
		return isset( $o['agenti'][ $ag ] ) && time() - (int) $o['agenti'][ $ag ]['visto'] < self::ONLINE;
	}

	/** Nome leggibile di una scelta "agente|stampante". */
	private static function nome( $val ) {
		$p = explode( '|', (string) $val, 2 );
		return str_replace( '_', ' ', $p[1] ?? $p[0] );
	}

	/** Ordini Amazon in stampa diretta con la conferma A4 del plugin (invece della distinta di Seller Central)? */
	public static function amz_a4() {
		$o = self::opt();
		return 'diretto' === $o['modo'] && ! empty( $o['amz'] );
	}

	private static function dir( $o = null ) {
		$o  = $o ? $o : self::opt();
		$up = wp_upload_dir();
		$d  = trailingslashit( $up['basedir'] ) . 'ssfa-stampa/' . $o['k'];
		if ( ! is_dir( $d ) ) {
			wp_mkdir_p( $d );
			file_put_contents( dirname( $d ) . '/index.html', '' ); // phpcs:ignore
			file_put_contents( $d . '/index.html', '' ); // phpcs:ignore
		}
		return $d;
	}

	/** Lavori: aggiorna gli scaduti e riscrive coda.txt (job, agente, stampante, file, ora). */
	private static function lavori( $jobs = null ) {
		$jobs = null === $jobs ? (array) get_option( self::JOB, array() ) : $jobs;
		$d    = self::dir();
		$riga = '';
		foreach ( $jobs as $id => &$j ) {
			if ( 'coda' === $j['stato'] && time() - $j['t'] > self::SCADE ) {
				$j['stato'] = 'scaduto';
				$j['msg']   = 'il computer con l\'agente non l\'ha preso in tempo';
			}
			if ( 'coda' === $j['stato'] ) {
				$riga .= $id . "\t" . $j['ag'] . "\t" . $j['q'] . "\t" . $j['f'] . "\t" . $j['t'] . "\n";
			} elseif ( ! empty( $j['f'] ) ) {
				wp_delete_file( $d . '/' . $j['f'] );
				$j['f'] = '';
			}
		}
		unset( $j );
		$jobs = array_slice( $jobs, -30, null, true );
		update_option( self::JOB, $jobs, false );
		file_put_contents( $d . '/coda.txt', $riga ); // phpcs:ignore
		return $jobs;
	}

	/** Mette un PDF in coda per la stampante delle etichette ('et') o delle conferme ('conf'). */
	public static function accoda( $pdf, $tipo ) {
		$o   = self::opt();
		$val = (string) ( 'conf' === $tipo ? $o['conf'] : $o['et'] );
		$p   = explode( '|', $val, 2 );
		if ( 2 !== count( $p ) ) {
			return new WP_Error( 'q', 'scegli la stampante ' . ( 'conf' === $tipo ? 'delle conferme d\'ordine' : 'delle etichette' ) . ' in ⚙️ Corrieri → 🖨️ Stampa' );
		}
		if ( ! self::online( $o, $p[0] ) ) {
			$v = (int) ( $o['agenti'][ $p[0] ]['visto'] ?? 0 );
			return new WP_Error( 'off', 'il computer ' . $p[0] . ' con l\'agente di stampa non risponde' . ( $v ? ' (ultimo contatto ' . human_time_diff( $v ) . ' fa)' : '' ) );
		}
		if ( 0 !== strpos( (string) $pdf, '%PDF' ) ) {
			return new WP_Error( 'pdf', 'il file da stampare non è un PDF' );
		}
		$id = bin2hex( random_bytes( 5 ) );
		$f  = bin2hex( random_bytes( 12 ) ) . '.pdf';
		file_put_contents( self::dir( $o ) . '/' . $f, $pdf ); // phpcs:ignore
		$jobs        = (array) get_option( self::JOB, array() );
		$jobs[ $id ] = array( 't' => time(), 'ag' => $p[0], 'q' => $p[1], 'f' => $f, 'tipo' => $tipo, 'stato' => 'coda', 'msg' => '', 'u' => get_current_user_id() );
		self::lavori( $jobs );
		return array( 'job' => $id, 'stampante' => self::nome( $val ) );
	}

	private static function controlla() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'ssfa_stampa', false, false ) ) {
			wp_send_json_error( 'permesso negato' );
		}
	}

	public static function ajax_coda() {
		self::controlla();
		$tipo = 'conf' === ( $_POST['tipo'] ?? '' ) ? 'conf' : 'et'; // phpcs:ignore
		$tmp  = $_FILES['pdf']['tmp_name'] ?? ''; // phpcs:ignore
		if ( ! $tmp || ! is_uploaded_file( $tmp ) || filesize( $tmp ) > 30 * MB_IN_BYTES ) {
			wp_send_json_error( 'PDF non ricevuto' );
		}
		$r = self::accoda( (string) file_get_contents( $tmp ), $tipo ); // phpcs:ignore
		is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( $r );
	}

	public static function ajax_stato() {
		self::controlla();
		$jobs = self::lavori();
		$out  = array();
		foreach ( array_filter( explode( ',', (string) ( $_POST['jobs'] ?? '' ) ) ) as $id ) { // phpcs:ignore
			if ( isset( $jobs[ $id ] ) ) {
				$out[ $id ] = array( 'stato' => $jobs[ $id ]['stato'], 'msg' => $jobs[ $id ]['msg'], 'stampante' => self::nome( $jobs[ $id ]['q'] ) );
			}
		}
		wp_send_json_success( $out );
	}

	/** Pagina di prova: piccolo PDF fatto qui, alla misura della stampante. */
	public static function ajax_prova() {
		self::controlla();
		$tipo = 'conf' === ( $_POST['tipo'] ?? '' ) ? 'conf' : 'et'; // phpcs:ignore
		$pdf  = 'conf' === $tipo ? self::pdf_prova( 595, 842 ) : self::pdf_prova( 312, 340 );
		$r    = self::accoda( $pdf, $tipo );
		is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( $r );
	}

	private static function pdf_prova( $w, $h ) {
		$t   = 'Prova stampa diretta - ' . wp_date( 'd/m/Y H:i' );
		$s   = 'BT /F1 16 Tf 20 ' . ( $h - 50 ) . ' Td (' . $t . ') Tj ET 10 10 ' . ( $w - 20 ) . ' ' . ( $h - 20 ) . ' re S';
		$obj = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $w . ' ' . $h . '] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			'<< /Length ' . strlen( $s ) . " >>\nstream\n" . $s . "\nendstream",
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
		);
		$pdf = "%PDF-1.4\n";
		$pos = array();
		foreach ( $obj as $i => $x ) {
			$pos[] = strlen( $pdf );
			$pdf  .= ( $i + 1 ) . " 0 obj\n" . $x . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $obj ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $pos as $p ) {
			$pdf .= sprintf( "%010d 00000 n \n", $p );
		}
		return $pdf . 'trailer << /Size ' . ( count( $obj ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
	}

	/** Chiamate degli agenti (senza login, con la chiave segreta). */
	public static function agente() {
		$o = self::opt();
		if ( ! hash_equals( $o['k'], (string) wp_unslash( $_REQUEST['k'] ?? '' ) ) ) { // phpcs:ignore
			status_header( 403 );
			exit;
		}
		$op = (string) ( $_REQUEST['op'] ?? '' ); // phpcs:ignore
		if ( 'installa' === $op && 'cmd' === ( $_REQUEST['fmt'] ?? '' ) ) {
			// Installatore Windows da doppio clic: avvia PowerShell che scarica e installa tutto.
			$u = admin_url( 'admin-ajax.php?action=ssfa_stampa_agente&op=installa&so=win&k=' . $o['k'] );
			nocache_headers();
			header( 'Content-Type: application/octet-stream' );
			header( 'Content-Disposition: attachment; filename="installa-stampa-diretta.cmd"' );
			echo "@echo off\r\necho Installo l'agente di stampa diretta...\r\n";
			echo 'powershell -NoProfile -ExecutionPolicy Bypass -Command "$x=New-Object -Com MSXML2.XMLHTTP.6.0;$x.open(\'GET\',\'' . $u . '\',0);$x.send();iex $x.responseText"' . "\r\n"; // phpcs:ignore
			echo "echo.\r\npause\r\n";
			exit;
		}
		if ( 'installa' === $op ) {
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo self::installatore( $o, 'win' === ( $_REQUEST['so'] ?? '' ) ); // phpcs:ignore
			exit;
		}
		$ag = substr( preg_replace( '/[^A-Za-z0-9-]/', '', (string) wp_unslash( $_POST['id'] ?? '' ) ), 0, 40 ); // phpcs:ignore
		$ag = '' === $ag ? 'pc' : $ag;
		$a  = $o['agenti'][ $ag ] ?? array( 'st' => array() );
		if ( 'ciao' === $op ) {
			$nuove   = array_slice( array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', (string) wp_unslash( $_POST['stampanti'] ?? '' ) ) ) ) ), 0, 30 ); // phpcs:ignore
			$a['st'] = $nuove ? $nuove : (array) ( $a['st'] ?? array() ); // elenco vuoto: tiene quello di prima
			$a['so']    = 'win' === ( $_POST['so'] ?? '' ) ? 'win' : 'mac'; // phpcs:ignore
			$a['err']   = mb_substr( sanitize_text_field( wp_unslash( $_POST['err'] ?? '' ) ), 0, 300 ); // phpcs:ignore
			$a['righe'] = (int) ( $_POST['righe'] ?? 0 ); // phpcs:ignore
			$a['v']     = sanitize_text_field( wp_unslash( $_POST['v'] ?? '' ) ); // phpcs:ignore
		} elseif ( 'fatto' === $op ) {
			$jobs = (array) get_option( self::JOB, array() );
			$id   = sanitize_key( wp_unslash( $_POST['job'] ?? '' ) ); // phpcs:ignore
			$es   = sanitize_key( wp_unslash( $_POST['esito'] ?? '' ) ); // phpcs:ignore
			if ( isset( $jobs[ $id ] ) && 'coda' === $jobs[ $id ]['stato'] && $jobs[ $id ]['ag'] === $ag ) {
				$jobs[ $id ]['stato'] = in_array( $es, array( 'ok', 'errore', 'scaduto' ), true ) ? $es : 'errore';
				$jobs[ $id ]['msg']   = mb_substr( sanitize_text_field( wp_unslash( $_POST['msg'] ?? '' ) ), 0, 200 ); // phpcs:ignore
				update_option( self::JOB, $jobs, false );
			}
		} else {
			wp_send_json_error();
		}
		$a['visto']          = time();
		$o['agenti'][ $ag ] = $a;
		update_option( self::OPT, $o, false );
		self::lavori();
		wp_send_json_success( array( 'v' => self::VER_WIN ) );
	}

	/** Script che installa l'agente: bash + launchd sul Mac, PowerShell + avvio automatico su Windows. */
	private static function installatore( $o, $win ) {
		$up = wp_upload_dir();
		$r  = array(
			'__K__'    => $o['k'],
			'__CODA__' => trailingslashit( $up['baseurl'] ) . 'ssfa-stampa/' . $o['k'],
			'__AJAX__' => admin_url( 'admin-ajax.php' ),
			'__VER__'   => self::VER_WIN,
			'__SUM32__' => self::SUMATRA . '.exe',
			'__SUM64__' => self::SUMATRA . '-64.exe',
		);
		return strtr( $win ? self::INST_WIN : self::INST_MAC, $r );
	}

	const INST_MAC = <<<'SH'
#!/bin/bash
# Installa (o aggiorna) l'agente di stampa diretta sul Mac.
set -e
D="$HOME/Library/Application Support/ssfa-stampa"
P="$HOME/Library/LaunchAgents/it.ssfa.stampa.plist"
mkdir -p "$D" "$HOME/Library/LaunchAgents"
cat > "$D/agente.sh" <<'FINEAGENTE'
#!/bin/bash
# Agente di stampa diretta (Seller Sync for Amazon): prende i PDF in coda sul sito e li stampa con lp.
K='__K__'
CODA='__CODA__'
AJAX='__AJAX__'
ID=$( (scutil --get LocalHostName 2>/dev/null || hostname -s) | tr -cd 'A-Za-z0-9-')
FATTI="$HOME/Library/Application Support/ssfa-stampa/fatti.txt"
touch "$FATTI"
ultimo=0; ultcal=0
while true; do
	ora=$(date +%s)
	if [ $((ora - ultimo)) -ge 120 ]; then
		st=$(lpstat -e 2>/dev/null | paste -sd, -)
		curl -sf -m 20 -d action=ssfa_stampa_agente -d op=ciao -d so=mac --data-urlencode "id=$ID" --data-urlencode "k=$K" --data-urlencode "stampanti=$st" "$AJAX" >/dev/null && ultimo=$ora
	fi
	coda=$(curl -sf -m 15 "$CODA/coda.txt?$ora")
	if [ -n "$coda" ]; then
		while IFS=$'\t' read -r job ag q f ts; do
			[ -n "$job" ] && [ "$ag" = "$ID" ] || continue
			msg=''
			if grep -qx "$job" "$FATTI"; then
				esito=ok
			elif [ $((ora - ts)) -gt 900 ]; then
				esito=scaduto
			else
				tmp="${TMPDIR:-/tmp}/ssfa-$job.pdf"
				if curl -sf -m 90 -o "$tmp" "$CODA/$f"; then
					# Phomemo (TSPL): alla prima stampa del giorno la calibriamo (GAPDETECT), altrimenti la prima etichetta esce spostata.
					case "$q" in *PM*241*|*[Pp]homemo*)
						oggi=$(date +%F)
						[ "$ultcal" != "$oggi" ] && { printf 'GAPDETECT\r\n' | lp -d "$q" -o raw >/dev/null 2>&1; sleep 3; }
						ultcal=$oggi;;
					esac
					if msg=$(lp -d "$q" -o fit-to-page "$tmp" 2>&1); then
						esito=ok; echo "$job" >> "$FATTI"
						# Stampante condivisa da Windows che chiede la password: il lavoro resterebbe fermo in coda.
						jid=$(echo "$msg" | grep -o "$q-[0-9]*" | head -1); sleep 3
						if [ -n "$jid" ] && lpstat -l -o "$q" 2>/dev/null | grep -A3 "^$jid " | grep -q 'held-for-authentication'; then
							cancel "$jid"; esito=errore; msg='la stampante condivisa chiede la password: installa l agente sul PC Windows dove e collegata'
						fi
					else
						esito=errore
					fi
				else
					esito=errore; msg='PDF non scaricato'
				fi
				rm -f "$tmp"
			fi
			curl -sf -m 20 -d action=ssfa_stampa_agente -d op=fatto --data-urlencode "id=$ID" --data-urlencode "k=$K" --data-urlencode "job=$job" --data-urlencode "esito=$esito" --data-urlencode "msg=$msg" "$AJAX" >/dev/null
		done <<< "$coda"
		tail -n 100 "$FATTI" > "$FATTI.t" && mv "$FATTI.t" "$FATTI"
	fi
	sleep 4
done
FINEAGENTE
chmod 700 "$D/agente.sh"
cat > "$P" <<FINEPLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>Label</key><string>it.ssfa.stampa</string>
<key>ProgramArguments</key><array><string>/bin/bash</string><string>$D/agente.sh</string></array>
<key>RunAtLoad</key><true/>
<key>KeepAlive</key><true/>
<key>ProcessType</key><string>Background</string>
<key>StandardErrorPath</key><string>$D/errori.log</string>
</dict></plist>
FINEPLIST
launchctl bootout "gui/$(id -u)/it.ssfa.stampa" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$P"
echo "Agente di stampa installato: torna sul sito, tra pochi secondi risulta collegato."
SH;

	const INST_WIN = <<<'PS'
# Installa (o aggiorna) l'agente di stampa diretta su Windows: va anche su Windows 7 con PowerShell 2, senza amministratore.
# Internet passa da MSXML2.XMLHTTP (lo stesso motore di Internet Explorer), che su Windows 7 sa usare TLS 1.2.
$ErrorActionPreference = 'Stop'
$D = Join-Path $env:LOCALAPPDATA 'ssfa-stampa'
New-Item -ItemType Directory -Force -Path $D | Out-Null
$SUM = Join-Path $D 'SumatraPDF.exe'
if (-not (Test-Path $SUM)) {
	Write-Host 'Scarico SumatraPDF (serve per stampare i PDF senza aprirli)...'
	$u = '__SUM32__'
	if ([IntPtr]::Size -eq 8) { $u = '__SUM64__' }
	# Tre tentativi: motore di Internet Explorer, WinHTTP, .NET con TLS 1.2.
	$ok = $false
	foreach ($com in 'MSXML2.XMLHTTP.6.0', 'MSXML2.ServerXMLHTTP.6.0') {
		if ($ok) { break }
		try {
			$x = New-Object -ComObject $com
			$x.open('GET', $u, $false); $x.send()
			if ($x.status -eq 200) { [IO.File]::WriteAllBytes($SUM, [byte[]]$x.responseBody); $ok = $true }
		} catch { }
	}
	if (-not $ok) {
		try { [Net.ServicePointManager]::SecurityProtocol = 3072; (New-Object Net.WebClient).DownloadFile($u, $SUM); $ok = $true } catch { }
	}
	if (-not $ok) { throw "Download di SumatraPDF non riuscito: scaricalo a mano da $u e salvalo come $SUM, poi rilancia." }
}
$agente = @'
# Agente di stampa diretta (Seller Sync for Amazon): prende i PDF in coda sul sito e li stampa con SumatraPDF.
# Attenzione: in PowerShell $coda e $CODA sono la stessa variabile.
$K = '__K__'; $CODA = '__CODA__'; $AJAX = '__AJAX__'
$D = Join-Path $env:LOCALAPPDATA 'ssfa-stampa'
$SUM = Join-Path $D 'SumatraPDF.exe'
$FATTI = Join-Path $D 'fatti.txt'
$ID = $env:COMPUTERNAME -replace '[^A-Za-z0-9-]', ''
$mx = New-Object System.Threading.Mutex($false, 'Local\ssfa-stampa')
try { if (-not $mx.WaitOne(0)) { exit } } catch [System.Threading.AbandonedMutexException] { }
if (-not (Test-Path $FATTI)) { New-Item -ItemType File -Path $FATTI | Out-Null }
function Http($u, $corpo) {
	$x = New-Object -ComObject 'MSXML2.XMLHTTP.6.0'
	if ($corpo) { $x.open('POST', $u, $false); $x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded'); $x.send($corpo) } else { $x.open('GET', $u, $false); $x.send() }
	if ($x.status -ne 200) { throw "HTTP $($x.status)" }
	$x
}
function Invia($h) {
	$h['action'] = 'ssfa_stampa_agente'; $h['k'] = $K; $h['id'] = $ID
	$c = ($h.Keys | ForEach-Object { $_ + '=' + [Uri]::EscapeDataString([string]$h[$_]) }) -join '&'
	Http $AJAX $c | Out-Null
}
$LOG = Join-Path $D 'agente.log'
$err = ''; $righe = 0
function Nota($t) {
	Add-Content -Path $LOG -Value ((Get-Date -Format 'dd/MM HH:mm:ss') + ' ' + $t)
	if ((Get-Item $LOG).Length -gt 100000) { Remove-Item $LOG -Force }
}
Nota "avvio agente $ID, PowerShell $($PSVersionTable.PSVersion)"
# Stampanti termiche Phomemo (TSPL): dopo l'accensione non sanno dove inizia l'etichetta e la prima esce spostata.
# Alla prima stampa del giorno le mandiamo GAPDETECT (la stessa "etichetta di apprendimento" del tasto): poi va bene tutto il giorno.
$RAWCS = "
using System; using System.Runtime.InteropServices;
public class SsfaRaw {
	[StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] public class DI { public string nome; public string file; public string tipo; }
	[DllImport(`"winspool.drv`", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool OpenPrinter(string p, out IntPtr h, IntPtr d);
	[DllImport(`"winspool.drv`")] static extern bool ClosePrinter(IntPtr h);
	[DllImport(`"winspool.drv`", CharSet = CharSet.Unicode, SetLastError = true)] static extern int StartDocPrinter(IntPtr h, int l, [In] DI d);
	[DllImport(`"winspool.drv`")] static extern bool EndDocPrinter(IntPtr h);
	[DllImport(`"winspool.drv`")] static extern bool StartPagePrinter(IntPtr h);
	[DllImport(`"winspool.drv`")] static extern bool EndPagePrinter(IntPtr h);
	[DllImport(`"winspool.drv`", SetLastError = true)] static extern bool WritePrinter(IntPtr h, byte[] b, int n, out int w);
	public static void Invia(string p, byte[] b) {
		IntPtr h;
		if (!OpenPrinter(p, out h, IntPtr.Zero)) { throw new Exception(`"stampante non trovata`"); }
		try {
			DI d = new DI(); d.nome = `"Calibrazione etichette`"; d.tipo = `"RAW`";
			if (StartDocPrinter(h, 1, d) == 0) { throw new Exception(`"la stampante non accetta comandi diretti`"); }
			int w; StartPagePrinter(h); WritePrinter(h, b, b.Length, out w); EndPagePrinter(h); EndDocPrinter(h);
		} finally { ClosePrinter(h); }
	}
}"
$CAL = @{}
function Calibra($q) {
	if ($q -notmatch 'PM.?241|phomemo') { return }
	$oggi = (Get-Date).ToString('yyyyMMdd')
	if ($CAL[$q] -eq $oggi) { return }
	$CAL[$q] = $oggi
	try {
		if (-not ('SsfaRaw' -as [type])) { Add-Type -TypeDefinition $RAWCS }
		[SsfaRaw]::Invia($q, [Text.Encoding]::ASCII.GetBytes("GAPDETECT`r`n"))
		Nota "calibrazione $q"; Start-Sleep -Seconds 3
	} catch { Nota "calibrazione non riuscita: $($_.Exception.Message)" }
}
# Se l'installatore riscrive questo file, l'agente si riavvia da solo con la versione nuova.
$ME = $MyInvocation.MyCommand.Path; $T0 = (Get-Item $ME).LastWriteTime
$VBS = Join-Path ([Environment]::GetFolderPath('Startup')) 'ssfa-stampa.vbs'
$ultimo = [datetime]::MinValue; $agg = [datetime]::MinValue
while ($true) {
	try {
		$ora = [int64](([datetime]::UtcNow - [datetime]'1970-01-01').TotalSeconds)
		if (((Get-Date) - $ultimo).TotalSeconds -ge 120) {
			$st = ''
			try { $st = (Get-WmiObject Win32_Printer | ForEach-Object { $_.Name }) -join ',' } catch { }
			if (-not $st) {
				# Riserva: elenco stampanti di .NET (se WMI non risponde).
				Add-Type -AssemblyName System.Drawing
				$st = @([Drawing.Printing.PrinterSettings]::InstalledPrinters) -join ','
			}
			$h = @{ op = 'ciao'; so = 'win'; stampanti = $st; err = $err; righe = $righe; v = '__VER__'; action = 'ssfa_stampa_agente'; k = $K; id = $ID }
			$r = Http $AJAX (($h.Keys | ForEach-Object { $_ + '=' + [Uri]::EscapeDataString([string]$h[$_]) }) -join '&')
			$ultimo = Get-Date
			# Aggiornamento automatico: se il sito ha una versione nuova, rilancia l'installatore (al massimo una volta l'ora).
			if ($r.responseText -match '"v":"(\d+)"' -and $matches[1] -ne '__VER__' -and ((Get-Date) - $agg).TotalMinutes -ge 60) {
				$agg = Get-Date; Nota "aggiorno alla versione $($matches[1])"
				Start-Process powershell.exe -WindowStyle Hidden -ArgumentList "-NoProfile -ExecutionPolicy Bypass -Command `"`$x=New-Object -Com MSXML2.XMLHTTP.6.0;`$x.open('GET','$($AJAX)?action=ssfa_stampa_agente&op=installa&so=win&k=$($K)',0);`$x.send();iex `$x.responseText`""
			}
		}
		$testo = [string](Http "$CODA/coda.txt?$ora" $null).responseText
		foreach ($l in ($testo -split "`n")) {
			$c = $l.Trim("`r") -split "`t"
			if ($c.Count -lt 5 -or $c[1] -ne $ID) { continue }
			$righe++
			$job = $c[0]; $msg = ''
			if (Select-String -Path $FATTI -Pattern "^$job$" -Quiet) {
				$esito = 'ok'
			} elseif ($ora - [int64]$c[4] -gt 900) {
				$esito = 'scaduto'
			} else {
				$tmp = Join-Path $env:TEMP "ssfa-$job.pdf"
				try {
					[IO.File]::WriteAllBytes($tmp, [byte[]](Http "$CODA/$($c[3])" $null).responseBody)
					Nota "stampo $job su $($c[2])"
						Calibra $c[2]
					$p = Start-Process -FilePath $SUM -ArgumentList "-print-to `"$($c[2])`" -print-settings fit -silent `"$tmp`"" -PassThru -WindowStyle Hidden
					$null = $p.Handle  # senza questo su PowerShell 2 il codice di uscita resta vuoto
					if (-not $p.WaitForExit(90000)) {
						$p.Kill(); $esito = 'errore'; $msg = 'SumatraPDF non risponde'
					} elseif ($p.ExitCode -eq 0 -or $p.ExitCode -eq $null) { $esito = 'ok'; Add-Content -Path $FATTI -Value $job } else { $esito = 'errore'; $msg = "SumatraPDF codice $($p.ExitCode)" }
				} catch { $esito = 'errore'; $msg = $_.Exception.Message }
				Nota "esito $job : $esito $msg"
				Remove-Item $tmp -Force -ErrorAction SilentlyContinue
			}
			Invia @{ op = 'fatto'; job = $job; esito = $esito; msg = $msg }
			$r = @(Get-Content $FATTI)
			if ($r.Count -gt 100) { $r[($r.Count - 100)..($r.Count - 1)] | Set-Content $FATTI }
		}
	} catch {
		$e = $_.Exception.Message + ' (riga ' + $_.InvocationInfo.ScriptLineNumber + ')'
		if ($e -ne $err) { Nota "errore: $e"; $err = $e; $ultimo = [datetime]::MinValue }
	}
	if ((Get-Item $ME).LastWriteTime -ne $T0) { Nota 'agente aggiornato: riavvio'; $mx.ReleaseMutex(); Start-Process wscript.exe -ArgumentList "`"$VBS`""; exit }
	Start-Sleep -Seconds 4
}
'@
Set-Content -Path (Join-Path $D 'agente.ps1') -Value $agente -Encoding UTF8
$vbs = Join-Path ([Environment]::GetFolderPath('Startup')) 'ssfa-stampa.vbs'
Set-Content -Path $vbs -Value ('CreateObject("WScript.Shell").Run "powershell -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File ""' + (Join-Path $D 'agente.ps1') + '""", 0, False')
Get-WmiObject Win32_Process -Filter "Name='powershell.exe'" | Where-Object { $_.CommandLine -like '*ssfa-stampa*agente.ps1*' } | ForEach-Object { $_.Terminate() | Out-Null }
Start-Process wscript.exe -ArgumentList "`"$vbs`""
Write-Host 'Agente di stampa installato: torna sul sito, tra pochi secondi risulta collegato.'
PS;

	public static function salva() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'ssfa_stampa_salva' ) ) {
			wp_die( 'Permesso negato' );
		}
		$o         = self::opt();
		$o['modo'] = 'diretto' === ( $_POST['modo'] ?? '' ) ? 'diretto' : 'pdf'; // phpcs:ignore
		$o['amz']  = empty( $_POST['amz'] ) ? 0 : 1; // phpcs:ignore
		foreach ( array( 'et', 'conf' ) as $c ) {
			$o[ $c ] = str_replace( array( "\t", "\n", "\r" ), '', sanitize_text_field( wp_unslash( $_POST[ $c ] ?? '' ) ) ); // phpcs:ignore
		}
		update_option( self::OPT, $o, false );
		wp_safe_redirect( admin_url( 'admin.php?page=ssfa-etichette&vista=corrieri&c=stampa&salvato=1' ) );
		exit;
	}

	/** Scheda ⚙️ Corrieri → 🖨️ Stampa. */
	public static function sezione() {
		$o   = self::opt();
		// Loghi veri: SVG dove c'è HTML, carattere di testo nei menu a tendina (non accettano immagini).
		$mela = '<svg viewBox="0 0 24 24" width="15" height="15" style="vertical-align:-2px" aria-label="Mac"><path fill="currentColor" d="M12.152 6.896c-.948 0-2.415-1.078-3.96-1.04-2.04.027-3.91 1.183-4.961 3.014-2.117 3.675-.546 9.103 1.519 12.09 1.013 1.454 2.208 3.09 3.792 3.039 1.52-.065 2.09-.987 3.935-.987 1.831 0 2.35.987 3.96.948 1.637-.026 2.676-1.48 3.676-2.948 1.156-1.688 1.636-3.325 1.662-3.415-.039-.013-3.182-1.221-3.22-4.857-.026-3.04 2.48-4.494 2.597-4.559-1.429-2.09-3.623-2.324-4.39-2.376-2-.156-3.675 1.09-4.61 1.09zM15.53 3.83c.843-1.012 1.4-2.427 1.245-3.83-1.207.052-2.662.805-3.532 1.818-.78.896-1.454 2.338-1.273 3.714 1.338.104 2.715-.688 3.559-1.701"/></svg>';
		$fin  = '<svg viewBox="0 0 24 24" width="14" height="14" style="vertical-align:-2px" aria-label="Windows"><path fill="#0078d4" d="M0 0h11.4v11.4H0zM12.6 0H24v11.4H12.6zM0 12.6h11.4V24H0zM12.6 12.6H24V24H12.6z"/></svg>';
		$ico  = fn( $a ) => 'win' === ( $a['so'] ?? '' ) ? $fin : $mela;
		// Il carattere  (mela Apple) si vede solo sui Mac: altrove si scrive «Mac».
		$suMac = false !== stripos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'Mac' ); // phpcs:ignore
		$etich = fn( $a ) => 'win' === ( $a['so'] ?? '' ) ? '⊞ Windows · ' : ( $suMac ? "\u{F8FF} Mac · " : 'Mac · ' );
		$sel = function ( $nome, $val ) use ( $o, $etich ) {
			$h    = '<select name="' . esc_attr( $nome ) . '"><option value="">— scegli —</option>';
			$trov = '' === $val;
			foreach ( $o['agenti'] as $ag => $a ) {
				$h .= '<optgroup label="' . esc_attr( $etich( $a ) . $ag . ( self::online( $o, $ag ) ? '' : ' (spento)' ) ) . '">';
				foreach ( (array) $a['st'] as $s ) {
					$v     = $ag . '|' . $s;
					$trov  = $trov || $v === $val;
					$h    .= '<option value="' . esc_attr( $v ) . '"' . selected( $val, $v, false ) . '>' . esc_html( str_replace( '_', ' ', $s ) ) . '</option>';
				}
				$h .= '</optgroup>';
			}
			if ( ! $trov ) {
				$h .= '<option value="' . esc_attr( $val ) . '" selected>' . esc_html( self::nome( $val ) ) . '</option>';
			}
			return $h . '</select>';
		};
		$base = admin_url( 'admin-ajax.php?action=ssfa_stampa_agente&op=installa&k=' . $o['k'] );
		echo '<div class="ssfa-box" style="margin:0 0 12px;max-width:900px">';
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="ssfa_stampa_salva">%s', esc_url( admin_url( 'admin-post.php' ) ), wp_nonce_field( 'ssfa_stampa_salva', '_wpnonce', true, false ) ); // phpcs:ignore
		echo '<h3 style="margin:0 0 8px">🖨️ Stampa di etichette e conferme d\'ordine</h3>';
		printf( '<p><label><input type="radio" name="modo" value="pdf"%s> <strong>📄 Come adesso</strong>: si apre il PDF e stampi tu</label><br><label><input type="radio" name="modo" value="diretto"%s> <strong>⚡ Diretta</strong>: va subito alla stampante scelta, senza aprire il PDF (se il computer non risponde si torna al PDF)</label></p>', checked( 'diretto' !== $o['modo'], true, false ), checked( 'diretto' === $o['modo'], true, false ) );
		printf( '<table class="form-table" style="margin:0"><tr><th>🏷️ Etichette</th><td>%s <button type="button" class="button ssfa-st-prova" data-tipo="et">Pagina di prova</button></td></tr><tr><th>🧾 Conferme d\'ordine</th><td>%s <button type="button" class="button ssfa-st-prova" data-tipo="conf">Pagina di prova</button><br><label style="display:inline-block;margin-top:8px"><input type="checkbox" name="amz" value="1"%s> Ordini Amazon: in stampa diretta usa la <strong>nostra conferma A4</strong> invece della distinta di Seller Central</label><br><small class="ssfa-sotto">Se non la spunti, per gli ordini Amazon compare il link alla distinta di Seller Central da stampare a mano (Amazon non la dà al sito).</small></td></tr></table>', $sel( 'et', $o['et'] ), $sel( 'conf', $o['conf'] ), checked( ! empty( $o['amz'] ), true, false ) ); // phpcs:ignore
		$st = array();
		foreach ( $o['agenti'] as $ag => $a ) {
			$st[] = ( self::online( $o, $ag ) ? '🟢 ' : '🔴 ' ) . $ico( $a ) . ' <strong>' . esc_html( $ag ) . '</strong> (ultimo contatto ' . esc_html( human_time_diff( (int) $a['visto'] ) ) . ' fa)' . ( ! empty( $a['err'] ) ? ' <span style="color:#b32d2e">⚠️ ' . esc_html( $a['err'] ) . '</span>' : '' );
		}
		printf( '<p>%s <span class="ssfa-st-esito" style="margin-left:8px"></span></p>', $st ? 'Computer con l\'agente: ' . implode( ' · ', $st ) : '🔴 <strong>Nessun agente installato</strong> — installalo qui sotto sul computer collegato alle stampanti' ); // phpcs:ignore
		echo '<p><button class="button button-primary">💾 Salva</button> <span class="ssfa-sotto">Prima di provare salva la stampante scelta.</span></p></form>';
		printf(
			'<details style="margin-top:10px"%s><summary style="cursor:pointer"><strong>Installa l\'agente</strong> (una volta sola per computer)</summary><p class="ssfa-sotto">Sul computer collegato alle stampanti incolla la riga, poi Invio. Parte da solo a ogni accensione e consuma pochissimo; usa le stampanti già installate.</p>'
			. '<p><strong>' . $mela . ' Mac</strong> — apri <em>Terminale</em>:<input type="text" readonly value="%s" onclick="this.select()" style="width:100%%;font-family:monospace;font-size:12px"><small class="ssfa-sotto">Per toglierlo: <code>launchctl bootout gui/$(id -u)/it.ssfa.stampa; rm -rf ~/Library/LaunchAgents/it.ssfa.stampa.plist ~/Library/Application\ Support/ssfa-stampa</code></small></p>'
			. '<p><strong>' . $fin . ' Windows</strong> (va anche su Windows 7): dal PC con le stampanti <a class="button button-primary" href="%s">⬇️ Scarica l\'installatore</a> e aprilo con doppio clic (se Windows avvisa: «Esegui comunque»). Scarica anche SumatraPDF, il programmino gratuito che stampa i PDF senza aprirli.<br><small class="ssfa-sotto">Oppure incolla questa riga in <em>Windows PowerShell</em>:</small><input type="text" readonly value="%s" onclick="this.select()" style="width:100%%;font-family:monospace;font-size:12px"><small class="ssfa-sotto">Per toglierlo: cancella <code>ssfa-stampa.vbs</code> da Esecuzione automatica (Win+R → <code>shell:startup</code>) e la cartella <code>%%LOCALAPPDATA%%\ssfa-stampa</code>, poi riavvia.</small></p></details>',
			$o['agenti'] ? '' : ' open',
			esc_attr( "curl -fsSL '" . $base . "' | bash" ),
			esc_url( $base . '&so=win&fmt=cmd' ),
			esc_attr( '$x=New-Object -Com MSXML2.XMLHTTP.6.0;$x.open(\'GET\',\'' . $base . '&so=win\',0);$x.send();iex $x.responseText' )
		);
		echo '</div>';
		self::js();
		?>
<script>
jQuery(function ($) {
	$('.ssfa-st-prova').on('click', function () {
		var $e = $('.ssfa-st-esito').text('Invio…');
		$.post(ajaxurl, { action: 'ssfa_stampa_prova', _ajax_nonce: ssfaDir.n, tipo: $(this).data('tipo') }, function (r) {
			if (r && r.success) { ssfaDir.segui(r.data); $e.text(''); } else { $e.text('❌ ' + (r && r.data ? r.data : 'errore')); }
		});
	});
});
</script>
		<?php
	}

	/**
	 * JS comune: window.ssfaStampa(url, tipo) prende il PDF e lo manda in coda.
	 * Restituisce una promessa: true se è andato in stampa diretta, false se si è aperto/proposto il PDF.
	 */
	public static function js() {
		static $fatto = false;
		if ( $fatto ) {
			return;
		}
		$fatto = true;
		$o     = self::opt();
		$pend  = array();
		foreach ( (array) get_option( self::JOB, array() ) as $id => $j ) {
			if ( (int) $j['u'] === get_current_user_id() && time() - $j['t'] < 90 ) {
				$pend[] = array( 'job' => $id, 'stampante' => self::nome( $j['q'] ) );
			}
		}
		$cfg = array(
			'on'   => 'diretto' === $o['modo'],
			'n'    => wp_create_nonce( 'ssfa_stampa' ),
			'pend' => $pend,
			'a4'   => self::amz_a4(),
		);
		?>
<style>#ssfa-st-toast{position:fixed;right:18px;bottom:18px;z-index:99999;background:#1d2327;color:#fff;padding:10px 14px;border-radius:8px;font-size:14px;max-width:420px;box-shadow:0 4px 14px rgba(0,0,0,.25)}#ssfa-st-toast a{color:#72aee6}</style>
<script>
(function ($) {
	var S = window.ssfaDir = <?php echo wp_json_encode( $cfg ); ?>;
	function toast(h, via) {
		var $t = $('#ssfa-st-toast');
		if (!$t.length) { $t = $('<div id="ssfa-st-toast"></div>').appendTo('body'); }
		$t.html(h + (S.extra || '')).show();
		clearTimeout(S.tt);
		if (via && !S.extra) { S.tt = setTimeout(function () { $t.fadeOut(); }, via); }
	}
	// Segue il lavoro in coda finché l'agente non dice com'è andata.
	S.segui = function (d) {
		var giri = 0;
		toast('🖨️ Inviato a <strong>' + d.stampante + '</strong>…');
		(function giro() {
			$.post(ajaxurl, { action: 'ssfa_stampa_stato', _ajax_nonce: S.n, jobs: d.job }, function (r) {
				var j = r && r.success && r.data[d.job];
				if (j && j.stato === 'ok') { toast('✅ Stampato su <strong>' + j.stampante + '</strong>', 6000); return; }
				if (j && j.stato !== 'coda') { toast('❌ Stampa non riuscita su ' + j.stampante + (j.msg ? ': ' + $('<i>').text(j.msg).html() : '') + '. Ristampa dal PDF.', 15000); return; }
				if (++giri < 40) { setTimeout(giro, 2000); } else { toast('⏳ Ancora in coda: il computer con le stampanti è acceso?', 15000); }
			});
		})();
	};
	window.ssfaStampa = function (url, tipo) {
		var d = $.Deferred();
		if (!S.on) { window.open(url, '_blank'); return d.resolve(false).promise(); }
		S.extra = '';
		// Conferme d'ordine: la scheda per la distinta Amazon si apre subito al clic (dopo, il browser la bloccherebbe)
		// e si chiude da sola se tra gli ordini scelti non ce ne sono di Amazon.
		var w = tipo === 'conf' && !S.a4 ? window.open('', '_blank') : null;
		if (w) { try { w.document.write('<p style="font:16px Arial,sans-serif;margin:24px">📦 Apro la distinta Amazon di Seller Central…</p>'); } catch (x) {} }
		var chiudi = function () { if (w) { try { w.close(); } catch (x) {} w = null; } };
		toast('🖨️ Preparo la stampa…');
		fetch(url + '&diretta=1', { credentials: 'same-origin' }).then(function (r) {
			// Distinte Amazon di Seller Central: non si possono stampare dal sito, si aprono nella scheda preparata al clic.
			var ap = (r.headers.get('X-Ssfa-Apri') || '').split(' ').filter(Boolean);
			// Si aprono da sole; resta il link solo per quelle che il browser non ha lasciato aprire.
			S.extra = $.map(ap, function (u, i) {
				if (i === 0 && w) { w.location.href = u; w = null; return ''; }
				if (i > 0 && window.open(u, '_blank')) { return ''; }
				return '<br>📦 <a href="' + $('<i>').text(u).html() + '" target="_blank">Ordini Amazon: apri la distinta di Seller Central' + (ap.length > 1 ? ' ' + (i + 1) : '') + '</a>';
			}).join('');
			chiudi();
			if (r.ok && ap.length && !/pdf/i.test(r.headers.get('Content-Type') || '')) { throw 'solo-amazon'; }
			if (!r.ok || !/pdf/i.test(r.headers.get('Content-Type') || '')) { throw ''; }
			return r.blob();
		}).then(function (b) {
			var f = new FormData();
			f.append('action', 'ssfa_stampa_coda'); f.append('_ajax_nonce', S.n); f.append('tipo', tipo); f.append('pdf', b, 'stampa.pdf');
			return fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: f }).then(function (r) { return r.json(); });
		}).then(function (r) {
			if (!r || !r.success) { throw (r && r.data) || 'errore'; }
			S.segui(r.data); d.resolve(true);
		}).catch(function (e) {
			chiudi();
			if (e === 'solo-amazon') { toast(S.extra ? 'Nessun ordine del sito da stampare.' : '📦 Distinta Amazon aperta in Seller Central.', 6000); d.resolve(false); return; }
			toast('⚠️ Stampa diretta non riuscita' + (e ? ': ' + $('<i>').text(String(e)).html() : '') + '. <a href="' + url + '" target="_blank">📄 Apri il PDF</a>');
			d.resolve(false);
		});
		return d.promise();
	};
	$(function () { $.each(S.pend, function (i, d) { S.segui(d); }); });
})(jQuery);
</script>
		<?php
	}
}
