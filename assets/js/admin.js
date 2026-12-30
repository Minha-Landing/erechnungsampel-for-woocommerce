(function () {
	'use strict';

	if (typeof window.erechnungsampelWcAdmin === 'undefined') {
		return;
	}

	var cfg = window.erechnungsampelWcAdmin;

	// No celular, mantenha a chave e o teste de conexão na primeira tela.
	var stepsToggle = document.querySelector('.era-steps-toggle');
	if (stepsToggle) {
		stepsToggle.hidden = false;
		stepsToggle.addEventListener('click', function () {
			var expanded = stepsToggle.getAttribute('aria-expanded') === 'true';
			stepsToggle.setAttribute('aria-expanded', String(!expanded));
		});
	}

	function formatTemplate(template, args) {
		return template
			.replace('%1$s', args[0])
			.replace('%2$s', args[1])
			.replace('%3$s', args[2])
			.replace('%4$s', args[3]);
	}

	function capitalizePlan(plan) {
		var s = String(plan || 'free').trim();
		return s ? s.charAt(0).toUpperCase() + s.slice(1) : 'Free';
	}

	// 0. Validate & PDF tab: Drag & drop + selected file feedback.
	var dropzone = document.getElementById('era-dropzone');
	var fileInput = document.getElementById('era-invoice-file');
	var fileSelected = document.getElementById('era-file-selected');
	function showSelectedFile(file) {
		if (!fileSelected) {
			return;
		}
		if (!file) {
			fileSelected.textContent = '';
			return;
		}
		var kb = Math.max(1, Math.round(file.size / 1024));
		fileSelected.textContent = cfg.i18n.selectedFile
			? cfg.i18n.selectedFile.replace('%1$s', file.name).replace('%2$s', String(kb))
			: file.name;
	}
	if (fileInput) {
		fileInput.addEventListener('change', function () {
			showSelectedFile(fileInput.files && fileInput.files[0] ? fileInput.files[0] : null);
		});
	}
	if (dropzone && fileInput && !fileInput.disabled) {
		['dragenter', 'dragover'].forEach(function (evName) {
			dropzone.addEventListener(evName, function (ev) {
				ev.preventDefault();
				dropzone.classList.add('is-dragover');
			});
		});
		['dragleave', 'drop'].forEach(function (evName) {
			dropzone.addEventListener(evName, function (ev) {
				ev.preventDefault();
				dropzone.classList.remove('is-dragover');
			});
		});
		dropzone.addEventListener('drop', function (ev) {
			if (ev.dataTransfer && ev.dataTransfer.files && ev.dataTransfer.files.length > 0) {
				try {
					fileInput.files = ev.dataTransfer.files;
					showSelectedFile(ev.dataTransfer.files[0]);
				} catch (e) {
					// Fallback: user can still use the native file input.
				}
			}
		});
	}

	// 1. Settings screen: Connection Test button.
	var testBtn = document.getElementById('era-test-connection');
	var testOut = document.getElementById('era-test-result');
	if (testBtn && testOut) {
		var keyInput = document.getElementById('era-api-key');
		var clearKey = document.querySelector('.era-settings-form [name="clear_api_key"]');
		var originalPill = document.getElementById('era-header-pill');
		var activeTest;

		function resetConnectionTest() {
			if (activeTest) {
				activeTest.abort();
				activeTest = null;
			}
			var currentPill = document.getElementById('era-header-pill');
			if (originalPill && currentPill && currentPill !== originalPill) {
				currentPill.replaceWith(originalPill);
			}
			testBtn.disabled = Boolean(clearKey && clearKey.checked);
			testOut.className = 'era-test-result';
			testOut.textContent = '';
		}

		// O resultado só vale para a chave usada no teste.
		if (keyInput) {
			keyInput.addEventListener('input', resetConnectionTest);
		}
		if (clearKey) {
			clearKey.addEventListener('change', resetConnectionTest);
		}

		testBtn.addEventListener('click', function () {
			resetConnectionTest();
			var request = new AbortController();
			activeTest = request;
			testBtn.disabled = true;
			testOut.textContent = cfg.i18n.testing;

			var body = new URLSearchParams();
			body.append('action', 'erechnungsampel_wc_test_connection');
			body.append('nonce', cfg.nonce);

			if (keyInput && keyInput.value.trim() !== '') {
				body.append('api_key', keyInput.value.trim());
			}

			fetch(cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				redirect: 'error',
				signal: request.signal,
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString(),
			})
				.then(function (resp) {
					return resp.json();
				})
				.then(function (json) {
					if (activeTest !== request) {
						return;
					}
					if (json && json.success && json.data) {
						var planLabel = capitalizePlan(json.data.plan);
						testOut.className = 'era-test-result is-ok';
						testOut.textContent = formatTemplate(cfg.i18n.creditsTemplate, [
							planLabel,
							String(json.data.credits),
							String(json.data.tariffs ? json.data.tariffs.validate : 1),
							String(json.data.tariffs ? json.data.tariffs.visualize : 1),
						]);
						if (originalPill && cfg.i18n.pillTemplate) {
							var pill = document.createElement('span');
							pill.id = originalPill.id;
							pill.className = 'era-hero-pill era-hero-pill-connected';
							var dot = document.createElement('span');
							dot.className = 'era-dot';
							dot.setAttribute('aria-hidden', 'true');
							pill.appendChild(dot);
							pill.appendChild(
								document.createTextNode(
									' ' +
										cfg.i18n.pillTemplate
											.replace('%1$s', planLabel)
											.replace('%2$s', String(json.data.credits))
								)
							);
							originalPill.replaceWith(pill);
						}
					} else {
						testOut.className = 'era-test-result is-error';
						testOut.textContent =
							json && json.data && json.data.message
								? String(json.data.message)
								: cfg.i18n.networkError;
					}
				})
				.catch(function () {
					if (activeTest !== request) {
						return;
					}
					testOut.className = 'era-test-result is-error';
					testOut.textContent = cfg.i18n.networkError;
				})
				.finally(function () {
					if (activeTest === request) {
						activeTest = null;
						testBtn.disabled = false;
					}
				});
		});
	}

	// 2. WooCommerce Order Meta Box: Generate XRechnung & Validate with KoSIT.
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('.era-generate-order-btn');
		if (!btn) {
			return;
		}
		var box = btn.closest('.era-order-box');
		if (!box) {
			return;
		}

		var orderId = btn.getAttribute('data-order-id');
		var feedback = box.querySelector('.era-order-feedback');
		var refInput = box.querySelector('#era-buyer-reference');
		var vatInput = box.querySelector('#era-buyer-vat-id');

		btn.disabled = true;
		if (feedback) {
			feedback.className = 'era-order-feedback';
			feedback.textContent = cfg.i18n.generating;
		}

		var body = new URLSearchParams();
		body.append('action', 'erechnungsampel_wc_generate_order');
		body.append('nonce', cfg.nonce);
		body.append('order_id', String(orderId || '0'));
		if (refInput) {
			body.append('buyer_reference', refInput.value.trim());
		}
		if (vatInput) {
			body.append('buyer_vat_id', vatInput.value.trim());
		}

		fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			redirect: 'error',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		})
			.then(function (resp) {
				return resp.json();
			})
			.then(function (json) {
				if (json && json.success && json.data) {
					var light = String(json.data.traffic_light || 'red');
					if (feedback) {
						feedback.className =
							light === 'red'
								? 'era-order-feedback is-error'
								: 'era-order-feedback is-ok';
						feedback.textContent =
							light === 'green'
								? cfg.i18n.greenLabel
								: light === 'yellow'
									? cfg.i18n.yellowLabel
									: cfg.i18n.redLabel;
					}
					// Reload order screen cleanly so server-rendered meta box, order notes & nonce links refresh.
					window.setTimeout(function () {
						window.location.reload();
					}, 650);
				} else {
					if (feedback) {
						feedback.className = 'era-order-feedback is-error';
						feedback.textContent =
							json && json.data && json.data.message
								? String(json.data.message)
								: cfg.i18n.networkError;
					}
					btn.disabled = false;
				}
			})
			.catch(function () {
				if (feedback) {
					feedback.className = 'era-order-feedback is-error';
					feedback.textContent = cfg.i18n.networkError;
				}
				btn.disabled = false;
			});
	});
})();
