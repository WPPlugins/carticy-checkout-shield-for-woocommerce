/**
 * Carticy Checkout Shield - Client-side protection script.
 *
 * Carries the proof token this site issued into checkout requests the server
 * cannot render a field into. That is one case: the Block Checkout, which
 * submits to the Store API and so needs the token as a request header.
 *
 * The token is minted and signed on the server. This script never creates one:
 * a value invented by the page proves nothing to the server that verifies it,
 * and the classic checkout form carries the proof server-rendered, so nothing
 * here is load-bearing for a shopper whose JavaScript fails.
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
	 * Send the token as a request header on Store API calls.
	 *
	 * This is the whole client-side contribution on the Block Checkout, and it
	 * is load-bearing there: with the header withheld the same submission is
	 * rejected as unproven.
	 *
	 * @param {string} token The token value.
	 */
	function setupApiFetchMiddleware(token) {
		// Check if wp.apiFetch is available.
		if (typeof wp === 'undefined' || !wp.apiFetch) {
			return;
		}

		wp.apiFetch.use(function(options, next) {
			// Only add header for Store API requests.
			if (options.path && options.path.indexOf('/wc/store') !== -1) {
				options.headers = options.headers || {};
				options.headers[config.headerName] = token;
			}
			return next(options);
		});
	}

	/**
	 * Initialize the checkout shield.
	 */
	function init() {
		var token = getToken();
		if (!token) {
			// Nothing to mirror. The server-rendered field still carries the
			// proof on classic checkout, so this is not a failure.
			return;
		}

		setupApiFetchMiddleware(token);

		if ('blocks' === config.checkoutType) {
			return;
		}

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
