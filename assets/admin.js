/* Aggiornamento elenco da Amazon: avvia il report e controlla ogni 15 secondi. */
jQuery(function ($) {
	var $btn = $('#ssfa-refresh'), $st = $('#ssfa-status'), tries = 0;

	function poll() {
		$.post(SSFA.ajax, { action: 'ssfa_poll', _ajax_nonce: SSFA.nonce }, function (r) {
			if (!r || !r.success) { $st.text('Errore: ' + (r && r.data ? r.data : 'risposta non valida')); $btn.prop('disabled', false); return; }
			$st.text(r.data.message);
			if (r.data.status === 'waiting' && ++tries < 80) { setTimeout(poll, 15000); return; }
			$btn.prop('disabled', false);
			if (r.data.status === 'done') { location.reload(); }
		}).fail(function () { setTimeout(poll, 30000); });
	}

	/* ---------- A+: confronto / verifica / invio, un prodotto alla volta ---------- */
	function aplus($tr, op) {
		if (op === 'confronta') {
			var $df = $tr.find('.ssfa-diff').text('Confronto in corso…');
			return $.post(SSFA.ajax, { action: 'ssfa_aplus', _ajax_nonce: SSFA.nonce, asin: $tr.data('asin'), op: op }).then(function (r) {
				if (!(r && r.success)) { $df.text('❌ ' + (r && r.data ? r.data : 'errore')); return; }
				$df.html(r.data.html);
				$tr.attr('data-diverso', r.data.uguale ? '0' : '1');
				$tr.find('[data-op="invia"]').prop('disabled', !!r.data.uguale);
			}, function () { $df.text('❌ errore di rete'); });
		}
		var $es = $tr.find('.ssfa-esito');
		$es.text(op === 'invia' ? 'Invio in corso…' : 'Verifica in corso…');
		return $.post(SSFA.ajax, { action: 'ssfa_aplus', _ajax_nonce: SSFA.nonce, asin: $tr.data('asin'), op: op }).then(function (r) {
			var d = r && r.data ? r.data : { ok: false, msg: 'risposta non valida' };
			$es.text(d.inviato ? '📤 Inviato ' + d.tempo : (d.ok ? '✅ Verifica ok' : '❌ ' + d.msg));
			$tr.attr('data-ok', d.ok && !d.inviato ? '1' : '0');
		}, function () { $es.text('❌ errore di rete'); });
	}
	var bottoniAplus = '#ssfa-aplus-confronta-tutti, #ssfa-aplus-verifica-tutti, #ssfa-aplus-invia-tutti';
	function inSequenza(righe, op) {
		var $st = $('#ssfa-aplus-stato'), i = 0, nomi = { confronta: 'Confronto ', verifica: 'Verifica ', invia: 'Invio ' };
		$(bottoniAplus).prop('disabled', true);
		(function prossimo() {
			if (i >= righe.length) {
				var diversi = $('tr[data-asin][data-diverso="1"]').length;
				$st.text('Fatto: ' + righe.length + ' prodotti.' + (op === 'confronta' ? ' Con differenze: ' + diversi + '.' : ''));
				$(bottoniAplus).prop('disabled', false); return;
			}
			$st.text(nomi[op] + (i + 1) + ' di ' + righe.length + '…');
			aplus($(righe[i++]), op).always(prossimo);
		})();
	}
	$(document).on('click', '.ssfa-aplus-op', function () {
		var op = $(this).data('op');
		if (op === 'invia' && !confirm('Inviare questo A+ in revisione ad Amazon?')) { return; }
		aplus($(this).closest('tr'), op);
	});
	$('#ssfa-aplus-confronta-tutti').on('click', function () { inSequenza($('tr[data-asin]').get(), 'confronta'); });
	$('#ssfa-aplus-verifica-tutti').on('click', function () {
		var righe = $('tr[data-asin][data-diverso="1"]').get();
		if (!righe.length) { alert('Nessun A+ con differenze: sono tutti uguali a quelli su Amazon.'); return; }
		inSequenza(righe, 'verifica');
	});
	$('#ssfa-aplus-invia-tutti').on('click', function () {
		var righe = $('tr[data-asin][data-ok="1"][data-diverso="1"]').get();
		if (!righe.length) { alert('Niente da inviare: servono A+ con differenze e già verificati.'); return; }
		if (confirm('Inviare ad Amazon ' + righe.length + ' A+ con differenze?')) { inSequenza(righe, 'invia'); }
	});

	/* ---------- Prodotti fuori produzione (EOL) ---------- */
	$(document).on('click', '.ssfa-eol', function () {
		var $b = $(this), si = $b.data('si') ? 1 : '';
		if (si && !confirm('Segnare ' + $b.data('sku') + ' come fuori produzione? Non comparirà più tra esauriti e scorte (lo puoi ripristinare).')) { return; }
		$b.prop('disabled', true);
		$.post(SSFA.ajax, { action: 'ssfa_eol', _ajax_nonce: SSFA.nonce, sku: $b.data('sku'), si: si }, function (r) {
			if (r && r.success) { $b.closest('tr').fadeOut(300); } else { $b.prop('disabled', false); alert(r && r.data ? r.data : 'errore'); }
		}).fail(function () { $b.prop('disabled', false); alert('errore di rete'); });
	});

	/* ---------- Spedizioni: aggiorna ora, un lotto di pacchi alla volta ---------- */
	$('#ssfa-sped-aggiorna').on('click', function () {
		var $b = $(this).prop('disabled', true), $st = $('#ssfa-sped-stato').text('Leggo gli ordini…');
		(function giro(op) {
			$.post(SSFA.ajax, { action: 'ssfa_spedizioni', _ajax_nonce: SSFA.nonce, op: op }, function (r) {
				if (!(r && r.success)) { $st.text('❌ ' + (r && r.data ? r.data : 'errore')); $b.prop('disabled', false); return; }
				$st.text(r.data.msg);
				if (r.data.resta > 0) { giro('passo'); } else { location.reload(); }
			}).fail(function () { $st.text('❌ errore di rete'); $b.prop('disabled', false); });
		})('avvia');
	});

	/* ---------- Vendite Amazon: importa ora, un passo alla volta ---------- */
	$(document).on('click', '#ssfa-vendite-ora', function () {
		var $b = $(this).prop('disabled', true), $st = $('#ssfa-vendite-stato').text('Importo…');
		(function giro() {
			$.post(SSFA.ajax, { action: 'ssfa_vendite', _ajax_nonce: SSFA.nonce }, function (r) {
				if (!(r && r.success)) { $st.text('❌ errore'); $b.prop('disabled', false); return; }
				$st.text(r.data.msg);
				if (r.data.finito) { $st.text(r.data.msg + ' Fatto.'); $b.prop('disabled', false); } else { giro(); }
			}).fail(function () { $st.text('❌ errore di rete'); $b.prop('disabled', false); });
		})();
	});

	/* ---------- Sell&Send: salva email/password scritte e prova l'accesso ---------- */
	$(document).on('click', '#ssfa-ss-prova', function () {
		var $b = $(this).prop('disabled', true), $es = $('#ssfa-ss-esito').text('Provo…');
		$.post(SSFA.ajax, { action: 'ssfa_ss_prova', _ajax_nonce: SSFA.nonce, email: $('input[name="ss_email"]').val(), password: $('input[name="ss_password"]').val() }, function (r) {
			if (r && r.success) { $('input[name="ss_password"]').val('').attr('placeholder', '•••••••• (salvata)'); }
			$b.prop('disabled', false); $es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});

	/* ---------- spedireonline: salva email/password scritte e prova l'accesso ---------- */
	$(document).on('click', '#ssfa-so-prova', function () {
		var $b = $(this).prop('disabled', true), $es = $('#ssfa-so-esito').text('Provo…');
		$.post(SSFA.ajax, { action: 'ssfa_so_prova', _ajax_nonce: SSFA.nonce, email: $('input[name="so_email"]').val(), password: $('input[name="so_password"]').val(), token: $('input[name="so_token"]').val() }, function (r) {
			if ($('input[name="so_token"]').val()) { $('input[name="so_token"]').val('').attr('placeholder', '•••••••• (salvato)'); }
			if (r && r.success && $('input[name="so_password"]').val()) { $('input[name="so_password"]').val('').attr('placeholder', '•••••••• (salvata)'); }
			$b.prop('disabled', false); $es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});

	/* ---------- GLS web service etichette: salva e prova (legge solo l'elenco) ---------- */
	$(document).on('click', '#ssfa-gls-prova', function () {
		var $b = $(this).prop('disabled', true), $es = $('#ssfa-gls-esito').text('Provo…'), $p = $('input[name="gls_ws_pass"]');
		$.post(SSFA.ajax, { action: 'ssfa_gls_prova', _ajax_nonce: SSFA.nonce, sede: $('input[name="gls_sede"]').val(), cliente: $('input[name="gls_ws_cliente"]').val(), contratto: $('input[name="gls_ws_contratto"]').val(), password: $p.val() }, function (r) {
			if (r && r.success && $p.val()) { $p.val('').attr('placeholder', '•••••••• (salvata)'); }
			$b.prop('disabled', false); $es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});

	/* ---------- spedireonline: utente e password API (resi e ritiri), prova senza creare nulla ---------- */
	$(document).on('click', '#ssfa-so-api-prova', function () {
		var $b = $(this).prop('disabled', true), $es = $('#ssfa-so-api-esito').text('Provo…'), $p = $('input[name="so_api_pass"]');
		$.post(SSFA.ajax, { action: 'ssfa_so_api_prova', _ajax_nonce: SSFA.nonce, utente: $('input[name="so_api_user"]').val(), password: $p.val() }, function (r) {
			if (r && r.success && $p.val()) { $p.val('').attr('placeholder', '•••••••• (salvata)'); }
			$b.prop('disabled', false); $es.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
		}).fail(function () { $b.prop('disabled', false); $es.text('❌ errore di rete'); });
	});

	/* ---------- Messaggio Amazon: copia il testo pronto prima di aprire la chat ---------- */
	$(document).on('click', '.ssfa-copia', function () {
		var t = $(this).data('testo'), $b = $(this);
		if (navigator.clipboard) { navigator.clipboard.writeText(t).then(function () { $b.text('✅ Copiato: incolla nella chat'); }); }
	});

	/* ---------- Vendite: storico di un anno passato ---------- */
	$(document).on('click', '#ssfa-storico-avvia', function () {
		var anno = $('#ssfa-storico-anno').val();
		if (!confirm('Importare le vendite Amazon del ' + anno + '? Prosegue in background.')) { return; }
		var $b = $(this).prop('disabled', true), $st = $('#ssfa-storico-stato').text('Avvio…');
		$.post(SSFA.ajax, { action: 'ssfa_storico', _ajax_nonce: SSFA.nonce, anno: anno }, function (r) {
			$b.prop('disabled', false); $st.text((r && r.success ? '✅ ' : '❌ ') + (r && r.data ? r.data : 'errore'));
		});
	});

	/* ---------- Controlli: un passo alla volta finché non hanno finito ---------- */
	var $ctl = $('#ssfa-controlli'), $cst = $('#ssfa-controlli-stato');
	function controlli(op) {
		$.post(SSFA.ajax, { action: 'ssfa_controlli', _ajax_nonce: SSFA.nonce, op: op }, function (r) {
			if (!r || !r.success) { $cst.text('Errore: ' + (r && r.data ? r.data : 'risposta non valida')); $ctl.prop('disabled', false); return; }
			$cst.text(r.data.message);
			if (r.data.status === 'waiting') { setTimeout(function () { controlli('passo'); }, r.data.attesa ? 15000 : 500); return; }
			$ctl.prop('disabled', false);
			if (r.data.status === 'done') { location.reload(); }
		}).fail(function () { setTimeout(function () { controlli('passo'); }, 20000); });
	}
	$ctl.on('click', function () { $ctl.prop('disabled', true); $cst.text('Avvio…'); controlli('avvia'); });

	/* ---------- Controlli: costo, titoli, errori ignorati ---------- */
	$(document).on('change', '.ssfa-costo', function () {
		var $i = $(this);
		$i.css('background', '#fff8e5');
		$.post(SSFA.ajax, { action: 'ssfa_costo', _ajax_nonce: SSFA.nonce, sku: $i.closest('tr').data('sku'), costo: $i.val() }, function (r) {
			$i.css('background', r && r.success ? '#e7f7ed' : '#fde8e8');
			$i.siblings('small').text(r && r.success ? r.data : 'errore');
		});
	});
	$(document).on('click', '.ssfa-titolo button', function () {
		var $b = $(this), $box = $b.closest('.ssfa-titolo'), op = $b.data('op'), $es = $box.find('.ssfa-esito');
		if (op === 'applica' && !confirm('Inviare il nuovo titolo ad Amazon?')) { return; }
		$box.find('button').prop('disabled', true); $es.text(op === 'applica' ? 'Invio…' : 'Verifica…');
		$.post(SSFA.ajax, { action: 'ssfa_titolo', _ajax_nonce: SSFA.nonce, sku: $box.data('sku'), titolo: $box.find('textarea').val(), op: op }, function (r) {
			$es.text(r && r.success ? r.data : '❌ ' + (r && r.data ? r.data : 'errore'));
			$box.find('button').prop('disabled', false);
		}).fail(function () { $es.text('❌ errore di rete'); $box.find('button').prop('disabled', false); });
	});
	/* Quantità scritta a mano → Amazon. */
	function salvaQta($i) {
		var $b = $i.siblings('.ssfa-qta-ok');
		$b.prop('disabled', true).text('…');
		$.post(SSFA.ajax, { action: 'ssfa_qta', _ajax_nonce: SSFA.nonce, sku: $i.data('sku'), qta: $i.val() }, function (r) {
			$b.prop('disabled', false).text(r && r.success ? '✅' : 'Aggiorna');
			$i.css('background', r && r.success ? '#e7f7ed' : '#fde8e8');
			if (!(r && r.success)) { alert('Quantità non aggiornata: ' + (r && r.data ? r.data : 'errore')); }
		}).fail(function () { $b.prop('disabled', false).text('Aggiorna'); alert('Errore di rete'); });
	}
	$(document).on('click', '.ssfa-qta-ok', function () { salvaQta($(this).siblings('.ssfa-qta')); });
	$(document).on('keydown', '.ssfa-qta', function (e) { if (e.key === 'Enter') { e.preventDefault(); salvaQta($(this)); } });
	$(document).on('input', '.ssfa-qta', function () { $(this).css('background', '#fff8e5').siblings('.ssfa-qta-ok').text('Aggiorna'); });


	/* Nuovo prezzo Amazon: calcola (da prezzo o margine %), poi applica. */
	$(document).on('click', '.ssfa-prezzo button', function () {
		var $b = $(this), $td = $b.closest('td'), $es = $td.find('.ssfa-esito'), sku = $b.closest('tr').data('sku'), op = $b.data('op');
		var sito = $td.data('canale') === 'sito', dove = sito ? 'sul sito' : 'su Amazon';
		if (op === 'applica' && !confirm('Mettere ' + dove + ' il prezzo ' + String($b.data('prezzo')).replace('.', ',') + ' € per ' + sku + '?')) { return; }
		var dati = { action: 'ssfa_prezzo', _ajax_nonce: SSFA.nonce, sku: sku, op: op, canale: sito ? 'sito' : 'amazon' };
		if (op === 'applica') { dati.prezzo = $b.data('prezzo'); } else { dati.richiesta = $td.find('input').val(); }
		$td.find('button').prop('disabled', true); $es.text(op === 'applica' ? (sito ? 'Salvo…' : 'Invio ad Amazon…') : (sito ? 'Calcolo…' : 'Calcolo con le commissioni di Amazon…'));
		$.post(SSFA.ajax, dati, function (r) {
			$td.find('button').prop('disabled', false);
			if (!(r && r.success)) { $es.html('').text('❌ ' + (r && r.data ? r.data : 'errore')); return; }
			$es.text((op === 'applica' ? '✅ ' : '') + r.data.msg);
			if (op === 'calcola') {
				$('<button type="button" class="button button-small button-primary" data-op="applica" style="margin-top:4px"></button>').text('Applica ' + dove).attr('data-prezzo', r.data.prezzo).appendTo($es.append('<br>'));
			}
		}).fail(function () { $td.find('button').prop('disabled', false); $es.text('❌ errore di rete'); });
	});
	$(document).on('keydown', '.ssfa-prezzo input', function (e) { if (e.key === 'Enter') { e.preventDefault(); $(this).siblings('button[data-op="calcola"]').click(); } });

	/* Spedizione e imballaggio dalla scheda Controlli. */
	$('#ssfa-logistica button').on('click', function () {
		var $box = $('#ssfa-logistica'), dati = { action: 'ssfa_logistica', _ajax_nonce: SSFA.nonce };
		$box.find('input').each(function () { dati[this.name] = this.value; });
		$box.find('.ssfa-esito').text('Salvataggio…');
		$.post(SSFA.ajax, dati, function (r) {
			$box.find('.ssfa-esito').text(r && r.success ? 'Salvato, ricarico…' : 'Errore');
			if (r && r.success) { location.reload(); }
		});
	});

	/* Ordinamento: clic sull'intestazione di una colonna (di nuovo = ordine inverso). */
	function valoreCella(td) {
		var $i = $(td).find('input');
		var t = $.trim($i.length ? $i.val() : $(td).text());
		var n = t.replace(/[€%\s]/g, '').replace(/\(.*\)/, '').replace(/\./g, '').replace(',', '.');
		if (/^[+-]?\d+(\.\d+)?/.test(n)) { return parseFloat(n); }
		if (t === '—' || t === '' || /nessuna vendita/.test(t)) { return null; }
		return t.toLowerCase();
	}
	$(document).on('click', 'table.ssfa-ord thead th', function () {
		var $th = $(this), idx = $th.index(), $tb = $th.closest('table').children('tbody');
		var su = !$th.data('su');
		$th.closest('tr').children('th').data('su', null).find('.ssfa-freccia').remove();
		$th.data('su', su).append('<span class="ssfa-freccia"> ' + (su ? '▲' : '▼') + '</span>');
		var righe = $tb.children('tr').get();
		righe.sort(function (a, b) {
			var x = valoreCella(a.children[idx]), y = valoreCella(b.children[idx]);
			if (x === null && y === null) { return 0; }
			if (x === null) { return 1; }
			if (y === null) { return -1; }
			var r = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).localeCompare(String(y), 'it', { numeric: true });
			return su ? r : -r;
		});
		$tb.append(righe);
	});

	$(document).on('click', '.ssfa-ignora', function (e) {
		e.preventDefault();
		var si = String($(this).data('si')) !== '0';
		if (si && !confirm('Non mostrare più questo tipo di errore (né nelle email)?')) { return; }
		$.post(SSFA.ajax, { action: 'ssfa_ignora', _ajax_nonce: SSFA.nonce, codice: $(this).data('codice'), si: si ? 1 : 0 }, function () { location.reload(); });
	});

	$btn.on('click', function () {
		$btn.prop('disabled', true);
		$st.text('Richiesta inviata ad Amazon…');
		$.post(SSFA.ajax, { action: 'ssfa_start', _ajax_nonce: SSFA.nonce }, function (r) {
			if (!r || !r.success) { $st.text('Errore: ' + (r && r.data ? r.data : 'risposta non valida')); $btn.prop('disabled', false); return; }
			$st.text(r.data.message + ' (di solito 1–15 minuti, puoi anche chiudere la pagina)');
			tries = 0; setTimeout(poll, 15000);
		});
	});
});
