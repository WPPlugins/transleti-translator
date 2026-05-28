/**
 * Transleti Translator — language switcher floater toggle.
 * Frontend-only behavior: open/close dropdown on the floating button.
 */
(function () {
	var f = document.getElementById( 'transleti-floater' );
	if ( ! f ) {
		return;
	}
	var btn = f.querySelector( '.transleti-floater-toggle' );
	var dd  = f.querySelector( '.transleti-floater-dropdown' );
	if ( ! btn || ! dd ) {
		return;
	}
	btn.addEventListener( 'click', function () {
		var open = dd.style.display !== 'none';
		dd.style.display = open ? 'none' : 'block';
		btn.setAttribute( 'aria-expanded', ! open );
	} );
	document.addEventListener( 'click', function ( e ) {
		if ( ! f.contains( e.target ) ) {
			dd.style.display = 'none';
			btn.setAttribute( 'aria-expanded', 'false' );
		}
	} );
})();
