(function () {
	var cfg = window.wooAtomtiInfinitepayAdmin || {};
	var body = document.body;
	var lastFocus = null;

	function $(sel, root) {
		return (root || document).querySelector(sel);
	}

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text != null) {
			node.textContent = String(text);
		}
		return node;
	}

	function openModal(id) {
		var modal = document.getElementById(id);
		if (!modal) {
			return;
		}
		lastFocus = document.activeElement;
		closeAll();
		modal.classList.add('is-open');
		modal.setAttribute('aria-hidden', 'false');
		body.classList.add('wcip-modal-open');
		var closeBtn = $('.wcip-modal__close', modal);
		if (closeBtn) {
			closeBtn.focus();
		}
		if (id === 'wcip-modal-diag') {
			runDiag(true);
		}
	}

	function closeModal(modal) {
		if (!modal) {
			return;
		}
		modal.classList.remove('is-open');
		modal.setAttribute('aria-hidden', 'true');
		if (!$('.wcip-modal.is-open')) {
			body.classList.remove('wcip-modal-open');
		}
		if (lastFocus && typeof lastFocus.focus === 'function') {
			lastFocus.focus();
		}
	}

	function closeAll() {
		document.querySelectorAll('.wcip-modal.is-open').forEach(function (m) {
			m.classList.remove('is-open');
			m.setAttribute('aria-hidden', 'true');
		});
		body.classList.remove('wcip-modal-open');
	}

	document.addEventListener('click', function (e) {
		var openBtn = e.target.closest('[data-wcip-open], .wcip-handle-help');
		if (openBtn) {
			e.preventDefault();
			openModal(openBtn.getAttribute('data-wcip-open') || 'wcip-modal-help');
			return;
		}
		if (e.target.closest('[data-wcip-close]')) {
			e.preventDefault();
			closeModal(e.target.closest('.wcip-modal'));
		}
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			closeAll();
		}
	});

	var btn = document.getElementById('wcip-diag-run');
	var out = document.getElementById('wcip-diag-results');
	var running = false;
	var i18n = cfg.i18n || {};

	function iconOf(status) {
		return status === 'ok' ? '✓' : status === 'warn' ? '!' : status === 'fail' ? '×' : 'i';
	}

	function render(tests) {
		if (!out) {
			return;
		}
		out.textContent = '';
		if (!Array.isArray(tests) || !tests.length) {
			out.appendChild(el('p', 'wcip-diag-empty', i18n.err || ''));
			return;
		}
		var counts = { ok: 0, warn: 0, fail: 0, info: 0 };
		var ul = document.createElement('ul');
		tests.forEach(function (t) {
			var s = t.status || 'info';
			counts[s] = (counts[s] || 0) + 1;
			var li = el('li', s);
			var bodyEl = el('span');
			bodyEl.appendChild(el('span', 'name', (t.name || '') + ':'));
			bodyEl.appendChild(document.createTextNode(' '));
			bodyEl.appendChild(el('span', 'msg', t.message || ''));
			li.appendChild(el('span', 'badge', iconOf(s)));
			li.appendChild(bodyEl);
			ul.appendChild(li);
		});
		out.appendChild(ul);
		var sumCls = counts.fail > 0 ? 'fail' : counts.warn > 0 ? 'warn' : 'ok';
		var sumTxt = counts.fail > 0 ? i18n.fail : counts.warn > 0 ? i18n.warn : i18n.ok;
		out.appendChild(el('p', 'wcip-diag-summary ' + sumCls, sumTxt));
	}

	function runDiag(fromOpen) {
		if (!btn || !out || running) {
			return;
		}
		running = true;
		btn.disabled = true;
		out.textContent = '';
		var p = el('p', 'wcip-diag-empty', i18n.running || '');
		p.appendChild(el('span', 'wcip-diag-spinner'));
		out.appendChild(p);

		var fd = new FormData();
		fd.append('action', cfg.action || '');
		fd.append('nonce', cfg.nonce || '');

		fetch(cfg.ajaxUrl || '', { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) {
				return r.json();
			})
			.then(function (res) {
				running = false;
				btn.disabled = false;
				if (res && res.success && res.data && res.data.tests) {
					render(res.data.tests);
				} else {
					var msg = res && res.data && res.data.message ? res.data.message : i18n.err;
					out.textContent = '';
					var pErr = el('p', 'wcip-diag-empty', msg);
					pErr.style.color = '#a30000';
					out.appendChild(pErr);
				}
			})
			.catch(function () {
				running = false;
				btn.disabled = false;
				out.textContent = '';
				var pErr = el('p', 'wcip-diag-empty', i18n.err || '');
				pErr.style.color = '#a30000';
				out.appendChild(pErr);
			});
		if (fromOpen) {
			btn.textContent = i18n.rerun || btn.textContent;
		}
	}

	if (btn) {
		btn.addEventListener('click', function () {
			runDiag(false);
		});
	}
})();
