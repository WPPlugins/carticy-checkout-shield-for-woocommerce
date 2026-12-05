/**
 * Checkout Shield review request: behaviour only.
 *
 * Every button is a real link that records the answer and reloads, so the
 * prompt works without this script. With it, answers are recorded in the
 * background and the prompt changes in place: "Yes" and "Not really" switch
 * to the next step, and every other answer closes it. "Leave a review" and
 * "Get help" still follow their link, which opens WordPress.org in a new tab.
 */
( function () {
	'use strict';

	var cfg = window.ccsReview || {};
	if ( ! cfg.ajaxUrl ) {
		return;
	}

	function record( answer ) {
		var body = new URLSearchParams();
		body.set( 'action', cfg.action );
		body.set( 'nonce', cfg.nonce );
		body.set( 'answer', answer );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} );
	}

	function show( root, panel ) {
		root.querySelectorAll( '[data-ccs-review-panel]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-ccs-review-panel' ) !== panel;
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest && e.target.closest( '[data-ccs-review-answer]' );
		var root = link && link.closest( '[data-ccs-review]' );
		if ( ! root ) {
			return;
		}

		var answer = link.getAttribute( 'data-ccs-review-answer' );
		var leavesPage = 'rated' === answer || 'help' === answer;

		// The WordPress.org links record the answer on the way out, through
		// the link itself; only the prompt needs closing here, after the click
		// has opened the link (removing it first can cancel the navigation).
		if ( leavesPage ) {
			window.setTimeout( function () {
				root.remove();
			}, 0 );
			return;
		}

		e.preventDefault();
		record( answer );

		if ( 'yes' === answer ) {
			show( root, 'positive' );
		} else if ( 'no' === answer ) {
			show( root, 'negative' );
		} else {
			root.remove();
		}
	} );
} )();
