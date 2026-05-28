(function () {
    if ( typeof wp === 'undefined' || ! wp.media ) {
        return;
    }
    document.querySelectorAll( '.transleti-image-pick-btn' ).forEach( function ( btn ) {
        btn.addEventListener( 'click', function ( e ) {
            e.preventDefault();
            var input = btn.parentNode.querySelector( '.transleti-image-url-input' );
            var frame = wp.media( {
                title: ( window.transletiImagesL10n && transletiImagesL10n.pickTitle ) || '',
                button: { text: ( window.transletiImagesL10n && transletiImagesL10n.pickButton ) || '' },
                multiple: false,
                library: { type: 'image' }
            } );
            frame.on( 'select', function () {
                var att = frame.state().get( 'selection' ).first().toJSON();
                if ( att && att.url && input ) {
                    input.value = att.url;
                }
            } );
            frame.open();
        } );
    } );
})();
