(function () {
	var cfg = window.wooAtomtiInfinitepayThankyou;
	if (!cfg || !cfg.url) {
		return;
	}
	var tries = 0;
	var max = parseInt(cfg.max, 10) || 40;
	var interval = parseInt(cfg.interval, 10) || 3000;

	function check() {
		tries += 1;
		if (tries > max) {
			return;
		}
		fetch(cfg.url, { credentials: 'same-origin', cache: 'no-store' })
			.then(function (res) {
				return res.json();
			})
			.then(function (data) {
				if (data && data.paid) {
					window.location.reload();
					return;
				}
				window.setTimeout(check, interval);
			})
			.catch(function () {
				window.setTimeout(check, interval);
			});
	}

	window.setTimeout(check, interval);
})();
