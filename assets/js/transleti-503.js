/**
 * Transleti Connector - 503 Pending Translation Page
 *
 * @package Transleti_Connector
 */
(function() {
    'use strict';

    function setTrpCookieAndNavigate(lang, url) {
        var date = new Date();
        date.setTime(date.getTime() + (365 * 24 * 60 * 60 * 1000));
        var expires = ';expires=' + date.toUTCString() + ';path=/;SameSite=Lax';

        document.cookie = 'trp_language=' + lang + expires;
        document.cookie = 'trp_language=' + lang.toLowerCase() + expires;
        document.cookie = 'trp_language=' + lang.toLowerCase().replace('_', '-') + expires;
        document.cookie = 'trp_language=' + lang.replace('-', '_') + expires;
        document.cookie = 'trp_browser_language_detected=1' + expires;

        setTimeout(function() {
            window.location.href = url;
        }, 50);
    }

    document.getElementById('btn-home').addEventListener('click', function(e) {
        e.preventDefault();
        setTrpCookieAndNavigate(transleti503.currentLang, transleti503.homeUrl);
    });

    document.getElementById('btn-original').addEventListener('click', function(e) {
        e.preventDefault();
        setTrpCookieAndNavigate(transleti503.defaultLang, transleti503.originalUrl);
    });
})();
