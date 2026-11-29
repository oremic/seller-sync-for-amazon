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

	/* ---------- A+: verifica / invio, un prodotto alla volta ---------- */
	function aplus($tr, op) {
		var $es = $tr.find('.ssfa-esito');
		$es.text(op === 'invia' ? 'Invio in corso…' : 'Verifica in corso…');
		return $.post(SSFA.ajax, { action: 'ssfa_aplus', _ajax_nonce: SSFA.nonce, asin: $tr.data('asin'), op: op }).then(function (r) {
			var d = r && r.data ? r.data : { ok: false, msg: 'risposta non valida' };
			$es.text(d.inviato ? '📤 Inviato ' + d.tempo : (d.ok ? '✅ Valido' : '❌ ' + d.msg));
			$tr.attr('data-ok', d.ok && !d.inviato ? '1' : '0');
		}, function () { $es.text('❌ errore di rete'); });
	}
	function inSequenza(righe, op) {
		var $st = $('#ssfa-aplus-stato'), i = 0;
		$('#ssfa-aplus-verifica-tutti, #ssfa-aplus-invia-tutti').prop('disabled', true);
		(function prossimo() {
			if (i >= righe.length) { $st.text('Fatto: ' + righe.length + ' prodotti.'); $('#ssfa-aplus-verifica-tutti, #ssfa-aplus-invia-tutti').prop('disabled', false); return; }
			$st.text((op === 'invia' ? 'Invio ' : 'Verifica ') + (i + 1) + ' di ' + righe.length + '…');
			aplus($(righe[i++]), op).always(prossimo);
		})();
	}
	$(document).on('click', '.ssfa-aplus-op', function () {
		var op = $(this).data('op');
		if (op === 'invia' && !confirm('Inviare questo A+ in revisione ad Amazon?')) { return; }
		aplus($(this).closest('tr'), op);
	});
	$('#ssfa-aplus-verifica-tutti').on('click', function () { inSequenza($('tr[data-asin]').get(), 'verifica'); });
	$('#ssfa-aplus-invia-tutti').on('click', function () {
		var righe = $('tr[data-asin][data-ok="1"]').get();
		if (!righe.length) { alert('Nessun prodotto verificato da inviare: premi prima «Verifica tutti».'); return; }
		if (confirm('Inviare ad Amazon ' + righe.length + ' A+ verificati?')) { inSequenza(righe, 'invia'); }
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
