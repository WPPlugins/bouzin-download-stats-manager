(function () {
	'use strict';

	var requestTimeout = 3000;

	function navigate(link, url, popup) {
		var target = String(link.getAttribute('target') || '').toLowerCase();

		if (popup && !popup.closed) {
			popup.location.replace(url);
			return;
		}

		if (target && target !== '_self') {
			window.open(url, target, 'noopener');
			return;
		}

		window.location.assign(url);
	}

	document.addEventListener('click', function (event) {
		var target;
		var link;
		var url;
		var file;
		var endpoint;
		var body;
		var popup = null;
		var finished = false;
		var timer;

		if (!event.isTrusted || (typeof event.button === 'number' && event.button !== 0)) {
			return;
		}

		target = event.target;
		if (!target || target.nodeType !== 1 || typeof target.closest !== 'function') {
			return;
		}

		link = target.closest('a[data-fdsb-strict], a[data-fdsb-human-token]');
		if (!link || typeof window.URL !== 'function' || typeof window.URLSearchParams !== 'function' || typeof window.fetch !== 'function') {
			return;
		}

		url = new window.URL(link.href, document.baseURI);
		file = url.searchParams.get('fdsb_dl') || url.searchParams.get('stdb_dl') || '';
		endpoint = window.fdsbPublic && String(window.fdsbPublic.tokenUrl || '');
		if (!file || !endpoint) {
			return;
		}

		event.preventDefault();
		if (
			event.ctrlKey || event.metaKey || event.shiftKey ||
			(String(link.getAttribute('target') || '').toLowerCase() && String(link.getAttribute('target') || '').toLowerCase() !== '_self')
		) {
			popup = window.open('', link.getAttribute('target') || '_blank');
			if (popup) {
				popup.opener = null;
			}
		}

		url.searchParams.delete('fdsb_human');
		body = new window.URLSearchParams();
		body.set('file', file);

		function finish(token) {
			if (finished) {
				return;
			}

			finished = true;
			window.clearTimeout(timer);
			if (token) {
				url.searchParams.set('fdsb_human', token);
			}
			navigate(link, url.toString(), popup);
		}

		timer = window.setTimeout(function () {
			finish('');
		}, requestTimeout);

		window.fetch(endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString()
		}).then(function (response) {
			if (!response.ok) {
				throw new Error('Token request failed');
			}
			return response.json();
		}).then(function (data) {
			var token = data && typeof data.token === 'string' ? data.token : '';
			finish(token);
		}).catch(function () {
			finish('');
		});
	}, true);
}());
