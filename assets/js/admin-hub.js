/**
 * Checkout Shield admin hub — behaviour only.
 *
 * No styling lives here: presentation comes entirely from the shared Carticy
 * admin-ui design system (.cv-* classes). This script just keeps the live
 * figures fresh and runs the one-click protection test, updating design-system
 * elements in place.
 */
( function () {
	'use strict';

	var cfg = window.ccsHub || {};
	if ( ! cfg.ajaxUrl ) {
		return;
	}

	function post( action ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', cfg.nonce );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} ).then( function ( r ) {
			return r.json();
		} );
	}

	function el( name ) {
		return document.querySelector( '[data-ccs-live="' + name + '"]' );
	}

	/* Live overview figures. */
	function refreshLive() {
		if ( ! el( 'panel' ) ) {
			return;
		}
		post( 'ccs_live_stats' ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				return;
			}
			var d = res.data;
			var b24 = el( 'blocked24' );
			var bt = el( 'blockedTotal' );
			var bl = el( 'blockedLifetime' );
			var pill = el( 'statusPill' );
			if ( b24 ) {
				b24.textContent = d.blocked_24h;
			}
			if ( bt ) {
				bt.textContent = d.blocked_total;
			}
			if ( bl ) {
				bl.textContent = d.blocked_lifetime;
			}
			if ( pill ) {
				pill.textContent = d.armed ? cfg.i18n.armed : cfg.i18n.disarmed;
				pill.classList.toggle( 'cv-status--connected', !! d.armed );
				pill.classList.toggle( 'cv-status--stale', ! d.armed );
			}
		} );
	}

	/* One-click protection test. */
	function banner( tone ) {
		return (
			'<div class="cv-banner cv-banner--' + tone + '" role="status">' +
			'<div class="cv-banner__body"><p class="cv-banner__desc"></p></div></div>'
		);
	}

	function runTest( btn ) {
		var out = document.querySelector( '[data-ccs-test="result"]' );
		btn.disabled = true;
		var original = btn.textContent;
		btn.textContent = cfg.i18n.testing;
		if ( out ) {
			out.innerHTML = '';
		}

		post( 'ccs_protection_test' )
			.then( function ( res ) {
				var d = ( res && res.data ) || {};
				var tone = d.blocked ? 'success' : 'warning';
				var msg = d.message || cfg.i18n.testError;
				if ( out ) {
					out.innerHTML = banner( tone );
					out.querySelector( '.cv-banner__desc' ).textContent = msg;
				}
			} )
			.catch( function () {
				if ( out ) {
					out.innerHTML = banner( 'critical' );
					out.querySelector( '.cv-banner__desc' ).textContent = cfg.i18n.testError;
				}
			} )
			.finally( function () {
				btn.disabled = false;
				btn.textContent = original;
			} );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '[data-ccs-test="run"]' );
		if ( btn ) {
			e.preventDefault();
			runTest( btn );
		}
	} );

	if ( el( 'panel' ) ) {
		window.setInterval( refreshLive, 15000 );
	}
} )();
