/**
 * Connector Mode — translation coverage panel (read-only).
 *
 * Shows how much of the site is translated across all WPML target languages.
 * Content is translated automatically by the every-minute cron, so there is no
 * manual trigger — this panel just reports progress and reaches 100% when done.
 * Endpoint: transleti_connector_coverage (nonce action transleti_wpml_batch).
 */
( function () {
	'use strict';

	// Generic confirm for any submit button carrying a data-confirm message
	// (deactivate external plugin, reset translations…). Wired independently of
	// the progress panel — some of these show in Standalone mode too.
	Array.prototype.forEach.call( document.querySelectorAll( '[data-confirm]' ), function ( btn ) {
		var form = btn.closest ? btn.closest( 'form' ) : null;
		if ( ! form ) {
			return;
		}
		form.addEventListener( 'submit', function ( e ) {
			var msg = btn.getAttribute( 'data-confirm' );
			if ( msg && ! window.confirm( msg ) ) {
				e.preventDefault();
			}
		} );
	} );

	// Confirm when opting OUT of Connector Mode (unchecking the auto box) while a
	// multilingual plugin is active — saving auto-deactivates it.
	var cform = document.getElementById( 'transleti-connector-form' );
	if ( cform ) {
		cform.addEventListener( 'submit', function ( e ) {
			var chk = cform.querySelector( 'input[name="connector_enabled"]' );
			var msg = cform.getAttribute( 'data-deactivate-msg' );
			if ( chk && ! chk.checked && msg && ! window.confirm( msg ) ) {
				e.preventDefault();
			}
		} );
	}

	var cfg = window.transletiConnectorProgress;
	if ( ! cfg ) {
		return;
	}

	var panel = document.getElementById( 'transleti-connector-progress' );
	if ( ! panel ) {
		return;
	}

	var fill     = panel.querySelector( '.tlt-cp-fill' );
	var elTotal  = panel.querySelector( '.tlt-cp-total' );
	var elDone   = panel.querySelector( '.tlt-cp-completed' );
	var elRemain = panel.querySelector( '.tlt-cp-remaining' );
	var elStatus = panel.querySelector( '.tlt-cp-status' );
	var elLangs  = panel.querySelector( '.tlt-cp-langs' );

	function fetchCoverage() {
		var body = new FormData();
		body.append( 'action', 'transleti_connector_coverage' );
		body.append( '_wpnonce', cfg.nonce );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( r ) {
			return r.json();
		} );
	}

	function render( d ) {
		var total = parseInt( d.total, 10 ) || 0;
		var done  = parseInt( d.completed, 10 ) || 0;
		var rem   = parseInt( d.remaining, 10 ) || 0;
		var pct   = total > 0 ? Math.round( ( done / total ) * 100 ) : 100;

		fill.style.width     = pct + '%';
		fill.style.background = ( pct >= 100 ) ? '#00a32a' : '#FA6138';
		elTotal.textContent  = total;
		elDone.textContent   = done;
		elRemain.textContent = rem;

		if ( total === 0 ) {
			elStatus.textContent = cfg.i18n.idle;
		} else if ( rem === 0 ) {
			elStatus.textContent = cfg.i18n.done + ' (100%)';
		} else if ( d.running ) {
			elStatus.textContent = cfg.i18n.running + ' (' + pct + '%)';
		} else {
			elStatus.textContent = pct + '%';
		}

		elLangs.innerHTML = '';
		( d.per_language || [] ).forEach( function ( l ) {
			var li = document.createElement( 'li' );
			var lt = parseInt( l.total, 10 ) || 0;
			var lc = parseInt( l.completed, 10 ) || 0;
			li.textContent = l.name + ': ' + lc + ' / ' + lt +
				( lt > 0 && lc >= lt ? ' ✓' : '' );
			elLangs.appendChild( li );
		} );
	}

	function poll() {
		fetchCoverage().then( function ( res ) {
			if ( res && res.success ) {
				render( res.data );
			}
		} ).catch( function () {} );
	}

	poll();
	setInterval( poll, 20000 );
} )();
