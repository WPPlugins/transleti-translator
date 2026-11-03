(function () {
    var btn = document.getElementById( 'transleti-send-diagnostic-btn' );
    if ( ! btn ) { return; }

    btn.addEventListener( 'click', function () {
        var note   = ( document.getElementById( 'transleti-diagnostic-note' ) || {} ).value || '';
        var post   = ( document.getElementById( 'transleti-diagnostic-post' ) || {} ).value || '';
        var email  = ( document.getElementById( 'transleti-diagnostic-email' ) || {} ).value || '';
        var out    = document.getElementById( 'transleti-diagnostic-result' );
        var l10n   = window.transletiDiagnosticL10n || {};
        var config = window.transletiSettings || {};

        btn.disabled = true;
        if ( out ) {
            out.style.color = '#666';
            out.textContent = l10n.collecting || '';
        }

        var body = 'action=transleti_send_diagnostic'
            + '&nonce=' + encodeURIComponent( config.diagnosticNonce || '' )
            + '&note='  + encodeURIComponent( note )
            + '&inspect_post=' + encodeURIComponent( post )
            + '&contact_email=' + encodeURIComponent( email );

        var xhr = new XMLHttpRequest();
        xhr.open( 'POST', config.ajaxUrl || '', true );
        xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
        xhr.timeout = 60000;
        xhr.onload = function () {
            btn.disabled = false;
            if ( ! out ) { return; }
            try {
                var r = JSON.parse( xhr.responseText );
                if ( r.success ) {
                    out.style.color = '#2a7a2a';
                    out.textContent = ( r.data && r.data.message ? r.data.message : ( l10n.sent || 'Sent.' ) )
                        + ( r.data && r.data.report_id ? ' (id: ' + r.data.report_id + ')' : '' );
                } else {
                    out.style.color = '#b32d2e';
                    out.textContent = ( r.data && r.data.message ) ? r.data.message : ( l10n.failed || 'Failed.' );
                }
            } catch ( e ) {
                out.style.color = '#b32d2e';
                out.textContent = 'HTTP ' + xhr.status;
            }
        };
        xhr.onerror = xhr.ontimeout = function () {
            btn.disabled = false;
            if ( out ) {
                out.style.color = '#b32d2e';
                out.textContent = l10n.networkError || '';
            }
        };
        xhr.send( body );
    } );
})();
