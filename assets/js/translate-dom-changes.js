/**
 * Transleti Translator — Preview Iframe Script
 *
 * Injected into the iframe when in preview mode (?transleti-edit=preview).
 * Handles: hover highlight, click-to-select, link interception,
 * and communication with the parent editor frame via postMessage.
 */
(function () {
    'use strict';

    var HIGHLIGHT_CLASS = 'transleti-highlight';
    var SELECTED_CLASS  = 'transleti-selected';
    var currentSelected = null;

    // --- Inject highlight styles ---
    var style = document.createElement('style');
    style.textContent =
        '.' + HIGHLIGHT_CLASS + ' { outline: 2px solid rgba(34, 113, 177, 0.6) !important; outline-offset: 1px; cursor: pointer !important; }' +
        '.' + SELECTED_CLASS  + ' { outline: 2px solid #2271b1 !important; outline-offset: 1px; background: rgba(34, 113, 177, 0.08) !important; }' +
        '[data-transleti-translate-id] { cursor: pointer; }';
    document.head.appendChild(style);

    /**
     * Get all translatable elements on the page.
     */
    function getTranslatableElements() {
        return document.querySelectorAll('[data-transleti-translate-id]');
    }

    /**
     * Get the element's original text content (trimmed).
     */
    function decodeUtf8Base64(b64) {
        // atob yields a binary string; reconstruct the original UTF-8 text.
        return decodeURIComponent(escape(window.atob(b64)));
    }

    function getOriginalText(el) {
        // Preview render tags each node with its true SOURCE string (base64) so
        // the editor identifies the real dictionary row, not the translation that
        // is displayed on the page. Prefer it whenever present.
        var src = el.getAttribute && el.getAttribute('data-transleti-original');
        if (src) {
            try { return decodeUtf8Base64(src).trim(); } catch (e) { /* fall back below */ }
        }
        // For inputs, use value/placeholder
        if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
            return (el.value || el.placeholder || '').trim();
        }
        // For images, use alt
        if (el.tagName === 'IMG') {
            return (el.getAttribute('alt') || '').trim();
        }
        // For meta-like attributes in data
        if (el.hasAttribute('data-transleti-attr')) {
            var attr = el.getAttribute('data-transleti-attr');
            return (el.getAttribute(attr) || '').trim();
        }
        // Default: text content
        return (el.textContent || el.innerText || '').trim();
    }

    /**
     * Send a message to the parent editor frame.
     */
    function sendToParent(type, data) {
        if (window.parent && window.parent !== window) {
            window.parent.postMessage({
                source: 'transleti-preview',
                type: type,
                data: data
            }, '*');
        }
    }

    /**
     * Collect all strings on the page and send to parent.
     */
    function sendPageStrings() {
        var elements = getTranslatableElements();
        var strings = [];
        var seen = {};

        for (var i = 0; i < elements.length; i++) {
            var el = elements[i];
            var id = el.getAttribute('data-transleti-translate-id');
            var group = el.getAttribute('data-transleti-node-group') || 'text';
            var text = getOriginalText(el);

            if (!text || seen[text]) continue;
            seen[text] = true;

            strings.push({
                translateId: id,
                group: group,
                original: text
            });
        }

        sendToParent('page-strings', { strings: strings, url: location.pathname });
    }

    // --- Hover highlight ---
    document.addEventListener('mouseover', function (e) {
        var el = e.target.closest('[data-transleti-translate-id]');
        if (el && el !== currentSelected) {
            el.classList.add(HIGHLIGHT_CLASS);
        }
    });

    document.addEventListener('mouseout', function (e) {
        var el = e.target.closest('[data-transleti-translate-id]');
        if (el) {
            el.classList.remove(HIGHLIGHT_CLASS);
        }
    });

    // --- Click to select ---
    // Bound on window in the capture phase so we fire before any other
    // listener (theme menu togglers, slideout scripts, etc.) that might call
    // stopPropagation on the way down. stopImmediatePropagation also blocks
    // peer listeners on window itself. pointerdown handles the case where
    // a theme swallows the subsequent `click` event entirely.
    var lastClickTs = 0;
    function handleClick(e) {
        var el = e.target.closest && e.target.closest('[data-transleti-translate-id]');
        if (!el) return;

        e.preventDefault();
        e.stopImmediatePropagation();
        e.stopPropagation();

        // Debounce pointerdown+click pair (within ~500ms): treat as one select.
        var now = Date.now();
        if (now - lastClickTs < 500) return;
        lastClickTs = now;

        if (currentSelected) {
            currentSelected.classList.remove(SELECTED_CLASS);
        }
        el.classList.remove(HIGHLIGHT_CLASS);
        el.classList.add(SELECTED_CLASS);
        currentSelected = el;

        var id = el.getAttribute('data-transleti-translate-id');
        var group = el.getAttribute('data-transleti-node-group') || 'text';
        var text = getOriginalText(el);

        sendToParent('string-selected', {
            translateId: id,
            group: group,
            original: text
        });
    }
    window.addEventListener('pointerdown', handleClick, true);
    window.addEventListener('click', handleClick, true);

    // --- Link interception: stay in preview mode ---
    document.addEventListener('click', function (e) {
        var link = e.target.closest('a[href]');
        if (!link) return;

        // Skip if already handled by translate-id click
        if (link.closest('[data-transleti-translate-id]') && e.target.closest('[data-transleti-translate-id]') === link) {
            return;
        }

        var href = link.getAttribute('href');
        if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) {
            return;
        }

        e.preventDefault();

        // Build preview URL
        var url;
        try {
            url = new URL(href, location.origin);
        } catch (ex) {
            return;
        }

        // Only intercept same-origin links
        if (url.origin !== location.origin) return;

        url.searchParams.set('transleti-edit', 'preview');
        sendToParent('navigate', { url: url.pathname + url.search });

        // Navigate iframe
        location.href = url.href;
    });

    // --- Listen for messages from parent ---
    window.addEventListener('message', function (e) {
        if (!e.data || e.data.source !== 'transleti-editor') return;

        switch (e.data.type) {
            case 'select-string':
                selectByTranslateId(e.data.data.translateId);
                break;

            case 'update-translation':
                updateTranslationInDom(e.data.data.translateId, e.data.data.translated);
                break;

            case 'request-strings':
                sendPageStrings();
                break;
        }
    });

    /**
     * Select an element by its translate-id.
     */
    function selectByTranslateId(id) {
        var el = document.querySelector('[data-transleti-translate-id="' + id + '"]');
        if (!el) return;

        // Remove previous selection
        if (currentSelected) {
            currentSelected.classList.remove(SELECTED_CLASS);
        }

        el.classList.add(SELECTED_CLASS);
        currentSelected = el;

        // Scroll into view
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    /**
     * Update the displayed text of a translated element in the DOM.
     */
    function updateTranslationInDom(id, translated) {
        var el = document.querySelector('[data-transleti-translate-id="' + id + '"]');
        if (!el || !translated) return;

        if (el.tagName === 'INPUT') {
            el.value = translated;
        } else if (el.tagName === 'IMG') {
            el.setAttribute('alt', translated);
        } else if (el.hasAttribute('data-transleti-attr')) {
            var attr = el.getAttribute('data-transleti-attr');
            el.setAttribute(attr, translated);
        } else {
            el.textContent = translated;
        }
    }

    // --- MutationObserver for dynamic content ---
    var observer = new MutationObserver(function (mutations) {
        var hasNew = false;
        for (var i = 0; i < mutations.length; i++) {
            var added = mutations[i].addedNodes;
            for (var j = 0; j < added.length; j++) {
                if (added[j].nodeType === 1 && (
                    added[j].hasAttribute('data-transleti-translate-id') ||
                    added[j].querySelector('[data-transleti-translate-id]')
                )) {
                    hasNew = true;
                    break;
                }
            }
            if (hasNew) break;
        }
        if (hasNew) {
            sendPageStrings();
        }
    });

    observer.observe(document.body, { childList: true, subtree: true });

    // --- Initial: send strings after page load ---
    if (document.readyState === 'complete') {
        sendPageStrings();
    } else {
        window.addEventListener('load', sendPageStrings);
    }
})();
