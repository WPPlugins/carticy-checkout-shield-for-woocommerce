/**
 * Carticy Checkout Shield - Client-side protection script.
 *
 * Carries the proof token this site issued into checkout requests the server
 * cannot render a field into: anything submitted to the Store API checkout
 * route, which needs the token as a request header. That is the Block
 * Checkout, and also express payment buttons on the cart page and gateways
 * that pay an order from the order-pay page through the Store API, each of
 * which sends its request its own way.
 *
 * The token is minted and signed on the server. This script never creates one:
 * a value invented by the page proves nothing to the server that verifies it,
 * and the classic checkout form carries the proof server-rendered, so nothing
 * here is load-bearing for a classic shopper whose JavaScript fails.
 *
 * @package Carticy\CheckoutShield
 */
(function() {
	'use strict';

	// Get configuration from inline script.
	var config = window.carticyCheckoutShieldConfig || {
		cookieName: 'ccs_proof',
		fieldName: 'ccs_proof',
		headerName: 'X-CCS-Proof'
	};

	/**
	 * The Store API checkout route, with or without a version segment, and
	 * with or without an order id (paying an existing order). Matches the
	 * routes the server-side interceptor checks.
	 */
	var CHECKOUT_ROUTE = /\/wc\/store(\/v\d+)?\/checkout(\/|$)/;

	/**
	 * Read the proof token this site issued for the current visitor.
	 *
	 * The server plants the token and hands it over in the localized config;
	 * the cookie is only a fallback for a cached document whose inline config
	 * went stale. The token is no longer generated here, because a value this
	 * page invents proves nothing to the server that has to verify it.
	 *
	 * @return {string} The token, or an empty string.
	 */
	function getToken() {
		if (config.token) {
			return config.token;
		}

		var prefix = config.cookieName + '=';
		var cookies = document.cookie ? document.cookie.split(';') : [];
		for (var i = 0; i < cookies.length; i++) {
			var cookie = cookies[i].trim();
			if (cookie.indexOf(prefix) === 0) {
				return decodeURIComponent(cookie.slice(prefix.length));
			}
		}

		return '';
	}

	/**
	 * Whether a request URL is this store's own Store API checkout route.
	 *
	 * Same origin only, so the token is never sent to another site. Reads the
	 * route from the path on pretty permalinks and from rest_route on plain
	 * ones. Anything that cannot be parsed is left alone.
	 *
	 * @param {*} url Request URL, absolute or relative.
	 * @return {boolean}
	 */
	function isCheckoutRequest(url) {
		try {
			var parsed = new window.URL(String(url), window.location.href);
			if (parsed.origin !== window.location.origin) {
				return false;
			}
			var route = parsed.searchParams.get('rest_route') || parsed.pathname;
			return CHECKOUT_ROUTE.test(route);
		} catch (e) {
			return false;
		}
	}

	/**
	 * Put the token in the classic checkout form.
	 *
	 * A fallback, not the main path: the server renders this field itself on
	 * two standard hooks, and this only matters on a theme that renders
	 * neither. Classic selectors only. The Block Checkout is deliberately not
	 * covered, because it never submits its form -- React intercepts the
	 * submit and posts JSON to the Store API, so a hidden input inside it is
	 * never transmitted and the header below is the only thing carrying proof
	 * on that surface.
	 *
	 * @param {string} token The token value.
	 */
	function injectHiddenField(token) {
		var selectors = [
			'form.checkout',
			'form.woocommerce-checkout',
			'form#checkout'
		];

		selectors.forEach(function(selector) {
			var forms = document.querySelectorAll(selector);
			forms.forEach(function(form) {
				// Check if field already exists.
				if (form.querySelector('input[name="' + config.fieldName + '"]')) {
					return;
				}

				var field = document.createElement('input');
				field.type = 'hidden';
				field.name = config.fieldName;
				field.value = token;
				form.appendChild(field);
			});
		});
	}

	/**
	 * Send the token as a request header on Store API calls made through
	 * wp.apiFetch.
	 *
	 * Load-bearing on the Block Checkout: with the header withheld the same
	 * submission is rejected as unproven. The fetch wrapper below covers the
	 * same requests again when apiFetch uses its default handler; this stays
	 * for a site that has given apiFetch a handler of its own.
	 *
	 * @param {string} token The token value.
	 */
	function setupApiFetchMiddleware(token) {
		// Check if wp.apiFetch is available.
		if (typeof wp === 'undefined' || !wp.apiFetch) {
			return;
		}

		wp.apiFetch.use(function(options, next) {
			var target = options.path || options.url || '';
			if (target.indexOf('/wc/store') !== -1) {
				options.headers = options.headers || {};
				options.headers[config.headerName] = token;
			}
			return next(options);
		});
	}

	/**
	 * Send the token on Store API checkout requests made with fetch().
	 *
	 * Express buttons and gateway scripts submit however they like; this is
	 * what makes the proof reach the server whichever way they chose. Every
	 * other request passes through untouched, and a failure here never stops
	 * the request from being sent.
	 *
	 * @param {string} token The token value.
	 */
	function wrapFetch(token) {
		if (typeof window.fetch !== 'function' || typeof window.Headers !== 'function') {
			return;
		}

		var nativeFetch = window.fetch;

		window.fetch = function(input, init) {
			try {
				var isRequest = typeof window.Request === 'function' && input instanceof window.Request;
				var url = isRequest ? input.url : input;

				if (isCheckoutRequest(url)) {
					var options = {};
					for (var key in init) {
						if (Object.prototype.hasOwnProperty.call(init, key)) {
							options[key] = init[key];
						}
					}

					// Headers given in init replace a Request's own, so start
					// from whichever set fetch would actually send.
					var headers = new window.Headers(options.headers || (isRequest ? input.headers : undefined));
					headers.set(config.headerName, token);
					options.headers = headers;

					return nativeFetch.call(window, input, options);
				}
			} catch (e) {
				// Fall through to the untouched request.
			}

			return nativeFetch.apply(window, arguments);
		};
	}

	/**
	 * Send the token on Store API checkout requests made with XMLHttpRequest,
	 * which is what jQuery.ajax uses.
	 *
	 * Never sets the header twice: a repeated header reaches the server as two
	 * values joined by a comma, which is not a token this site issued.
	 *
	 * @param {string} token The token value.
	 */
	function wrapXhr(token) {
		if (typeof window.XMLHttpRequest !== 'function') {
			return;
		}

		var proto = window.XMLHttpRequest.prototype;
		var nativeOpen = proto.open;
		var nativeSend = proto.send;
		var nativeSetHeader = proto.setRequestHeader;
		var headerName = config.headerName.toLowerCase();

		proto.open = function(method, url) {
			this.ccsCheckoutRequest = isCheckoutRequest(url);
			this.ccsProofSet = false;
			return nativeOpen.apply(this, arguments);
		};

		proto.setRequestHeader = function(name) {
			if (String(name).toLowerCase() === headerName) {
				this.ccsProofSet = true;
			}
			return nativeSetHeader.apply(this, arguments);
		};

		proto.send = function() {
			if (this.ccsCheckoutRequest && !this.ccsProofSet) {
				try {
					nativeSetHeader.call(this, config.headerName, token);
					this.ccsProofSet = true;
				} catch (e) {
					// Send the request regardless.
				}
			}
			return nativeSend.apply(this, arguments);
		};
	}

	var token = getToken();
	if (!token) {
		// Nothing to mirror. The server-rendered field still carries the
		// proof on classic checkout, so this is not a failure.
		return;
	}

	// Installed as soon as this script runs rather than on DOM ready, so the
	// wrappers are in place before any other script can make a request.
	wrapFetch(token);
	wrapXhr(token);
	setupApiFetchMiddleware(token);

	if ('classic' !== config.checkoutType) {
		return;
	}

	/**
	 * Fill the classic form's fallback field once the form exists.
	 */
	function init() {
		injectHiddenField(token);

		// WooCommerce refreshes the classic review-order fragment over AJAX.
		// The refreshed markup is rendered server-side and already carries the
		// field, so this only re-covers the fallback case above. jQuery only:
		// updated_checkout is a jQuery-triggered custom event, and a native
		// addEventListener handler is never called for one.
		if (typeof jQuery !== 'undefined') {
			jQuery(document.body).on('updated_checkout', function() {
				injectHiddenField(token);
			});
		}
	}

	// Initialize when DOM is ready.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
